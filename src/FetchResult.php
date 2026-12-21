<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Collections\FetchedResponseCollection;
use DirectoryTree\Imap\Collections\MessageCollection;
use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Collections\VanishedCollection;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Enums\ImapResponseType;

class FetchResult
{
    /**
     * Collect fetched messages, vanished UIDs and the original replies.
     */
    public function __construct(
        protected MessageCollection $messages = new MessageCollection,
        protected VanishedCollection $vanished = new VanishedCollection,
        protected ResponseCollection $responses = new ResponseCollection,
    ) {}

    /**
     * Build a result for the requested message set and FETCH items.
     *
     * @param  list<string>  $items
     */
    public static function fromCommand(
        ResponseCollection $responses,
        string $set,
        array $items,
        ImapIdentifier $identifier,
    ): static {
        $fetches = static::groupByMessage($responses, $identifier)
            ->forMessageSet($set, $identifier)
            ->withItems($items);

        return static::fromResponses(
            $responses,
            $fetches,
            Vanished::collect($responses)->forMessageSet($set),
        );
    }

    /**
     * Build a result from the server replies and any prefiltered FETCH and VANISHED data.
     */
    public static function fromResponses(
        ResponseCollection $responses,
        ?FetchedResponseCollection $fetches = null,
        ?VanishedCollection $vanished = null,
    ): static {
        $fetches ??= FetchedResponse::collect($responses);
        $vanished ??= Vanished::collect($responses);

        return new static(
            $fetches->messages(),
            $vanished,
            $responses,
        );
    }

    /**
     * Get the fetched messages.
     */
    public function messages(): MessageCollection
    {
        return $this->messages;
    }

    /**
     * Get the vanished message groups.
     */
    public function vanished(): VanishedCollection
    {
        return $this->vanished;
    }

    /**
     * Get all unique vanished message UIDs.
     */
    public function vanishedUids(): Identifiers
    {
        return $this->vanished->uids();
    }

    /**
     * Get the raw IMAP responses.
     */
    public function responses(): ResponseCollection
    {
        return $this->responses;
    }

    /**
     * Merge FETCH responses for the same message by UID or sequence number.
     *
     * @see https://www.rfc-editor.org/rfc/rfc7162#section-3.2.10
     */
    protected static function groupByMessage(ResponseCollection $responses, ImapIdentifier $identifier): FetchedResponseCollection
    {
        $fetches = [];
        $keysBySequence = [];

        $updates = $responses->untagged(
            ImapResponseType::Fetch,
            ImapResponseType::Expunge,
            ImapResponseType::Vanished,
        );

        foreach ($updates as $response) {
            if (! $response->is(ImapResponseType::Fetch)) {
                // Only live removals can shift the remaining message sequence numbers.
                if ($response->is(ImapResponseType::Expunge) || ! Vanished::fromResponse($response)->earlier()) {
                    $keysBySequence = [];
                }

                continue;
            }

            $data = FetchedMessageData::fromResponse($response);

            $sequence = $data->sequenceNumber();

            if ($identifier === ImapIdentifier::MessageNumber) {
                $keysBySequence[$sequence] ??= count($fetches);
            } elseif ($data->has('UID')) {
                $keysBySequence[$sequence] = $data->uid();
            }

            if (! isset($keysBySequence[$sequence])) {
                continue;
            }

            $key = $keysBySequence[$sequence];

            if (isset($fetches[$key])) {
                $data = $fetches[$key]->data()->merge($data);
            }

            $fetches[$key] = new FetchedResponse($response, $data);
        }

        return new FetchedResponseCollection($fetches);
    }
}
