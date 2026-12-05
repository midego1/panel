<?php

use App\Console\Commands\PanelBackupUpload;
use App\Mcp\Scopes;
use App\Models\Activity;
use App\Models\BackupDestination;
use App\Models\Machine;
use App\Models\McpToken;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use App\Support\Monitors\HostResolver;
use App\Support\Updates\PanelBackupCipher;
use App\Support\Updates\PanelBackups;
use App\Support\Updates\PanelOffsite;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeS3Bucket;
use Tests\Support\SealedBackups;

beforeEach(function () {
    config()->set('serveros.install.docker', true);
    config(['serveros.edition' => 'self-hosted']);
    app()->forgetInstance(Entitlements::class);
    app()->singleton(Entitlements::class, fn () => new SelfHostedEntitlements);
    DB::table('install_identity')->insertOrIgnore(['id' => 1, 'install_id' => 'install-1', 'created_at' => now()]);
    DB::table('install_identity')->where('id', 1)->update(['set_up_at' => now(), 'install_id' => 'install-1']);
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        protected function addresses(string $host): array
        {
            return ['52.95.150.10'];
        }
    });
    Sleep::fake();
});

afterEach(function () {
    PanelBackupUpload::$source = 'php://stdin';
});

function offsiteDestination(Workspace $workspace, string $name = 'Offsite', string $prefix = 'backups'): BackupDestination
{
    $destination = new BackupDestination(['name' => $name, 'type' => 's3', 'settings' => [
        'endpoint' => 'storage.example.com', 'region' => 'auto', 'bucket' => 'panel-test', 'access_key' => 'test-access',
        'secret_key' => 'test-secret', 'path_style' => false, 'prefix' => $prefix,
    ]]);
    $destination->workspace_id = $workspace->id;
    $destination->status = 'ready';
    $destination->save();

    return $destination;
}

/** A confirmed public key, without libsodium: enough for the settings, not to encrypt. */
function offsiteKey(?string $public = null): string
{
    $public ??= base64_encode(str_repeat("\x07", 32));
    PanelBackups::savePendingKey($public);
    PanelBackups::confirmKey($public);

    return $public;
}

function settingsPage(Workspace $workspace): string
{
    return $workspace->url().'/settings/panel-backups';
}

/** @param array<string, mixed> $input */
function saveBackups(Workspace $workspace, array $input, ?User $as = null): TestResponse
{
    return test()->actingAs($as ?? $workspace->owner)->put(settingsPage($workspace), $input + ['frequency' => 'daily', 'time' => '03:17', 'keep' => 14]);
}

test('backups stay on the server until a destination and a recovery key are chosen', function () {
    $workspace = Workspace::factory()->create();

    expect(PanelBackups::offsite())->destination->toBeNull()->missing->toBeFalse()->keep->toBe(14)->public_key->toBeNull();
    $this->artisan('panel:backup-upload', ['--enabled' => true])->assertFailed()->doesntExpectOutputToContain('No destination');

    $this->actingAs($workspace->owner)->get($workspace->url().'/settings/general')
        ->assertInertia(fn (Assert $page) => $page
            ->where('panelBackups.offsite.destinationId', null)
            ->where('panelBackups.offsite.key', null)
            ->where('panelBackups.offsite.pendingKey', null)
            ->where('panelBackups.offsite.staleSince', null)
            ->where('panelBackups.offsite.keep', 14));
});

test('a destination can’t be chosen before a recovery key is confirmed', function () {
    $workspace = Workspace::factory()->create();
    $destination = offsiteDestination($workspace);

    saveBackups($workspace, ['destination_id' => $destination->id, 'offsite_keep' => 30])
        ->assertSessionHasErrors(['destination_id' => 'Make a recovery key first. Backups are encrypted with it before they leave the server.']);

    // A key that was made but not pasted back doesn't count.
    PanelBackups::savePendingKey(base64_encode(str_repeat("\x07", 32)));
    saveBackups($workspace, ['destination_id' => $destination->id])->assertSessionHasErrors('destination_id');

    expect(PanelBackups::offsite()['destination'])->toBeNull();
});

