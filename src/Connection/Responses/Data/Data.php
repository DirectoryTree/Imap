<?php

namespace DirectoryTree\Imap\Connection\Responses\Data;

use DirectoryTree\Imap\Connection\Responses\HasTokens;
use DirectoryTree\Imap\Connection\Tokens\Token;
use Stringable;

abstract class Data implements Stringable
{
    use HasTokens;

    /**
     * Group the tokens that make up a list or response code.
     */
    public function __construct(
        protected array $tokens
    ) {}

    /**
     * Get the tokens.
     *
     * @return Token[]|Data[]
     */
    public function tokens(): array
    {
        return $this->tokens;
    }

    /**
     * Get the first token.
     */
    public function first(): Token|Data|null
    {
        return $this->tokens[0] ?? null;
    }

    /**
     * Get the last token.
     */
    public function last(): Token|Data|null
    {
        return $this->tokens[count($this->tokens) - 1] ?? null;
    }

    /**
     * Determine whether the data contains all the given values.
     */
    public function contains(array|string $needles): bool
    {
        $haystack = $this->values();

        foreach ((array) $needles as $needle) {
            if (! in_array($needle, $haystack)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get the token values, preserving nested groups as arrays.
     */
    public function values(): array
    {
        return array_map(function (Token|Data $token) {
            return $token instanceof Data
                ? $token->values()
                : $token->value();
        }, $this->tokens);
    }
}
