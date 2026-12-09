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
use Illuminate\Support\Facades\DB;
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

    /**
     * Where the backups land: the bucket (or machine), then the whole path.
     * The destination keeps and prunes each service's backups per path, so
     * two that share one are pruned as one.
     */
    private static function spot(BackupDestination $destination, string $folder): string
    {
        $settings = $destination->settings ?? [];
        $where = $destination->type === 's3'
            ? 's3:'.strtolower((string) ($settings['endpoint'] ?? '')).'/'.($settings['bucket'] ?? '')
            : 'machine:'.$destination->machine_id;

        return $where.'/'.trim(($settings['prefix'] ?? '').'/'.$folder, '/');
    }

    /**
     * Why the schedule's backups would land where the machine's own, or
     * another schedule's of the database, go: in the same bucket at the
     * same path, even through another destination with another prefix.
     * There one number would prune both. Checked on saving and again at
     * each run, as a destination can change since.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function clash(BackupSchedule $schedule): ?array
    {
        $machine = $schedule->machine;
        $mine = self::spot($schedule->destination, self::folder($schedule));
        $own = $machine->backupDestination;
        if ($own !== null && self::spot($own, BackupRunner::machineFolder($machine)) === $mine) {
            return ['prefix', "That’s where {$machine->name}’s own backups go. Choose another path."];
        }
        $key = self::key($schedule);
        $other = $machine->backupSchedules()->when($schedule->exists, fn ($q) => $q->whereKeyNot($schedule->id))->with('destination')->get()
            ->first(fn (BackupSchedule $o) => self::key($o->setRelation('machine', $machine)) === $key && self::spot($o->destination, self::folder($o)) === $mine);

        return $other === null ? null : ['prefix', "Another schedule of {$schedule->service_name} already goes to {$other->destination->name} at that path. Give this one its own path."];
    }

    /**
     * Why the machine's own backup of the database can't go: one of the
     * database's schedules lands where it would (a destination changed
     * since), and one number would prune both. Null when none does.
     */
    public static function sharing(Machine $machine, string $service): ?string
    {
        $own = $machine->backupDestination;
        if ($own === null) {
            return null;
        }
        $spot = self::spot($own, BackupRunner::machineFolder($machine));
        $schedule = $machine->backupSchedules()->with('destination')->get()
            ->first(fn (BackupSchedule $s) => self::key($s->setRelation('machine', $machine)) === $service && self::spot($s->destination, self::folder($s)) === $spot);

        return $schedule === null ? null : "{$schedule->service_name}’s own schedule to {$schedule->destination->name} sends its backups to the same place. Give that schedule its own path, or {$machine->name} another destination.";
    }

    /** @return array{0: string, 1: string}|null */
    private static function refusal(BackupSchedule $schedule, BackupDestination $destination): ?array
    {
        $machine = $schedule->machine;
        $others = $machine->backupSchedules()->where('service', $schedule->service)->when($schedule->exists, fn ($q) => $q->whereKeyNot($schedule->id))->count();

        return match (true) {
            $destination->workspace_id !== $machine->workspace_id => ['destination', 'No such backup destination in this workspace.'],
            $destination->machine_id === $machine->id => ['destination', 'A machine can\'t keep its own backups; pick somewhere else.'],
            ! $schedule->exists && $others >= self::MOST_PER_SERVICE => ['service', 'A database has at most '.self::MOST_PER_SERVICE.' schedules of its own.'],
            // Not in the machine's own folder or under it, where the daemon would find them among its backups.
            $schedule->prefix !== null && ($schedule->prefix === BackupRunner::machineFolder($machine) || str_starts_with($schedule->prefix, BackupRunner::machineFolder($machine).'/')) => ['prefix', "That’s where {$machine->name}’s own backups go. Choose another path."],
            $schedule->keep !== null && $schedule->keep !== BackupRunner::keeps($machine) && ! DaemonJobQueue::canChooseBackupDestinationKeep($machine) => ['keep', self::cannotChooseKeep($machine)],
            default => self::clash($schedule),
        };
    }

    /**
     * The databases' own schedules to a destination, as a person reads them:
     * what removing the destination removes with it.
     *
     * @return list<string>
     */
    public static function to(BackupDestination $destination): array
    {
        return array_values(BackupSchedule::query()->where('backup_destination_id', $destination->id)->with('machine')->orderBy('id')->get()
            ->map(fn (BackupSchedule $s) => "{$s->service_name} on {$s->machine->name} ({$s->cron})")->all());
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

        // By the database's key now, so a container recreated since still shows its schedules.
        $schedules->each(fn (BackupSchedule $s) => $s->service = self::key($s));

        return $schedules->groupBy(fn (BackupSchedule $s) => $s->machine_id.'|'.$s->service)
            ->map(fn (Collection $list) => array_values($list->map(fn (BackupSchedule $s) => self::view($s, $last->get($s->id)))->all()));
    }

    public static function next(string $cron): ?CarbonImmutable
    {
        try {
            return CarbonImmutable::instance((new CronExpression(trim($cron)))->getNextRunDate(now()));
        } catch (\Throwable) {
            return null;
        }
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
            // Runs it waited past (the machine was offline, the database
            // busy, the panel down) until a later one came round are said
            // to be missed too, with how many.
            $late = $due->lt($now->subMinutes(self::GRACE_MINUTES));
            $passed = self::passed($schedule, $due);
            $this->missed($schedule, [...$passed, ...($late ? [$due] : [])], count($passed) === self::RUNS_CHECKED, $late ? $due : self::before($schedule, $due));
            if ($late) {
                $schedule->touch();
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
        // Its own run before it, still going, holds this one back too, without dealing with it.
        $going = $machine->backups()->where('backup_schedule_id', $schedule->id)->whereIn('state', ['queued', 'running'])
            ->where('created_at', '>=', now()->subHours(6))->exists();
        if ($going || $this->queue->unavailable($machine) !== null || $this->busy($schedule)) {
            return null;
        }
        $schedule->forceFill(['last_run_at' => now()])->save();

        $found = self::service($machine, $schedule->service, $schedule->service_name);
        if ($found !== null && $found['key'] !== $schedule->service) {
            $schedule->forceFill(['service' => $found['key']])->save();
        }
        $owner = $machine->workspace->owner;

        $reason = $owner === null ? 'the workspace has no owner' : $this->runner->scheduleUnavailable($schedule);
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
     * daemon that would take its snapshots side by side. Daemons that can
     * be told how many to keep take a service's snapshots one at a time;
     * their uploads may overlap, each under its own snapshot name and path.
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

    /**
     * The runs before `$due` that weren't dealt with either, oldest first:
     * at most RUNS_CHECKED of them.
     *
     * @return list<CarbonImmutable>
     */
    private static function passed(BackupSchedule $schedule, CarbonImmutable $due): array
    {
        $since = $schedule->updated_at ?? $schedule->created_at;
        if ($since === null) {
            return [];
        }
        // None already said to be missed, while the latest still waits.
        if ($schedule->missed_until !== null && $schedule->missed_until->gt($since)) {
            $since = $schedule->missed_until;
        }
        try {
            $runs = (new CronExpression(trim($schedule->cron)))->getMultipleRunDates(self::RUNS_CHECKED, $since);
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_filter(array_map(fn (\DateTime $run) => CarbonImmutable::instance($run), $runs), fn (CarbonImmutable $run) => $run->lt($due)));
    }

    /** The run before `$due`. */
    private static function before(BackupSchedule $schedule, CarbonImmutable $due): CarbonImmutable
    {
        try {
            return CarbonImmutable::instance((new CronExpression(trim($schedule->cron)))->getPreviousRunDate($due));
        } catch (\Throwable) {
            return $due;
        }
    }

    /**
     * Says which runs were missed, in one line with the first and how
     * many, and remembers up to which run (`$through`) it has, so none is
     * said twice however long the latest waits.
     *
     * @param  list<CarbonImmutable>  $runs  oldest first
     * @param  bool  $more  whether there were more than were checked
     */
    private function missed(BackupSchedule $schedule, array $runs, bool $more, CarbonImmutable $through): void
    {
        if ($runs === []) {
            return;
        }
        $count = count($runs).($more ? ' or more' : '');
        Activity::system($schedule->machine->workspace_id, 'backup.schedule_skipped', $schedule->service_name, $schedule->machine, [
            'destination' => $schedule->destination->name,
            'reason' => count($runs) === 1
                ? "it missed its run at {$runs[0]->format('H:i')} UTC, as it couldn’t start within an hour"
                : "it missed {$count} runs from {$runs[0]->format('j M H:i')} UTC, as none could start within an hour",
        ]);
        // Not updated_at, which says which runs are dealt with.
        BackupSchedule::query()->whereKey($schedule->id)->toBase()->update(['missed_until' => $through]);
        $schedule->forceFill(['missed_until' => $through])->syncOriginalAttribute('missed_until');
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
