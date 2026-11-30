<?php

namespace App\Support;

use App\Models\Department;
use App\Models\DiskObject;
use App\Models\DiskRight;
use App\Models\DiskStorage;
use App\Models\DiskVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Диск как в Битрикс24. Диски (disk_storages): личный у каждого
 * сотрудника, общий диск компании, диски отделов и групп. У диска —
 * корневая папка, дальше дерево disk_objects (path — цепочка id предков).
 *
 * Доступ: уровни read (смотреть и скачивать), edit (загружать, менять,
 * удалять), full (ещё и раздавать доступ). Права (disk_rights) ставятся
 * на диск целиком или на папку и наследуются вниз; из нескольких
 * подходящих берётся старший. Владелец личного диска — full на всём
 * своём диске; право Access disk.manage — full на всех дисках, кроме
 * личных. Запретов нет: доступ только добавляется.
 *
 * Содержимое файлов лежит по хешу (disk/ab/cd/<sha256>) — копия и
 * перенос из Битрикса одинаковых файлов места не занимают. Файл с диска
 * удаляется, когда на него не ссылается ни одна версия.
 *
 * Без состояния между запросами (Octane): всё считается от переданного
 * пользователя.
 */
class Disk
{
    public const LEVELS = ['none' => 0, 'read' => 1, 'edit' => 2, 'full' => 3];

    /** Сколько места оставлять свободным на сервере, байт. */
    public const RESERVE = 2 * 1024 * 1024 * 1024;

    /** Сколько дней хранится корзина. */
    public const TRASH_DAYS = 30;

    /* ---------- Диски ---------- */

    public static function personal(User $user): DiskStorage
    {
        $storage = DiskStorage::query()->where('kind', 'user')->where('user_id', $user->id)->first();

        return $storage ?? self::makeStorage(['kind' => 'user', 'name' => $user->name, 'user_id' => $user->id, 'created_by' => $user->id]);
    }

    public static function common(): DiskStorage
    {
        $storage = DiskStorage::query()->where('kind', 'common')->orderBy('id')->first();
        if ($storage) {
            return $storage;
        }
        $storage = self::makeStorage(['kind' => 'common', 'name' => 'Общий диск']);
        self::grant($storage, null, 'all', '', 'edit');

        return $storage;
    }

    /** Диск отдела (заводится при первом обращении): сотрудники отдела — edit, руководитель — full. */
    public static function department(Department $department): DiskStorage
    {
        $storage = DiskStorage::query()->where('kind', 'dept')->where('department_id', $department->id)->first();
        if ($storage) {
            return $storage;
        }
        $storage = self::makeStorage(['kind' => 'dept', 'name' => $department->name, 'department_id' => $department->id]);
        self::grant($storage, null, 'dept', (string) $department->id, 'edit');
        if ($department->head_id) {
            self::grant($storage, null, 'user', (string) $department->head_id, 'full');
        }

        return $storage;
    }

    public static function makeStorage(array $attributes): DiskStorage
    {
        return DB::transaction(function () use ($attributes) {
            $storage = DiskStorage::query()->create($attributes);
            $root = DiskObject::query()->create([
                'storage_id' => $storage->id, 'parent_id' => null, 'path' => '/', 'type' => 'folder',
                'name' => $storage->name, 'search' => self::searchKey($storage->name), 'created_by' => $attributes['created_by'] ?? null,
            ]);
            $storage->root_id = $root->id;
            $storage->save();

            return $storage;
        });
    }

    public static function grant(DiskStorage $storage, ?int $objectId, string $subject, string $subjectId, string $level, ?int $by = null): void
    {
        DiskRight::query()->updateOrCreate(
            ['storage_id' => $storage->id, 'object_id' => $objectId, 'subject' => $subject, 'subject_id' => $subjectId],
            ['level' => $level, 'granted_by' => $by],
        );
    }

    /* ---------- Доступ ---------- */

    public static function canManage(User $user): bool
    {
        return Access::allows($user, 'disk', 'manage', 'all');
    }

