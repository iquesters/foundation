<?php

namespace Iquesters\Foundation\Console;

use Illuminate\Console\Command;
use Iquesters\Foundation\Support\Deploying;
use Iquesters\Foundation\System\Traits\Loggable;

/** The new version is live (or the deploy was stopped): those waiting in line go on. Nothing to do when it wasn't paused. */
class DeployResumeCommand extends Command
{
    use Loggable;

    protected $signature = 'deploy:resume';

    protected $description = 'Open payments again after a new version went live';

    public function handle(): int
    {
        $seconds = Deploying::resume();
        if ($seconds !== null) {
            static::logInfo('Payments are open again', ['seconds' => $seconds]);
        }
        $this->info($seconds === null ? 'It was not paused.' : "Open again after {$seconds} seconds.");

        return self::SUCCESS;
    }
}
