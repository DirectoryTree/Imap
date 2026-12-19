<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Connection\Responses\Response;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Tokens\Token;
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
     * The mailbox capabilities.
     *
     * @var array<string, Capability>
     */
    protected array $items;

    /**
     * Constructor.
     *
     * @param  array<string, Capability>  $items
     */
    protected function __construct(array $items)
    {
        $this->items = $items;
    }

    /**
     * Create a capability collection from the given items.
     */
    public static function from(Capability ...$capabilities): static
    {
        $items = [];

        foreach ($capabilities as $capability) {
            $items[$capability->name()] = $capability;
        }

        return new static($items);
    }

    /**
     * Read an untagged CAPABILITY response or a [CAPABILITY ...] response code.
     */
    public static function fromResponse(Response $response): ?static
    {
        $code = $response->code();

        if ($response instanceof UntaggedResponse && $response->name() === 'CAPABILITY') {
            $tokens = $response->data();
        } elseif ($code?->name() === 'CAPABILITY') {
            $tokens = $code->tokensAfter(1);
        } else {
            return null;
        }

        return static::from(...array_map(
            fn (Token $token): Capability => Capability::make($token->value),
            $tokens,
        ));
    }

    /**
     * Get the capability items.
     *
     * @return array<string, Capability>
     */
    public function items(): array
    {
        return $this->items;
    }

    /**
     * Get the names of all advertised capabilities.
     */
    public function all(): array
    {
        return array_keys($this->items);
    }

    /**
     * Determine if the server advertised the exact capability.
     */
    public function has(string $capability): bool
    {
        return isset($this->items[strtoupper($capability)]);
    }

    /**
     * Determine if the capability is supported.
     */
    public function supports(string $capability): bool
    {
        return (bool) $this->find($capability)
            || $this->supportsImplicitly($capability);
    }

    /**
     * Ensure the server supports the required capability.
     *
     * @throws ImapCapabilityException
     */
    public function require(string $capability): void
    {
        if (! $this->supports($capability)) {
            throw new ImapCapabilityException("The IMAP server does not support the [$capability] capability.");
        }
    }

    /**
     * Dual-version servers remain in rev1 mode until rev2 is enabled.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#appendix-A
     */
    public function usesImap4Rev2(): bool
    {
        return $this->enabled('IMAP4REV2')
            || ($this->has('IMAP4REV2') && ! $this->has('IMAP4REV1'));
    }

    /**
     * Determine if the current session uses UTF-8.
     *
     * @see https://www.rfc-editor.org/rfc/rfc6855#section-3
     */
    public function usesUtf8(): bool
    {
        return $this->enabled('UTF8=ACCEPT') || $this->usesImap4Rev2();
    }

    /**
     * Determine if the capability was explicitly enabled.
     */
    public function enabled(string $capability): bool
    {
        return ($this->items[strtoupper($capability)] ?? null)?->enabled() ?? false;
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

        foreach (array_unique(array_map('strtoupper', $capabilities)) as $capability) {
            if (! $this->has($capability)) {
                throw new ImapCapabilityException(
                    "Unable to enable capability [$capability]. IMAP server does not support it."
                );
            }

            if (! $this->enabled($capability)) {
                $requested[] = $capability;
            }
        }

        return $requested;
    }

    /**
     * Determine if the IMAP version or another extension implies support.
     *
     * @see https://www.rfc-editor.org/rfc/rfc7162#section-3.2.2
     */
    protected function supportsImplicitly(string $capability): bool
    {
        $capability = strtoupper($capability);

        if ($capability === 'CONDSTORE') {
            return $this->has('QRESYNC');
        }

        return $this->usesImap4Rev2()
            && in_array($capability, static::IMAP4REV2_CAPABILITIES, true);
    }

    /**
     * Find a supported capability.
     */
    protected function find(string $capability): ?Capability
    {
        foreach ($this->items as $item) {
            if ($item->matches($capability)) {
                return $item;
            }
        }

        return null;
    }
}
