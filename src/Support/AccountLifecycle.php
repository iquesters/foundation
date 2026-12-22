<?php

namespace Iquesters\Foundation\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * What each module does when a person deletes their account or merges two accounts.
 * user-management runs it (Support\AccountDeletion, the merge); every module that keeps
 * rows about people registers its part in its service provider's boot(), keyed by its
 * name (registering again replaces):
 *
 *   AccountLifecycle::blocker('event', fn (int $userId): array => [...messages...]);
 *       Why the account can't be deleted yet, in words for the person ("Your paid
 *       registration for X on 3 Jan. Finish or cancel it first."). Empty: nothing.
 *   AccountLifecycle::eraser('event', fn (int $userId) => ...);
 *       When the wait is over: blank what identifies the person in the module's rows
 *       (names, email, phone, answers) and KEEP the rows (money, counts, history). The
 *       user row itself stays, named "Deleted user", so no user_id is left dangling.
 *   AccountLifecycle::mover('event', fn (int $fromId, int $toId): array => [...notes...]);
 *       Merging two accounts: move the module's rows from one person to the other. Notes
 *       (e.g. "both accounts were registered for X: kept both") are shown afterwards.
 *
 * Erasers and movers run in user-management's transaction; a module failing stops it all.
 */
final class AccountLifecycle
{
    use Loggable;

    /** @var array<string, Closure(int): array<int, string>> */
    private static array $blockers = [];

    /** @var array<string, Closure(int): void> */
    private static array $erasers = [];

    /** @var array<string, Closure(int, int): array<int, string>> */
    private static array $movers = [];

    public static function blocker(string $module, Closure $check): void
    {
        self::$blockers[$module] = $check;
    }

    public static function eraser(string $module, Closure $erase): void
    {
        self::$erasers[$module] = $erase;
    }

    public static function mover(string $module, Closure $move): void
    {
        self::$movers[$module] = $move;
    }

    /**
     * Why this person's account can't be deleted now (every module asked).
     *
     * @return array<int, string>
     */
    public static function blockersFor(int $userId): array
    {
        $messages = [];
        foreach (self::$blockers as $module => $check) {
            foreach ((array) $check($userId) as $message) {
                if (is_string($message) && trim($message) !== '') {
                    $messages[] = trim($message);
                }
            }
        }

        return array_values(array_unique($messages));
    }

    /** Blank the person's details in every module (their rows stay). */
    public static function erase(int $userId): void
    {
        DB::transaction(function () use ($userId) {
            foreach (self::$erasers as $module => $erase) {
                $erase($userId);
                static::logInfo("Account erased in {$module}", ['user_id' => $userId]);
            }
        });
    }

    /**
     * Move everything from one person to another, every module in one transaction.
     *
     * @return array<int, string> notes from the modules (e.g. both accounts in one event)
     */
    public static function move(int $fromUserId, int $toUserId): array
    {
        return DB::transaction(function () use ($fromUserId, $toUserId) {
            $notes = [];
            foreach (self::$movers as $module => $move) {
                foreach ((array) $move($fromUserId, $toUserId) as $note) {
                    if (is_string($note) && trim($note) !== '') {
                        $notes[] = trim($note);
                    }
                }
                static::logInfo("Account moved in {$module}", ['from' => $fromUserId, 'to' => $toUserId]);
            }

            return $notes;
        });
    }

    /** The modules that registered (for checks and tests). */
    public static function registered(): array
    {
        return [
            'blockers' => array_keys(self::$blockers),
            'erasers' => array_keys(self::$erasers),
            'movers' => array_keys(self::$movers),
        ];
    }
}
