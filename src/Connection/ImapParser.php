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
            '+' => new ContinuationResponse($this->parseResponseTokens($tokens, ImapParseContext::ContinuationResponse)),
            '*' => new UntaggedResponse($this->parseResponseTokens($tokens, ImapParseContext::UntaggedResponse)),
            default => new TaggedResponse($this->parseResponseTokens($tokens, ImapParseContext::TaggedResponse)),
        };
    }

    /**
     * Read one response through its line ending without reading ahead.
     *
     * @param  Generator<int, Token>  $tokens
     * @return list<Token|Data>
     */
    protected function parseResponseTokens(Generator $tokens, ImapParseContext $context): array
    {
        $response = [$tokens->current()];

        if ($context === ImapParseContext::ContinuationResponse) {
            $tokens = $this->tokenizer->responseText();
        } else {
            $tokens->next();

            $name = $tokens->current();
            $type = $name instanceof Atom ? ImapResponseType::tryFrom(strtoupper($name->value)) : null;

            if ($type?->hasStatusText()) {
                $response[] = $name;
                $tokens = $this->tokenizer->responseText();
            } elseif ($context === ImapParseContext::UntaggedResponse && $type?->hasMailboxOrCapabilityNames()) {
                $response[] = $name;
                $tokens = $this->tokenizer->tokens(allowBrackets: true);
            }
        }

        return $this->parseUntil($tokens, Crlf::class, $context, $response);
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
                $tokens = $this->tokenizer->tokens(allowBrackets: true);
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
                $tokens->next();

                $elements[] = new ListData($this->parseUntil($tokens, ListClose::class, ImapParseContext::FetchAttributes));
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
            && strcasecmp($elements[2]->value, ImapResponseType::Fetch->value) === 0;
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
