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
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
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
 * (secret path to version), `created` (when each secret was made, which
 * tells a secret deleted and made again from the one deployed), `newer`,
 * the secrets that have changed since, each with the newest version seen,
 * and `gone`, the secrets whose newest version can't be read (deleted,
 * destroyed, or no such secret any more: version 0). Every write to `apps`
 * happens with the account's row locked, reading it again first.
 *
 * An app with "deploy again when a secret changes" on (its
 * `redeploy_on_secret_change` setting) has its live deploy sent again each
 * time a secret's version grows, once per new version, so a deploy that
 * fails isn't retried every check. Only the deploy that is still live is
 * sent again: never an older one after a newer deploy or a rollback.
 *
 * @phpstan-type App array{machine: int, service: string, job: string|null, versions: array<string, int>, created?: array<string, string>, newer: array<string, int>, gone?: array<string, int>, waiting?: true}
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
        'unreadable' => 'a secret it reads has no version that can be read',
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
            // The read is written once the gateway took the job, so a quick deploy can report before it:
            // DaemonJobQueue::send() calls this again once it's written.
            if ($read === null) {
                return;
            }
            $versions = self::versions($read->meta['versions'] ?? null);
            if ($versions !== []) {
                $from = $read->meta['integration'] ?? null;
                $created = self::created($read->meta['created'] ?? null);
                $entry = ['machine' => $job->machine_id, 'service' => $job->service, 'job' => $job->id, 'versions' => $versions, ...($created === [] ? [] : ['created' => $created]), 'newer' => []];
            }
        }
        $key = $job->machine_id.':'.$job->service;
        foreach ($accounts as $account) {
            $id = $account->id;
            // Every account, with its row locked and read again: one that looked as if it had nothing to forget
            // may get an older deploy's entry written any moment, and only this lock orders that write and this one.
            self::change($id, function (array $apps) use ($id, $from, $entry, $key, $job): array {
                // Under the lock: a deploy or rollback of the app that finished after this one owns the entry, and this
                // deploy's own entry, written already, may hold changes a check saw since.
                if (self::superseded($job) || ($apps[$key]['job'] ?? null) === $job->id) {
                    return $apps;
                }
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
     * Whether $metadata is older than what's kept for $path: a secret made
     * before the one kept, or a lower version of the same one. No secret
     * at all (version 0) is never older.
     *
     * @param  array{version: int, created: string|null, readable: bool}  $metadata
     * @param  App  $app
     */
    private static function stale(array $metadata, array $app, string $path): bool
    {
        $kept = $app['created'][$path] ?? null;
        if ($metadata['version'] === 0) {
            return false;
        }
        if ($kept !== null && $metadata['created'] !== null && $metadata['created'] !== $kept) {
            return CarbonImmutable::parse($metadata['created'])->lessThan(CarbonImmutable::parse($kept));
        }

        return $metadata['version'] < max($app['versions'][$path] ?? 0, $app['newer'][$path] ?? 0, $app['gone'][$path] ?? 0);
    }

    /** Whether a deploy or rollback of the same app finished after $job, so what's live isn't $job any more. */
    private static function superseded(DaemonJob $job): bool
    {
        return DaemonJob::query()->where('machine_id', $job->machine_id)->where('service', $job->service)->whereIn('kind', ['deploy', 'rollback'])
            ->where('state', 'succeeded')->whereKeyNot($job->id)->where('finished_at', '>', $job->fromDateTime($job->finished_at ?? now()))->exists();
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
        // Which deploy each app ran when OpenBao was asked: one deployed again meanwhile is compared next time.
        $sampled = array_map(fn (array $app) => $app['job'], $apps);
        [$client, $signedIn] = SecretReferences::signIn($integration);
        try {
            $now = [];
            foreach ($apps as $app) {
                foreach (array_keys($app['versions']) as $path) {
                    if (! array_key_exists($path, $now)) {
                        $now[$path] = SecretReferences::metadataOf($client, $mount, $path);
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
        $unreadable = [];
        $unknown = [];
        $waiting = 0;
        self::change($integration->id, function (array $apps) use ($integration, $now, $sampled, &$changed, &$unreadable, &$unknown, &$waiting): array {
            foreach ($apps as $key => $app) {
                $machine = Machine::query()->where('workspace_id', $integration->workspace_id)->find($app['machine']);
                if ($machine === null) {
                    unset($apps[$key]);

                    continue;
                }
                if (! array_key_exists($key, $sampled) || $sampled[$key] !== $app['job']) {
                    $waiting += $app['newer'] === [] ? 0 : 1;

                    continue;
                }
                $grown = [];
                $gone = [];
                $wasGone = ($app['gone'] ?? []) !== [];
                foreach ($app['versions'] as $path => $version) {
                    // A secret whose metadata can't be read (403, or no answer) stays as it was, and is said below.
                    $metadata = $now[$path] ?? null;
                    if ($metadata === null) {
                        $unknown[$path] = true;

                        continue;
                    }
                    // Two checks at once: an older look applied after a newer one changes nothing.
                    if (self::stale($metadata, $app, $path)) {
                        continue;
                    }
                    // Deleted and made again: none of its versions is the one deployed, so any is newer.
                    if (isset($app['created'][$path], $metadata['created']) && $metadata['created'] !== $app['created'][$path]) {
                        [$app['versions'][$path], $app['created'][$path], $version] = [0, $metadata['created'], 0];
                        unset($app['newer'][$path]);
                    }
                    $current = $metadata['version'];
                    // Its newest version can't be read: said once, and deploying again would fail until one can.
                    if (! $metadata['readable']) {
                        unset($app['newer'][$path]);
                        if (($app['gone'][$path] ?? null) !== $current) {
                            $gone[] = $path;
                            $app['gone'][$path] = $current;
                        }

                        continue;
                    }
                    unset($app['gone'][$path]);
                    if ($current <= $version) {
                        unset($app['newer'][$path]);
                    } elseif ($current !== ($app['newer'][$path] ?? null)) {
                        if ($current > ($app['newer'][$path] ?? $version)) {
                            $grown[] = $path;
                        }
                        $app['newer'][$path] = $current;
                    }
                }
                if (($app['gone'] ?? []) === []) {
                    unset($app['gone']);
                }
                $apps[$key] = $app;
                if ($grown !== []) {
                    $changed[] = [$machine, $app, $grown, null];
                } elseif (($wasGone || isset($app['waiting'])) && ! isset($app['gone']) && $app['newer'] !== [] && self::automatic($machine, $app['service'])) {
                    // Readable again, with a change it couldn't be deployed again for then, or one still waiting
                    // because the app was deploying: tried now, and kept waiting while the app is busy.
                    $changed[] = [$machine, $app, array_keys($app['newer']), $key];
                }
                if ($gone !== []) {
                    $unreadable[] = [$machine, $app, $gone];
                }
                $waiting += $app['newer'] === [] ? 0 : 1;
            }

            return $apps;
        });

        // `newer` is kept already, so a change one app can't say is reported, never left to stop the others'.
        foreach ($changed as [$machine, $app, $grown, $resumed]) {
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
                if ($resumed !== null) {
                    $busy = ($meta['redeploy'] ?? null) === 'deploying';
                    self::change($integration->id, function (array $apps) use ($resumed, $app, $busy): array {
                        if (isset($apps[$resumed]) && $apps[$resumed]['job'] === $app['job']) {
                            if ($busy) {
                                $apps[$resumed]['waiting'] = true;
                            } else {
                                unset($apps[$resumed]['waiting']);
                            }
                        }

                        return $apps;
                    });
                    // Said once while it waits for the app.
                    if ($busy && isset($app['waiting'])) {
                        continue;
                    }
                }
                Activity::system($integration->workspace_id, 'secret.changed', $app['service'], $machine, $meta);
            } catch (Throwable $e) {
                report($e);
            }
        }
        foreach ($unreadable as [$machine, $app, $gone]) {
            try {
                Activity::system($integration->workspace_id, 'secret.unreadable', $app['service'], $machine, ['integration' => $integration->id, 'account' => $integration->label, 'secrets' => $gone]);
            } catch (Throwable $e) {
                report($e);
            }
        }
        // Secrets deployed apps read that can't be checked any more (lost read on their metadata, or OpenBao
        // didn't answer): changes to them go unnoticed, so it's said, once a day per account.
        if ($unknown !== [] && Cache::add('openbao:unchecked:'.$integration->id, true, now()->addDay())) {
            Activity::system($integration->workspace_id, 'secret.unchecked', $integration->label, null, ['integration' => $integration->id, 'secrets' => array_keys($unknown)]);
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
     * than it was deployed with, the ones that can't be read there any
     * more, and whether it deploys again by itself. The secrets only when
     * what's kept is for $live, the job that's live, since after a rollback
     * or a newer deploy it's about another release. Null for an app with no
     * setting that points at OpenBao.
     *
     * @param  array<array-key, mixed>  $env  the live deploy's settings
     * @return array{newer: list<string>, gone: list<string>, account: string|null, automatic: bool}|null
     */
    public static function forApp(Machine $machine, string $service, array $env, ?string $live = null): ?array
    {
        try {
            if (SecretReferences::in($env) === []) {
                return null;
            }
        } catch (RuntimeException) {
            return null;
        }
        $newer = [];
        $gone = [];
        $account = null;
        $accounts = Integration::query()->where('workspace_id', $machine->workspace_id)->where('provider', 'openbao')->orderBy('id')->get();
        foreach ($accounts as $integration) {
            $app = self::apps($integration)[$machine->id.':'.$service] ?? null;
            if ($app !== null) {
                $account = $integration->label;
                if ($live === null || $app['job'] === $live) {
                    [$newer, $gone] = [array_keys($app['newer']), array_keys($app['gone'] ?? [])];
                }
            }
        }

        return ['newer' => $newer, 'gone' => $gone, 'account' => $account, 'automatic' => self::automatic($machine, $service)];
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
        // OpenBao would turn its read down, so the deploy would only fail: not until there's a version to read.
        if (($app['gone'] ?? []) !== []) {
            return 'unreadable';
        }
        $job = $app['job'] === null ? null : DaemonJob::query()->where('machine_id', $machine->id)->find($app['job']);
        if ($job === null || ! $job->isRetryable()) {
            return 'not_retryable';
        }
        // Not next to another deploy, and only what's live now: sending an older deploy again would undo a newer one or a rollback.
        $blocked = function () use ($machine, $app, $job): ?string {
            if (AppDeploys::busy($machine, $app['service']) !== null) {
                return 'deploying';
            }
            $live = AppNodes::liveJob($machine, $app['service']);

            return $live?->id === $job->id ? null : ($live?->kind === 'rollback' ? 'rolled_back' : 'newer_live');
        };
        if (($reason = $blocked()) !== null) {
            return $reason;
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
            // Asked again with the app's lock held (DaemonJobQueue::admitted()), so a deploy or rollback started
            // since is seen, and none starts until this one is on its way.
            $queue->retry($job, $user, self::TRIGGER, $blocked);
        } catch (RuntimeException $e) {
            return $e->getMessage() === DaemonJobQueue::ADMISSION_BUSY ? 'deploying' : $e->getMessage();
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
                // created and gone only when there are any, as a deploy keeps them.
                $out[(string) $key] = array_filter([
                    'machine' => $app['machine'],
                    'service' => $app['service'],
                    'job' => is_string($app['job'] ?? null) ? $app['job'] : null,
                    'versions' => self::versions($app['versions'] ?? null),
                    'created' => self::created($app['created'] ?? null),
                    'newer' => self::versions($app['newer'] ?? null),
                    'gone' => self::versions($app['gone'] ?? null),
                    'waiting' => ($app['waiting'] ?? null) === true ? true : [],
                ], fn (mixed $value, string $field) => ! in_array($field, ['created', 'gone', 'waiting'], true) || $value !== [], ARRAY_FILTER_USE_BOTH);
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

    /** @return array<string, string> secret path to when it was made, from whatever was kept */
    private static function created(mixed $kept): array
    {
        return array_filter(is_array($kept) ? array_map(fn (mixed $time) => is_string($time) ? $time : '', $kept) : [], fn (string $time) => $time !== '');
    }
}
