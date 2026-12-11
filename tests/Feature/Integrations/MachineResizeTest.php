<?php

use App\Enums\Plan;
use App\Models\Integration;
use App\Models\IntegrationOperation;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Integrations\Servers\CloudServers;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeHetzner;

/**
 * Resize is offered, and answered, only for a machine on a cloud account that
 * can resize it.
 *
 * @return array{0: Workspace, 1: Machine, 2: Machine, 3: Integration}
 */
function machinesOnAndOffTheCloud(): array
{
    FakeHetzner::install()->server(42, 'web-1', '198.51.100.7');
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $cloud = Machine::factory()->for($workspace)->create(['name' => 'web-1', 'ip_address' => '198.51.100.7']);
    $byHand = Machine::factory()->for($workspace)->create(['name' => 'rack-1', 'ip_address' => '198.51.100.20']);
    $integration = $workspace->integrations()->create([
        'provider' => 'hetzner',
        'label' => 'Acme prod',
        'credentials' => ['token' => FakeHetzner::TOKEN],
        'fingerprint' => Integration::fingerprintOf('hetzner', ['token' => FakeHetzner::TOKEN]),
        'meta' => ['servers' => 0],
        'status' => Integration::CONNECTED,
        'last_checked_at' => now(),
    ]);
    app(CloudServers::class)->sync($integration);

    return [$workspace, $cloud, $byHand, $integration];
}

function resizeIsRefused(Workspace $workspace, Machine $machine): void
{
    test()->actingAs($workspace->owner)->getJson($workspace->url("/machines/{$machine->id}/server/types"))->assertNotFound();
    test()->actingAs($workspace->owner)->postJson($workspace->url("/machines/{$machine->id}/server/resize"), ['type' => 'cx32'])->assertNotFound();

    expect(IntegrationOperation::query()->count())->toBe(0);
}

test('a machine on a cloud account can be resized, and one added by hand can’t', function () {
    [$workspace, $cloud, $byHand] = machinesOnAndOffTheCloud();

    $this->actingAs($workspace->owner)->get($workspace->url("/machines/{$cloud->id}"))
        ->assertInertia(fn (Assert $page) => $page->where('cloudServer.can', fn ($can) => collect($can)->contains('resize')));
    $this->actingAs($workspace->owner)->get($workspace->url("/machines/{$byHand->id}"))
        ->assertInertia(fn (Assert $page) => $page->where('cloudServer', null));

    resizeIsRefused($workspace, $byHand);
});

test('an account the provider refused offers no resize until it works again', function () {
    [$workspace, $cloud, , $integration] = machinesOnAndOffTheCloud();
    $integration->forceFill(['status' => Integration::FAILING])->save();

    $this->actingAs($workspace->owner)->get($workspace->url("/machines/{$cloud->id}"))
        ->assertInertia(fn (Assert $page) => $page
            ->where('cloudServer.can', fn ($can) => ! collect($can)->contains('resize') && collect($can)->contains('power')));

    resizeIsRefused($workspace, $cloud);

    $integration->forceFill(['status' => Integration::CONNECTED])->save();
    $this->actingAs($workspace->owner)->getJson($workspace->url("/machines/{$cloud->id}/server/types"))->assertOk();
});
