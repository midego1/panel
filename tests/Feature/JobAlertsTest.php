<?php

use App\Models\Backup;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\MachineSample;
use App\Models\Workspace;
use App\Notifications\MonitorAlert;
use App\Support\Health\JobAlerts;
use App\Support\Health\MachineWatcher;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/** @return array{0: Workspace, 1: Machine} */
function alertingMachine(): array
{
    Notification::fake();
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1', 'environment' => 'production']);
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now()])->save();

    return [$workspace, $machine];
}

/** @param  array<string, mixed>|null  $verify */
function backupFinishing(Machine $machine, string $state, ?string $error = null, ?array $verify = null, string $service = 'docker:db', string $serviceName = 'postgres'): Backup
{
    $backup = $machine->backups()->create(['service' => $service, 'service_name' => $serviceName, 'trigger' => 'scheduled', 'state' => $state]);
    $backup->forceFill(['error' => $error, 'finished_at' => now(), 'verify' => $verify])->save();
    app(JobAlerts::class)->backupFinished($backup);

    return $backup;
}

function deployFinishing(Machine $machine, string $state, ?string $error = null): DaemonJob
{
    static $tick = 0;
    $job = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'deploy', 'service' => 'api',
        'state' => $state, 'error' => $error ? ['message' => $error] : null, 'finished_at' => now(),
    ]);
    $job->forceFill(['created_at' => now()->addSeconds(++$tick)])->save();
    app(JobAlerts::class)->deployFinished($job);

    return $job;
}

/** @return list<string> */
function alertSubjects(Workspace $workspace): array
{
    return Notification::sent($workspace->owner, MonitorAlert::class)->map(fn (MonitorAlert $n) => $n->subject)->all();
}

test('a failing backup alerts once, not for every failure in a row, and again when it works', function () {
    [$workspace, $machine] = alertingMachine();

    backupFinishing($machine, 'succeeded');
    backupFinishing($machine, 'failed', 'The bucket said 403 Forbidden.');
    backupFinishing($machine, 'failed', 'The bucket said 403 Forbidden.');
    backupFinishing($machine, 'succeeded');
    backupFinishing($machine, 'succeeded');

    expect(alertSubjects($workspace))->toBe([
        'postgres on web-1 couldn’t be backed up',
        'postgres on web-1 is backing up again',
    ]);
    Notification::assertSentTo($workspace->owner, MonitorAlert::class, fn (MonitorAlert $n) => in_array('The bucket said 403 Forbidden.', $n->lines, true));
});

test('a failing deploy alerts once with why, and again when one works', function () {
    [$workspace, $machine] = alertingMachine();

    deployFinishing($machine, 'succeeded');
    deployFinishing($machine, 'failed', 'npm run build exited with 1');
    deployFinishing($machine, 'timed_out');
    deployFinishing($machine, 'cancelled');
    deployFinishing($machine, 'succeeded');

    expect(alertSubjects($workspace))->toBe([
        'api on web-1 failed to deploy',
        'api on web-1 deployed',
    ]);
    Notification::assertSentTo($workspace->owner, MonitorAlert::class, fn (MonitorAlert $n) => in_array('npm run build exited with 1', $n->lines, true));
});

test('the first deploy failing alerts, and a first success says nothing', function () {
    [$workspace, $machine] = alertingMachine();

    deployFinishing($machine, 'succeeded');
    expect(alertSubjects($workspace))->toBe([]);

    [$other, $fresh] = alertingMachine();
    deployFinishing($fresh, 'failed');
    expect(alertSubjects($other))->toBe(['api on web-1 failed to deploy']);
});

test('machines under planned work stay quiet', function () {
    [$workspace, $machine] = alertingMachine();
    $machine->forceFill(['maintenance_until' => now()->addHour()])->save();

    backupFinishing($machine, 'failed');
    deployFinishing($machine, 'failed');

    expect(alertSubjects($workspace))->toBe([]);
});

test('memory alerts once it stays high, not for a spike, and again when it’s back to normal', function () {
    [$workspace, $machine] = alertingMachine();
    $machine->forceFill(['facts' => ['memory_bytes' => 4000 * 1048576]])->save();
    $watch = fn () => app(MachineWatcher::class)->run();
    $memory = fn (int $percent) => $machine->forceFill(['memory_used_mb' => 40 * $percent, 'last_seen_at' => now()])->save();

    $memory(95);
    expect($watch())->toBe(0);
    $this->travel(5)->minutes();
    $memory(95);
    expect($watch())->toBe(0);
    $memory(70);
    expect($watch())->toBe(0);

    $memory(96);
    $watch();
    $this->travel(11)->minutes();
    $memory(96);
    expect($watch())->toBe(1)->and($watch())->toBe(0);

    $memory(88);
    expect($watch())->toBe(0);
    $memory(60);
    expect($watch())->toBe(1);

    expect(alertSubjects($workspace))->toBe([
        'web-1 is using 96% of its memory',
        'web-1’s memory is back to normal',
    ]);
});

