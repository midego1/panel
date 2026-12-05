<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\BackupDestination;
use App\Models\BackupSchedule;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Backups\BackupSchedules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** A database's own backup schedules, from the Backups page. */
class BackupScheduleController extends Controller
{
    #[Audited]
    public function store(Request $request, Workspace $workspace, Machine $machine): RedirectResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);

        $data = $this->validated($request, $workspace, ['service' => ['required', 'string', 'max:255']]);
        $service = BackupSchedules::service($machine, $data['service']);
        if ($service === null) {
            throw ValidationException::withMessages(['service' => "Only databases have schedules of their own, and {$machine->name} has none called that."]);
        }

        $schedule = $machine->backupSchedules()->make(['service' => $service['key'], 'service_name' => $service['name'] ?? $service['key']]);
        $schedule->setRelation('machine', $machine);
        $this->save($schedule, $data);
        Activity::record($workspace, 'backups.service_schedule', $schedule->service_name, $machine, meta: BackupSchedules::meta($schedule));

        return back();
    }

    #[Audited]
    public function update(Request $request, Workspace $workspace, Machine $machine, BackupSchedule $schedule): RedirectResponse
    {
        abort_unless($machine->workspace_id === $workspace->id && $schedule->machine_id === $machine->id, 404);
        Gate::authorize('manageMachines', $workspace);

        $this->save($schedule, $this->validated($request, $workspace));
        if ($schedule->wasChanged()) {
            Activity::record($workspace, 'backups.service_schedule', $schedule->service_name, $machine, meta: BackupSchedules::meta($schedule));
        } else {
            AuditContext::nothingChanged();
        }

        return back();
    }

    #[Audited]
    public function destroy(Workspace $workspace, Machine $machine, BackupSchedule $schedule): RedirectResponse
    {
        abort_unless($machine->workspace_id === $workspace->id && $schedule->machine_id === $machine->id, 404);
        Gate::authorize('manageMachines', $workspace);

        $meta = BackupSchedules::meta($schedule);
        $schedule->delete();
        Activity::record($workspace, 'backups.service_schedule_remove', $schedule->service_name, $machine, meta: $meta);

        return back();
    }

    /**
     * @param  array<string, list<mixed>>  $more
     * @return array<string, mixed>
     */
    private function validated(Request $request, Workspace $workspace, array $more = []): array
    {
        return $request->validate([
            ...$more,
            'destination_id' => ['required', 'integer', Rule::exists('backup_destinations', 'id')->where('workspace_id', $workspace->id)],
            ...BackupSchedules::rules(),
        ]);
    }

    /** @param  array<string, mixed>  $data */
    private function save(BackupSchedule $schedule, array $data): void
    {
        $schedule->fill([
            'cron' => trim((string) $data['cron']),
            'keep' => isset($data['keep']) ? (int) $data['keep'] : null,
            'prefix' => BackupSchedules::prefix($data['prefix'] ?? null),
        ]);
        $refusal = BackupSchedules::save($schedule, BackupDestination::query()->findOrFail((int) $data['destination_id']));
        if ($refusal !== null) {
            throw ValidationException::withMessages([$refusal[0] === 'destination' ? 'destination_id' : $refusal[0] => $refusal[1]]);
        }
    }
}
