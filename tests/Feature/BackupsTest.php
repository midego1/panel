<?php

use App\Actions\Machines\MoveMachines;
use App\Mcp\Scopes;
use App\Models\Activity;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\McpToken;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\Backups\BackupRunner;
use App\Support\Backups\S3Probe;
use App\Support\DaemonJobQueue;
use App\Support\Monitors\HostResolver;
use Illuminate\Http\Client\Request as GatewayRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/** @return array{0: Workspace, 1: Machine, 2: string} */
function backupWorkspace(?object $storage = null): array
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake([
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
        '*' => $storage ?? Http::response('', 200),
    ]);
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        protected function addresses(string $host): array
        {
            return [str_contains($host, 'internal') ? '10.0.0.5' : '52.95.150.10'];
        }
    });

    $workspace = Workspace::factory()->create();
    $machine = onlineMachine($workspace, 'game-box', [
        ['key' => 'docker:mc', 'name' => 'serveros-mc-mc-1', 'kind' => 'game_server', 'ports' => [25565], 'details' => ['managed' => 'true']],
        ['key' => 'systemd:nginx.service', 'name' => 'nginx', 'kind' => 'web_server', 'ports' => [80], 'details' => []],
    ]);

    return [$workspace, $machine, $workspace->url()];
}

/**
 * @param  list<array<string, mixed>>  $services
 */
function onlineMachine(Workspace $workspace, string $name, array $services = []): Machine
{
    $machine = Machine::factory()->for($workspace)->create(['name' => $name, 'ip_address' => '203.0.113.'.random_int(2, 250)]);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'inventory' => ['services' => $services],
    ])->save();

    return $machine;
}

function s3Destination(Workspace $workspace): BackupDestination
{
    $destination = new BackupDestination(['name' => 'R2', 'type' => 's3', 'settings' => [
        'endpoint' => 'acc.r2.cloudflarestorage.com', 'region' => 'auto', 'bucket' => 'worlds',
        'access_key' => 'AKIA1', 'secret_key' => 'shh-secret', 'path_style' => true, 'prefix' => 'serveros',
    ]]);
    $destination->workspace_id = $workspace->id;
    $destination->save();

    return $destination;
}

/** @return list<array<string, mixed>> */
function commandsSent(): array
{
    return collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (GatewayRequest $r) => str_ends_with($r->url(), '/commands'))
        ->map(fn (GatewayRequest $r) => json_decode($r->body(), true))
        ->values()
        ->all();
}

function ingestJob(Machine $machine, DaemonJob $job, array $payload): void
{
    test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', [
        'envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $job->id, ...$payload]]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
}

