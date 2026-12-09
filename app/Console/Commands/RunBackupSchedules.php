<?php

namespace App\Console\Commands;

use App\Support\Backups\BackupSchedules;
use Illuminate\Console\Command;

class RunBackupSchedules extends Command
{
    protected $signature = 'backups:run-schedules';

    protected $description = 'Back up the databases whose own backup schedule is due this minute';

    public function handle(BackupSchedules $schedules): int
    {
        $ran = $schedules->runDue();
        $this->info("Started {$ran['started']} scheduled backup(s), skipped {$ran['skipped']}.");

        return self::SUCCESS;
    }
}