test('choosing a destination sends backups there, keeping its own number, and says so in Activity', function () {
    $workspace = Workspace::factory()->create();
    $destination = offsiteDestination($workspace, 'R2');
    offsiteDestination($workspace, 'Other');
    $public = offsiteKey();

    saveBackups($workspace, ['destination_id' => $destination->id, 'offsite_keep' => 30])->assertSessionHasNoErrors();

    expect(PanelBackups::offsite())->destination->id->toBe($destination->id)->keep->toBe(30)->since->not->toBeNull()
        ->and(PanelBackups::uses($destination))->toBeTrue();
    $this->artisan('panel:backup-schedule')->expectsOutput('17 3 * 14')->assertSuccessful();
    $this->artisan('panel:backup-upload', ['--enabled' => true])->expectsOutput('R2')->assertSuccessful();
    $activity = Activity::query()->where('action', 'panel.backups')->sole();
    expect($activity->meta['to'])->toMatchArray(['offsite' => 'R2', 'offsite_keep' => 30])
        ->and($activity->meta['from'])->toMatchArray(['offsite' => null]);

    $this->actingAs($workspace->owner)->get($workspace->url().'/settings/general')
        ->assertInertia(fn (Assert $page) => $page
            ->where('panelBackups.offsite.destinationId', $destination->id)
            ->where('panelBackups.offsite.keep', 30)
            ->where('panelBackups.offsite.key', PanelBackupCipher::fingerprint($public))
            ->has('panelBackups.offsite.destinations', 2));

    // An older form without the destination fields leaves it as it is.
    saveBackups($workspace, ['time' => '04:00'])->assertSessionHasNoErrors();
    expect(PanelBackups::offsite())->destination->id->toBe($destination->id)->keep->toBe(30);

    // Back to the server only.
    saveBackups($workspace, ['destination_id' => null])->assertSessionHasNoErrors();
    expect(PanelBackups::offsite())->destination->toBeNull()->since->toBeNull();
    $this->artisan('panel:backup-upload', ['--enabled' => true])->assertFailed();
});

test('only this workspace’s S3 destinations can be chosen', function () {
    $workspace = Workspace::factory()->create();
    $elsewhere = offsiteDestination(Workspace::factory()->create());
    $machine = Machine::factory()->for($workspace)->create();
    $onMachine = new BackupDestination(['name' => 'Box', 'type' => 'machine', 'machine_id' => $machine->id]);
    $onMachine->workspace_id = $workspace->id;
    $onMachine->save();
    offsiteKey();

    foreach ([$elsewhere->id, $onMachine->id, 999999, 'r2'] as $id) {
        saveBackups($workspace, ['destination_id' => $id])->assertSessionHasErrors('destination_id');
    }
    foreach ([0, 366] as $keep) {
        saveBackups($workspace, ['offsite_keep' => $keep])->assertSessionHasErrors('offsite_keep');
    }

    expect(PanelBackups::offsite()['destination'])->toBeNull();
});

