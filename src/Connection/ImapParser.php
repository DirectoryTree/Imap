<?php

namespace DirectoryTree\Imap\Connection;

use DirectoryTree\Imap\Connection\Responses\ContinuationResponse;
use DirectoryTree\Imap\Connection\Responses\Data\Data;
use DirectoryTree\Imap\Connection\Responses\Data\ListData;
use DirectoryTree\Imap\Connection\Responses\Data\ResponseCodeData;
use DirectoryTree\Imap\Connection\Responses\Response;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Tokens\Atom;
use DirectoryTree\Imap\Connection\Tokens\Crlf;
use DirectoryTree\Imap\Connection\Tokens\ListClose;
use DirectoryTree\Imap\Connection\Tokens\ListOpen;
use DirectoryTree\Imap\Connection\Tokens\Number;
use DirectoryTree\Imap\Connection\Tokens\ResponseCodeClose;
use DirectoryTree\Imap\Connection\Tokens\ResponseCodeOpen;
use DirectoryTree\Imap\Connection\Tokens\Token;
use DirectoryTree\Imap\Exceptions\ImapParserException;

class ImapParser
{
    /**
     * The current token being parsed.
     */
    protected ?Token $currentToken = null;

    /**
     * Constructor.
     */
    public function __construct(
        protected ImapTokenizer $tokenizer
    ) {}

    /**
     * Get the next response from the tokenizer.
     */
    public function next(): Data|Token|Response|null
    {
        if (! $this->currentToken) {
            $this->advance();
        }

        if ($this->currentToken instanceof Atom || $this->currentToken instanceof Number) {
            return match ($this->currentToken->value) {
                '*' => new UntaggedResponse($this->parseResponseTokens('untagged')),
                '+' => new ContinuationResponse($this->parseResponseTokens('continuation')),
                default => new TaggedResponse($this->parseResponseTokens('tagged')),
            };
        }

        return $this->parseElement();
    }

    /**
     * Read one response through its line ending without reading ahead.
     *
     * @return array<int, Token|Data>
     */
    protected function parseResponseTokens(string $type): array
    {
        $tokens = [];

        while (! $this->currentToken instanceof Crlf) {
            $tokens[] = $this->parseElement(end($tokens) ?: null) ?? throw new ImapParserException("Unterminated $type response");
        }

        $this->currentToken = null;

        return $tokens;
    }

    /**
     * Parses a bracket group of elements delimited by '[' and ']'.
     *
     * Bracket groups are used to represent response codes.
     */
    protected function parseBracketGroup(): ResponseCodeData
    {
        // Consume the opening '[' token.
        $this->advance();

        $elements = [];

        while (
            $this->currentToken
            && ! $this->currentToken instanceof ResponseCodeClose
        ) {
            // Skip CRLF tokens that may appear inside bracket groups.
            if ($this->currentToken instanceof Crlf) {
                $this->advance();

                continue;
            }

            $elements[] = $this->parseElement(end($elements) ?: null);
        }

        if ($this->currentToken === null) {
            throw new ImapParserException('Unterminated bracket group in response');
        }

        // Consume the closing ']' token.
        $this->advance();

        return new ResponseCodeData($elements);
    }

    /**
     * Parses a list of elements delimited by '(' and ')'.
     *
     * Lists are handled recursively, as a list may contain nested lists.
     */
    protected function parseList(): ListData
    {
        // Consume the opening '(' token.
        $this->advance();

        $elements = [];

        // Continue to parse elements until we find the corresponding ')'.
        while (
            $this->currentToken
            && ! $this->currentToken instanceof ListClose
        ) {
            // Skip CRLF tokens that appear inside lists (after literals).
            if ($this->currentToken instanceof Crlf) {
                $this->advance();

                continue;
            }

            $elements[] = $this->parseElement(end($elements) ?: null);
        }

        // If we reached the end without finding a closing ')', throw an exception.
        if ($this->currentToken === null) {
            throw new ImapParserException('Unterminated list in response');
        }

        // Consume the closing ')' token.
        $this->advance();

        return new ListData($elements);
    }

    /**
     * Read flag keywords as atoms, including NIL and section punctuation.
     */
    protected function parseFlagList(): ListData
    {
        $flags = [];

        while (($token = $this->tokenizer->nextToken(flag: true)) instanceof Atom) {
            $flags[] = $token;
        }

        if (! $token instanceof ListClose) {
            throw new ImapParserException('Unterminated flag list in response');
        }

        $this->advance();

        return new ListData($flags);
    }

    /**
     * Parses a single element, which might be a list or a simple token.
     */
    protected function parseElement(Data|Token|null $previous = null): Data|Token|null
    {
        // If there is no current token, return null.
        if ($this->currentToken === null) {
            return null;
        }

        // If the token indicates the start of a list, parse it as a list.
        if ($this->currentToken instanceof ListOpen) {
            if ($previous instanceof Atom && in_array(strtoupper($previous->value), ['FLAGS', 'PERMANENTFLAGS'], true)) {
                return $this->parseFlagList();
            }

            return $this->parseList();
        }

        // If the token indicates the start of a group, parse it as a group.
        if ($this->currentToken instanceof ResponseCodeOpen) {
            return $this->parseBracketGroup();
        }

        // Otherwise, capture the current token.
        $token = $this->currentToken;

        $this->advance();

        return $token;
    }

    /**
     * Advance to the next token from the tokenizer.
     */
    protected function advance(): void
    {
        $this->currentToken = $this->tokenizer->nextToken();
    }
}
