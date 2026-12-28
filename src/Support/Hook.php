<?php

namespace Iquesters\Foundation\Support;

use Illuminate\Support\Facades\DB;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * Something happened that others may want to know. The module says so in one line, and needn't
 * know who listens:
 *
 *     Hook::fire('event.registration.cancelled', $registration, ['by' => 'organiser']);
 *
 * Whoever wants to know listens in its service provider's boot(); "*" is every hook:
 *
 *     Hook::listen('event.registration.cancelled', function ($registration, array $data, string $hook) { … });
 *
 * Listeners hear it once the change is saved (the outermost transaction committed); a change that
 * is undone is never heard. One that fails is logged: it stops neither the page nor the others.
 * The messages people get are declared with Support\Messages.
 */
final class Hook
{
    use Loggable;

    /** @var array<string, list<callable(mixed, array, string): void>> hook or "*" => listeners */
    private array $listeners = [];

    /** @param callable(mixed, array, string): void $listener what it is about, more about it, the hook */
    public static function listen(string $hook, callable $listener): void
    {
        app(self::class)->listeners[$hook][] = $listener;
    }

    /**
     * @param  mixed  $subject  what it is about, usually the record
     * @param  array<string, mixed>  $data  what the record doesn't say, e.g. who did it, the old value
     */
    public static function fire(string $hook, mixed $subject = null, array $data = []): void
    {
        $all = app(self::class)->listeners;
        $listeners = [...$all[$hook] ?? [], ...$all['*'] ?? []];
        if ($listeners === []) {
            return;
        }

        DB::afterCommit(function () use ($listeners, $hook, $subject, $data) {
            foreach ($listeners as $listener) {
                try {
                    $listener($subject, $data, $hook);
                } catch (\Throwable $e) {
                    self::logError("A listener of {$hook} failed", ['error' => $e->getMessage()]);
                }
            }
        });
    }
}
