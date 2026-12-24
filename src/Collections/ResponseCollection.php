<?php

namespace DirectoryTree\Imap\Collections;

use DirectoryTree\Imap\Connection\Responses\ContinuationResponse;
use DirectoryTree\Imap\Connection\Responses\Response;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Enums\ImapResponseType;
use DirectoryTree\Imap\Exceptions\ImapResponseException;

/**
 * @template TKey of array-key
 * @template TValue of Response
 *
 * @extends Collection<TKey, TValue>
 */
class ResponseCollection extends Collection
{
    /**
     * Get the first matching response or throw if none is found.
     *
     * @return TValue
     */
    public function firstOrFail(?callable $matches = null): Response
    {
        return $this->first($matches) ?? throw new ImapResponseException('Expected response missing from server reply.');
    }

    /**
     * Convert each server response to its token values.
     */
    public function toArray(): array
    {
        return array_map(fn (Response $response): array => $response->toArray(), $this->items);
    }

    /**
     * Filter the collection to only tagged responses.
     *
     * @return self<array-key, TaggedResponse>
     */
    public function tagged(): self
    {
        return $this->filter(fn (Response $response): bool => $response instanceof TaggedResponse);
    }

    /**
     * Get untagged responses, optionally filtered by name.
     *
     * @return self<array-key, UntaggedResponse>
     */
    public function untagged(ImapResponseType|string ...$names): self
    {
        $names = array_map(ImapResponseType::normalize(...), $names);

        return $this->filter(
            fn (Response $response): bool => $response instanceof UntaggedResponse
                && (! $names || in_array($response->name(), $names, true))
        );
    }

    /**
     * Filter the collection to only continuation responses.
     *
     * @return self<array-key, ContinuationResponse>
     */
    public function continuation(): self
    {
        return $this->filter(fn (Response $response): bool => $response instanceof ContinuationResponse);
    }

    /**
     * Filter the collection to untagged FETCH and UIDFETCH responses.
     *
     * @return self<array-key, UntaggedResponse>
     */
    public function fetches(): self
    {
        return $this->untagged(...ImapResponseType::FETCHES);
    }

    /**
     * Filter the collection to only untagged VANISHED responses.
     *
     * @return self<array-key, UntaggedResponse>
     */
    public function vanished(): self
    {
        return $this->untagged(ImapResponseType::Vanished);
    }
}
