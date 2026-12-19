<?php

use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

// The restarting screen runs on self-hosted panels and not on serveros.com, where a
// deploy is a quick reload and a proxy's real error page should stay visible. The
// page gets the edition as a shared prop and the screen reads it. /_health stays
// on both: it is cheap, and it is useful for uptime checks.

function installEdition(string $edition): void
{
    test()->withoutVite();
    config(['serveros.edition' => $edition]);
    DB::table('install_identity')->where('id', 1)->update(['set_up_at' => now()]);
}

test('the page is told it runs on a self-hosted panel', function () {
    installEdition('self-hosted');
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->get($workspace->url())
        ->assertInertia(fn (Assert $page) => $page->where('selfHostedEdition', true));
});

test('the page is told it does not run on a self-hosted panel on serveros.com', function () {
    installEdition('cloud');
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->get($workspace->url())
        ->assertInertia(fn (Assert $page) => $page->where('selfHostedEdition', false));
});

test('the flag is on every page, so a page without the screen still ignores it', function () {
    installEdition('self-hosted');
    Workspace::factory()->create();

    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('selfHostedEdition', true));
});

test('the health route answers on both editions', function (string $edition) {
    installEdition($edition);

    $this->get('/_health')->assertOk()->assertExactJson(['ok' => true]);
})->with(['self-hosted', 'cloud']);
