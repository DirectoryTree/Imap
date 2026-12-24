<?php

namespace DirectoryTree\Imap\Exceptions;

use DirectoryTree\Imap\Connection\Responses\Response;
use DirectoryTree\Imap\Connection\TaggedCommand;
use SensitiveParameter;

class ImapCommandException extends Exception
{
    /**
     * The IMAP response.
     */
    protected Response $response;

    /**
     * The failed IMAP command.
     */
    protected TaggedCommand $command;

    /**
     * Make a new instance from a failed command and response.
     */
    public static function make(#[SensitiveParameter] TaggedCommand $command, Response $response): static
    {
        $exception = new static(sprintf('IMAP command "%s" failed. Response: "%s"', $command->name(), $response));

        $exception->command = $command->redacted();
        $exception->response = $response;

        return $exception;
    }

    /**
     * Get the failed IMAP command.
     */
    public function command(): TaggedCommand
    {
        return $this->command;
    }

    /**
     * Get the IMAP response.
     */
    public function response(): Response
    {
        return $this->response;
    }
}
