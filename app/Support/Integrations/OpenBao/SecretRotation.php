<?php

namespace App\Support\Integrations\OpenBao;

use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Integration;
use App\Models\Machine;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\AppDeploys;
use App\Support\Deploys\DeployOnPush;
use App\Support\Integrations\IntegrationFailed;
use RuntimeException;

/**
 * Whether an app runs with the newest version of the secrets its settings
 * point at. A deploy notes each secret's version as it's sent (the
 * secret.read activity entry), a deploy that succeeds makes those the
 * versions the app runs with, and a check every 15 minutes compares them
 * with OpenBao's metadata. Only version numbers are read, never values.
 *
 * What an account's apps run with is kept in its settings under `apps`, by
 * machine and service: `versions` (secret path to version), `job`, the
 * deploy that is live, and `newer`, the secrets that have changed since.
 *
 * An app with "deploy again when a secret changes" on (its
 * `redeploy_on_secret_change` setting) has its live deploy sent again the
 * first time a change is seen, once per change, so a deploy that fails
 * isn't retried every check.
 */
final class SecretRotation
{
    public const string TRIGGER = 'secret';

    /**
     * A deploy finished: when it succeeded and was sent secrets, their
     * versions are what the app runs with now.
     */
    public static function deployed(DaemonJob $job): void
    {
        if ($job->kind !== 'deploy' || $job->state !== 'succeeded' || $job->service === null) {
            return;
        }
        $references = array_filter((array) ($job->command['job']['env'] ?? []), fn (mixed $value) => is_string($value) && str_starts_with($value, SecretReferences::SCHEME));
        if ($references === []) {
            return;
        }
        $read = Activity::query()->where('action', 'secret.read')->where('meta->job', $job->id)->latest('id')->first();
        $versions = self::versions($read?->meta['versions'] ?? null);
        $integration = $read === null ? null : Integration::query()->where('provider', 'openbao')->find($read->meta['integration'] ?? null);
        if (! $integration instanceof Integration) {
            return;
        }
        $apps = self::apps($integration);
        $key = $job->machine_id.':'.$job->service;
        if ($versions === []) {
            unset($apps[$key]);
        } else {
            $apps[$key] = ['machine' => $job->machine_id, 'service' => $job->service, 'job' => $job->id, 'versions' => $versions, 'newer' => []];
        }
        self::save($integration, $apps);
    }

    /**
     * Compares what an account's apps run with to OpenBao now, and says so
     * in the activity log the first time a secret is seen to have changed.
     *
     * @return int how many apps have a newer secret waiting
     *
     * @throws IntegrationFailed when OpenBao can't be signed in to
     */
    public static function check(Integration $integration): int
    {
        $apps = self::apps($integration);
        if ($apps === []) {
            return 0;
        }
        $mount = (string) ($integration->meta['mount'] ?? '');
        [$client, $signedIn] = SecretReferences::signIn($integration);
        try {
            $now = [];
            foreach ($apps as $app) {
                foreach (array_keys($app['versions']) as $path) {
                    $now[$path] ??= SecretReferences::versionOf($client, $mount, $path);
                }
            }
        } finally {
            if ($signedIn) {
                $client->revokeSelf();
            }
        }

        $waiting = 0;
        foreach ($apps as $key => $app) {
            $machine = Machine::query()->where('workspace_id', $integration->workspace_id)->find($app['machine']);
            if ($machine === null) {
                unset($apps[$key]);

                continue;
            }
            $newer = array_keys(array_filter($app['versions'], fn (int $version, string $path) => ($now[$path] ?? 0) > $version, ARRAY_FILTER_USE_BOTH));
            if (array_diff($newer, $app['newer']) !== []) {
                $meta = ['integration' => $integration->id, 'account' => $integration->label, 'secrets' => $newer];
                if (self::automatic($machine, $app['service'])) {
                    $meta['redeploy'] = self::redeploy($machine, $app);
                }
                Activity::system($integration->workspace_id, 'secret.changed', $app['service'], $machine, $meta);
            }
            $apps[$key]['newer'] = $newer;
            $waiting += $newer === [] ? 0 : 1;
        }
        self::save($integration, $apps);

        return $waiting;
    }

