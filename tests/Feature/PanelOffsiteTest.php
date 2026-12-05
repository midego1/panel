<?php

use App\Console\Commands\PanelBackupDecrypt;
use App\Console\Commands\PanelBackupUpload;
use App\Models\Activity;
use App\Models\BackupDestination;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\Backups\S3Bucket;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use App\Support\Monitors\HostResolver;
use App\Support\Updates\PanelBackupCipher;
use App\Support\Updates\PanelBackups;
use App\Support\Updates\PanelOffsite;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;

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
    PanelBackupDecrypt::$source = 'php://stdin';
    PanelBackupDecrypt::$target = 'php://stdout';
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

/** A public key, without libsodium: enough for the settings, not to encrypt. */
function offsitePublicKey(): string
{
    return base64_encode(str_repeat("\x07", 32));
}

/**
 * An S3 bucket in memory: put, multipart, list, delete. Set 'fail' to a
 * callable that answers some requests itself.
 *
 * @return ArrayObject<string, mixed> objects, uploads and the requests seen
 */
function fakeBucket(): ArrayObject
{
    $state = new ArrayObject(['objects' => [], 'uploads' => [], 'requests' => [], 'fail' => null]);
    Http::fake(function (Request $request) use ($state) {
        $fail = $state['fail'];
        $url = parse_url($request->url());
        parse_str($url['query'] ?? '', $query);
        $key = ltrim(rawurldecode($url['path'] ?? '/'), '/');
        $state['requests'] = [...$state['requests'], $request->method().' '.$url['path'].(isset($url['query']) ? '?'.$url['query'] : '')];
        if ($fail !== null && ($response = $fail($request, $query)) !== null) {
            return $response;
        }
        $objects = $state['objects'];
        $uploads = $state['uploads'];

        $response = match (true) {
            $request->method() === 'POST' && array_key_exists('uploads', $query) => (function () use (&$uploads) {
                $id = 'upload-'.count($uploads);
                $uploads[$id] = [];

                return Http::response("<InitiateMultipartUploadResult><UploadId>{$id}</UploadId></InitiateMultipartUploadResult>");
            })(),
            $request->method() === 'PUT' && isset($query['partNumber']) => (function () use (&$uploads, $query, $request) {
                $uploads[$query['uploadId']][(int) $query['partNumber']] = $request->body();

                return Http::response('', 200, ['ETag' => '"etag-'.$query['partNumber'].'"']);
            })(),
            $request->method() === 'POST' && isset($query['uploadId']) => (function () use (&$uploads, &$objects, $query, $key) {
                ksort($uploads[$query['uploadId']]);
                $objects[$key] = implode('', $uploads[$query['uploadId']]);
                unset($uploads[$query['uploadId']]);

                return Http::response('<CompleteMultipartUploadResult></CompleteMultipartUploadResult>');
            })(),
            $request->method() === 'PUT' => (function () use (&$objects, $key, $request) {
                $objects[$key] = $request->body();

                return Http::response('');
            })(),
            $request->method() === 'GET' => Http::response('<ListBucketResult><IsTruncated>false</IsTruncated>'.implode('', array_map(
                fn (string $k) => '<Contents><Key>'.htmlspecialchars($k, ENT_XML1).'</Key></Contents>',
                array_values(array_filter(array_keys($objects), fn (string $k) => str_starts_with($k, (string) $query['prefix']))),
            )).'</ListBucketResult>'),
            $request->method() === 'DELETE' && isset($query['uploadId']) => (function () use (&$uploads, $query) {
                unset($uploads[$query['uploadId']]);

                return Http::response('', 204);
            })(),
            $request->method() === 'DELETE' => (function () use (&$objects, $key) {
                unset($objects[$key]);

                return Http::response('', 204);
            })(),
        };
        $state['objects'] = $objects;
        $state['uploads'] = $uploads;

        return $response;
    });

    return $state;
}

