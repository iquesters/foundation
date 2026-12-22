<?php

namespace Iquesters\Foundation\Support;

use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Putting a new version live. In a normal release nobody waits: the new version starts beside the
 * old one, which gets a minute to finish the requests it is answering (a call to another service
 * takes seconds). What is saved here is saved whole or not at all; what another service did, we
 * ask it about afterwards (payment:sync-online).
 *
 * Only while the database changes in a way the old version can't work with (deploy.sh
 * --planned-pause) it is on(): from deploy:pause to deploy:resume. New payers wait in line, queued
 * jobs stay in the queue, and deadlines are read against clock(), which stands still.
 *
 *   Deploying::whenOver('payment', fn (int $seconds) => ...);  // provider boot(): move deadlines by the pause
 *   Deploying::work('member imports', fn () => ...);
 *       ...around long work in one go. Nothing waits for it: the deploy script says that it is
 *       going on (deploy:remaining), so that you can choose a better moment.
 *
 * Kept in a file of the storage folder: every process of the server sees it, also while the
 * database changes. (Several servers need a shared storage folder.)
 */
final class Deploying
{
    /** @var array<string, Closure(int): void> */
    private static array $over = [];

    public static function whenOver(string $key, Closure $then): void
    {
        self::$over[$key] = $then;
    }

    public static function on(): bool
    {
        return self::since() !== null;
    }

    public static function since(): ?Carbon
    {
        clearstatcache(true, self::file());
        $since = is_file(self::file()) ? (int) @file_get_contents(self::file()) : 0;

        return $since > 0 ? Carbon::createFromTimestamp($since) : null;
    }

    /** The time deadlines are read against: it stands still while a new version goes live. */
    public static function clock(): Carbon
    {
        return self::since() ?? Carbon::now();
    }

    /** Again while on: the first start stays. */
    public static function pause(): void
    {
        if (self::on()) {
            return;
        }
        $temporary = self::file().'.new';
        if (@file_put_contents($temporary, (string) Carbon::now()->getTimestamp()) === false || ! @rename($temporary, self::file())) {
            throw new \RuntimeException('The pause could not be written to '.self::file());
        }
    }

    /**
     * Long work worth telling before a deploy. A lock on a small file says it is going on: the
     * system frees it when the process ends in any way.
     *
     * @template T
     *
     * @param  Closure(): T  $do
     * @return T
     */
    public static function work(string $label, Closure $do): mixed
    {
        $path = null;
        $lock = false;
        if (is_dir($folder = self::folder()) || @mkdir($folder, 0775, true) || is_dir($folder)) {
            $path = $folder.'/'.bin2hex($label).'-'.bin2hex(random_bytes(8)).'.lock';
            $lock = @fopen($path, 'x');
            if ($lock) {
                flock($lock, LOCK_EX | LOCK_NB);
            }
        }
        try {
            return $do(); // Also when it could not be counted: that is never a reason not to do it.
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
                @unlink($path);
            }
        }
    }

    /** @return array<string, int> label => how many of work() are going on */
    public static function remaining(): array
    {
        $going = [];
        foreach (glob(self::folder().'/*.lock') ?: [] as $path) {
            $file = @fopen($path, 'r');
            if (! $file) {
                continue; // Just finished.
            }
            // Free: its process has ended (or is about to lock it, a moment after making it).
            if (flock($file, LOCK_SH | LOCK_NB)) {
                flock($file, LOCK_UN);
                fclose($file);
                if ((int) @filemtime($path) < time() - 60) {
                    @unlink($path);
                }

                continue;
            }
            fclose($file);
            $label = (string) @hex2bin(strtok(basename($path), '-'));
            $going[$label] = ($going[$label] ?? 0) + 1;
        }

        return $going;
    }

    /** @return int|null how long it was on, in seconds; null when it wasn't */
    public static function resume(): ?int
    {
        $since = self::since();
        if (! $since) {
            return null;
        }
        $seconds = max(0, Carbon::now()->getTimestamp() - $since->getTimestamp());
        // All of them or none: run again after a failure it moves nothing twice.
        DB::transaction(function () use ($seconds) {
            foreach (self::$over as $then) {
                $then($seconds);
            }
        });
        if (! @unlink(self::file()) && is_file(self::file())) {
            throw new \RuntimeException('The pause could not be ended: delete '.self::file());
        }

        return $seconds;
    }

    private static function folder(): string
    {
        return storage_path('app/working');
    }

    private static function file(): string
    {
        return storage_path('app/deploying');
    }
}