test('the panel’s destination can’t be removed, and only the install’s admin can point it elsewhere', function () {
    FakeS3Bucket::fake();
    $workspace = Workspace::factory()->create();
    $destination = offsiteDestination($workspace, 'R2');
    offsiteKey();
    PanelBackups::saveOffsite($destination->id, 5);
    $admin = User::factory()->create();
    $workspace->members()->attach($admin, ['role' => 'admin']);
    $form = fn (array $change = []) => $change + ['name' => 'R2', 'endpoint' => 'storage.example.com', 'region' => 'auto', 'bucket' => 'panel-test', 'access_key' => 'test-access', 'prefix' => 'backups'];

    foreach ([$admin, $workspace->owner] as $user) {
        $this->actingAs($user)->delete($workspace->url()."/backup-destinations/{$destination->id}")
            ->assertSessionHasErrors(['destination' => 'ServerOS’s own backups go to this destination. Choose another one for them in Settings › General first.']);
    }
    expect(BackupDestination::query()->whereKey($destination->id)->exists())->toBeTrue();

    $this->actingAs($admin)->put($workspace->url()."/backup-destinations/{$destination->id}", $form(['bucket' => 'somewhere-else']))
        ->assertSessionHasErrors(['probe' => 'ServerOS’s own backups go to this destination, so only the install’s admin can change where it points. You can still rename it.']);
    expect($destination->fresh()->settings['bucket'])->toBe('panel-test');

    $this->actingAs($admin)->put($workspace->url()."/backup-destinations/{$destination->id}", $form(['name' => 'R2 EU']))->assertSessionHasNoErrors();
    $this->actingAs($workspace->owner)->put($workspace->url()."/backup-destinations/{$destination->id}", $form(['name' => 'R2 EU', 'bucket' => 'somewhere-else']))->assertSessionHasNoErrors();
    expect($destination->fresh())->name->toBe('R2 EU')->settings->bucket->toBe('somewhere-else');

    // Once the panel sends elsewhere, it's an ordinary destination again.
    PanelBackups::saveOffsite(null, 5);
    $this->actingAs($admin)->delete($workspace->url()."/backup-destinations/{$destination->id}")->assertSessionHasNoErrors();
    expect(BackupDestination::query()->whereKey($destination->id)->exists())->toBeFalse();
});

test('the panel’s destination can’t be removed over MCP or the API either', function () {
    $workspace = Workspace::factory()->create();
    $destination = offsiteDestination($workspace, 'R2');
    offsiteKey();
    PanelBackups::saveOffsite($destination->id, 5);
    [, $apiKey] = McpToken::issueKey($workspace, $workspace->owner, 'CI', Scopes::ALL, McpToken::API);

    $mcp = mcpCall($workspace, mcpKey($workspace), 'remove_backup_destination', ['destination' => 'R2', 'confirm' => 'R2']);
    expect($mcp['error'])->toBeTrue()
        ->and($mcp['text'])->toContain('ServerOS’s own backups go to this destination. Choose another one for them in Settings › General first.');

    $this->withHeader('Authorization', "Bearer {$apiKey}")->deleteJson("/api/v1/backups/destinations/{$destination->id}", ['confirm' => 'R2'])
        ->assertStatus(422)
        ->assertJsonPath('error.type', 'unprocessable')
        ->assertJsonPath('error.message', 'ServerOS’s own backups go to this destination. Choose another one for them in Settings › General first.');

    expect(BackupDestination::query()->whereKey($destination->id)->exists())->toBeTrue()
        ->and(PanelBackups::offsite()['destination']?->id)->toBe($destination->id)
        ->and(Activity::query()->where('action', 'backup_destination.remove')->exists())->toBeFalse();

    PanelBackups::saveOffsite(null, 5);
    expect(mcpCall($workspace, mcpKey($workspace), 'remove_backup_destination', ['destination' => 'R2', 'confirm' => 'R2'])['error'])->toBeFalse()
        ->and(BackupDestination::query()->whereKey($destination->id)->exists())->toBeFalse();
});

test('a workspace that holds the panel’s destination can’t be deleted until the panel sends elsewhere', function () {
    $workspace = Workspace::factory()->create();
    $destination = offsiteDestination($workspace, 'R2');
    offsiteKey();
    PanelBackups::saveOffsite($destination->id, 5);
    $delete = fn () => $this->actingAs($workspace->owner)->delete($workspace->url().'/settings/workspace', ['confirmation' => $workspace->slug]);

    $delete()->assertSessionHasErrors(['confirmation' => "ServerOS’s own backups go to R2 in {$workspace->name}. Choose another destination for them in Settings › General first."]);
    expect(Workspace::query()->whereKey($workspace->id)->exists())->toBeTrue()
        ->and(PanelBackups::offsite()['destination']?->id)->toBe($destination->id);

    PanelBackups::saveOffsite(null, 5);
    $delete()->assertSessionHasNoErrors();
    expect(Workspace::query()->whereKey($workspace->id)->exists())->toBeFalse();
});

