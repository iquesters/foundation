<?php

namespace Iquesters\Foundation\Console;

use Illuminate\Console\Command;
use Iquesters\Foundation\Support\Deploying;

/** Long work going on now (an import, a merge). The first word is "none" or "running", for the deploy script; nothing waits for it. */
class DeployRemainingCommand extends Command
{
    protected $signature = 'deploy:remaining';

    protected $description = 'Say which long work is going on, before a new version goes live';

    public function handle(): int
    {
        $remaining = Deploying::remaining();
        $this->line($remaining === [] ? 'none' : 'running '.implode(', ', array_map(fn ($label, $count) => "{$count} {$label}", array_keys($remaining), $remaining)));

        return self::SUCCESS;
    }
}
