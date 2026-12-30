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
     * Format the tokens for a response or a protocol log entry.
     *
     * @param  array<Token|Data|string>  $tokens
     */
    abstract protected function format(array $tokens): string;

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

    /**
     * Render the protocol log without loading streamed literals.
     */
    public function toLog(): string
    {
        return $this->format(array_map(
            fn (Token|Data $token) => $token->toLog(),
            $this->tokens()
        ));
    }

    /**
     * Render the complete response, including any literal contents.
     */
    public function __toString(): string
    {
        return $this->format($this->tokens());
    }
}
