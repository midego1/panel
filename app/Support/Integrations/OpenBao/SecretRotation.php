<?php

namespace App\Support\Integrations\OpenBao;

use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Integration;
use App\Models\Machine;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\AppDeploys;
use App\Support\Deploys\AppNodes;
use App\Support\Deploys\DeployOnPush;
use App\Support\Integrations\IntegrationFailed;
use RuntimeException;
use Throwable;

/**
 * Whether an app runs with the newest version of the secrets its settings
 * point at. A deploy notes each secret's version as it's sent (the
 * secret.read activity entry), a deploy that succeeds makes those the
 * versions the app runs with, and a check every 15 minutes compares them
 * with OpenBao's metadata. Only version numbers are read, never values.
 *
 * What an account's apps run with is kept in its settings under `apps`, by
 * machine and service: `job`, the deploy those came from, `versions`
 * (secret path to version), and `newer`, the secrets that have changed
 * since, each with the newest version seen. Every write to `apps` happens
 * with the account's row locked, reading it again first.
 *
 * An app with "deploy again when a secret changes" on (its
 * `redeploy_on_secret_change` setting) has its live deploy sent again each
 * time a secret's version grows, once per new version, so a deploy that
 * fails isn't retried every check. Only the deploy that is still live is
 * sent again: never an older one after a newer deploy or a rollback.
 *
 * @phpstan-type App array{machine: int, service: string, job: string|null, versions: array<string, int>, newer: array<string, int>}
 */
final class SecretRotation
{
    public const string TRIGGER = 'secret';

    /**
     * Why a changed secret wasn't deployed again, by the key the activity
     * entry keeps; the line is translated when it's shown.
     */
    public const array REASONS = [
        'not_retryable' => 'its live deploy can’t be sent again',
        'deploying' => 'it was deploying already',
        'newer_live' => 'a newer deploy is live',
        'rolled_back' => 'it was rolled back since',
        'not_allowed' => 'a secret it reads is outside the account’s allowed paths',
        'no_one' => 'no one in the workspace can deploy it',
        'failed' => 'something went wrong sending it',
    ];

    /**
     * A deploy finished. When it succeeded it's what the app runs now: the
     * account it read its secrets from keeps their versions, and every other
     * account forgets the app, as every account does when it read none.
     */
    public static function deployed(DaemonJob $job): void
    {
        $workspace = $job->machine->workspace_id ?? null;
        if ($job->kind !== 'deploy' || $job->state !== 'succeeded' || $job->service === null || $workspace === null) {
            return;
        }
        $accounts = Integration::query()->where('workspace_id', $workspace)->where('provider', 'openbao')->orderBy('id')->get();
        if ($accounts->isEmpty()) {
            return;
        }
        $entry = null;
        $from = null;
        $references = array_filter((array) ($job->command['job']['env'] ?? []), fn (mixed $value) => is_string($value) && str_starts_with($value, SecretReferences::SCHEME));
        if ($references !== []) {
            $read = Activity::query()->where('workspace_id', $workspace)->where('action', 'secret.read')->where('meta->job', $job->id)->latest('id')->first();
            $versions = self::versions($read?->meta['versions'] ?? null);
            if ($read !== null && $versions !== []) {
                $from = $read->meta['integration'] ?? null;
                $entry = ['machine' => $job->machine_id, 'service' => $job->service, 'job' => $job->id, 'versions' => $versions, 'newer' => []];
            }
        }
        $key = $job->machine_id.':'.$job->service;
        foreach ($accounts as $account) {
            $id = $account->id;
            // Only an account that gets the app, or has it to forget, needs its row locked. Deciding
            // that unlocked is safe: only another deploy of this app adds it. If that one's write
            // lands after this read, the result is the same as handling this deploy first and the
            // other second, an order a lock allows too, whichever of the two finished first. At
            // worst the account keeps an older deploy's versions, so a check can say a secret
            // changed for an app that no longer reads it, until its next deploy. It never
            // sends that older deploy again: redeploy() only sends the live one.
            if (($entry === null || $id !== $from) && ! array_key_exists($key, self::apps($account))) {
                continue;
            }
            self::change($id, function (array $apps) use ($id, $from, $entry, $key): array {
                if ($entry !== null && $id === $from) {
                    $apps[$key] = $entry;
                } else {
                    unset($apps[$key]);
                }

                return $apps;
            });
        }
    }