/** @param resource|string $in */
function openBackup(mixed $in, string $key): string
{
    if (is_string($in)) {
        $stream = fopen('php://memory', 'w+b');
        fwrite($stream, $in);
        rewind($stream);
        $in = $stream;
    }
    $out = '';
    PanelBackupCipher::decrypt($in, function (string $piece) use (&$out) {
        $out .= $piece;
    }, $key);

    return $out;
}

/** @return resource */
function memoryStream(string $data)
{
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, $data);
    rewind($stream);

    return $stream;
}

test('backups stay on the server until a destination and a recovery key are chosen', function () {
    $workspace = Workspace::factory()->create();

    expect(PanelBackups::offsite())->destination->toBeNull()->keep->toBe(14)->public_key->toBeNull();
    $this->artisan('panel:backup-upload', ['--enabled' => true])->assertFailed()->doesntExpectOutputToContain('No destination');

    $this->actingAs($workspace->owner)->get($workspace->url().'/settings/general')
        ->assertInertia(fn (Assert $page) => $page
            ->where('panelBackups.offsite.destinationId', null)
            ->where('panelBackups.offsite.key', null)
            ->where('panelBackups.offsite.keep', 14));
});

test('a destination can’t be chosen before there’s a recovery key', function () {
    $workspace = Workspace::factory()->create();
    $destination = offsiteDestination($workspace);

    $this->actingAs($workspace->owner)
        ->put($workspace->url().'/settings/panel-backups', ['frequency' => 'daily', 'time' => '03:17', 'keep' => 14, 'destination_id' => $destination->id, 'offsite_keep' => 30])
        ->assertSessionHasErrors(['destination_id' => 'Make a recovery key first. Backups are encrypted with it before they leave the server.']);

    expect(PanelBackups::offsite()['destination'])->toBeNull();
});

test('choosing a destination sends backups there, keeping its own number, and says so in Activity', function () {
    $workspace = Workspace::factory()->create();
    $destination = offsiteDestination($workspace, 'R2');
    offsiteDestination($workspace, 'Other');
    PanelBackups::savePublicKey(offsitePublicKey());

    $this->actingAs($workspace->owner)
        ->put($workspace->url().'/settings/panel-backups', ['frequency' => 'daily', 'time' => '03:17', 'keep' => 14, 'destination_id' => $destination->id, 'offsite_keep' => 30])
        ->assertSessionHasNoErrors();

    expect(PanelBackups::offsite())->destination->id->toBe($destination->id)->keep->toBe(30);
    // The schedule the server reads is the same as before.
    $this->artisan('panel:backup-schedule')->expectsOutput('17 3 * 14')->assertSuccessful();
    $this->artisan('panel:backup-upload', ['--enabled' => true])->expectsOutput('R2')->assertSuccessful();
    $activity = Activity::query()->where('action', 'panel.backups')->sole();
    expect($activity->meta['to'])->toMatchArray(['offsite' => 'R2', 'offsite_keep' => 30])
        ->and($activity->meta['from'])->toMatchArray(['offsite' => null]);

    $this->actingAs($workspace->owner)->get($workspace->url().'/settings/general')
        ->assertInertia(fn (Assert $page) => $page
            ->where('panelBackups.offsite.destinationId', $destination->id)
            ->where('panelBackups.offsite.keep', 30)
            ->where('panelBackups.offsite.key', PanelBackupCipher::fingerprint(offsitePublicKey()))
            ->has('panelBackups.offsite.destinations', 2));

    // An older form without the destination fields leaves it as it is.
    $this->actingAs($workspace->owner)
        ->put($workspace->url().'/settings/panel-backups', ['frequency' => 'daily', 'time' => '04:00', 'keep' => 14])
        ->assertSessionHasNoErrors();
    expect(PanelBackups::offsite())->destination->id->toBe($destination->id)->keep->toBe(30);

    // Back to the server only.
    $this->actingAs($workspace->owner)
        ->put($workspace->url().'/settings/panel-backups', ['frequency' => 'daily', 'time' => '04:00', 'keep' => 14, 'destination_id' => null])
        ->assertSessionHasNoErrors();
    expect(PanelBackups::offsite()['destination'])->toBeNull();
    $this->artisan('panel:backup-upload', ['--enabled' => true])->assertFailed();
});

