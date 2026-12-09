<?php

namespace App\Support\Integrations;

use RuntimeException;

/**
 * A provider call that didn't work, with a message a person can act on.
 * The message is shown as it is, so the panel never puts a secret in it.
 * When it repeats the provider's own words, which can echo back what it was
 * sent, $plain has the panel's own: show that where a credential was just typed.
 */
final class IntegrationFailed extends RuntimeException
{
    public const string CREDENTIALS = 'credentials';

    public const string PERMISSION = 'permission';

    public const string NOT_FOUND = 'not_found';

    public const string RATE_LIMITED = 'rate_limited';

    public const string UNAVAILABLE = 'unavailable';

    public const string INVALID = 'invalid';

    public const string CONFLICT = 'conflict';

    /** An address ServerOS won't send credentials to, like OpenBao at http://. Nothing was sent, so the account's sign-in isn't in doubt. */
    public const string INSECURE = 'insecure';

    /** @param  string|null  $field  the connect field it's about, when it's one the person can fix */
    public function __construct(string $message, public readonly string $reason = self::INVALID, public readonly ?int $status = null, public readonly ?string $field = null, public readonly ?string $plain = null)
    {
        parent::__construct($message);
    }

    /** The panel's own words for a failure of this kind at $provider. */
    public static function plain(string $reason, string $provider): string
    {
        $text = match ($reason) {
            self::CREDENTIALS => ':provider turned the token down. Check it’s copied in full and hasn’t been deleted.',
            self::PERMISSION => ':provider says this token isn’t allowed to do that. Check its permissions.',
            self::NOT_FOUND => ':provider can’t find it. It may have been deleted there.',
            self::CONFLICT => ':provider is busy with something else on it. Try again in a minute.',
            self::RATE_LIMITED => ':provider is limiting requests from this account right now. Try again in a few minutes.',
            self::UNAVAILABLE => ':provider isn’t answering properly right now. Try again in a few minutes.',
            default => ':provider turned the request down.',
        };

        return is_string($line = __($text, ['provider' => $provider])) ? $line : str_replace(':provider', $provider, $text);
    }

    /** The message to show where a credential was just sent: never the provider's words. */
    public function safeMessage(): string
    {
        return $this->plain ?? $this->getMessage();
    }

    /** This failure, marked as repeating the provider's words, with $plain to show instead. */
    public function quoting(string $plain): self
    {
        return $this->plain !== null ? $this : new self($this->getMessage(), $this->reason, $this->status, $this->field, $plain);
    }

    public function refusedCredentials(): bool
    {
        return $this->reason === self::CREDENTIALS;
    }
}
