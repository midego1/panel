<?php

use App\Actions\Machines\MoveMachines;
use App\Models\Activity;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupSchedule;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as GatewayRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/** @return array{0: Workspace, 1: Machine, 2: string, 3: BackupDestination, 4: BackupDestination} */
function scheduledDatabase(): array
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);

    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'shop-box', 'ip_address' => '203.0.113.20']);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'inventory' => ['services' => [
            ['key' => 'docker:pg1', 'name' => 'shop-db', 'kind' => 'database', 'details' => ['managed' => 'true', 'backup' => 'pg_dumpall', 'image' => 'postgres:16']],
            ['key' => 'docker:web', 'name' => 'shop-web', 'kind' => 'app', 'details' => ['managed' => 'true']],
        ]],
    ])->save();

    return [$workspace, $machine, $workspace->url(), scheduleBucket($workspace, 'R2'), scheduleBucket($workspace, 'B2', 'b2-copies')];
}

function scheduleBucket(Workspace $workspace, string $name, string $bucket = 'worlds', string $status = 'ready'): BackupDestination
{
    $destination = new BackupDestination(['name' => $name, 'type' => 's3', 'settings' => [
        'endpoint' => 'acc.r2.cloudflarestorage.com', 'region' => 'auto', 'bucket' => $bucket,
        'access_key' => 'AKIA1', 'secret_key' => 'shh-secret', 'path_style' => true, 'prefix' => 'serveros',
    ]]);
    $destination->workspace_id = $workspace->id;
    $destination->status = $status;
    $destination->save();

    return $destination;
}

/** @return list<array<string, mixed>> */
function scheduleJobsSent(): array
{
    return collect(Http::recorded())->map(fn (array $pair) => $pair[0])
        ->filter(fn (GatewayRequest $r) => str_ends_with($r->url(), '/commands'))
        ->map(fn (GatewayRequest $r) => json_decode($r->body(), true)['command']['job'])
        ->values()->all();
}

function keepUp(Machine $machine): void
{
    $machine->forceFill(['last_seen_at' => now()])->save();
}

test('a database gets its own schedules to two destinations, each run backing up only it', function () {
    [$workspace, $machine, $base, $r2, $b2] = scheduledDatabase();
    $this->travelTo(CarbonImmutable::parse('2026-12-07 02:59:00'));

    $this->actingAs($workspace->owner)->post($base."/machines/{$machine->id}/backup-schedules", [
        'service' => 'docker:pg1', 'destination_id' => $r2->id, 'cron' => '0 3 * * *',
    ])->assertSessionHasNoErrors();
    $this->actingAs($workspace->owner)->post($base."/machines/{$machine->id}/backup-schedules", [
        'service' => 'docker:pg1', 'destination_id' => $b2->id, 'cron' => '0 3 * * *', 'prefix' => '/nightly//shop/',
    ])->assertSessionHasNoErrors();

    [$first, $second] = BackupSchedule::query()->orderBy('id')->get()->all();
    expect($first)->service->toBe('docker:pg1')->service_name->toBe('shop-db')->prefix->toBeNull()->keep->toBeNull()
        ->and($second->prefix)->toBe('nightly/shop')
        ->and(ActivityLine::describe(Activity::query()->where('action', 'backups.service_schedule')->latest('id')->first(), false))
        ->toMatchArray(['verb' => 'set a backup schedule for', 'subject' => 'shop-db', 'after' => '0 3 * * * to B2']);

    $this->artisan('backups:run-schedules')->assertSuccessful();
    expect(scheduleJobsSent())->toBe([]);

    $this->travel(1)->minutes();
    keepUp($machine);
    $this->artisan('backups:run-schedules')->assertSuccessful();
    $this->artisan('backups:run-schedules')->assertSuccessful();

    $jobs = scheduleJobsSent();
    expect($jobs)->toHaveCount(2)
        ->and($jobs[0])->toMatchArray(['type' => 'backup_to', 'service' => 'docker:pg1', 'reason' => 'scheduled', 'prefix' => "serveros/{$workspace->slug}/shop-box/scheduled"])
        ->and($jobs[0]['destination']['bucket'])->toBe('worlds')
        ->and($jobs[0])->not->toHaveKeys(['keep', 'destination_keep'])
        ->and($jobs[1])->toMatchArray(['service' => 'docker:pg1', 'prefix' => 'serveros/nightly/shop'])
        ->and($jobs[1]['destination']['bucket'])->toBe('b2-copies')
        ->and(Backup::query()->pluck('backup_schedule_id')->all())->toBe([$first->id, $second->id]);

    // The machine's own daily backup isn't held back by the database's.
    $machine->forceFill(['backup_destination_id' => $r2->id, 'backup_schedule' => 'daily'])->save();
    $this->artisan('backups:run-due')->assertSuccessful();
    expect(Backup::query()->whereNull('backup_schedule_id')->pluck('service')->all())->toBe(['docker:pg1', 'docker:web']);
});

