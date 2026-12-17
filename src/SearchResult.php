<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\Responses\Data\ListData;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Tokens\Token;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Support\SequenceSet;
use Generator;
use Illuminate\Support\LazyCollection;

/**
 * @see https://www.rfc-editor.org/rfc/rfc9051#section-7.3.4
 */
class SearchResult
{
    /**
     * Constructor.
     */
    public function __construct(
        protected UntaggedResponse $response,
        protected ResponseCollection $responses,
    ) {}

    /**
     * Find the SEARCH or ESEARCH response for the given command.
     */
    public static function fromSearch(ResponseCollection $responses, string $tag, ImapIdentifier $identifier): static
    {
        $response = $responses->untagged('SEARCH', 'ESEARCH')->firstOrFail(
            function (UntaggedResponse $response) use ($tag, $identifier): bool {
                if ($response->name() === 'SEARCH') {
                    return true;
                }

                $correlator = $response->tokenAt(2);

                return $correlator instanceof ListData
                    && ($correlator->toKeyValuePairs()['tag'] ?? null) === $tag
                    && static::getIdentifierType($response) === $identifier;
            }
        );

        return new static($response, $responses);
    }

    /**
     * Find the SORT response for the given command.
     */
    public static function fromSort(ResponseCollection $responses): static
    {
        return new static($responses->untagged('SORT')->firstOrFail(), $responses);
    }

    /**
     * Get UIDs or message numbers in the order returned by the server.
     *
     * @return LazyCollection<int, int>
     */
    public function identifiers(): LazyCollection
    {
        if ($this->response->name() === 'ESEARCH') {
            return SequenceSet::parse($this->sequenceSet());
        }

        return new LazyCollection(function (): Generator {
            foreach ($this->response->data() as $token) {
                if ($token instanceof Token && ctype_digit($token->value)) {
                    yield (int) $token->value;
                }
            }
        });
    }

    /**
     * Get the matching SEARCH, ESEARCH, or SORT response.
     */
    public function response(): UntaggedResponse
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
     * Read the ALL result after the command tag and optional UID marker.
     */
    protected function sequenceSet(): string
    {
        $offset = static::getIdentifierType($this->response) === ImapIdentifier::Uid ? 4 : 3;

        foreach (array_chunk($this->response->tokensAfter($offset), 2) as [$key, $value]) {
            if (strtoupper($key->value) === 'ALL') {
                return $value->value;
            }
        }

        return '';
    }

    /**
     * Determine which identifiers the ESEARCH response contains.
     */
    protected static function getIdentifierType(UntaggedResponse $response): ImapIdentifier
    {
        return strtoupper((string) $response->tokenAt(3)) === 'UID'
            ? ImapIdentifier::Uid
            : ImapIdentifier::MessageNumber;
    }
}
