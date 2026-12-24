<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Collections\FetchedResponseCollection;
use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Enums\ImapResponseType;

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
     * Merge FETCH and UIDFETCH replies in order, keeping the latest value of each attribute.
     *
     * @see https://www.rfc-editor.org/rfc/rfc7162#section-3.2.10
     */
    public static function groupByMessage(ResponseCollection $responses, ImapIdentifier $identifier): FetchedResponseCollection
    {
        $fetches = [];
        $keysBySequence = [];

        $updates = $responses->untagged(
            ImapResponseType::Expunge,
            ImapResponseType::Vanished,
            ...ImapResponseType::FETCHES,
        );

        foreach ($updates as $response) {
            if (! in_array($response->name(), ImapResponseType::FETCHES, true)) {
                // Only live removals can shift the remaining message sequence numbers.
                if ($response->is(ImapResponseType::Expunge) || ! Vanished::fromResponse($response)->earlier()) {
                    $keysBySequence = [];
                }

                continue;
            }

            $data = FetchedMessageData::fromResponse($response);
            $sequence = $data->sequenceNumber();

            if ($sequence === null && $identifier === ImapIdentifier::SequenceNumber) {
                continue;
            }

            $key = match ($identifier) {
                ImapIdentifier::Uid => $data->uid() ?? $keysBySequence[$sequence] ?? null,
                ImapIdentifier::SequenceNumber => $keysBySequence[$sequence] ?? count($fetches),
            };

            if ($key === null) {
                continue;
            }

            if ($sequence !== null) {
                $keysBySequence[$sequence] = $key;
            }

            if (isset($fetches[$key])) {
                $data = $fetches[$key]->data()->merge($data);
            }

            $fetches[$key] = new static($response, $data);
        }

        return new FetchedResponseCollection($fetches);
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
