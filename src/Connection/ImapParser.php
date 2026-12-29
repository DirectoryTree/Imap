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
use DirectoryTree\Imap\Enums\ImapParseContext;
use DirectoryTree\Imap\Enums\ImapResponseType;
use DirectoryTree\Imap\Exceptions\ImapConnectionClosedException;
use DirectoryTree\Imap\Exceptions\ImapConnectionTimedOutException;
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

        try {
            return match ($tag->value) {
                '+' => new ContinuationResponse($this->parseResponseTokens($tag, ImapParseContext::ContinuationResponse)),
                '*' => new UntaggedResponse($this->parseResponseTokens($tag, ImapParseContext::UntaggedResponse)),
                default => new TaggedResponse($this->parseResponseTokens($tag, ImapParseContext::TaggedResponse)),
            };
        } catch (ImapConnectionTimedOutException $e) {
            // Once we've consumed the tag, IDLE can't resume at the next line as a new response.
            throw new ImapConnectionClosedException('Timed out during an IMAP response.', previous: $e);
        }
    }

    /**
     * Read one response through its line ending without reading ahead.
     *
     * @return list<Token|Data>
     */
    protected function parseResponseTokens(Atom|Number $tag, ImapParseContext $context): array
    {
        $response = [$tag];

        if ($context === ImapParseContext::ContinuationResponse) {
            $tokens = $this->tokenizer->responseText();
        } else {
            $tokens = $this->tokenizer->responseData();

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
    protected function parseElement(Generator $tokens, ?ImapParseContext $parent = null): Data|Token
    {
        $token = $tokens->current();

        if ($token instanceof ListOpen) {
            if ($parent === ImapParseContext::FetchSection) {
                $tokens = $this->tokenizer->responseData();
            } else {
                $tokens->next();
            }

            return new ListData($this->parseUntil($tokens, ListClose::class, ImapParseContext::List));
        }

        if ($token instanceof ResponseCodeOpen) {
            $tokens->next();

            $context = $parent === ImapParseContext::FetchAttributes
                ? ImapParseContext::FetchSection
                : ImapParseContext::ResponseCode;

            return new ResponseCodeData($this->parseUntil($tokens, ResponseCodeClose::class, $context));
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
    protected function parseUntil(Generator $tokens, string $closing, ImapParseContext $context, array $elements = []): array
    {
        while ($token = $tokens->current()) {
            if ($token instanceof $closing) {
                return $elements;
            }

            if ($token instanceof ListOpen && $this->isFetchList($context, $elements)) {
                $elements[] = new ListData($this->parseUntil(
                    $this->tokenizer->tokens(),
                    ListClose::class,
                    ImapParseContext::FetchAttributes,
                ));
            } elseif ($token instanceof ListOpen && $this->isFlagList($context, $elements)) {
                $elements[] = new ListData($this->tokenizer->readFlags());
            } elseif (! $token instanceof Crlf) {
                $elements[] = $this->parseElement($tokens, $context);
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
    protected function isFetchList(ImapParseContext $context, array $elements): bool
    {
        return $context === ImapParseContext::UntaggedResponse
            && count($elements) === 3
            && $elements[1] instanceof Number
            && $elements[2] instanceof Atom
            && in_array(strtoupper($elements[2]->value), ImapResponseType::FETCHES, true);
    }

    /**
     * Determine whether the next list contains mailbox or message flags.
     *
     * @param  list<Token|Data>  $elements
     */
    protected function isFlagList(ImapParseContext $context, array $elements): bool
    {
        if (! $elements) {
            return false;
        }

        $previous = $elements[array_key_last($elements)];

        if (! $previous instanceof Atom || strcasecmp($previous->value, ImapResponseType::Flags->value) !== 0) {
            return false;
        }

        return $context === ImapParseContext::FetchAttributes
            || ($context === ImapParseContext::UntaggedResponse && count($elements) === 2);
    }
}
