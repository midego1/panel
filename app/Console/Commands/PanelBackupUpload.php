<?php

namespace App\Console\Commands;

use App\Support\Updates\PanelBackups;
use App\Support\Updates\PanelOffsite;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * serveros-panel backup pipes each backup here, as a tar, when a destination
 * is chosen in Settings › General. It's encrypted before any of it leaves.
 */
class PanelBackupUpload extends Command
{
    protected $signature = 'panel:backup-upload {stamp? : the backup’s name, like 20261205-031700} {--enabled : only say whether backups go to a destination}';

    protected $description = 'Encrypt a backup of the install read from stdin and send it to the destination chosen in the panel';

    /** Where the backup is read from; tests point it at a file. */
    public static string $source = 'php://stdin';

    public function handle(PanelOffsite $offsite): int
    {
        $settings = PanelBackups::offsite();
        $destination = $settings['destination'];
        if ($destination === null || $settings['public_key'] === null) {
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
        $stdin = fopen(self::$source, 'rb');
        try {
            if ($stdin === false || $destination->settings === null) {
                throw new RuntimeException('Couldn’t read the backup.');
            }
            $sent = $offsite->send($stdin, $destination->settings, $settings['public_key'], PanelOffsite::folder(PanelBackups::installId()), $stamp, $settings['keep']);
        } catch (RuntimeException $e) {
            PanelBackups::recordOffsite(false, $e->getMessage());
            $this->error("Couldn’t send the backup to {$destination->name}: {$e->getMessage()}");

            return self::FAILURE;
        }

        PanelBackups::recordOffsite(true, $sent['warning']);
        $this->line("Sent to {$destination->name}, encrypted: {$sent['key']} (".number_format($sent['bytes'] / 1048576, 1).' MB)'
            .($sent['removed'] > 0 ? ", removed {$sent['removed']} older" : '').'.');
        if ($sent['warning'] !== null) {
            $this->error($sent['warning']);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
