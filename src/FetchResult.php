<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Collections\FetchedResponseCollection;
use DirectoryTree\Imap\Collections\MessageCollection;
use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Collections\VanishedCollection;

class FetchResult
{
    /**
     * Constructor.
     */
    public function __construct(
        protected MessageCollection $messages = new MessageCollection,
        protected VanishedCollection $vanished = new VanishedCollection,
        protected ResponseCollection $responses = new ResponseCollection,
    ) {}

    /**
     * Create a fetch result from IMAP responses and selected fetched responses.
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
