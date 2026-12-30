<?php

namespace App\Support;

final class Brand
{
    public static function name(): string
    {
        return self::filled('name') ?? (string) config('app.name');
    }

    public static function docsUrl(): string
    {
        return rtrim(self::filled('docs_url') ?? 'https://docs.serveros.com', '/');
    }

    public static function emailLogo(): string
    {
        return asset(self::filled('email_logo') ?? 'images/email/logo.png');
    }

    public static function emailLogoInk(): string
    {
        return asset(self::filled('email_logo_ink') ?? 'images/email/logo-ink.png');
    }

    public static function markSvg(): string
    {
        $path = resource_path('js/components/dash/assets/serveros-mark.svg');

        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    public static function company(): ?string
    {
        return self::filled('company');
    }

    public static function signOff(): string
    {
        return self::company() ?? self::name();
    }

    public static function address(): ?string
    {
        return self::filled('address');
    }

    public static function website(): string
    {
        return self::filled('website') ?? (string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: config('app.url'));
    }

    public static function agentEmail(): string
    {
        $email = self::filled('agent_email') ?? 'agent@'.config('app.domain');

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false && preg_match('/^[A-Za-z0-9._%+@-]+$/', $email) === 1
            ? $email
            : 'agent@localhost';
    }

    /** @return array{company: string|null, terms: string|null, privacy: string|null, source: string|null, discord: string|null, roadmap: string|null} */
    public static function shared(): array
    {
        return [
            'company' => self::company(),
            'terms' => self::filled('terms_url'),
            'privacy' => self::filled('privacy_url'),
            'source' => self::filled('source_url'),
            'discord' => self::filled('discord_url'),
            'roadmap' => self::filled('roadmap_url'),
        ];
    }

    private static function filled(string $key): ?string
    {
        $value = config("serveros.brand.{$key}");

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
