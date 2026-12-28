<?php

namespace Iquesters\Foundation\Tests\Fixtures;

use Illuminate\Contracts\Auth\Authenticatable;
use Iquesters\Foundation\Services\Records\RecordHistory;
use Iquesters\Foundation\Services\Records\RecordRules;

/** Rules for one table of the entity API: a host may give a hall a new name, made by the code. */
class HallNameRules implements RecordRules
{
    public function allows(?Authenticatable $user, string $action, ?string $uid, array $input): bool
    {
        return $action === 'update' && $user instanceof User && $user->hasRole('hall-host');
    }

    public function prepare(string $action, ?string $uid, array $input): array
    {
        return ['name' => 'Hall '.$input['letter']];
    }

    public function history(string $action, object $record, RecordHistory $history): void {}

    public function saved(string $action, object $record): mixed
    {
        return ['name' => $record->name];
    }
}