test('a schedule waits for its last run, and a run that can’t start says why once', function () {
    [$workspace, $machine, , $r2] = scheduledDatabase();
    $this->travelTo(CarbonImmutable::parse('2026-12-07 03:00:00'));
    keepUp($machine);
    $schedule = $machine->backupSchedules()->create(['service' => 'docker:pg1', 'service_name' => 'shop-db', 'backup_destination_id' => $r2->id, 'cron' => '@hourly']);

    $this->artisan('backups:run-schedules')->assertSuccessful();
    $this->travel(1)->hours();
    keepUp($machine);
    $this->artisan('backups:run-schedules')->assertSuccessful();

    expect(Backup::query()->count())->toBe(1)
        ->and(Activity::query()->where('action', 'backup.schedule_skipped')->sole()->meta)->toMatchArray(['destination' => 'R2', 'reason' => 'the run before it is still going']);

    $backup = Backup::query()->sole();
    test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', [
        'envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $backup->daemon_job_id, 'state' => 'succeeded', 'result' => ['bytes' => 10]]]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
    $r2->forceFill(['status' => 'setting_up'])->save();
    $this->travel(1)->hours();
    keepUp($machine);
    $this->artisan('backups:run-schedules')->assertSuccessful();

    expect(Backup::query()->count())->toBe(1)
        ->and(Activity::query()->where('action', 'backup.schedule_skipped')->latest('id')->first()->meta['reason'])->toBe("R2 isn't ready yet");

    // An offline machine already says so; the schedule doesn't again.
    $r2->forceFill(['status' => 'ready'])->save();
    $machine->forceFill(['last_seen_at' => now()->subHour()])->save();
    $this->travel(2)->hours();
    $this->artisan('backups:run-schedules')->assertSuccessful();
    expect(Backup::query()->count())->toBe(1)
        ->and(Activity::query()->where('action', 'backup.schedule_skipped')->count())->toBe(2)
        ->and($schedule->fresh()->last_run_at)->not->toBeNull();
});

test('schedules run at least an hour apart, only for databases, and never to the machine itself', function () {
    [$workspace, $machine, $base, $r2] = scheduledDatabase();
    $add = fn (array $data) => $this->actingAs($workspace->owner)
        ->post($base."/machines/{$machine->id}/backup-schedules", ['service' => 'docker:pg1', 'destination_id' => $r2->id, 'cron' => '0 3 * * *', ...$data]);

    $add(['cron' => '*/5 * * * *'])->assertSessionHasErrors(['cron' => 'Backups of a database run at most once an hour. Pick a schedule with at least an hour between runs.']);
    $add(['cron' => '0,30 3 * * *'])->assertSessionHasErrors('cron');
    $add(['cron' => 'every night'])->assertSessionHasErrors('cron');
    $add(['cron' => '0 0 30 2 *'])->assertSessionHasErrors('cron');
    $add(['service' => 'docker:web'])->assertSessionHasErrors('service');
    $add(['keep' => 1])->assertSessionHasErrors('keep');
    $add(['keep' => 91])->assertSessionHasErrors('keep');
    $add(['prefix' => '../elsewhere'])->assertSessionHasErrors('prefix');
    $add(['prefix' => 'a b'])->assertSessionHasErrors('prefix');
    $add(['prefix' => "{$workspace->slug}/shop-box"])->assertSessionHasErrors(['prefix' => 'That’s where shop-box’s own backups go. Choose another path.']);
    $add(['destination_id' => scheduleBucket(Workspace::factory()->create(), 'Theirs')->id])->assertSessionHasErrors('destination_id');

    $self = new BackupDestination(['name' => 'Itself', 'type' => 'machine', 'machine_id' => $machine->id]);
    $self->workspace_id = $workspace->id;
    $self->save();
    $add(['destination_id' => $self->id])->assertSessionHasErrors(['destination_id' => 'A machine can\'t keep its own backups; pick somewhere else.']);
    expect(BackupSchedule::query()->count())->toBe(0);

    $add(['cron' => '@daily'])->assertSessionHasNoErrors();
    $add(['cron' => '0 4 * * *'])->assertSessionHasErrors(['prefix' => 'Another schedule of shop-db already goes to R2 at that path. Give this one its own path.']);
    foreach (range(1, 4) as $i) {
        $add(['prefix' => "copy-{$i}"])->assertSessionHasNoErrors();
    }
    $add(['prefix' => 'copy-5'])->assertSessionHasErrors(['service' => 'A database has at most 5 schedules of its own.']);
});

