<?php

namespace App\Support\Updates;

/**
 * Where this build's panel versions and update images come from.
 *
 * The official image (and serveros.com) sets SERVEROS_UPDATE_SOURCE=official
 * and uses the values under serveros.updates.official. A fork built from
 * source leaves it empty: it shows its own version and offers no update. A
 * fork with its own releases sets a name and its own feed_url, image, repo
 * and script in config/serveros.php.
 */
final class UpdateSource
{
    public const string OFFICIAL = 'official';

    public static function name(): ?string
    {
        $name = config('serveros.updates.source');

        if (! is_string($name)) {
            return null;
        }
        $name = trim($name);

        return $name === '' ? null : $name;
    }

    public static function configured(): bool
    {
        return self::name() !== null;
    }

    public static function feedUrl(): ?string
    {
        $url = self::value('feed_url');

        return $url !== null && filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : null;
    }

    public static function image(): ?string
    {
        $image = self::value('image');

        return $image !== null && preg_match('/^[A-Za-z0-9._\/:-]+$/', $image) === 1 ? $image : null;
    }

    public static function repo(): ?string
    {
        $repo = self::value('repo');

        return $repo !== null && preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo) === 1 ? $repo : null;
    }

    public static function script(): ?string
    {
        $script = self::value('script');

        return $script !== null && filter_var($script, FILTER_VALIDATE_URL) !== false ? $script : null;
    }

    /**
     * What the server and the update panel need to know about the source.
     *
     * @return array{source: string|null, feed: string|null, image: string|null, repo: string|null, script: string|null}
     */
    public static function info(): array
    {
        return [
            'source' => self::name(),
            'feed' => self::feedUrl(),
            'image' => self::image(),
            'repo' => self::repo(),
            'script' => self::script(),
        ];
    }

    public static function fingerprint(): string
    {
        return hash('sha256', implode('|', [
            self::name() ?? '',
            self::feedUrl() ?? '',
            self::image() ?? '',
            self::repo() ?? '',
        ]));
    }

    private static function value(string $key): ?string
    {
        $name = self::name();
        if ($name === null) {
            return null;
        }

        $value = config("serveros.updates.{$key}");

        // Null is "not set": an official source falls back to its own
        // values. An empty string turns that one value off on purpose.
        if ($value === null && $name === self::OFFICIAL) {
            $value = config("serveros.updates.official.{$key}");
        }

        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
