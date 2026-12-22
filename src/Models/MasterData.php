<?php

namespace Iquesters\Foundation\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\Constants\EntityStatus;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Foundation\System\Traits\HasMetas;
use Iquesters\Foundation\System\Traits\RecordsActivity;

class MasterData extends Model
{
    use HasFactory;
    use HasMetas;
    use RecordsActivity;

    protected $fillable = [
        'key',
        'value',
        'sort',
        'parent_id',
        'status',
        'created_by',
        'updated_by',
    ];

    protected $table = 'master_data';

    protected string $activityName = 'foundation.master_data';

    protected array $activityFields = ['key', 'value', 'sort', 'status'];

    protected static function booted(): void
    {
        static::saved(fn () => MasterList::forget());
        static::deleted(fn () => MasterList::forget());
    }

    public function parent()
    {
        return $this->belongsTo(MasterData::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(MasterData::class, 'parent_id');
    }

    public function collect_children()
    {
        return $this->children()->where([
            'status' => EntityStatus::ACTIVE,
        ]);
    }

    public function refCreatedBy()
    {
        return $this->belongsTo(UserModel::name(), 'created_by');
    }

    public function refUpdatedBy()
    {
        return $this->belongsTo(UserModel::name(), 'updated_by');
    }

    public function metas(): HasMany
    {
        return $this->hasMany(MasterDataMeta::class, 'ref_parent');
    }
}