test('an S3 bucket is checked with a test upload, and its keys are kept encrypted', function () {
    [$workspace, , $base] = backupWorkspace();

    $this->actingAs($workspace->owner)->post($base.'/backup-destinations', [
        'type' => 's3', 'name' => 'Worlds', 'endpoint' => 'https://s3.eu-west-2.amazonaws.com/',
        'region' => 'eu-west-2', 'bucket' => 'my-worlds', 'access_key' => 'AKIA1', 'secret_key' => 'shh-secret',
        'path_style' => false, 'prefix' => '/serveros/',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $destination = BackupDestination::query()->sole();
    expect($destination->settings['endpoint'])->toBe('s3.eu-west-2.amazonaws.com')
        ->and($destination->settings['prefix'])->toBe('serveros')
        ->and($destination->status)->toBe('ready')
        ->and($destination->getRawOriginal('settings'))->not->toContain('shh-secret');

    Http::assertSent(fn (GatewayRequest $r) => $r->method() === 'PUT'
        && $r->url() === 'https://my-worlds.s3.eu-west-2.amazonaws.com/serveros/.serveros-check'
        && str_starts_with($r->header('Authorization')[0], 'AWS4-HMAC-SHA256 Credential=AKIA1/'));
});

test('an S3 endpoint that points into a private network is refused before anything is sent, except on self-hosted', function () {
    [$workspace, , $base] = backupWorkspace();
    $add = fn () => $this->actingAs($workspace->owner)->post($base.'/backup-destinations', [
        'type' => 's3', 'name' => 'LAN', 'endpoint' => 'minio.internal.example:9000', 'region' => 'us-east-1',
        'bucket' => 'worlds', 'access_key' => 'AKIA1', 'secret_key' => 'shh', 'path_style' => true,
    ]);

    $add()->assertSessionHasErrors(['probe' => "Couldn't reach minio.internal.example:9000, or it points into a private network."]);
    Http::assertNotSent(fn (GatewayRequest $r) => $r->method() === 'PUT');

    config()->set('serveros.edition', 'self-hosted');
    $add()->assertSessionHasNoErrors();
    Http::assertSent(fn (GatewayRequest $r) => $r->method() === 'PUT' && $r->url() === 'https://minio.internal.example:9000/worlds/.serveros-check');
    expect(BackupDestination::query()->count())->toBe(1);
});

test('the S3 check connects to the address it vetted and does not follow redirects', function () {
    [$workspace, , $base] = backupWorkspace(Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/']));
    $options = null;
    Http::globalMiddleware(function (callable $handler) use (&$options) {
        return function ($request, array $o) use ($handler, &$options) {
            if ($request->getMethod() === 'PUT') {
                $options = $o;
            }

            return $handler($request, $o);
        };
    });

    $this->actingAs($workspace->owner)->post($base.'/backup-destinations', [
        'type' => 's3', 'name' => 'Worlds', 'endpoint' => 's3.eu-west-2.amazonaws.com', 'region' => 'eu-west-2',
        'bucket' => 'my-worlds', 'access_key' => 'AKIA1', 'secret_key' => 'shh',
    ])->assertSessionHasErrors(['probe' => 'The storage answered HTTP 302.']);

    expect($options['allow_redirects'] ?? null)->toBeFalse()
        ->and($options['curl'][CURLOPT_RESOLVE] ?? null)->toBe(['my-worlds.s3.eu-west-2.amazonaws.com:443:52.95.150.10']);
    expect(BackupDestination::query()->count())->toBe(0);
});

test('a bucket that turns the keys down is not added, and says why', function () {
    [$workspace, , $base] = backupWorkspace(Http::response('<Error><Code>SignatureDoesNotMatch</Code></Error>', 403));

    $this->actingAs($workspace->owner)->post($base.'/backup-destinations', [
        'type' => 's3', 'name' => 'Worlds', 'endpoint' => 's3.eu-west-2.amazonaws.com', 'region' => 'eu-west-2',
        'bucket' => 'my-worlds', 'access_key' => 'AKIA1', 'secret_key' => 'wrong',
    ])->assertSessionHasErrors(['probe' => 'Those keys were turned down. Check the access key and secret.']);

    expect(BackupDestination::query()->count())->toBe(0);
});

test('setting a receiver up again makes a new key pair, and is recorded', function () {
    [$workspace, , $base] = backupWorkspace();
    $receiver = onlineMachine($workspace, 'vault');
    $this->actingAs($workspace->owner)->post($base.'/backup-destinations', ['type' => 'machine', 'name' => 'Vault', 'machine_id' => $receiver->id])->assertSessionHasNoErrors();
    $destination = BackupDestination::query()->sole();
    $before = $destination->public_key;

    $this->actingAs($workspace->owner)->post($base."/backup-destinations/{$destination->id}/retry")->assertSessionHasNoErrors();

    expect($destination->fresh()->public_key)->not->toBe($before)
        ->and(DaemonJob::query()->where('kind', 'backup_receiver')->count())->toBe(2)
        ->and(Activity::query()->orderBy('id')->pluck('action')->all())->toBe(['backup_destination.add', 'backup_destination.retry']);
});

test('another machine is set up as a receiver and becomes ready with its host key', function () {
    [$workspace, , $base] = backupWorkspace();
    $receiver = onlineMachine($workspace, 'vault');

    $this->actingAs($workspace->owner)->post($base.'/backup-destinations', [
        'type' => 'machine', 'name' => 'Vault', 'machine_id' => $receiver->id,
    ])->assertSessionHasNoErrors();

    $destination = BackupDestination::query()->sole();
    expect($destination->status)->toBe('setting_up')
        ->and($destination->public_key)->toStartWith('ssh-ed25519 ')
        ->and($destination->private_key)->toContain('OPENSSH PRIVATE KEY');

    $job = DaemonJob::query()->where('kind', 'backup_receiver')->sole();
    expect($job->machine_id)->toBe($receiver->id)
        ->and($job->command['job']['public_key'])->toBe($destination->public_key);

    ingestJob($receiver, $job, ['state' => 'succeeded', 'result' => ['user' => 'serveros-backups', 'host_key' => 'ssh-ed25519 AAAAhost']]);

    expect($destination->fresh()->status)->toBe('ready')
        ->and($destination->fresh()->host_key)->toBe('ssh-ed25519 AAAAhost')
        ->and($destination->fresh()->forDaemon())->toMatchArray([
            'type' => 'sftp', 'host' => $receiver->ip_address, 'user' => 'serveros-backups', 'host_key' => 'ssh-ed25519 AAAAhost',
        ]);
});

test('a receiver is always told every key its destinations use, so a removed one stops working there', function () {
    [$workspace, , $base] = backupWorkspace();
    $receiver = onlineMachine($workspace, 'vault');
    foreach (['Vault', 'Vault 2'] as $name) {
        $this->actingAs($workspace->owner)->post($base.'/backup-destinations', ['type' => 'machine', 'name' => $name, 'machine_id' => $receiver->id])->assertSessionHasNoErrors();
    }
    [$first, $second] = BackupDestination::query()->orderBy('id')->get()->all();

    $sent = DaemonJob::query()->where('kind', 'backup_receiver')->orderBy('created_at')->orderBy('id')->get()->pluck('command.job')->all();
    expect($sent[1])->toMatchArray(['public_key' => $second->public_key, 'public_keys' => [$first->public_key, $second->public_key]]);

    $this->actingAs($workspace->owner)->delete($base."/backup-destinations/{$first->id}")->assertSessionHasNoErrors();

    $last = DaemonJob::query()->where('kind', 'backup_receiver')->orderByDesc('created_at')->orderByDesc('id')->first();
    expect($last->command['job'])->toMatchArray(['public_key' => '', 'public_keys' => [$second->public_key]]);

    $this->actingAs($workspace->owner)->delete($base."/backup-destinations/{$second->id}")->assertSessionHasNoErrors();
    expect(DaemonJob::query()->where('kind', 'backup_receiver')->orderByDesc('created_at')->orderByDesc('id')->first()->command['job']['public_keys'])->toBe([]);
});

test('a receiver that moves workspace takes its destination, and machines left behind lose it and its key', function () {
    [$workspace, , $base] = backupWorkspace();
    $receiver = onlineMachine($workspace, 'vault');
    $mover = onlineMachine($workspace, 'web');
    $stayer = onlineMachine($workspace, 'db');
    $this->actingAs($workspace->owner)->post($base.'/backup-destinations', ['type' => 'machine', 'name' => 'Vault', 'machine_id' => $receiver->id])->assertSessionHasNoErrors();
    $destination = BackupDestination::query()->sole();
    $oldKey = $destination->public_key;
    $mover->forceFill(['backup_destination_id' => $destination->id, 'backup_schedule' => 'daily'])->save();
    $stayer->forceFill(['backup_destination_id' => $destination->id, 'backup_schedule' => 'daily'])->save();
    $to = Workspace::factory()->create(['owner_id' => $workspace->owner_id]);

    $notes = app(MoveMachines::class)->move(collect([$receiver->fresh(), $mover->fresh()]), $to, $workspace->owner);

    expect($destination->fresh()->workspace_id)->toBe($to->id)
        ->and(BackupDestination::query()->count())->toBe(1)
        ->and($mover->fresh()->backup_destination_id)->toBe($destination->id)
        ->and($stayer->fresh()->backup_destination_id)->toBeNull()
        ->and($notes)->toContain("db: its backups went to vault, which moved, so they're off until you pick a destination.")
        ->and($destination->fresh()->public_key)->not->toBe($oldKey);
    $last = DaemonJob::query()->where('kind', 'backup_receiver')->orderByDesc('created_at')->orderByDesc('id')->first();
    expect($last->command['job']['public_keys'])->toBe([$destination->fresh()->public_key]);
});

test('a machine that moves away from a receiver leaves it with a new key', function () {
    [$workspace, , $base] = backupWorkspace();
    $receiver = onlineMachine($workspace, 'vault');
    $mover = onlineMachine($workspace, 'web');
    $this->actingAs($workspace->owner)->post($base.'/backup-destinations', ['type' => 'machine', 'name' => 'Vault', 'machine_id' => $receiver->id])->assertSessionHasNoErrors();
    $destination = BackupDestination::query()->sole();
    $oldKey = $destination->public_key;
    $mover->forceFill(['backup_destination_id' => $destination->id])->save();
    $to = Workspace::factory()->create(['owner_id' => $workspace->owner_id]);

    app(MoveMachines::class)->move(collect([$mover->fresh()]), $to, $workspace->owner);

    expect($destination->fresh()->workspace_id)->toBe($workspace->id)
        ->and($mover->fresh()->backup_destination_id)->toBeNull()
        ->and($destination->fresh()->public_key)->not->toBe($oldKey)
        ->and(DaemonJob::query()->where('kind', 'backup_receiver')->orderByDesc('created_at')->orderByDesc('id')->first()->command['job']['public_keys'])->toBe([$destination->fresh()->public_key]);
});

test('a machine picks a destination and schedule, but never itself', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);

    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => null, 'schedule' => 'daily'])
        ->assertSessionHasErrors('schedule');

    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'daily'])
        ->assertSessionHasNoErrors();
    expect($machine->fresh()->backup_destination_id)->toBe($destination->id)
        ->and($machine->fresh()->backup_schedule)->toBe('daily');

    $self = new BackupDestination(['name' => 'Itself', 'type' => 'machine', 'machine_id' => $machine->id]);
    $self->workspace_id = $workspace->id;
    $self->save();
    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $self->id, 'schedule' => 'daily'])
        ->assertSessionHasErrors('destination_id');

    $other = s3Destination(Workspace::factory()->create());
    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $other->id, 'schedule' => 'daily'])
        ->assertSessionHasErrors('destination_id');
});

