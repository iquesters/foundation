<?php

namespace Iquesters\Foundation\Console;

use Illuminate\Console\Command;
use Iquesters\Foundation\Support\Deploying;

/** What must finish before the new version goes live. The first word is "none" or "waiting", for the deploy script. */
class DeployRemainingCommand extends Command
{
    protected $signature = 'deploy:remaining';

    protected $description = 'Say what is still going on before a new version goes live';

    public function handle(): int
    {
        $remaining = Deploying::remaining();
        $this->line($remaining === [] ? 'none' : 'waiting '.implode(', ', array_map(fn ($label, $count) => "{$count} {$label}", array_keys($remaining), $remaining)));

        return self::SUCCESS;
    }
}
