<?php

namespace Iquesters\Foundation\Tests\Fixtures;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Iquesters\Foundation\Services\Records\RecordAnswer;
use Iquesters\Foundation\Services\Records\RecordHistory;
use Iquesters\Foundation\Services\Records\RecordRefused;
use Iquesters\Foundation\Services\Records\RecordRules;

/** Rules that let a host do everything with the halls, answer in their own words, and keep one hall. */
class HallKeeperRules implements RecordRules
{
    public function allows(?Authenticatable $user, string $action, ?string $uid, array $input): bool
    {
        return $user instanceof User && $user->hasRole('hall-host');
    }

    public function prepare(string $action, ?string $uid, array $input): array
    {
        if ($action === 'delete' && DB::table('halls')->where('uid', $uid)->value('name') === 'Kept') {
            throw new RecordRefused('This hall stays.', 'kept');
        }

        return $input;
    }

    public function history(string $action, object $record, RecordHistory $history): void {}

    public function saved(string $action, object $record): mixed
    {
        $name = $record->name ?? DB::table('halls')->where('uid', $record->uid)->value('name');

        return new RecordAnswer(['uid' => $record->uid], "{$name}: {$action} done.");
    }
}
