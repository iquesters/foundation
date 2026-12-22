<?php

namespace Iquesters\Foundation\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

/** A model of a module that hasn't run its update: created_by still has a foreign key to users. */
class TiedNote extends Model
{
    public $timestamps = false;

    protected $table = 'tied_notes';

    protected $fillable = ['created_by', 'updated_by'];
}
