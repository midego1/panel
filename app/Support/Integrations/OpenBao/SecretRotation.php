<?php

namespace App\Support\Integrations\OpenBao;

use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Integration;
use App\Models\Machine;
use App\Support\Integrations\IntegrationFailed;

/**
 * Whether an app runs with the newest version of the secrets its settings
 * point at. A deploy notes each secret's version as it's sent (the
 * secret.read activity entry), a deploy that succeeds makes those the
 * versions the app runs with, and a check every 15 minutes compares them
 * with OpenBao's metadata. Only version numbers are read, never values.
 *
 * What an account's apps run with is kept in its settings under `apps`, by
 * machine and service: `versions` (secret path to version), and `newer`,
 * the secrets that have changed since.
 */
final class SecretRotation
{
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
            $apps[$key] = ['machine' => $job->machine_id, 'service' => $job->service, 'versions' => $versions, 'newer' => []];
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
                Activity::system($integration->workspace_id, 'secret.changed', $app['service'], $machine, ['integration' => $integration->id, 'account' => $integration->label, 'secrets' => $newer]);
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

    /** @return array<string, array{machine: int, service: string, versions: array<string, int>, newer: list<string>}> */
    private static function apps(Integration $integration): array
    {
        $out = [];
        foreach ((array) $integration->setting('apps', []) as $key => $app) {
            if (is_array($app) && is_int($app['machine'] ?? null) && is_string($app['service'] ?? null)) {
                $out[(string) $key] = [
                    'machine' => $app['machine'],
                    'service' => $app['service'],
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

    /** @param  array<string, array{machine: int, service: string, versions: array<string, int>, newer: list<string>}>  $apps */
    private static function save(Integration $integration, array $apps): void
    {
        $integration->forceFill(['settings' => [...($integration->settings ?? []), 'apps' => $apps]])->save();
    }
}