    /**
     * The apps with a newer secret waiting, for the account's page.
     *
     * @return list<array{service: string, machine: string, secrets: list<string>}>
     */
    public static function waiting(Integration $integration): array
    {
        $out = [];
        foreach (self::apps($integration) as $app) {
            if ($app['newer'] !== []) {
                $out[] = ['service' => $app['service'], 'machine' => (string) (Machine::query()->find($app['machine'])->name ?? ''), 'secrets' => $app['newer']];
            }
        }

        return $out;
    }

    /**
     * What the app's page says about its secrets: the ones newer in OpenBao
     * than it was deployed with, and whether it deploys again by itself.
     * Null for an app with no setting that points at OpenBao.
     *
     * @param  array<array-key, mixed>  $env  the live deploy's settings
     * @return array{newer: list<string>, account: string|null, automatic: bool}|null
     */
    public static function forApp(Machine $machine, string $service, array $env): ?array
    {
        try {
            if (SecretReferences::in($env) === []) {
                return null;
            }
        } catch (RuntimeException) {
            return null;
        }
        $newer = [];
        $account = null;
        $accounts = Integration::query()->where('workspace_id', $machine->workspace_id)->where('provider', 'openbao')->orderBy('id')->get();
        foreach ($accounts as $integration) {
            $app = self::apps($integration)[$machine->id.':'.$service] ?? null;
            if ($app !== null) {
                $newer = $app['newer'];
                $account = $integration->label;
            }
        }

        return ['newer' => $newer, 'account' => $account, 'automatic' => self::automatic($machine, $service)];
    }

    public static function automatic(Machine $machine, string $service): bool
    {
        return (bool) ($machine->app_settings[$service]['redeploy_on_secret_change'] ?? false);
    }

    /**
     * Sends the app's live deploy again, as whoever turned the setting on
     * (the workspace's owner once they can't deploy). Says `started`, or
     * why it wasn't.
     *
     * @param  array{machine: int, service: string, job: string|null, versions: array<string, int>, newer: list<string>}  $app
     */
    private static function redeploy(Machine $machine, array $app): string
    {
        $job = $app['job'] === null ? null : DaemonJob::query()->where('machine_id', $machine->id)->find($app['job']);
        if ($job === null || ! $job->isRetryable()) {
            return 'its live deploy can’t be sent again';
        }
        if (AppDeploys::busy($machine, $app['service']) !== null) {
            return 'it was deploying already';
        }
        // A rollback since then is what's live now: deploying the older one would undo it.
        if (DaemonJob::query()->where('machine_id', $machine->id)->where('service', $app['service'])->where('kind', 'rollback')->where('state', 'succeeded')->where('created_at', '>', $job->created_at)->exists()) {
            return 'it was rolled back since';
        }
        $queue = app(DaemonJobQueue::class);
        if (($reason = $queue->unavailable($machine, 'deploy')) !== null) {
            return $reason;
        }
        $id = $machine->app_settings[$app['service']]['secret_user_id'] ?? null;
        $user = DeployOnPush::actorFor($machine, is_int($id) ? $id : null);
        if ($user === null) {
            return 'no one in the workspace can deploy it';
        }
        try {
            $queue->retry($job, $user, self::TRIGGER);
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        return 'started';
    }

    /** @return array<string, array{machine: int, service: string, job: string|null, versions: array<string, int>, newer: list<string>}> */
    private static function apps(Integration $integration): array
    {
        $out = [];
        foreach ((array) $integration->setting('apps', []) as $key => $app) {
            if (is_array($app) && is_int($app['machine'] ?? null) && is_string($app['service'] ?? null)) {
                $out[(string) $key] = [
                    'machine' => $app['machine'],
                    'service' => $app['service'],
                    'job' => is_string($app['job'] ?? null) ? $app['job'] : null,
                    'versions' => self::versions($app['versions'] ?? null),
                    'newer' => array_values(array_map('strval', array_filter((array) ($app['newer'] ?? []), 'is_string'))),
                ];
            }
        }

        return $out;
    }

    /** @return array<string, int> secret path to version, from whatever was kept */
    private static function versions(mixed $kept): array
    {
        $out = [];
        foreach (is_array($kept) ? $kept : [] as $path => $version) {
            if (is_int($version)) {
                $out[(string) $path] = $version;
            }
        }

        return $out;
    }

    /** @param  array<string, array{machine: int, service: string, job: string|null, versions: array<string, int>, newer: list<string>}>  $apps */
    private static function save(Integration $integration, array $apps): void
    {
        $integration->forceFill(['settings' => [...($integration->settings ?? []), 'apps' => $apps]])->save();
    }
}
