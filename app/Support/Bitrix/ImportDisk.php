<?php

namespace App\Support\Bitrix;

use App\Models\DiskObject;
use App\Models\DiskStorage;
use App\Models\DiskVersion;
use App\Support\Disk;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Диск Битрикс24 → Диск портала (App\Support\Disk).
 *
 * Диски: личные — сотрудникам по users.bitrix_id (кого в портале нет —
 * пропускаем), общий — в общий диск компании, диски групп — дисками
 * групп с участниками группы (sonet_group.user.get: владелец и
 * модераторы — полный доступ, остальные — изменение).
 *
 * Дерево обходится запросами batch по 50 папок (disk.folder.getchildren).
 * Файлы переносятся без содержимого: версия с remote = ID файла в Б24,
 * скачивается при первом открытии. С --download=common,group содержимое
 * этих дисков качается сразу (только пока на сервере остаётся место, см. Disk::RESERVE).
 * Записи звонков (папка VI_CALLS) по умолчанию пропускаются.
 *
 * Повторный запуск дописывает новое: папки и файлы узнаются по
 * disk_objects.bitrix_id. Каждая пачка — своя короткая транзакция.
 */
class ImportDisk
{
    public array $report = ['storages' => 0, 'skipped_storages' => 0, 'folders' => 0, 'files' => 0, 'kept' => 0, 'bytes' => 0, 'skipped_calls' => 0, 'downloaded' => 0, 'downloaded_bytes' => 0, 'no_space' => 0];

    private array $users = [];

    /** id папки Б24 → [id объекта, path детей, storage_id]. */
    private array $folders = [];

    /**
     * @param  array<int, string>  $kinds  какие диски: user, common, group
     * @param  callable|null  $progress  fn(string $line)
     */
    public function __construct(private Client $bitrix, private array $kinds = ['user', 'common', 'group'], private bool $calls = false, private array $download = [], private $progress = null, private bool $uploaded = true) {}

    public function run(): array
    {
        $this->users = DB::table('users')->whereNotNull('bitrix_id')->pluck('id', 'bitrix_id')->map(fn ($id) => (int) $id)->all();
        $queue = [];
        foreach ($this->bitrix->each('disk.storage.getlist') as $row) {
            if (! in_array($row['ENTITY_TYPE'] ?? '', $this->kinds, true)) {
                continue;
            }
            $storage = $this->storage($row);
            if (! $storage) {
                $this->report['skipped_storages']++;

                continue;
            }
            $this->report['storages']++;
            $root = Disk::root($storage);
            $this->folders[(int) $row['ROOT_OBJECT_ID']] = [$root->id, $root->childPath(), $storage->id];
            $queue[] = [(int) $row['ROOT_OBJECT_ID'], 0];
        }
        $this->say("Дисков: {$this->report['storages']}, пропущено (нет сотрудника в портале): {$this->report['skipped_storages']}");
        $this->walk($queue);
        if ($this->download) {
            $this->downloadAll();
        }

        return $this->report;
    }

    private function storage(array $row): ?DiskStorage
    {
        $id = (int) $row['ID'];
        $kind = $row['ENTITY_TYPE'];
        $known = DiskStorage::query()->where('bitrix_id', $id)->first();
        if ($known) {
            return $known;
        }
        if ($kind === 'user') {
            $user = $this->users[(int) $row['ENTITY_ID']] ?? null;
            if (! $user) {
                return null;
            }
            $storage = Disk::personal(\App\Models\User::query()->findOrFail($user));
        } elseif ($kind === 'common') {
            $storage = Disk::common();
        } else {
            $storage = $this->retry(fn () => Disk::makeStorage(['kind' => 'group', 'name' => Disk::cleanName((string) $row['NAME']) ?: 'Группа', 'bitrix_id' => $id]));
            $this->members($storage, (int) $row['ENTITY_ID']);

            return $storage;
        }
        $storage->bitrix_id = $id;
        $this->retry(fn () => $storage->save());

        return $storage;
    }