test('the install’s admin can’t delete their account while it would take the panel’s destination with it', function () {
    $workspace = Workspace::factory()->create();
    $destination = offsiteDestination($workspace, 'R2');
    offsiteKey();
    PanelBackups::saveOffsite($destination->id, 5);
    $owner = $workspace->owner;
    $delete = fn () => $this->actingAs($owner)->delete(route('profile.destroy'), ['password' => 'password']);

    $delete()->assertSessionHasErrors(['account' => "ServerOS’s own backups go to R2 in {$workspace->name}. Choose another destination for them in Settings › General first."]);
    expect($owner->fresh())->not->toBeNull()
        ->and(BackupDestination::query()->whereKey($destination->id)->exists())->toBeTrue();

    PanelBackups::saveOffsite(null, 5);
    $delete()->assertSessionHasNoErrors();
    expect($owner->fresh())->toBeNull()
        ->and(Workspace::query()->whereKey($workspace->id)->exists())->toBeFalse();
});

test('a destination removed some other way shows, and nothing is sent', function () {
    $workspace = Workspace::factory()->create();
    $destination = offsiteDestination($workspace);
    offsiteKey();
    PanelBackups::saveOffsite($destination->id, 5);

    // As disconnecting its storage account does.
    $destination->delete();

    expect(PanelBackups::offsite())->destination->toBeNull()->missing->toBeTrue();
    $this->artisan('panel:backup-upload', ['--enabled' => true])->assertFailed();
    expect(PanelBackups::offsite())->failed_at->not->toBeNull()->error->toContain('was removed');
    $this->actingAs($workspace->owner)->get($workspace->url().'/settings/general')
        ->assertInertia(fn (Assert $page) => $page->where('panelBackups.offsite.missing', true)->where('panelBackups.offsite.destinationId', null));

    // Saving the schedule alone doesn't hide it.
    saveBackups($workspace, ['time' => '04:00'])->assertSessionHasNoErrors();
    expect(PanelBackups::offsite()['missing'])->toBeTrue();
});

test('only the install’s admin can make or confirm a recovery key, or choose a destination', function () {
    $workspace = Workspace::factory()->create();
    $admin = User::factory()->create();
    $workspace->members()->attach($admin, ['role' => 'admin']);
    $destination = offsiteDestination($workspace);

    $this->actingAs($admin)->postJson(settingsPage($workspace).'/key')->assertNotFound();
    $this->actingAs($admin)->postJson(settingsPage($workspace).'/key/confirm', ['key' => 'x'])->assertNotFound();
    saveBackups($workspace, ['destination_id' => $destination->id], $admin)->assertNotFound();

    config()->set('serveros.install.docker', false);
    $this->actingAs($workspace->owner)->postJson(settingsPage($workspace).'/key')->assertNotFound();

    expect(PanelBackups::offsite())->public_key->toBeNull()->pending_key->toBeNull()->destination->toBeNull();
});

