<?php

namespace App\Support\Backups;

use App\Models\Activity;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupSchedule;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Support\DaemonJobQueue;
use Carbon\CarbonImmutable;
use Closure;
use Cron\CronExpression;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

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

    /** A run that couldn't start on its minute still starts this long after. */
    public const int GRACE_MINUTES = 60;

    /** At most this many start in one minute; the rest on the next. */
    public const int MOST_PER_MINUTE = 50;

    public function __construct(
        private readonly BackupRunner $runner,
        private readonly DaemonJobQueue $queue,
    ) {}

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

    public static function next(string $cron): ?CarbonImmutable
    {
        try {
            return CarbonImmutable::instance((new CronExpression(trim($cron)))->getNextRunDate(now()));
        } catch (\Throwable) {
            return null;
        }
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
        if (($refusal = self::refusal($schedule, $destination)) !== null) {
            return $refusal;
        }
        $schedule->save();

        return null;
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

    /**
     * What the activity says about a schedule.
     *
     * @return array<string, mixed>
     */
    public static function meta(BackupSchedule $schedule): array
    {
        return array_filter([
            'cron' => $schedule->cron,
            'destination' => $schedule->destination->name,
            'keep' => $schedule->keep,
            'prefix' => $schedule->prefix,
        ], fn ($v) => $v !== null);
    }

    /**
     * The machines' schedules with each one's last run, by machine and
     * service key.
     *
     * @param  array<int, mixed>  $machineIds
     * @return Collection<string, list<array<string, mixed>>>
     */
    public static function byService(array $machineIds): Collection
    {
        $schedules = BackupSchedule::query()->whereIn('machine_id', $machineIds)->with(['machine.workspace', 'destination'])->orderBy('id')->get();
        $last = Backup::query()->whereIn('id', Backup::query()->whereIn('backup_schedule_id', $schedules->modelKeys())->selectRaw('max(id)')->groupBy('backup_schedule_id'))
            ->get()->keyBy('backup_schedule_id');

        return $schedules->groupBy(fn (BackupSchedule $s) => $s->machine_id.'|'.$s->service)
            ->map(fn (Collection $list) => array_values($list->map(fn (BackupSchedule $s) => self::view($s, $last->get($s->id)))->all()));
    }

    /** @return array<string, mixed> */
    public static function view(BackupSchedule $schedule, ?Backup $last): array
    {
        return [
            'id' => $schedule->id,
            'service' => $schedule->service,
            'serviceName' => $schedule->service_name,
            'cron' => $schedule->cron,
            'destinationId' => $schedule->backup_destination_id,
            'destination' => $schedule->destination->name,
            'keep' => self::keeps($schedule),
            // Whether the oldest are removed there at all.
            'prunes' => self::prunes($schedule),
            'keepChosen' => $schedule->keep,
            'prefix' => $schedule->prefix,
            'path' => trim(($schedule->destination->settings['prefix'] ?? '').'/'.self::folder($schedule), '/'),
            'nextRunAt' => self::next($schedule->cron)?->toIso8601String(),
            'lastRun' => $last === null ? null : [
                'id' => $last->id,
                'state' => $last->state,
                'bytes' => $last->bytes,
                'error' => $last->error,
                'at' => $last->created_at?->toIso8601String(),
            ],
        ];
    }

    /** The reason a schedule's runs are sent with, which names their snapshots: its own, so two never share one. */
    public static function reason(BackupSchedule $schedule): string
    {
        // The daemon keeps the first 12 letters and digits.
        return 'sched'.$schedule->id;
    }

    /**
     * The schedule's latest time to run that hasn't been dealt with yet,
     * or null. Saving a schedule, or dealing with a run, moves it on.
     */
    public static function due(BackupSchedule $schedule, CarbonImmutable $now): ?CarbonImmutable
    {
        try {
            $previous = CarbonImmutable::instance((new CronExpression(trim($schedule->cron)))->getPreviousRunDate($now, 0, true));
        } catch (\Throwable) {
            return null;
        }
        $since = $schedule->updated_at ?? $schedule->created_at;

        return $since === null || $previous->gt($since) ? $previous : null;
    }

    /**
     * Starts the schedules that are due, each once, called every minute by
     * the scheduler. A run that couldn't start on its minute (the panel or
     * the machine was down, or the database was busy) starts on a later
     * one, for up to an hour; after that it's said to be missed.
     *
     * @return array{started: int, skipped: int}
     */
    public function runDue(): array
    {
        [$started, $skipped] = [0, 0];
        $now = CarbonImmutable::now();

        BackupSchedule::query()->with(['machine.workspace.owner', 'destination'])->orderBy('id')->each(function (BackupSchedule $schedule) use ($now, &$started, &$skipped) {
            $due = self::due($schedule, $now);
            if ($due === null) {
                return;
            }
            // One it waited past (the machine was offline, or the database
            // busy) until the next came round is said to be missed too.
            if (($earlier = self::earlier($schedule, $due)) !== null) {
                $this->missed($schedule, $earlier, handled: false);
            }
            if ($due->lt($now->subMinutes(self::GRACE_MINUTES))) {
                $this->missed($schedule, $due);
                $skipped++;

                return;
            }
            // The rest go on the next minutes, so a busy 03:00 can't hold the scheduler up.
            if ($started >= self::MOST_PER_MINUTE) {
                return;
            }
            match ($this->run($schedule)) {
                true => $started++,
                false => $skipped++,
                null => null,
            };
        });

        return ['started' => $started, 'skipped' => $skipped];
    }

    /** Whether it started (true), was skipped (false), or waits for a later minute (null). */
    private function run(BackupSchedule $schedule): ?bool
    {
        $machine = $schedule->machine;
        if ($this->queue->unavailable($machine) !== null || $this->busy($schedule)) {
            return null;
        }
        $schedule->forceFill(['last_run_at' => now()])->save();

        $found = self::service($machine, $schedule->service, $schedule->service_name);
        if ($found !== null && $found['key'] !== $schedule->service) {
            $schedule->forceFill(['service' => $found['key']])->save();
        }
        $owner = $machine->workspace->owner;
        $going = $machine->backups()->where('backup_schedule_id', $schedule->id)->whereIn('state', ['queued', 'running'])
            ->where('created_at', '>=', now()->subHours(6))->exists();

        $reason = match (true) {
            $owner === null => 'the workspace has no owner',
            $going => 'the run before it is still going',
            default => $this->runner->scheduleUnavailable($schedule),
        };
        if ($reason !== null) {
            return $this->skip($schedule, $reason);
        }

        try {
            $this->runner->runSchedule($schedule, $owner, 'scheduled');
        } catch (RuntimeException) {
            // It's recorded as a failed backup already, and alerted on.
            return false;
        }

        return true;
    }

    /**
     * Whether another backup or restore of the database is under way on a
     * daemon that would run this one beside it. Daemons that can be told
     * how many to keep also take a service's backups one at a time.
     */
    private function busy(BackupSchedule $schedule): bool
    {
        if (DaemonJobQueue::canChooseBackupKeep($schedule->machine)) {
            return false;
        }

        return DaemonJob::query()->where('machine_id', $schedule->machine_id)->where('service', $schedule->service)
            ->whereIn('kind', ['backup_to', 'restore'])->whereIn('state', ['queued', 'running'])->get()
            ->contains(fn (DaemonJob $job) => ! $job->isStale());
    }

    /** The run before `$due` when that one wasn't dealt with either, or null. */
    private static function earlier(BackupSchedule $schedule, CarbonImmutable $due): ?CarbonImmutable
    {
        try {
            $earlier = CarbonImmutable::instance((new CronExpression(trim($schedule->cron)))->getPreviousRunDate($due));
        } catch (\Throwable) {
            return null;
        }
        $since = $schedule->updated_at ?? $schedule->created_at;

        return $since !== null && $earlier->gt($since) ? $earlier : null;
    }

    /** Says a run was missed, once; `handled` moves the schedule past it. */
    private function missed(BackupSchedule $schedule, CarbonImmutable $due, bool $handled = true): void
    {
        if ($handled) {
            $schedule->touch();
        }
        if (! Cache::add("backup-schedule-missed:{$schedule->id}:{$due->getTimestamp()}", true, 86400)) {
            return;
        }
        Activity::system($schedule->machine->workspace_id, 'backup.schedule_skipped', $schedule->service_name, $schedule->machine, [
            'destination' => $schedule->destination->name,
            'reason' => "it missed its run at {$due->format('H:i')} UTC, as it couldn’t start within an hour",
        ]);
    }

    private function skip(BackupSchedule $schedule, string $reason): bool
    {
        // Said once an hour at most, so an hourly schedule doesn't fill the activity.
        if (Cache::add("backup-schedule-skipped:{$schedule->id}", true, 3600)) {
            Activity::system($schedule->machine->workspace_id, 'backup.schedule_skipped', $schedule->service_name, $schedule->machine, [
                'destination' => $schedule->destination->name,
                'reason' => rtrim($reason, '.'),
            ]);
        }

        return false;
    }
}
