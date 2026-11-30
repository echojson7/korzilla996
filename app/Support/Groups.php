<?php

namespace App\Support;

use App\Models\Chat;
use App\Models\ChatMember;
use App\Models\DiskRight;
use App\Models\DiskStorage;
use App\Models\User;
use App\Models\Workgroup;
use App\Models\WorkgroupMember;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Группы и проекты как в Битрикс24.
 *
 * Роли участника: owner (владелец, один), moderator, member; пока не
 * участник — request (попросился в закрытую группу) или invite (позвали,
 * ждём согласия). У группы свой чат в мессенджере (chats.entity =
 * «workgroup:ID») и свой диск (disk_storages.group_id): участники группы —
 * участники чата и диска (владелец и модераторы — полный доступ к диску,
 * остальные — изменение). Состав чата и диска правит только setMember().
 *
 * Видимость: видимую группу (is_visible) видят все с правом groups.view,
 * скрытую — её участники, приглашённые и те, у кого groups.view = all.
 */
class Groups
{
    public const ACTIVE = ['owner', 'moderator', 'member'];

    /** Роль сотрудника в группе (с request/invite) или null. */
    public static function role(Workgroup $group, ?User $user): ?string
    {
        if (! $user) {
            return null;
        }

        return WorkgroupMember::query()->where('group_id', $group->id)->where('user_id', $user->id)->value('role');
    }

