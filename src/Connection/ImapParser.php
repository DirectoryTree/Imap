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
use DirectoryTree\Imap\Enums\ImapResponseType;
use DirectoryTree\Imap\Enums\ParseContext;
use DirectoryTree\Imap\Exceptions\ImapParserException;
use Generator;

class ImapParser
{
    /**
     * Create a response parser for the given tokenizer.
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
            '+' => new ContinuationResponse($this->parseResponseTokens($tokens, ParseContext::ContinuationResponse)),
            '*' => new UntaggedResponse($this->parseResponseTokens($tokens, ParseContext::UntaggedResponse)),
            default => new TaggedResponse($this->parseResponseTokens($tokens, ParseContext::TaggedResponse)),
        };
    }

    /**
     * Read one response through its line ending without reading ahead.
     *
     * @param  Generator<int, Token>  $tokens
     * @return list<Token|Data>
     */
    protected function parseResponseTokens(Generator $tokens, ParseContext $context): array
    {
        $response = [$tokens->current()];

        if ($context === ParseContext::ContinuationResponse) {
            $tokens = $this->tokenizer->responseText();
        } else {
            $tokens->next();

            if ($this->isStatus($tokens->current())) {
                $response[] = $tokens->current();
                $tokens = $this->tokenizer->responseText();
            }
        }

        return $this->parseUntil($tokens, Crlf::class, $context, $response);
    }

    /**
     * Determine whether the token introduces response text.
     */
    protected function isStatus(?Token $token): bool
    {
        return $token instanceof Atom
            && ImapResponseType::tryFrom(strtoupper($token->value))?->hasStatusText();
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

            return new ListData($this->parseUntil($tokens, ListClose::class, ParseContext::List));
        }

        if ($token instanceof ResponseCodeOpen) {
            $tokens->next();

            return new ResponseCodeData($this->parseUntil($tokens, ResponseCodeClose::class, ParseContext::ResponseCode));
        }

        return $token;
    }

    /**
     * Parse the elements up to the closing token and leave the iterator on that token.
     *
     * @param  Generator<int, Token>  $tokens
     * @param  class-string<Token>  $closing
     * @param  list<Token|Data>  $elements
     * @return list<Token|Data>
     */
    protected function parseUntil(Generator $tokens, string $closing, ParseContext $context, array $elements = []): array
    {
        while ($token = $tokens->current()) {
            if ($token instanceof $closing) {
                return $elements;
            }

            if ($token instanceof ListOpen && $this->isFetchList($context, $elements)) {
                $tokens->next();

                $elements[] = new ListData($this->parseUntil($tokens, ListClose::class, ParseContext::FetchAttributes));
            } elseif ($token instanceof ListOpen && $this->isFlagList($context, $elements)) {
                $elements[] = new ListData($this->tokenizer->readFlags());
            } elseif (! $token instanceof Crlf) {
                $elements[] = $this->parseElement($tokens);
            }

            $tokens->next();
        }

        throw new ImapParserException("Unterminated {$context->value}");
    }

    /**
     * Determine whether the next list contains FETCH attributes.
     *
     * @param  list<Token|Data>  $elements
     */
    protected function isFetchList(ParseContext $context, array $elements): bool
    {
        return $context === ParseContext::UntaggedResponse
            && count($elements) === 3
            && $elements[1] instanceof Number
            && $elements[2] instanceof Atom
            && strcasecmp($elements[2]->value, ImapResponseType::Fetch->value) === 0;
    }

    /**
     * Determine whether the next list contains mailbox or message flags.
     *
     * @param  list<Token|Data>  $elements
     */
    protected function isFlagList(ParseContext $context, array $elements): bool
    {
        $previous = $elements[array_key_last($elements)] ?? null;

        if (! $previous instanceof Atom || strcasecmp($previous->value, ImapResponseType::Flags->value) !== 0) {
            return false;
        }

        return $context === ParseContext::FetchAttributes
            || ($context === ParseContext::UntaggedResponse && count($elements) === 2);
    }
}
