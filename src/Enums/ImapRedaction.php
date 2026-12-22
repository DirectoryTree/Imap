<?php

namespace DirectoryTree\Imap\Enums;

use DirectoryTree\Imap\Exceptions\ImapStreamException;
use SensitiveParameter;
use Throwable;

enum ImapRedaction
{
    case None;
    case Exceptions;
    case Always;

    /**
     * Get the line to record in the protocol log.
     */
    public function forLog(#[SensitiveParameter] string $data): string
    {
        return $this === self::Always ? '[redacted]' : $data;
    }

    /**
     * Keep sensitive bytes out of the exception and its trace.
     */
    public function writeFailure(#[SensitiveParameter] Throwable $error): Throwable
    {
        // The original exception can include the data passed to fwrite().
        return $this === self::None
            ? $error
            : new ImapStreamException('Failed to write data to stream');
    }
}
