<?php

namespace DirectoryTree\Imap\Connection;

use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\Responses\Response;

class Result
{
    /**
     * Constructor.
     */
    public function __construct(
        protected ImapCommand $command,
        protected ResponseCollection $responses = new ResponseCollection,
    ) {
        $this->responses = clone $responses;
    }

    /**
     * Get the executed command.
     */
    public function command(): ImapCommand
    {
        return $this->command;
    }

    /**
     * Add a response to the result.
     */
    public function addResponse(Response $response): void
    {
        $this->responses->push($response);
    }

    /**
     * Get the recently received responses.
     */
    public function responses(): ResponseCollection
    {
        return clone $this->responses;
    }
}
