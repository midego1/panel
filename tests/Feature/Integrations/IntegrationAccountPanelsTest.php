<?php

use App\Models\Integration;
use App\Models\Workspace;
use App\Support\Integrations\ConnectedAccount;
use App\Support\Integrations\HasAccountPage;
use App\Support\Integrations\IntegrationProviders;
use App\Support\Integrations\Provider;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->withoutVite();
});

function panelAccount(Workspace $workspace, string $provider): Integration
{
    $credentials = ['token' => 'test-token'];

    return Integration::query()->create([
        'workspace_id' => $workspace->id,
        'provider' => $provider,
        'label' => 'Test account',
        'credentials' => $credentials,
        'fingerprint' => Integration::fingerprintOf($provider, $credentials),
        'meta' => [],
        'status' => Integration::CONNECTED,
        'last_checked_at' => now(),
        'created_by' => $workspace->owner_id,
    ]);
}

/** @param  array<string, mixed>  $props */
function panelLayoutProps(array $props): array
{
    $layout = [];
    foreach ([
        'managesServers',
        'servers',
        'openBaoPaths',
        'regions',
        'cloudflare',
        'projects',
        'tailscale',
        'netbird',
        'dockerHub',
        'account',
        'routing',
        'events',
        'linkedApps',
        'incidents',
        'operations',
    ] as $key) {
        if (array_key_exists($key, $props)) {
            $layout[$key] = $props[$key];
        }
    }

    return $layout;
}

/** @return array<string, mixed> */
function noPanelLayoutProps(): array
{
    return [
        'managesServers' => false,
        'servers' => null,
        'openBaoPaths' => null,
        'regions' => null,
        'cloudflare' => null,
        'projects' => null,
        'tailscale' => null,
        'netbird' => null,
        'dockerHub' => null,
        'account' => null,
        'routing' => null,
        'events' => null,
        'linkedApps' => null,
        'incidents' => null,
        'operations' => [],
    ];
}

function panelPage(Workspace $workspace, Integration $integration): TestResponse
{
    return test()->actingAs($workspace->owner)->get($workspace->url('/integrations/'.$integration->id))->assertOk();
}

test('a provider without panels sends null layout props so the page shows Used for and What it can do in the main column', function () {
    app(IntegrationProviders::class)->register(new class extends Provider
    {
        public function key(): string
        {
            return 'plain';
        }

        public function name(): string
        {
            return 'Plain';
        }

        public function fields(): array
        {
            return [];
        }

        public function verify(array $credentials): ConnectedAccount
        {
            return new ConnectedAccount('Plain');
        }

        public function capabilities(): array
        {
            return [];
        }

        public function usage(Integration $integration): array
        {
            return ['Used for plain accounts.'];
        }
    });
    $workspace = Workspace::factory()->create();
    $integration = panelAccount($workspace, 'plain');

    $props = panelPage($workspace, $integration)->viewData('page')['props'];

    expect(panelLayoutProps($props))->toBe(noPanelLayoutProps())
        ->and($props['usage'])->toBe(['Used for plain accounts.']);
});

test('an OpenBao account sends its allowed paths for the main column and no other panels', function () {
    $workspace = Workspace::factory()->create();
    $credentials = ['url' => 'https://bao.example.com:8200', 'secret' => 's.test-token-123456', 'mount' => 'secret', 'namespace' => ''];
    $integration = Integration::query()->create([
        'workspace_id' => $workspace->id,
        'provider' => 'openbao',
        'label' => 'bao.example.com',
        'credentials' => $credentials,
        'fingerprint' => Integration::fingerprintOf('openbao', $credentials),
        'meta' => ['address' => 'https://bao.example.com:8200', 'mount' => 'secret', 'kv' => 2, 'auth' => 'token'],
        'settings' => ['paths' => ['secret/apps']],
        'status' => Integration::CONNECTED,
        'last_checked_at' => now(),
        'created_by' => $workspace->owner_id,
    ]);

    $props = panelPage($workspace, $integration)->viewData('page')['props'];
    $expected = noPanelLayoutProps();
    $expected['openBaoPaths'] = ['paths' => ['secret/apps'], 'stale' => [], 'mount' => 'secret', 'kv' => 2];

    expect(panelLayoutProps($props))->toBe($expected);
});

test('a deferred account panel is sent as a deferred prop instead of null', function () {
    app(IntegrationProviders::class)->register(new class extends Provider implements HasAccountPage
    {
        public function key(): string
        {
            return 'deferred-panel';
        }

        public function name(): string
        {
            return 'Deferred panel';
        }

        public function fields(): array
        {
            return [];
        }

        public function verify(array $credentials): ConnectedAccount
        {
            return new ConnectedAccount('Deferred panel');
        }

        public function capabilities(): array
        {
            return [];
        }

        public function accountPage(Integration $integration): array
        {
            return ['kind' => 'test'];
        }
    });
    $workspace = Workspace::factory()->create();
    $integration = panelAccount($workspace, 'deferred-panel');
    $page = panelPage($workspace, $integration);
    $props = $page->viewData('page')['props'];
    $expected = noPanelLayoutProps();
    unset($expected['account']);

    expect($props)->not->toHaveKey('account')
        ->and(panelLayoutProps($props))->toBe($expected);

    $page->assertInertia(fn (Assert $p) => $p
        ->component('workspace/IntegrationShow')
        ->loadDeferredProps(fn (Assert $reload) => $reload->where('account.kind', 'test')));
});
