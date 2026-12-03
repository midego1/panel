<?php

use App\Enums\Plan;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Integration;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\DaemonJobQueue;
use App\Support\Integrations\OpenBao\OpenBaoProvider;
use App\Support\Integrations\OpenBao\SecretReferences;
use App\Support\Integrations\OpenBao\SecretRotation;
use App\Support\Monitors\HostResolver;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeOpenBao;

beforeEach(function () {
    Sleep::fake();
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    config()->set('daemon.secrets_since', '0.2.0');

    app()->instance(HostResolver::class, new class extends HostResolver
    {
        protected function addresses(string $host): array
        {
            return ['93.184.215.14'];
        }
    });
});

/** A fake OpenBao holding one secret with a value that must never reach the panel, and the gateway. */
function secretsBao(): FakeOpenBao
{
    $bao = FakeOpenBao::install();
    $bao->secrets = ['secret/data/shop' => ['DB_PASSWORD' => 'value-the-panel-never-sees', 'stripe' => 'sk_value-the-panel-never-sees']];
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);

    return $bao;
}

/** @param  array<string, string>  $credentials */
function secretsAccount(Workspace $workspace, array $credentials = [], string $mount = 'secret', int $kv = 2): Integration
{
    $credentials = ['url' => 'https://bao.example.com:8200', 'secret' => FakeOpenBao::TOKEN, 'mount' => $mount, 'namespace' => '', ...$credentials];

    return Integration::query()->create([
        'workspace_id' => $workspace->id,
        'provider' => 'openbao',
        'label' => 'bao.example.com',
        'fingerprint' => Integration::fingerprintOf('openbao', $credentials),
        'credentials' => $credentials,
        'meta' => ['address' => $credentials['url'], 'mount' => $mount, 'kv' => $kv, 'namespace' => $credentials['namespace'] === '' ? null : $credentials['namespace'], 'auth' => isset($credentials['role_id']) ? 'approle' : 'token'],
        'status' => Integration::CONNECTED,
    ]);
}

function secretsMachine(Workspace $workspace, string $version = '0.2.0'): Machine
{
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => $version])->save();

    return $machine;
}

/** @param  array<string, string>  $env */
function secretsDeploy(Machine $machine, array $env): DaemonJob
{
    return app(DaemonJobQueue::class)->deploy($machine, $machine->workspace->owner, [
        'type' => 'deploy', 'service' => 'shop', 'repo' => 'https://example.com/acme/shop.git', 'commit' => str_repeat('a', 40), 'env' => $env,
    ]);
}

/** @return list<array<string, mixed>> the jobs the gateway was handed */
function secretsSent(): array
{
    return collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (HttpRequest $request) => str_ends_with($request->url(), '/commands'))
        ->map(fn (HttpRequest $request) => json_decode($request->body(), true)['command']['job'])
        ->values()
        ->all();
}

test('a setting that points at a secret is sent as a one-time token, and neither the value nor the token is kept', function () {
    $bao = secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $machine = secretsMachine($workspace);

    $job = secretsDeploy($machine, [
        'APP_ENV' => 'production',
        'DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD',
        'STRIPE_KEY' => 'bao://secret/data/shop#stripe',
    ]);

    [$sent] = secretsSent();
    expect($sent['env'])->toBe(['APP_ENV' => 'production'])
        ->and($sent['secrets'])->toBe([
            'address' => 'https://bao.example.com:8200',
            'kv' => 2,
            'wraps' => [['token' => 's.wrap-1', 'env' => ['DB_PASSWORD' => 'DB_PASSWORD', 'STRIPE_KEY' => 'stripe']]],
        ])
        // One wrapped read for the one secret, with the account's token, then its version.
        ->and($bao->called())->toBe(['GET secret/data/shop', 'GET secret/metadata/shop'])
        ->and($bao->calls[0])->toMatchArray(['token' => FakeOpenBao::TOKEN, 'wrap' => (string) SecretReferences::WRAP_TTL])
        ->and($bao->wrapped)->toHaveCount(1);

    // The job keeps the references, as written. Nothing kept holds a token or a value.
    $kept = json_encode([DaemonJob::query()->get()->map->toArray(), Activity::query()->pluck('meta')]);
    expect($job->fresh()->command['job']['env']['DB_PASSWORD'])->toBe('bao://secret/shop#DB_PASSWORD')
        ->and($job->fresh()->command['job'])->not->toHaveKey('secrets')
        ->and($kept)->not->toContain('s.wrap-1')->not->toContain('value-the-panel-never-sees');
    // And no answer from OpenBao carried a value: every read was asked for wrapped.
    expect(collect($bao->calls)->where('path', 'secret/data/shop')->pluck('wrap')->all())->toBe(['600']);
});

