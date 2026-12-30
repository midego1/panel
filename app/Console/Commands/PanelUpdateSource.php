<?php

namespace App\Console\Commands;

use App\Support\Updates\UpdateSource;
use Illuminate\Console\Command;

/**
 * What the server's update script reads before changing this install's image:
 * its configured source and the image that source publishes. One line per
 * value, so the shell can parse it without JSON.
 */
class PanelUpdateSource extends Command
{
    protected $signature = 'panel:update-source';

    protected $description = 'Show where this install gets panel versions and update images';

    public function handle(): int
    {
        $info = UpdateSource::info();

        $this->line('source='.($info['source'] ?? ''));
        $this->line('feed='.($info['feed'] ?? ''));
        $this->line('image='.($info['image'] ?? ''));
        $this->line('repo='.($info['repo'] ?? ''));

        return self::SUCCESS;
    }
}
