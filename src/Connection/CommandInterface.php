<?php

namespace DirectoryTree\Imap\Connection;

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
     * @return array<string|array{string, string}|ImapCommandArgument>
     */
    public function tokens(): array;

    /**
     * Determine whether the command can run in the given session state.
     */
    public function isAllowedIn(ImapSessionState $state): bool;

    /**
     * Determine whether the command's arguments must be redacted.
     */
    public function isSensitive(): bool;
}
