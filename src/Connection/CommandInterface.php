<?php

namespace DirectoryTree\Imap\Connection;

use DirectoryTree\Imap\Enums\ImapRedaction;
use DirectoryTree\Imap\Enums\ImapSessionState;

interface CommandInterface
{
    /**
     * Get the command name without a tag or arguments.
     */
    public function name(): string;

    /**
     * Get the formatted arguments to send with the command.
     *
     * @return array<ImapCommandArgument|LiteralStream|string|array{string, string}>
     */
    public function tokens(): array;

    /**
     * Determine whether the command can run in the given session state.
     */
    public function isAllowedIn(ImapSessionState $state): bool;

    /**
     * Get the command's redaction policy.
     */
    public function redaction(): ImapRedaction;
}