test('backing up sends each managed service with the destination, and results land in history', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $machine->forceFill(['backup_destination_id' => s3Destination($workspace)->id])->save();

    $this->actingAs($workspace->owner)->postJson($base."/machines/{$machine->id}/backups/run")
        ->assertAccepted()
        ->assertJson(['started' => 1]);

    $sent = commandsSent();
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['command']['job'])->toMatchArray([
            'type' => 'backup_to', 'service' => 'docker:mc', 'reason' => 'manual',
            'prefix' => "serveros/{$workspace->slug}/game-box",
        ])
        ->and($sent[0]['command']['job']['destination'])->toMatchArray(['type' => 's3', 'bucket' => 'worlds', 'secret_key' => 'shh-secret']);

    $backup = Backup::query()->sole();
    $job = DaemonJob::query()->findOrFail($backup->daemon_job_id);
    ingestJob($machine, $job, ['state' => 'succeeded', 'result' => ['bytes' => 123456, 'location' => 's3://worlds/serveros/x/1']]);

    expect($backup->fresh())->state->toBe('succeeded')->bytes->toBe(123456)->location->toBe('s3://worlds/serveros/x/1')
        ->and($machine->fresh()->last_backup_at)->not->toBeNull();

    $this->actingAs($workspace->owner)->get($base.'/backups')
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/Backups')
            ->where('machines.0.services', 1)
            ->where('destinations.0.where', 's3://worlds/serveros')
            ->missing('destinations.0.settings.secretKey')
            ->where('history.0.state', 'succeeded')
            ->etc());
});

test('a container with nothing outside it is skipped, not failed', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $machine->forceFill(['backup_destination_id' => s3Destination($workspace)->id, 'last_backup_at' => null])->save();
    $this->actingAs($workspace->owner)->postJson($base."/machines/{$machine->id}/backups/run")->assertAccepted();

    $backup = Backup::query()->sole();
    ingestJob($machine, DaemonJob::query()->findOrFail($backup->daemon_job_id), [
        'state' => 'failed', 'error' => ['phase' => 'backup', 'message' => 'serveros-mc-mc-1 keeps no data outside its container'],
    ]);

    expect($backup->fresh()->state)->toBe('skipped')
        ->and($machine->fresh()->last_backup_at)->toBeNull();
});

test('services the daemon says have nothing to copy aren’t backed up', function () {
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $workspace = Workspace::factory()->create();
    $machine = onlineMachine($workspace, 'box', [
        ['key' => 'systemd:docker.service', 'name' => 'docker', 'kind' => 'other', 'details' => ['managed' => 'true', 'backup' => 'none']],
        ['key' => 'systemd:postgresql.service', 'name' => 'postgresql', 'kind' => 'database', 'details' => ['managed' => 'true', 'backup' => 'pg_dumpall']],
        ['key' => 'docker:old', 'name' => 'old', 'kind' => 'app', 'details' => ['managed' => 'true']],
    ]);

    expect(array_column($machine->backupableServices(), 'key'))->toBe(['systemd:postgresql.service', 'docker:old']);

    $only = onlineMachine($workspace, 'proxy-box', [
        ['key' => 'systemd:caddy.service', 'name' => 'caddy', 'kind' => 'proxy', 'details' => ['managed' => 'true', 'backup' => 'none']],
    ]);
    $only->forceFill(['backup_destination_id' => s3Destination($workspace)->id])->save();
    expect(app(BackupRunner::class)->unavailable($only))->toBe('Nothing ServerOS manages on it has data to back up. Deploy or adopt an app or database first.');
});

test('a service with no data the daemon can copy is skipped, not failed', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $machine->forceFill(['backup_destination_id' => s3Destination($workspace)->id])->save();
    $this->actingAs($workspace->owner)->postJson($base."/machines/{$machine->id}/backups/run")->assertAccepted();

    $backup = Backup::query()->sole();
    ingestJob($machine, DaemonJob::query()->findOrFail($backup->daemon_job_id), [
        'state' => 'failed', 'error' => ['phase' => 'backup', 'message' => 'ServerOS does not know how to snapshot docker'],
    ]);

    expect($backup->fresh())->state->toBe('skipped')->error->toBeNull()
        ->and(Activity::query()->where('action', 'backup.failed')->exists())->toBeFalse();
});

test('backing up needs a destination and something managed', function () {
    [$workspace, $machine, $base] = backupWorkspace();

    $this->actingAs($workspace->owner)->postJson($base."/machines/{$machine->id}/backups/run")
        ->assertConflict()->assertJson(['error' => 'Choose where its backups go first.']);

    $bare = onlineMachine($workspace, 'empty');
    $bare->forceFill(['backup_destination_id' => s3Destination($workspace)->id])->save();
    $this->actingAs($workspace->owner)->postJson($base."/machines/{$bare->id}/backups/run")
        ->assertConflict()->assertJson(['error' => 'Nothing on it is managed by ServerOS yet. Deploy or adopt a service first.']);

    $this->actingAs(User::factory()->create())->postJson($base."/machines/{$machine->id}/backups/run")->assertForbidden();
});

