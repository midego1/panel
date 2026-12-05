<?php

namespace App\Support\Backups;

use App\Models\Activity;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\User;
use App\Support\DaemonJobQueue;
use App\Support\Health\JobAlerts;
use RuntimeException;

class BackupRunner
{
    private const int TIMEOUT_SECS = 6 * 3600;

    /** What a machine keeps of each service when nobody chose, and what daemons that can't be told keep. */
    public const int KEPT_ON_MACHINE = 7;

    public const int FEWEST_KEPT = 2;

    public const int MOST_KEPT = 90;

    public const int PRE_DEPLOYS_KEPT = 3;

    public function __construct(private readonly DaemonJobQueue $queue) {}

    /** How many backups of each service the machine keeps to restore from. */
    public static function keeps(Machine $machine): int
    {
        return DaemonJobQueue::canChooseBackupKeep($machine)
            ? max(self::FEWEST_KEPT, min(self::MOST_KEPT, (int) ($machine->backup_keep ?? self::KEPT_ON_MACHINE)))
            : self::KEPT_ON_MACHINE;
    }

    /**
     * How many of the newest backups of a service can be restored. A daemon
     * that always keeps 7 takes its pre-restore snapshot before it reads the
     * backup, and that snapshot prunes the oldest one kept: restoring it
     * would delete it first. A daemon that can be told how many to keep
     * leaves the backup being restored alone.
     */
    public static function restorable(Machine $machine): int
    {
        return DaemonJobQueue::canChooseBackupKeep($machine) ? self::keeps($machine) : self::KEPT_ON_MACHINE - 1;
    }

    /**
     * Whether the backup can't be restored because it's no longer on the
     * machine, or is the oldest one there: the reason, or null. What the
     * machine listed counts for more than the number it keeps, except for
     * a deploy's snapshots, which later deploys remove without a list.
     *
     * @param  list<int>  $kept  the service's backups on the machine by count, newest first
     */
    private static function notRestorable(Backup $backup, array $kept): ?string
    {
        if ($backup->on_machine === false) {
            return "{$backup->machine->name} no longer has it. Restoring from the destination isn’t supported yet.";
        }
        if ($backup->on_machine === true && $backup->trigger !== 'pre-deploy' && DaemonJobQueue::canVerifyBackups($backup->machine)) {
            return null;
        }

        $restorable = $backup->trigger === 'pre-deploy' ? $kept : array_slice($kept, 0, self::restorable($backup->machine));

        return match (true) {
            in_array($backup->id, $restorable, true) => null,
            in_array($backup->id, $kept, true) => "It’s the oldest backup {$backup->machine->name} keeps of this service, and the snapshot taken just before a restore would remove it first. Restore a newer one.",
            default => self::notKept($backup),
        };
    }

    /**
     * The number to keep, for the daemon's job: nothing for a daemon that
     * always keeps 7 (it would ignore it anyway).
     *
     * @return array{keep?: int}
     */
    private static function keepFor(Machine $machine): array
    {
        return DaemonJobQueue::canChooseBackupKeep($machine) ? ['keep' => self::keeps($machine)] : [];
    }

    public function unavailable(Machine $machine): ?string
    {
        $destination = $machine->backupDestination;

        return match (true) {
            $destination === null => 'Choose where its backups go first.',
            $destination->status !== 'ready' => "{$destination->name} isn't ready yet.",
            $destination->machine_id === $machine->id => 'A machine can\'t keep its own backups; pick somewhere else.',
            $machine->backupableServices() === [] => self::nothingToBackUp($machine),
            default => $this->queue->unavailable($machine),
        };
    }

    private static function nothingToBackUp(Machine $machine): string
    {
        $managed = array_filter($machine->inventory['services'] ?? [], fn ($s) => is_array($s) && ($s['details']['managed'] ?? null) === 'true');

        return $managed === []
            ? 'Nothing on it is managed by ServerOS yet. Deploy or adopt a service first.'
            : 'Nothing ServerOS manages on it has data to back up. Deploy or adopt an app or database first.';
    }

