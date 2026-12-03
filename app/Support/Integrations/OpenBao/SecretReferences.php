<?php

namespace App\Support\Integrations\OpenBao;

use App\Models\Integration;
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

    /** How long a machine has to unwrap a token, in seconds: it does so as the deploy starts. */
    public const int WRAP_TTL = 600;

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
     * @return array{env: array<array-key, mixed>, secrets: array<string, mixed>|null, read?: array{integration: int, account: string, secrets: list<string>, settings: list<string>, versions: array<string, int|null>}}
     *
     * `read` says what was asked for, for the activity log: the account, the
     * secrets' paths, the settings' names and, on a version 2 mount, each
     * secret's version at that moment. Never a value or a token.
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

        $wraps = [];
        $versions = [];
        try {
            [$client, $signedIn] = self::signIn($integration);
            try {
                foreach ($bySecret as $path => $settings) {
                    // The version first: one written between the two reads is then newer than the one noted, so it's noticed, never missed.
                    if ($kv === 2) {
                        $versions[self::secretPath($mount, $kv, $path)] = self::versionOf($client, $mount, $path);
                    }
                    $wraps[] = ['token' => $this->wrap($client, $path, array_keys($settings)), 'env' => $settings];
                }
            } finally {
                // A wrapping token doesn't hang off the one that asked for it, so giving that back keeps them.
                if ($signedIn) {
                    $client->revokeSelf();
                }
            }
        } catch (IntegrationFailed $e) {
            throw new RuntimeException(self::say('The secrets for this deploy couldn’t be fetched from OpenBao (:label). :reason', ['label' => $integration->label, 'reason' => $e->getMessage()]), previous: $e);
        }

        return [
            'env' => array_diff_key($env, $references),
            'secrets' => array_filter(['address' => $address, 'namespace' => $namespace, 'kv' => $kv, 'wraps' => $wraps], fn (mixed $value) => $value !== null),
            'read' => [
                'integration' => $integration->id,
                'account' => $integration->label,
                'secrets' => array_values(array_unique(array_map(fn (string $path) => self::secretPath($mount, $kv, $path), array_keys($bySecret)))),
                'settings' => array_keys($references),
                'versions' => $versions,
            ],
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
     *
     * @throws IntegrationFailed
     */
    private function wrap(OpenBaoClient $client, string $path, array $settings): string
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
     * A client signed in as the account, and whether its token was made for
     * this (an AppRole login) and should be given back when done.
     *
     * @return array{0: OpenBaoClient, 1: bool}
     *
     * @throws IntegrationFailed
     */
    public static function signIn(Integration $integration): array
    {
        $meta = $integration->meta ?? [];
        $namespace = is_string($meta['namespace'] ?? null) && $meta['namespace'] !== '' ? $meta['namespace'] : null;
        $client = new OpenBaoClient((string) ($meta['address'] ?? $integration->credential('url')), '', $namespace);
        $roleId = $integration->credential('role_id');
        if ($roleId === '') {
            return [$client->withToken($integration->credential('secret')), false];
        }
        $login = $client->login($roleId, $integration->credential('secret'), $integration->credential('auth_mount') ?: OpenBaoProvider::DEFAULT_AUTH_MOUNT);

        return [$client->withToken($login['token']), true];
    }

    /** A secret's path as people write it, from its API path: on a version 2 mount secret/data/shop is secret/shop. */
    public static function secretPath(string $mount, int $kv, string $apiPath): string
    {
        $secret = substr($apiPath, strlen($mount) + 1);

        return $mount.'/'.($kv === 2 && str_starts_with($secret, 'data/') ? substr($secret, 5) : $secret);
    }

    /**
     * A secret's newest version on a version 2 mount, or null when it can't
     * be told (the sign-in can't read metadata, or OpenBao didn't answer):
     * knowing it is never worth failing a deploy for.
     *
     * @param  string  $path  the secret as people write it or its API path
     */
    public static function versionOf(OpenBaoClient $client, string $mount, string $path): ?int
    {
        try {
            return $client->version($mount.'/metadata/'.substr(self::secretPath($mount, 2, $path), strlen($mount) + 1));
        } catch (IntegrationFailed) {
            return null;
        }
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
