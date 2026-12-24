<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Collections\FetchedResponseCollection;
use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Enums\ImapIdentifier;

class FetchedResponse
{
    /**
     * Pair a FETCH response with its parsed message data.
     */
    public function __construct(
        protected UntaggedResponse $response,
        protected FetchedMessageData $data,
    ) {}

    /**
     * Create a fetched response from an untagged FETCH response.
     */
    public static function fromResponse(UntaggedResponse $response): static
    {
        return new static($response, FetchedMessageData::fromResponse($response));
    }

    /**
     * Parse fetched responses from a collection of raw IMAP responses.
     */
    public static function collect(ResponseCollection $responses): FetchedResponseCollection
    {
        $items = [];

        foreach ($responses->fetches() as $response) {
            $items[] = static::fromResponse($response);
        }

        return new FetchedResponseCollection($items);
    }

    /**
     * Get the requested UID or sequence number, or null if the server omitted it.
     */
    public function identifier(ImapIdentifier $identifier): ?int
    {
        return match ($identifier) {
            ImapIdentifier::Uid => $this->data->uid(),
            ImapIdentifier::SequenceNumber => $this->data->sequenceNumber(),
        };
    }

    /**
     * Get the fetched message data.
     */
    public function data(): FetchedMessageData
    {
        return $this->data;
    }

    /**
     * Get the original untagged response.
     */
    public function response(): UntaggedResponse
    {
        return $this->response;
    }
}
