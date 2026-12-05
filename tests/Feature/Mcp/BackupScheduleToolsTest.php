<?php

use App\Enums\Plan;
use App\Mcp\Scopes;
use App\Mcp\Tools\BackupTools;
use App\Models\Activity;
use App\Models\BackupDestination;
use App\Models\BackupSchedule;
use App\Models\Machine;
use App\Models\McpToken;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(fn () => config()->set('mcp.groups', [BackupTools::class]));

/** @return array{0: Workspace, 1: Machine, 2: string, 3: BackupDestination} */
function scheduleToolsSetup(): array
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create(['name' => 'Acme']);
    $machine = Machine::factory()->for($workspace)->create(['name' => 'shop-box', 'ip_address' => '203.0.113.30']);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'inventory' => ['services' => [
            ['key' => 'systemd:postgresql.service', 'name' => 'postgresql', 'kind' => 'database', 'details' => ['managed' => 'true', 'backup' => 'pg_dumpall']],
            ['key' => 'docker:web', 'name' => 'shop-web', 'kind' => 'app', 'details' => ['managed' => 'true']],
        ]],
    ])->save();

    $destination = new BackupDestination(['name' => 'R2', 'type' => 's3', 'settings' => [
        'endpoint' => 'acc.r2.cloudflarestorage.com', 'region' => 'auto', 'bucket' => 'worlds',
        'access_key' => 'AKIA1', 'secret_key' => 'shh-secret', 'path_style' => true, 'prefix' => '',
    ]]);
    $destination->workspace_id = $workspace->id;
    $destination->save();

    return [$workspace, $machine, mcpKey($workspace), $destination];
}

test('set_backup_schedule adds a database’s schedule by name and changes it by id', function () {
    [$workspace, $machine, $key, $r2] = scheduleToolsSetup();

    $added = mcpCall($workspace, $key, 'set_backup_schedule', ['machine' => 'shop-box', 'service' => 'PostgreSQL', 'cron' => '30 2 * * *', 'destination' => 'r2']);
    $schedule = BackupSchedule::query()->sole();
    expect($added['data'])->toMatchArray(['changed' => true])
        ->and($added['data']['schedule'])->toMatchArray(['id' => $schedule->id, 'service' => 'systemd:postgresql.service', 'cron' => '30 2 * * *', 'destination' => 'R2', 'keep' => 7, 'path' => "{$workspace->slug}/shop-box/scheduled"])
        ->and($added['data']['note'])->toContain('to R2 at '.$workspace->slug.'/shop-box/scheduled')
        ->and(Activity::query()->where('action', 'backups.service_schedule')->sole()->meta)->toMatchArray(['cron' => '30 2 * * *', 'destination' => 'R2', 'via' => 'mcp']);

    $changed = mcpCall($workspace, $key, 'set_backup_schedule', ['machine' => 'shop-box', 'schedule' => $schedule->id, 'prefix' => 'nightly/pg']);
    expect($changed['data']['schedule'])->toMatchArray(['cron' => '30 2 * * *', 'prefix' => 'nightly/pg', 'path' => 'nightly/pg'])
        ->and(mcpCall($workspace, $key, 'set_backup_schedule', ['machine' => 'shop-box', 'schedule' => $schedule->id, 'prefix' => 'nightly/pg'])['data']['changed'])->toBeFalse()
        ->and(mcpCall($workspace, $key, 'set_backup_schedule', ['machine' => 'shop-box', 'schedule' => $schedule->id, 'prefix' => ''])['data']['schedule']['prefix'])->toBeNull();

    $listed = mcpCall($workspace, $key, 'list_backups', ['machine' => 'shop-box'])['data']['machines'][0];
    expect($listed['databaseSchedules'][0])->toMatchArray(['id' => $schedule->id, 'serviceName' => 'postgresql'])
        ->and($listed['canChooseScheduleKeep'])->toBeFalse();
});

test('set_backup_schedule says what’s missing or wrong, and changes nothing', function () {
    [$workspace, $machine, $key] = scheduleToolsSetup();
    $call = fn (array $args) => mcpCall($workspace, $key, 'set_backup_schedule', ['machine' => 'shop-box', ...$args]);

    expect($call(['service' => 'postgresql'])['text'])->toContain('give the service, cron and destination')
        ->and($call(['service' => 'shop-web', 'cron' => '@daily', 'destination' => 'R2'])['text'])->toContain('Its databases: postgresql (systemd:postgresql.service)')
        ->and($call(['service' => 'postgresql', 'cron' => '*/10 * * * *', 'destination' => 'R2'])['text'])->toContain('at most once an hour')
        ->and($call(['service' => 'postgresql', 'cron' => '@daily', 'destination' => 'Nowhere'])['text'])->toContain('No backup destination “Nowhere”')
        ->and($call(['service' => 'postgresql', 'cron' => '@daily', 'destination' => 'R2', 'keep' => 30])['text'])->toContain('Update its daemon to choose a different number for a schedule. Nothing was changed.')
        ->and($call(['schedule' => 999, 'cron' => '@daily'])['text'])->toContain('shop-box has no backup schedule #999')
        ->and(BackupSchedule::query()->count())->toBe(0);
});

