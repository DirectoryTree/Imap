<?php

namespace DirectoryTree\Imap\Connection\Responses;

use DirectoryTree\Imap\Connection\Responses\Data\Data;
use DirectoryTree\Imap\Connection\Tokens\Token;

trait HasTokens
{
    /**
     * Get the response tokens.
     *
     * @return Token[]|Data[]
     */
    abstract public function tokens(): array;

    /**
     * Get the response token at the given index.
     */
    public function tokenAt(int $index): Token|Data|null
    {
        return $this->tokens()[$index] ?? null;
    }

    /**
     * Get the response tokens starting at the given index.
     */
    public function tokensAfter(int $index): array
    {
        return array_slice($this->tokens(), $index);
    }
}
