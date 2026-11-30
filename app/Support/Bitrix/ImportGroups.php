<?php

namespace App\Support\Bitrix;

use App\Models\DiskStorage;
use App\Models\Workgroup;
use App\Models\WorkgroupMember;
use App\Support\Groups;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Группы и проекты Битрикс24 → группы портала (App\Support\Groups).
 *
 * - sonet_group.get (IS_ADMIN=Y — все, и скрытые): название, описание,
 *   открытая/видимая, проект и его даты, архив, владелец, аватар;
 * - sonet_group.user.get пачками по 50 групп: A — владелец,
 *   E — модератор, K — участник, Z — заявка; кого нет в портале — мимо;
 * - чат группы заводится сразу, диск — уже перенесённый bitrix:disk
 *   (disk.storage.getlist, ENTITY_ID = группа) привязывается, иначе новый;
 * - задачи: tasks.task.list с GROUP_ID > 0 → tasks.group_id по external_id.
 *
 * Повтор обновляет поля и состав, дублей не плодит (workgroups.bitrix_id).
 * Сотрудники — по users.bitrix_id (сначала bitrix:users).
 */
class ImportGroups
{
    private const ROLES = ['A' => 'owner', 'E' => 'moderator', 'K' => 'member', 'Z' => 'request'];

    public array $report = ['total' => 0, 'new' => 0, 'updated' => 0, 'members' => 0, 'skipped_members' => 0, 'avatars' => 0, 'disks_linked' => 0, 'disks_new' => 0, 'tasks' => 0];

    private array $users = [];

    /** @param  callable|null  $progress  fn(string $line) */
    public function __construct(private Client $bitrix, private bool $avatars = true, private $progress = null) {}

    public function run(): array
    {
        $this->users = DB::table('users')->whereNotNull('bitrix_id')->pluck('id', 'bitrix_id')->map(fn ($id) => (int) $id)->all();
        $rows = iterator_to_array($this->bitrix->each('sonet_group.get', ['IS_ADMIN' => 'Y', 'ORDER' => ['ID' => 'ASC']]), false);
        $this->report['total'] = count($rows);
        $this->say("Групп в Битрикс24: {$this->report['total']}");

        $groups = [];
        foreach ($rows as $row) {
            $groups[(int) $row['ID']] = $this->group($row);
        }
        $this->members($groups);
        $this->disks($groups);
        foreach ($groups as $group) {
            $this->retry(fn () => Groups::ensureChat($group));
        }
        $this->tasks($groups);

        return $this->report;
    }

    private function group(array $row): Workgroup
    {
        $id = (int) $row['ID'];
        $group = Workgroup::query()->where('bitrix_id', $id)->first();
        $fields = [
            'name' => $this->text($row['NAME'] ?? '') ?: 'Группа '.$id,
            'description' => $this->text($row['DESCRIPTION'] ?? '') ?: null,
            'is_open' => ($row['OPENED'] ?? 'N') === 'Y',
            'is_visible' => ($row['VISIBLE'] ?? 'Y') === 'Y',
            'is_project' => ($row['PROJECT'] ?? 'N') === 'Y',
            'is_archived' => ($row['CLOSED'] ?? 'N') === 'Y',
            'date_start' => $this->date($row['PROJECT_DATE_START'] ?? null),
            'date_finish' => $this->date($row['PROJECT_DATE_FINISH'] ?? null),
            'owner_id' => $this->users[(int) ($row['OWNER_ID'] ?? 0)] ?? null,
            'activity_at' => $this->time($row['DATE_ACTIVITY'] ?? null),
        ];
        if ($group) {
            $group->fill($fields);
            if ($group->isDirty()) {
                $renamed = $group->isDirty('name');
                $this->retry(fn () => $group->save());
                $renamed && Groups::renamed($group);
                $this->report['updated']++;
            }
        } else {
            $group = $this->retry(fn () => Workgroup::query()->create($fields + [
                'bitrix_id' => $id,
                'created_at' => $this->time($row['DATE_CREATE'] ?? null) ?? now(),
            ]));
            $this->report['new']++;
        }
        if ($this->avatars && ! $group->avatar && ! empty($row['IMAGE'])) {
            try {
                $response = Http::timeout(30)->get((string) $row['IMAGE']);
                if ($response->successful() && Groups::storeAvatar($group, $response->body())) {
                    $this->report['avatars']++;
                }
            } catch (Throwable) {
                /* Нет аватара — не беда. */
            }
        }

        return $group;
    }

