<?php

use App\Actions\Machines\MoveMachines;
use App\Models\Activity;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupSchedule;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\Backups\BackupRunner;
use App\Support\Backups\BackupSchedules;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as GatewayRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/** @return array{0: Workspace, 1: Machine, 2: BackupDestination, 3: BackupDestination} */
function scheduledDatabase(bool $oneAtATime = false): array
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
    // A daemon that can be told how many to keep also takes a service's backups one at a time.
    if ($oneAtATime) {
        config()->set('daemon.backup_keep_since', '0.1.1-pre.60');
        $machine->forceFill(['daemon_version' => '0.1.1-pre.60'])->save();
    }

    return [$workspace, $machine, scheduleBucket($workspace, 'R2'), scheduleBucket($workspace, 'B2', 'b2-copies')];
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

/** @param  array<string, mixed>  $attributes */
function dbSchedule(Machine $machine, BackupDestination $destination, array $attributes = []): BackupSchedule
{
    return $machine->backupSchedules()->create(['service' => 'docker:pg1', 'service_name' => 'shop-db', 'backup_destination_id' => $destination->id, 'cron' => '0 3 * * *', ...$attributes]);
}

/**
 * Saves a new schedule as the page and the tools do: null, or why not.
 *
 * @param  array<string, mixed>  $attributes
 * @return array{0: string, 1: string}|null
 */
