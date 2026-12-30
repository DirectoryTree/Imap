<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Connection\Responses\Response;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Tokens\Token;
use DirectoryTree\Imap\Enums\ImapResponseCode;
use DirectoryTree\Imap\Enums\ImapResponseType;
use DirectoryTree\Imap\Exceptions\ImapCapabilityException;

readonly class Capabilities
{
    /**
     * The capabilities fully incorporated into IMAP4rev2.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#appendix-E
     */
    protected const IMAP4REV2_CAPABILITIES = [
        'IDLE',
        'MOVE',
        'ENABLE',
        'ESEARCH',
        'SASL-IR',
        'UIDPLUS',
        'LITERAL-',
        'UNSELECT',
        'NAMESPACE',
        'SEARCHRES',
        'LIST-STATUS',
        'STATUS=SIZE',
    ];

    /**
     * @param  array<array-key, string>|null  $advertised
     * @param  array<array-key, string>  $enabled
     */
    protected function __construct(
        protected ?array $advertised,
        protected array $enabled = [],
    ) {}

    /**
     * Start with an unknown list until the server sends its capabilities.
     */
    public static function unknown(): static
    {
        return new static(null);
    }

    /**
     * Create a snapshot from the names advertised by the server.
     */
    public static function from(string ...$capabilities): static
    {
        return new static(static::keyByName($capabilities));
    }

    /**
     * Read an untagged CAPABILITY response or a [CAPABILITY ...] response code.
     */
    public static function fromResponse(Response $response): static
    {
        $code = $response->code();

        if ($response instanceof UntaggedResponse && $response->is(ImapResponseType::Capability)) {
            $tokens = $response->data();
        } elseif ($code?->is(ImapResponseCode::Capability)) {
            $tokens = $code->tokensAfter(1);
        } else {
            return static::unknown();
        }

        return static::from(...array_map(fn (Token $token) => $token->value(), $tokens));
    }

    /**
     * Get the names advertised by the server.
     *
     * @return list<string>
     */
    public function advertised(): array
    {
        return array_values($this->advertised ?? []);
    }

    /**
     * Get the extensions the server has enabled on this connection.
     *
     * @return list<string>
     */
    public function enabled(): array
    {
        return array_values($this->enabled);
    }

    /**
     * Determine whether the server has supplied a capability list.
     */
    public function isKnown(): bool
    {
        return $this->advertised !== null;
    }

    /**
     * Determine whether the server advertised the exact capability.
     */
    public function isAdvertised(string $capability): bool
    {
        return isset($this->advertised[strtoupper($capability)]);
    }

    /**
     * Determine whether the server explicitly enabled the capability.
     */
    public function isEnabled(string $capability): bool
    {
        return isset($this->enabled[strtoupper($capability)]);
    }

    /**
     * Determine whether the server supports the capability, including implied support.
     */
    public function isSupported(string $capability): bool
    {
        $capability = strtoupper($capability);

        foreach (($this->advertised ?? []) + $this->enabled as $name) {
            if ($name === $capability || str_starts_with($name, "{$capability}=")) {
                return true;
            }
        }

        return $this->isImplicitlySupported($capability);
    }

    /**
     * Require server support or explicit enablement on this connection.
     *
     * @throws ImapCapabilityException
     */
    public function require(string $capability, bool $enabled = false): void
    {
        if ($enabled && ! $this->isEnabled($capability)) {
            throw new ImapCapabilityException("The IMAP server has not enabled [$capability] on this connection.");
        }

        if (! $enabled && ! $this->isSupported($capability)) {
            throw new ImapCapabilityException("The IMAP server does not support the [$capability] capability.");
        }
    }

    /**
     * Replace the advertised list without losing enabled extensions.
     */
    public function withAdvertised(string ...$capabilities): static
    {
        return new static(static::keyByName($capabilities), $this->enabled);
    }

    /**
     * Forget the advertised list without losing enabled extensions.
     */
    public function withoutAdvertised(): static
    {
        return new static(null, $this->enabled);
    }

    /**
     * Remember the extensions confirmed by the server for this connection.
     */
    public function withEnabled(string ...$capabilities): static
    {
        return new static($this->advertised, $this->enabled + static::keyByName($capabilities));
    }

    /**
     * Get the requested capabilities that still need to be enabled.
     *
     * @return list<string>
     *
     * @throws ImapCapabilityException
     */
    public function toEnable(string ...$capabilities): array
    {
        $requested = [];

        foreach (static::keyByName($capabilities) as $capability) {
            if ($this->isEnabled($capability)) {
                continue;
            }

            if (! $this->isAdvertised($capability) && ! $this->isEnablementImplied($capability)) {
                throw new ImapCapabilityException(
                    "Unable to enable capability [$capability]. The IMAP server did not advertise it."
                );
            }

            $requested[] = $capability;
        }

        return $requested;
    }

    /**
     * Determine whether the current session uses IMAP4rev2.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#appendix-A
     */
    public function usesImap4Rev2(): bool
    {
        return $this->isEnabled('IMAP4REV2')
            || ($this->isAdvertised('IMAP4REV2') && ! $this->isAdvertised('IMAP4REV1'));
    }

    /**
     * Determine if the current session uses UTF-8.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9755#section-3
     */
    public function usesUtf8(): bool
    {
        return $this->isEnabled('UTF8=ACCEPT') || $this->usesImap4Rev2();
    }

    /**
     * Index unique capability names in the order they were received.
     *
     * @param  array<string>  $capabilities
     * @return array<array-key, string>
     */
    protected static function keyByName(array $capabilities): array
    {
        $names = array_map('strtoupper', $capabilities);

        return array_combine($names, $names);
    }

    /**
     * Determine if the IMAP version or another extension implies support.
     *
     * @see https://www.rfc-editor.org/rfc/rfc7162#section-3.2.2
     */
    protected function isImplicitlySupported(string $capability): bool
    {
        if ($this->usesImap4Rev2() && in_array($capability, static::IMAP4REV2_CAPABILITIES, true)) {
            return true;
        }

        return match ($capability) {
            'CONDSTORE' => $this->isAdvertised('QRESYNC') || $this->isEnabled('QRESYNC'),
            'LITERAL-' => $this->isAdvertised('LITERAL+') || $this->isEnabled('LITERAL+'),
            default => $this->isEnablementImplied($capability),
        };
    }

    /**
     * Determine whether another advertised capability allows us to request this one with ENABLE.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9755#section-7
     */
    protected function isEnablementImplied(string $capability): bool
    {
        return $capability === 'UTF8=ACCEPT' && $this->isAdvertised('UTF8=ONLY');
    }
}