test('only this workspace’s S3 destinations can be chosen', function () {
    $workspace = Workspace::factory()->create();
    $elsewhere = offsiteDestination(Workspace::factory()->create());
    $machine = Machine::factory()->for($workspace)->create();
    $onMachine = new BackupDestination(['name' => 'Box', 'type' => 'machine', 'machine_id' => $machine->id]);
    $onMachine->workspace_id = $workspace->id;
    $onMachine->save();
    PanelBackups::savePublicKey(offsitePublicKey());

    foreach ([$elsewhere->id, $onMachine->id, 999999, 'r2'] as $id) {
        $this->actingAs($workspace->owner)
            ->put($workspace->url().'/settings/panel-backups', ['frequency' => 'daily', 'time' => '03:17', 'keep' => 14, 'destination_id' => $id])
            ->assertSessionHasErrors('destination_id');
    }
    foreach ([0, 366] as $keep) {
        $this->actingAs($workspace->owner)
            ->put($workspace->url().'/settings/panel-backups', ['frequency' => 'daily', 'time' => '03:17', 'keep' => 14, 'offsite_keep' => $keep])
            ->assertSessionHasErrors('offsite_keep');
    }

    expect(PanelBackups::offsite()['destination'])->toBeNull();
});

test('removing the destination stops sending there', function () {
    $workspace = Workspace::factory()->create();
    $destination = offsiteDestination($workspace);
    PanelBackups::savePublicKey(offsitePublicKey());
    PanelBackups::saveOffsite($destination->id, 5);

    $this->actingAs($workspace->owner)->delete($workspace->url()."/backup-destinations/{$destination->id}")->assertRedirect();

    expect(PanelBackups::offsite()['destination'])->toBeNull();
    $this->artisan('panel:backup-upload', ['--enabled' => true])->assertFailed();
});

test('only the install’s admin can make a recovery key or choose a destination', function () {
    $workspace = Workspace::factory()->create();
    $admin = User::factory()->create();
    $workspace->members()->attach($admin, ['role' => 'admin']);
    $destination = offsiteDestination($workspace);

    $this->actingAs($admin)->postJson($workspace->url().'/settings/panel-backups/key')->assertNotFound();
    $this->actingAs($admin)
        ->put($workspace->url().'/settings/panel-backups', ['frequency' => 'daily', 'time' => '03:17', 'keep' => 14, 'destination_id' => $destination->id])
        ->assertNotFound();

    config()->set('serveros.install.docker', false);
    $this->actingAs($workspace->owner)->postJson($workspace->url().'/settings/panel-backups/key')->assertNotFound();

    expect(PanelBackups::offsite())->public_key->toBeNull()->destination->toBeNull();
});

