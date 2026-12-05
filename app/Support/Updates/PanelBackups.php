<?php

namespace App\Support\Updates;

use App\Models\BackupDestination;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * When the server backs the install up, and how many backups it keeps. The
 * panel only keeps the choice: serveros-panel on the server reads it with
 * panel:backup-schedule and writes its cron from it.
 *
 * Each backup can also go, encrypted, to one of the workspace's S3
 * destinations (PanelOffsite), keeping its own number there. Only the
 * public half of the recovery key is kept here.
 */
final class PanelBackups
{
    public const TIME = '03:17';

    public const KEEP = 14;

    public const OFFSITE_KEEP = 14;

    /** @return array{frequency: 'daily'|'weekly', time: string, weekday: int, keep: int} */
    public static function settings(): array
    {
        $row = DB::table('install_identity')->where('id', 1)->first(['backup_time', 'backup_weekday', 'backup_keep']);
        $time = is_string($row->backup_time ?? null) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $row->backup_time) === 1 ? $row->backup_time : self::TIME;
        $weekday = is_numeric($row->backup_weekday ?? null) ? (int) $row->backup_weekday : null;
        $keep = is_numeric($row->backup_keep ?? null) ? (int) $row->backup_keep : self::KEEP;

        return [
            'frequency' => $weekday === null ? 'daily' : 'weekly',
            'time' => $time,
            'weekday' => $weekday ?? 0,
            'keep' => max(1, min(365, $keep)),
        ];
    }

    /** @param array{frequency: string, time: string, weekday?: int|null, keep: int} $settings */
    public static function save(array $settings): void
    {
        self::row();
        DB::table('install_identity')->where('id', 1)->update([
            'backup_time' => $settings['time'],
            'backup_weekday' => $settings['frequency'] === 'weekly' ? (int) ($settings['weekday'] ?? 0) : null,
            'backup_keep' => $settings['keep'],
        ]);
    }

    /** What serveros-panel reads: "minute hour weekday keep", the weekday a cron field. */
    public static function forServer(): string
    {
        $settings = self::settings();
        [$hour, $minute] = array_map('intval', explode(':', $settings['time']));

        return sprintf('%d %d %s %d', $minute, $hour, $settings['frequency'] === 'weekly' ? (string) $settings['weekday'] : '*', $settings['keep']);
    }

    /**
     * Where backups also go, and how they're locked. The destination is null
     * when none is chosen, or the chosen one was removed or isn't S3.
     *
     * @return array{destination: BackupDestination|null, keep: int, public_key: string|null, sent_at: CarbonImmutable|null, error: string|null}
     */
    public static function offsite(): array
    {
        $row = DB::table('install_identity')->where('id', 1)->first(['backup_destination_id', 'backup_offsite_keep', 'backup_public_key', 'backup_offsite_at', 'backup_offsite_error']);
        $destination = is_numeric($row->backup_destination_id ?? null)
            ? BackupDestination::query()->whereKey((int) $row->backup_destination_id)->where('type', 's3')->first()
            : null;
        $keep = is_numeric($row->backup_offsite_keep ?? null) ? (int) $row->backup_offsite_keep : self::OFFSITE_KEEP;

        return [
            'destination' => $destination,
            'keep' => max(1, min(365, $keep)),
            'public_key' => is_string($row->backup_public_key ?? null) && $row->backup_public_key !== '' ? $row->backup_public_key : null,
            'sent_at' => is_string($row->backup_offsite_at ?? null) ? CarbonImmutable::parse($row->backup_offsite_at) : null,
            'error' => is_string($row->backup_offsite_error ?? null) ? $row->backup_offsite_error : null,
        ];
    }

    public static function saveOffsite(?int $destinationId, int $keep): void
    {
        self::row();
        $changed = DB::table('install_identity')->where('id', 1)->value('backup_destination_id') != $destinationId;
        DB::table('install_identity')->where('id', 1)->update([
            'backup_destination_id' => $destinationId,
            'backup_offsite_keep' => $keep,
        ] + ($changed ? ['backup_offsite_at' => null, 'backup_offsite_error' => null] : []));
    }

    /** A new recovery key's public half. Backups sent before it still need the old key. */
    public static function savePublicKey(string $public): void
    {
        self::row();
        DB::table('install_identity')->where('id', 1)->update(['backup_public_key' => $public]);
    }

    /** How the last upload went: whether the backup got there, and what went wrong, if anything. */
    public static function recordOffsite(bool $sent, ?string $error = null): void
    {
        DB::table('install_identity')->where('id', 1)->update([
            'backup_offsite_error' => $error === null ? null : mb_substr($error, 0, 500),
        ] + ($sent ? ['backup_offsite_at' => now()] : []));
    }

    /** The install's id, so two installs sending to one bucket never remove each other's backups. */
    public static function installId(): string
    {
        self::row();

        return (string) DB::table('install_identity')->where('id', 1)->value('install_id');
    }

    /**
     * @return array{frequency: 'daily'|'weekly', time: string, weekday: int, keep: int, updater: bool, offsite: array{destinationId: int|null, destinationName: string|null, keep: int, key: string|null, sentAt: string|null, error: string|null, destinations: list<array{id: int, name: string, where: string}>}}
     */
    public static function props(Workspace $workspace): array
    {
        $offsite = self::offsite();
        $destinations = array_values($workspace->backupDestinations()->where('type', 's3')->orderBy('name')->get()
            ->map(fn (BackupDestination $d): array => ['id' => $d->id, 'name' => $d->name, 'where' => $d->describe()])
            ->all());

        return self::settings() + [
            'updater' => PanelUpdates::updaterSeen(),
            'offsite' => [
                'destinationId' => $offsite['destination']?->id,
                'destinationName' => $offsite['destination']?->name,
                'keep' => $offsite['keep'],
                'key' => $offsite['public_key'] === null ? null : PanelBackupCipher::fingerprint($offsite['public_key']),
                'sentAt' => $offsite['sent_at']?->toIso8601String(),
                'error' => $offsite['error'],
                'destinations' => $destinations,
            ],
        ];
    }

    private static function row(): void
    {
        DB::table('install_identity')->insertOrIgnore(['id' => 1, 'install_id' => (string) Str::uuid(), 'created_at' => now()]);
    }
}
