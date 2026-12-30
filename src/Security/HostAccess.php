<?php

namespace Iquesters\Foundation\Security;

/**
 * Who is a host: a super-admin, or someone who administers an organisation.
 * Which organisations a person administers is the organisation module's
 * answer (it registers it with resolveUsing()); without that module, the
 * tenant assignments TenantAuthorization reads.
 */
final class HostAccess
{
    /** @var (callable(mixed): bool)|null */
    private static $resolver = null;

    /** @param (callable(mixed): bool)|null $resolver whether the person administers an organisation */
    public static function resolveUsing(?callable $resolver): void
    {
        self::$resolver = $resolver;
    }

    /** @var (callable(mixed): array<int, int>)|null */
    private static $organisations = null;

    /** @param (callable(mixed): array<int, int>)|null $resolver ids of the organisations the person administers */
    public static function resolveOrganisationsUsing(?callable $resolver): void
    {
        self::$organisations = $resolver;
    }

    /** @var (callable(mixed): ?string)|null */
    private static $workPage = null;

    /**
     * Someone who administers nothing but works here for a while (event: the crew of an event).
     *
     * @param  (callable(mixed): ?string)|null  $resolver  the address of the page they work on; null: none
     */
    public static function resolveWorkPageUsing(?callable $resolver): void
    {
        self::$workPage = $resolver;
    }

    /** Their page, which is also their dashboard. Null for a host, who has the site's own. */
    public static function workPageOf($user): ?string
    {
        return $user && self::$workPage !== null && ! self::isHost($user) ? (self::$workPage)($user) : null;
    }

    /** super-admin, org-admin (of this organisation) or user */
    public static function roleIn($user, ?int $organisationId): string
    {
        $policy = app(TenantAuthorization::class);
        if ($policy->isPlatformAdmin($user)) {
            return 'super-admin';
        }
        if ($organisationId === null || self::$organisations === null) {
            return 'user';
        }

        return in_array($organisationId, array_map('intval', (self::$organisations)($user)), true) ? 'org-admin' : 'user';
    }

    public static function isHost($user): bool
    {
        if (! $user) {
            return false;
        }
        $policy = app(TenantAuthorization::class);
        if ($policy->isPlatformAdmin($user)) {
            return true;
        }

        return self::$resolver !== null
            ? (bool) (self::$resolver)($user)
            : $policy->adminOrganisationIds($user) !== [];
    }
}