    /** @throws RuntimeException */
    public function run(Machine $machine, User $user, string $trigger): int
    {
        if (($reason = $this->unavailable($machine)) !== null) {
            throw new RuntimeException($reason);
        }

        /** @var BackupDestination $destination */
        $destination = $machine->backupDestination;
        $prefix = trim(($destination->settings['prefix'] ?? '').'/'.$machine->workspace->slug.'/'.$machine->name, '/');
        $started = 0;

        foreach ($machine->backupableServices() as $service) {
            $backup = $machine->backups()->create([
                'backup_destination_id' => $destination->id,
                'service' => $service['key'],
                'service_name' => $service['name'] ?? $service['key'],
                'trigger' => $trigger,
                'state' => 'queued',
            ]);

            try {
                $job = $this->queue->queue($machine, $user, 'backup_to', [
                    'type' => 'backup_to',
                    'service' => $service['key'],
                    'reason' => $trigger,
                    'prefix' => $prefix,
                    ...self::keepFor($machine),
                    'destination' => $destination->forDaemon(),
                ], $service['key'], self::TIMEOUT_SECS);
                $backup->forceFill(['daemon_job_id' => $job->id])->save();
                $started++;
            } catch (RuntimeException $e) {
                $backup->forceFill(['state' => 'failed', 'error' => $e->getMessage(), 'finished_at' => now()])->save();
                app(JobAlerts::class)->backupFinished($backup);
            }
        }

        return $started;
    }

    public static function record(DaemonJob $job): void
    {
        $backup = Backup::query()->where('daemon_job_id', $job->id)->first();
        if ($backup === null) {
            return;
        }

        $error = is_array($job->error) ? (string) ($job->error['message'] ?? '') : '';
        $state = match ($job->state) {
            'queued', 'running' => $job->state,
            'succeeded' => 'succeeded',
            default => str_contains($error, 'keeps no data outside its container')
                || str_contains($error, 'does not know how to snapshot') ? 'skipped' : 'failed',
        };

        $newlyFailed = $state === 'failed' && $backup->state !== 'failed';
        $newlyFinished = in_array($state, ['succeeded', 'failed'], true) && $backup->state !== $state;

        $backup->forceFill([
            'state' => $state,
            'snapshot' => is_string($job->result['snapshot'] ?? null) ? mb_substr($job->result['snapshot'], 0, 80) : $backup->snapshot,
            'bytes' => is_numeric($job->result['bytes'] ?? null) ? (int) $job->result['bytes'] : $backup->bytes,
            'location' => is_string($job->result['location'] ?? null) ? substr($job->result['location'], 0, 1000) : $backup->location,
            'error' => $state === 'failed' ? substr($error ?: 'The backup failed.', 0, 1000) : null,
            'finished_at' => in_array($state, ['succeeded', 'failed', 'skipped'], true) ? now() : null,
            ...($state === 'succeeded' && DaemonJobQueue::canVerifyBackups($backup->machine) ? self::checked($job->result ?? []) : []),
        ])->save();

        if ($state === 'succeeded') {
            self::noteOnMachine($backup->machine, $backup->service, $backup->service_name, $job->result ?? []);
            $backup->machine->forceFill(['last_backup_at' => now()])->save();
        }
        if ($newlyFailed) {
            Activity::system($backup->machine->workspace_id, 'backup.failed', $backup->service_name, $backup->machine, ['error' => $backup->error]);
        }
        if ($newlyFinished) {
            app(JobAlerts::class)->backupFinished($backup);
        }
    }