test('scheduled backups run when due and not again until the next one', function () {
    [$workspace, $machine] = backupWorkspace();
    $machine->forceFill(['backup_destination_id' => s3Destination($workspace)->id, 'backup_schedule' => 'daily'])->save();
    $off = onlineMachine($workspace, 'off', [['key' => 'docker:x', 'name' => 'x', 'kind' => 'app', 'ports' => [], 'details' => ['managed' => 'true']]]);

    $this->artisan('backups:run-due')->assertSuccessful();
    $this->artisan('backups:run-due')->assertSuccessful();

    expect(Backup::query()->where('machine_id', $machine->id)->where('trigger', 'scheduled')->count())->toBe(1)
        ->and(Backup::query()->where('machine_id', $off->id)->count())->toBe(0);

    $this->travel(24)->hours();
    $machine->forceFill(['last_seen_at' => now()])->save();
    $this->artisan('backups:run-due')->assertSuccessful();
    expect(Backup::query()->where('machine_id', $machine->id)->count())->toBe(2);
});

test('removing a destination turns off the schedules that used it', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill(['backup_destination_id' => $destination->id, 'backup_schedule' => 'daily'])->save();

    $this->actingAs($workspace->owner)->delete($base."/backup-destinations/{$destination->id}")->assertRedirect();

    expect($machine->fresh())->backup_destination_id->toBeNull()->backup_schedule->toBe('off');
});

test('S3 requests are signed the AWS way', function () {
    $headers = app(S3Probe::class)->sign(
        ['region' => 'us-east-1', 'access_key' => 'AKIAIOSFODNN7EXAMPLE', 'secret_key' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY'],
        'examplebucket.s3.amazonaws.com',
        '/test%24file.text',
        '',
        '20130524T000000Z',
    );

    expect($headers['x-amz-content-sha256'])->toBe('e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855')
        ->and($headers['Authorization'])->toStartWith('AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request, SignedHeaders=host;x-amz-content-sha256;x-amz-date, Signature=');
});

function finishedBackup(Machine $machine, string $snapshot, array $extra = []): Backup
{
    $backup = $machine->backups()->create(['service' => 'docker:mc', 'service_name' => 'serveros-mc-mc-1', 'trigger' => 'manual', 'state' => 'succeeded']);
    $backup->forceFill(['snapshot' => $snapshot, 'finished_at' => now(), ...$extra])->save();

    return $backup;
}

test('a backup keeps the snapshot the daemon took, so it can be restored', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $machine->forceFill(['backup_destination_id' => s3Destination($workspace)->id])->save();
    $this->actingAs($workspace->owner)->postJson($base."/machines/{$machine->id}/backups/run")->assertAccepted();

    $backup = Backup::query()->sole();
    ingestJob($machine, DaemonJob::query()->findOrFail($backup->daemon_job_id), ['state' => 'succeeded', 'result' => ['snapshot' => '1760000000-manual', 'bytes' => 10, 'location' => 's3://worlds/x']]);

    expect($backup->fresh()->snapshot)->toBe('1760000000-manual');
    $this->actingAs($workspace->owner)->get($base.'/backups')
        ->assertInertia(fn (Assert $page) => $page->where('history.0.cannotRestore', null)->where('history.0.restore', null)->etc());
});

test('restoring needs the service name typed, then sends the snapshot to the machine', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $backup = finishedBackup($machine, '1760000000-manual');

    $this->actingAs($workspace->owner)->postJson($base."/backups/{$backup->id}/restore", ['confirm' => 'nope'])
        ->assertUnprocessable()->assertJsonPath('errors.confirm.0', 'Type the service’s name to confirm.');
    expect(commandsSent())->toBe([]);

    $this->actingAs($workspace->owner)->postJson($base."/backups/{$backup->id}/restore", ['confirm' => 'serveros-mc-mc-1'])
        ->assertAccepted();

    expect(commandsSent()[0]['command']['job'])->toBe(['type' => 'restore', 'service' => 'docker:mc', 'snapshot' => '1760000000-manual'])
        ->and($backup->fresh()->restore_state)->toBe('queued')
        ->and(Activity::query()->where('action', 'backup.restore')->sole()->subject)->toBe('serveros-mc-mc-1');

    $this->actingAs($workspace->owner)->postJson($base."/backups/{$backup->id}/restore", ['confirm' => 'serveros-mc-mc-1'])
        ->assertStatus(409)->assertJsonPath('error', 'serveros-mc-mc-1 is being restored now. Wait for it to finish.');
});

test('a container recreated since its backup is restored under its new key', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $backup = finishedBackup($machine, 'snap');
    $backup->forceFill(['service' => 'docker:gone'])->save();

    $this->actingAs($workspace->owner)->postJson($base."/backups/{$backup->id}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertAccepted();

    expect(commandsSent()[0]['command']['job'])->toMatchArray(['service' => 'docker:mc', 'snapshot' => 'snap']);
});

test('a finished restore adds the snapshot taken before it, which undoes it', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $backup = finishedBackup($machine, '1760000000-manual');
    $this->actingAs($workspace->owner)->postJson($base."/backups/{$backup->id}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertAccepted();
    $job = DaemonJob::query()->findOrFail($backup->fresh()->restore_job_id);

    ingestJob($machine, $job, ['state' => 'running']);
    ingestJob($machine, $job, ['state' => 'succeeded', 'result' => ['restored' => '1760000000-manual', 'pre_restore_snapshot' => '1760009999-prerestore']]);
    ingestJob($machine, $job, ['state' => 'succeeded', 'result' => ['restored' => '1760000000-manual', 'pre_restore_snapshot' => '1760009999-prerestore']]);

    $undo = Backup::query()->where('trigger', 'pre-restore')->sole();
    expect($backup->fresh())->restore_state->toBe('succeeded')->restored_at->not->toBeNull()
        ->and($undo)->snapshot->toBe('1760009999-prerestore')->state->toBe('succeeded')->service->toBe('docker:mc');

    $this->actingAs($workspace->owner)->postJson($base."/backups/{$undo->id}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertAccepted();
    expect(commandsSent()[1]['command']['job']['snapshot'])->toBe('1760009999-prerestore');
});

test('only the backups still kept on the machine can be restored', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $old = finishedBackup($machine, 'old');
    foreach (range(1, 7) as $i) {
        finishedBackup($machine, "new-{$i}");
    }

    $this->actingAs($workspace->owner)->postJson($base."/backups/{$old->id}/restore", ['confirm' => 'serveros-mc-mc-1'])
        ->assertStatus(409)->assertJsonPath('error', fn (string $e) => str_contains($e, 'no longer kept on game-box'));

    $failed = $machine->backups()->create(['service' => 'docker:mc', 'service_name' => 'serveros-mc-mc-1', 'trigger' => 'manual', 'state' => 'failed']);
    $this->actingAs($workspace->owner)->postJson($base."/backups/{$failed->id}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertStatus(409);
});

test('a machine keeps 7 backups of each service while its daemon can’t be told otherwise', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill(['backup_destination_id' => $destination->id, 'daemon_version' => '0.1.1-pre.53'])->save();

    expect($machine->fresh()->backup_keep)->toBe(7);
    $this->actingAs($workspace->owner)->get($base.'/backups')
        ->assertInertia(fn (Assert $page) => $page->where('machines.0.keep', 7)->where('machines.0.canChooseKeep', false)->etc());

    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'daily', 'keep' => 14])
        ->assertSessionHasErrors(['keep' => 'game-box keeps the last 7 backups of each service. Update its daemon to choose a different number.']);
    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'daily', 'keep' => 7])
        ->assertSessionHasNoErrors();
    expect($machine->fresh()->backup_keep)->toBe(7);

    $this->actingAs($workspace->owner)->postJson($base."/machines/{$machine->id}/backups/run")->assertAccepted();
    expect(commandsSent()[0]['command']['job'])->not->toHaveKey('keep');

    // A number saved while the daemon could take it isn't the one in force now.
    $machine->forceFill(['backup_keep' => 14])->save();
    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'daily', 'keep' => 7])
        ->assertSessionHasNoErrors();
    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'daily', 'keep' => 14])
        ->assertSessionHasErrors('keep');
    expect($machine->fresh()->backup_keep)->toBe(14);
});

