<?php

namespace DirectoryTree\Imap\Connection;

use DirectoryTree\Imap\Enums\ImapCommandName;
use DirectoryTree\Imap\Enums\ImapRedaction;
use DirectoryTree\Imap\Enums\ImapSessionState;
use DirectoryTree\Imap\UsesSequenceNumbersInterface;
use SensitiveParameter;

readonly class ImapCommand implements CommandInterface, UsesSequenceNumbersInterface
{
    /**
     * Create a built-in IMAP command with the given arguments.
     *
     * @param  array<ImapCommandArgument|LiteralStream|string|array{string, string}>  $tokens
     */
    public function __construct(
        protected ImapCommandName $name,
        #[SensitiveParameter] protected array $tokens = [],
    ) {}

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return $this->name->value;
    }

    /**
     * {@inheritDoc}
     */
    public function tokens(): array
    {
        return $this->tokens;
    }

    /**
     * {@inheritDoc}
     */
    public function isAllowedIn(ImapSessionState $state): bool
    {
        return $this->name->isAllowedIn($state);
    }

    /**
     * {@inheritDoc}
     */
    public function usesSequenceNumbers(): bool
    {
        return $this->name->usesSequenceNumbers();
    }

    /**
     * {@inheritDoc}
     */
    public function redaction(): ImapRedaction
    {
        return $this->name->redaction();
    }
}