test('a new recovery key is used only once it’s pasted back, and is never kept', function () {
    $workspace = Workspace::factory()->create();

    $response = $this->actingAs($workspace->owner)->postJson(settingsPage($workspace).'/key')
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private');
    $key = $response->json('key');
    $secret = substr($key, strlen('serveros-backup-key-1-'));
    $pending = PanelBackups::offsite()['pending_key'];

    expect(PanelBackups::offsite()['public_key'])->toBeNull()
        ->and($response->json('fingerprint'))->toBe(PanelBackupCipher::fingerprint($pending));
    $this->actingAs($workspace->owner)->get($workspace->url().'/settings/general')
        ->assertInertia(fn (Assert $page) => $page->where('panelBackups.offsite.key', null)->where('panelBackups.offsite.pendingKey', PanelBackupCipher::fingerprint($pending)));

    $this->actingAs($workspace->owner)->postJson(settingsPage($workspace).'/key/confirm', ['key' => PanelBackupCipher::makeKey()['key']])
        ->assertUnprocessable()->assertJsonValidationErrors(['key' => 'That isn’t the key that was just made. Paste the one shown when you made it.']);
    $this->actingAs($workspace->owner)->postJson(settingsPage($workspace).'/key/confirm', ['key' => 'not a key'])->assertUnprocessable();
    expect(PanelBackups::offsite()['public_key'])->toBeNull();

    $this->actingAs($workspace->owner)->postJson(settingsPage($workspace).'/key/confirm', ['key' => $key."\n"])
        ->assertOk()->assertJsonPath('fingerprint', PanelBackupCipher::fingerprint($pending));
    expect(PanelBackups::offsite())->public_key->toBe($pending)->pending_key->toBeNull()
        ->and(json_encode(DB::table('install_identity')->get()))->not->toContain($secret)
        ->and(json_encode(DB::table('sessions')->get()))->not->toContain($secret)
        ->and(json_encode(Activity::query()->get()))->not->toContain($secret)
        ->and(SealedBackups::open(SealedBackups::lock('the backup', $pending), $key))->toBe('the backup');
    $this->actingAs($workspace->owner)->postJson(settingsPage($workspace).'/key/confirm', ['key' => $key])
        ->assertJsonValidationErrors(['key' => 'There’s no new key to confirm. Make one first.']);

    // A second key, made twice: only the last one made can be confirmed, and
    // backups keep the first key until then.
    $lost = $this->actingAs($workspace->owner)->postJson(settingsPage($workspace).'/key')->json('key');
    $next = $this->actingAs($workspace->owner)->postJson(settingsPage($workspace).'/key')->json('key');
    expect(PanelBackups::offsite()['public_key'])->toBe($pending);
    $this->actingAs($workspace->owner)->postJson(settingsPage($workspace).'/key/confirm', ['key' => $lost])->assertUnprocessable();
    $this->actingAs($workspace->owner)->postJson(settingsPage($workspace).'/key/confirm', ['key' => $next])->assertOk();
    expect(PanelBackups::offsite()['public_key'])->toBe(PanelBackupCipher::publicKeyOf($next));

    $lines = Activity::query()->whereIn('action', ['panel.backup_key_made', 'panel.backup_key'])->orderBy('id')->get()->map(fn ($a) => ActivityLine::sentence($a))->all();
    expect($lines)->toBe([
        "{$workspace->owner->name} made a recovery key for the backups of ServerOS (not used until it’s confirmed)",
        "{$workspace->owner->name} confirmed a recovery key for the backups of ServerOS",
        "{$workspace->owner->name} made a recovery key for the backups of ServerOS (not used until it’s confirmed)",
        "{$workspace->owner->name} made a recovery key for the backups of ServerOS (not used until it’s confirmed)",
        "{$workspace->owner->name} switched to a new recovery key for the backups of ServerOS",
    ]);
});

test('a key is only switched to while it’s still the one pending, and only from JSON', function () {
    $workspace = Workspace::factory()->create();
    $first = base64_encode(str_repeat("\x01", 32));
    $second = base64_encode(str_repeat("\x02", 32));

    // Another key was made after this one was read: it isn't switched to.
    PanelBackups::savePendingKey($first);
    PanelBackups::savePendingKey($second);
    expect(PanelBackups::confirmKey($first))->toBeFalse()
        ->and(PanelBackups::offsite())->public_key->toBeNull()->pending_key->toBe($second)
        ->and(PanelBackups::confirmKey($second))->toBeTrue()
        ->and(PanelBackups::offsite())->public_key->toBe($second)->pending_key->toBeNull()
        ->and(PanelBackups::confirmKey($second))->toBeFalse();

    // A plain form post, whose failed validation would keep the key in the session, isn't taken.
    PanelBackups::savePendingKey($first);
    $this->actingAs($workspace->owner)->post(settingsPage($workspace).'/key/confirm', ['key' => 'serveros-backup-key-1-abc'])
        ->assertNotFound()
        ->assertSessionMissing('_old_input');
    expect(PanelBackups::offsite()['pending_key'])->toBe($first);
});