test('every hand-off is in the activity log by app, machine and secret, and on the account’s page', function () {
    secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $provider = new OpenBaoProvider;

    expect($provider->usage($account))->toBe(['No app reads its settings from it yet. Point one at a secret, like bao://secret/shop#DB_PASSWORD.']);

    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD', 'STRIPE_KEY' => 'bao://secret/shop#stripe']);

    $read = Activity::query()->where('action', 'secret.read')->sole();
    expect($read)->subject->toBe('shop')->machine_id->toBe($machine->id)->user_id->toBe($workspace->owner->id)
        ->and($read->meta)->toMatchArray(['integration' => $account->id, 'account' => 'bao.example.com', 'secrets' => ['secret/shop'], 'settings' => ['DB_PASSWORD', 'STRIPE_KEY'], 'job' => $job->id])
        ->and(ActivityLine::describe($read, true))->toMatchArray([
            'verb' => 'sent one-time tokens for secrets to',
            'subject' => 'shop',
            'after' => 'DB_PASSWORD, STRIPE_KEY from secret/shop (OpenBao at bao.example.com)',
        ])
        ->and($provider->usage($account)[0])->toBe('1 app read its settings from it in the last 30 days.')
        ->and($provider->usage($account)[1])->toStartWith('Last: shop on web-1, ');
});

test('a secret that changes after a deploy is noticed once, and deploying again clears it', function () {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $deploy = function () use ($machine): DaemonJob {
        $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
        $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
        SecretRotation::deployed($job);

        return $job;
    };

    $first = $deploy();
    expect(Activity::query()->where('action', 'secret.read')->sole()->meta['versions'])->toBe(['secret/shop' => 3])
        ->and($account->refresh()->setting('apps'))->toBe([$machine->id.':shop' => ['machine' => $machine->id, 'service' => 'shop', 'job' => $first->id, 'versions' => ['secret/shop' => 3], 'newer' => []]]);

    // Nothing changed: nothing to say.
    $this->artisan('secrets:check')->assertSuccessful();
    expect(Activity::query()->where('action', 'secret.changed')->exists())->toBeFalse()
        ->and(SecretRotation::waiting($account->refresh()))->toBe([]);

    // A new version in OpenBao: said once, however often it's checked.
    $bao->versions['secret/metadata/shop'] = 4;
    $this->artisan('secrets:check')->assertSuccessful();
    $this->artisan('secrets:check')->assertSuccessful();
    $changed = Activity::query()->where('action', 'secret.changed')->sole();
    expect($changed)->subject->toBe('shop')->machine_id->toBe($machine->id)->user_id->toBeNull()
        ->and($changed->meta)->toMatchArray(['integration' => $account->id, 'secrets' => ['secret/shop']])
        ->and(ActivityLine::describe($changed, true))->toMatchArray([
            'verb' => 'noticed a newer secret in OpenBao than the one deployed with',
            'after' => '(secret/shop). Deploy it again to pick it up.',
            'tone' => 'warn',
        ])
        ->and(SecretRotation::waiting($account->refresh()))->toBe([['service' => 'shop', 'machine' => 'web-1', 'secrets' => ['secret/shop']]])
        ->and((new OpenBaoProvider)->usage($account)[0])->toBe('shop on web-1 was deployed with an older version of secret/shop. Deploy it again to pick up the change.')
        // Only version numbers were asked for: no read of the secret without a wrap.
        ->and(collect($bao->calls)->where('path', 'secret/data/shop')->pluck('wrap')->unique()->all())->toBe(['600']);

    $deploy();
    expect(SecretRotation::waiting($account->refresh()))->toBe([])
        ->and($account->setting('apps')[$machine->id.':shop']['versions'])->toBe(['secret/shop' => 4]);
});