test('a schedule keeps as many as the machine until its daemon can keep another number at the destination', function () {
    config()->set('daemon.backup_keep_since', '0.1.1-pre.60');
    [$workspace, $machine, $base, $r2] = scheduledDatabase();
    $machine->forceFill(['daemon_version' => '0.1.1-pre.60', 'backup_keep' => 14])->save();
    $add = fn (array $data) => $this->actingAs($workspace->owner)
        ->post($base."/machines/{$machine->id}/backup-schedules", ['service' => 'docker:pg1', 'destination_id' => $r2->id, 'cron' => '0 3 * * *', ...$data]);

    $add(['keep' => 30])->assertSessionHasErrors(['keep' => 'shop-box keeps as many at the destination as on the machine (14). Update its daemon to choose a different number for a schedule.']);
    $add(['keep' => 14])->assertSessionHasNoErrors();
    $schedule = BackupSchedule::query()->sole();
    expect($schedule->keep)->toBeNull();

    $this->travelTo(CarbonImmutable::parse('2026-12-07 03:00:00'));
    keepUp($machine);
    $this->artisan('backups:run-schedules')->assertSuccessful();
    expect(scheduleJobsSent()[0])->toMatchArray(['keep' => 14])->not->toHaveKey('destination_keep');

    config()->set('daemon.backup_destination_keep_since', '0.1.1-pre.70');
    $machine->forceFill(['daemon_version' => '0.1.1-pre.70'])->save();
    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backup-schedules/{$schedule->id}", [
        'destination_id' => $r2->id, 'cron' => '0 3 * * *', 'keep' => 30,
    ])->assertSessionHasNoErrors();
    expect($schedule->fresh()->keep)->toBe(30)
        ->and(ActivityLine::describe(Activity::query()->where('action', 'backups.service_schedule')->latest('id')->first(), false)['after'])->toBe('0 3 * * * to R2, keeping the last 30');

    Backup::query()->update(['state' => 'succeeded']);
    $this->travel(1)->days();
    keepUp($machine);
    $this->artisan('backups:run-schedules')->assertSuccessful();
    expect(collect(scheduleJobsSent())->last())->toMatchArray(['keep' => 14, 'destination_keep' => 30]);

    $this->actingAs($workspace->owner)->get($base.'/backups')->assertInertia(fn (Assert $page) => $page
        ->where('machines.0.canChooseScheduleKeep', true)
        ->where('machines.0.serviceList.0.schedules.0.keep', 30)
        ->where('machines.0.serviceList.0.schedules.0.path', "serveros/{$workspace->slug}/shop-box/scheduled")
        ->where('machines.0.serviceList.0.schedules.0.lastRun.state', 'queued')
        ->where('machines.0.serviceList.1.schedules', null)
        ->etc());
});

