<?php

namespace Iquesters\Foundation\Support;

use Illuminate\Support\Str;

/**
 * A person's real name, for prefilling a form's "Name".
 *
 * An account made with a sign-in code and no name gets one guessed from its
 * email or phone (user-management: "pritam@…" → "Pritam", "pritam.bag@…" →
 * "Pritam Bag", a phone → "User 0001"). That guess is no name to put on a
 * pass or a receipt, so a form starts with "Name" empty and the person types
 * it. A name they typed, or one from Google, is used as it is.
 *
 *     'name' => PersonName::real($request->user()) ?? '',
 */
class PersonName
{
    /** @var (callable(object): bool)|null */
    private static $confirmed = null;

    /**
     * Whether a user's name is known to be their own (given at sign-up, from
     * Google, saved in Settings): user-management registers this. A confirmed
     * name is used even when it looks like the guess (e.g. "Pritam").
     */
    public static function confirmedUsing(?callable $resolver): void
    {
        self::$confirmed = $resolver;
    }

    /** The account's name when it is a real one, else null. */
    public static function real(?object $user): ?string
    {
        if (! $user) {
            return null;
        }
        $name = trim((string) ($user->name ?? ''));
        if ($name === '' || str_contains($name, '@')) {
            return null;
        }
        if (self::isConfirmed($user)) {
            return $name;
        }

        return self::isGuessed($name, (string) ($user->email ?? ''), (string) ($user->phone ?? '')) ? null : $name;
    }

    private static function isConfirmed(object $user): bool
    {
        try {
            return self::$confirmed !== null && (bool) call_user_func(self::$confirmed, $user);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Whether the name is what the app puts in when it doesn't know one: an
     * email or phone, the guess from them, "User 1234", "New User".
     */
    public static function isGuessed(string $name, string $email = '', string $phone = ''): bool
    {
        $name = trim($name);
        $folded = mb_strtolower($name);
        $email = trim($email);

        return $folded === ''
            || str_contains($name, '@')
            || $folded === 'new user'
            || (bool) preg_match('/^user \d{1,6}$/i', $name)
            || (bool) preg_match('/^[\d\s+()\-.]+$/', $name)
            || ($email !== '' && $folded === mb_strtolower($email))
            || ($email !== '' && str_contains($email, '@') && $folded === mb_strtolower(Str::headline(strtok($email, '@') ?: '')))
            || ($phone !== '' && preg_replace('/\D/', '', $name) !== '' && preg_replace('/\D/', '', $name) === preg_replace('/\D/', '', $phone));
    }
}
