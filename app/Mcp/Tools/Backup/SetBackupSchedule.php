<?php

namespace App\Mcp\Tools\Backup;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\Backup;
use App\Models\Machine;
use App\Support\Audit\AuditContext;
use App\Support\Backups\BackupRunner;
use App\Support\Backups\BackupSchedules;

final class SetBackupSchedule extends Tool
{
    public function name(): string
    {
        return 'set_backup_schedule';
    }

    public function title(): string
    {
        return 'Add or change a database’s own backup schedule';
    }

    public function description(): string
    {
        return 'Gives a database its own backup schedule, on top of its machine’s (update_backup_settings), or changes one, as the Backups page does. Each schedule sends the database to one destination; add several to copy it to several (at most '.BackupSchedules::MOST_PER_SERVICE.' per database). '
            .'Leave out schedule to add one: service, cron and destination are needed then. Pass schedule (its id, from list_backups’ machines[].databaseSchedules) to change one: what you leave out stays as it is. '
            .'cron: five fields in UTC, like "0 3 * * *" for 03:00 every day, or @daily, @weekly; runs at least an hour apart. '
            .'keep: how many of its backups the destination keeps ('.BackupRunner::FEWEST_KEPT.' to '.BackupRunner::MOST_KEPT.'); left out when adding, or null, as many as the machine keeps. A number of its own needs a daemon that supports it (canChooseScheduleKeep says). Only S3 destinations remove the oldest, on a daemon that supports it (the schedule’s prunes says); elsewhere every backup is kept. '
            .'prefix: the path under the destination’s own prefix, like "nightly/postgres"; left out or "", '.'<workspace>/<machine>/'.BackupSchedules::FOLDER.'. Two schedules of one database can’t share a destination and path. Each run also takes a snapshot on the machine, which counts toward the number the machine keeps. '
            .'Returns the schedule, whether anything changed and when it next runs.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'machine' => Schema::machine('The machine the database runs on: its id or name.'),
            'service' => Schema::string('The database: its key or name, as list_backups or list_services show it. Needed to add a schedule.', maxLength: 255),
            'schedule' => Schema::integer('The id of the schedule to change. Leave out to add one.', 1),
            'cron' => Schema::string('When it runs: five cron fields in UTC, or @daily, @weekly.', maxLength: 120),
            'destination' => Schema::string('Where its backups go: a backup destination’s id or name (list_backup_destinations shows them).', maxLength: 120),
            'keep' => Schema::integer('How many of its backups the destination keeps.', BackupRunner::FEWEST_KEPT, BackupRunner::MOST_KEPT),
            'prefix' => Schema::string('The path under the destination’s own prefix, or "" for the default.', maxLength: 200),
        ], ['machine']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function idempotent(): bool
    {
        return true;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, [
            'machine' => ['required', 'max:120', BackupView::reference()],
            'service' => ['nullable', 'string', 'max:255'],
            'schedule' => ['nullable', 'integer', 'min:1'],
            'destination' => ['nullable', 'max:120', BackupView::reference()],
            ...BackupSchedules::rules(partial: true),
        ]);
        $machine = $context->machine($data['machine']);

        if (isset($data['schedule'])) {
            $schedule = $machine->backupSchedules()->find((int) $data['schedule'])
                ?? throw new ToolError("{$machine->name} has no backup schedule #{$data['schedule']}. list_backups shows its databases’ schedules.");
            $destination = isset($data['destination']) ? BackupView::findDestination($context, $data['destination']) : $schedule->destination;
        } else {
            if (! isset($data['service'], $data['cron'], $data['destination'])) {
                throw new ToolError('To add a schedule, give the service, cron and destination. To change one, give its id as schedule.');
            }
            $service = $this->database($machine, trim((string) $data['service']));
            $schedule = $machine->backupSchedules()->make(['service' => $service['key'], 'service_name' => $service['name'] ?? $service['key']]);
            $destination = BackupView::findDestination($context, $data['destination']);
        }
        $schedule->setRelation('machine', $machine);
        $adding = ! $schedule->exists;

        $schedule->fill([
            'cron' => isset($data['cron']) ? trim((string) $data['cron']) : $schedule->cron,
            'keep' => array_key_exists('keep', $data) ? ($data['keep'] === null ? null : (int) $data['keep']) : $schedule->keep,
            'prefix' => array_key_exists('prefix', $data) ? BackupSchedules::prefix($data['prefix']) : $schedule->prefix,
        ]);
        $refusal = BackupSchedules::save($schedule, $destination);
        if ($refusal !== null) {
            throw new ToolError($refusal[1].' Nothing was changed.');
        }

        $changed = $adding || $schedule->wasChanged();
        if ($changed) {
            $context->record('backups.service_schedule', $schedule->service_name, $machine, BackupSchedules::meta($schedule));
        } else {
            AuditContext::nothingChanged();
        }
        $view = BackupSchedules::view($schedule, Backup::query()->where('backup_schedule_id', $schedule->id)->latest('id')->first());

        return [
            'schedule' => $view,
            'changed' => $changed,
            'note' => $destination->status !== 'ready'
                ? "{$destination->name} isn't ready yet ({$destination->status}), so backups can’t go there until it is."
                : 'Next run: '.($view['nextRunAt'] ?? 'never').' (UTC), to '.$destination->name.' at '.$view['path'].'.',
        ];
    }

    /** @return array<string, mixed> */
    private function database(Machine $machine, string $reference): array
    {
        $databases = collect(BackupSchedules::databases($machine));
        $found = $databases->firstWhere('key', $reference)
            ?? $databases->first(fn (array $s) => mb_strtolower(ltrim((string) ($s['name'] ?? ''), '/')) === mb_strtolower(ltrim($reference, '/')));
        if ($found !== null) {
            return $found;
        }

        throw new ToolError("Only databases have schedules of their own, and {$machine->name} has none called “{$reference}”."
            .($databases->isEmpty() ? ' It has no database ServerOS manages.' : ' Its databases: '.$databases->map(fn (array $s) => ($s['name'] ?? $s['key']).' ('.$s['key'].')')->implode(', ').'.'));
    }
}
