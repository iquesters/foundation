<?php

namespace Iquesters\Foundation\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Iquesters\Foundation\Casts\MasterStatus;

class TalkMeta extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['status' => MasterStatus::class.':entity_status'];
}
