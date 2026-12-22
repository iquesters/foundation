<?php

namespace Iquesters\Foundation\Support;

use Illuminate\Contracts\Log\ContextLogProcessor;
use Monolog\LogRecord;

/**
 * Runs on every line of every log channel, also those Laravel writes itself (a crash):
 *
 *   - personal data and secrets are masked (LogMask), in an error's message too;
 *   - the line carries the request id and the id of the signed-in person. Both go along
 *     with a queued job, so one search finds the click and what it started.
 *
 * Laravel asks for a ContextLogProcessor for each channel; this one wraps the framework's.
 */
class LogProcessor implements ContextLogProcessor
{
    private static bool $asking = false;

    public function __construct(private readonly ContextLogProcessor $inner) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        $record = ($this->inner)($record);

        try {
            $extra = $record->extra;
            if ($userId = self::userId()) {
                $extra['user_id'] = $userId;
            }

            return $record->with(
                message: LogMask::text($record->message),
                context: LogMask::context($record->context),
                extra: LogMask::context($extra),
            );
        } catch (\Throwable) {
            // Never lose the line, but don't risk its details either.
            return $record->with(message: LogMask::text($record->message), context: ['masking' => 'failed'], extra: []);
        }
    }

    /** Only when the person is already known: a log line never makes a query. */
    public static function userId(): int|string|null
    {
        if (self::$asking || ! app()->resolved('auth')) {
            return null;
        }
        self::$asking = true;
        try {
            $auth = app('auth');
            if (! $auth->hasResolvedGuards()) {
                return null;
            }
            $guard = $auth->guard();

            return method_exists($guard, 'hasUser') && $guard->hasUser() ? $guard->user()?->getAuthIdentifier() : null;
        } catch (\Throwable) {
            return null;
        } finally {
            self::$asking = false;
        }
    }
}