test('a deploy that failed, or one without secrets, changes nothing about what an app runs with', function () {
    secretsBao()->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);

    $failed = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $failed->forceFill(['state' => 'failed', 'finished_at' => now()])->save();
    SecretRotation::deployed($failed);
    $plain = secretsDeploy($machine, ['APP_ENV' => 'production']);
    $plain->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($plain);

    expect($account->refresh()->setting('apps'))->toBeNull();
});

test('a deploy that is refused leaves no read in the activity log', function () {
    secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);

    expect(fn () => secretsDeploy(secretsMachine($workspace), ['API_KEY' => 'bao://secret/missing#key']))->toThrow(RuntimeException::class);

    expect(Activity::query()->where('action', 'secret.read')->exists())->toBeFalse();
});

test('an AppRole account signs in for the wrapped reads in its namespace, then gives its token back', function () {
    $bao = secretsBao();
    $bao->secrets = ['apps/shop/db' => ['password' => 'value-the-panel-never-sees'], 'apps/shop/mail' => ['key' => 'value-the-panel-never-sees']];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace, ['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID, 'namespace' => 'team-a', 'auth_mount' => 'approle'], mount: 'apps', kv: 1);

    secretsDeploy(secretsMachine($workspace), ['DB_PASSWORD' => 'bao://apps/shop/db#password', 'MAIL_KEY' => 'bao://apps/shop/mail#key']);

    [$sent] = secretsSent();
    expect($sent['secrets'])->toBe([
        'address' => 'https://bao.example.com:8200',
        'namespace' => 'team-a',
        'kv' => 1,
        'wraps' => [['token' => 's.wrap-1', 'env' => ['DB_PASSWORD' => 'password']], ['token' => 's.wrap-2', 'env' => ['MAIL_KEY' => 'key']]],
    ])
        ->and($bao->called())->toBe(['POST auth/approle/login', 'GET apps/shop/db', 'GET apps/shop/mail', 'POST auth/token/revoke-self'])
        ->and($bao->calls[1])->toMatchArray(['token' => FakeOpenBao::LOGIN_TOKEN, 'namespace' => 'team-a', 'wrap' => '600'])
        ->and(json_encode($sent))->not->toContain(FakeOpenBao::LOGIN_TOKEN)->not->toContain(FakeOpenBao::SECRET_ID);
});

test('a deploy without references is sent as before, and OpenBao isn’t asked anything', function () {
    $bao = secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);

    secretsDeploy(secretsMachine($workspace, '0.1.1-pre.46'), ['APP_ENV' => 'production', 'DOCS' => 'see bao://secret/shop#KEY']);

    [$sent] = secretsSent();
    expect($sent['env'])->toBe(['APP_ENV' => 'production', 'DOCS' => 'see bao://secret/shop#KEY'])
        ->and($sent)->not->toHaveKey('secrets')
        ->and($bao->calls)->toBe([]);
});

