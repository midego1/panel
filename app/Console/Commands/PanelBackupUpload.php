<?php

namespace App\Console\Commands;

use App\Models\Activity;
use App\Models\BackupDestination;
use App\Support\Updates\PanelBackups;
use App\Support\Updates\PanelOffsite;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * serveros-panel backup pipes each backup here, as a tar, when a destination
 * is chosen in Settings › General. It's encrypted before any of it leaves.
 * Then, once the whole backup was read without an error, the script asks
 * again with --finish, which removes the oldest beyond the number to keep;
 * if reading it failed, --discard removes what was sent.
 */
class PanelBackupUpload extends Command
{
    protected $signature = 'panel:backup-upload
        {stamp? : the backup’s name, like 20261205-031700}
        {--enabled : only say whether backups go to a destination}
        {--finish : the backup was read whole: remove the oldest beyond the number to keep}
        {--discard : reading the backup failed: remove what was sent}';

    protected $description = 'Encrypt a backup of the install read from stdin and send it to the destination chosen in the panel';

    /** Where the backup is read from; tests point it at a file. */
    public static string $source = 'php://stdin';

    public function handle(PanelOffsite $offsite): int
    {
        $settings = PanelBackups::offsite();
        $destination = $settings['destination'];
        if ($destination === null || $settings['public_key'] === null) {
            if ($settings['missing']) {
                PanelBackups::recordFailure('The destination chosen for these backups was removed, so nothing was sent. Choose another in Settings › General.');
            }
            if (! $this->option('enabled')) {
                $this->error('No destination is chosen for backups in Settings › General.');
            }

            return self::FAILURE;
        }
        if ($this->option('enabled')) {
            $this->line($destination->name);

            return self::SUCCESS;
        }

        $stamp = $this->argument('stamp');
        $stamp = is_string($stamp) ? $stamp : '';
        $folder = PanelOffsite::folder(PanelBackups::installId());
        try {
            if ($destination->settings === null) {
                throw new RuntimeException('The destination has no settings.');
            }
            if ($this->option('discard')) {
                $offsite->discard($destination->settings, $folder, $stamp);
                $this->failed($destination, 'The backup on the server couldn’t be read whole, so the copy sent was removed.');

                return self::FAILURE;
            }
            if ($this->option('finish')) {
                return $this->finish($offsite, $destination, $destination->settings, $folder, $stamp, $settings['keep']);
            }

            $stdin = fopen(self::$source, 'rb');
            if ($stdin === false) {
                throw new RuntimeException('Couldn’t read the backup.');
            }
            $sent = $offsite->send($stdin, $destination->settings, $settings['public_key'], $folder, $stamp);
        } catch (Throwable $e) {
            if (! $e instanceof RuntimeException) {
                report($e);
            }
            $this->failed($destination, $e->getMessage());

            return self::FAILURE;
        }

        $this->line("Sent to {$destination->name}, encrypted: {$sent['key']} (".number_format($sent['bytes'] / 1048576, 1).' MB).');

        return self::SUCCESS;
    }

    /** @param array{endpoint: string, region: string, bucket: string, access_key: string, secret_key: string, path_style: bool, prefix: string} $settings */
    private function finish(PanelOffsite $offsite, BackupDestination $destination, array $settings, string $folder, string $stamp, int $keep): int
    {
        try {
            $removed = $offsite->finish($settings, $folder, $stamp, $keep);
        } catch (Throwable $e) {
            if (! $e instanceof RuntimeException) {
                report($e);
            }
            PanelBackups::recordSent('The backup got there, but older ones weren’t removed: '.$e->getMessage());
            $this->error("The backup got there, but older ones weren’t removed: {$e->getMessage()}");

            return self::FAILURE;
        }
        PanelBackups::recordSent();
        if ($removed > 0) {
            $this->line("Removed {$removed} older from {$destination->name}.");
        }

        return self::SUCCESS;
    }

    /**
     * Records it, and says so in Activity the first time after things
     * worked: nothing failed before, or the last backup got there since (a
     * warning after it got there, like older ones not removed, counts as
     * having got there).
     */
    private function failed(BackupDestination $destination, string $error): void
    {
        $before = PanelBackups::offsite();
        PanelBackups::recordFailure($error);
        $worked = $before['failed_at'] === null || ($before['sent_at'] !== null && $before['sent_at']->gte($before['failed_at']));
        if ($worked) {
            Activity::system($destination->workspace_id, 'panel.offsite_failed', 'ServerOS', meta: ['destination' => $destination->name, 'error' => $error]);
        }
        $this->error("Couldn’t send the backup to {$destination->name}: {$error}");
    }
}