    private function members(DiskStorage $storage, int $group): void
    {
        try {
            $rows = $this->bitrix->call('sonet_group.user.get', ['ID' => $group])['result'] ?? [];
        } catch (Throwable) {
            $rows = [];
        }
        foreach ($rows as $one) {
            $user = $this->users[(int) ($one['USER_ID'] ?? 0)] ?? null;
            if ($user) {
                $this->retry(fn () => Disk::grant($storage, null, 'user', (string) $user, in_array($one['ROLE'] ?? '', ['A', 'E'], true) ? 'full' : 'edit'));
            }
        }
    }

    /** Обход папок пачками по 50 (batch), с дочитыванием длинных папок. */
    private function walk(array $queue): void
    {
        $calls = 0;
        while ($queue) {
            $chunk = array_splice($queue, 0, 50);
            $cmd = [];
            foreach ($chunk as $i => [$folder, $start]) {
                $cmd['q'.$i] = 'disk.folder.getchildren?'.http_build_query(['id' => $folder, 'start' => $start]);
            }
            $body = $this->bitrix->call('batch', ['halt' => 0, 'cmd' => $cmd]);
            $calls++;
            $errors = $body['result']['result_error'] ?? [];
            $rows = [];
            foreach ($chunk as $i => [$folder, $start]) {
                if (isset($errors['q'.$i])) {
                    $this->say("Папка {$folder}: ".json_encode($errors['q'.$i], JSON_UNESCAPED_UNICODE));

                    continue;
                }
                foreach ($body['result']['result']['q'.$i] ?? [] as $row) {
                    $rows[] = [$folder, $row];
                }
                if ($next = $body['result']['result_next']['q'.$i] ?? null) {
                    $queue[] = [$folder, (int) $next];
                }
            }
            unset($body);
            foreach ($this->save($rows) as $folder) {
                $queue[] = [$folder, 0];
            }
            if ($calls % 20 === 0) {
                $this->say(sprintf('Обход: запросов %d, в очереди %d, папок %d, файлов %d (%.1f ГБ), уже были %d', $calls, count($queue), $this->report['folders'], $this->report['files'], $this->report['bytes'] / 1e9, $this->report['kept']));
            }
        }
    }

