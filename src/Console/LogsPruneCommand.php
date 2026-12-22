<?php

namespace Iquesters\Foundation\Console;

use Illuminate\Console\Command;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * Deletes log files not written to for log_keep_days (Modules > Settings > foundation): the
 * app's own (storage/logs) and those in the folders of LOG_PRUNE_DIRS, e.g. the web server's
 * access logs. Only *.log and *.log.gz directly in these folders. 0: kept.
 */
class LogsPruneCommand extends Command
{
    use Loggable;

    protected $signature = 'logs:prune {--dry-run : Only say which}';

    protected $description = 'Delete log files older than the setting log_keep_days says';

    public function handle(): int
    {
        $days = (int) ConfProvider::from(Module::FOUNDATION)->log_keep_days;
        if ($days <= 0) {
            $this->line('  Log files: kept (no limit set)');

            return self::SUCCESS;
        }

        $before = now()->subDays($days)->getTimestamp();
        $deleted = 0;
        $failed = [];
        foreach ($this->folders() as $folder) {
            foreach (array_merge(glob($folder.'/*.log') ?: [], glob($folder.'/*.log.gz') ?: []) as $file) {
                if (is_link($file) || ! is_file($file) || (int) @filemtime($file) >= $before) {
                    continue;
                }
                if ($this->option('dry-run')) {
                    $this->line("  {$file}");
                } elseif (@unlink($file)) {
                    $deleted++;
                } else {
                    $failed[] = $file;
                }
            }
        }

        if (! $this->option('dry-run')) {
            $this->line("  Log files: {$deleted} deleted (older than {$days} days)");
        }
        if ($failed) {
            static::logWarning('Old log files could not be deleted', ['files' => count($failed), 'first' => $failed[0]]);
            $this->error('  Could not delete '.count($failed).' file(s), e.g. '.$failed[0]);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** @return array<int, string> existing folders; an extra one must be a full path */
    private function folders(): array
    {
        $extra = array_filter(
            array_map(fn ($folder) => rtrim(trim($folder), '/\\'), explode(',', (string) config('foundation.log_prune_dirs'))),
            fn ($folder) => preg_match('#^(/|[A-Za-z]:[/\\\\])[^/\\\\]#', $folder) === 1
        );

        return array_values(array_filter(array_unique([storage_path('logs'), ...$extra]), 'is_dir'));
    }
}
