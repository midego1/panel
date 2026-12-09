<?php

namespace App\Support\Integrations\OpenBao;

use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Integration;

/**
 * Which version of the secrets its settings point at an app runs with. A
 * deploy notes each secret's version as it's sent (the secret.read
 * activity entry), and a deploy that succeeds makes those the versions the
 * app runs with. Only version numbers are read, never values.
 *
 * What an account's apps run with is kept in its settings under `apps`, by
 * machine and service: `job`, the deploy those came from, `versions`
 * (secret path to version), and `newer`, the secrets that have changed
 * since, each with the newest version seen. Every write to `apps` happens
 * with the account's row locked, reading it again first.
 *
 * @phpstan-type App array{machine: int, service: string, job: string|null, versions: array<string, int>, newer: array<string, int>}
 */
final class SecretRotation
{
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
            // changed for an app that no longer reads it, until its next deploy.
            if (($entry === null || $id !== $from) && ! array_key_exists($key, self::apps($account))) {
                continue;
            }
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

    /** Whether a deploy or rollback of the same app finished after $job, so what's live isn't $job any more. */
    private static function superseded(DaemonJob $job): bool
    {
        return DaemonJob::query()->where('machine_id', $job->machine_id)->where('service', $job->service)->whereIn('kind', ['deploy', 'rollback'])
            ->where('state', 'succeeded')->whereKeyNot($job->id)->where('finished_at', '>', $job->fromDateTime($job->finished_at ?? now()))->exists();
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