    /**
     * What a daemon that checks its backups says about one.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private static function checked(array $result): array
    {
        $verify = is_array($result['verify'] ?? null) ? $result['verify'] : [];
        $outcome = in_array($verify['outcome'] ?? null, Backup::CHECK_OUTCOMES, true) ? $verify['outcome'] : null;
        $text = fn (mixed $value, int $most): ?string => is_string($value) && $value !== '' ? mb_substr($value, 0, $most) : null;

        return [
            'verify_outcome' => $outcome,
            'verify_method' => $outcome === null ? null : $text($verify['method'] ?? null, 100),
            'verify_message' => $outcome === null ? null : $text($verify['message'] ?? null, 2000),
            'duration_ms' => is_int($result['duration_ms'] ?? null) && $result['duration_ms'] >= 0 ? $result['duration_ms'] : null,
            'kept_last_good' => $text($result['kept_last_good'] ?? null, 80),
            'kept_last_good_at_destination' => $text($result['kept_last_good_at_destination'] ?? null, 80),
        ];
    }

    /**
     * Marks which of a service's backups the machine still has, from the
     * list a finished backup or restore sends. One that's gone never comes
     * back. A result without a list (an older daemon) may have removed any
     * of them, so what was listed before no longer counts.
     *
     * @param  array<string, mixed>  $result
     */
    private static function noteOnMachine(Machine $machine, string $service, string $name, array $result): void
    {
        $backups = Backup::query()
            ->where('machine_id', $machine->id)
            ->where('state', 'succeeded')
            ->whereNotNull('snapshot')
            // A recreated container has a new key, and the same snapshots.
            ->where(fn ($q) => $q->where('service', $service)->when(str_starts_with($service, 'docker:'), fn ($q) => $q
                ->orWhere(fn ($q) => $q->where('service', 'like', 'docker:%')->whereIn('service_name', [ltrim($name, '/'), '/'.ltrim($name, '/')]))));

        $listed = DaemonJobQueue::canVerifyBackups($machine) && is_array($result['snapshots_on_machine'] ?? null)
            ? array_map(fn (string $id) => mb_substr($id, 0, 80), array_values(array_filter($result['snapshots_on_machine'], 'is_string')))
            : [];
        if ($listed === []) {
            $backups->where('on_machine', true)->update(['on_machine' => null]);

            return;
        }

        [$there, $missing] = $backups->where(fn ($q) => $q->whereNull('on_machine')->orWhere('on_machine', true))
            ->get(['id', 'snapshot'])
            ->partition(fn (Backup $backup) => in_array($backup->snapshot, $listed, true));
        // A snapshot newer than everything listed was taken after the list.
        $newest = max(array_map(self::takenAt(...), $listed));
        $gone = $missing->filter(fn (Backup $backup) => self::takenAt((string) $backup->snapshot) <= $newest);

        Backup::query()->whereKey($there->modelKeys())->update(['on_machine' => true]);
        Backup::query()->whereKey($gone->modelKeys())->update(['on_machine' => false]);
    }

    /** When a snapshot was taken, which its id starts with. */
    private static function takenAt(string $snapshot): int
    {
        return (int) $snapshot;
    }

    public function cannotRestore(Backup $backup): ?string
    {
        $machine = $backup->machine;

        return match (true) {
            $backup->state !== 'succeeded' || $backup->snapshot === null => 'Only a backup that finished can be restored.',
            DaemonJob::query()->where('machine_id', $backup->machine_id)->where('kind', 'restore')->where('service', $backup->service)
                ->whereIn('state', ['queued', 'running'])->exists() => "{$backup->service_name} is being restored now. Wait for it to finish.",
            default => self::notRestorable($backup, self::keptOnMachine($backup->machine_id, $backup->service, $backup->trigger === 'pre-deploy', self::keeps($machine)))
                ?? $this->queue->unavailable($machine),
        };
    }

    /**
     * @param  iterable<Backup>  $backups
     * @return array<int, string|null>
     */
    public function cannotRestoreAll(iterable $backups): array
    {
        [$kept, $busy, $offline, $reasons] = [[], null, [], []];

        foreach ($backups as $backup) {
            if ($backup->state !== 'succeeded' || $backup->snapshot === null) {
                $reasons[$backup->id] = 'Only a backup that finished can be restored.';

                continue;
            }
            $key = $backup->machine_id.'|'.$backup->service;
            $group = $key.'|'.($backup->trigger === 'pre-deploy' ? 'deploy' : 'backup');
            $kept[$group] ??= self::keptOnMachine($backup->machine_id, $backup->service, $backup->trigger === 'pre-deploy', self::keeps($backup->machine));
            $busy ??= DaemonJob::query()->where('kind', 'restore')->whereIn('state', ['queued', 'running'])
                ->get(['machine_id', 'service'])->map(fn (DaemonJob $j) => $j->machine_id.'|'.$j->service)->all();
            $offline[$backup->machine_id] ??= $this->queue->unavailable($backup->machine) ?? false;

            $reasons[$backup->id] = match (true) {
                in_array($key, $busy, true) => "{$backup->service_name} is being restored now. Wait for it to finish.",
                ($notKept = self::notRestorable($backup, $kept[$group])) !== null => $notKept,
                $offline[$backup->machine_id] !== false => $offline[$backup->machine_id],
                default => null,
            };
        }

        return $reasons;
    }