    /** Группы, где сотрудник участник (не заявка и не приглашение). */
    public static function myGroupIds(User $user): array
    {
        return WorkgroupMember::query()->where('user_id', $user->id)->whereIn('role', self::ACTIVE)
            ->pluck('group_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Участники группы (id сотрудников). */
    public static function memberIds(int $groupId): array
    {
        return WorkgroupMember::query()->where('group_id', $groupId)->whereIn('role', self::ACTIVE)
            ->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    public static function seesAll(User $user): bool
    {
        return Access::level($user, 'groups', 'view') === 'all';
    }

    /** Условие для списка групп. */
    public static function visible(Builder $query, User $user): Builder
    {
        if (! Access::allows($user, 'groups', 'view')) {
            return $query->whereRaw('1 = 0');
        }
        if (self::seesAll($user)) {
            return $query;
        }

        return $query->where(fn ($q) => $q->where('is_visible', true)
            ->orWhereIn('id', WorkgroupMember::query()->select('group_id')->where('user_id', $user->id)));
    }

    public static function canSee(User $user, Workgroup $group): bool
    {
        if (! Access::allows($user, 'groups', 'view')) {
            return false;
        }

        return $group->is_visible || self::seesAll($user) || self::role($group, $user) !== null;
    }

    /** Участник группы — видит ленту, задачи, диск и чат группы. */
    public static function isMember(User $user, Workgroup $group): bool
    {
        return in_array(self::role($group, $user), self::ACTIVE, true);
    }

    /** Ведёт группу: владелец, модератор или право «управлять всеми группами». */
    public static function canManage(User $user, Workgroup $group): bool
    {
        return Access::allows($user, 'groups', 'manage', 'all')
            || in_array(self::role($group, $user), ['owner', 'moderator'], true);
    }

    /* ---------- Создание и участники ---------- */

    /**
     * Новая группа: владелец, участники, свой чат и диск.
     *
     * @param  int[]  $members
     */
    public static function create(array $attributes, ?User $owner, array $members = []): Workgroup
    {
        $group = DB::transaction(function () use ($attributes, $owner) {
            return Workgroup::query()->create($attributes + ['owner_id' => $owner?->id, 'activity_at' => now()]);
        });
        self::ensureChat($group, $owner?->id);
        self::ensureDisk($group, $owner?->id);
        if ($owner) {
            self::setMember($group, $owner->id, 'owner', $owner->id);
        }
        foreach (array_unique(array_map('intval', $members)) as $id) {
            if ($id && $id !== $owner?->id) {
                self::setMember($group, $id, 'member', $owner?->id);
            }
        }

        return $group->refresh();
    }

    /**
     * Роль сотрудника в группе; null — убрать из группы. Заодно — состав
     * чата и права на диск группы.
     */
    public static function setMember(Workgroup $group, int $userId, ?string $role, ?int $by = null): void
    {
        $chat = $group->chat_id ? Chat::query()->find($group->chat_id) : null;
        $disk = DiskStorage::query()->where('group_id', $group->id)->first();
        $active = in_array($role, self::ACTIVE, true);
        $joinedChat = false;
        DB::transaction(function () use ($group, $userId, $role, $by, $chat, $disk, $active, &$joinedChat) {
            if ($role === null) {
                WorkgroupMember::query()->where('group_id', $group->id)->where('user_id', $userId)->delete();
            } else {
                $row = WorkgroupMember::query()->firstOrNew(['group_id' => $group->id, 'user_id' => $userId]);
                $row->role = $role;
                if (! $row->exists) {
                    $row->invited_by = $by;
                }
                $row->save();
                if ($role === 'owner') {
                    /* Владелец один: прежний становится модератором. */
                    WorkgroupMember::query()->where('group_id', $group->id)->where('role', 'owner')->where('user_id', '!=', $userId)->update(['role' => 'moderator']);
                    $group->owner_id = $userId;
                    $group->save();
                }
            }
            if ($chat) {
                if ($active) {
                    $joinedChat = ChatMember::query()->firstOrCreate(['chat_id' => $chat->id, 'user_id' => $userId])->wasRecentlyCreated;
                } else {
                    $joinedChat = ChatMember::query()->where('chat_id', $chat->id)->where('user_id', $userId)->delete() > 0;
                }
            }
            if ($disk) {
                if ($active) {
                    Disk::grant($disk, null, 'user', (string) $userId, in_array($role, ['owner', 'moderator'], true) ? 'full' : 'edit', $by);
                } else {
                    DiskRight::query()->where('storage_id', $disk->id)->whereNull('object_id')->where('subject', 'user')->where('subject_id', (string) $userId)->delete();
                }
            }
        });
        if ($chat && $joinedChat) {
            Realtime::emit([$userId], 'chat', ['chatId' => $chat->id]);
        }
    }

    /** Чат группы в мессенджере (один на группу). */
    public static function ensureChat(Workgroup $group, ?int $by = null): Chat
    {
        $chat = DB::transaction(function () use ($group, $by) {
            $chat = Chat::query()->firstOrCreate(
                ['entity' => 'workgroup:'.$group->id],
                ['type' => 'group', 'title' => Str::limit($group->name, 120, ''), 'created_by' => $by],
            );
            if ((int) $group->chat_id !== $chat->id) {
                $group->chat_id = $chat->id;
                $group->save();
            }

            return $chat;
        });
        foreach (self::memberIds($group->id) as $id) {
            ChatMember::query()->firstOrCreate(['chat_id' => $chat->id, 'user_id' => $id]);
        }

        return $chat;
    }

    /** Диск группы: свой или перенесённый из Битрикс24 и привязанный к ней. */
    public static function ensureDisk(Workgroup $group, ?int $by = null): DiskStorage
    {
        $disk = DiskStorage::query()->where('group_id', $group->id)->first();
        if (! $disk) {
            $disk = Disk::makeStorage(['kind' => 'group', 'name' => Disk::cleanName($group->name) ?: 'Группа', 'group_id' => $group->id, 'created_by' => $by]);
        }

        return $disk;
    }

    /** Название группы поменялось — чат и диск называются так же. */
    public static function renamed(Workgroup $group): void
    {
        if ($group->chat_id) {
            Chat::query()->whereKey($group->chat_id)->update(['title' => Str::limit($group->name, 120, '')]);
        }
        $disk = DiskStorage::query()->where('group_id', $group->id)->first();
        if ($disk) {
            $disk->name = Disk::cleanName($group->name) ?: $disk->name;
            $disk->save();
            \App\Models\DiskObject::query()->whereKey($disk->root_id)->update(['name' => $disk->name, 'search' => Disk::searchKey($disk->name)]);
        }
    }

    /* ---------- Аватар ---------- */

    /** Картинку — в квадрат 256×256 WebP (или PNG): workgroups/{id}/{версия}.webp. */
    public static function storeAvatar(Workgroup $group, string $bytes): bool
    {
        $source = @imagecreatefromstring($bytes);
        if (! $source) {
            return false;
        }
        $width = imagesx($source);
        $height = imagesy($source);
        $side = min($width, $height);
        $size = min(256, max(32, $side));
        $target = imagecreatetruecolor($size, $size);
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagefill($target, 0, 0, imagecolorallocatealpha($target, 255, 255, 255, 127));
        imagecopyresampled($target, $source, 0, 0, intdiv($width - $side, 2), intdiv($height - $side, 2), $size, $size, $side, $side);
        $webp = function_exists('imagewebp');
        ob_start();
        $webp ? imagewebp($target, null, 86) : imagepng($target, null, 7);
        $data = (string) ob_get_clean();
        imagedestroy($target);
        imagedestroy($source);
        $path = 'workgroups/'.$group->id.'/'.base_convert((string) (int) (microtime(true) * 1000), 10, 36).($webp ? '.webp' : '.png');
        $disk = Storage::disk('local');
        if ($group->avatar) {
            $disk->delete($group->avatar);
        }
        $disk->put($path, $data);
        $group->avatar = $path;
        $group->save();

        return true;
    }

    /** Удалить группу: чат уходит вместе с ней, диск остаётся без привязки. */
    public static function drop(Workgroup $group): void
    {
        if ($group->chat_id && ($chat = Chat::query()->find($group->chat_id))) {
            $chat->drop();
        }
        if ($group->avatar) {
            Storage::disk('local')->delete($group->avatar);
        }
        $group->delete();
    }
}