function trySchedule(Machine $machine, BackupDestination $destination, array $attributes = []): ?array
{
    $schedule = $machine->backupSchedules()->make(['service' => 'docker:pg1', 'service_name' => 'shop-db', 'cron' => '0 3 * * *', ...$attributes]);
    $schedule->setRelation('machine', $machine);

    return BackupSchedules::save($schedule, $destination);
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

function finishScheduled(Machine $machine, Backup $backup): void
{
    test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', [
        'envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $backup->daemon_job_id, 'state' => 'succeeded', 'result' => ['bytes' => 10]]]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
}

test('a database’s schedules to two destinations each back it up alone, under snapshot names of their own', function () {
    [$workspace, $machine, $r2, $b2] = scheduledDatabase(oneAtATime: true);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 02:59:00'));
    $first = dbSchedule($machine, $r2);
    $second = dbSchedule($machine, $b2, ['prefix' => 'nightly/shop']);

    $this->artisan('backups:run-schedules')->assertSuccessful();
    expect(scheduleJobsSent())->toBe([]);

    $this->travel(1)->minutes();
    keepUp($machine);
    $this->artisan('backups:run-schedules')->assertSuccessful();
    $this->artisan('backups:run-schedules')->assertSuccessful();

    $jobs = scheduleJobsSent();
    expect($jobs)->toHaveCount(2)
        ->and($jobs[0])->toMatchArray(['type' => 'backup_to', 'service' => 'docker:pg1', 'reason' => "sched{$first->id}", 'prefix' => "serveros/{$workspace->slug}/shop-box/scheduled", 'keep' => 7])
        ->and($jobs[0]['destination']['bucket'])->toBe('worlds')
        ->and($jobs[0])->not->toHaveKey('destination_keep')
        ->and($jobs[1])->toMatchArray(['service' => 'docker:pg1', 'reason' => "sched{$second->id}", 'prefix' => 'serveros/nightly/shop'])
        ->and($jobs[1]['destination']['bucket'])->toBe('b2-copies')
        ->and(Backup::query()->get(['backup_schedule_id', 'trigger'])->toArray())->toBe([
            ['backup_schedule_id' => $first->id, 'trigger' => 'scheduled'],
            ['backup_schedule_id' => $second->id, 'trigger' => 'scheduled'],
        ]);

    // The machine's own daily backup isn't held back by the database's, and names its snapshots apart.
    $machine->forceFill(['backup_destination_id' => $r2->id, 'backup_schedule' => 'daily'])->save();
    $this->artisan('backups:run-due')->assertSuccessful();
    expect(Backup::query()->whereNull('backup_schedule_id')->pluck('service')->all())->toBe(['docker:pg1', 'docker:web'])
        ->and(collect(scheduleJobsSent())->last()['reason'])->toBe('scheduled');
});

test('on a daemon that would back a service up twice at once, a schedule waits for the backup before it', function () {
    [, $machine, $r2, $b2] = scheduledDatabase();
    $this->travelTo(CarbonImmutable::parse('2026-12-07 02:59:00'));
    $first = dbSchedule($machine, $r2);
    $second = dbSchedule($machine, $b2, ['prefix' => 'copies']);

    $this->travel(1)->minutes();
    keepUp($machine);
    $this->artisan('backups:run-schedules')->assertSuccessful();
    $this->travel(5)->minutes();
    keepUp($machine);
    $this->artisan('backups:run-schedules')->assertSuccessful();
    expect(scheduleJobsSent())->toHaveCount(1)
        ->and(scheduleJobsSent()[0]['reason'])->toBe("sched{$first->id}");

    finishScheduled($machine, Backup::query()->sole());
    $this->travel(1)->minutes();
    keepUp($machine);
    $this->artisan('backups:run-schedules')->assertSuccessful();
    expect(collect(scheduleJobsSent())->pluck('reason')->all())->toBe(["sched{$first->id}", "sched{$second->id}"])
        ->and(Activity::query()->where('action', 'backup.schedule_skipped')->exists())->toBeFalse();
});

test('a run that couldn’t start on its minute starts later within the hour, and is said to be missed after that', function () {
    [, $machine, $r2] = scheduledDatabase(oneAtATime: true);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 02:00:00'));
    $schedule = dbSchedule($machine, $r2);

    // The machine is offline at 03:00 and back at 03:07.
    $this->travelTo(CarbonImmutable::parse('2026-12-07 03:00:00'));
    $machine->forceFill(['last_seen_at' => now()->subHour()])->save();
    $this->artisan('backups:run-schedules')->assertSuccessful();
    expect(scheduleJobsSent())->toBe([]);

    $this->travelTo(CarbonImmutable::parse('2026-12-07 03:07:00'));
    keepUp($machine);
    $this->artisan('backups:run-schedules')->assertSuccessful();
    $this->artisan('backups:run-schedules')->assertSuccessful();
    expect(scheduleJobsSent())->toHaveCount(1);
    finishScheduled($machine, Backup::query()->sole());

    // The next day the panel's scheduler is down from 02:50 to 04:30.
    $this->travelTo(CarbonImmutable::parse('2026-12-08 04:30:00'));
    keepUp($machine);
    $this->artisan('backups:run-schedules')->assertSuccessful();
    $this->artisan('backups:run-schedules')->assertSuccessful();

    $missed = Activity::query()->where('action', 'backup.schedule_skipped')->sole();
    expect(scheduleJobsSent())->toHaveCount(1)
        ->and($missed->meta['reason'])->toBe('it missed its run at 03:00 UTC, as it couldn’t start within an hour')
        ->and(ActivityLine::describe($missed, false))->toMatchArray(['verb' => 'wasn’t backed up on its schedule to', 'subject' => 'shop-db'])
        ->and($schedule->fresh()->last_run_at->toDateTimeString())->toBe('2026-12-07 03:07:00');
});

test('a run waits for the one before it, then still starts; one that can’t start says why', function () {
    [, $machine, $r2] = scheduledDatabase(oneAtATime: true);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 02:59:00'));
    dbSchedule($machine, $r2, ['cron' => '@hourly']);

    $this->travel(1)->minutes();
    keepUp($machine);
    $this->artisan('backups:run-schedules')->assertSuccessful();
    // 04:00 comes while 03:00's is still going: it waits, and isn't dealt with.
    $this->travel(1)->hours();
    keepUp($machine);
    $this->artisan('backups:run-schedules')->assertSuccessful();
    expect(Backup::query()->count())->toBe(1)
        ->and(Activity::query()->where('action', 'backup.schedule_skipped')->exists())->toBeFalse();

    finishScheduled($machine, Backup::query()->sole());
    $this->travel(1)->minutes();
    keepUp($machine);
    $this->artisan('backups:run-schedules')->assertSuccessful();
    expect(Backup::query()->count())->toBe(2);

    finishScheduled($machine, Backup::query()->latest('id')->first());
    $r2->forceFill(['status' => 'setting_up'])->save();
    $this->travelTo(CarbonImmutable::parse('2026-12-07 05:00:00'));
    keepUp($machine);
    $this->artisan('backups:run-schedules')->assertSuccessful();

    expect(Backup::query()->count())->toBe(2)
        ->and(Activity::query()->where('action', 'backup.schedule_skipped')->sole()->meta)->toMatchArray(['destination' => 'R2', 'reason' => "R2 isn't ready yet"]);
});

test('removing a database’s schedule never holds back the machine’s own daily backup', function () {
    [, $machine, $r2] = scheduledDatabase(oneAtATime: true);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 02:59:00'));
    $schedule = dbSchedule($machine, $r2);
    $this->travel(1)->minutes();
    keepUp($machine);
    $this->artisan('backups:run-schedules')->assertSuccessful();
    finishScheduled($machine, Backup::query()->sole());
    $schedule->delete();

    $machine->forceFill(['backup_destination_id' => $r2->id, 'backup_schedule' => 'daily'])->save();
    $this->travel(1)->hours();
    keepUp($machine);
    $this->artisan('backups:run-due')->assertSuccessful();

    expect(Backup::query()->whereNull('backup_schedule_id')->pluck('service')->all())->toBe(['docker:pg1', 'docker:web']);
});

test('schedules run at least an hour apart, only for databases, and never to the machine itself or into its own folder', function () {
    [$workspace, $machine, $r2] = scheduledDatabase();

    expect(BackupSchedules::cronProblem('*/5 * * * *'))->toBe('Backups of a database run at most once an hour. Pick a schedule with at least an hour between runs.')
        ->and(BackupSchedules::cronProblem('0,30 3 * * *'))->not->toBeNull()
        ->and(BackupSchedules::cronProblem('every night'))->toStartWith('Use five cron fields')
        ->and(BackupSchedules::cronProblem('0 0 30 2 *'))->toBe('That schedule never runs.')
        ->and(BackupSchedules::cronProblem('@daily'))->toBeNull()
        ->and(BackupSchedules::cronProblem('0 */2 * * *'))->toBeNull()
        ->and(BackupSchedules::service($machine, 'docker:web'))->toBeNull()
        ->and(BackupSchedules::prefix('/nightly//shop/'))->toBe('nightly/shop');

    $self = new BackupDestination(['name' => 'Itself', 'type' => 'machine', 'machine_id' => $machine->id]);
    $self->workspace_id = $workspace->id;
    $self->save();
    expect(trySchedule($machine, $self))->toBe(['destination', 'A machine can\'t keep its own backups; pick somewhere else.'])
        ->and(trySchedule($machine, scheduleBucket(Workspace::factory()->create(), 'Theirs')))->toBe(['destination', 'No such backup destination in this workspace.'])
        ->and(trySchedule($machine, $r2, ['prefix' => "{$workspace->slug}/shop-box"])[0])->toBe('prefix')
        ->and(trySchedule($machine, $r2, ['prefix' => "{$workspace->slug}/shop-box/db"]))->toBe(['prefix', 'That’s where shop-box’s own backups go. Choose another path.'])
        ->and(BackupSchedule::query()->count())->toBe(0);

    expect(trySchedule($machine, $r2))->toBeNull()
        ->and(trySchedule($machine, $r2, ['cron' => '0 4 * * *']))->toBe(['prefix', 'Another schedule of shop-db already goes to R2 at that path. Give this one its own path.']);
    foreach (range(1, 4) as $i) {
        expect(trySchedule($machine, $r2, ['prefix' => "copy-{$i}"]))->toBeNull();
    }
    expect(trySchedule($machine, $r2, ['prefix' => 'copy-5']))->toBe(['service', 'A database has at most 5 schedules of its own.']);
});

test('a schedule keeps as many as the machine until its daemon can keep another number at the destination', function () {
    [, $machine, $r2] = scheduledDatabase(oneAtATime: true);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 02:00:00'));
    $machine->forceFill(['backup_keep' => 14])->save();

    expect(trySchedule($machine, $r2, ['keep' => 30]))->toBe(['keep', 'shop-box keeps as many at the destination as on the machine (14). Update its daemon to choose a different number for a schedule.'])
        ->and(trySchedule($machine, $r2, ['keep' => 14]))->toBeNull();
    $schedule = BackupSchedule::query()->sole();
    expect($schedule->keep)->toBeNull()
        ->and(BackupSchedules::keeps($schedule))->toBe(14)
        ->and(BackupSchedules::prunes($schedule))->toBeFalse();

    $this->travelTo(CarbonImmutable::parse('2026-12-07 03:00:00'));
    keepUp($machine);
    $this->artisan('backups:run-schedules')->assertSuccessful();
    expect(scheduleJobsSent()[0])->toMatchArray(['keep' => 14])->not->toHaveKey('destination_keep');

    config()->set('daemon.backup_destination_keep_since', '0.1.1-pre.70');
    $machine->forceFill(['daemon_version' => '0.1.1-pre.70'])->save();
    $schedule->forceFill(['keep' => 30])->save();
    $schedule = $schedule->fresh();
    expect(BackupSchedules::keeps($schedule))->toBe(30)
        ->and(BackupSchedules::prunes($schedule))->toBeTrue();

    finishScheduled($machine, Backup::query()->sole());
    $this->travel(1)->days();
    keepUp($machine);
    $this->artisan('backups:run-schedules')->assertSuccessful();
    expect(collect(scheduleJobsSent())->last())->toMatchArray(['keep' => 14, 'destination_keep' => 30]);

    // Another machine's SFTP keeps every backup.
    $vault = Machine::factory()->for($machine->workspace)->create();
    $sftp = new BackupDestination(['name' => 'Vault', 'type' => 'machine', 'machine_id' => $vault->id]);
    $sftp->workspace_id = $machine->workspace_id;
    $sftp->save();
    expect(BackupSchedules::prunes(dbSchedule($machine, $sftp)))->toBeFalse();
});

test('a database container recreated since keeps its schedules, so another to the same place is refused', function () {
    [, $machine, $r2] = scheduledDatabase();
    $old = dbSchedule($machine, $r2, ['service' => 'docker:old-pg']);
    $updated = $old->updated_at;
    $this->travel(5)->minutes();

    expect(trySchedule($machine, $r2))->toBe(['prefix', 'Another schedule of shop-db already goes to R2 at that path. Give this one its own path.'])
        ->and($old->fresh()->service)->toBe('docker:pg1')
        // Which runs are dealt with doesn't move.
        ->and($old->fresh()->updated_at?->equalTo($updated))->toBeTrue();

    // Editing one loaded before the container was recreated again checks it under its new key.
    $other = dbSchedule($machine, $r2, ['prefix' => 'copies']);
    $machine->forceFill(['inventory' => ['services' => [
        ['key' => 'docker:pg3', 'name' => 'shop-db', 'kind' => 'database', 'details' => ['managed' => 'true', 'backup' => 'pg_dumpall']],
    ]]])->save();
    $other->setRelation('machine', $machine)->prefix = null;
    expect(BackupSchedules::save($other, $r2))->toBe(['prefix', 'Another schedule of shop-db already goes to R2 at that path. Give this one its own path.'])
        ->and(BackupSchedule::query()->orderBy('id')->get(['service', 'prefix'])->toArray())->toBe([['service' => 'docker:pg3', 'prefix' => null], ['service' => 'docker:pg3', 'prefix' => 'copies']]);

    // Saved unchanged after another recreation: only the key moves, not which runs are dealt with.
    $unchanged = $old->fresh()->setRelation('machine', $machine);
    $machine->forceFill(['inventory' => ['services' => [
        ['key' => 'docker:pg4', 'name' => 'shop-db', 'kind' => 'database', 'details' => ['managed' => 'true', 'backup' => 'pg_dumpall']],
    ]]])->save();
    $this->travel(5)->minutes();
    expect(BackupSchedules::save($unchanged, $r2))->toBeNull()
        ->and($unchanged->wasChanged())->toBeFalse()
        ->and($unchanged->fresh()->service)->toBe('docker:pg4')
        ->and($unchanged->fresh()->updated_at?->equalTo($updated))->toBeTrue();
});

test('a database container recreated since still lists its schedules, under its new key', function () {
    [, $machine, $r2] = scheduledDatabase();
    $schedule = dbSchedule($machine, $r2);
    $machine->forceFill(['inventory' => ['services' => [
        ['key' => 'docker:pg2', 'name' => 'shop-db', 'kind' => 'database', 'details' => ['managed' => 'true', 'backup' => 'pg_dumpall']],
    ]]])->save();

    $listed = BackupSchedules::byService([$machine->id]);
    expect($listed->keys()->all())->toBe(["{$machine->id}|docker:pg2"])
        ->and($listed->first()[0])->toMatchArray(['id' => $schedule->id, 'service' => 'docker:pg2'])
        ->and($schedule->fresh()->service)->toBe('docker:pg1');
});

test('a database container recreated since is still backed up on its schedule, under its new key', function () {
    [, $machine, $r2] = scheduledDatabase();
    $this->travelTo(CarbonImmutable::parse('2026-12-07 02:00:00'));
    $schedule = dbSchedule($machine, $r2);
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

test('a schedule never sends a machine’s data to a destination in another workspace', function () {
    [, $machine, $r2] = scheduledDatabase(oneAtATime: true);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 02:00:00'));
    dbSchedule($machine, $r2);
    $r2->forceFill(['workspace_id' => Workspace::factory()->create()->id])->save();

    $this->travelTo(CarbonImmutable::parse('2026-12-07 03:00:00'));
    keepUp($machine);
    $this->artisan('backups:run-schedules')->assertSuccessful();

    expect(scheduleJobsSent())->toBe([])
        ->and(Activity::query()->where('action', 'backup.schedule_skipped')->sole()->meta['reason'])->toBe('R2 is in another workspace now');
});

test('removing a destination removes the schedules that sent there, and their backups stay in history', function () {
    [$workspace, $machine, $r2, $b2] = scheduledDatabase();
    $gone = dbSchedule($machine, $r2);
    dbSchedule($machine, $b2);
    $backup = $machine->backups()->create(['backup_destination_id' => $r2->id, 'backup_schedule_id' => $gone->id, 'service' => 'docker:pg1', 'service_name' => 'shop-db', 'trigger' => 'scheduled', 'state' => 'succeeded']);

    $r2->delete();

    // The backup still says a database schedule took it, not the machine's run.
    expect(BackupSchedule::query()->pluck('backup_destination_id')->all())->toBe([$b2->id])
        ->and($backup->fresh())->not->toBeNull()->backup_schedule_id->toBe($gone->id);
});

test('removing a destination warns about its database schedules first and says which went, on the page and over MCP', function () {
    [$workspace, $machine, $r2, $b2] = scheduledDatabase();
    dbSchedule($machine, $r2);
    dbSchedule($machine, $b2, ['cron' => '@weekly']);
    $base = $workspace->url();

    $this->actingAs($workspace->owner)->get($base.'/backups/destinations')->assertInertia(fn (Assert $page) => $page
        ->where('destinations.0.schedules', ['shop-db on shop-box (@weekly)'])
        ->where('destinations.1.schedules', ['shop-db on shop-box (0 3 * * *)']));
    $this->actingAs($workspace->owner)->delete($base."/backup-destinations/{$r2->id}")
        ->assertSessionHas('inertia.flash_data.toast.message', 'Removed R2. Backups already there are untouched. Databases’ own schedules to it were removed: shop-db on shop-box (0 3 * * *).');

    $key = mcpKey($workspace);
    expect(mcpCall($workspace, $key, 'remove_backup_destination', ['destination' => 'B2'])['text'])
        ->toContain('These databases’ own schedules to it would be removed for good: shop-db on shop-box (@weekly).');
    $result = mcpCall($workspace, $key, 'remove_backup_destination', ['destination' => 'B2', 'confirm' => 'B2']);
    expect($result['data']['schedulesRemoved'])->toBe(['shop-db on shop-box (@weekly)'])
        ->and($result['data']['note'])->toContain('These databases’ own schedules to it were removed: shop-db on shop-box (@weekly).')
        ->and(BackupSchedule::query()->count())->toBe(0);
});

test('a schedule never lands where the machine’s own backups, or another schedule’s, go, even through another destination for the bucket', function () {
    [$workspace, $machine, $r2] = scheduledDatabase();
    // The same bucket as R2, without its serveros/ prefix.
    $bare = scheduleBucket($workspace, 'Bare');
    $bare->forceFill(['settings' => [...$bare->settings, 'prefix' => '']])->save();
    $machine->forceFill(['backup_destination_id' => $r2->id])->save();

    expect(trySchedule($machine, $bare, ['prefix' => "serveros/{$workspace->slug}/shop-box"]))->toBe(['prefix', 'That’s where shop-box’s own backups go. Choose another path.'])
        ->and(trySchedule($machine, $r2))->toBeNull()
        ->and(trySchedule($machine, $bare, ['cron' => '0 4 * * *', 'prefix' => "serveros/{$workspace->slug}/shop-box/scheduled"]))->toBe(['prefix', 'Another schedule of shop-db already goes to R2 at that path. Give this one its own path.'])
        ->and(BackupSchedule::query()->count())->toBe(1);
});

test('the machine’s own backup of a database never goes where one of its schedules lands, and says why', function () {
    [$workspace, $machine, $r2, $b2] = scheduledDatabase();
    // A destination changed since: B2 points at R2's bucket without a prefix.
    $b2->forceFill(['settings' => [...$r2->settings, 'prefix' => '']])->save();
    dbSchedule($machine, $b2, ['prefix' => "serveros/{$workspace->slug}/shop-box"]);
    $machine->forceFill(['backup_destination_id' => $r2->id])->save();

    expect(app(BackupRunner::class)->run($machine, $workspace->owner, 'manual'))->toBe(1)
        ->and(collect(scheduleJobsSent())->pluck('service')->all())->toBe(['docker:web'])
        ->and(Backup::query()->where('service', 'docker:pg1')->sole())->state->toBe('failed')
        ->error->toBe('shop-db’s own schedule to B2 sends its backups to the same place. Give that schedule its own path, or shop-box another destination.');
});

test('a run is skipped, and says why, once its destination changed to where another schedule’s backups go', function () {
    [, $machine, $r2, $b2] = scheduledDatabase(oneAtATime: true);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 02:00:00'));
    dbSchedule($machine, $r2, ['keep' => null]);
    dbSchedule($machine, $b2, ['cron' => '0 4 * * *']);
    $b2->forceFill(['settings' => $r2->settings])->save();

    $this->travelTo(CarbonImmutable::parse('2026-12-07 03:00:00'));
    keepUp($machine);
    $this->artisan('backups:run-schedules')->assertSuccessful();

    expect(scheduleJobsSent())->toBe([])
        ->and(Activity::query()->where('action', 'backup.schedule_skipped')->sole()->meta)->toMatchArray([
            'destination' => 'R2', 'reason' => 'Another schedule of shop-db already goes to B2 at that path. Give this one its own path',
        ]);
});

test('a machine that moves workspace keeps the schedules whose destination came along, and stops the rest', function () {
    [$workspace, $machine, $r2, $b2] = scheduledDatabase();
    $stayer = Machine::factory()->for($workspace)->create(['name' => 'other-box']);
    $stayer->forceFill(['backup_destination_id' => $r2->id])->save();
    $machine->forceFill(['backup_destination_id' => $r2->id])->save();
    $copied = dbSchedule($machine, $r2);
    dbSchedule($machine, $b2);
    $to = Workspace::factory()->create(['owner_id' => $workspace->owner_id]);

    $notes = app(MoveMachines::class)->move(collect([$machine->fresh()]), $to, $workspace->owner);

    $copy = $machine->fresh()->backup_destination_id;
    expect($copy)->not->toBe($r2->id)
        ->and(BackupSchedule::query()->pluck('backup_destination_id', 'id')->all())->toBe([$copied->id => $copy])
        ->and($notes)->toContain('shop-box: shop-db’s own schedule to B2 stopped, as that destination stays behind.');
});

test('a destination a staying database’s schedule uses never moves to another workspace', function () {
    [$workspace, $machine, $r2] = scheduledDatabase();
    $mover = Machine::factory()->for($workspace)->create(['name' => 'web-box']);
    $mover->forceFill(['backup_destination_id' => $r2->id])->save();
    $schedule = dbSchedule($machine, $r2);
    $to = Workspace::factory()->create(['owner_id' => $workspace->owner_id]);

    app(MoveMachines::class)->move(collect([$mover->fresh()]), $to, $workspace->owner);

    expect($r2->fresh()->workspace_id)->toBe($workspace->id)
        ->and($mover->fresh()->backup_destination_id)->not->toBe($r2->id)
        ->and(BackupDestination::query()->find($mover->fresh()->backup_destination_id)->workspace_id)->toBe($to->id)
        ->and($schedule->fresh()->backup_destination_id)->toBe($r2->id);
});

test('a receiving machine that moves stops the staying databases’ schedules to it, and gets a new key', function () {
    [$workspace, $machine] = scheduledDatabase();
    $vault = Machine::factory()->for($workspace)->create(['name' => 'vault']);
    $receiver = new BackupDestination(['name' => 'Vault', 'type' => 'machine', 'machine_id' => $vault->id]);
    $receiver->workspace_id = $workspace->id;
    $receiver->forceFill(['public_key' => 'ssh-ed25519 AAAAold', 'private_key' => 'PRIVATE'])->save();
    dbSchedule($machine, $receiver);
    $to = Workspace::factory()->create(['owner_id' => $workspace->owner_id]);

    $notes = app(MoveMachines::class)->move(collect([$vault->fresh()]), $to, $workspace->owner);

    expect($receiver->fresh()->workspace_id)->toBe($to->id)
        ->and(BackupSchedule::query()->count())->toBe(0)
        ->and($notes)->toContain('shop-box: shop-db’s own schedule to Vault stopped, as vault moved.')
        ->and($receiver->fresh()->public_key)->not->toBe('ssh-ed25519 AAAAold');
});

test('a machine that moves away from a receiving machine its schedule sent to leaves it with a new key', function () {
    [$workspace, $machine] = scheduledDatabase();
    $vault = Machine::factory()->for($workspace)->create(['name' => 'vault']);
    $receiver = new BackupDestination(['name' => 'Vault', 'type' => 'machine', 'machine_id' => $vault->id]);
    $receiver->workspace_id = $workspace->id;
    $receiver->forceFill(['public_key' => 'ssh-ed25519 AAAAold', 'private_key' => 'PRIVATE'])->save();
    dbSchedule($machine, $receiver);
    $to = Workspace::factory()->create(['owner_id' => $workspace->owner_id]);

    $notes = app(MoveMachines::class)->move(collect([$machine->fresh()]), $to, $workspace->owner);

    expect($receiver->fresh()->workspace_id)->toBe($workspace->id)
        ->and(BackupSchedule::query()->count())->toBe(0)
        ->and($notes)->toContain('shop-box: shop-db’s own schedule to Vault stopped, as that destination stays behind.')
        ->and($receiver->fresh()->public_key)->not->toBe('ssh-ed25519 AAAAold');
});

test('two machines moving together keep a schedule whose destination came along, whichever is first', function (bool $scheduleFirst) {
    [$workspace, $machine, $r2] = scheduledDatabase();
    $other = Machine::factory()->for($workspace)->create(['name' => 'web-box']);
    $other->forceFill(['backup_destination_id' => $r2->id])->save();
    $schedule = dbSchedule($machine, $r2);
    $to = Workspace::factory()->create(['owner_id' => $workspace->owner_id]);

    $moving = $scheduleFirst ? [$machine->fresh(), $other->fresh()] : [$other->fresh(), $machine->fresh()];
    app(MoveMachines::class)->move(collect($moving), $to, $workspace->owner);

    expect($r2->fresh()->workspace_id)->toBe($to->id)
        ->and($schedule->fresh()?->backup_destination_id)->toBe($r2->id);
})->with(['the schedule’s machine first' => true, 'the other first' => false]);

test('a run that waits past the next one is said to be missed, once', function (bool $oneAtATime) {
    [, $machine, $r2] = scheduledDatabase($oneAtATime);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 02:30:00'));
    dbSchedule($machine, $r2, ['cron' => '@hourly']);
    $tick = function (string $at) use ($machine) {
        $this->travelTo(CarbonImmutable::parse("2026-12-07 {$at}"));
        keepUp($machine);
        DaemonJob::query()->update(['updated_at' => now()]);
        $this->artisan('backups:run-schedules')->assertSuccessful();
    };

    // 03:00 starts, and is still going at 04:00 and 05:00.
    $tick('03:00:00');
    $tick('04:00:00');
    $tick('05:01:00');
    $tick('05:02:00');
    expect(scheduleJobsSent())->toHaveCount(1)
        ->and(Activity::query()->where('action', 'backup.schedule_skipped')->sole()->meta['reason'])->toBe('it missed its run at 04:00 UTC, as it couldn’t start within an hour');

    finishScheduled($machine, Backup::query()->sole());
    $tick('05:03:00');
    expect(scheduleJobsSent())->toHaveCount(2)
        ->and(Activity::query()->where('action', 'backup.schedule_skipped')->count())->toBe(1);
})->with(['a daemon that takes snapshots side by side' => false, 'one that takes them one at a time' => true]);

test('after a long outage the runs it missed are counted, not only the last', function () {
    [, $machine, $r2] = scheduledDatabase(oneAtATime: true);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 00:30:00'));
    dbSchedule($machine, $r2, ['cron' => '@hourly']);

    // The panel's scheduler is down until 05:10: 01:00 to 04:00 are gone, 05:00 still starts.
    $this->travelTo(CarbonImmutable::parse('2026-12-07 05:10:00'));
    keepUp($machine);
    $this->artisan('backups:run-schedules')->assertSuccessful();
    $this->artisan('backups:run-schedules')->assertSuccessful();

    expect(scheduleJobsSent())->toHaveCount(1)
        ->and(Activity::query()->where('action', 'backup.schedule_skipped')->sole()->meta['reason'])->toBe('it missed 4 runs from 7 Dec 01:00 UTC, as none could start within an hour');
});

test('while a machine stays offline, each run it misses is said once, however long it waits', function () {
    [, $machine, $r2] = scheduledDatabase(oneAtATime: true);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 00:30:00'));
    dbSchedule($machine, $r2, ['cron' => '@hourly']);
    $machine->forceFill(['last_seen_at' => now()->subDay()])->save();
    $tick = function (string $at) {
        $this->travelTo(CarbonImmutable::parse($at));
        $this->artisan('backups:run-schedules')->assertSuccessful();
    };

    $tick('2026-12-07 02:00:00');
    $tick('2026-12-08 02:30:00');
    $tick('2026-12-08 02:31:00');
    // Past the 48 it checks, it carries on from there, not from the start again.
    $tick('2026-12-10 02:30:00');
    $tick('2026-12-10 03:30:00');

    expect(scheduleJobsSent())->toBe([])
        ->and(Activity::query()->where('action', 'backup.schedule_skipped')->orderBy('id')->get()->pluck('meta.reason')->all())->toBe([
            'it missed its run at 01:00 UTC, as it couldn’t start within an hour',
            'it missed 24 runs from 7 Dec 02:00 UTC, as none could start within an hour',
            'it missed 48 or more runs from 8 Dec 02:00 UTC, as none could start within an hour',
            'it missed its run at 02:00 UTC, as it couldn’t start within an hour',
        ]);
});

test('at most 50 schedules start in one minute, and the rest on the next', function () {
    [$workspace, , $r2] = scheduledDatabase(oneAtATime: true);
    $second = Workspace::factory()->create();
    $theirs = scheduleBucket($second, 'R2');
    $this->travelTo(CarbonImmutable::parse('2026-12-07 02:00:00'));
    foreach (range(1, 11) as $i) {
        // A workspace has room for 10 machines.
        [$in, $bucket] = $i <= 6 ? [$workspace, $r2] : [$second, $theirs];
        $box = Machine::factory()->for($in)->create(['name' => "db-{$i}", 'daemon_version' => '0.1.1-pre.60']);
        $box->forceFill(['uid' => (string) Str::uuid(), 'inventory' => ['services' => [
            ['key' => 'docker:pg1', 'name' => 'shop-db', 'kind' => 'database', 'details' => ['managed' => 'true', 'backup' => 'pg_dumpall']],
        ]]])->save();
        foreach (range(1, 5) as $n) {
            dbSchedule($box, $bucket, ['prefix' => "copy-{$n}"]);
        }
    }
    Machine::query()->update(['last_seen_at' => CarbonImmutable::parse('2026-12-07 03:00:00')]);

    $this->travelTo(CarbonImmutable::parse('2026-12-07 03:00:00'));
    $this->artisan('backups:run-schedules')->assertSuccessful();
    expect(scheduleJobsSent())->toHaveCount(BackupSchedules::MOST_PER_MINUTE);

    $this->travelTo(CarbonImmutable::parse('2026-12-07 03:01:00'));
    Machine::query()->update(['last_seen_at' => now()]);
    $this->artisan('backups:run-schedules')->assertSuccessful();
    expect(scheduleJobsSent())->toHaveCount(55);
});
