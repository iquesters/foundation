<?php

namespace Iquesters\Foundation\Console;

use Illuminate\Console\Command;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Models\Activity;
use Iquesters\Foundation\Models\ActivityMeta;
use Iquesters\Foundation\Support\ConfProvider;

/**
 * Deletes what the activity log has kept long enough: IP addresses and devices after
 * activity_device_days, whole entries after activity_days. 0 (both, by default): kept.
 */
class ActivityPruneCommand extends Command
{
    private const BATCH = 1000;

    protected $signature = 'activity:prune {--dry-run : Only say how many}';

    protected $description = 'Delete activity log entries, and IP addresses and devices, older than the settings say';

    public function handle(): int
    {
        $conf = ConfProvider::from(Module::FOUNDATION);
        $this->prune('entries', (int) $conf->activity_days, fn ($before) => Activity::query()->where('created_at', '<', $before));
        $this->prune('IP addresses and devices', (int) $conf->activity_device_days,
            fn ($before) => ActivityMeta::query()->whereIn('meta_key', ActivityLog::DEVICE_KEYS)->where('created_at', '<', $before));

        return self::SUCCESS;
    }

    private function prune(string $what, int $days, callable $query): void
    {
        if ($days <= 0) {
            $this->line("  {$what}: kept (no limit set)");

            return;
        }
        $before = now()->subDays($days);
        if ($this->option('dry-run')) {
            $this->line("  {$what}: ".$query($before)->count()." older than {$days} days");

            return;
        }
        $deleted = 0;
        // In small steps: one big delete would hold up everyone writing to the log.
        while (($count = $query($before)->limit(self::BATCH)->delete()) > 0) {
            $deleted += $count;
        }
        $this->line("  {$what}: {$deleted} deleted (older than {$days} days)");
    }
}