    /**
     * The backups of a service the machine still has, newest first: the
     * last $keep, or the last few deploys' snapshots. One known to be gone
     * keeps its place in the count, so no older one moves up into it.
     *
     * @return list<int>
     */
    public static function keptOnMachine(int $machineId, string $service, bool $preDeploy = false, int $keep = self::KEPT_ON_MACHINE): array
    {
        return array_values(Backup::query()
            ->where('machine_id', $machineId)
            ->where('service', $service)
            ->where('state', 'succeeded')
            ->whereNotNull('snapshot')
            ->when($preDeploy, fn ($q) => $q->where('trigger', 'pre-deploy'), fn ($q) => $q->where('trigger', '!=', 'pre-deploy'))
            ->latest('id')
            ->limit($preDeploy ? self::PRE_DEPLOYS_KEPT : $keep)
            ->get(['id', 'on_machine'])
            ->reject(fn (Backup $backup) => $backup->on_machine === false)
            ->map(fn (Backup $backup) => $backup->id)
            ->all());
    }

    private static function notKept(Backup $backup): string
    {
        return $backup->trigger === 'pre-deploy'
            ? "It’s no longer kept on {$backup->machine->name}, which keeps the snapshots from the last ".self::PRE_DEPLOYS_KEPT.' deploys.'
            : "It’s no longer kept on {$backup->machine->name}, which keeps the last ".self::keeps($backup->machine).' per service. Restoring from the destination isn’t supported yet.';
    }

    public static function recordPreDeploy(DaemonJob $job): void
    {
        if ($job->state !== 'succeeded') {
            return;
        }

        foreach ($job->result['pre_deploy_snapshots'] ?? [] as $snapshot) {
            if (! is_array($snapshot) || ! is_string($snapshot['service'] ?? null) || ! is_string($snapshot['snapshot'] ?? null)) {
                continue;
            }
            if (Backup::query()->where('daemon_job_id', $job->id)->where('service', $snapshot['service'])->exists()) {
                continue;
            }
            $job->machine->backups()->create([
                'daemon_job_id' => $job->id,
                'service' => $snapshot['service'],
                'service_name' => mb_substr((string) ($snapshot['name'] ?? $snapshot['service']), 0, 255),
                'trigger' => 'pre-deploy',
                'state' => 'succeeded',
            ])->forceFill([
                'snapshot' => mb_substr($snapshot['snapshot'], 0, 80),
                'bytes' => is_numeric($snapshot['bytes'] ?? null) ? (int) $snapshot['bytes'] : null,
                'finished_at' => now(),
            ])->save();
        }
    }

    public static function recordRollback(DaemonJob $job): void
    {
        if ($job->state !== 'succeeded') {
            return;
        }

        foreach ($job->result['restored'] ?? [] as $restored) {
            $safety = is_array($restored) ? ($restored['pre_restore_snapshot'] ?? null) : null;
            if (! is_string($safety) || ! is_string($restored['service'] ?? null)
                || Backup::query()->where('machine_id', $job->machine_id)->where('snapshot', $safety)->exists()) {
                continue;
            }
            $named = Backup::query()->where('machine_id', $job->machine_id)->where('service', $restored['service'])->latest('id')->value('service_name');
            $job->machine->backups()->create([
                'service' => $restored['service'],
                'service_name' => $named ?? $restored['service'],
                'trigger' => 'pre-restore',
                'state' => 'succeeded',
            ])->forceFill(['snapshot' => mb_substr($safety, 0, 80), 'finished_at' => now()])->save();
        }
    }