    /** Записать пачку детей; вернуть ID папок Б24, которые надо обойти. */
    private function save(array $rows): array
    {
        $ids = array_map(fn ($one) => (int) $one[1]['ID'], $rows);
        $known = DiskObject::query()->whereIn('bitrix_id', $ids ?: [0])->get(['id', 'bitrix_id', 'path', 'storage_id', 'type'])->keyBy('bitrix_id');
        $walk = [];
        /* При повторе после «база занята» — с того же места: карта папок и счётчики как до пачки. */
        [$folders, $report] = [$this->folders, $this->report];
        /* Не стрелочная функция: она взяла бы $walk копией. */
        $this->retry(function () use ($rows, $known, &$walk, $folders, $report) {
            return DB::transaction(function () use ($rows, $known, &$walk, $folders, $report) {
            [$walk, $this->folders, $this->report] = [[], $folders, $report];
            foreach ($rows as [$parentB24, $row]) {
                $parent = $this->folders[$parentB24] ?? null;
                if (! $parent) {
                    continue;
                }
                $id = (int) $row['ID'];
                $isFolder = ($row['TYPE'] ?? '') === 'folder';
                if ($isFolder && ($row['CODE'] ?? '') === 'FOR_UPLOADED_FILES' && ! $this->uploaded) {
                    continue;
                }
                if ($isFolder && ($row['CODE'] ?? '') === 'VI_CALLS' && ! $this->calls) {
                    $this->report['skipped_calls']++;

                    continue;
                }
                if ($had = $known[$id] ?? null) {
                    $this->report['kept']++;
                    if ($isFolder) {
                        $this->folders[$id] = [$had->id, rtrim($had->path, '/').'/'.$had->id.'/', $had->storage_id];
                        $walk[] = $id;
                    }

                    continue;
                }
                $name = Disk::cleanName((string) ($row['NAME'] ?? '')) ?: ($isFolder ? 'Папка' : 'файл');
                $by = $this->users[(int) ($row['CREATED_BY'] ?? 0)] ?? null;
                $at = $this->time($row['CREATE_TIME'] ?? null);
                $updated = $this->time($row['UPDATE_TIME'] ?? null) ?? $at;
                $base = [
                    'storage_id' => $parent[2], 'parent_id' => $parent[0], 'path' => $parent[1], 'type' => $isFolder ? 'folder' : 'file',
                    'name' => $name, 'search' => Disk::searchKey($name), 'created_by' => $by, 'updated_by' => $this->users[(int) ($row['UPDATED_BY'] ?? 0)] ?? $by,
                    'bitrix_id' => $id, 'created_at' => $at ?? now(), 'updated_at' => $updated ?? now(),
                ];
                if ($isFolder) {
                    $object = DiskObject::query()->create($base);
                    $this->folders[$id] = [$object->id, $object->childPath(), $parent[2]];
                    $walk[] = $id;
                    $this->report['folders']++;

                    continue;
                }
                $size = (int) ($row['SIZE'] ?? 0);
                $mime = Disk::mimeOf($name);
                $object = DiskObject::query()->create($base + ['size' => $size, 'mime' => $mime]);
                $version = DiskVersion::query()->create([
                    'object_id' => $object->id, 'path' => '', 'size' => $size, 'mime' => $mime, 'user_id' => $base['updated_by'],
                    'remote' => $id, 'created_at' => $base['updated_at'], 'updated_at' => $base['updated_at'],
                ]);
                DB::table('disk_objects')->where('id', $object->id)->update(['version_id' => $version->id]);
                $this->report['files']++;
                $this->report['bytes'] += $size;
            }
            });
        });

        return $walk;
    }

    /** Скачать содержимое того, что ещё не скачано, — пока хватает места. */
    private function downloadAll(): void
    {
        $storages = DiskStorage::query()->whereNotNull('bitrix_id')->whereIn('kind', $this->download)->pluck('id');
        DiskVersion::query()->where('path', '')->whereNotNull('remote')
            ->whereIn('object_id', DiskObject::query()->whereIn('storage_id', $storages)->whereNull('deleted_at')->select('id'))
            ->orderBy('id')->chunkById(200, function ($versions) {
                foreach ($versions as $version) {
                    if (! Disk::enoughSpace((int) $version->size * 2)) {
                        $this->report['no_space']++;

                        continue;
                    }
                    try {
                        $done = Disk::ensureContent($version);
                        if ($done->path !== '') {
                            $this->report['downloaded']++;
                            $this->report['downloaded_bytes'] += (int) $done->size;
                        }
                    } catch (Throwable $error) {
                        $this->say("Файл {$version->remote}: ".mb_substr($error->getMessage(), 0, 200));
                    }
                    if ($this->report['downloaded'] && $this->report['downloaded'] % 100 === 0) {
                        $this->say(sprintf('Скачано %d (%.2f ГБ)', $this->report['downloaded'], $this->report['downloaded_bytes'] / 1e9));
                    }
                }
            });
    }

    /** База занята другим писателем — подождать и повторить (до 20 раз). */
    private function retry(callable $work)
    {
        for ($try = 1; ; $try++) {
            try {
                return $work();
            } catch (\PDOException|\Illuminate\Database\QueryException $error) {
                if ($try >= 20 || ! str_contains($error->getMessage(), 'database is locked')) {
                    throw $error;
                }
                $this->say('База занята, жду…');
                sleep(min(30, 2 * $try));
            }
        }
    }

    private function time(?string $value): ?Carbon
    {
        try {
            return $value ? Carbon::parse($value)->utc() : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function say(string $line): void
    {
        $this->progress && ($this->progress)($line);
    }
}
