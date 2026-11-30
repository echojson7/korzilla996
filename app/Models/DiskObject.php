<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Диск (см. App\Support\Disk, таблица disk_objects). */
class DiskObject extends Model
{
    protected $table = 'disk_objects';

    protected $guarded = ['id'];

    protected $casts = ['deleted_at' => 'datetime'];

    public function isFolder(): bool
    {
        return $this->type === 'folder';
    }

    /** id предков от корня, без себя. */
    public function ancestorIds(): array
    {
        return array_map('intval', array_values(array_filter(explode('/', (string) $this->path))));
    }

    /** path для детей этой папки. */
    public function childPath(): string
    {
        return rtrim((string) $this->path, '/').'/'.$this->id.'/';
    }
}
