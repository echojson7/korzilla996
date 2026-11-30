<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\DiskLink;
use App\Models\DiskObject;
use App\Models\DiskRight;
use App\Models\DiskStorage;
use App\Models\DiskVersion;
use App\Models\User;
use App\Support\Access;
use App\Support\Disk;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Раздел «Диск» (см. App\Support\Disk): диски, папки, файлы, загрузка
 * (в том числе по частям — для больших файлов), предпросмотр, версии,
 * корзина, доступ, внешние ссылки, поиск, вложения чатов и задач.
 * Внешние ссылки открываются без входа — DiskPublicController.
 */
class DiskController extends Controller
{
    /** Часть загрузки по частям, байт (меньше лимита PHP на запрос). */
    public const CHUNK = 8 * 1024 * 1024;

    /** Один файл обычной загрузкой, КБ. */
    public const FILE_KB = 49 * 1024;

    /* ---------- Диски ---------- */

    public function home(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $storages = array_map(fn ($one) => $this->storage($one['storage'], $one['level'], $me), Disk::visibleStorages($me));

        return response()->json(['data' => [
            'storages' => $storages,
            'shared' => Disk::sharedWithMe($me)->count(),
            'canGroups' => Access::allows($me, 'disk', 'groups', 'all'),
            'canLinks' => Access::allows($me, 'disk', 'links', 'all'),
            'canManage' => Disk::canManage($me),
            'chunk' => self::CHUNK,
        ]]);
    }

