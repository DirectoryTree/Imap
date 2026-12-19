<?php

namespace DirectoryTree\Imap\Connection;

use DirectoryTree\Imap\Connection\Responses\ContinuationResponse;
use DirectoryTree\Imap\Connection\Responses\Data\Data;
use DirectoryTree\Imap\Connection\Responses\Data\ListData;
use DirectoryTree\Imap\Connection\Responses\Data\ResponseCodeData;
use DirectoryTree\Imap\Connection\Responses\Response;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Streams\ImapStream;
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

        if ($type !== 'continuation') {
            $tokens[] = $this->parseElement();
        }

        if ($type === 'continuation' || $this->isStatus()) {
            $tokens = [...$tokens, $this->currentToken, ...$this->parseResponseText()];

            $this->advance();
        }

        while (! $this->currentToken instanceof Crlf) {
            $tokens[] = $this->parseElement() ?? throw new ImapParserException("Unterminated $type response");
        }

        $this->currentToken = null;

        return $tokens;
    }

    /**
     * Determine whether the current token introduces response text.
     */
    protected function isStatus(): bool
    {
        return $this->currentToken instanceof Atom
            && in_array(strtoupper($this->currentToken->value), ['OK', 'NO', 'BAD', 'PREAUTH', 'BYE'], true);
    }

    /**
     * Only the optional leading response code has structure.
     *
     * @return list<Atom|ResponseCodeData>
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#section-7.1
     */
    protected function parseResponseText(): array
    {
        $line = $this->tokenizer->readLine();
        $tokens = [];

        if (preg_match('/^ (\[[^\]]+\])(?= |$)/', $line, $matches)) {
            $tokens[] = $this->parseResponseCode($matches[1]);
            $line = substr($line, strlen($matches[0]));
        }

        return $line === '' ? $tokens : [...$tokens, ...$this->parseWords(substr($line, 1))];
    }

    /**
     * Parse the code in isolation so extension text cannot consume another reply.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#section-9
     */
    protected function parseResponseCode(string $code): ResponseCodeData
    {
        $tokenizer = new ImapTokenizer(ImapStream::fromString($code));

        try {
            return (new static($tokenizer))->next();
        } catch (ImapParserException) {
            return new ResponseCodeData($this->parseWords(substr($code, 1, -1)));
        }
    }

    /**
     * Preserve the original spacing when the tokens are joined again.
     *
     * @return list<Atom>
     */
    protected function parseWords(string $text): array
    {
        return array_map(fn (string $word): Atom => new Atom($word), explode(' ', $text));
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

            $elements[] = $this->parseElement();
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

            $elements[] = $this->parseElement();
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
     * Parses a single element, which might be a list or a simple token.
     */
    protected function parseElement(): Data|Token|null
    {
        // If there is no current token, return null.
        if ($this->currentToken === null) {
            return null;
        }

        // If the token indicates the start of a list, parse it as a list.
        if ($this->currentToken instanceof ListOpen) {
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