test('only people who manage machines change a database’s schedules, and only on their own machines', function () {
    [$workspace, $machine, $base, $r2] = scheduledDatabase();
    $schedule = $machine->backupSchedules()->create(['service' => 'docker:pg1', 'service_name' => 'shop-db', 'backup_destination_id' => $r2->id, 'cron' => '@daily']);
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $body = ['service' => 'docker:pg1', 'destination_id' => $r2->id, 'cron' => '@weekly'];

    $this->actingAs($viewer)->post($base."/machines/{$machine->id}/backup-schedules", $body)->assertForbidden();
    $this->actingAs($viewer)->put($base."/machines/{$machine->id}/backup-schedules/{$schedule->id}", $body)->assertForbidden();
    $this->actingAs($viewer)->delete($base."/machines/{$machine->id}/backup-schedules/{$schedule->id}")->assertForbidden();

    [$other, $theirs] = scheduledDatabase();
    $this->actingAs($other->owner)->put($other->url()."/machines/{$theirs->id}/backup-schedules/{$schedule->id}", $body)->assertNotFound();
    $this->actingAs($other->owner)->delete($other->url()."/machines/{$machine->id}/backup-schedules/{$schedule->id}")->assertNotFound();
    expect($schedule->fresh()->cron)->toBe('@daily');

    $this->actingAs($workspace->owner)->delete($base."/machines/{$machine->id}/backup-schedules/{$schedule->id}")->assertRedirect();
    expect(BackupSchedule::query()->count())->toBe(0)
        ->and(Activity::query()->where('action', 'backups.service_schedule_remove')->sole()->meta)->toMatchArray(['cron' => '@daily', 'destination' => 'R2']);
});

test('removing a destination removes the schedules that sent there, and their backups stay in history', function () {
    [$workspace, $machine, $base, $r2, $b2] = scheduledDatabase();
    $gone = $machine->backupSchedules()->create(['service' => 'docker:pg1', 'service_name' => 'shop-db', 'backup_destination_id' => $r2->id, 'cron' => '@daily']);
    $machine->backupSchedules()->create(['service' => 'docker:pg1', 'service_name' => 'shop-db', 'backup_destination_id' => $b2->id, 'cron' => '@daily']);
    $backup = $machine->backups()->create(['backup_destination_id' => $r2->id, 'backup_schedule_id' => $gone->id, 'service' => 'docker:pg1', 'service_name' => 'shop-db', 'trigger' => 'scheduled', 'state' => 'succeeded']);

    $this->actingAs($workspace->owner)->delete($base."/backup-destinations/{$r2->id}")->assertRedirect();

    expect(BackupSchedule::query()->pluck('backup_destination_id')->all())->toBe([$b2->id])
        ->and($backup->fresh())->not->toBeNull()->backup_schedule_id->toBeNull();
});

test('a database container recreated since is still backed up on its schedule, under its new key', function () {
    [, $machine, , $r2] = scheduledDatabase();
    $schedule = $machine->backupSchedules()->create(['service' => 'docker:pg1', 'service_name' => 'shop-db', 'backup_destination_id' => $r2->id, 'cron' => '0 3 * * *']);
    $machine->forceFill(['inventory' => ['services' => [
        ['key' => 'docker:pg2', 'name' => 'shop-db', 'kind' => 'database', 'details' => ['managed' => 'true', 'backup' => 'pg_dumpall']],
    ]]])->save();

    $this->travelTo(CarbonImmutable::parse('2026-12-07 03:00:00'));
    keepUp($machine);
    $this->artisan('backups:run-schedules')->assertSuccessful();

    expect(scheduleJobsSent()[0]['service'])->toBe('docker:pg2')
        ->and($schedule->fresh()->service)->toBe('docker:pg2')
        ->and(DaemonJob::query()->sole()->service)->toBe('docker:pg2');
});

test('a machine that moves workspace keeps the schedules whose destination came along, and stops the rest', function () {
    [$workspace, $machine, , $r2, $b2] = scheduledDatabase();
    $stayer = Machine::factory()->for($workspace)->create(['name' => 'other-box']);
    $stayer->forceFill(['backup_destination_id' => $r2->id])->save();
    $machine->forceFill(['backup_destination_id' => $r2->id])->save();
    $copied = $machine->backupSchedules()->create(['service' => 'docker:pg1', 'service_name' => 'shop-db', 'backup_destination_id' => $r2->id, 'cron' => '@daily']);
    $machine->backupSchedules()->create(['service' => 'docker:pg1', 'service_name' => 'shop-db', 'backup_destination_id' => $b2->id, 'cron' => '@daily']);
    $to = Workspace::factory()->create(['owner_id' => $workspace->owner_id]);

    $notes = app(MoveMachines::class)->move(collect([$machine->fresh()]), $to, $workspace->owner);

    $copy = $machine->fresh()->backup_destination_id;
    expect($copy)->not->toBe($r2->id)
        ->and(BackupSchedule::query()->pluck('backup_destination_id', 'id')->all())->toBe([$copied->id => $copy])
        ->and($notes)->toContain('shop-box: shop-db’s own schedule to B2 stopped, as that destination stays behind.');
});
