<?php

namespace Iquesters\Foundation\Reporting;

use Illuminate\Contracts\Auth\Authenticatable;
use Iquesters\Foundation\Support\LocalTime;

/**
 * Whose data a report or a dashboard number may read: the organisations, the viewer and
 * their time zone. Which organisations is the organisation module's answer (it registers it
 * with resolveUsing()): the one chosen in the header when the person administers it, else
 * every one they administer. Without that module: none, so nothing is shown.
 *
 * A super-admin's scope holds only the organisation they chose in the header, also when they
 * administer some themselves; none chosen: empty, and the activity report shows everything.
 */
final class ReportScope
{
    /** @var (callable(Authenticatable): array<int, int>)|null */
    private static $resolver = null;

    /** @param array<int, int> $organisationIds */
    public function __construct(
        public readonly array $organisationIds,
        public readonly ?Authenticatable $user = null,
        public readonly string $timezone = 'UTC',
        public readonly string $currency = 'INR',
    ) {}

    /** @param (callable(Authenticatable): array<int, int>)|null $resolver */
    public static function resolveUsing(?callable $resolver): void
    {
        self::$resolver = $resolver;
    }

    public static function for(?Authenticatable $user): self
    {
        $ids = $user && self::$resolver ? (self::$resolver)($user) : [];

        return new self(array_values(array_unique(array_map('intval', $ids))), $user, LocalTime::zone());
    }

    public function isEmpty(): bool
    {
        return $this->organisationIds === [];
    }
}
