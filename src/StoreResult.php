<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Collections\FetchedResponseCollection;
use DirectoryTree\Imap\Collections\MessageCollection;
use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;
use DirectoryTree\Imap\Enums\ImapResponseCode;
use DirectoryTree\Imap\Support\SequenceSet;

class StoreResult
{
    use HasMessageLimit;

    /**
     * Record the STORE completion, returned message data and any rejected identifiers.
     */
    public function __construct(
        protected TaggedResponse $response,
        protected MessageCollection $messages = new MessageCollection,
        protected string $modified = '',
        protected ResponseCollection $responses = new ResponseCollection,
    ) {}

    /**
     * Create a store result from IMAP responses and selected fetched responses.
     */
    public static function fromResponses(ResponseCollection $responses, TaggedResponse $response, FetchedResponseCollection $fetches): static
    {
        $code = $response->code();

        $modified = $code?->is(ImapResponseCode::Modified) ? $code->tokenAt(1)->value() : '';

        return new static($response, $fetches->messages(), $modified, $responses);
    }

    /**
     * Get the tagged response that completed the STORE command.
     */
    public function response(): TaggedResponse
    {
        return $this->response;
    }

    /**
     * Get the message data returned by the server during STORE.
     */
    public function messages(): MessageCollection
    {
        return $this->messages;
    }

    /**
     * Get the UIDs or sequence numbers rejected because they changed after the checkpoint.
     */
    public function modified(): Identifiers
    {
        return SequenceSet::parse($this->modified);
    }

    /**
     * Get the raw IMAP responses.
     */
    public function responses(): ResponseCollection
    {
        return $this->responses;
    }
}