test('a recovery key is shown once, and the panel keeps only its public half', function () {
    $workspace = Workspace::factory()->create();

    $response = $this->actingAs($workspace->owner)->postJson($workspace->url().'/settings/panel-backups/key')
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private');
    $key = $response->json('key');
    $public = PanelBackups::offsite()['public_key'];

    expect($key)->toStartWith('serveros-backup-key-1-')
        ->and($response->json('fingerprint'))->toBe(PanelBackupCipher::fingerprint($public))
        ->and(json_encode(DB::table('install_identity')->get()))->not->toContain(substr($key, strlen('serveros-backup-key-1-')))
        ->and(json_encode(DB::table('sessions')->get()))->not->toContain(substr($key, strlen('serveros-backup-key-1-')))
        ->and(json_encode(Activity::query()->get()))->not->toContain(substr($key, strlen('serveros-backup-key-1-')));
    expect(ActivityLine::sentence(Activity::query()->where('action', 'panel.backup_key')->sole()))
        ->toBe("{$workspace->owner->name} made a recovery key for the backups of ServerOS");

    // It opens what's locked with the public half; a new key doesn't.
    $locked = '';
    PanelBackupCipher::encrypt(memoryStream('the backup'), function (string $piece) use (&$locked) {
        $locked .= $piece;
    }, $public);
    expect(openBackup($locked, $key))->toBe('the backup');

    $next = $this->actingAs($workspace->owner)->postJson($workspace->url().'/settings/panel-backups/key')->assertOk()->json('key');
    expect(PanelBackups::offsite()['public_key'])->not->toBe($public)
        ->and(fn () => openBackup($locked, $next))->toThrow(RuntimeException::class, 'This backup was locked with another recovery key ('.PanelBackupCipher::fingerprint($public).'). Use the key that was made for it.')
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'panel.backup_key')->latest('id')->first()))
        ->toBe("{$workspace->owner->name} made a new recovery key for the backups of ServerOS");
});

test('a backup opens only whole and unchanged, with its own key', function () {
    $made = PanelBackupCipher::makeKey();
    foreach ([0, 1, PanelBackupCipher::CHUNK - 1, PanelBackupCipher::CHUNK, PanelBackupCipher::CHUNK + 1, 3 * PanelBackupCipher::CHUNK] as $size) {
        $data = $size === 0 ? '' : random_bytes($size);
        $locked = '';
        PanelBackupCipher::encrypt(memoryStream($data), function (string $piece) use (&$locked) {
            $locked .= $piece;
        }, $made['public']);

        expect(openBackup($locked, $made['key']))->toBe($data)
            ->and($locked)->not->toContain($size > 16 ? substr($data, 0, 16) : "\0never");
    }

    $data = random_bytes(2 * PanelBackupCipher::CHUNK + 10);
    $locked = '';
    PanelBackupCipher::encrypt(memoryStream($data), function (string $piece) use (&$locked) {
        $locked .= $piece;
    }, $made['public']);
    $changed = $locked;
    $changed[200] = $changed[200] ^ "\x01";
    $headless = substr($locked, 0, 117 + PanelBackupCipher::CHUNK + 17);

    expect(fn () => openBackup($changed, $made['key']))->toThrow(RuntimeException::class, 'The backup is damaged, or was changed after it was made.')
        ->and(fn () => openBackup(substr($locked, 0, -1), $made['key']))->toThrow(RuntimeException::class, 'The backup is damaged, or was changed after it was made.')
        ->and(fn () => openBackup($headless, $made['key']))->toThrow(RuntimeException::class, 'The backup ends early: it’s incomplete.')
        ->and(fn () => openBackup($locked.'x', $made['key']))->toThrow(RuntimeException::class, 'The backup is damaged, or was changed after it was made.')
        ->and(fn () => openBackup('a plain tar', $made['key']))->toThrow(RuntimeException::class, 'This isn’t an encrypted ServerOS backup.')
        ->and(fn () => openBackup($locked, 'not-a-key'))->toThrow(RuntimeException::class, 'That isn’t a recovery key.')
        ->and(fn () => openBackup($locked, PanelBackupCipher::makeKey()['key']))->toThrow(RuntimeException::class, 'This backup was locked with another recovery key');

    // A last piece that's full: anything after it is still refused.
    $locked = '';
    PanelBackupCipher::encrypt(memoryStream(random_bytes(2 * PanelBackupCipher::CHUNK)), function (string $piece) use (&$locked) {
        $locked .= $piece;
    }, $made['public']);
    expect(fn () => openBackup($locked.'x', $made['key']))->toThrow(RuntimeException::class, 'The backup has more after its end, so it was changed after it was made.');
});

