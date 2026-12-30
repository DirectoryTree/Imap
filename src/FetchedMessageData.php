<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Connection\Responses\Data\Data;
use DirectoryTree\Imap\Connection\Responses\Data\ListData;
use DirectoryTree\Imap\Connection\Responses\Data\ResponseCodeData;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Tokens\EmailAddress;
use DirectoryTree\Imap\Connection\Tokens\Literal;
use DirectoryTree\Imap\Connection\Tokens\Nil;
use DirectoryTree\Imap\Connection\Tokens\Token;
use DirectoryTree\Imap\Enums\ImapResponseType;
use DirectoryTree\Imap\Exceptions\RuntimeException;
use DirectoryTree\Imap\Support\FetchItemKey;

class FetchedMessageData
{
    /**
     * Normalize the fetched attributes and record the leading sequence number or UID.
     */
    public function __construct(
        protected array $attributes = [],
        protected ?int $sequenceNumber = null,
        protected ?int $uid = null,
    ) {
        $normalized = [];

        foreach ($attributes as $key => $value) {
            $key = FetchItemKey::normalize($key);

            $normalized[$key] = $this->castAttribute($key, $value);
        }

        $this->attributes = $normalized;
    }

    /**
     * Create message data from a FETCH or UIDFETCH response.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9586#section-3.3
     */
    public static function fromResponse(UntaggedResponse $response): static
    {
        $data = $response->tokenAt(3);

        if (! $data instanceof ListData) {
            throw new RuntimeException(sprintf(
                'Expected instance of %s at index 3 in %s response, got %s',
                ListData::class,
                $response->name(),
                get_debug_type($data)
            ));
        }

        $message = $response->is(ImapResponseType::UidFetch)
            ? new static(uid: $response->number())
            : new static(sequenceNumber: $response->number());

        $tokens = $data->tokens();

        for ($index = 0; $index < count($tokens);) {
            $key = strtoupper($tokens[$index++]->value());

            $section = null;

            // Section specifiers and partial offsets belong to the attribute
            // name, not its value. Keep them so multiple sections can coexist.
            if (
                in_array($key, ['BODY', 'BINARY', 'BINARY.SIZE'])
                && ($tokens[$index] ?? null) instanceof ResponseCodeData
            ) {
                $section = $tokens[$index++];

                $key = FetchItemKey::fromSection($key, $section);

                if (($tokens[$index] ?? null) instanceof EmailAddress) {
                    $key .= (string) $tokens[$index++];
                }
            }

            $value = $tokens[$index++];

            // Differently ordered header lists share a key, so keep the latest value, including NIL.
            if (! array_key_exists($key, $message->attributes) || FetchItemKey::isHeaderFieldList($section)) {
                $message->attributes[$key] = $message->castAttribute($key, $value);
            }
        }

        return $message;
    }

    /**
     * Determine if an attribute was returned, including an explicit NIL value.
     */
    public function has(FetchItemInterface|string $key): bool
    {
        return array_key_exists(FetchItemKey::normalize($key), $this->attributes);
    }

    /**
     * Get an attribute as a PHP value.
     */
    public function get(FetchItemInterface|string $key, mixed $default = null): mixed
    {
        $key = FetchItemKey::normalize($key);

        return array_key_exists($key, $this->attributes)
            ? $this->value($this->attributes[$key])
            : $default;
    }

    /**
     * Get a string attribute as a rewound stream, or null if missing or NIL.
     *
     * @return resource|null
     */
    public function stream(FetchItemInterface|string $key): mixed
    {
        $value = $this->attributes[FetchItemKey::normalize($key)] ?? null;

        if ($value instanceof Literal) {
            return $value->stream();
        }

        // Servers can send short sections as quoted strings.
        if ($value instanceof Token) {
            $value = $value->value();
        }

        return is_string($value) ? (new Literal($value))->stream() : null;
    }

    /**
     * Keep the requested attributes and the leading sequence number or UID.
     */
    public function only(FetchItemInterface|string ...$keys): static
    {
        $keys = array_map(FetchItemKey::normalize(...), $keys);

        $copy = clone $this;
        $copy->attributes = array_intersect_key($this->attributes, array_flip($keys));

        return $copy;
    }

    /**
     * Create a copy containing the given attributes, leaving omitted values intact.
     */
    public function merge(self|array $attributes): static
    {
        $data = is_array($attributes) ? new static($attributes) : $attributes;

        $merged = clone $this;
        $merged->uid = $data->uid ?? $this->uid;
        $merged->sequenceNumber = $data->sequenceNumber ?? $this->sequenceNumber;
        $merged->attributes = array_replace($this->attributes, $data->attributes);

        return $merged;
    }

    /**
     * Get the message sequence number.
     */
    public function sequenceNumber(): ?int
    {
        return $this->sequenceNumber;
    }

    /**
     * Get the leading UID from UIDFETCH or the UID attribute from FETCH.
     */
    public function uid(): ?int
    {
        return $this->uid ?? $this->get('UID');
    }

    /**
     * Get the message flags.
     */
    public function flags(): array
    {
        return $this->get('FLAGS') ?? [];
    }

    /**
     * Get the message headers.
     */
    public function head(): string
    {
        return $this->get('BODY[HEADER]') ?? '';
    }

    /**
     * Get the message text body.
     */
    public function body(): string
    {
        return $this->get('BODY[TEXT]') ?? '';
    }

    /**
     * Determine if the message headers and text body are identical.
     */
    public function hasSameContentAs(self $other): bool
    {
        return $this->head() === $other->head()
            && $this->body() === $other->body();
    }

    /**
     * Get the message size in bytes.
     */
    public function size(): ?int
    {
        return $this->get('RFC822.SIZE');
    }

    /**
     * Get the message body structure tokens.
     */
    public function bodyStructure(): ?ListData
    {
        $structure = $this->attributes['BODYSTRUCTURE'] ?? null;

        return $structure instanceof ListData ? $structure : null;
    }

    /**
     * Get the message modification sequence.
     */
    public function modSequence(): ?int
    {
        return $this->get('MODSEQ')[0] ?? null;
    }

    /**
     * Get the returned attributes as PHP values indexed by normalized keys.
     */
    public function toArray(): array
    {
        return array_map($this->value(...), $this->attributes);
    }

    /**
     * Cast known numeric attributes while preserving extension values.
     */
    protected function castAttribute(string $key, mixed $value): mixed
    {
        return match (true) {
            is_null($value), $value instanceof Nil => null,
            $key === 'UID', $key === 'RFC822.SIZE', str_starts_with($key, 'BINARY.SIZE[') => (int) $this->value($value),
            $key === 'MODSEQ' => array_map('intval', (array) $this->value($value)),
            default => $value,
        };
    }

    /**
     * Convert protocol tokens to PHP values without losing nested lists or NIL.
     */
    protected function value(mixed $value): mixed
    {
        return match (true) {
            $value instanceof Nil => null,
            $value instanceof Data => array_map($this->value(...), $value->tokens()),
            $value instanceof Token => $value->value(),
            is_array($value) => array_map($this->value(...), $value),
            default => $value,
        };
    }
}
