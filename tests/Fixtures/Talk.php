<?php

namespace Iquesters\Foundation\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\Casts\MasterStatus;
use Iquesters\Foundation\System\Traits\HasMetas;
use Iquesters\Foundation\System\Traits\RecordsActivity;

class Talk extends Model
{
    use HasMetas;
    use RecordsActivity;

    protected $guarded = ['id'];

    protected $casts = ['status' => MasterStatus::class.':talk_status'];

    protected string $activityName = 'demo.talk';

    protected array $activityFields = ['title', 'status'];

    public function metas(): HasMany
    {
        return $this->hasMany(TalkMeta::class, 'ref_parent');
    }
}
