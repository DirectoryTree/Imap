<?php

namespace DirectoryTree\Imap\Connection;

use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\Responses\Response;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;
use DirectoryTree\Imap\Enums\ImapCommandName;
use LogicException;

class ImapCommandResult
{
    /**
     * The tagged response that completed the command.
     */
    protected ?TaggedResponse $response = null;

    /**
     * @var list<Response>
     */
    protected array $responses = [];

    /**
     * Start collecting responses for the given command.
     */
    public function __construct(
        protected TaggedCommand $command,
    ) {}

    /**
     * Get the executed command.
     */
    public function command(): TaggedCommand
    {
        return $this->command;
    }

    /**
     * Check for a pending command by name or by the exact command instance.
     */
    public function isPending(ImapCommandName|TaggedCommand $command): bool
    {
        return ! $this->response
            && ($command === $this->command || $command === $this->command->type());
    }

    /**
     * Record a response and return it if it completes the command.
     */
    public function addResponse(Response $response): ?TaggedResponse
    {
        $this->responses[] = $response;

        if ($response instanceof TaggedResponse && $this->command->isCompletedBy($response)) {
            return $this->response = $response;
        }

        return null;
    }

    /**
     * Get the tagged response that completed the command.
     */
    public function response(): TaggedResponse
    {
        return $this->response ?? throw new LogicException('The command has not completed.');
    }

    /**
     * Get a snapshot of the responses collected for this command.
     */
    public function responses(): ResponseCollection
    {
        return new ResponseCollection($this->responses);
    }
}