test('the oldest backup a machine keeps can’t be restored on a daemon whose pre-restore snapshot would remove it', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $kept = array_map(fn (int $i) => finishedBackup($machine, "snap-{$i}"), range(1, 7));

    $this->actingAs($workspace->owner)->get($base.'/backups/history')
        ->assertInertia(fn (Assert $page) => $page
            ->where('history.5.cannotRestore', null)
            ->where('history.6.cannotRestore', fn (string $why) => str_contains($why, 'oldest backup game-box keeps'))
            ->etc());

    $this->actingAs($workspace->owner)->postJson($base."/backups/{$kept[0]->id}/restore", ['confirm' => 'serveros-mc-mc-1'])
        ->assertStatus(409)->assertJsonPath('error', 'It’s the oldest backup game-box keeps of this service, and the snapshot taken just before a restore would remove it first. Restore a newer one.');
    expect(commandsSent())->toBe([]);

    $this->actingAs($workspace->owner)->postJson($base."/backups/{$kept[1]->id}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertAccepted();
    expect(commandsSent()[0]['command']['job'])->toMatchArray(['type' => 'restore', 'snapshot' => 'snap-2'])
        ->and(commandsSent()[0]['command']['job'])->not->toHaveKey('keep');

});

test('History reloaded after the number kept changes says which backups can still be restored', function () {
    config()->set('daemon.backup_keep_since', '0.1.1-pre.60');
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill(['backup_destination_id' => $destination->id, 'daemon_version' => '0.1.1-pre.60'])->save();
    array_map(fn (int $i) => finishedBackup($machine, "snap-{$i}"), range(1, 5));

    $version = (string) $this->actingAs($workspace->owner)->get($base.'/backups')->viewData('page')['version'];
    $reload = function () use ($workspace, $base, $version) {
        return $this->actingAs($workspace->owner)
            ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Inertia-Partial-Component' => 'workspace/Backups', 'X-Inertia-Partial-Data' => 'machines,destinations,summary,history'])
            ->get($base.'/backups')
            ->assertOk();
    };
    expect(collect($reload()->json('props.history'))->pluck('cannotRestore')->filter()->all())->toBe([]);

    $this->flushHeaders()->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'daily', 'keep' => 3])
        ->assertSessionHasNoErrors();
    expect(collect($reload()->json('props.history'))->map(fn (array $b) => $b['cannotRestore'] === null)->all())->toBe([true, true, true, false, false]);
});

test('only people who manage machines change how many backups are kept', function () {
    config()->set('daemon.backup_keep_since', '0.1.1-pre.60');
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill(['backup_destination_id' => $destination->id, 'daemon_version' => '0.1.1-pre.60'])->save();
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);

    $this->actingAs($viewer)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'off', 'keep' => 30])
        ->assertForbidden();
    expect($machine->fresh()->backup_keep)->toBe(7);
});

test('a daemon that can keeps the number chosen, which decides what can still be restored', function () {
    config()->set('daemon.backup_keep_since', '0.1.1-pre.60');
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill(['backup_destination_id' => $destination->id, 'daemon_version' => '0.1.1-pre.60'])->save();

    foreach ([0, 1, 91, 'all'] as $wrong) {
        $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'daily', 'keep' => $wrong])
            ->assertSessionHasErrors('keep');
    }
    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'daily', 'keep' => 3])
        ->assertSessionHasNoErrors();
    $activity = Activity::query()->where('action', 'backups.schedule')->latest('id')->first();
    expect($machine->fresh()->backup_keep)->toBe(3)
        ->and($activity->meta)->toMatchArray(['schedule' => 'daily', 'keep' => 3, 'keptBefore' => 7])
        ->and(ActivityLine::describe($activity, false)['after'])->toBe('to daily to R2, keeping the last 3');

    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'weekly'])
        ->assertSessionHasNoErrors();
    expect($machine->fresh()->only(['backup_schedule', 'backup_keep']))->toBe(['backup_schedule' => 'weekly', 'backup_keep' => 3])
        ->and(Activity::query()->where('action', 'backups.schedule')->latest('id')->first()->meta)->not->toHaveKey('keep');

    $this->actingAs($workspace->owner)->postJson($base."/machines/{$machine->id}/backups/run")->assertAccepted();
    expect(commandsSent()[0]['command']['job'])->toMatchArray(['type' => 'backup_to', 'service' => 'docker:mc', 'keep' => 3]);

    Backup::query()->delete();
    $old = finishedBackup($machine, 'old');
    $kept = array_map(fn (int $i) => finishedBackup($machine, "new-{$i}"), range(1, 3));

    $this->actingAs($workspace->owner)->postJson($base."/backups/{$old->id}/restore", ['confirm' => 'serveros-mc-mc-1'])
        ->assertStatus(409)->assertJsonPath('error', fn (string $e) => str_contains($e, 'which keeps the last 3 per service'));
    $this->actingAs($workspace->owner)->postJson($base."/backups/{$kept[0]->id}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertAccepted();
    expect(collect(commandsSent())->last()['command']['job'])->toMatchArray(['type' => 'restore', 'snapshot' => 'new-1', 'keep' => 3]);

    $this->actingAs($workspace->owner)->get($base.'/backups')
        ->assertInertia(fn (Assert $page) => $page->where('machines.0.keep', 3)->where('machines.0.canChooseKeep', true)->etc());
});

