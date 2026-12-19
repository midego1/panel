<?php

use App\Models\Workspace;
use App\Support\Workspaces\Dashboard;
use Illuminate\Support\Facades\DB;

// The restarting screen asks /health, on whatever host the page is open on, with
// no session, and treats anything but a plain 200 as the panel still being away.

test('the health route answers without signing in, and never from a cache', function () {
    $response = $this->get('/health')->assertOk()->assertJson(['ok' => true]);

    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

test('the health route answers on the panel address and on a workspace subdomain', function () {
    $workspace = Workspace::factory()->create();
    $this->get('https://'.Dashboard::host().'/health')->assertOk();

    $this->get('http://'.$workspace->slug.'.'.config('app.domain').'/health')->assertOk();
});

test('the health route answers for someone who is signed in, without starting a session', function () {
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->get('/health')->assertOk()->assertCookieMissing(config('session.cookie'));
});

test('the health route says 503 when the database is not answering', function () {
    DB::shouldReceive('select')->once()->andThrow(new RuntimeException('gone'));

    $this->get('/health')->assertStatus(503)->assertJson(['ok' => false]);
});
