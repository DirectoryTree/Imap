<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Connection\Responses\Data\Data;
use DirectoryTree\Imap\Connection\Responses\Data\ListData;
use DirectoryTree\Imap\Connection\Responses\Data\ResponseCodeData;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Tokens\EmailAddress;
use DirectoryTree\Imap\Connection\Tokens\Nil;
use DirectoryTree\Imap\Connection\Tokens\Token;
use DirectoryTree\Imap\Exceptions\RuntimeException;
use LogicException;

class FetchedMessageData
{
    /**
     * The original response keys for header sections, indexed by field set.
     *
     * @var array<string, string>
     */
    protected array $headerKeys = [];

    /**
     * Normalize the fetched attributes and record the message sequence number.
     */
    public function __construct(
        protected array $attributes = [],
        protected ?int $sequenceNumber = null,
    ) {
        $normalized = [];

        foreach ($attributes as $key => $value) {
            $key = $this->responseKey($key);

            if ($header = $this->headerKey($key)) {
                $this->headerKeys[$header] ??= $key;
                $key = $header;
            }

            $normalized[$key] = $this->castAttribute($key, $value);
        }

        $this->attributes = $normalized;
    }

    /**
     * Create message data from an IMAP FETCH response.
     */
    public static function fromResponse(UntaggedResponse $response): static
    {
        $data = $response->tokenAt(3);

        if (! $data instanceof ListData) {
            throw new RuntimeException(sprintf(
                'Expected instance of %s at index 3 in FETCH response, got %s',
                ListData::class,
                get_debug_type($data)
            ));
        }

        $tokens = $data->tokens();

        $attributes = [];

        for ($index = 0; $index < count($tokens);) {
            $key = strtoupper($tokens[$index++]->value);

            // Section specifiers and partial offsets belong to the attribute
            // name, not its value. Keep them so multiple sections can coexist.
            if (
                in_array($key, ['BODY', 'BINARY', 'BINARY.SIZE'])
                && ($tokens[$index] ?? null) instanceof ResponseCodeData
            ) {
                $key .= strtoupper((string) $tokens[$index++]);

                if (($tokens[$index] ?? null) instanceof EmailAddress) {
                    $key .= (string) $tokens[$index++];
                }
            }

            $attributes[$key] ??= $tokens[$index];
            $index++;
        }

        return new static(
            $attributes,
            sequenceNumber: $response->number(),
        );
    }

    /**
     * Determine if an attribute was returned, including an explicit NIL value.
     */
    public function has(FetchItemInterface|string $key): bool
    {
        return array_key_exists($this->normalizeKey($key), $this->attributes);
    }

    /**
     * Get an attribute as a PHP value.
     */
    public function get(FetchItemInterface|string $key, mixed $default = null): mixed
    {
        $key = $this->normalizeKey($key);

        return array_key_exists($key, $this->attributes)
            ? $this->value($this->attributes[$key])
            : $default;
    }

    /**
     * Keep only the requested attributes and the message sequence number.
     */
    public function only(FetchItemInterface|string ...$keys): static
    {
        $keys = array_map($this->normalizeKey(...), $keys);

        $copy = clone $this;
        $copy->attributes = array_intersect_key($this->attributes, array_flip($keys));
        $copy->headerKeys = array_intersect_key($this->headerKeys, $copy->attributes);

        return $copy;
    }

    /**
     * Create a copy containing the given attributes, leaving omitted values intact.
     */
    public function merge(array|self $attributes): static
    {
        $data = is_array($attributes) ? new static($attributes) : $attributes;

        $merged = clone $this;
        $merged->attributes = array_replace($this->attributes, $data->attributes);
        $merged->headerKeys += $data->headerKeys;
        $merged->sequenceNumber = $data->sequenceNumber ?? $this->sequenceNumber;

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
     * Get the message UID.
     *
     * @throws LogicException When the UID was not fetched.
     */
    public function uid(): int
    {
        return $this->get('UID') ?? throw new LogicException('The message UID was not fetched.');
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
     * Get all returned attributes as PHP values.
     */
    public function toArray(): array
    {
        $attributes = [];

        foreach ($this->attributes as $key => $value) {
            $attributes[$this->headerKeys[$key] ?? $key] = $this->value($value);
        }

        return $attributes;
    }

    /**
     * Get the lookup key shared by equivalent fetch items.
     */
    protected function normalizeKey(FetchItemInterface|string $key): string
    {
        $key = $this->responseKey($key);

        return $this->headerKey($key) ?? $key;
    }

    /**
     * Get a consistent key for a BODY section regardless of header quoting or order.
     */
    protected function headerKey(string $key): ?string
    {
        if (! str_contains($key, 'HEADER.FIELDS')
            || ! preg_match('/\A(BODY\[(?:\d+\.)*HEADER\.FIELDS(?:\.NOT)?) \((.+)\)\](<\d+>)?\z/s', $key, $matches)) {
            return null;
        }

        $fields = array_map(static fn (string $field): string => match (true) {
            str_starts_with($field, '"') => strtr(substr($field, 1, -1), ['\\"' => '"', '\\\\' => '\\']),
            str_contains($field, "\r\n") => explode("\r\n", $field, 2)[1],
            default => $field,
        }, explode(' ', $matches[2]));

        sort($fields, SORT_STRING);

        return $matches[1].' ('.implode(' ', array_unique($fields)).')]'.($matches[3] ?? '');
    }

    /**
     * Normalize a requested fetch item to its response form.
     */
    protected function responseKey(FetchItemInterface|string $key): string
    {
        $key = strtoupper($key instanceof FetchItemInterface ? $key->key() : $key);

        // Responses omit PEEK and the requested length, keeping only the offset.
        if (str_contains($key, '.PEEK[')) {
            $key = preg_replace('/^(BODY|BINARY)\.PEEK\[/', '$1[', $key);
        }

        if (str_starts_with($key, 'BODY[') || str_starts_with($key, 'BINARY[')) {
            return preg_replace('/<(\d+)\.\d+>$/', '<$1>', $key);
        }

        return $key;
    }

    /**
     * Cast known numeric attributes while preserving extension values.
     */
    protected function castAttribute(string $key, mixed $value): mixed
    {
        return match (true) {
            is_null($value), $value instanceof Nil => null,
            $key === 'UID', $key === 'RFC822.SIZE', str_starts_with($key, 'BINARY.SIZE[') => (int) $this->value($value),
            $key === 'MODSEQ' => array_map('intval', $this->value($value)),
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
            $value instanceof Token => $value->value,
            is_array($value) => array_map($this->value(...), $value),
            default => $value,
        };
    }
}
