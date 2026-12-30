<?php

namespace App\Console\Commands;

use App\Support\Updates\PanelUpdates;
use App\Support\Updates\UpdateSource;
use Illuminate\Console\Command;

class CheckPanelUpdates extends Command
{
    protected $signature = 'panel:check-updates';

    protected $description = 'Check for a newer ServerOS release';

    public function handle(): int
    {
        if (! PanelUpdates::hasSource()) {
            $this->line('This build has no update source of its own.');

            return self::SUCCESS;
        }

        $check = PanelUpdates::check();
        if (! $check['reached']) {
            $this->warn('Couldn’t reach '.UpdateSource::feedUrl().'.');

            return self::FAILURE;
        }
        $available = PanelUpdates::available();
        $this->line($available === null ? 'ServerOS '.PanelUpdates::current().' is the newest.' : "ServerOS {$available['version']} is out.");

        return self::SUCCESS;
    }
}