    /**
     * Compares what an account's apps run with to OpenBao now, and says so
     * in the activity log each time a secret's version grows past the one
     * last seen.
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
                    if (! array_key_exists($path, $now)) {
                        $now[$path] = SecretReferences::versionOf($client, $mount, $path);
                    }
                }
            }
        } finally {
            if ($signedIn) {
                $client->revokeSelf();
            }
        }

        // What's kept now, not what was read before asking OpenBao: a deploy that finished meanwhile stays.
        $changed = [];
        $waiting = 0;
        self::change($integration->id, function (array $apps) use ($integration, $now, &$changed, &$waiting): array {
            foreach ($apps as $key => $app) {
                $machine = Machine::query()->where('workspace_id', $integration->workspace_id)->find($app['machine']);
                if ($machine === null) {
                    unset($apps[$key]);

                    continue;
                }
                $grown = [];
                foreach ($app['versions'] as $path => $version) {
                    // A secret not asked about, or whose version isn't known, stays as it was.
                    $current = $now[$path] ?? null;
                    if ($current === null) {
                        continue;
                    }
                    if ($current <= $version) {
                        unset($app['newer'][$path]);
                    } elseif ($current !== ($app['newer'][$path] ?? null)) {
                        if ($current > ($app['newer'][$path] ?? $version)) {
                            $grown[] = $path;
                        }
                        $app['newer'][$path] = $current;
                    }
                }
                $apps[$key] = $app;
                if ($grown !== []) {
                    $changed[] = [$machine, $app, $grown];
                }
                $waiting += $app['newer'] === [] ? 0 : 1;
            }

            return $apps;
        });

        // `newer` is kept already, so a change one app can't say is reported, never left to stop the others'.
        foreach ($changed as [$machine, $app, $grown]) {
            try {
                $meta = ['integration' => $integration->id, 'account' => $integration->label, 'secrets' => $grown];
                if (self::automatic($machine, $app['service'])) {
                    // One that fails in a way no one expected is still said: as not deployed again, unless
                    // its deploy was made before what failed (like the activity log), so it's running.
                    $before = self::sentAgain($machine, $app['service']);
                    try {
                        $meta['redeploy'] = self::redeploy($integration, $machine, $app);
                    } catch (Throwable $e) {
                        report($e);
                        $meta['redeploy'] = self::sentAgain($machine, $app['service']) > $before ? 'started' : 'failed';
                    }
                }
                Activity::system($integration->workspace_id, 'secret.changed', $app['service'], $machine, $meta);
            } catch (Throwable $e) {
                report($e);
            }
        }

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
                $out[] = ['service' => $app['service'], 'machine' => (string) (Machine::query()->find($app['machine'])->name ?? ''), 'secrets' => array_keys($app['newer'])];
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
                $newer = array_keys($app['newer']);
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
     * why it wasn't: a key of REASONS, or the queue's own words.
     *
     * @param  App  $app
     */
    private static function redeploy(Integration $integration, Machine $machine, array $app): string
    {
        $job = $app['job'] === null ? null : DaemonJob::query()->where('machine_id', $machine->id)->find($app['job']);
        if ($job === null || ! $job->isRetryable()) {
            return 'not_retryable';
        }
        if (AppDeploys::busy($machine, $app['service']) !== null) {
            return 'deploying';
        }
        // Only what's live now: sending an older deploy again would undo a newer one or a rollback.
        $live = AppNodes::liveJob($machine, $app['service']);
        if ($live?->id !== $job->id) {
            return $live?->kind === 'rollback' ? 'rolled_back' : 'newer_live';
        }
        // Narrowed since that deploy: it would only be refused as it's sent, at every new version.
        foreach (array_keys($app['versions']) as $path) {
            if (! SecretReferences::allows($integration, $path)) {
                return 'not_allowed';
            }
        }
        $queue = app(DaemonJobQueue::class);
        if (($reason = $queue->unavailable($machine, 'deploy')) !== null) {
            return $reason;
        }
        $id = $machine->app_settings[$app['service']]['secret_user_id'] ?? null;
        $user = DeployOnPush::actorFor($machine, is_int($id) ? $id : null);
        if ($user === null) {
            return 'no_one';
        }
        try {
            $queue->retry($job, $user, self::TRIGGER);
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        return 'started';
    }

    /** How many deploys of the app a changed secret has sent again, not counting ones the queue refused. */
    private static function sentAgain(Machine $machine, string $service): int
    {
        return DaemonJob::query()->where('machine_id', $machine->id)->where('service', $service)->where('kind', 'deploy')
            ->where('trigger', self::TRIGGER)->where('state', '!=', 'refused')->count();
    }

    /**
     * Changes an account's `apps` with its row locked, from what's kept at
     * that moment, so two writers never undo each other.
     *
     * @param  callable(array<string, App>): array<string, App>  $change
     */
    private static function change(int $id, callable $change): void
    {
        Integration::changeSettings($id, function (Integration $integration) use ($change): array {
            $apps = self::apps($integration);
            $changed = $change($apps);

            return $changed === $apps ? ($integration->settings ?? []) : [...($integration->settings ?? []), 'apps' => $changed];
        });
    }

    /** @return array<string, App> */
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
                    'newer' => self::versions($app['newer'] ?? null),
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
}