test('a restore the machine can’t find says why, in the activity too', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $backup = finishedBackup($machine, 'gone');
    $this->actingAs($workspace->owner)->postJson($base."/backups/{$backup->id}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertAccepted();

    ingestJob($machine, DaemonJob::query()->findOrFail($backup->fresh()->restore_job_id), [
        'state' => 'failed', 'error' => ['phase' => 'restore', 'message' => 'snapshot gone not found'],
    ]);

    expect($backup->fresh())->restore_state->toBe('failed')->restore_error->toContain('no longer kept on game-box')
        ->and(Activity::query()->where('action', 'backup.restore_failed')->exists())->toBeTrue();
});

test('only people who manage machines can restore, and only in their workspace', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $backup = finishedBackup($machine, 'snap');
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $other = Workspace::factory()->create();

    $this->actingAs($viewer)->postJson($base."/backups/{$backup->id}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertForbidden();
    $this->actingAs($other->owner)->postJson($other->url()."/backups/{$backup->id}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertNotFound();
    expect(commandsSent())->toBe([]);
});

test('AI apps restore with the name typed back, and see what can be restored', function () {
    [$workspace, $machine] = backupWorkspace();
    $backup = finishedBackup($machine, 'snap');
    $key = mcpKey($workspace);

    $listed = mcpCall($workspace, $key, 'list_backups');
    expect($listed['data']['backups'][0])->toMatchArray(['canRestore' => true, 'cannotRestore' => null]);

    expect(mcpCall($workspace, $key, 'restore_backup', ['backup' => $backup->id])['text'])->toContain('pass confirm set to “serveros-mc-mc-1”');
    expect(commandsSent())->toBe([]);

    $result = mcpCall($workspace, $key, 'restore_backup', ['backup' => $backup->id, 'confirm' => 'serveros-mc-mc-1']);
    expect($result['error'])->toBeFalse()
        ->and(commandsSent()[0]['command']['job']['type'])->toBe('restore');
});

test('the Backups page sums up coverage, the last day and what each destination holds', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill(['backup_destination_id' => $destination->id, 'backup_schedule' => 'daily', 'inventory' => ['services' => [
        ['key' => 'docker:mc', 'name' => 'serveros-mc-mc-1', 'kind' => 'game_server', 'details' => ['managed' => 'true', 'compose_project' => 'serveros-mc']],
    ]]])->save();
    $idle = onlineMachine($workspace, 'spare-box');
    $old = finishedBackup($machine, 'snap-1', ['backup_destination_id' => $destination->id, 'bytes' => 1_000_000, 'restore_state' => 'succeeded', 'restored_at' => now()->subDay()]);
    $old->forceFill(['created_at' => now()->subDays(2)])->save();
    $failed = $machine->backups()->create(['service' => 'docker:mc', 'service_name' => 'serveros-mc-mc-1', 'trigger' => 'scheduled', 'state' => 'failed', 'backup_destination_id' => $destination->id]);
    $failed->forceFill(['error' => 'The bucket said no.', 'created_at' => now()->subHour()])->save();

    $this->actingAs($workspace->owner)->get($base.'/backups')->assertInertia(fn (Assert $page) => $page
        ->component('workspace/Backups')
        ->where('summary.machines', 2)
        ->where('summary.covered', 1)
        ->where('summary.services', 1)
        ->where('summary.stored', 1_000_000)
        ->where('summary.restores', 1)
        ->where('summary.succeededRate', 50)
        ->where('summary.day.failed', 1)
        ->where('summary.day.done', 0)
        ->where('summary.day.shown.0.service', 'mc')
        ->where('summary.day.shown.0.state', 'failed')
        ->where('destinations.0.stored', 1_000_000)
        ->where('destinations.0.machines', 1)
        ->where('machines.0.name', 'game-box')
        ->where('machines.0.lastRun.state', 'failed')
        ->where('machines.0.lastRun.error', 'The bucket said no.')
        ->where('machines.0.serviceList.0.key', 'docker:mc')
        ->where('machines.0.serviceList.0.name', 'mc')
        ->where('machines.0.serviceList.0.last.id', $failed->id)
        ->where('machines.0.serviceList.0.last.serviceName', 'serveros-mc-mc-1')
        ->where('machines.1.name', 'spare-box')
        ->where('machines.1.lastRun', null)
        ->where('history.0.serviceLabel', 'mc')
        ->etc());

    expect($idle->fresh()->backup_destination_id)->toBeNull();
});

/** @return array{0: Workspace, 1: Machine, 2: string} a machine whose daemon checks its backups */
function checkingWorkspace(): array
{
    config()->set('daemon.backup_keep_since', '0.1.1-pre.60');
    config()->set('daemon.backup_verify_since', '0.1.1-pre.70');
    [$workspace, $machine, $base] = backupWorkspace();
    $machine->forceFill(['backup_destination_id' => s3Destination($workspace)->id, 'daemon_version' => '0.1.1-pre.70'])->save();

    return [$workspace, $machine, $base];
}

/** @param  array<string, mixed>  $result */
function backUpWith(Workspace $workspace, Machine $machine, array $result): Backup
{
    test()->actingAs($workspace->owner)->postJson($workspace->url()."/machines/{$machine->id}/backups/run")->assertAccepted();
    $backup = Backup::query()->latest('id')->firstOrFail();
    ingestJob($machine, DaemonJob::query()->findOrFail($backup->daemon_job_id), ['state' => 'succeeded', 'result' => $result]);

    return $backup->refresh();
}

/** @return array<string, bool> whether each backup can be restored, by snapshot */
function restorableBySnapshot(): array
{
    $backups = Backup::query()->with('machine')->orderBy('id')->get();
    $cannot = app(BackupRunner::class)->cannotRestoreAll($backups);

    return $backups->mapWithKeys(fn (Backup $b) => [(string) $b->snapshot => $cannot[$b->id] === null])->all();
}

