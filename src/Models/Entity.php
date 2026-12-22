<?php

namespace Iquesters\Foundation\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\Support\EntityDefinitions;
use Iquesters\Foundation\System\Traits\HasMetas;

class Entity extends Model
{
    use HasFactory;
    use HasMetas;

    protected $table = 'entities';

    protected $fillable = [
        'uid',
        'ref_module',
        'entity_name',
        'slug',
        'table_name',
        'person_column',
        'parent_table',
        'parent_column',
        'api_writes',
        'desc',
        'fields',
        'meta_fields',
        'status',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'uid' => 'string',
        'fields' => 'array',
        'meta_fields' => 'array',
        'api_writes' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saved(fn () => EntityDefinitions::forget());
        static::deleted(fn () => EntityDefinitions::forget());
    }

    /**
     * Relationship: Entity has many EntityMeta records
     */
    public function metas(): HasMany
    {
        return $this->hasMany(EntityMeta::class, 'ref_parent');
    }
}