    public static function canUse(User $user): bool
    {
        return Access::allows($user, 'disk', 'use', 'all');
    }

    /** Условие «право подходит этому сотруднику». */
    public static function subjectsOf(User $user): array
    {
        $out = [['user', (string) $user->id], ['all', ''], ['role', (string) $user->role]];
        if ($user->department_id) {
            $out[] = ['dept', (string) $user->department_id];
        }

        return $out;
    }

    private static function whereMine($query, User $user)
    {
        return $query->where(function ($q) use ($user) {
            foreach (self::subjectsOf($user) as [$subject, $id]) {
                $q->orWhere(fn ($one) => $one->where('subject', $subject)->where('subject_id', $id));
            }
        });
    }

    /** Уровень на диске целиком или на папке/файле (с наследованием). */
    public static function level(User $user, DiskStorage $storage, ?DiskObject $object = null): int
    {
        if (! $user->is_active || ! self::canUse($user)) {
            return 0;
        }
        if ($storage->kind === 'user' && (int) $storage->user_id === (int) $user->id) {
            return 3;
        }
        if ($storage->kind !== 'user' && self::canManage($user)) {
            return 3;
        }
        $ids = $object ? [...$object->ancestorIds(), $object->id] : [];
        $levels = self::whereMine(DiskRight::query()->where('storage_id', $storage->id), $user)
            ->where(fn ($q) => $q->whereNull('object_id')->orWhereIn('object_id', $ids ?: [0]))
            ->pluck('level');

        return (int) $levels->map(fn ($one) => self::LEVELS[$one] ?? 0)->max();
    }

    public static function levelName(int $level): string
    {
        return array_search($level, self::LEVELS, true) ?: 'none';
    }

    /** Права, выданные прямо на эти объекты (для списка: у кого-то из детей может быть больше, чем у папки). */
    public static function directLevels(User $user, DiskStorage $storage, array $objectIds): array
    {
        if (! $objectIds) {
            return [];
        }
        $out = [];
        foreach (self::whereMine(DiskRight::query()->where('storage_id', $storage->id)->whereIn('object_id', $objectIds), $user)->get(['object_id', 'level']) as $row) {
            $out[$row->object_id] = max($out[$row->object_id] ?? 0, self::LEVELS[$row->level] ?? 0);
        }

        return $out;
    }

    /**
     * Диски, которые сотрудник видит в левой колонке: свой, общий,
     * отделы и группы с доступом на весь диск.
     *
     * @return array<int, array{storage: DiskStorage, level: int}>
     */
    public static function visibleStorages(User $user): array
    {
        $out = [];
        $mine = self::personal($user);
        $out[] = ['storage' => $mine, 'level' => 3];
        $common = self::common();
        $out[] = ['storage' => $common, 'level' => self::level($user, $common)];
        /* Свой отдел — диск заводится сам. */
        if ($user->department_id && ($department = Department::query()->find($user->department_id))) {
            self::department($department);
        }
        $manage = self::canManage($user);
        $ids = self::whereMine(DiskRight::query()->whereNull('object_id'), $user)->pluck('storage_id');
        $query = DiskStorage::query()->whereIn('kind', ['dept', 'group'])->orderBy('name');
        if (! $manage) {
            $query->whereIn('id', $ids);
        }
        foreach ($query->get() as $storage) {
            $level = self::level($user, $storage);
            if ($level > 0) {
                $out[] = ['storage' => $storage, 'level' => $level];
            }
        }

        return $out;
    }

    /** Папки и файлы, открытые сотруднику на чужих личных дисках («Общие со мной»). */
    public static function sharedWithMe(User $user)
    {
        $rights = self::whereMine(DiskRight::query()->whereNotNull('object_id'), $user)
            ->whereIn('storage_id', DiskStorage::query()->where('kind', 'user')->where('user_id', '!=', $user->id)->select('id'))
            ->get(['object_id', 'level']);
        $levels = [];
        foreach ($rights as $row) {
            $levels[$row->object_id] = max($levels[$row->object_id] ?? 0, self::LEVELS[$row->level] ?? 0);
        }
        $objects = DiskObject::query()->whereIn('id', array_keys($levels))->whereNull('deleted_at')->orderBy('name')->get();
        /* Вложенное в уже открытое не повторяем. */
        $ids = $objects->pluck('id')->all();

        return $objects->reject(fn (DiskObject $one) => array_intersect($one->ancestorIds(), $ids))
            ->map(fn (DiskObject $one) => ['object' => $one, 'level' => $levels[$one->id]])->values();
    }