test('remove_backup_schedule stops one schedule and leaves the rest', function () {
    [$workspace, $machine, $key, $r2] = scheduleToolsSetup();
    $nightly = $machine->backupSchedules()->create(['service' => 'systemd:postgresql.service', 'service_name' => 'postgresql', 'backup_destination_id' => $r2->id, 'cron' => '@daily']);
    $machine->backupSchedules()->create(['service' => 'systemd:postgresql.service', 'service_name' => 'postgresql', 'backup_destination_id' => $r2->id, 'cron' => '@weekly', 'prefix' => 'weekly']);

    $removed = mcpCall($workspace, $key, 'remove_backup_schedule', ['machine' => 'shop-box', 'schedule' => $nightly->id]);
    expect($removed['data']['removed'])->toMatchArray(['id' => $nightly->id, 'cron' => '@daily', 'destination' => 'R2'])
        ->and(BackupSchedule::query()->pluck('cron')->all())->toBe(['@weekly'])
        ->and(Activity::query()->where('action', 'backups.service_schedule_remove')->sole()->meta)->toMatchArray(['via' => 'mcp']);

    $tools = collect(mcpRequest($workspace, $key, 'tools/list')->json('result.tools'))->keyBy('name');
    expect($tools['remove_backup_schedule']['annotations'])->toMatchArray(['readOnlyHint' => false, 'destructiveHint' => true])
        ->and($tools['set_backup_schedule']['annotations'])->toMatchArray(['readOnlyHint' => false, 'idempotentHint' => true]);
});

test('the API adds, changes and removes a database’s schedules, and a viewer can’t', function () {
    [$workspace, $machine, , $r2] = scheduleToolsSetup();
    [, $apiKey] = McpToken::issueKey($workspace, $workspace->owner, 'CI', Scopes::ALL, McpToken::API);

    $id = $this->withToken($apiKey)->postJson("/api/v1/machines/{$machine->id}/backup-schedules", [
        'service' => 'systemd:postgresql.service', 'cron' => '0 1 * * *', 'destination' => (string) $r2->id,
    ])->assertOk()->assertJsonPath('data.schedule.cron', '0 1 * * *')->json('data.schedule.id');

    $this->withToken($apiKey)->patchJson("/api/v1/machines/{$machine->id}/backup-schedules/{$id}", ['cron' => '0 5 * * *'])
        ->assertOk()->assertJsonPath('data.schedule.cron', '0 5 * * *')->assertJsonPath('data.changed', true);

    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    [, $viewerKey] = McpToken::issueKey($workspace, $viewer, 'viewer', Scopes::ALL, McpToken::API);
    $this->withToken($viewerKey)->patchJson("/api/v1/machines/{$machine->id}/backup-schedules/{$id}", ['cron' => '0 6 * * *'])->assertForbidden();
    $this->withToken($viewerKey)->deleteJson("/api/v1/machines/{$machine->id}/backup-schedules/{$id}")->assertForbidden();
    $this->withToken($viewerKey)->postJson("/api/v1/machines/{$machine->id}/backup-schedules", [
        'service' => 'postgresql', 'cron' => '0 1 * * *', 'destination' => 'R2',
    ])->assertForbidden();
    expect(BackupSchedule::query()->sole()->cron)->toBe('0 5 * * *');

    $this->withToken($apiKey)->deleteJson("/api/v1/machines/{$machine->id}/backup-schedules/{$id}")->assertOk();
    expect(BackupSchedule::query()->count())->toBe(0);
});

test('set_backup_schedule puts keep back to the machine’s number, and never reaches another workspace', function () {
    config()->set('daemon.backup_keep_since', '0.1.1-pre.60');
    config()->set('daemon.backup_destination_keep_since', '0.1.1-pre.70');
    [$workspace, $machine, $key, $r2] = scheduleToolsSetup();
    $machine->forceFill(['daemon_version' => '0.1.1-pre.70'])->save();
    $schedule = $machine->backupSchedules()->create(['service' => 'systemd:postgresql.service', 'service_name' => 'postgresql', 'backup_destination_id' => $r2->id, 'cron' => '@daily', 'keep' => 30]);

    $cleared = mcpCall($workspace, $key, 'set_backup_schedule', ['machine' => 'shop-box', 'schedule' => $schedule->id, 'keep' => null]);
    expect($cleared['data']['schedule'])->toMatchArray(['keep' => 7, 'keepChosen' => null, 'prunes' => true])
        ->and($schedule->fresh()->keep)->toBeNull();

    [$other, $theirs, $theirKey, $theirBucket] = scheduleToolsSetup();
    $theirSchedule = $theirs->backupSchedules()->create(['service' => 'systemd:postgresql.service', 'service_name' => 'postgresql', 'backup_destination_id' => $theirBucket->id, 'cron' => '@daily']);
    expect(mcpCall($workspace, $key, 'set_backup_schedule', ['machine' => 'shop-box', 'schedule' => $theirSchedule->id, 'cron' => '@weekly'])['text'])->toContain("shop-box has no backup schedule #{$theirSchedule->id}")
        ->and(mcpCall($workspace, $key, 'remove_backup_schedule', ['machine' => 'shop-box', 'schedule' => $theirSchedule->id])['text'])->toContain('has no backup schedule')
        ->and(mcpCall($workspace, $key, 'set_backup_schedule', ['machine' => 'shop-box', 'schedule' => $schedule->id, 'destination' => (string) $theirBucket->id])['text'])->toContain('No backup destination')
        ->and($theirSchedule->fresh()->cron)->toBe('@daily')
        ->and($schedule->fresh()->backup_destination_id)->toBe($r2->id);
});
