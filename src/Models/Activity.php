<?php

namespace Iquesters\Foundation\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Foundation\System\Traits\HasMetas;

/** One entry of the activity log: written by Activity\ActivityLog, never edited. */
class Activity extends Model
{
    use HasMetas;

    protected $table = 'activities';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::creating(function (self $activity) {
            $activity->uid ??= Uid::make();
        });
    }

    public function metas(): HasMany
    {
        return $this->hasMany(ActivityMeta::class, 'ref_parent');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(UserModel::name(), 'user_id');
    }
}
