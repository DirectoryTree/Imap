<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\Responses\MessageResponseParser;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;
use DirectoryTree\Imap\Enums\ImapResponseType;

class TransferResult
{
    use HasMessageLimit;

    /**
     * Record the completion and server replies for a COPY or MOVE command.
     */
    public function __construct(
        protected TaggedResponse $response,
        protected ResponseCollection $responses,
    ) {}

    /**
     * Get the destination UID for a single copied or moved message.
     *
     * @see https://www.rfc-editor.org/rfc/rfc6851#section-4.3
     */
    public function uid(): ?int
    {
        if ($uid = MessageResponseParser::getUidFromCopy($this->response)) {
            return $uid;
        }

        foreach ($this->responses->untagged(ImapResponseType::Ok) as $response) {
            if ($uid = MessageResponseParser::getUidFromCopy($response)) {
                return $uid;
            }
        }

        return null;
    }

    /**
     * Get the tagged response that completed the COPY or MOVE command.
     */
    public function response(): TaggedResponse
    {
        return $this->response;
    }

    /**
     * Get the raw IMAP responses.
     */
    public function responses(): ResponseCollection
    {
        return $this->responses;
    }
}
