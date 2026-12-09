<?php

use App\Enums\Plan;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\DaemonJobQueue;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

afterEach(fn () => DaemonJobQueue::$admissionWait = 30);

/**
 * A machine whose gateway runs $during once, as the next job is handed to it.
 *
 * @param  list<string>  $sent  each job sent, as service:commit or service:kind
 */
function admissionMachine(?Closure &$during, array &$sent): Machine
{
    DaemonJobQueue::$admissionWait = 0;
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.2.0'])->save();
    Http::fake(['127.0.0.1:8090/*' => function (HttpRequest $request) use (&$during, &$sent) {
        if (str_ends_with($request->url(), '/commands')) {
            $job = $request->data()['command']['job'];
            $sent[] = $job['service'].':'.($job['commit'] ?? $job['type']);
            if ($during !== null) {
                [$run, $during] = [$during, null];
                $run();
            }
        }

        return Http::response(['queued' => true], 202);
    }]);

    return $machine;
}

function admissionDeploy(Machine $machine, string $service, string $commit): DaemonJob
{
    return app(DaemonJobQueue::class)->deploy($machine, $machine->workspace->owner, [
        'type' => 'deploy', 'service' => $service, 'repo' => 'https://example.com/acme/'.$service.'.git', 'commit' => str_repeat($commit, 40), 'env' => [],
    ]);
}

test('a deploy of an app never starts while another one of it is being started, and one of another app does', function () {
    $during = null;
    $sent = [];
    $machine = admissionMachine($during, $sent);
    $refused = null;
    $during = function () use ($machine, &$refused) {
        $refused = rescue(fn () => admissionDeploy($machine, 'shop', 'b')->id, fn (Throwable $e) => $e->getMessage(), false);
        admissionDeploy($machine, 'blog', 'c');
    };

    admissionDeploy($machine, 'shop', 'a');

    expect($refused)->toBe(DaemonJobQueue::ADMISSION_BUSY)
        ->and($sent)->toBe(['shop:'.str_repeat('a', 40), 'blog:'.str_repeat('c', 40)])
        ->and(DaemonJob::query()->where('service', 'shop')->count())->toBe(1);

    // Once it's on its way, the next one starts.
    admissionDeploy($machine, 'shop', 'b');
    expect($sent)->toHaveCount(3);
});

test('a retry, a rollback and a held deploy let go wait for a deploy of the app being started too', function (Closure $start) {
    $during = null;
    $sent = [];
    $machine = admissionMachine($during, $sent);
    $earlier = admissionDeploy($machine, 'shop', 'a');
    $earlier->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    $held = app(DaemonJobQueue::class)->deploy($machine, $machine->workspace->owner, [
        'type' => 'deploy', 'service' => 'shop', 'repo' => 'https://example.com/acme/shop.git', 'commit' => str_repeat('d', 40), 'env' => [],
    ], hold: true);
    $refused = null;
    $during = function () use ($start, $machine, $earlier, $held, &$refused) {
        $refused = rescue(fn () => $start($machine, $earlier, $held), fn (Throwable $e) => $e->getMessage(), false);
    };

    admissionDeploy($machine, 'shop', 'b');

    expect($sent)->toBe(['shop:'.str_repeat('a', 40), 'shop:'.str_repeat('b', 40)])
        ->and($refused ?? $held->refresh()->error['message'])->toBe(DaemonJobQueue::ADMISSION_BUSY);
})->with([
    'a retry' => [fn (Machine $machine, DaemonJob $earlier) => app(DaemonJobQueue::class)->retry($earlier, $machine->workspace->owner)],
    'a rollback' => [fn (Machine $machine) => app(DaemonJobQueue::class)->queue($machine, $machine->workspace->owner, 'rollback', ['type' => 'rollback', 'service' => 'shop', 'release' => str_repeat('a', 40)], 'shop')],
    'a held deploy let go' => [fn (Machine $machine, DaemonJob $earlier, DaemonJob $held) => app(DaemonJobQueue::class)->release($held)],
]);