test('a backup goes up encrypted, in parts once it’s big, and only this install’s oldest are removed once it’s whole', function () {
    $bucket = FakeS3Bucket::fake();
    $made = PanelBackupCipher::makeKey();
    $settings = offsiteDestination(Workspace::factory()->create(), prefix: 'team')->settings;
    $bucket->objects = [
        'team/serveros-panel/install-1/20261101-031700.tar.enc' => 'old',
        'team/serveros-panel/install-1/20261102-031700.tar.enc' => 'old',
        'team/serveros-panel/install-1/notes.txt' => 'not a backup',
        'team/serveros-panel/install-10/20261101-031700.tar.enc' => 'another install',
        'team/acme/game-box/docker-mc/snapshot.tar.gz' => 'a machine backup',
    ];
    $offsite = new PanelOffsite(app(HostResolver::class), 64 * 1024);

    $small = $offsite->send(SealedBackups::stream(SealedBackups::tar('small backup')), $settings, $made['public'], PanelOffsite::folder('install-1'), '20261203-031700');
    expect($small['key'])->toBe('team/serveros-panel/install-1/20261203-031700.tar.enc')
        ->and(SealedBackups::open($bucket->objects[$small['key']], $made['key']))->toBe(SealedBackups::tar('small backup'))
        ->and($bucket->requests)->toBe(['PUT /team/serveros-panel/install-1/20261203-031700.tar.enc'])
        ->and($bucket->objects)->toHaveCount(6);

    expect($offsite->finish($settings, PanelOffsite::folder('install-1'), '20261203-031700', 2))->toBe(1);

    $data = SealedBackups::tar(random_bytes(200 * 1024));
    $big = $offsite->send(SealedBackups::stream($data), $settings, $made['public'], PanelOffsite::folder('install-1'), '20261204-031700');
    expect(SealedBackups::open($bucket->objects[$big['key']], $made['key']))->toBe($data)
        ->and($bucket->requests)->toContain(
            'POST /team/serveros-panel/install-1/20261204-031700.tar.enc?uploads=',
            'PUT /team/serveros-panel/install-1/20261204-031700.tar.enc?partNumber=4&uploadId=upload-0',
            'POST /team/serveros-panel/install-1/20261204-031700.tar.enc?uploadId=upload-0',
        )
        ->and($bucket->requests)->not->toContain('PUT /team/serveros-panel/install-1/20261204-031700.tar.enc?partNumber=5&uploadId=upload-0');
    expect($offsite->finish($settings, PanelOffsite::folder('install-1'), '20261204-031700', 2))->toBe(1)
        ->and(array_keys($bucket->objects))->toEqualCanonicalizing([
            'team/serveros-panel/install-1/20261203-031700.tar.enc',
            'team/serveros-panel/install-1/20261204-031700.tar.enc',
            'team/serveros-panel/install-1/notes.txt',
            'team/serveros-panel/install-10/20261101-031700.tar.enc',
            'team/acme/game-box/docker-mc/snapshot.tar.gz',
        ]);

    // Finishing a backup that isn't there removes nothing.
    expect(fn () => $offsite->finish($settings, PanelOffsite::folder('install-1'), '20261205-031700', 1))
        ->toThrow(RuntimeException::class, '20261205-031700.tar.enc isn’t at the destination, so no older backups were removed.')
        ->and($bucket->objects)->toHaveCount(5);
});