test('a backup goes up encrypted, in parts once it’s big, and only this install’s oldest are removed', function () {
    $bucket = fakeBucket();
    $made = PanelBackupCipher::makeKey();
    $settings = offsiteDestination(Workspace::factory()->create(), prefix: 'team')->settings;
    $bucket['objects'] = [
        'team/serveros-panel/install-1/20261101-031700.tar.enc' => 'old',
        'team/serveros-panel/install-1/20261102-031700.tar.enc' => 'old',
        'team/serveros-panel/install-1/notes.txt' => 'not a backup',
        'team/serveros-panel/install-2/20261101-031700.tar.enc' => 'another install',
        'team/acme/game-box/docker-mc/snapshot.tar.gz' => 'a machine backup',
    ];
    $offsite = new PanelOffsite(app(HostResolver::class), 64 * 1024);

    $small = $offsite->send(memoryStream('small backup'), $settings, $made['public'], PanelOffsite::folder('install-1'), '20261203-031700', 2);
    expect($small)->toMatchArray(['key' => 'team/serveros-panel/install-1/20261203-031700.tar.enc', 'removed' => 1, 'warning' => null])
        ->and(openBackup($bucket['objects'][$small['key']], $made['key']))->toBe('small backup')
        ->and($bucket['requests'])->toContain('PUT /team/serveros-panel/install-1/20261203-031700.tar.enc')
        ->and($bucket['requests'])->not->toContain('POST /team/serveros-panel/install-1/20261203-031700.tar.enc?uploads=');

    $data = random_bytes(200 * 1024);
    $big = $offsite->send(memoryStream($data), $settings, $made['public'], PanelOffsite::folder('install-1'), '20261204-031700', 2);
    expect(openBackup($bucket['objects'][$big['key']], $made['key']))->toBe($data)
        ->and($bucket['requests'])->toContain(
            'POST /team/serveros-panel/install-1/20261204-031700.tar.enc?uploads=',
            'PUT /team/serveros-panel/install-1/20261204-031700.tar.enc?partNumber=4&uploadId=upload-0',
            'POST /team/serveros-panel/install-1/20261204-031700.tar.enc?uploadId=upload-0',
        )
        ->and($bucket['requests'])->not->toContain('PUT /team/serveros-panel/install-1/20261204-031700.tar.enc?partNumber=5&uploadId=upload-0')
        ->and(array_keys($bucket['objects']))->toEqualCanonicalizing([
            'team/serveros-panel/install-1/20261203-031700.tar.enc',
            'team/serveros-panel/install-1/20261204-031700.tar.enc',
            'team/serveros-panel/install-1/notes.txt',
            'team/serveros-panel/install-2/20261101-031700.tar.enc',
            'team/acme/game-box/docker-mc/snapshot.tar.gz',
        ]);
});

test('a backup that doesn’t get there removes nothing, and a part upload that fails is called off', function () {
    $made = PanelBackupCipher::makeKey();
    $settings = offsiteDestination(Workspace::factory()->create())->settings;
    $offsite = new PanelOffsite(app(HostResolver::class), 64 * 1024);

    $bucket = fakeBucket();
    $bucket['fail'] = fn (Request $request) => $request->method() === 'PUT'
        ? Http::response('<Error><Code>AccessDenied</Code></Error>', 403)
        : null;
    $bucket['objects'] = ['backups/serveros-panel/install-1/20261101-031700.tar.enc' => 'old'];
    expect(fn () => $offsite->send(memoryStream('x'), $settings, $made['public'], PanelOffsite::folder('install-1'), '20261203-031700', 1))
        ->toThrow(RuntimeException::class, 'The keys can\'t write to panel-test.');
    expect(array_keys($bucket['objects']))->toBe(['backups/serveros-panel/install-1/20261101-031700.tar.enc'])
        ->and(collect($bucket['requests'])->filter(fn ($r) => str_starts_with($r, 'PUT'))->count())->toBe(3);

    $bucket['objects'] = [];
    $bucket['requests'] = [];
    $bucket['fail'] = fn (Request $request, array $query) => isset($query['partNumber']) && $query['partNumber'] === '2'
        ? Http::response('', 500)
        : null;
    expect(fn () => $offsite->send(memoryStream(random_bytes(200 * 1024)), $settings, $made['public'], PanelOffsite::folder('install-1'), '20261203-031700', 1))
        ->toThrow(RuntimeException::class, 'The storage answered HTTP 500.');
    expect($bucket['requests'])->toContain('DELETE /backups/serveros-panel/install-1/20261203-031700.tar.enc?uploadId=upload-0')
        ->and($bucket['objects'])->toBe([])
        ->and($bucket['uploads'])->toBe([]);

    expect(fn () => $offsite->send(memoryStream('x'), $settings, $made['public'], PanelOffsite::folder('install-1'), '../etc', 1))
        ->toThrow(RuntimeException::class, '../etc isn’t a backup’s name.');
});

