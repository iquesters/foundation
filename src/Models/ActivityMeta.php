<?php

namespace Iquesters\Foundation\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ActivityMeta extends Model
{
    protected $table = 'activity_metas';

    protected $fillable = ['ref_parent', 'meta_key', 'meta_value', 'status', 'created_by', 'updated_by'];

    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class, 'ref_parent');
    }
}