test('a backup that ends early is never sent, so it can’t replace a good one', function () {
    $bucket = FakeS3Bucket::fake();
    $made = PanelBackupCipher::makeKey();
    $settings = offsiteDestination(Workspace::factory()->create())->settings;
    $offsite = new PanelOffsite(app(HostResolver::class), 64 * 1024);
    $whole = SealedBackups::tar(random_bytes(200 * 1024));

    foreach (['cut short' => substr($whole, 0, 100 * 1024 + 7), 'no end blocks' => substr($whole, 0, -1024), 'small' => 'small backup'] as $short) {
        expect(fn () => $offsite->send(SealedBackups::stream($short), $settings, $made['public'], PanelOffsite::folder('install-1'), '20261203-031700'))
            ->toThrow(RuntimeException::class, 'The backup from the server ended early, so it wasn’t sent.');
    }

    expect($bucket->objects)->toBe([])
        ->and($bucket->uploads)->toBe([])
        ->and($bucket->requests)->toContain('DELETE /backups/serveros-panel/install-1/20261203-031700.tar.enc?uploadId=upload-0')
        ->and(collect($bucket->requests)->filter(fn ($r) => $r === 'PUT /backups/serveros-panel/install-1/20261203-031700.tar.enc'))->toBeEmpty();
});

test('a backup that doesn’t get there removes nothing, and a part that fails, however it fails, calls the upload off', function () {
    $bucket = FakeS3Bucket::fake();
    $made = PanelBackupCipher::makeKey();
    $settings = offsiteDestination(Workspace::factory()->create())->settings;
    $offsite = new PanelOffsite(app(HostResolver::class), 64 * 1024);

    $bucket->fail = fn (Request $request) => $request->method() === 'PUT' ? Http::response('<Error><Code>AccessDenied</Code></Error>', 403) : null;
    expect(fn () => $offsite->send(SealedBackups::stream(SealedBackups::tar('x')), $settings, $made['public'], PanelOffsite::folder('install-1'), '20261203-031700'))
        ->toThrow(RuntimeException::class, 'The keys can\'t write to panel-test.');
    expect($bucket->objects)->toBe([])
        ->and(collect($bucket->requests)->filter(fn ($r) => str_starts_with($r, 'PUT'))->count())->toBe(3);

    $bucket->requests = [];
    $bucket->fail = fn (Request $request, array $query) => ($query['partNumber'] ?? null) === '2' ? throw new LogicException('not an HTTP error') : null;
    expect(fn () => $offsite->send(SealedBackups::stream(SealedBackups::tar(random_bytes(200 * 1024))), $settings, $made['public'], PanelOffsite::folder('install-1'), '20261203-031700'))
        ->toThrow(LogicException::class, 'not an HTTP error');
    expect($bucket->requests)->toContain('DELETE /backups/serveros-panel/install-1/20261203-031700.tar.enc?uploadId=upload-0')
        ->and($bucket->uploads)->toBe([]);

    expect(fn () => $offsite->send(SealedBackups::stream(SealedBackups::tar('x')), $settings, $made['public'], PanelOffsite::folder('install-1'), '../etc'))
        ->toThrow(RuntimeException::class, '../etc isn’t a backup’s name.');
});

