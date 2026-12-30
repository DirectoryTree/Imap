<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\Responses\Data\ListData;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Tokens\Token;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Enums\ImapResponseType;
use DirectoryTree\Imap\Support\SequenceSet;
use Generator;

/**
 * @see https://www.rfc-editor.org/rfc/rfc9051#section-7.3.4
 */
class SearchResult
{
    use HasMessageLimit;

    /**
     * Pair the matching search or sort response with the full set of server replies.
     */
    public function __construct(
        protected ?UntaggedResponse $response,
        protected ResponseCollection $responses,
    ) {}

    /**
     * Find the SEARCH or ESEARCH response for the given command.
     */
    public static function fromSearch(ResponseCollection $responses, string $tag, ImapIdentifier $identifier, array $return = []): static
    {
        // SAVE on its own suppresses the untagged ESEARCH response.
        if (array_map('strtoupper', $return) === ['SAVE']) {
            $responses->tagged()->firstOrFail(
                fn (TaggedResponse $response) => $response->tag()->is($tag) && $response->successful()
            );

            return new static(null, $responses);
        }

        $extended = $responses->untagged(ImapResponseType::ESearch);

        $matches = static function (UntaggedResponse $response) use ($tag, $identifier): bool {
            $correlator = $response->tokenAt(2);

            return $correlator instanceof ListData
                && ($correlator->toKeyValuePairs()['tag'] ?? null) === $tag
                && static::getIdentifierType($response) === $identifier;
        };

        $response = $return
            ? $extended->firstOrFail($matches)
            : $extended->first($matches) ?? $responses->untagged(ImapResponseType::Search)->firstOrFail();

        return new static($response, $responses);
    }

    /**
     * Find the SORT response for the given command.
     */
    public static function fromSort(ResponseCollection $responses): static
    {
        return new static($responses->untagged(ImapResponseType::Sort)->firstOrFail(), $responses);
    }

    /**
     * Get the lowest matching UID or sequence number, if returned.
     */
    public function min(): ?int
    {
        return $this->getReturnValue('MIN');
    }

    /**
     * Get the highest matching UID or sequence number, if returned.
     */
    public function max(): ?int
    {
        return $this->getReturnValue('MAX');
    }

    /**
     * Get the number of matches reported by the server, if returned.
     */
    public function count(): ?int
    {
        return $this->getReturnValue('COUNT');
    }

    /**
     * Get UIDs or sequence numbers in the order returned by the server.
     */
    public function identifiers(): Identifiers
    {
        if (! $this->response || $this->response->is(ImapResponseType::ESearch)) {
            return SequenceSet::parse($this->getReturnValue('ALL') ?? '');
        }

        return new Identifiers(function (): Generator {
            foreach ($this->response->data() as $token) {
                if ($token instanceof Token && ctype_digit($token->value())) {
                    yield (int) $token->value();
                }
            }
        });
    }

    /**
     * Get the matching SEARCH, ESEARCH, or SORT response, or null for SAVE alone.
     */
    public function response(): ?UntaggedResponse
    {
        return $this->response;
    }

    /**
     * Get all server responses, including unsolicited updates.
     */
    public function responses(): ResponseCollection
    {
        return $this->responses;
    }

    /**
     * Read a top-level ESEARCH item after the command tag and optional UID marker.
     */
    protected function getReturnValue(string $name): int|string|null
    {
        if (! $this->response?->is(ImapResponseType::ESearch)) {
            return null;
        }

        $offset = static::getIdentifierType($this->response) === ImapIdentifier::Uid ? 4 : 3;

        foreach (array_chunk($this->response->tokensAfter($offset), 2) as [$key, $value]) {
            if (strtoupper($key->value()) === $name) {
                return $name === 'ALL' ? $value->value() : (int) $value->value();
            }
        }

        return null;
    }

    /**
     * Determine which identifiers the ESEARCH response contains.
     */
    protected static function getIdentifierType(UntaggedResponse $response): ImapIdentifier
    {
        return strtoupper((string) $response->tokenAt(3)) === 'UID'
            ? ImapIdentifier::Uid
            : ImapIdentifier::SequenceNumber;
    }
}