    /* ---------- Дерево ---------- */

    public static function searchKey(string $name): string
    {
        return mb_substr(mb_strtolower(str_replace('ё', 'е', $name)), 0, 255);
    }

    public static function cleanName(string $name): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\/\\\\:*?"<>|]+/u', ' ', $name));
        $name = trim((string) preg_replace('/\s+/u', ' ', $name), " .");

        return mb_substr($name, 0, 250);
    }

    /** Свободное имя в папке: «Отчёт.docx» → «Отчёт (1).docx». */
    public static function freeName(DiskObject $folder, string $name, ?int $except = null): string
    {
        $taken = DiskObject::query()->where('parent_id', $folder->id)->whereNull('deleted_at')
            ->when($except, fn ($q) => $q->where('id', '!=', $except))
            ->pluck('search')->flip();
        if (! isset($taken[self::searchKey($name)])) {
            return $name;
        }
        $dot = mb_strrpos($name, '.');
        [$base, $ext] = $dot > 0 ? [mb_substr($name, 0, $dot), mb_substr($name, $dot)] : [$name, ''];
        for ($i = 1; ; $i++) {
            $try = "{$base} ({$i}){$ext}";
            if (! isset($taken[self::searchKey($try)])) {
                return $try;
            }
        }
    }

    public static function child(DiskObject $folder, string $name): ?DiskObject
    {
        return DiskObject::query()->where('parent_id', $folder->id)->whereNull('deleted_at')->where('search', self::searchKey($name))->first();
    }

    public static function makeFolder(DiskObject $parent, string $name, ?int $by, array $extra = []): DiskObject
    {
        return DiskObject::query()->create([
            'storage_id' => $parent->storage_id, 'parent_id' => $parent->id, 'path' => $parent->childPath(), 'type' => 'folder',
            'name' => $name, 'search' => self::searchKey($name), 'created_by' => $by, 'updated_by' => $by,
        ] + $extra);
    }

    /* ---------- Содержимое ---------- */

    /** Положить файл в хранилище по хешу. Исходный файл не трогаем. */
    public static function store(string $file): array
    {
        $sha = hash_file('sha256', $file);
        $path = 'disk/'.substr($sha, 0, 2).'/'.substr($sha, 2, 2).'/'.$sha;
        $local = Storage::disk('local');
        if (! $local->exists($path)) {
            $local->makeDirectory(dirname($path));
            if (! @copy($file, $local->path($path))) {
                throw new \RuntimeException('Не удалось сохранить файл');
            }
        }

        return ['path' => $path, 'sha256' => $sha, 'size' => filesize($file) ?: 0];
    }

    public static function enoughSpace(int $bytes): bool
    {
        $free = @disk_free_space(Storage::disk('local')->path(''));

        return $free === false || $free - $bytes > self::RESERVE;
    }

    public static function mimeOf(string $name, ?string $guess = null): string
    {
        $ext = mb_strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $known = [
            'pdf' => 'application/pdf', 'txt' => 'text/plain', 'csv' => 'text/csv', 'md' => 'text/markdown', 'json' => 'application/json', 'xml' => 'application/xml',
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', 'avif' => 'image/avif', 'svg' => 'image/svg+xml', 'bmp' => 'image/bmp', 'heic' => 'image/heic',
            'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime', 'mp3' => 'audio/mpeg', 'ogg' => 'audio/ogg', 'wav' => 'audio/wav', 'm4a' => 'audio/mp4',
            'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xls' => 'application/vnd.ms-excel', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'ppt' => 'application/vnd.ms-powerpoint', 'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'odt' => 'application/vnd.oasis.opendocument.text', 'ods' => 'application/vnd.oasis.opendocument.spreadsheet', 'rtf' => 'application/rtf',
            'zip' => 'application/zip', 'rar' => 'application/vnd.rar', '7z' => 'application/x-7z-compressed',
        ];

        return $known[$ext] ?? ($guess ?: 'application/octet-stream');
    }

    /**
     * Файл в папку: новый или новая версия файла с тем же именем
     * ($asVersion), иначе — под свободным именем.
     */
    public static function putFile(DiskObject $folder, string $name, string $tmp, ?int $by, bool $asVersion = true, ?string $mime = null, array $extra = []): DiskObject
    {
        $name = self::cleanName($name) ?: 'файл';
        $content = self::store($tmp);
        $mime = self::mimeOf($name, $mime);

        return DB::transaction(function () use ($folder, $name, $content, $mime, $by, $asVersion, $extra) {
            $same = self::child($folder, $name);
            if ($same && $same->isFolder()) {
                $same = null;
            }
            if ($same && $asVersion) {
                self::addVersion($same, $content, $mime, $by);

                return $same->refresh();
            }
            $name = self::freeName($folder, $name);
            $object = DiskObject::query()->create([
                'storage_id' => $folder->storage_id, 'parent_id' => $folder->id, 'path' => $folder->childPath(), 'type' => 'file',
                'name' => $name, 'search' => self::searchKey($name), 'size' => $content['size'], 'mime' => $mime,
                'created_by' => $by, 'updated_by' => $by,
            ] + $extra);
            self::addVersion($object, $content, $mime, $by, $extra['created_at'] ?? null);

            return $object->refresh();
        });
    }

    public static function addVersion(DiskObject $object, array $content, string $mime, ?int $by, $at = null): DiskVersion
    {
        $version = DiskVersion::query()->create([
            'object_id' => $object->id, 'path' => $content['path'], 'sha256' => $content['sha256'] ?? null,
            'size' => $content['size'], 'mime' => $mime, 'user_id' => $by, 'remote' => $content['remote'] ?? null,
        ] + ($at ? ['created_at' => $at, 'updated_at' => $at] : []));
        $object->forceFill(['version_id' => $version->id, 'size' => $content['size'], 'mime' => $mime, 'updated_by' => $by]);
        if (! $at) {
            $object->updated_at = now();
        }
        $object->save();

        return $version;
    }

    /**
     * Содержимое версии на месте: файл из Битрикс24, перенесённый без
     * содержимого (path пустой, remote — ID файла в Б24), скачивается
     * сейчас. Одинаковые версии (копии) получают тот же путь.
     */
    public static function ensureContent(DiskVersion $version): DiskVersion
    {
        if ($version->path !== '' || ! $version->remote) {
            return $version;
        }
        abort_unless(self::enoughSpace((int) $version->size * 2), 507, 'На сервере кончается место — файл из Битрикс24 не скачать');
        $local = Storage::disk('local');
        $local->makeDirectory('disk-uploads');
        $tmp = $local->path('disk-uploads/b24-'.$version->remote);
        $lock = fopen($tmp.'.lock', 'c');
        flock($lock, LOCK_EX);
        try {
            $version->refresh();
            if ($version->path !== '') {
                return $version;
            }
            $bitrix = \App\Support\Bitrix\Client::fromConfig();
            $file = $bitrix->call('disk.file.get', ['id' => $version->remote])['result'] ?? [];
            $url = (string) ($file['DOWNLOAD_URL'] ?? '');
            abort_if($url === '', 404, 'Файла больше нет в Битрикс24');
            $response = \Illuminate\Support\Facades\Http::timeout(900)->connectTimeout(20)->sink($tmp)->get($url);
            abort_unless($response->successful() && is_file($tmp), 502, 'Битрикс24 не отдал файл');
            $content = self::store($tmp);
            DiskVersion::query()->where('remote', $version->remote)->where('path', '')
                ->update(['path' => $content['path'], 'sha256' => $content['sha256'], 'size' => $content['size']]);

            return $version->refresh();
        } finally {
            @unlink($tmp);
            flock($lock, LOCK_UN);
            fclose($lock);
            @unlink($tmp.'.lock');
        }
    }

    /** Удалить содержимое, если на него больше никто не ссылается. */
    public static function release(array $paths): void
    {
        foreach (array_unique($paths) as $path) {
            if (str_starts_with((string) $path, 'disk/') && ! DiskVersion::query()->where('path', $path)->exists()) {
                Storage::disk('local')->delete($path);
                Storage::disk('local')->delete('disk-preview/'.basename($path).'.pdf');
            }
        }
    }

    /* ---------- Операции над деревом ---------- */

    /** Папка и всё внутри (без корзины, если $withTrash = false). */
    public static function subtree(DiskObject $object, bool $withTrash = true)
    {
        return DiskObject::query()->where('storage_id', $object->storage_id)
            ->where(fn ($q) => $q->where('id', $object->id)->orWhere('path', 'like', self::likePrefix($object->childPath())))
            ->when(! $withTrash, fn ($q) => $q->whereNull('deleted_at'));
    }

    public static function likePrefix(string $prefix): string
    {
        return str_replace(['%', '_'], ['\\%', '\\_'], $prefix).'%';
    }

    public static function isInside(DiskObject $object, DiskObject $folder): bool
    {
        return $object->id === $folder->id || in_array($object->id, $folder->ancestorIds(), true);
    }

    public static function move(DiskObject $object, DiskObject $target, ?int $by): DiskObject
    {
        abort_if(self::isInside($object, $target), 422, 'Нельзя перенести папку в саму себя');
        if ((int) $object->parent_id === $target->id) {
            return $object;
        }

        return DB::transaction(function () use ($object, $target, $by) {
            $oldChild = $object->childPath();
            $newPath = $target->childPath();
            $object->forceFill([
                'name' => self::freeName($target, $object->name, $object->id), 'parent_id' => $target->id, 'path' => $newPath,
                'storage_id' => $target->storage_id, 'updated_by' => $by,
            ]);
            $object->search = self::searchKey($object->name);
            $object->save();
            if ($object->isFolder()) {
                $newChild = $object->childPath();
                $ids = DiskObject::query()->where('path', 'like', self::likePrefix($oldChild))->pluck('id');
                /* Переписываем начало path у всего внутри; диск тоже меняется. */
                foreach ($ids->chunk(500) as $chunk) {
                    DB::update('update disk_objects set storage_id = ?, path = ? || substr(path, ?) where id in ('.$chunk->implode(',').')', [$target->storage_id, $newChild, strlen($oldChild) + 1]);
                }
                DiskRight::query()->whereIn('object_id', $ids->push($object->id))->update(['storage_id' => $target->storage_id]);
            } else {
                DiskRight::query()->where('object_id', $object->id)->update(['storage_id' => $target->storage_id]);
            }

            return $object->refresh();
        });
    }

    public static function copy(DiskObject $object, DiskObject $target, ?int $by): DiskObject
    {
        abort_if($object->isFolder() && self::isInside($object, $target), 422, 'Нельзя скопировать папку в саму себя');

        return DB::transaction(function () use ($object, $target, $by) {
            $copy = self::copyOne($object, $target, $by, self::freeName($target, $object->name));
            if ($object->isFolder()) {
                $map = [$object->id => $copy];
                $children = DiskObject::query()->where('path', 'like', self::likePrefix($object->childPath()))->whereNull('deleted_at')
                    ->orderByRaw('length(path)')->orderBy('id')->get();
                foreach ($children as $child) {
                    $parent = $map[$child->parent_id] ?? null;
                    if ($parent) {
                        $map[$child->id] = self::copyOne($child, $parent, $by, $child->name);
                    }
                }
            }

            return $copy;
        });
    }

    private static function copyOne(DiskObject $object, DiskObject $parent, ?int $by, string $name): DiskObject
    {
        $copy = DiskObject::query()->create([
            'storage_id' => $parent->storage_id, 'parent_id' => $parent->id, 'path' => $parent->childPath(), 'type' => $object->type,
            'name' => $name, 'search' => self::searchKey($name), 'size' => $object->size, 'mime' => $object->mime,
            'created_by' => $by, 'updated_by' => $by,
        ]);
        if (! $object->isFolder() && ($version = DiskVersion::query()->find($object->version_id))) {
            self::addVersion($copy, ['path' => $version->path, 'sha256' => $version->sha256, 'size' => $version->size, 'remote' => $version->remote], (string) $version->mime, $by);
        }

        return $copy;
    }

    public static function trash(DiskObject $object, ?int $by): void
    {
        DB::transaction(function () use ($object, $by) {
            $now = now();
            if ($object->isFolder()) {
                DiskObject::query()->where('path', 'like', self::likePrefix($object->childPath()))->whereNull('deleted_at')
                    ->update(['deleted_at' => $now, 'deleted_by' => $by, 'trashed_with' => $object->id]);
            }
            $object->forceFill(['deleted_at' => $now, 'deleted_by' => $by, 'trashed_with' => null])->save();
        });
    }

    public static function restore(DiskObject $object, ?int $by): DiskObject
    {
        return DB::transaction(function () use ($object, $by) {
            $parent = DiskObject::query()->find($object->parent_id);
            if (! $parent || $parent->deleted_at) {
                /* Папки, где лежал, уже нет — в корень диска. */
                $parent = DiskObject::query()->findOrFail(DiskStorage::query()->findOrFail($object->storage_id)->root_id);
                if ($parent->id !== (int) $object->parent_id) {
                    $object->forceFill(['deleted_at' => null])->save();
                    $object = self::move($object, $parent, $by);
                }
            }
            $name = self::freeName($parent, $object->name, $object->id);
            $object->forceFill(['deleted_at' => null, 'deleted_by' => null, 'trashed_with' => null, 'name' => $name, 'search' => self::searchKey($name)])->save();
            DiskObject::query()->where('trashed_with', $object->id)->update(['deleted_at' => null, 'deleted_by' => null, 'trashed_with' => null]);

            return $object;
        });
    }

    /** Удалить навсегда: папку со всем внутри, версии, ссылки, права. */
    public static function destroy(DiskObject $object): void
    {
        $paths = [];
        DB::transaction(function () use ($object, &$paths) {
            $ids = self::subtree($object)->pluck('id');
            foreach ($ids->chunk(500) as $chunk) {
                $paths = array_merge($paths, DiskVersion::query()->whereIn('object_id', $chunk)->pluck('path')->all());
                DiskRight::query()->whereIn('object_id', $chunk)->delete();
                DB::table('disk_links')->whereIn('object_id', $chunk)->delete();
                DiskVersion::query()->whereIn('object_id', $chunk)->delete();
                DiskObject::query()->whereIn('id', $chunk)->delete();
            }
        });
        self::release($paths);
    }

    /** Чистка корзины старше TRASH_DAYS (планировщик). */
    public static function purgeTrash(): int
    {
        $count = 0;
        DiskObject::query()->whereNotNull('deleted_at')->whereNull('trashed_with')->where('deleted_at', '<', now()->subDays(self::TRASH_DAYS))
            ->orderBy('id')->limit(500)->get()->each(function (DiskObject $one) use (&$count) {
                self::destroy($one);
                $count++;
            });
        /* Брошенные загрузки по частям. */
        foreach (DB::table('disk_uploads')->where('updated_at', '<', now()->subDay())->get() as $upload) {
            Storage::disk('local')->delete('disk-uploads/'.$upload->token);
            DB::table('disk_uploads')->where('id', $upload->id)->delete();
        }

        return $count;
    }

    /** Корень диска. */
    public static function root(DiskStorage $storage): DiskObject
    {
        return DiskObject::query()->findOrFail($storage->root_id);
    }

    public static function token(): string
    {
        return Str::random(32);
    }
}