test('a deploy that can’t get its secrets is refused with the reason, and nothing is sent', function (Closure $arrange, array $env, string $message) {
    $bao = secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $arranged = $arrange($workspace, $bao);
    $machine = $arranged instanceof Machine ? $arranged : secretsMachine($workspace);

    expect(fn () => secretsDeploy($machine, $env))->toThrow(RuntimeException::class, $message);

    $job = DaemonJob::query()->sole();
    expect($job->state)->toBe('refused')
        ->and($job->error['message'])->toBe($message)
        ->and(secretsSent())->toBe([]);
})->with([
    'a daemon that can’t fetch secrets yet' => [
        fn (Workspace $w) => tap(secretsMachine($w, '0.1.1-pre.52'), fn () => secretsAccount($w)),
        ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'],
        'This machine’s daemon can’t fetch secrets from OpenBao yet. Update it, then deploy again.',
    ],
    'no OpenBao connected' => [
        fn () => null,
        ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'],
        'DB_PASSWORD points at a secret in OpenBao, but this workspace has no OpenBao connected. Connect one in Integrations.',
    ],
    'a reference outside the connected mount' => [
        fn (Workspace $w) => secretsAccount($w),
        ['DB_PASSWORD' => 'bao://kv/shop#DB_PASSWORD'],
        'DB_PASSWORD points at kv/shop, which isn’t in the mount of a connected OpenBao. Start it with the mount, like bao://secret/shop#KEY.',
    ],
    'a reference that isn’t one' => [
        fn (Workspace $w) => secretsAccount($w),
        ['DB_PASSWORD' => 'bao://secret/shop'],
        'DB_PASSWORD isn’t a secret reference ServerOS can read. Write it like bao://secret/shop#DB_PASSWORD: the mount, the secret, then the key.',
    ],
    'a secret OpenBao doesn’t have' => [
        fn (Workspace $w) => secretsAccount($w),
        ['API_KEY' => 'bao://secret/missing#key'],
        'The secrets for this deploy couldn’t be fetched from OpenBao (bao.example.com). It has no secret at secret/data/missing, which API_KEY points at.',
    ],
    'a secret the sign-in can’t read' => [
        function (Workspace $w, FakeOpenBao $bao) {
            secretsAccount($w);
            $bao->unreadable = ['secret/data/shop'];
        },
        ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'],
        'The secrets for this deploy couldn’t be fetched from OpenBao (bao.example.com). Its sign-in can’t read the secret for DB_PASSWORD. Give its policy read on secret/data/shop.',
    ],
    'an OpenBao machines can’t reach over https' => [
        fn (Workspace $w) => secretsAccount($w, ['url' => 'https://bao.example.com:8200/bao']),
        ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'],
        'Machines fetch secrets from OpenBao over https at its own address, and https://bao.example.com:8200/bao isn’t one. Connect it at an address like https://bao.example.com:8200.',
    ],
]);