test('serveros-panel hands the backup over, then finishes or discards it, and the panel records how it went', function () {
    $workspace = Workspace::factory()->create();
    $destination = offsiteDestination($workspace, 'R2');
    $made = PanelBackupCipher::makeKey();
    offsiteKey($made['public']);
    PanelBackups::saveOffsite($destination->id, 1);
    $bucket = FakeS3Bucket::fake();
    $bucket->objects = ['backups/serveros-panel/install-1/20261101-031700.tar.enc' => 'old'];
    $tar = tempnam(sys_get_temp_dir(), 'backup');
    file_put_contents($tar, SealedBackups::tar('database, storage and env'));
    PanelBackupUpload::$source = $tar;

    $this->artisan('panel:backup-upload', ['stamp' => '20261205-031700'])
        ->expectsOutputToContain('Sent to R2, encrypted: backups/serveros-panel/install-1/20261205-031700.tar.enc')
        ->assertSuccessful();
    // Not counted as sent, and nothing removed, until the server says it read the backup whole.
    expect(PanelBackups::offsite()['sent_at'])->toBeNull()
        ->and($bucket->objects)->toHaveCount(2);
    $this->artisan('panel:backup-upload', ['stamp' => '20261205-031700', '--finish' => true])
        ->expectsOutputToContain('Removed 1 older from R2.')->assertSuccessful();
    expect(PanelBackups::offsite())->sent_at->not->toBeNull()->error->toBeNull()
        ->and(array_keys($bucket->objects))->toBe(['backups/serveros-panel/install-1/20261205-031700.tar.enc'])
        ->and(SealedBackups::open($bucket->objects['backups/serveros-panel/install-1/20261205-031700.tar.enc'], $made['key']))->toBe(SealedBackups::tar('database, storage and env'));

    // Reading the next one failed after it was sent: it's removed, and the good one stays.
    $this->travel(1)->minutes();
    $this->artisan('panel:backup-upload', ['stamp' => '20261206-031700'])->assertSuccessful();
    $this->artisan('panel:backup-upload', ['stamp' => '20261206-031700', '--discard' => true])
        ->expectsOutputToContain('Couldn’t send the backup to R2: The backup on the server couldn’t be read whole, so the copy sent was removed.')
        ->assertFailed();
    expect(array_keys($bucket->objects))->toBe(['backups/serveros-panel/install-1/20261205-031700.tar.enc']);
    $offsite = PanelBackups::offsite();
    expect($offsite)->sent_at->not->toBeNull()->failed_at->not->toBeNull()->error->toContain('couldn’t be read whole');
    expect(ActivityLine::sentence(Activity::query()->where('action', 'panel.offsite_failed')->sole()))->toBe('ServerOS couldn’t send a backup of ServerOS to R2');

    // A failure that isn't an HTTP one is recorded too, without another Activity entry.
    $this->travel(1)->minutes();
    $bucket->fail = fn () => throw new LogicException('something else');
    $this->artisan('panel:backup-upload', ['stamp' => '20261207-031700'])
        ->expectsOutputToContain('Couldn’t send the backup to R2: something else')
        ->assertFailed();
    expect(PanelBackups::offsite()['error'])->toBe('something else')
        ->and(Activity::query()->where('action', 'panel.offsite_failed')->count())->toBe(1);

    // After a backup that got there with a warning, the next failure is a first one again.
    $this->travel(1)->minutes();
    PanelBackups::recordSent('The backup got there, but older ones weren’t removed: slow down.');
    $this->travel(1)->minutes();
    $this->artisan('panel:backup-upload', ['stamp' => '20261208-031700'])->assertFailed();
    expect(Activity::query()->where('action', 'panel.offsite_failed')->count())->toBe(2);
    $offsite = PanelBackups::offsite();

    $this->actingAs($workspace->owner)->get($workspace->url().'/settings/general')
        ->assertInertia(fn (Assert $page) => $page
            ->where('panelBackups.offsite.error', 'something else')
            ->where('panelBackups.offsite.sentAt', $offsite['sent_at']?->toIso8601String())
            ->whereNot('panelBackups.offsite.failedAt', null));
    unlink($tar);
});

test('the settings say when nothing has got there for two backups’ time', function () {
    $workspace = Workspace::factory()->create();
    $destination = offsiteDestination($workspace);
    offsiteKey();
    $this->travelTo(now()->startOfDay()->addHours(3));
    PanelBackups::saveOffsite($destination->id, 5);
    $since = PanelBackups::offsite()['since'];

    expect(PanelBackups::staleSince())->toBeNull();
    $this->travel(2)->days();
    $this->travel(7)->hours();
    expect(PanelBackups::staleSince()?->toIso8601String())->toBe($since?->toIso8601String());

    PanelBackups::recordSent();
    expect(PanelBackups::staleSince())->toBeNull();
    $this->travel(3)->days();
    expect(PanelBackups::staleSince())->not->toBeNull();

    // A weekly backup has a week each.
    PanelBackups::save(['frequency' => 'weekly', 'weekday' => 0, 'time' => '03:17', 'keep' => 14]);
    expect(PanelBackups::staleSince())->toBeNull();

    $this->actingAs($workspace->owner)->get($workspace->url().'/settings/general')
        ->assertInertia(fn (Assert $page) => $page->where('panelBackups.offsite.staleSince', null));
});
