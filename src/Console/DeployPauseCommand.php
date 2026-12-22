<?php

namespace Iquesters\Foundation\Console;

use Illuminate\Console\Command;
use Iquesters\Foundation\Support\Deploying;
use Iquesters\Foundation\System\Traits\Loggable;

/** The database is about to change for a new version: new payments wait in line (Support\Deploying). */
class DeployPauseCommand extends Command
{
    use Loggable;

    protected $signature = 'deploy:pause';

    protected $description = 'Keep new payments and queued jobs waiting while the database changes';

    public function handle(): int
    {
        Deploying::pause();
        static::logInfo('New payments wait: a new version goes live');
        $this->info('New payments wait in line now. deploy:resume opens them again.');

        return self::SUCCESS;
    }
}
