<?php

namespace Iquesters\Foundation\Support;

/**
 * A person's own mobile number, for prefilling a form's country code and mobile.
 *
 * Prefilled only when the number is known to be theirs:
 *   - verified: they signed in with it by code (users.phone_verified_at), or
 *   - they saved it themselves in Settings (user-management registers this check).
 * A number someone else typed for them (an admin) is not prefilled; they type it.
 *
 *     [$code, $number] = PersonPhone::real($request->user()) ?? ['+91', ''];
 *     'phone_code' => $code, 'phone' => $number,
 */
class PersonPhone
{
    /** @var (callable(object): bool)|null */
    private static $confirmed = null;

    /** Whether a user's number is one they saved themselves (user-management registers this). */
    public static function confirmedUsing(?callable $resolver): void
    {
        self::$confirmed = $resolver;
    }

    /**
     * The account's mobile as [code, number] when it is theirs, else null.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function real(?object $user, string $defaultCode = '+91'): ?array
    {
        $phone = trim((string) ($user->phone ?? ''));
        if (! $user || $phone === '') {
            return null;
        }
        if (empty($user->phone_verified_at) && ! self::isConfirmed($user)) {
            return null;
        }
        [$code, $number] = Phone::split($phone, $defaultCode);

        return $number === '' ? null : [$code, $number];
    }

    private static function isConfirmed(object $user): bool
    {
        try {
            return self::$confirmed !== null && (bool) call_user_func(self::$confirmed, $user);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
