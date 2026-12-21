<?php

namespace DirectoryTree\Imap\Connection;

use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\Responses\Response;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;

class Result
{
    /**
     * @var list<Response>
     */
    protected array $responses = [];

    /**
     * Constructor.
     */
    public function __construct(
        protected ImapCommand $command,
    ) {}

    /**
     * Get the executed command.
     */
    public function command(): ImapCommand
    {
        return $this->command;
    }

    /**
     * Determine whether the command is still awaiting its tagged completion.
     */
    public function isPending(string $command): bool
    {
        if ($this->command->command() !== $command) {
            return false;
        }

        $last = $this->responses()->last();

        return ! $last instanceof TaggedResponse || $last->tag()->isNot($this->command->tag());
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