test('a backup’s check, how long it took and the last good backup kept are shown in History, the API and to AI apps', function () {
    [$workspace, $machine, $base] = checkingWorkspace();
    $good = finishedBackup($machine, '1000-manual');

    $backup = backUpWith($workspace, $machine, [
        'snapshot' => '2000-manual', 'bytes' => 10, 'location' => 's3://worlds/x',
        'verify' => ['outcome' => 'failed', 'method' => 'gzip -t', 'message' => 'files.tar.gz failed gzip -t: gzip exited 1'],
        'duration_ms' => 65000, 'snapshots_on_machine' => ['1000-manual', '2000-manual'],
        'kept_last_good' => '1000-manual', 'kept_last_good_at_destination' => '1000-manual',
    ]);

    expect($backup)->state->toBe('succeeded')->verify_outcome->toBe('failed')->duration_ms->toBe(65000)
        ->kept_last_good->toBe('1000-manual')->kept_last_good_at_destination->toBe('1000-manual')->on_machine->toBeTrue()
        ->and($good->fresh()->on_machine)->toBeTrue();

    $check = ['outcome' => 'failed', 'method' => 'gzip -t', 'message' => 'files.tar.gz failed gzip -t: gzip exited 1'];
    $this->actingAs($workspace->owner)->get($base.'/backups/history')
        ->assertInertia(fn (Assert $page) => $page
            ->where('history.0.check', $check)
            ->where('history.0.durationMs', 65000)
            ->where('history.0.keptLastGood', ['onMachine' => true, 'atDestination' => true])
            ->where('history.1.check', null)
            ->where('history.1.durationMs', null)
            ->where('history.1.keptLastGood', null)
            ->etc());

    $key = mcpKey($workspace);
    expect(mcpCall($workspace, $key, 'list_backups')['data']['backups'][0])->toMatchArray([
        'check' => $check, 'durationMs' => 65000, 'keptLastGood' => ['onMachine' => true, 'atDestination' => true],
    ]);
    [, $apiKey] = McpToken::issueKey($workspace, $workspace->owner, 'CI', Scopes::ALL, McpToken::API);
    $this->withToken($apiKey)->getJson('/api/v1/backups')->assertOk()
        ->assertJsonPath('data.backups.0.check.outcome', 'failed')
        ->assertJsonPath('data.backups.0.durationMs', 65000);
});

test('what a checking daemon says is ignored until the version setting names it', function () {
    [$workspace, $machine] = checkingWorkspace();
    config()->set('daemon.backup_verify_since', null);
    finishedBackup($machine, '1000-manual');

    $backup = backUpWith($workspace, $machine, [
        'snapshot' => '2000-manual', 'verify' => ['outcome' => 'passed', 'method' => 'gzip -t', 'message' => 'ok'],
        'duration_ms' => 10, 'snapshots_on_machine' => ['2000-manual'], 'kept_last_good' => '1000-manual',
    ]);

    expect($backup)->verify_outcome->toBeNull()->duration_ms->toBeNull()->kept_last_good->toBeNull()->on_machine->toBeNull()
        ->and(restorableBySnapshot())->toBe(['1000-manual' => true, '2000-manual' => true]);
});

test('a checking daemon counts only once it can also be told how many to keep', function () {
    [, $machine] = checkingWorkspace();
    expect(DaemonJobQueue::canVerifyBackups($machine))->toBeTrue();

    foreach ([null, '0.1.1-pre.80'] as $keepSince) {
        config()->set('daemon.backup_keep_since', $keepSince);
        expect(DaemonJobQueue::canVerifyBackups($machine))->toBeFalse();
    }
});

test('what a checking daemon sends in the wrong shape is dropped', function () {
    [$workspace, $machine] = checkingWorkspace();

    $unknown = backUpWith($workspace, $machine, [
        'snapshot' => '1000-manual', 'verify' => ['outcome' => 'great', 'method' => 'gzip -t', 'message' => 'ok'],
        'duration_ms' => '65000', 'kept_last_good' => '', 'kept_last_good_at_destination' => ['900-manual'], 'snapshots_on_machine' => 'all',
    ]);
    $empty = backUpWith($workspace, $machine, [
        'snapshot' => '2000-manual', 'verify' => ['outcome' => 'passed', 'method' => '', 'message' => ''], 'duration_ms' => -1, 'snapshots_on_machine' => [7, null],
    ]);

    expect($unknown)->state->toBe('succeeded')->verify_outcome->toBeNull()->verify_method->toBeNull()->verify_message->toBeNull()
        ->duration_ms->toBeNull()->kept_last_good->toBeNull()->kept_last_good_at_destination->toBeNull()
        ->and($unknown->fresh()->on_machine)->toBeNull()
        ->and($empty)->verify_outcome->toBe('passed')->verify_method->toBeNull()->verify_message->toBeNull()->duration_ms->toBeNull()->on_machine->toBeNull();
});

test('the machine’s Backups tab gets each backup’s check', function () {
    [$workspace, $machine, $base] = checkingWorkspace();
    $check = ['outcome' => 'not_checked', 'method' => 'none', 'message' => 'there’s no check for this kind of backup'];
    finishedBackup($machine, '1000-manual');
    backUpWith($workspace, $machine, ['snapshot' => '2000-manual', 'verify' => $check]);

    $this->actingAs($workspace->owner)->get($base."/machines/{$machine->id}/backups")
        ->assertInertia(fn (Assert $page) => $page
            ->where('overview.backups.0.check', $check)
            ->where('overview.backups.1.check', null)
            ->etc());
});

test('a backup that fails sends no list, so what was listed stays as it was', function () {
    [$workspace, $machine, $base] = checkingWorkspace();
    finishedBackup($machine, '1000-manual');
    backUpWith($workspace, $machine, ['snapshot' => '2000-manual', 'snapshots_on_machine' => ['2000-manual']]);

    $this->actingAs($workspace->owner)->postJson($base."/machines/{$machine->id}/backups/run")->assertAccepted();
    $failed = Backup::query()->latest('id')->firstOrFail();
    ingestJob($machine, DaemonJob::query()->findOrFail($failed->daemon_job_id), ['state' => 'failed', 'error' => ['phase' => 'upload', 'message' => 'the bucket said 503']]);

    expect($failed->fresh())->state->toBe('failed')->on_machine->toBeNull()
        ->and(Backup::query()->orderBy('id')->pluck('on_machine')->all())->toBe([false, true, null]);
});