test('a retried deploy asks for fresh tokens', function () {
    $bao = secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $job = secretsDeploy(secretsMachine($workspace), ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $job->forceFill(['state' => 'failed', 'finished_at' => now()])->save();

    app(DaemonJobQueue::class)->retry($job, $workspace->owner);

    expect(array_column(array_column(array_column(secretsSent(), 'secrets'), 'wraps'), 0))
        ->toBe([['token' => 's.wrap-1', 'env' => ['DB_PASSWORD' => 'DB_PASSWORD']], ['token' => 's.wrap-2', 'env' => ['DB_PASSWORD' => 'DB_PASSWORD']]])
        ->and($bao->wrapped)->toHaveCount(2);
});

/** A deployed app reading DB_PASSWORD from OpenBao at version 3, live. */
function rotatingApp(): array
{
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $live = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $live->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($live);

    return [$bao, $workspace, $account, $machine, $live];
}

test('the app’s page says which secret changed, and whether it deploys again by itself', function () {
    [$bao, $workspace, , $machine] = rotatingApp();
    $machine->forceFill(['inventory' => ['scanned_at' => now()->getTimestamp(), 'complete' => true, 'listeners' => [], 'services' => [
        ['key' => 'docker:shop00000001', 'name' => 'serveros-shop-0123456789ab', 'kind' => 'container', 'manager' => 'docker', 'status' => 'running', 'ports' => [], 'confidence' => 90, 'details' => ['managed' => 'true']],
    ]]])->save();
    $this->withoutVite();
    $page = fn () => $this->actingAs($workspace->owner)->get($workspace->url()."/machines/{$machine->id}/services/app:shop")->assertOk();

    $page()->assertInertia(fn (Assert $p) => $p->component('workspace/ServiceShow')
        ->where('app.secrets', ['newer' => [], 'account' => 'bao.example.com', 'automatic' => false]));

    $bao->versions['secret/metadata/shop'] = 4;
    $this->artisan('secrets:check')->assertSuccessful();
    $page()->assertInertia(fn (Assert $p) => $p->where('app.secrets.newer', ['secret/shop']));

    // An app without a bao:// setting has nothing to say, and can't turn it on.
    $plain = secretsDeploy($machine, ['APP_ENV' => 'production']);
    $plain->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    $page()->assertInertia(fn (Assert $p) => $p->where('app.secrets', null));
    $this->actingAs($workspace->owner)->putJson($workspace->url()."/machines/{$machine->id}/apps/shop/settings", ['redeploy_on_secret_change' => true])
        ->assertUnprocessable()->assertJsonValidationErrors(['redeploy_on_secret_change' => 'None of this app’s settings point at a secret in OpenBao.']);
});

test('with deploying again on, a changed secret sends the live deploy again once, as whoever turned it on', function () {
    [$bao, $workspace, , $machine, $live] = rotatingApp();
    $admin = User::factory()->create();
    $workspace->members()->attach($admin, ['role' => 'admin']);

    $this->actingAs($admin)->putJson($workspace->url()."/machines/{$machine->id}/apps/shop/settings", ['redeploy_on_secret_change' => true])->assertOk();
    expect($machine->refresh()->app_settings['shop'])->toMatchArray(['redeploy_on_secret_change' => true, 'secret_user_id' => $admin->id])
        ->and(ActivityLine::describe(Activity::query()->where('action', 'app.settings')->sole(), true)['verb'])->toBe('turned on deploying again when a secret changes for');

    $bao->versions['secret/metadata/shop'] = 4;
    $this->artisan('secrets:check')->assertSuccessful();
    $this->artisan('secrets:check')->assertSuccessful();

    $again = DaemonJob::query()->whereKeyNot($live->id)->where('kind', 'deploy')->sole();
    expect($again)->trigger->toBe(SecretRotation::TRIGGER)->user_id->toBe($admin->id)->service->toBe('shop')
        ->and($again->command['job']['env'])->toBe(['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'])
        // The same deploy, with fresh tokens.
        ->and(secretsSent())->toHaveCount(2)
        ->and(secretsSent()[1]['commit'])->toBe($live->command['job']['commit'])
        ->and($bao->wrapped)->toHaveCount(2);
    $changed = Activity::query()->where('action', 'secret.changed')->sole();
    expect($changed->meta['redeploy'])->toBe('started')
        ->and(ActivityLine::describe($changed, true))->toMatchArray(['after' => '(secret/shop), and deployed it again.', 'tone' => 'neutral']);

    // Once that deploy is live, nothing is waiting.
    $again->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($again);
    expect(SecretRotation::forApp($machine, 'shop', $again->command['job']['env'])['newer'])->toBe([]);
});

test('a changed secret isn’t deployed again while the app is deploying, or once it was rolled back, and the log says so', function (string $state, string $reason) {
    [$bao, $workspace, , $machine, $live] = rotatingApp();
    $machine->forceFill(['app_settings' => ['shop' => ['redeploy_on_secret_change' => true]]])->save();
    DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'service' => 'shop', 'log' => [],
        'kind' => $state === 'running' ? 'deploy' : 'rollback', 'state' => $state, 'command' => $live->command, 'created_at' => now()->addSecond(),
    ]);

    $bao->versions['secret/metadata/shop'] = 4;
    $this->artisan('secrets:check')->assertSuccessful();

    expect(secretsSent())->toHaveCount(1);
    $changed = Activity::query()->where('action', 'secret.changed')->sole();
    expect($changed->meta['redeploy'])->toBe($reason)
        ->and(ActivityLine::describe($changed, true))->toMatchArray([
            'after' => "(secret/shop). It wasn’t deployed again: {$reason}. Deploy it again to pick it up.",
            'tone' => 'warn',
        ]);
})->with([
    'deploying' => ['running', 'it was deploying already'],
    'rolled back' => ['succeeded', 'it was rolled back since'],
]);
