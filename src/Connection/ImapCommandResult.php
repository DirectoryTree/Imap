<?php

namespace DirectoryTree\Imap\Connection;

use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\Responses\Response;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;

class ImapCommandResult
{
    /**
     * @var list<Response>
     */
    protected array $responses = [];

    /**
     * Start collecting responses for the given command.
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
     * Check for a pending command by name or by the exact command instance.
     */
    public function isPending(string|ImapCommand $command): bool
    {
        if ($command !== $this->command && $command !== $this->command->command()) {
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
     * Get a snapshot of the responses collected for this command.
     */
    public function responses(): ResponseCollection
    {
        return new ResponseCollection($this->responses);
    }
}
