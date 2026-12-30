<?php

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;

test('look A is the default in the fork, and the classic and redesign dashboards stay selectable', function () {
    $user = User::factory()->create(['dashboard_design' => 'new']);
    $workspace = Workspace::factory()->create();
    $workspace->members()->attach($user, ['role' => 'owner']);

    $this->actingAs($user)
        ->get($workspace->url().'/settings/appearance')
        ->assertOk()
        ->assertSee('dash-legacy', false)
        ->assertDontSee('dash-new', false);

    $this->actingAs($user)
        ->put('/settings/appearance/dashboard', ['design' => 'classic'])
        ->assertRedirect();

    expect($user->refresh()->dashboard_design)->toBeNull();

    $this->actingAs($user)
        ->get($workspace->url().'/settings/appearance')
        ->assertOk()
        ->assertDontSee('dash-legacy', false)
        ->assertDontSee('dash-new', false);

    $this->actingAs($user)
        ->put('/settings/appearance/dashboard', ['design' => 'redesign'])
        ->assertRedirect();

    expect($user->refresh()->dashboard_design)->toBe('redesign');

    $this->actingAs($user)
        ->get($workspace->url().'/settings/appearance')
        ->assertOk()
        ->assertSee('dash-new', false)
        ->assertDontSee('dash-legacy', false);

    $this->actingAs($user)
        ->put('/settings/appearance/dashboard', ['design' => 'legacy'])
        ->assertRedirect();

    expect($user->refresh()->dashboard_design)->toBe('new');
});

test('the legacy design works for accounts that stored the old new dashboard and still gets today’s Home data', function () {
    $user = User::factory()->create(['dashboard_design' => 'new']);
    $workspace = Workspace::factory()->create();
    $workspace->members()->attach($user, ['role' => 'owner']);
    $workspace->machines()->create([
        'name' => 'web-1', 'ip_address' => '203.0.113.10', 'provider' => 'Hetzner',
        'environment' => 'production', 'services_count' => 1, 'memory_used_mb' => 1024,
        'cpu_percent' => 20, 'last_backup_at' => now(),
    ]);
    $workspace->projects()->create(['name' => 'Shop']);

    $this->actingAs($user)
        ->get($workspace->url().'/')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('auth.user.dashboard_design', 'new')
            ->where('infra.machines.0.name', 'web-1')
            ->where('projects.list.0.name', 'Shop'));
});

test('the redesign gets today’s Home data too', function () {
    $user = User::factory()->create(['dashboard_design' => 'redesign']);
    $workspace = Workspace::factory()->create();
    $workspace->members()->attach($user, ['role' => 'owner']);
    $workspace->machines()->create([
        'name' => 'web-1', 'ip_address' => '203.0.113.10', 'provider' => 'Hetzner',
        'environment' => 'production', 'services_count' => 1, 'memory_used_mb' => 1024,
        'cpu_percent' => 20, 'last_backup_at' => now(),
    ]);

    $this->actingAs($user)
        ->get($workspace->url().'/')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('auth.user.dashboard_design', 'redesign')
            ->where('infra.machines.0.name', 'web-1'));
});

test('accounts that never chose a design are moved to look A by the fork migration', function () {
    $user = User::factory()->create(['dashboard_design' => null]);

    $migration = require database_path('migrations/2027_01_20_000000_default_accounts_to_look_a.php');
    $migration->up();

    expect($user->refresh()->dashboard_design)->toBe('new')
        ->and(DB::table('users')->where('id', $user->id)->value('dashboard_design'))->toBe('new');
});