    public static function currentKey(Backup $backup): string
    {
        $services = array_filter($backup->machine->inventory['services'] ?? [], 'is_array');
        if (! str_starts_with($backup->service, 'docker:') || collect($services)->contains('key', $backup->service)) {
            return $backup->service;
        }

        $byName = collect($services)->first(fn (array $s) => str_starts_with((string) ($s['key'] ?? ''), 'docker:')
            && ltrim((string) ($s['name'] ?? ''), '/') === ltrim($backup->service_name, '/'));

        return is_string($byName['key'] ?? null) ? $byName['key'] : $backup->service;
    }

    /** @throws RuntimeException */
    public function restore(Backup $backup, User $user): DaemonJob
    {
        if (($reason = $this->cannotRestore($backup)) !== null) {
            throw new RuntimeException($reason);
        }

        $service = self::currentKey($backup);
        $job = $this->queue->queue($backup->machine, $user, 'restore', [
            'type' => 'restore',
            'service' => $service,
            'snapshot' => $backup->snapshot,
            ...self::keepFor($backup->machine),
        ], $service, self::TIMEOUT_SECS);

        $backup->forceFill(['restore_job_id' => $job->id, 'restore_state' => 'queued', 'restore_error' => null, 'restored_at' => null])->save();

        return $job;
    }

    public static function recordRestore(DaemonJob $job): void
    {
        $backup = Backup::query()->where('restore_job_id', $job->id)->first();
        if ($backup === null) {
            return;
        }

        $state = match ($job->state) {
            'queued', 'running', 'succeeded' => $job->state,
            default => 'failed',
        };
        $error = is_array($job->error) ? (string) ($job->error['message'] ?? '') : '';
        // The machine says it doesn't have this snapshot: a list from before
        // a failed backup can still name one that backup removed.
        $missing = $state === 'failed' && str_contains($error, "snapshot {$backup->snapshot} not found")
            && DaemonJobQueue::canVerifyBackups($backup->machine);
        if ($state === 'failed' && str_contains($error, 'not found')) {
            $error = "This backup is no longer kept on {$backup->machine->name}. Restoring from the destination isn’t supported yet.";
        }
        $wasRunning = in_array($backup->restore_state, ['queued', 'running'], true);

        $backup->forceFill([
            'restore_state' => $state,
            'restore_error' => $state === 'failed' ? mb_substr($error ?: 'The restore failed.', 0, 1000) : null,
            'restored_at' => $state === 'succeeded' ? now() : $backup->restored_at,
            ...($missing ? ['on_machine' => false] : []),
        ])->save();

        if (! $wasRunning) {
            return;
        }

        $service = is_string($job->service) ? $job->service : $backup->service;
        $safety = $job->result['pre_restore_snapshot'] ?? null;
        if ($state === 'succeeded' && is_string($safety) && $safety !== '') {
            $backup->machine->backups()->create([
                'service' => $service,
                'service_name' => $backup->service_name,
                'trigger' => 'pre-restore',
                'state' => 'succeeded',
            ])->forceFill(['snapshot' => mb_substr($safety, 0, 80), 'finished_at' => now()])->save();
        }
        if ($state === 'succeeded') {
            self::noteOnMachine($backup->machine, $service, $backup->service_name, $job->result ?? []);
        }
        if ($state === 'failed') {
            Activity::system($backup->machine->workspace_id, 'backup.restore_failed', $backup->service_name, $backup->machine, ['error' => $backup->restore_error]);
        }
    }

    public static function recordReceiver(DaemonJob $job): void
    {
        $destination = BackupDestination::query()
            ->where('type', 'machine')
            ->where('machine_id', $job->machine_id)
            ->where('status', 'setting_up')
            ->get()
            ->first(fn (BackupDestination $d) => $d->public_key !== null && ($job->command['job']['public_key'] ?? null) === $d->public_key);
        if ($destination === null || in_array($job->state, ['queued', 'running'], true)) {
            return;
        }

        $destination->forceFill($job->state === 'succeeded'
            ? ['status' => 'ready', 'status_message' => null, 'host_key' => is_string($job->result['host_key'] ?? null) ? $job->result['host_key'] : null]
            : ['status' => 'failed', 'status_message' => substr((string) ($job->error['message'] ?? 'Setting up the machine failed.'), 0, 500)],
        )->save();
    }
}
