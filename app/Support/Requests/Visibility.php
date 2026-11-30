<?php

namespace App\Support\Requests;

use App\Models\RequestApproval;
use App\Models\RequestItem;
use App\Models\Role;
use App\Models\User;
use App\Support\Access;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;

/**
 * Кто видит заявку. Право «Заявки → Видеть»: own — свои, dept — отдела
 * (по отделу автора на момент подачи), all — все. Участник маршрута
 * видит заявку всегда: согласующему надо открыть то, что он согласует.
 */
class Visibility
{
    public static function can(User $me, RequestItem $item): bool
    {
        if ($item->author_id === $me->id) {
            return true;
        }
        $level = Access::level($me, 'requests', 'view');
        if ($level === 'all') {
            return true;
        }
        if ($level === 'dept' && $me->department_id && $item->department_id === $me->department_id) {
            return true;
        }

        return RequestApproval::query()->where('request_id', $item->id)->where('user_id', $me->id)->exists();
    }

    /** Ограничить выборку тем, что видно сотруднику. */
    public static function scope(Builder $query, User $me): Builder
    {
        $level = Access::level($me, 'requests', 'view');
        if ($level === 'all') {
            return $query;
        }

        return $query->where(function (Builder $q) use ($me, $level) {
            $q->where('author_id', $me->id)
                ->orWhereIn('id', RequestApproval::query()->select('request_id')->where('user_id', $me->id));
            if ($level === 'dept' && $me->department_id) {
                $q->orWhere('department_id', $me->department_id);
            }
        });
    }

    /** Сотрудники, которые видят все заявки: им тоже real-time. Кэш — минута. */
    public static function seeAll(): array
    {
        return Cache::remember('requests:see-all', 60, function () {
            try {
                $roles = Role::query()->get(['key', 'permissions'])
                    ->filter(fn ($role) => ($role->permissions['requests']['view'] ?? null) === 'all')
                    ->pluck('key')->push('owner')->push('admin')->unique()->all();
            } catch (QueryException) {
                $roles = ['owner', 'admin'];
            }

            return User::query()->whereIn('role', $roles)->where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
        });
    }
}