test('a deploy the daemon reports as failed alerts, through the gateway', function () {
    [$workspace, $machine] = alertingMachine();
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    $job = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'deploy', 'service' => 'api', 'state' => 'running']);

    $this->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', [
        'envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $job->id, 'state' => 'failed', 'error' => ['message' => 'Health check never passed']]]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();

    expect(alertSubjects($workspace))->toBe(['api on web-1 failed to deploy']);
});

test('CPU alerts once after ten continuous minutes at 90% and recovers only below 80%', function () {
    [$workspace, $machine] = alertingMachine();
    $watch = function (int $percent) use ($machine): int {
        $machine->forceFill(['cpu_percent' => $percent, 'last_seen_at' => now()])->save();

        return app(MachineWatcher::class)->run();
    };

    expect($watch(99))->toBe(0);
    $this->travel(9)->minutes();
    expect($watch(99))->toBe(0);
    expect($watch(89))->toBe(0);

    expect($watch(90))->toBe(0);
    $this->travel(9)->minutes();
    expect($watch(90))->toBe(0);
    $this->travel(1)->minute();
    expect($watch(90))->toBe(1);
    $this->travel(10)->minutes();
    expect($watch(100))->toBe(0);
    expect($watch(85))->toBe(0);
    expect($watch(80))->toBe(0);
    expect($watch(79))->toBe(1);
    expect($watch(79))->toBe(0);

    expect(alertSubjects($workspace))->toBe([
        'web-1’s CPU usage is at 90%',
        'web-1’s CPU usage is back to normal',
    ]);
});

test('maintenance interrupts the high CPU window', function () {
    [$workspace, $machine] = alertingMachine();
    $machine->update(['cpu_percent' => 95]);
    $watch = fn () => app(MachineWatcher::class)->run();
    expect($watch())->toBe(0);

    $this->travel(10)->minutes();
    $machine->forceFill(['maintenance_until' => now()->addMinute(), 'last_seen_at' => now()])->save();
    expect($watch())->toBe(0);
    $this->travel(2)->minutes();
    $machine->forceFill(['last_seen_at' => now()])->save();
    expect($watch())->toBe(0);
    expect(alertSubjects($workspace))->toBe([]);

    $this->travel(10)->minutes();
    $machine->forceFill(['last_seen_at' => now()])->save();
    expect($watch())->toBe(1);
});

test('a CPU dip between watcher runs restarts the high CPU window', function () {
    [$workspace, $machine] = alertingMachine();
    $watch = function () use ($machine): int {
        $machine->forceFill(['cpu_percent' => 95, 'last_seen_at' => now()])->save();

        return app(MachineWatcher::class)->run();
    };

    expect($watch())->toBe(0);
    $this->travel(5)->minutes();
    MachineSample::query()->create(['machine_id' => $machine->id, 'ts' => intdiv(now()->getTimestamp(), 60) * 60, 'samples' => 6, 'cpu' => 50]);
    $this->travel(1)->minute();
    expect($watch())->toBe(0);
    $this->travel(5)->minutes();
    expect($watch())->toBe(0);
    expect(alertSubjects($workspace))->toBe([]);

    $this->travel(5)->minutes();
    expect($watch())->toBe(1);
});

test('a CPU dip later in the minute the window began restarts it', function () {
    [$workspace, $machine] = alertingMachine();
    $this->travelTo(now()->startOfMinute());
    $machine->forceFill(['cpu_percent' => 95, 'last_seen_at' => now()])->save();
    expect(app(MachineWatcher::class)->run())->toBe(0);

    MachineSample::query()->create(['machine_id' => $machine->id, 'ts' => now()->getTimestamp(), 'samples' => 6, 'cpu' => 60]);
    $this->travel(10)->minutes();
    $machine->forceFill(['last_seen_at' => now()])->save();
    expect(app(MachineWatcher::class)->run())->toBe(0);
    expect(alertSubjects($workspace))->toBe([]);
});

