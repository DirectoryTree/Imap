<?php

namespace DirectoryTree\Imap\Connection;

use DirectoryTree\Imap\Enums\ImapCommandName;
use DirectoryTree\Imap\Enums\ImapSessionState;
use SensitiveParameter;

readonly class ImapCommand implements CommandInterface
{
    /**
     * Create a built-in IMAP command with the given arguments.
     *
     * @param  array<string|array{string, string}|ImapCommandArgument>  $tokens
     * @param  list<string>  $requiredCapabilities
     */
    public function __construct(
        protected ImapCommandName $name,
        #[SensitiveParameter] protected array $tokens = [],
        public array $requiredCapabilities = [],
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
    public function isSensitive(): bool
    {
        return $this->name->isSensitive();
    }
}