test('serveros-panel hands the backup to the panel, which records how it went, and opens it again with the key', function () {
    $workspace = Workspace::factory()->create();
    $destination = offsiteDestination($workspace, 'R2');
    $made = PanelBackupCipher::makeKey();
    PanelBackups::savePublicKey($made['public']);
    PanelBackups::saveOffsite($destination->id, 3);
    $bucket = fakeBucket();
    $tar = tempnam(sys_get_temp_dir(), 'backup');
    file_put_contents($tar, 'database, storage and env');
    PanelBackupUpload::$source = $tar;

    $this->artisan('panel:backup-upload', ['stamp' => '20261205-031700'])
        ->expectsOutputToContain('Sent to R2, encrypted: backups/serveros-panel/install-1/20261205-031700.tar.enc')
        ->assertSuccessful();
    expect(PanelBackups::offsite())->sent_at->not->toBeNull()->error->toBeNull();

    // Back on a server: the key on the first line, then the file.
    file_put_contents($tar, $made['key']."\n".$bucket['objects']['backups/serveros-panel/install-1/20261205-031700.tar.enc']);
    PanelBackupDecrypt::$source = $tar;
    PanelBackupDecrypt::$target = $opened = tempnam(sys_get_temp_dir(), 'opened');
    expect(Artisan::call('panel:backup-decrypt'))->toBe(0)
        ->and(file_get_contents($opened))->toBe('database, storage and env');

    file_put_contents($tar, PanelBackupCipher::makeKey()['key']."\n".$bucket['objects']['backups/serveros-panel/install-1/20261205-031700.tar.enc']);
    expect(Artisan::call('panel:backup-decrypt'))->toBe(1);

    $bucket['fail'] = fn () => Http::response('<Error><Code>InvalidAccessKeyId</Code></Error>', 403);
    PanelBackupUpload::$source = $tar;
    $this->artisan('panel:backup-upload', ['stamp' => '20261206-031700'])
        ->expectsOutputToContain('Couldn’t send the backup to R2: Those keys were turned down. Check the access key and secret.')
        ->assertFailed();
    expect(PanelBackups::offsite())->sent_at->not->toBeNull()->error->toBe('Those keys were turned down. Check the access key and secret.');

    $this->actingAs($workspace->owner)->get($workspace->url().'/settings/general')
        ->assertInertia(fn (Assert $page) => $page->where('panelBackups.offsite.error', 'Those keys were turned down. Check the access key and secret.'));
    unlink($tar);
    unlink($opened);
});

test('listing and other S3 requests are signed the AWS way', function () {
    // The "GET Bucket (List Objects)" example in AWS's Signature Version 4 docs.
    $headers = S3Bucket::sign(
        ['region' => 'us-east-1', 'access_key' => 'AKIAIOSFODNN7EXAMPLE', 'secret_key' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY'],
        'GET',
        'examplebucket.s3.amazonaws.com',
        '/',
        ['prefix' => 'J', 'max-keys' => '2'],
        'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
        '20130524T000000Z',
    );

    expect($headers['Authorization'])->toEndWith('Signature=34b48302e7b5fa45bde8084f4b7868a86f0a534bc59db6670ed5711ef69dc6f7');
});
