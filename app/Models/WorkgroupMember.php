<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Участник группы: owner, moderator, member; request — просится, invite — позвали. */
class WorkgroupMember extends Model
{
    public const ROLES = ['owner', 'moderator', 'member'];

    protected $guarded = ['id'];
}
