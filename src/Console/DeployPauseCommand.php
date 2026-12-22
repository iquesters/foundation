<?php

namespace Iquesters\Foundation\Console;

use Illuminate\Console\Command;
use Iquesters\Foundation\Support\Deploying;
use Iquesters\Foundation\System\Traits\Loggable;

/** A new version is about to go live: new payments wait in line, those going on can finish (Support\Deploying). */
class DeployPauseCommand extends Command
{
    use Loggable;

    protected $signature = 'deploy:pause';

    protected $description = 'Let what is going on (payments) finish and keep new ones waiting, before a new version goes live';

    public function handle(): int
    {
        Deploying::pause();
        static::logInfo('New payments wait: a new version goes live');
        $this->info('New ones wait in line now. deploy:remaining says what is still going on; deploy:resume opens again.');

        return self::SUCCESS;
    }
}
