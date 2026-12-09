<?php

namespace App\Support\Backups;

use App\Models\BackupDestination;
use App\Models\BackupSchedule;
use App\Models\Machine;
use App\Support\DaemonJobQueue;
use Closure;
use Cron\CronExpression;
use Illuminate\Support\Facades\DB;

/**
 * A database's own backup schedules, on top of its machine's: each a cron
 * expression, a destination, how many to keep there and a path. Several
 * send the database to several destinations. Each run is one backup_to
 * job for the one service, like a machine's run sends one per service.
 */
final class BackupSchedules
{
    public const int MOST_PER_SERVICE = 5;

    /** Runs of one schedule are at least this far apart, so none floods a machine or a bucket. */
    public const int FEWEST_MINUTES_APART = 60;

    /** The folder under the machine's own one that a schedule with no path of its own uses. */
    public const string FOLDER = 'scheduled';

    private const int RUNS_CHECKED = 48;

    /** @return array<string, list<mixed>> without the destination, which each caller finds its own way */
    public static function rules(bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'cron' => [$required, 'string', 'max:120', self::cronRule()],
            'keep' => ['nullable', 'integer', 'between:'.BackupRunner::FEWEST_KEPT.','.BackupRunner::MOST_KEPT],
            'prefix' => ['nullable', 'string', 'max:200', 'regex:#^/*[A-Za-z0-9._-]+(/+[A-Za-z0-9._-]+)*/*$#', 'not_regex:#(^|/)\.{1,2}(/|$)#'],
        ];
    }

    /** @return Closure(string, mixed, Closure): void */
    private static function cronRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (($problem = self::cronProblem(is_string($value) ? $value : '')) !== null) {
                $fail($problem);
            }
        };
    }

    /** Why the cron expression can't be a backup schedule, or null. */
    public static function cronProblem(string $cron): ?string
    {
        $cron = trim($cron);
        if (! CronExpression::isValidExpression($cron)) {
            return 'Use five cron fields, like 0 3 * * * (every day at 03:00), or @daily, @weekly.';
        }
        try {
            $runs = (new CronExpression($cron))->getMultipleRunDates(self::RUNS_CHECKED, now());
        } catch (\Throwable) {
            $runs = [];
        }
        if ($runs === []) {
            return 'That schedule never runs.';
        }
        for ($i = 1; $i < count($runs); $i++) {
            if ($runs[$i]->getTimestamp() - $runs[$i - 1]->getTimestamp() < self::FEWEST_MINUTES_APART * 60) {
                return 'Backups of a database run at most once an hour. Pick a schedule with at least an hour between runs.';
            }
        }

        return null;
    }

    /** A path as it's kept: no slashes at either end or doubled, or null for none. */
    public static function prefix(?string $prefix): ?string
    {
        $prefix = trim((string) preg_replace('#/+#', '/', trim((string) $prefix)), '/');

        return $prefix === '' ? null : $prefix;
    }

    /** Where the schedule's backups go under its destination's own prefix. */
    public static function folder(BackupSchedule $schedule): string
    {
        return $schedule->prefix ?? BackupRunner::machineFolder($schedule->machine).'/'.self::FOLDER;
    }

    /**
     * The machine's databases that ServerOS backs up: the services that can
     * have schedules of their own.
     *
     * @return list<array<string, mixed>>
     */
    public static function databases(Machine $machine): array
    {
        return array_values(array_filter($machine->backupableServices(), fn (array $s) => ($s['kind'] ?? null) === 'database'));
    }

    /**
     * The database by its key, or by its name for a container recreated
     * since (its key changes with it).
     *
     * @return array<string, mixed>|null
     */
    public static function service(Machine $machine, string $key, ?string $name = null): ?array
    {
        $databases = collect(self::databases($machine));

        return $databases->firstWhere('key', $key) ?? ($name !== null && str_starts_with($key, 'docker:')
            ? $databases->first(fn (array $s) => str_starts_with((string) $s['key'], 'docker:') && ltrim((string) ($s['name'] ?? ''), '/') === ltrim($name, '/'))
            : null);
    }

    /** How many backups the schedule keeps at its destination. */
    public static function keeps(BackupSchedule $schedule): int
    {
        return DaemonJobQueue::canChooseBackupDestinationKeep($schedule->machine) && $schedule->keep !== null
            ? $schedule->keep
            : BackupRunner::keeps($schedule->machine);
    }

    /**
     * Whether the destination removes the oldest of the schedule's
     * backups: only an S3 bucket does, on a daemon that keeps a number
     * there. Anywhere else every backup is kept.
     */
    public static function prunes(BackupSchedule $schedule): bool
    {
        return $schedule->destination->type === 's3' && DaemonJobQueue::canChooseBackupDestinationKeep($schedule->machine);
    }

    /**
     * Saves the schedule, new or changed, sending it to the destination:
     * null, or why it can't be saved like this (the field and the reason),
     * when nothing is saved.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function save(BackupSchedule $schedule, BackupDestination $destination): ?array
    {
        // The machine's own number, asked for where it can't be another, is no choice.
        if ($schedule->keep === BackupRunner::keeps($schedule->machine) && ! DaemonJobQueue::canChooseBackupDestinationKeep($schedule->machine)) {
            $schedule->keep = null;
        }
        $schedule->backup_destination_id = $destination->id;
        $schedule->setRelation('destination', $destination);

        // One save per machine at a time, so two at once can't both pass the count and path checks.
        return DB::transaction(function () use ($schedule, $destination) {
            Machine::query()->whereKey($schedule->machine_id)->lockForUpdate()->first();
            self::follow($schedule->machine);
            // The one being edited follows too; its row has the key already, so unchanged it isn't saved.
            $schedule->service = self::key($schedule);
            $schedule->syncOriginalAttribute('service');
            if (($refusal = self::refusal($schedule, $destination)) !== null) {
                return $refusal;
            }
            $schedule->save();

            return null;
        });
    }

    /** The database's key now: a container recreated since has a new one. */
    public static function key(BackupSchedule $schedule): string
    {
        return self::service($schedule->machine, $schedule->service, $schedule->service_name)['key'] ?? $schedule->service;
    }

    /**
     * Moves the schedules of a database container recreated since onto its
     * new key, so they count as its schedules. It doesn't touch updated_at,
     * which says which runs are dealt with.
     */
    private static function follow(Machine $machine): void
    {
        foreach ($machine->backupSchedules()->get() as $other) {
            $other->setRelation('machine', $machine);
            if (($key = self::key($other)) !== $other->service) {
                BackupSchedule::query()->whereKey($other->id)->toBase()->update(['service' => $key]);
            }
        }
    }

    /** @return array{0: string, 1: string}|null */
    private static function refusal(BackupSchedule $schedule, BackupDestination $destination): ?array
    {
        $machine = $schedule->machine;
        $others = $machine->backupSchedules()->where('service', $schedule->service)->when($schedule->exists, fn ($q) => $q->whereKeyNot($schedule->id))->with('machine')->get();
        $folder = self::folder($schedule);

        return match (true) {
            $destination->workspace_id !== $machine->workspace_id => ['destination', 'No such backup destination in this workspace.'],
            $destination->machine_id === $machine->id => ['destination', 'A machine can\'t keep its own backups; pick somewhere else.'],
            ! $schedule->exists && $others->count() >= self::MOST_PER_SERVICE => ['service', 'A database has at most '.self::MOST_PER_SERVICE.' schedules of its own.'],
            // Not in the machine's own folder or under it, where the daemon would find them among its backups.
            $schedule->prefix !== null && ($schedule->prefix === BackupRunner::machineFolder($machine) || str_starts_with($schedule->prefix, BackupRunner::machineFolder($machine).'/')) => ['prefix', "That’s where {$machine->name}’s own backups go. Choose another path."],
            $others->contains(fn (BackupSchedule $o) => $o->backup_destination_id === $destination->id && self::folder($o) === $folder) => ['prefix', "Another schedule of {$schedule->service_name} already goes to {$destination->name} at that path. Give this one its own path."],
            $schedule->keep !== null && $schedule->keep !== BackupRunner::keeps($machine) && ! DaemonJobQueue::canChooseBackupDestinationKeep($machine) => ['keep', self::cannotChooseKeep($machine)],
            default => null,
        };
    }

    public static function cannotChooseKeep(Machine $machine): string
    {
        return "{$machine->name} keeps as many at the destination as on the machine (".BackupRunner::keeps($machine).'). Update its daemon to choose a different number for a schedule.';
    }
}
