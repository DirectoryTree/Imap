<?php

namespace DirectoryTree\Imap\Connection;

use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\Responses\Response;

class Result
{
    /**
     * @var array<array-key, Response>
     */
    protected array $responses;

    /**
     * Constructor.
     */
    public function __construct(
        protected ImapCommand $command,
        ResponseCollection $responses = new ResponseCollection,
    ) {
        $this->responses = $responses->all();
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
        $this->responses[] = $response;
    }

    /**
     * Get the recently received responses.
     */
    public function responses(): ResponseCollection
    {
        return new ResponseCollection($this->responses);
    }
}
