<?php

namespace DirectoryTree\Imap\Enums;

use SensitiveParameter;

enum ImapRedaction
{
    case None;
    case Exceptions;
    case Always;

    /**
     * Get the line to record in the protocol log.
     */
    public function toLog(#[SensitiveParameter] string $data): string
    {
        return $this === self::Always ? '[redacted]' : $data;
    }

    /**
     * Determine whether it is safe to rethrow the original stream error.
     */
    public function isSafeToRethrow(): bool
    {
        return $this === self::None;
    }
}
