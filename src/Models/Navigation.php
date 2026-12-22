<?php

namespace Iquesters\Foundation\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\System\Traits\HasMetas;

class Navigation extends Model
{
    use HasFactory;
    use HasMetas;

    protected $table = 'navigations';

    protected $fillable = [
        'uid',
        'ref_parent',
        'name',
        'status',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'uid' => 'string',
    ];

    public function metas(): HasMany
    {
        return $this->hasMany(NavigationMeta::class, 'ref_parent');
    }

    public function module(): BelongsTo
    {
        return $this->belongsTo(Module::class, 'ref_parent');
    }
}
