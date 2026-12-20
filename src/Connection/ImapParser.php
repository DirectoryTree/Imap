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
use Generator;

class ImapParser
{
    /**
     * Constructor.
     */
    public function __construct(
        protected ImapTokenizer $tokenizer
    ) {}

    /**
     * Get the next response or standalone value from the stream.
     */
    public function next(): Data|Token|Response|null
    {
        $tokens = $this->tokenizer->tokens();

        $tag = $tokens->current();

        if (! $tag instanceof Atom && ! $tag instanceof Number) {
            return $tag ? $this->parseElement($tokens) : null;
        }

        return match ($tag->value) {
            '+' => new ContinuationResponse($this->parseResponseTokens($tokens, 'continuation')),
            '*' => new UntaggedResponse($this->parseResponseTokens($tokens, 'untagged')),
            default => new TaggedResponse($this->parseResponseTokens($tokens, 'tagged')),
        };
    }

    /**
     * Read one response through its line ending without reading ahead.
     *
     * @param  Generator<int, Token>  $tokens
     * @return list<Token|Data>
     */
    protected function parseResponseTokens(Generator $tokens, string $type): array
    {
        $response = [$tokens->current()];

        if ($type === 'continuation') {
            $tokens = $this->tokenizer->responseText();
        } else {
            $tokens->next();

            if ($this->isStatus($tokens->current())) {
                $response[] = $tokens->current();
                $tokens = $this->tokenizer->responseText();
            }
        }

        return $this->parseUntil($tokens, Crlf::class, "$type response", $response);
    }

    /**
     * Determine whether the token introduces response text.
     */
    protected function isStatus(?Token $token): bool
    {
        return $token instanceof Atom
            && in_array(strtoupper($token->value), ['OK', 'NO', 'BAD', 'PREAUTH', 'BYE'], true);
    }

    /**
     * Parse the current token, reading further only when it opens a group.
     *
     * @param  Generator<int, Token>  $tokens
     */
    protected function parseElement(Generator $tokens): Data|Token
    {
        $token = $tokens->current();

        if ($token instanceof ListOpen) {
            $tokens->next();

            return new ListData($this->parseUntil($tokens, ListClose::class, 'list in response'));
        }

        if ($token instanceof ResponseCodeOpen) {
            $tokens->next();

            return new ResponseCodeData($this->parseUntil($tokens, ResponseCodeClose::class, 'bracket group in response'));
        }

        return $token;
    }

    /**
     * Stop on the closing token so the caller decides how to read the next value.
     *
     * @param  Generator<int, Token>  $tokens
     * @param  class-string<Token>  $closing
     * @param  list<Token|Data>  $elements
     * @return list<Token|Data>
     */
    protected function parseUntil(Generator $tokens, string $closing, string $type, array $elements = []): array
    {
        while ($token = $tokens->current()) {
            if ($token instanceof $closing) {
                return $elements;
            }

            if ($token instanceof ListOpen && $this->isFetchList($type, $elements)) {
                $tokens->next();

                $elements[] = new ListData($this->parseUntil($tokens, ListClose::class, 'FETCH attributes'));
            } elseif ($token instanceof ListOpen && $this->isFlagList($type, $elements)) {
                $elements[] = new ListData($this->tokenizer->readFlags());
            } elseif (! $token instanceof Crlf) {
                $elements[] = $this->parseElement($tokens);
            }

            $tokens->next();
        }

        throw new ImapParserException("Unterminated $type");
    }

    /**
     * Determine if the list follows an untagged message number and FETCH.
     *
     * @param  list<Token|Data>  $elements
     */
    protected function isFetchList(string $type, array $elements): bool
    {
        return $type === 'untagged response'
            && count($elements) === 3
            && $elements[1] instanceof Number
            && $elements[2] instanceof Atom
            && strcasecmp($elements[2]->value, 'FETCH') === 0;
    }

    /**
     * Only mailbox FLAGS and the FLAGS attribute of a FETCH contain flag lists.
     *
     * @param  list<Token|Data>  $elements
     */
    protected function isFlagList(string $type, array $elements): bool
    {
        $previous = $elements[array_key_last($elements)] ?? null;

        return $previous instanceof Atom
            && strcasecmp($previous->value, 'FLAGS') === 0
            && ($type === 'FETCH attributes' || ($type === 'untagged response' && count($elements) === 2));
    }
}
