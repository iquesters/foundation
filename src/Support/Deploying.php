<?php

namespace Iquesters\Foundation\Support;

use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Putting a new version live without breaking what is in the middle of something.
 * The deploy script runs deploy:pause, waits until deploy:remaining says nothing is left,
 * switches the version, then runs deploy:resume. There is no fixed waiting time: a module
 * says what must finish and counts what is still going on.
 *
 *   Deploying::finishFirst('payment', 'online payments', fn (): int => ...);   // provider boot()
 *       ...for what goes on over several pages, e.g. someone at the payment window;
 *   Deploying::work('member imports', fn () => ...);
 *       ...around work in one go that must not be cut off (an import, a merge, sending a message):
 *       it counts until it is done or its process has really ended;
 *   Deploying::whenOver('payment', fn (int $seconds) => ...);  // e.g. move deadlines by the wait
 *
 * While on(): what is going on goes on, someone new waits in line, queued jobs stay in the queue
 * (the worker takes none), and deadlines are read against clock(), which stands still.
 *
 * Kept in a file of the storage folder: every process of the server sees it, also while the
 * database changes. (Several servers need a shared storage folder.)
 */
final class Deploying
{
    /** @var array<string, array{0: string, 1: Closure(): int}> */
    private static array $work = [];

    /** @var array<string, Closure(int): void> */
    private static array $over = [];

    public static function finishFirst(string $key, string $label, Closure $count): void
    {
        self::$work[$key] = [$label, $count];
    }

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
     * Work that must not be cut off. A lock on a small file says it is going on: the system frees
     * it when the process ends in any way, so a crash can't keep a deploy waiting.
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
    private static function working(): array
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

    /** @return array<string, int> label => how many are still going on (only those above 0) */
    public static function remaining(): array
    {
        $remaining = self::working();
        foreach (self::$work as [$label, $count]) {
            if (($left = $count()) > 0) {
                $remaining[$label] = ($remaining[$label] ?? 0) + $left;
            }
        }

        return $remaining;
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
