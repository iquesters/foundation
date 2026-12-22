<?php

namespace Iquesters\Foundation\Support;

use ArrayObject;
use Illuminate\Support\Facades\Log;
use Iquesters\Foundation\Enums\Module;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use WeakMap;

/**
 * The lowest level the modules write to the log (setting foundation.log_level),
 * so debug lines can stay in the code and be off on a live server.
 *
 *   auto (default)      debug lines only with APP_DEBUG on; info and above always
 *   debug … error       this level and above, whatever APP_DEBUG and LOG_LEVEL say
 *
 * Loggable asks allows() before every line. With a level chosen by hand, the app's log
 * file (or stderr) follows it too, so "debug" works on a server with LOG_LEVEL=info;
 * other channels (Slack, mail) keep their own level.
 */
final class LogLevel
{
    public const AUTO = 'auto';

    public const LEVELS = ['debug', 'info', 'notice', 'warning', 'error'];

    /** Per request / queue job, like the settings themselves (ConfProvider). */
    private const CURRENT = 'foundation.log_level';

    private const ORDER = [
        'debug' => 100, 'info' => 200, 'notice' => 250, 'warning' => 300,
        'error' => 400, 'critical' => 500, 'alert' => 550, 'emergency' => 600,
    ];

    /** Reading the setting may log itself: those lines use the automatic level. */
    private static bool $reading = false;

    /** The level each log file had before the setting changed it. */
    private static ?WeakMap $ownLevels = null;

    public static function allows(string $level): bool
    {
        return (self::ORDER[$level] ?? 600) >= self::ORDER[self::current()];
    }

    /** debug | info | notice | warning | error */
    public static function current(): string
    {
        $app = app();
        $app->scopedIf(self::CURRENT, fn () => new ArrayObject);
        $kept = $app->make(self::CURRENT);
        if (isset($kept['level'])) {
            return $kept['level'];
        }
        // Too early (providers still registering), or asked by the settings themselves.
        if (self::$reading || ! $app->isBooted() || ! ConfProvider::isRegistered(Module::FOUNDATION)) {
            return self::automatic();
        }

        self::$reading = true;
        try {
            $chosen = (string) ConfProvider::from(Module::FOUNDATION)->log_level;
        } catch (\Throwable) {
            return self::automatic();
        } finally {
            self::$reading = false;
        }

        $byHand = in_array($chosen, self::LEVELS, true);
        self::applyToLogFile($byHand ? $chosen : null);

        return $kept['level'] = $byHand ? $chosen : self::automatic();
    }

    /** Read the setting again (it was just changed). */
    public static function forget(): void
    {
        app()->forgetInstance(self::CURRENT);
    }

    private static function automatic(): string
    {
        return config('app.debug') ? 'debug' : 'info';
    }

    /**
     * Only the file or stderr the app writes to: a Slack or mail handler keeps its own level, and
     * so does a second file that takes only the worse lines.
     * Null: back to the app's own level (a queue worker outlives a change of the setting).
     */
    private static function applyToLogFile(?string $level): void
    {
        self::$ownLevels ??= new WeakMap;
        if ($level === null && count(self::$ownLevels) === 0) {
            return;
        }

        try {
            $logger = Log::getLogger();
            $files = array_filter(method_exists($logger, 'getHandlers') ? $logger->getHandlers() : [], fn ($handler) => $handler instanceof StreamHandler);
            foreach ($files as $handler) {
                self::$ownLevels[$handler] ??= $handler->getLevel();
            }
            $lowest = min([Level::Emergency->value, ...array_map(fn ($handler) => self::$ownLevels[$handler]->value, $files)]);
            foreach ($files as $handler) {
                // A file for the worse lines only (an errors file beside the full one) stays that.
                if (self::$ownLevels[$handler]->value > $lowest) {
                    continue;
                }
                $handler->setLevel($level === null ? self::$ownLevels[$handler] : Level::fromName($level));
            }
        } catch (\Throwable) {
            // The log keeps the app's LOG_LEVEL.
        }
    }
}