    public function storeGroup(Request $request): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Access::allows($me, 'disk', 'groups', 'all'), 403, 'Нет права создавать диски групп');
        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'members' => ['array', 'max:500'], 'members.*' => ['integer']]);
        $storage = Disk::makeStorage(['kind' => 'group', 'name' => Disk::cleanName($data['name']) ?: 'Группа', 'created_by' => $me->id]);
        Disk::grant($storage, null, 'user', (string) $me->id, 'full', $me->id);
        foreach (User::query()->whereIn('id', $data['members'] ?? [])->where('id', '!=', $me->id)->pluck('id') as $id) {
            Disk::grant($storage, null, 'user', (string) $id, 'edit', $me->id);
        }

        return response()->json(['data' => $this->storage($storage, 3, $me)], 201);
    }

    public function updateStorage(Request $request, DiskStorage $storage): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(in_array($storage->kind, ['group', 'common'], true) && Disk::level($me, $storage) >= 3, 403, 'Переименовать диск нельзя');
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $storage->name = Disk::cleanName($data['name']) ?: $storage->name;
        $storage->save();
        DiskObject::query()->whereKey($storage->root_id)->update(['name' => $storage->name, 'search' => Disk::searchKey($storage->name)]);

        return response()->json(['data' => $this->storage($storage, 3, $me)]);
    }

    public function destroyStorage(Request $request, DiskStorage $storage): Response
    {
        $me = $this->me($request);
        abort_unless($storage->kind === 'group' && Disk::level($me, $storage) >= 3, 403, 'Удалить можно только диск группы');
        Disk::destroy(Disk::root($storage));
        $storage->delete();

        return response()->noContent();
    }

    /* ---------- Папки ---------- */

    public function folder(Request $request, DiskObject $object): JsonResponse
    {
        $me = $this->me($request);
        abort_unless($object->isFolder() && ! $object->deleted_at, 404, 'Папки нет');
        [$storage, $level] = $this->see($object, $me);
        $children = DiskObject::query()->where('parent_id', $object->id)->whereNull('deleted_at')
            ->orderByRaw("type = 'file'")->orderBy('search')->limit(5000)->get();
        $direct = Disk::directLevels($me, $storage, $children->pluck('id')->all());
        $linked = DiskLink::query()->whereIn('object_id', $children->pluck('id'))->pluck('object_id')->flip();
        $shared = DiskRight::query()->whereIn('object_id', $children->pluck('id'))->pluck('object_id')->flip();

        return response()->json(['data' => [
            'folder' => $this->object($object, $level),
            'storage' => $this->storage($storage, Disk::level($me, $storage), $me),
            'crumbs' => $this->crumbs($object, $storage, $me),
            'items' => $children->map(fn (DiskObject $one) => $this->object($one, max($level, $direct[$one->id] ?? 0), isset($linked[$one->id]), isset($shared[$one->id])))->values(),
        ]]);
    }

    public function storeFolder(Request $request, DiskObject $object): JsonResponse
    {
        $me = $this->me($request);
        $this->need($object, $me, 2);
        $data = $request->validate(['name' => ['required', 'string', 'max:250'], 'reuse' => ['boolean']]);
        $name = Disk::cleanName($data['name']);
        abort_if($name === '', 422, 'Пустое имя папки');
        /* reuse — для загрузки папки: такая уже есть — кладём в неё. */
        $same = Disk::child($object, $name);
        if ($same && $same->isFolder() && ($data['reuse'] ?? false)) {
            return response()->json(['data' => $this->object($same, 2)]);
        }
        $folder = Disk::makeFolder($object, Disk::freeName($object, $name), $me->id);
        $object->touch();

        return response()->json(['data' => $this->object($folder, 2)], 201);
    }

    /* ---------- Загрузка ---------- */

    public function upload(Request $request, DiskObject $object): JsonResponse
    {
        $me = $this->me($request);
        $this->need($object, $me, 2);
        abort_unless($object->isFolder(), 422, 'Загружать можно только в папку');
        $request->validate([
            'files' => ['required', 'array', 'max:50'], 'files.*' => ['file', 'max:'.self::FILE_KB],
            'mode' => ['nullable', 'in:version,copy'],
        ], ['files.*.max' => 'Файл больше 49 МБ — загрузите по частям']);
        $files = $request->file('files');
        abort_unless(Disk::enoughSpace(collect($files)->sum(fn (UploadedFile $one) => $one->getSize())), 507, 'На сервере кончается место');
        $saved = collect($files)->map(fn (UploadedFile $upload) => $this->object(
            Disk::putFile($object, $upload->getClientOriginalName() ?: 'файл', $upload->getRealPath(), $me->id, $request->input('mode', 'version') === 'version', $upload->getMimeType()), 2,
        ));

        return response()->json(['data' => $saved], 201);
    }

    /** Начать загрузку по частям. */
    public function startUpload(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $data = $request->validate(['folder_id' => ['required', 'integer'], 'name' => ['required', 'string', 'max:250'], 'size' => ['required', 'integer', 'min:0'], 'mode' => ['nullable', 'in:version,copy']]);
        $folder = DiskObject::query()->findOrFail($data['folder_id']);
        $this->need($folder, $me, 2);
        abort_unless(Disk::enoughSpace((int) $data['size'] * 2), 507, 'На сервере не хватит места для такого файла');
        $token = Disk::token();
        DB::table('disk_uploads')->insert([
            'token' => $token, 'user_id' => $me->id, 'folder_id' => $folder->id, 'name' => $data['name'], 'size' => $data['size'],
            'received' => 0, 'replace_id' => ($data['mode'] ?? 'version') === 'version' ? 1 : 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        Storage::disk('local')->makeDirectory('disk-uploads');
        touch(Storage::disk('local')->path('disk-uploads/'.$token));

        return response()->json(['data' => ['token' => $token, 'chunk' => self::CHUNK]], 201);
    }

    /** Очередная часть (тело запроса — байты). Последняя часть возвращает файл. */
    public function chunk(Request $request, string $token): JsonResponse
    {
        $me = $this->me($request);
        $upload = DB::table('disk_uploads')->where('token', $token)->where('user_id', $me->id)->first();
        abort_unless($upload, 404, 'Загрузка не найдена');
        $offset = (int) $request->query('offset', 0);
        abort_unless($offset === (int) $upload->received, 409, 'Части пришли не по порядку');
        $path = Storage::disk('local')->path('disk-uploads/'.$token);
        $in = $request->getContent(true);
        $out = fopen($path, 'ab');
        $written = stream_copy_to_stream($in, $out, self::CHUNK + 1);
        fclose($out);
        $received = $offset + (int) $written;
        abort_if($received > $upload->size, 422, 'Пришло больше, чем объявлено');
        DB::table('disk_uploads')->where('id', $upload->id)->update(['received' => $received, 'updated_at' => now()]);
        if ($received < $upload->size) {
            return response()->json(['data' => ['received' => $received]]);
        }
        $folder = DiskObject::query()->findOrFail($upload->folder_id);
        $this->need($folder, $me, 2);
        try {
            $object = Disk::putFile($folder, $upload->name, $path, $me->id, (bool) $upload->replace_id);
        } finally {
            @unlink($path);
            DB::table('disk_uploads')->where('id', $upload->id)->delete();
        }

        return response()->json(['data' => ['received' => $received, 'object' => $this->object($object, 2)]]);
    }

    /* ---------- Файл ---------- */

    public function show(Request $request, DiskObject $object): JsonResponse
    {
        $me = $this->me($request);
        [$storage, $level] = $this->see($object, $me);
        $out = $this->object($object, $level);
        $out['crumbs'] = $this->crumbs($object, $storage, $me);
        $out['storage'] = $this->storage($storage, Disk::level($me, $storage), $me);
        if (! $object->isFolder()) {
            $out['versions'] = DiskVersion::query()->where('object_id', $object->id)->orderByDesc('id')->get()
                ->map(fn (DiskVersion $one) => ['id' => $one->id, 'size' => (int) $one->size, 'userId' => $one->user_id, 'createdAt' => $one->created_at?->toIso8601String(), 'current' => $one->id === (int) $object->version_id])->values();
        } else {
            $out['stats'] = Disk::subtree($object, false)->where('type', 'file')->selectRaw('count(*) as files, coalesce(sum(size), 0) as bytes')->first();
        }
        $out['links'] = $level >= 2 ? DiskLink::query()->where('object_id', $object->id)->orderByDesc('id')->get()->map(fn ($one) => $this->link($one))->values() : [];

        return response()->json(['data' => $out]);
    }

    public function download(Request $request, DiskObject $object): StreamedResponse|BinaryFileResponse
    {
        $me = $this->me($request);
        $this->see($object, $me);
        if ($object->isFolder()) {
            return $this->zip($object);
        }
        $version = Disk::ensureContent(DiskVersion::query()->where('object_id', $object->id)->findOrFail($request->integer('version') ?: $object->version_id));

        return self::send($version->path, $object->name, (string) $version->mime, ! $request->boolean('download'));
    }

    /** Отдать файл: картинки, PDF, видео и звук — в браузере, остальное — скачать. */
    public static function send(string $path, string $name, string $mime, bool $inline): StreamedResponse|BinaryFileResponse
    {
        abort_unless(Storage::disk('local')->exists($path), 404, 'Файла нет в хранилище');
        $safe = (bool) preg_match('~^(image/(jpeg|png|gif|webp|avif|bmp)|application/pdf|video/|audio/|text/plain)~', $mime);
        $inline = $inline && $safe;
        $response = response()->file(Storage::disk('local')->path($path), [
            'Content-Type' => $inline ? $mime.(str_starts_with($mime, 'text/') ? '; charset=utf-8' : '') : 'application/octet-stream',
            'Cache-Control' => 'private, max-age=604800',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'; sandbox",
        ]);
        $response->setContentDisposition($inline ? 'inline' : 'attachment', $name, \Illuminate\Support\Str::ascii($name) ?: 'file');

        return $response;
    }

    /** Папка архивом ZIP (до 2 ГБ). */
    public function zip(DiskObject $folder): BinaryFileResponse
    {
        $files = Disk::subtree($folder, false)->where('type', 'file')->get();
        abort_if($files->sum('size') > 2 * 1024 ** 3, 422, 'Папка больше 2 ГБ — скачайте по частям');
        abort_unless(Disk::enoughSpace((int) $files->sum('size')), 507, 'На сервере не хватит места собрать архив');
        $names = DiskObject::query()->whereIn('id', Disk::subtree($folder, false)->where('type', 'folder')->pluck('id'))->pluck('name', 'id');
        $versions = DiskVersion::query()->whereIn('id', $files->pluck('version_id'))->get()
            ->mapWithKeys(fn (DiskVersion $one) => [$one->id => Disk::ensureContent($one)->path]);
        $tmp = tempnam(sys_get_temp_dir(), 'k996zip');
        $zip = new \ZipArchive;
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        $base = strlen($folder->childPath());
        foreach ($files as $file) {
            $rel = array_map(fn ($id) => $names[$id] ?? '', array_filter(explode('/', substr($file->path, $base))));
            $path = $versions[$file->version_id] ?? null;
            if ($path && Storage::disk('local')->exists($path)) {
                $zip->addFile(Storage::disk('local')->path($path), implode('/', [...$rel, $file->name]));
            }
        }
        if (! $zip->numFiles) {
            $zip->addEmptyDir($folder->name);
        }
        $zip->close();

        return response()->download($tmp, $folder->name.'.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    /** Предпросмотр документов Office: PDF через LibreOffice, хранится до удаления файла. */
    public function preview(Request $request, DiskObject $object): StreamedResponse|BinaryFileResponse
    {
        $me = $this->me($request);
        $this->see($object, $me);
        $version = DiskVersion::query()->findOrFail($object->version_id);
        $ext = mb_strtolower(pathinfo($object->name, PATHINFO_EXTENSION));
        abort_unless(in_array($ext, ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf', 'csv'], true), 422, 'Для этого файла предпросмотра нет');
        abort_if($version->size > 40 * 1024 * 1024, 422, 'Файл слишком большой для предпросмотра — скачайте его');
        $version = Disk::ensureContent($version);
        $disk = Storage::disk('local');
        $pdf = 'disk-preview/'.basename($version->path).'.pdf';
        if (! $disk->exists($pdf)) {
            $disk->makeDirectory('disk-preview');
            $work = sys_get_temp_dir().'/k996-prev-'.bin2hex(random_bytes(4));
            @mkdir($work);
            $src = $work.'/doc.'.$ext;
            copy($disk->path($version->path), $src);
            $profile = $work.'/lo';
            $result = Process::timeout(120)->env(['HOME' => sys_get_temp_dir()])->run([
                self::office(), '-env:UserInstallation=file://'.$profile, '--headless', '--norestore', '--convert-to', 'pdf', '--outdir', $work, $src,
            ]);
            $ok = $result->successful() && is_file($work.'/doc.pdf');
            if ($ok) {
                rename($work.'/doc.pdf', $disk->path($pdf));
            }
            Process::run(['rm', '-rf', $work]);
            abort_unless($ok, 422, 'Не получилось показать документ — скачайте его');
        }

        return self::send($pdf, pathinfo($object->name, PATHINFO_FILENAME).'.pdf', 'application/pdf', true);
    }

    /** Миниатюра картинки 360px (WebP), хранится по хешу. */
    public function thumb(Request $request, DiskObject $object): StreamedResponse|BinaryFileResponse
    {
        $me = $this->me($request);
        $this->see($object, $me);
        $version = DiskVersion::query()->findOrFail($object->version_id);
        abort_unless(preg_match('~^image/(jpeg|png|gif|webp|bmp|avif)~', (string) $version->mime), 404);
        /* Ещё не скачанный из Битрикс24 файл миниатюрой не тянем: папка с сотней фото скачала бы всё. */
        abort_if($version->path === '', 404);
        $disk = Storage::disk('local');
        $thumb = 'disk-thumbs/'.basename($version->path).'.webp';
        if (! $disk->exists($thumb)) {
            abort_if($version->size > 60 * 1024 * 1024, 404);
            $disk->makeDirectory('disk-thumbs');
            try {
                $image = new \Imagick($disk->path($version->path).'[0]');
                $image->autoOrient();
                $image->thumbnailImage(360, 360, true);
                $image->setImageFormat('webp');
                $image->setImageCompressionQuality(78);
                $image->stripImage();
                $disk->put($thumb, $image->getImageBlob());
                $image->clear();
            } catch (\Throwable) {
                abort(404);
            }
        }

        return self::send($thumb, 'thumb.webp', 'image/webp', true);
    }

    public function update(Request $request, DiskObject $object): JsonResponse
    {
        $me = $this->me($request);
        abort_if(! $object->parent_id, 422, 'Корень диска переименовывается в настройках диска');
        $level = $this->need($object, $me, 2);
        $data = $request->validate(['name' => ['required', 'string', 'max:250']]);
        $name = Disk::cleanName($data['name']);
        abort_if($name === '', 422, 'Пустое имя');
        $same = Disk::child(DiskObject::query()->findOrFail($object->parent_id), $name);
        abort_if($same && $same->id !== $object->id, 422, 'В папке уже есть «'.$same->name.'»');
        $object->forceFill(['name' => $name, 'search' => Disk::searchKey($name), 'updated_by' => $me->id])->save();

        return response()->json(['data' => $this->object($object, $level)]);
    }

    /** Перенести или скопировать несколько объектов в папку. */
    public function move(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $data = $request->validate(['ids' => ['required', 'array', 'max:500'], 'ids.*' => ['integer'], 'target_id' => ['required', 'integer'], 'copy' => ['boolean']]);
        $target = DiskObject::query()->findOrFail($data['target_id']);
        abort_unless($target->isFolder() && ! $target->deleted_at, 422, 'Нужна папка');
        $this->need($target, $me, 2);
        $copy = (bool) ($data['copy'] ?? false);
        $objects = DiskObject::query()->whereIn('id', $data['ids'])->whereNull('deleted_at')->whereNotNull('parent_id')->get();
        $size = 0;
        foreach ($objects as $one) {
            $this->need($one, $me, $copy ? 1 : 2);
        }
        $out = $objects->map(fn (DiskObject $one) => $this->object($copy ? Disk::copy($one, $target, $me->id) : Disk::move($one, $target, $me->id), 2));

        return response()->json(['data' => $out->values()]);
    }

    public function trash(Request $request): Response
    {
        $me = $this->me($request);
        $data = $request->validate(['ids' => ['required', 'array', 'max:500'], 'ids.*' => ['integer']]);
        $objects = DiskObject::query()->whereIn('id', $data['ids'])->whereNull('deleted_at')->whereNotNull('parent_id')->get();
        foreach ($objects as $one) {
            $this->need($one, $me, 2);
        }
        $objects->each(fn (DiskObject $one) => Disk::trash($one, $me->id));

        return response()->noContent();
    }

    /* ---------- Корзина ---------- */

    public function trashList(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $ids = collect(Disk::visibleStorages($me))->filter(fn ($one) => $one['level'] >= 2)->map(fn ($one) => $one['storage']->id);
        $storage = $request->integer('storage');
        $query = DiskObject::query()->whereIn('storage_id', $storage ? $ids->intersect([$storage]) : $ids)
            ->whereNotNull('deleted_at')->whereNull('trashed_with')->orderByDesc('deleted_at')->limit(1000);
        $rows = $query->get();
        $names = DiskStorage::query()->whereIn('id', $rows->pluck('storage_id'))->pluck('name', 'id');
        $folders = DiskObject::query()->whereIn('id', $rows->pluck('parent_id'))->pluck('name', 'id');

        return response()->json(['data' => $rows->map(fn (DiskObject $one) => $this->object($one, 2) + [
            'storageName' => $names[$one->storage_id] ?? '', 'parentName' => $folders[$one->parent_id] ?? '',
            'deletedAt' => $one->deleted_at?->toIso8601String(), 'deletedBy' => $one->deleted_by,
            'purgeAt' => $one->deleted_at?->copy()->addDays(Disk::TRASH_DAYS)->toIso8601String(),
        ])->values()]);
    }

    public function restore(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $objects = $this->trashed($request, $me);

        return response()->json(['data' => $objects->map(fn (DiskObject $one) => $this->object(Disk::restore($one, $me->id), 2))->values()]);
    }

    public function forget(Request $request): Response
    {
        $me = $this->me($request);
        $this->trashed($request, $me)->each(fn (DiskObject $one) => Disk::destroy($one));

        return response()->noContent();
    }

    private function trashed(Request $request, User $me)
    {
        $data = $request->validate(['ids' => ['required', 'array', 'max:1000'], 'ids.*' => ['integer']]);
        $objects = DiskObject::query()->whereIn('id', $data['ids'])->whereNotNull('deleted_at')->whereNull('trashed_with')->get();
        foreach ($objects as $one) {
            abort_unless(Disk::level($me, DiskStorage::query()->findOrFail($one->storage_id)) >= 2, 403, 'Нет доступа к корзине этого диска');
        }

        return $objects;
    }

    /* ---------- Версии ---------- */

    public function restoreVersion(Request $request, DiskVersion $version): JsonResponse
    {
        $me = $this->me($request);
        $object = DiskObject::query()->findOrFail($version->object_id);
        $this->need($object, $me, 2);
        Disk::addVersion($object, ['path' => $version->path, 'sha256' => $version->sha256, 'size' => $version->size, 'remote' => $version->remote], (string) $version->mime, $me->id);

        return response()->json(['data' => $this->object($object->refresh(), 2)]);
    }

    public function destroyVersion(Request $request, DiskVersion $version): Response
    {
        $me = $this->me($request);
        $object = DiskObject::query()->findOrFail($version->object_id);
        $this->need($object, $me, 2);
        abort_if($version->id === (int) $object->version_id, 422, 'Текущую версию удалить нельзя');
        $version->delete();
        Disk::release([$version->path]);

        return response()->noContent();
    }

    /* ---------- Доступ ---------- */

    public function rights(Request $request, DiskObject $object): JsonResponse
    {
        $me = $this->me($request);
        $this->need($object, $me, 3);
        $storage = DiskStorage::query()->findOrFail($object->storage_id);

        return response()->json(['data' => $this->rightsOf($object, $storage)]);
    }

    /** Заменить права, выданные прямо на этот объект (для корня — на весь диск). */
    public function saveRights(Request $request, DiskObject $object): JsonResponse
    {
        $me = $this->me($request);
        $this->need($object, $me, 3);
        $storage = DiskStorage::query()->findOrFail($object->storage_id);
        $data = $request->validate([
            'rights' => ['present', 'array', 'max:300'],
            'rights.*.subject' => ['required', 'in:user,dept,role,all'],
            'rights.*.id' => ['nullable'],
            'rights.*.level' => ['required', 'in:read,edit,full'],
        ]);
        $objectId = $object->id === (int) $storage->root_id ? null : $object->id;
        DB::transaction(function () use ($data, $storage, $objectId, $me) {
            DiskRight::query()->where('storage_id', $storage->id)->where('object_id', $objectId)->delete();
            foreach ($data['rights'] as $one) {
                $id = $one['subject'] === 'all' ? '' : (string) ($one['id'] ?? '');
                if ($one['subject'] !== 'all' && $id === '') {
                    continue;
                }
                Disk::grant($storage, $objectId, $one['subject'], $id, $one['level'], $me->id);
            }
            /* Свой личный диск: себя не записываем — владелец и так всё может. */
            if ($storage->kind === 'user') {
                DiskRight::query()->where('storage_id', $storage->id)->where('subject', 'user')->where('subject_id', (string) $storage->user_id)->delete();
            }
        });

        return response()->json(['data' => $this->rightsOf($object, $storage)]);
    }

    private function rightsOf(DiskObject $object, DiskStorage $storage): array
    {
        $isRoot = $object->id === (int) $storage->root_id;
        $ancestors = $object->ancestorIds();
        $rows = DiskRight::query()->where('storage_id', $storage->id)
            ->where(fn ($q) => $q->whereNull('object_id')->orWhereIn('object_id', [...$ancestors, $object->id]))->get();
        $map = fn (DiskRight $one) => ['subject' => $one->subject, 'id' => $one->subject_id, 'level' => $one->level];
        $own = $rows->filter(fn ($one) => $isRoot ? $one->object_id === null : (int) $one->object_id === $object->id);
        $inherited = $rows->reject(fn ($one) => $isRoot ? $one->object_id === null : (int) $one->object_id === $object->id);

        return [
            'own' => $own->map($map)->values(),
            'inherited' => $inherited->map($map)->values(),
            'owner' => $storage->kind === 'user' ? (int) $storage->user_id : null,
            'departments' => Department::query()->orderBy('name')->get(['id', 'name']),
            'roles' => DB::table('roles')->orderBy('id')->get(['key', 'title']),
        ];
    }

    /* ---------- Внешние ссылки ---------- */

    public function storeLink(Request $request, DiskObject $object): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Access::allows($me, 'disk', 'links', 'all'), 403, 'Нет права давать внешние ссылки');
        $this->need($object, $me, 2);
        $data = $request->validate(['password' => ['nullable', 'string', 'max:100'], 'days' => ['nullable', 'integer', 'min:1', 'max:3650']]);
        $link = DiskLink::query()->create([
            'object_id' => $object->id, 'token' => Disk::token(), 'created_by' => $me->id,
            'password' => ($data['password'] ?? '') !== '' ? Hash::make($data['password']) : null,
            'expires_at' => ($data['days'] ?? null) ? now()->addDays((int) $data['days']) : null,
        ]);

        return response()->json(['data' => $this->link($link)], 201);
    }

    public function destroyLink(Request $request, DiskLink $link): Response
    {
        $me = $this->me($request);
        $this->need(DiskObject::query()->findOrFail($link->object_id), $me, 2);
        $link->delete();

        return response()->noContent();
    }

    private function link(DiskLink $link): array
    {
        return [
            'id' => $link->id, 'url' => url('s/'.$link->token), 'password' => $link->password !== null,
            'expiresAt' => $link->expires_at?->toIso8601String(), 'downloads' => (int) $link->downloads,
            'createdBy' => $link->created_by, 'createdAt' => $link->created_at?->toIso8601String(),
        ];
    }

    /* ---------- Общие со мной, поиск ---------- */

    public function shared(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $rows = Disk::sharedWithMe($me);
        $owners = DiskStorage::query()->whereIn('id', $rows->pluck('object.storage_id'))->pluck('user_id', 'id');

        return response()->json(['data' => $rows->map(fn ($one) => $this->object($one['object'], $one['level']) + ['ownerId' => $owners[$one['object']->storage_id] ?? null])->values()]);
    }

    public function search(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $q = Disk::searchKey(trim((string) $request->query('q')));
        if (mb_strlen($q) < 2) {
            return response()->json(['data' => []]);
        }
        $full = collect(Disk::visibleStorages($me));
        $shared = Disk::sharedWithMe($me);
        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $q).'%';
        $rows = DiskObject::query()->whereNull('deleted_at')->whereNotNull('parent_id')->where('search', 'like', $like)
            ->where(function ($w) use ($full, $shared) {
                $w->whereIn('storage_id', $full->filter(fn ($one) => $one['level'] > 0)->map(fn ($one) => $one['storage']->id)->values());
                foreach ($shared as $one) {
                    $w->orWhere('id', $one['object']->id)->orWhere(fn ($q) => $q->where('storage_id', $one['object']->storage_id)->where('path', 'like', Disk::likePrefix($one['object']->childPath())));
                }
            })->orderByRaw("type = 'file'")->orderByDesc('updated_at')->limit(200)->get();
        $levels = $full->mapWithKeys(fn ($one) => [$one['storage']->id => $one['level']]);
        $names = DiskStorage::query()->whereIn('id', $rows->pluck('storage_id'))->pluck('name', 'id');
        $folders = DiskObject::query()->whereIn('id', $rows->pluck('parent_id'))->pluck('name', 'id');

        return response()->json(['data' => $rows->map(fn (DiskObject $one) => $this->object($one, $levels[$one->storage_id] ?? 1) + [
            'storageName' => $names[$one->storage_id] ?? '', 'parentName' => $folders[$one->parent_id] ?? '',
        ])->values()]);
    }

    /** Папки для выбора «куда перенести»: дети папки (только папки). */
    public function folders(Request $request, DiskObject $object): JsonResponse
    {
        $me = $this->me($request);
        [, $level] = $this->see($object, $me);
        $rows = DiskObject::query()->where('parent_id', $object->id)->where('type', 'folder')->whereNull('deleted_at')->orderBy('search')->limit(2000)->get();
        $has = DiskObject::query()->whereIn('parent_id', $rows->pluck('id'))->where('type', 'folder')->whereNull('deleted_at')->distinct()->pluck('parent_id')->flip();

        return response()->json(['data' => $rows->map(fn ($one) => ['id' => $one->id, 'name' => $one->name, 'level' => Disk::levelName($level), 'hasChildren' => isset($has[$one->id])])->values()]);
    }

    /* ---------- Вложения чатов и задач ---------- */

    public function attachments(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $kind = $request->query('kind') === 'tasks' ? 'tasks' : 'chats';
        $q = trim((string) $request->query('q'));
        $page = max(1, $request->integer('page', 1));
        if ($kind === 'chats') {
            $query = DB::table('message_files as f')->join('messages as m', 'm.id', '=', 'f.message_id')->join('chats as c', 'c.id', '=', 'm.chat_id')
                ->whereNull('m.deleted_at')
                ->whereIn('m.chat_id', DB::table('chat_members')->where('user_id', $me->id)->select('chat_id'))
                ->select(['f.id', 'f.name', 'f.size', 'f.mime', 'f.created_at', 'm.user_id', 'm.chat_id as owner_id', 'c.title as owner_title', 'c.type as owner_type']);
            if ($request->query('mine')) {
                $query->where('m.user_id', $me->id);
            }
        } else {
            $query = DB::table('task_files as f')->join('tasks as t', 't.id', '=', 'f.task_id')
                ->whereIn('f.task_id', $this->myTasks($me))
                ->select(['f.id', 'f.name', 'f.size', 'f.mime', 'f.created_at', 'f.user_id', 't.id as owner_id', 't.title as owner_title', DB::raw("'task' as owner_type")]);
            if ($request->query('mine')) {
                $query->where('f.user_id', $me->id);
            }
        }
        if ($q !== '') {
            $query->where('f.name', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $q).'%');
        }
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('f.id')->forPage($page, 60)->get();

        return response()->json(['data' => ['total' => $total, 'rows' => $rows->map(fn ($one) => [
            'id' => (int) $one->id, 'name' => $one->name, 'size' => (int) $one->size, 'mime' => $one->mime, 'ext' => mb_strtolower(pathinfo($one->name, PATHINFO_EXTENSION)),
            'createdAt' => $one->created_at ? \Illuminate\Support\Carbon::parse($one->created_at)->toIso8601String() : null, 'userId' => $one->user_id,
            'ownerId' => (int) $one->owner_id, 'ownerTitle' => $one->owner_title, 'ownerType' => $one->owner_type,
            'url' => $kind === 'chats' ? 'messenger/files/'.$one->id : 'task-files/'.$one->id,
        ])->values()]]);
    }

    /** Сохранить вложение чата или задачи себе на диск (копия). */
    public function saveAttachment(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $data = $request->validate(['kind' => ['required', 'in:chats,tasks'], 'id' => ['required', 'integer'], 'folder_id' => ['nullable', 'integer']]);
        if ($data['kind'] === 'chats') {
            $file = DB::table('message_files as f')->join('messages as m', 'm.id', '=', 'f.message_id')->where('f.id', $data['id'])->whereNull('m.deleted_at')
                ->whereIn('m.chat_id', DB::table('chat_members')->where('user_id', $me->id)->select('chat_id'))->first(['f.name', 'f.path', 'f.mime']);
        } else {
            $file = DB::table('task_files as f')->where('f.id', $data['id'])
                ->whereIn('f.task_id', $this->myTasks($me))->first(['f.name', 'f.path', 'f.mime']);
        }
        abort_unless($file && Storage::disk('local')->exists($file->path), 404, 'Файл не найден');
        $folder = ($data['folder_id'] ?? null) ? DiskObject::query()->findOrFail($data['folder_id']) : Disk::root(Disk::personal($me));
        $this->need($folder, $me, 2);
        $object = Disk::putFile($folder, $file->name, Storage::disk('local')->path($file->path), $me->id, false, $file->mime);

        return response()->json(['data' => $this->object($object, 2)], 201);
    }

    /* ---------- Внутреннее ---------- */

    /** Задачи, где сотрудник участник, постановщик или исполнитель. */
    private function myTasks(User $me)
    {
        return DB::table('tasks')->where('creator_id', $me->id)->orWhere('responsible_id', $me->id)->select('id')
            ->union(DB::table('task_members')->where('user_id', $me->id)->select('task_id'));
    }

    private function me(Request $request): User
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user && $user->is_active, 401);
        abort_unless(Disk::canUse($user), 403, 'Диск для вашей роли закрыт');

        return $user;
    }

    /** @return array{0: DiskStorage, 1: int} */
    private function see(DiskObject $object, User $me): array
    {
        $storage = DiskStorage::query()->findOrFail($object->storage_id);
        $level = Disk::level($me, $storage, $object);
        abort_unless($level > 0, 403, 'Нет доступа');
        abort_if($object->deleted_at && $level < 2, 404, 'Удалено');

        return [$storage, $level];
    }

    private function need(DiskObject $object, User $me, int $level): int
    {
        [, $have] = $this->see($object, $me);
        abort_unless($have >= $level, 403, $level >= 3 ? 'Раздавать доступ может только тот, у кого полный доступ' : 'Только чтение: менять здесь нельзя');
        abort_if($level >= 2 && $object->deleted_at, 422, 'Объект в корзине');

        return $have;
    }

    private function storage(DiskStorage $storage, int $level, User $me): array
    {
        return [
            'id' => $storage->id, 'kind' => $storage->kind, 'name' => $storage->kind === 'user' && (int) $storage->user_id === $me->id ? 'Мой диск' : $storage->name,
            'rootId' => (int) $storage->root_id, 'level' => Disk::levelName($level), 'userId' => $storage->user_id, 'departmentId' => $storage->department_id,
        ];
    }

    private function object(DiskObject $object, int $level, bool $linked = false, bool $shared = false): array
    {
        return [
            'id' => $object->id, 'type' => $object->type, 'name' => $object->name, 'size' => (int) $object->size, 'mime' => $object->mime,
            'ext' => $object->isFolder() ? '' : mb_strtolower(pathinfo($object->name, PATHINFO_EXTENSION)),
            'parentId' => $object->parent_id, 'storageId' => $object->storage_id, 'createdBy' => $object->created_by, 'updatedBy' => $object->updated_by,
            'createdAt' => $object->created_at?->toIso8601String(), 'updatedAt' => $object->updated_at?->toIso8601String(),
            'versionId' => $object->version_id, 'level' => Disk::levelName($level), 'linked' => $linked, 'shared' => $shared,
        ];
    }

    /** Путь до папки, начиная с того, что сотруднику видно. */
    private function crumbs(DiskObject $object, DiskStorage $storage, User $me): array
    {
        $ids = [...$object->ancestorIds(), $object->id];
        $rows = DiskObject::query()->whereIn('id', $ids)->get(['id', 'name', 'path', 'storage_id', 'parent_id'])->keyBy('id');
        $out = [];
        $open = Disk::level($me, $storage) > 0;
        foreach ($ids as $id) {
            $row = $rows[$id] ?? null;
            if (! $row) {
                continue;
            }
            if (! $open && Disk::level($me, $storage, $row) > 0) {
                $open = true;
            }
            if ($open) {
                $out[] = ['id' => $row->id, 'name' => $row->parent_id ? $row->name : $this->storage($storage, 1, $me)['name']];
            }
        }

        return $out;
    }

    private static function office(): string
    {
        foreach (['/usr/bin/soffice', '/bin/soffice', '/usr/lib/libreoffice/program/soffice'] as $path) {
            if (is_executable($path)) {
                return $path;
            }
        }

        return 'soffice';
    }
}
