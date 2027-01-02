<?php

namespace App\Support\Health;

use App\Models\Backup;
use App\Models\DaemonJob;
use App\Support\Deploys\DeployFailure;
use App\Support\Monitors\MonitorAlerts;

final class JobAlerts
{
    private const DEPLOY_FAILED = ['failed', 'timed_out', 'refused'];

    public function __construct(private readonly MonitorAlerts $alerts) {}

    public function backupFinished(Backup $backup): void
    {
        if (! in_array($backup->state, ['succeeded', 'failed'], true) || $backup->machine->inMaintenance()) {
            return;
        }

        $verify = $backup->verifyResult();
        $previous = Backup::query()
            ->where('machine_id', $backup->machine_id)
            ->where('service', $backup->service)
            ->whereIn('state', ['succeeded', 'failed'])
            ->where('id', '<', $backup->id)
            ->latest('id')
            ->first();

        $machine = $backup->machine;
        $url = $machine->workspace->url('/backups');
        $extra = ['machine' => ['id' => $machine->id, 'name' => $machine->name], 'service' => $backup->service_name];

        $previousVerify = $previous?->verifyResult();
        $verifyOutcome = $verify['outcome'] ?? null;
        $previousOutcome = $previousVerify['outcome'] ?? null;
        $checkFailed = $backup->state === 'succeeded' && $verifyOutcome === 'failed';
        $checkPassed = $backup->state === 'succeeded' && $verifyOutcome === 'passed';
        $bad = $backup->state === 'failed' || $checkFailed;
        $previousBad = $previous?->state === 'failed'
            || ($previous?->state === 'succeeded' && $previousOutcome === 'failed');

        if ($bad && ! $previousBad) {
            if ($checkFailed) {
                $this->alerts->notify($machine->workspace, 'backup.failed', "{$backup->service_name} on {$machine->name}: the backup’s check failed", [
                    $verify['message'] ?? $verify['method'] ?? 'The backup’s check failed.',
                    'The copy may be damaged. Run a backup again from Backups.',
                ], $url, true, 'Open backups', $extra);
            } else {
                $this->alerts->notify($machine->workspace, 'backup.failed', "{$backup->service_name} on {$machine->name} couldn’t be backed up", [
                    $backup->error ?: 'The backup failed.',
                    'Often the storage’s credentials, space or reachability. Fix that, then run a backup again from Backups.',
                ], $url, true, 'Open backups', $extra);
            }
        } elseif (! $bad && (
            ($previousBad && ($previous->state === 'failed' || $verifyOutcome === 'passed'))
            || ($checkPassed
                && $previous?->state === 'succeeded'
                && ! in_array($previousOutcome, ['passed', 'failed'], true)
                && $this->failedCheckBefore($backup))
        )) {
            $this->alerts->notify($machine->workspace, 'backup.recovered', "{$backup->service_name} on {$machine->name} is backing up again", [
                'The latest backup worked.',
            ], $url, false, 'Open backups', $extra);
        }
    }

    private function failedCheckBefore(Backup $backup): bool
    {
        $settled = Backup::query()
            ->where('machine_id', $backup->machine_id)
            ->where('service', $backup->service)
            ->where('id', '<', $backup->id)
            ->where(function ($query) {
                $query->where('state', 'failed')
                    ->orWhereIn('verify->outcome', ['passed', 'failed']);
            })
            ->latest('id')
            ->first();

        return $settled?->state === 'succeeded'
            && ($settled->verifyResult()['outcome'] ?? null) === 'failed';
    }

    public function deployFinished(DaemonJob $job): void
    {
        $failed = in_array($job->state, self::DEPLOY_FAILED, true);
        if ($job->kind !== 'deploy' || ! is_string($job->service) || (! $failed && $job->state !== 'succeeded') || $job->machine->inMaintenance()) {
            return;
        }

        $previous = DaemonJob::query()
            ->where('machine_id', $job->machine_id)
            ->where('kind', 'deploy')
            ->where('service', $job->service)
            ->whereIn('state', ['succeeded', ...self::DEPLOY_FAILED])
            ->whereKeyNot($job->id)
            ->where('created_at', '<=', $job->created_at)
            ->latest('created_at')
            ->value('state');
        $previousFailed = in_array($previous, self::DEPLOY_FAILED, true);

        $machine = $job->machine;
        $url = $machine->workspace->url('/machines/'.$machine->id);
        $extra = ['machine' => ['id' => $machine->id, 'name' => $machine->name], 'service' => $job->service, 'job_id' => $job->id];

        $why = $failed ? $this->whyFailed($job) : [];
        $this->alerts->deployNotice($machine->workspace, $failed ? "{$job->service} on {$machine->name} failed to deploy" : "{$job->service} on {$machine->name} deployed",
            $failed ? $why : ($previousFailed ? ['The latest deploy worked, after the last one failed.'] : []), $url.'?job='.$job->id, $failed, $extra);

        if ($failed && ! $previousFailed) {
            $this->alerts->notify($machine->workspace, 'deploy.failed', "{$job->service} on {$machine->name} failed to deploy", $why, $url.'?job='.$job->id, true, 'Open the deploy', $extra);
        } elseif (! $failed && $previousFailed) {
            $this->alerts->notify($machine->workspace, 'deploy.recovered', "{$job->service} on {$machine->name} deployed", [
                'The latest deploy worked, after the last one failed.',
            ], $url, false, 'Open the machine', $extra);
        }
    }

    /** @return list<string> */
    private function whyFailed(DaemonJob $job): array
    {
        $error = is_array($job->error) ? trim((string) ($job->error['message'] ?? '')) : '';
        $why = DeployFailure::explain($job);

        return array_values(array_filter($why !== null ? [
            $why['cause'],
            trim($why['fix'].(isset($why['command']) ? ' '.$why['command'] : '')),
        ] : [
            $job->state === 'timed_out' ? 'The deploy took too long and was stopped.' : ($error !== '' ? $error : 'The deploy failed.'),
            'If an earlier version was running, it still is. The deploy’s log shows where it stopped.',
        ]));
    }
}