test('a failed backup check alerts with check wording, once, and recovers on a passed check', function () {
    [$workspace, $machine] = alertingMachine();

    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'passed', 'method' => 'pg_restore --list']);
    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'failed', 'method' => 'pg_restore --list', 'message' => 'The orders table is missing.']);
    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'failed', 'method' => 'pg_restore --list', 'message' => 'The orders table is missing.']);
    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'passed', 'method' => 'pg_restore --list']);

    expect(alertSubjects($workspace))->toBe([
        'postgres on web-1: the backup’s check failed',
        'postgres on web-1 is backing up again',
    ]);
    Notification::assertSentTo($workspace->owner, MonitorAlert::class, fn (MonitorAlert $n) => $n->bad
        && $n->actionLabel === 'Open backups'
        && str_ends_with($n->url, '/backups')
        && $n->lines === ['The orders table is missing.', 'The copy may be damaged. Run a backup again from Backups.']);
});

test('a failed backup, an unchecked backup and another failure alert each time and recover', function () {
    [$workspace, $machine] = alertingMachine();

    backupFinishing($machine, 'failed', 'The bucket said 403 Forbidden.');
    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'not_checked']);
    backupFinishing($machine, 'failed', 'The bucket said 403 Forbidden.');

    expect(alertSubjects($workspace))->toBe([
        'postgres on web-1 couldn’t be backed up',
        'postgres on web-1 is backing up again',
        'postgres on web-1 couldn’t be backed up',
    ]);
});

test('a failed check, an unchecked backup and another failed check alert twice with no recovery', function () {
    [$workspace, $machine] = alertingMachine();

    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'failed', 'method' => 'pg_restore --list', 'message' => 'The orders table is missing.']);
    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'not_checked']);
    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'failed', 'method' => 'pg_restore --list', 'message' => 'The orders table is missing.']);

    expect(alertSubjects($workspace))->toBe([
        'postgres on web-1: the backup’s check failed',
        'postgres on web-1: the backup’s check failed',
    ]);
});

test('a backup without a check stays quiet after a failed check', function () {
    [$workspace, $machine] = alertingMachine();

    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'failed', 'method' => 'pg_restore --list', 'message' => 'The orders table is missing.']);
    backupFinishing($machine, 'succeeded');
    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'not_checked']);

    expect(alertSubjects($workspace))->toBe(['postgres on web-1: the backup’s check failed']);
});

test('a passed check recovers after an unchecked backup following a failed check', function () {
    [$workspace, $machine] = alertingMachine();

    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'failed', 'method' => 'pg_restore --list', 'message' => 'The orders table is missing.']);
    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'not_checked']);
    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'passed', 'method' => 'pg_restore --list']);

    expect(alertSubjects($workspace))->toBe([
        'postgres on web-1: the backup’s check failed',
        'postgres on web-1 is backing up again',
    ]);
});

test('a passed check recovers once after missing and unchecked results following a failed check', function () {
    [$workspace, $machine] = alertingMachine();

    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'failed', 'method' => 'pg_restore --list', 'message' => 'The orders table is missing.']);
    backupFinishing($machine, 'succeeded');
    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'not_checked']);
    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'passed', 'method' => 'pg_restore --list']);
    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'passed', 'method' => 'pg_restore --list']);

    expect(alertSubjects($workspace))->toBe([
        'postgres on web-1: the backup’s check failed',
        'postgres on web-1 is backing up again',
    ]);
});

test('a failed check, an unchecked backup, a real failure, an unchecked backup and a passed check alert and recover once', function () {
    [$workspace, $machine] = alertingMachine();

    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'failed', 'method' => 'pg_restore --list', 'message' => 'The orders table is missing.']);
    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'not_checked']);
    backupFinishing($machine, 'failed', 'The bucket said 403 Forbidden.');
    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'not_checked']);
    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'passed', 'method' => 'pg_restore --list']);

    expect(alertSubjects($workspace))->toBe([
        'postgres on web-1: the backup’s check failed',
        'postgres on web-1 couldn’t be backed up',
        'postgres on web-1 is backing up again',
    ]);
});

test('passed checks with an unchecked backup between stay quiet', function () {
    [$workspace, $machine] = alertingMachine();

    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'passed', 'method' => 'pg_restore --list']);
    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'not_checked']);
    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'passed', 'method' => 'pg_restore --list']);

    expect(alertSubjects($workspace))->toBe([]);
});

test('a different service’s failed check in between changes nothing', function () {
    [$workspace, $machine] = alertingMachine();

    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'passed', 'method' => 'pg_restore --list'], service: 'docker:web', serviceName: 'nginx');
    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'not_checked'], service: 'docker:web', serviceName: 'nginx');
    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'failed', 'method' => 'pg_restore --list', 'message' => 'The orders table is missing.']);
    backupFinishing($machine, 'succeeded', verify: ['outcome' => 'passed', 'method' => 'pg_restore --list'], service: 'docker:web', serviceName: 'nginx');

    expect(alertSubjects($workspace))->toBe([
        'postgres on web-1: the backup’s check failed',
    ]);
});
