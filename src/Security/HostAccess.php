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
