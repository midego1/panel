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
     * when none is chosen, or when the chosen one was removed or isn't S3 any
     * more ($missing says which).
     *
     * @return array{destination: BackupDestination|null, chosen: int|null, missing: bool, keep: int, public_key: string|null, pending_key: string|null, since: CarbonImmutable|null, sent_at: CarbonImmutable|null, failed_at: CarbonImmutable|null, error: string|null}
     */
    public static function offsite(): array
    {
        $row = DB::table('install_identity')->where('id', 1)->first([
            'backup_destination_id', 'backup_offsite_keep', 'backup_public_key', 'backup_public_key_pending',
            'backup_offsite_since', 'backup_offsite_at', 'backup_offsite_failed_at', 'backup_offsite_error',
        ]);
        $chosen = is_numeric($row->backup_destination_id ?? null) ? (int) $row->backup_destination_id : null;
        $destination = $chosen === null ? null : BackupDestination::query()->whereKey($chosen)->where('type', 's3')->first();
        $keep = is_numeric($row->backup_offsite_keep ?? null) ? (int) $row->backup_offsite_keep : self::OFFSITE_KEEP;
        $text = fn (string $column): ?string => is_string($row->{$column} ?? null) && $row->{$column} !== '' ? $row->{$column} : null;
        $time = fn (string $column): ?CarbonImmutable => ($value = $text($column)) === null ? null : CarbonImmutable::parse($value);

        return [
            'destination' => $destination,
            'chosen' => $chosen,
            'missing' => $chosen !== null && $destination === null,
            'keep' => max(1, min(365, $keep)),
            'public_key' => $text('backup_public_key'),
            'pending_key' => $text('backup_public_key_pending'),
            'since' => $time('backup_offsite_since'),
            'sent_at' => $time('backup_offsite_at'),
            'failed_at' => $time('backup_offsite_failed_at'),
            'error' => $text('backup_offsite_error'),
        ];
    }

    public static function saveOffsite(?int $destinationId, int $keep): void
    {
        self::row();
        $changed = DB::table('install_identity')->where('id', 1)->value('backup_destination_id') != $destinationId;
        DB::table('install_identity')->where('id', 1)->update([
            'backup_destination_id' => $destinationId,
            'backup_offsite_keep' => $keep,
        ] + ($changed ? [
            'backup_offsite_since' => $destinationId === null ? null : now(),
            'backup_offsite_at' => null,
            'backup_offsite_failed_at' => null,
            'backup_offsite_error' => null,
        ] : []));
    }

    /** Whether the install's own backups go to this destination. */
    public static function uses(BackupDestination $destination): bool
    {
        return (int) DB::table('install_identity')->where('id', 1)->value('backup_destination_id') === $destination->id;
    }

    /**
     * Why this workspace can't be deleted yet, on its own or with its owner's
     * account: it holds the destination the install's own backups go to,
     * which deleting it would delete too.
     */
    public static function blocksDeleting(Workspace $workspace): ?string
    {
        $chosen = DB::table('install_identity')->where('id', 1)->value('backup_destination_id');
        $name = is_numeric($chosen) ? BackupDestination::query()->whereKey((int) $chosen)->where('workspace_id', $workspace->id)->value('name') : null;

        if ($name === null) {
            return null;
        }
        $replace = ['destination' => $name, 'workspace' => $workspace->name];
        $text = 'ServerOS’s own backups go to :destination in :workspace. Choose another destination for them in Settings › General first.';

        return is_string($line = __($text, $replace)) ? $line : strtr($text, [':destination' => $name, ':workspace' => $workspace->name]);
    }

    /**
     * A new key's public half, kept aside: backups keep using the current
     * key until someone proves they saved the new one (confirmKey).
     */
    public static function savePendingKey(string $public): void
    {
        self::row();
        DB::table('install_identity')->where('id', 1)->update(['backup_public_key_pending' => $public]);
    }

    /**
     * Makes the pending key the one backups use, if it's still $public: a
     * key made meanwhile is never switched to unchecked. Backups sent before
     * still need the old key.
     */
    public static function confirmKey(string $public): bool
    {
        return DB::table('install_identity')->where('id', 1)->where('backup_public_key_pending', $public)->update([
            'backup_public_key' => $public,
            'backup_public_key_pending' => null,
        ]) === 1;
    }

    /** A backup got there; $warning when something after it didn't work. */
    public static function recordSent(?string $warning = null): void
    {
        DB::table('install_identity')->where('id', 1)->update([
            'backup_offsite_at' => now(),
            'backup_offsite_failed_at' => $warning === null ? null : now(),
            'backup_offsite_error' => $warning === null ? null : mb_substr($warning, 0, 500),
        ]);
    }

    /** A backup didn't get there. The last one that did is kept. */
    public static function recordFailure(string $error): void
    {
        DB::table('install_identity')->where('id', 1)->update([
            'backup_offsite_failed_at' => now(),
            'backup_offsite_error' => mb_substr($error, 0, 500),
        ]);
    }

    /**
     * Since when nothing has got there, when that's longer than two backups'
     * time (and a few hours): null while things look fine.
     */
    public static function staleSince(): ?CarbonImmutable
    {
        $offsite = self::offsite();
        $from = $offsite['sent_at'] ?? $offsite['since'];
        if (($offsite['destination'] === null && ! $offsite['missing']) || $from === null) {
            return null;
        }
        $days = self::settings()['frequency'] === 'weekly' ? 7 : 1;

        return $from->addDays(2 * $days)->addHours(6)->isPast() ? $from : null;
    }

    /** The install's id, so two installs sending to one bucket never remove each other's backups. */
    public static function installId(): string
    {
        self::row();

        return (string) DB::table('install_identity')->where('id', 1)->value('install_id');
    }

    /**
     * @return array{frequency: 'daily'|'weekly', time: string, weekday: int, keep: int, updater: bool, offsite: array{destinationId: int|null, destinationName: string|null, missing: bool, keep: int, key: string|null, pendingKey: string|null, sentAt: string|null, failedAt: string|null, error: string|null, staleSince: string|null, destinations: list<array{id: int, name: string, where: string}>}}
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
                'missing' => $offsite['missing'],
                'keep' => $offsite['keep'],
                'key' => $offsite['public_key'] === null ? null : PanelBackupCipher::fingerprint($offsite['public_key']),
                'pendingKey' => $offsite['pending_key'] === null ? null : PanelBackupCipher::fingerprint($offsite['pending_key']),
                'sentAt' => $offsite['sent_at']?->toIso8601String(),
                'failedAt' => $offsite['failed_at']?->toIso8601String(),
                'error' => $offsite['error'],
                'staleSince' => self::staleSince()?->toIso8601String(),
                'destinations' => $destinations,
            ],
        ];
    }

    private static function row(): void
    {
        DB::table('install_identity')->insertOrIgnore(['id' => 1, 'install_id' => (string) Str::uuid(), 'created_at' => now()]);
    }
}