    /** Участники: batch по 50 групп. Лишних (ушли в Битриксе) — убрать. */
    private function members(array $groups): void
    {
        foreach (array_chunk(array_keys($groups), 50) as $chunk) {
            $cmd = [];
            foreach ($chunk as $id) {
                $cmd['g'.$id] = 'sonet_group.user.get?'.http_build_query(['ID' => $id]);
            }
            $body = $this->bitrix->call('batch', ['halt' => 0, 'cmd' => $cmd]);
            foreach ($chunk as $id) {
                if (! isset($body['result']['result']['g'.$id])) {
                    continue;
                }
                $group = $groups[$id];
                $want = [];
                foreach ($body['result']['result']['g'.$id] as $one) {
                    $user = $this->users[(int) ($one['USER_ID'] ?? 0)] ?? null;
                    $role = self::ROLES[$one['ROLE'] ?? ''] ?? null;
                    if (! $user || ! $role) {
                        $this->report['skipped_members']++;

                        continue;
                    }
                    $want[$user] = $role;
                }
                $have = WorkgroupMember::query()->where('group_id', $group->id)->pluck('role', 'user_id')->all();
                /* Владелец — первым, чтобы прежний не остался вторым владельцем. */
                uasort($want, fn ($a, $b) => ($b === 'owner') <=> ($a === 'owner'));
                foreach ($want as $user => $role) {
                    if (($have[$user] ?? null) !== $role) {
                        $this->retry(fn () => Groups::setMember($group, (int) $user, $role));
                    }
                    $this->report['members']++;
                }
                foreach (array_diff_key($have, $want) as $user => $role) {
                    $this->retry(fn () => Groups::setMember($group, (int) $user, null));
                }
            }
            $this->say('Участники: '.count($chunk).' групп');
        }
    }

    /** Диски групп из bitrix:disk — к своим группам; у кого нет — новый. */
    private function disks(array $groups): void
    {
        $byGroup = [];
        foreach ($this->bitrix->each('disk.storage.getlist', ['filter' => ['ENTITY_TYPE' => 'group']]) as $row) {
            $byGroup[(int) $row['ENTITY_ID']] = (int) $row['ID'];
        }
        foreach ($groups as $bitrixId => $group) {
            if (DiskStorage::query()->where('group_id', $group->id)->exists()) {
                continue;
            }
            $storage = isset($byGroup[$bitrixId]) ? DiskStorage::query()->where('bitrix_id', $byGroup[$bitrixId])->first() : null;
            if ($storage) {
                $storage->group_id = $group->id;
                $this->retry(fn () => $storage->save());
                $this->report['disks_linked']++;
            } else {
                $this->retry(fn () => Groups::ensureDisk($group));
                $this->report['disks_new']++;
            }
            /* Права диска — по составу группы. */
            foreach (WorkgroupMember::query()->where('group_id', $group->id)->get() as $one) {
                $this->retry(fn () => Groups::setMember($group, (int) $one->user_id, $one->role));
            }
        }
    }

    /** Задачи групп: один проход по задачам с группой, запись пачками. */
    private function tasks(array $groups): void
    {
        $map = [];
        foreach ($groups as $bitrixId => $group) {
            $map[$bitrixId] = $group->id;
        }
        $params = ['filter' => ['>GROUP_ID' => 0], 'select' => ['ID', 'GROUP_ID']];
        foreach ($this->bitrix->pages('tasks.task.list', $params, fn ($done, $total) => $this->say("Задачи групп: {$done} из {$total}"), 'tasks') as $rows) {
            $byGroup = [];
            foreach ($rows as $row) {
                $group = $map[(int) ($row['groupId'] ?? $row['GROUP_ID'] ?? 0)] ?? null;
                if ($group) {
                    $byGroup[$group][] = (string) ($row['id'] ?? $row['ID']);
                }
            }
            $this->retry(function () use ($byGroup) {
                DB::transaction(function () use ($byGroup) {
                    foreach ($byGroup as $group => $ids) {
                        $this->report['tasks'] += DB::table('tasks')->whereIn('external_id', $ids)->where(fn ($q) => $q->whereNull('group_id')->orWhere('group_id', '!=', $group))->update(['group_id' => $group]);
                    }
                });
            });
        }
    }

    private function text(?string $value): string
    {
        return trim(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function date(?string $value): ?string
    {
        try {
            return $value ? Carbon::parse($value)->toDateString() : null;
        } catch (Throwable) {
            return null;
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

    private function say(string $line): void
    {
        $this->progress && ($this->progress)($line);
    }
}
