<?php

use App\Models\Activity;
use App\Models\BackupDestination;
use App\Models\BackupSchedule;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/** @return array{0: Workspace, 1: Machine, 2: string, 3: BackupDestination, 4: BackupDestination} */
function pageDatabase(): array
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);

    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'shop-box', 'ip_address' => '203.0.113.21']);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'inventory' => ['services' => [
            ['key' => 'docker:pg1', 'name' => 'shop-db', 'kind' => 'database', 'details' => ['managed' => 'true', 'backup' => 'pg_dumpall', 'image' => 'postgres:16']],
            ['key' => 'docker:web', 'name' => 'shop-web', 'kind' => 'app', 'details' => ['managed' => 'true']],
        ]],
    ])->save();

    return [$workspace, $machine, $workspace->url(), pageBucket($workspace, 'R2'), pageBucket($workspace, 'B2')];
}

function pageBucket(Workspace $workspace, string $name): BackupDestination
{
    $destination = new BackupDestination(['name' => $name, 'type' => 's3', 'settings' => [
        'endpoint' => 'acc.r2.cloudflarestorage.com', 'region' => 'auto', 'bucket' => strtolower($name).'-bucket',
        'access_key' => 'AKIA1', 'secret_key' => 'shh-secret', 'path_style' => true, 'prefix' => 'serveros',
    ]]);
    $destination->workspace_id = $workspace->id;
    $destination->save();

    return $destination;
}

test('the Backups page adds a database’s schedules to two destinations', function () {
    [$workspace, $machine, $base, $r2, $b2] = pageDatabase();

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

    $this->actingAs($workspace->owner)->get($base.'/backups')->assertInertia(fn (Assert $page) => $page
        ->where('schedulesPerService', 5)
        ->where('machines.0.canChooseScheduleKeep', false)
        ->where('machines.0.serviceList.0.schedules.0.path', "serveros/{$workspace->slug}/shop-box/scheduled")
        ->where('machines.0.serviceList.0.schedules.0.prunes', false)
        ->where('machines.0.serviceList.0.schedules.1.path', 'serveros/nightly/shop')
        ->where('machines.0.serviceList.1.schedules', null)
        ->etc());
});

test('the page says what’s wrong with a schedule, field by field', function () {
    [$workspace, $machine, $base, $r2] = pageDatabase();
    $add = fn (array $data) => $this->actingAs($workspace->owner)
        ->post($base."/machines/{$machine->id}/backup-schedules", ['service' => 'docker:pg1', 'destination_id' => $r2->id, 'cron' => '0 3 * * *', ...$data]);

    $add(['cron' => '*/5 * * * *'])->assertSessionHasErrors(['cron' => 'Backups of a database run at most once an hour. Pick a schedule with at least an hour between runs.']);
    $add(['service' => 'docker:web'])->assertSessionHasErrors('service');
    $add(['keep' => 1])->assertSessionHasErrors('keep');
    $add(['keep' => 30])->assertSessionHasErrors(['keep' => 'shop-box keeps as many at the destination as on the machine (7). Update its daemon to choose a different number for a schedule.']);
    $add(['prefix' => '../elsewhere'])->assertSessionHasErrors('prefix');
    $add(['prefix' => "{$workspace->slug}/shop-box/x"])->assertSessionHasErrors(['prefix' => 'That’s where shop-box’s own backups go. Choose another path.']);
    $add(['destination_id' => pageBucket(Workspace::factory()->create(), 'Theirs')->id])->assertSessionHasErrors('destination_id');
    expect(BackupSchedule::query()->count())->toBe(0);
});

test('a schedule keeps its own number at the destination once the daemon can, and the activity says so', function () {
    config()->set('daemon.backup_keep_since', '0.1.1-pre.60');
    config()->set('daemon.backup_destination_keep_since', '0.1.1-pre.70');
    [$workspace, $machine, $base, $r2] = pageDatabase();
    $machine->forceFill(['daemon_version' => '0.1.1-pre.70'])->save();
    $schedule = $machine->backupSchedules()->create(['service' => 'docker:pg1', 'service_name' => 'shop-db', 'backup_destination_id' => $r2->id, 'cron' => '0 3 * * *']);

    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backup-schedules/{$schedule->id}", [
        'destination_id' => $r2->id, 'cron' => '0 3 * * *', 'keep' => 30,
    ])->assertSessionHasNoErrors();

    expect($schedule->fresh()->keep)->toBe(30)
        ->and(ActivityLine::describe(Activity::query()->where('action', 'backups.service_schedule')->sole(), false)['after'])->toBe('0 3 * * * to R2, keeping the last 30');
    $this->actingAs($workspace->owner)->get($base.'/backups')->assertInertia(fn (Assert $page) => $page
        ->where('machines.0.canChooseScheduleKeep', true)
        ->where('machines.0.serviceList.0.schedules.0.keep', 30)
        ->where('machines.0.serviceList.0.schedules.0.prunes', true)
        ->etc());
});

test('only people who manage machines change a database’s schedules, and only on their own machines', function () {
    [$workspace, $machine, $base, $r2] = pageDatabase();
    $schedule = $machine->backupSchedules()->create(['service' => 'docker:pg1', 'service_name' => 'shop-db', 'backup_destination_id' => $r2->id, 'cron' => '@daily']);
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $body = ['service' => 'docker:pg1', 'destination_id' => $r2->id, 'cron' => '@weekly'];

    $this->actingAs($viewer)->post($base."/machines/{$machine->id}/backup-schedules", $body)->assertForbidden();
    $this->actingAs($viewer)->put($base."/machines/{$machine->id}/backup-schedules/{$schedule->id}", $body)->assertForbidden();
    $this->actingAs($viewer)->delete($base."/machines/{$machine->id}/backup-schedules/{$schedule->id}")->assertForbidden();

    [$other, $theirs] = pageDatabase();
    $this->actingAs($other->owner)->put($other->url()."/machines/{$theirs->id}/backup-schedules/{$schedule->id}", $body)->assertNotFound();
    $this->actingAs($other->owner)->delete($other->url()."/machines/{$machine->id}/backup-schedules/{$schedule->id}")->assertNotFound();
    expect($schedule->fresh()->cron)->toBe('@daily');

    $this->actingAs($workspace->owner)->delete($base."/machines/{$machine->id}/backup-schedules/{$schedule->id}")->assertRedirect();
    expect(BackupSchedule::query()->count())->toBe(0)
        ->and(Activity::query()->where('action', 'backups.service_schedule_remove')->sole()->meta)->toMatchArray(['cron' => '@daily', 'destination' => 'R2']);
});
