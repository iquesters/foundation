<?php

namespace Iquesters\Foundation\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\Constants\EntityStatus;
use Iquesters\Foundation\Support\BusinessEntity\BusinessEntityDefinition;
use Iquesters\Foundation\System\Traits\HasMetas;

/**
 * A record made of several entity tables, e.g. a customer with its address.
 * The parts and their links are in `definition` (see BusinessEntityDefinition);
 * the generated form and table schema uids are metas (form_schema_uid,
 * table_schema_uid).
 */
class BusinessEntity extends Model
{
    use HasMetas;

    protected $table = 'business_entities';

    protected $fillable = [
        'uid',
        'ref_module',
        'name',
        'slug',
        'desc',
        'definition',
        'status',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'definition' => 'array',
    ];

    public function metas(): HasMany
    {
        return $this->hasMany(BusinessEntityMeta::class, 'ref_parent');
    }

    public function module(): BelongsTo
    {
        return $this->belongsTo(Module::class, 'ref_module');
    }

    /** Not soft-deleted (status "deleted"). */
    public function scopeNotDeleted(Builder $query): Builder
    {
        return $query->where('status', '<>', EntityStatus::DELETED);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', EntityStatus::ACTIVE);
    }

    /** The parsed definition. Throws InvalidArgumentException when it is invalid. */
    public function parsedDefinition(): BusinessEntityDefinition
    {
        return BusinessEntityDefinition::fromArray(is_array($this->definition) ? $this->definition : []);
    }
}
