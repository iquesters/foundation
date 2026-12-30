<?php

namespace Iquesters\Foundation\Tests\Fixtures;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Iquesters\Foundation\Services\Records\OfOrganisation;
use Iquesters\Foundation\Services\Records\RecordHistory;
use Iquesters\Foundation\Services\Records\RecordRules;

/** Rules that let anyone save a hall's run, also of the organisation they name. */
class HallRunRules implements OfOrganisation, RecordRules
{
    public static ?int $organisation = null;

    /** Something these rules save themselves, within the save. */
    public static ?Closure $within = null;

    public function allows(?Authenticatable $user, string $action, ?string $uid, array $input): bool
    {
        return $user !== null;
    }

    public function organisationId(): ?int
    {
        return self::$organisation;
    }

    public function prepare(string $action, ?string $uid, array $input): array
    {
        return $input;
    }

    public function history(string $action, object $record, RecordHistory $history): void
    {
        if (self::$within) {
            (self::$within)();
        }
    }

    public function saved(string $action, object $record): mixed
    {
        return ['uid' => $record->uid];
    }
}
