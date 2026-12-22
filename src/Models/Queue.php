<?php

namespace Iquesters\Foundation\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\System\Traits\HasMetas;

class Queue extends Model
{
    use HasMetas;

    protected $fillable = [
        'uid',
        'name',
        'description',
        'status',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Get the queue metas for the queue.
     */
    public function metas(): HasMany
    {
        return $this->hasMany(QueueMeta::class, 'ref_parent');
    }

    /**
     * Get active queue metas
     */
    public function activeMetas(): HasMany
    {
        return $this->metas()->where('status', 'active');
    }

    /**
     * Scope to get only active queues
     */
    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }
}
