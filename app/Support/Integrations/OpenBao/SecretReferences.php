<?php

namespace App\Support\Integrations\OpenBao;

use App\Models\Activity;
use App\Models\Integration;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Integrations\IntegrationFailed;
use RuntimeException;

/**
 * Settings that point at a secret in the workspace's OpenBao instead of
 * holding a value: `bao://secret/shop#DB_PASSWORD` is the key DB_PASSWORD of
 * the secret shop in the mount secret.
 *
 * ServerOS never reads the value. As a deploy is sent, each secret is asked
 * for wrapped (OpenBaoClient::wrapped), which gives a single-use token, and
 * the machine's daemon unwraps it. Only the reference is ever stored.
 */
final class SecretReferences
{
    public const string SCHEME = 'bao://';

    /**
     * How long a machine has to unwrap a token, in seconds: it does so as
     * the deploy starts, and one that waited longer fails there, to be
     * deployed again for fresh tokens.
     */
    public const int WRAP_TTL = 600;

    /** The daemon's event for a token OpenBao turned down before it ran out: something else unwrapped it first. */
    public const string TOKEN_USED = 'secret_token_used';

    private const string PATH = '/^[A-Za-z0-9][A-Za-z0-9_.-]*(?:\/[A-Za-z0-9][A-Za-z0-9_.-]*)+$/';

    private const string KEY = '/^[A-Za-z0-9_.-]+$/';

    /**
     * The settings in $env that are references, by name.
     *
     * @param  array<array-key, mixed>  $env
     * @return array<string, array{path: string, key: string}>
     *
     * @throws RuntimeException when one starts with bao:// and isn't a reference
     */
    public static function in(array $env): array
    {
        $found = [];
        foreach ($env as $name => $value) {
            if (! is_string($value) || ! str_starts_with($value, self::SCHEME)) {
                continue;
            }
            [$path, $key] = array_pad(explode('#', substr($value, strlen(self::SCHEME)), 2), 2, '');
            $path = trim($path, '/');
            if (preg_match(self::PATH, $path) !== 1 || preg_match(self::KEY, $key) !== 1) {
                throw new RuntimeException(self::say(':name isn’t a secret reference ServerOS can read. Write it like bao://secret/shop#DB_PASSWORD: the mount, the secret, then the key.', ['name' => (string) $name]));
            }
            $found[(string) $name] = ['path' => $path, 'key' => $key];
        }

        return $found;
    }

    /**
     * $env without its references, and what the daemon needs to fetch them:
     * the deploy job's `secrets`, or null when there are none.
     *
     * @param  array<array-key, mixed>  $env
     * @return array{env: array<array-key, mixed>, secrets: array<string, mixed>|null}
     *
     * @throws RuntimeException in words for the person deploying
     */
    public function forDeploy(Workspace $workspace, array $env): array
    {
        $references = self::in($env);
        if ($references === []) {
            return ['env' => $env, 'secrets' => null];
        }
        $integration = $this->account($workspace, $references);
        $meta = $integration->meta ?? [];
        $address = (string) ($meta['address'] ?? $integration->credential('url'));
        if (preg_match('#^https://[A-Za-z0-9.\-\[\]:]+$#', $address) !== 1) {
            throw new RuntimeException(self::say('Machines fetch secrets from OpenBao over https at its own address, and :address isn’t one. Connect it at an address like https://bao.example.com:8200.', ['address' => $address]));
        }
        $mount = (string) ($meta['mount'] ?? '');
        $kv = (int) ($meta['kv'] ?? 2) === 1 ? 1 : 2;
        $namespace = is_string($meta['namespace'] ?? null) && $meta['namespace'] !== '' ? $meta['namespace'] : null;

        // One token per secret, however many of its keys are used.
        $bySecret = [];
        foreach ($references as $name => $reference) {
            $bySecret[self::apiPath($mount, $kv, $reference['path'])][$name] = $reference['key'];
        }

        $client = new OpenBaoClient($address, '', $namespace);
        $roleId = $integration->credential('role_id');
        $wraps = [];
        try {
            $client = $roleId !== ''
                ? $client->withToken($client->login($roleId, $integration->credential('secret'), $integration->credential('auth_mount') ?: OpenBaoProvider::DEFAULT_AUTH_MOUNT)['token'])
                : $client->withToken($integration->credential('secret'));
            try {
                foreach ($bySecret as $path => $settings) {
                    $wrap = $this->wrap($client, $path, array_keys($settings));
                    $wraps[] = array_filter(['token' => $wrap['token'], 'expires_at' => $wrap['expires_at'], 'env' => $settings], fn (mixed $value) => $value !== null);
                }
            } finally {
                // A wrapping token doesn't hang off the one that asked for it, so giving that back keeps them.
                if ($roleId !== '') {
                    $client->revokeSelf();
                }
            }
        } catch (IntegrationFailed $e) {
            throw new RuntimeException(self::say('The secrets for this deploy couldn’t be fetched from OpenBao (:label). :reason', ['label' => $integration->label, 'reason' => $e->getMessage()]), previous: $e);
        }

        return [
            'env' => array_diff_key($env, $references),
            'secrets' => array_filter(['address' => $address, 'namespace' => $namespace, 'kv' => $kv, 'wraps' => $wraps], fn (mixed $value) => $value !== null),
        ];
    }

