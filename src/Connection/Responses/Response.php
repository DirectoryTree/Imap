<?php

namespace DirectoryTree\Imap\Connection\Responses;

use DirectoryTree\Imap\Connection\Responses\Data\Data;
use DirectoryTree\Imap\Connection\Responses\Data\ResponseCodeData;
use DirectoryTree\Imap\Connection\Tokens\Text;
use DirectoryTree\Imap\Connection\Tokens\Token;
use Stringable;

class Response implements Stringable
{
    use HasTokens;

    /**
     * The index of the first response data token.
     */
    protected const DATA_OFFSET = 2;

    /**
     * Constructor.
     */
    public function __construct(
        protected array $tokens
    ) {}

    /**
     * Get the response tokens.
     *
     * @return Token[]|Data[]
     */
    public function tokens(): array
    {
        return $this->tokens;
    }

    /**
     * Get the response data tokens.
     *
     * @return array<int, Token|Data>
     */
    public function data(): array
    {
        return $this->tokensAfter(static::DATA_OFFSET);
    }

    /**
     * Get the response code, if present.
     */
    public function code(): ?ResponseCodeData
    {
        $code = $this->tokenAt(static::DATA_OFFSET);

        return $code instanceof ResponseCodeData ? $code : null;
    }

    /**
     * Get the response text without the optional response code.
     */
    public function text(): ?string
    {
        $text = $this->tokenAt(count($this->tokens) - 1);

        return $text instanceof Text ? $text->value : null;
    }

    /**
     * Get the instance as an array.
     */
    public function toArray(): array
    {
        return array_map(function (Token|Data $token) {
            return $token instanceof Data
                ? $token->values()
                : $token->value;
        }, $this->tokens);
    }

    /**
     * Get a JSON representation of the response tokens.
     */
    public function __toString(): string
    {
        return implode(' ', $this->tokens);
    }
}
