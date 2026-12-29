<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Collections\FetchedResponseCollection;
use DirectoryTree\Imap\Collections\MessageCollection;
use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Collections\VanishedCollection;
use DirectoryTree\Imap\Enums\ImapIdentifier;

class FetchResult
{
    use HasMessageLimit;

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
     * @param  list<FetchItemInterface|string>  $items
     */
    public static function fromCommand(
        ResponseCollection $responses,
        string $set,
        array $items,
        ImapIdentifier $identifier,
    ): static {
        $fetches = FetchedResponse::groupByMessage($responses, $identifier)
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
}
