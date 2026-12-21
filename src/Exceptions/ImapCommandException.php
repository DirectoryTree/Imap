<?php

namespace DirectoryTree\Imap\Exceptions;

use DirectoryTree\Imap\Connection\ImapCommand;
use DirectoryTree\Imap\Connection\Responses\Response;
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
    protected ImapCommand $command;

    /**
     * Make a new instance from a failed command and response.
     */
    public static function make(#[SensitiveParameter] ImapCommand $command, Response $response): static
    {
        if ($command->name()->isSensitive()) {
            $command = $command->redacted();
        }

        $exception = new static(sprintf('IMAP command "%s" failed. Response: "%s"', $command, $response));

        $exception->command = $command;
        $exception->response = $response;

        return $exception;
    }

    /**
     * Get the failed IMAP command.
     */
    public function command(): ImapCommand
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