/** Restores the backup and has the machine fail it with $message. */
function failRestore(Workspace $workspace, Machine $machine, Backup $backup, string $message): Backup
{
    test()->actingAs($workspace->owner)->postJson($workspace->url()."/backups/{$backup->id}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertAccepted();
    ingestJob($machine, DaemonJob::query()->findOrFail($backup->fresh()->restore_job_id), ['state' => 'failed', 'error' => ['phase' => 'restore', 'message' => $message]]);

    return $backup->refresh();
}

test('a backup the machine can’t find when restoring it is marked gone', function () {
    [$workspace, $machine] = checkingWorkspace();
    finishedBackup($machine, '1000-manual');
    $stale = finishedBackup($machine, '2000-manual');
    backUpWith($workspace, $machine, ['snapshot' => '3000-manual', 'snapshots_on_machine' => ['1000-manual', '2000-manual', '3000-manual']]);

    expect(failRestore($workspace, $machine, $stale, 'psql: command not found'))->restore_state->toBe('failed')->on_machine->toBeTrue();
    expect(failRestore($workspace, $machine, $stale, 'snapshot 2000-manual not found'))->on_machine->toBeFalse()
        ->restore_error->toContain('no longer kept on game-box')
        ->and(restorableBySnapshot())->toBe(['1000-manual' => true, '2000-manual' => false, '3000-manual' => true]);
});

test('a snapshot found gone keeps its place in the count, so no older one moves up', function () {
    [$workspace, $machine] = checkingWorkspace();
    $rows = array_map(fn (string $at) => finishedBackup($machine, "{$at}-predeploy", ['trigger' => 'pre-deploy']), ['1000', '2000', '3000', '4000']);

    failRestore($workspace, $machine, $rows[2], 'snapshot 3000-predeploy not found');

    expect(restorableBySnapshot())->toBe(['1000-predeploy' => false, '2000-predeploy' => true, '3000-predeploy' => false, '4000-predeploy' => true]);
});

test('an older daemon that can’t find a snapshot marks nothing', function () {
    [$workspace, $machine] = checkingWorkspace();
    config()->set('daemon.backup_verify_since', null);
    finishedBackup($machine, '1000-manual');

    expect(failRestore($workspace, $machine, Backup::query()->sole(), 'snapshot 1000-manual not found'))->on_machine->toBeNull();
});

test('what the machine lists decides what can be restored, whatever number it keeps', function () {
    [$workspace, $machine, $base] = checkingWorkspace();
    $machine->forceFill(['backup_keep' => 2])->save();
    $pruned = finishedBackup($machine, '1000-manual');
    finishedBackup($machine, '2000-manual');
    finishedBackup($machine, '3000-manual');

    // One beyond the number: the machine kept the last good one.
    backUpWith($workspace, $machine, ['snapshot' => '4000-manual', 'snapshots_on_machine' => ['2000-manual', '3000-manual', '4000-manual']]);

    $listed = ['1000-manual' => false, '2000-manual' => true, '3000-manual' => true, '4000-manual' => true];
    expect(restorableBySnapshot())->toBe($listed);

    // Keeping more brings nothing back.
    $machine->forceFill(['backup_keep' => 30])->save();
    expect(restorableBySnapshot())->toBe($listed);
    $this->actingAs($workspace->owner)->postJson($base."/backups/{$pruned->id}/restore", ['confirm' => 'serveros-mc-mc-1'])
        ->assertStatus(409)->assertJsonPath('error', 'game-box no longer has it. Restoring from the destination isn’t supported yet.');
});

test('a list says nothing about a snapshot taken after it', function () {
    [$workspace, $machine] = checkingWorkspace();
    finishedBackup($machine, '9000-prerestore', ['trigger' => 'pre-restore']);

    backUpWith($workspace, $machine, ['snapshot' => '4000-manual', 'snapshots_on_machine' => ['4000-manual']]);

    expect(Backup::query()->where('snapshot', '9000-prerestore')->sole()->on_machine)->toBeNull();
});

test('a restore’s list marks what’s left, under a recreated container’s earlier key too', function () {
    [$workspace, $machine, $base] = checkingWorkspace();
    $pruned = finishedBackup($machine, '1000-manual');
    $restoring = finishedBackup($machine, '2000-manual');
    Backup::query()->whereKey([$pruned->id, $restoring->id])->update(['service' => 'docker:gone']);
    $other = finishedBackup($machine, '1500-manual', ['service' => 'docker:db', 'service_name' => 'db']);

    $this->actingAs($workspace->owner)->postJson($base."/backups/{$restoring->id}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertAccepted();
    ingestJob($machine, DaemonJob::query()->findOrFail($restoring->fresh()->restore_job_id), ['state' => 'succeeded', 'result' => [
        'restored' => '2000-manual', 'pre_restore_snapshot' => '3000-prerestore', 'snapshots_on_machine' => ['2000-manual', '3000-prerestore'],
    ]]);

    expect($pruned->fresh()->on_machine)->toBeFalse()
        ->and($restoring->fresh()->on_machine)->toBeTrue()
        ->and(Backup::query()->where('trigger', 'pre-restore')->sole()->on_machine)->toBeTrue()
        ->and($other->fresh()->on_machine)->toBeNull();
});

test('a daemon that stops listing is counted by the number again, and what was gone stays gone', function () {
    [$workspace, $machine] = checkingWorkspace();
    $machine->forceFill(['backup_keep' => 2])->save();
    foreach (['1000', '2000', '3000'] as $at) {
        finishedBackup($machine, "{$at}-manual");
    }
    backUpWith($workspace, $machine, ['snapshot' => '4000-manual', 'snapshots_on_machine' => ['2000-manual', '3000-manual', '4000-manual']]);

    // Back on an older daemon: today's count, the oldest of it held back.
    $machine->forceFill(['daemon_version' => '0.1.1-pre.50'])->save();
    expect(restorableBySnapshot())->toBe(['1000-manual' => false, '2000-manual' => true, '3000-manual' => true, '4000-manual' => true]);

    backUpWith($workspace, $machine, ['snapshot' => '5000-manual']);
    expect(Backup::query()->orderBy('id')->pluck('on_machine')->all())->toBe([false, null, null, null, null]);

    // Updated again, before its next list: the number decides.
    $machine->forceFill(['daemon_version' => '0.1.1-pre.70'])->save();
    expect(restorableBySnapshot())->toBe(['1000-manual' => false, '2000-manual' => false, '3000-manual' => false, '4000-manual' => true, '5000-manual' => true]);
});

test('a deploy’s snapshot the machine listed still goes when later deploys push it out', function () {
    [$workspace, $machine] = checkingWorkspace();
    $first = finishedBackup($machine, '1000-predeploy', ['trigger' => 'pre-deploy']);
    $removed = finishedBackup($machine, '500-predeploy', ['trigger' => 'pre-deploy']);
    backUpWith($workspace, $machine, ['snapshot' => '2000-manual', 'snapshots_on_machine' => ['1000-predeploy', '2000-manual']]);

    expect($removed->fresh()->on_machine)->toBeFalse()
        ->and(BackupRunner::keptOnMachine($machine->id, 'docker:mc', true))->toBe([$first->id]);

    foreach (['3000', '4000', '5000'] as $at) {
        finishedBackup($machine, "{$at}-predeploy", ['trigger' => 'pre-deploy']);
    }

    expect(restorableBySnapshot()['1000-predeploy'])->toBeFalse();
});