    /**
     * The one connected OpenBao whose mount every reference is in.
     *
     * @param  array<string, array{path: string, key: string}>  $references
     *
     * @throws RuntimeException
     */
    private function account(Workspace $workspace, array $references): Integration
    {
        /** @var array<int, Integration> $accounts */
        $accounts = $workspace->integrations()->where('provider', 'openbao')->orderBy('id')->get()->all();
        if ($accounts === []) {
            throw new RuntimeException(self::say(':name points at a secret in OpenBao, but this workspace has no OpenBao connected. Connect one in Integrations.', ['name' => (string) array_key_first($references)]));
        }
        $chosen = null;
        foreach ($references as $name => $reference) {
            $holding = array_values(array_filter($accounts, function (Integration $account) use ($reference) {
                $mount = (string) ($account->meta['mount'] ?? '');

                return $mount !== '' && str_starts_with($reference['path'], $mount.'/');
            }));
            if ($holding === []) {
                throw new RuntimeException(self::say(':name points at :path, which isn’t in the mount of a connected OpenBao. Start it with the mount, like bao://:mount/shop#KEY.', ['name' => $name, 'path' => $reference['path'], 'mount' => (string) ($accounts[0]->meta['mount'] ?? OpenBaoProvider::DEFAULT_MOUNT)]));
            }
            if (count($holding) > 1) {
                throw new RuntimeException(self::say(':name points at :path, and more than one connected OpenBao has that mount. Disconnect one, so it’s clear which is meant.', ['name' => $name, 'path' => $reference['path']]));
            }
            if ($chosen !== null && $chosen->id !== $holding[0]->id) {
                throw new RuntimeException('This app’s secret references point at more than one OpenBao. An app reads its secrets from one.');
            }
            $chosen = $holding[0];
        }
        assert($chosen !== null);

        return $chosen;
    }

    /**
     * @param  list<string>  $settings
     * @return array{token: string, expires_at: int|null}
     *
     * @throws IntegrationFailed
     */
    private function wrap(OpenBaoClient $client, string $path, array $settings): array
    {
        try {
            return $client->wrapped($path, self::WRAP_TTL);
        } catch (IntegrationFailed $e) {
            throw match (true) {
                $e->field !== null => $e,
                $e->status === 403 => new IntegrationFailed(self::say('Its sign-in can’t read the secret for :names. Give its policy read on :path.', ['names' => implode(', ', $settings), 'path' => $path]), IntegrationFailed::PERMISSION, 403),
                $e->status === 404 => new IntegrationFailed(self::say('It has no secret at :path, which :names points at.', ['names' => implode(', ', $settings), 'path' => $path]), IntegrationFailed::NOT_FOUND, 404),
                default => $e,
            };
        }
    }

    /**
     * A machine says OpenBao turned down one of a deploy's tokens before it
     * ran out, so something else unwrapped it first and may have read the
     * secret. The deploy failed on the machine; this puts it in the
     * activity log, naming the settings, never a value or a token.
     *
     * @param  array<array-key, mixed>  $event  the daemon's event: service, and data with host and settings
     */
    public static function tokenUsed(Machine $machine, array $event): void
    {
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        $settings = array_values(array_filter(
            array_map(fn (string $name) => mb_substr(trim($name), 0, 100), explode(',', is_string($data['settings'] ?? null) ? $data['settings'] : '')),
            fn (string $name) => $name !== '',
        ));
        Activity::system($machine->workspace_id, 'secret.token_used', is_string($event['service'] ?? null) ? $event['service'] : null, $machine, [
            'host' => is_string($data['host'] ?? null) ? mb_substr($data['host'], 0, 255) : null,
            'settings' => array_slice($settings, 0, 50),
        ]);
    }

    /** @param  array<string, string>  $replace */
    private static function say(string $text, array $replace): string
    {
        return strtr($text, array_combine(array_map(fn (string $key) => ':'.$key, array_keys($replace)), array_values($replace)));
    }

    /**
     * Where the API reads a secret: on a version 2 mount its data is under
     * data/, which a reference may leave out or spell out.
     */
    private static function apiPath(string $mount, int $kv, string $path): string
    {
        $secret = substr($path, strlen($mount) + 1);
        if ($kv === 2 && ! str_starts_with($secret, 'data/')) {
            $secret = 'data/'.$secret;
        }

        return $mount.'/'.$secret;
    }
}
