<?php

use App\Models\BackupDestination;
use App\Models\BackupSchedule;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Backups\BackupSchedules;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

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
    $machine->forceFill(['backup_keep' => 14])->save();

    expect(trySchedule($machine, $r2, ['keep' => 30]))->toBe(['keep', 'shop-box keeps as many at the destination as on the machine (14). Update its daemon to choose a different number for a schedule.'])
        ->and(trySchedule($machine, $r2, ['keep' => 14]))->toBeNull();
    $schedule = BackupSchedule::query()->sole();
    expect($schedule->keep)->toBeNull()
        ->and(BackupSchedules::keeps($schedule))->toBe(14)
        ->and(BackupSchedules::prunes($schedule))->toBeFalse();

    config()->set('daemon.backup_destination_keep_since', '0.1.1-pre.70');
    $machine->forceFill(['daemon_version' => '0.1.1-pre.70'])->save();
    $schedule->forceFill(['keep' => 30])->save();
    $schedule = $schedule->fresh();
    expect(BackupSchedules::keeps($schedule))->toBe(30)
        ->and(BackupSchedules::prunes($schedule))->toBeTrue();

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
