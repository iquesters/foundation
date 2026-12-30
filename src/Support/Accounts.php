<?php

namespace Iquesters\Foundation\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * The account of someone another person names by email or mobile number (e.g. an organiser adds
 * crew to an event). iquesters/user-management registers how; a module only asks here:
 *
 *     if (Accounts::available()) {
 *         $user = Accounts::invite($request->input('contact'), $request->input('name'));
 *     }
 *
 * Someone without an account gets one that is not verified: their first sign-in proves the
 * address is theirs. Nobody is told here; the module sends its own message.
 */
final class Accounts
{
    /** @var (callable(string, string): Model)|null */
    private static $invite = null;

    /** @var (callable(object): string)|null */
    private static $masked = null;

    /**
     * user-management registers these (null: nobody does, as without that module).
     *
     * @param  (callable(string, string): Model)|null  $invite  finds the account, or makes one
     * @param  (callable(object): string)|null  $masked  an account's email or mobile, partly hidden
     */
    public static function using(?callable $invite, ?callable $masked): void
    {
        self::$invite = $invite;
        self::$masked = $masked;
    }

    /** Can someone be named by email or mobile here? */
    public static function available(): bool
    {
        return self::$invite !== null;
    }

    /**
     * The account with this email or mobile number, or a new one that is not verified. The name is
     * only for a new one. In the caller's transaction: undone together with it.
     *
     * @throws \InvalidArgumentException what is wrong with the address, in words for the person who typed it
     */
    public static function invite(string $identifier, string $name): Model
    {
        if (self::$invite === null) {
            throw new \LogicException('No module makes accounts here (iquesters/user-management).');
        }

        return (self::$invite)($identifier, $name);
    }

    /** "ra**@gmail.com", or the mobile's last digits: enough to recognise an address one typed oneself. */
    public static function maskedAddress(?object $user): string
    {
        return $user === null || self::$masked === null ? '' : (string) (self::$masked)($user);
    }

    /** Has the person ever proved that the account's email or mobile is theirs (by signing in)? */
    public static function isVerified(?object $user): bool
    {
        return $user !== null && (! empty($user->email_verified_at) || ! empty($user->phone_verified_at));
    }
}
