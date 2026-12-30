<?php

namespace DirectoryTree\Imap\Connection;

use DirectoryTree\Imap\Connection\Buffers\LiteralBufferInterface;
use DirectoryTree\Imap\Connection\Buffers\StreamBuffer;
use DirectoryTree\Imap\Connection\Buffers\StringBuffer;
use DirectoryTree\Imap\Connection\Streams\StreamInterface;
use DirectoryTree\Imap\Connection\Tokens\Atom;
use DirectoryTree\Imap\Connection\Tokens\Crlf;
use DirectoryTree\Imap\Connection\Tokens\EmailAddress;
use DirectoryTree\Imap\Connection\Tokens\ListClose;
use DirectoryTree\Imap\Connection\Tokens\ListOpen;
use DirectoryTree\Imap\Connection\Tokens\Literal;
use DirectoryTree\Imap\Connection\Tokens\Nil;
use DirectoryTree\Imap\Connection\Tokens\Number;
use DirectoryTree\Imap\Connection\Tokens\QuotedString;
use DirectoryTree\Imap\Connection\Tokens\ResponseCodeClose;
use DirectoryTree\Imap\Connection\Tokens\ResponseCodeOpen;
use DirectoryTree\Imap\Connection\Tokens\Text;
use DirectoryTree\Imap\Connection\Tokens\Token;
use DirectoryTree\Imap\Enums\ImapResponseCode;
use DirectoryTree\Imap\Exceptions\ImapParserException;
use DirectoryTree\Imap\Exceptions\ImapStreamException;
use DirectoryTree\Imap\Support\Assert;
use Generator;

class ImapTokenizer
{
    /**
     * Delimiters shared by response data and FETCH attributes.
     */
    protected const DATA_DELIMITERS = ' (){';

    protected const STRUCTURED_DELIMITERS = self::DATA_DELIMITERS.'[]<>';

    /**
     * Control characters (0x00–0x1F) and DEL (0x7F).
     */
    protected const CONTROL_CHARACTERS = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F"
        ."\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F";

    protected const FLAG_DELIMITERS = self::DATA_DELIMITERS.']'.self::CONTROL_CHARACTERS;

    /**
     * The current position in the buffer.
     */
    protected int $position = 0;

    /**
     * The buffer of characters read from the stream.
     */
    protected string $buffer = '';

    /**
     * Create a tokenizer for the server response stream.
     */
    public function __construct(
        protected StreamInterface $stream
    ) {}

    /**
     * Yield tokens only as the parser requests them.
     *
     * @return Generator<int, Token>
     */
    public function tokens(): Generator
    {
        while ($token = $this->nextToken()) {
            yield $token;
        }
    }

    /**
     * Read response values with square and angle brackets preserved in names.
     *
     * @return Generator<int, Token>
     */
    public function responseData(): Generator
    {
        while ($token = $this->readToken(allowBrackets: true)) {
            yield $token;
        }
    }

    /**
     * Read flags as atoms after the opening parenthesis.
     *
     * @return list<Atom>
     */
    public function readFlags(): array
    {
        $flags = [];

        while (true) {
            $this->skipWhitespace();

            if ($this->consume(')')) {
                return $flags;
            }

            if (in_array($this->peek(), [null, "\r", "\n"], true)) {
                throw new ImapParserException('Unterminated flag list in response');
            }

            $flags[] = new Atom($this->readAtomValue(static::FLAG_DELIMITERS));
        }
    }

    /**
     * Yield the optional response code, message text and line ending.
     *
     * @return Generator<int, Token>
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#section-7.1
     */
    public function responseText(): Generator
    {
        $end = $this->bufferLine();

        if ($end === null) {
            return;
        }

        $start = $this->position;

        try {
            $tokens = $this->readResponseCode();
        } catch (ImapParserException $e) {
            // Skip the malformed line so parsing resumes at the next reply.
            if ($this->position <= $end) {
                $this->advance($end + 1 - $this->position);

                throw $e;
            }

            // The apparent literal may belong to the next reply.
            $tokens = [];
        }

        // An unmatched opening bracket is part of the original message.
        if (! $tokens) {
            $this->position = $start;
        }

        // Only the first space is a separator. Preserve any extra spaces.
        if ($this->consume(' ')) {
            $tokens[] = new Text($this->readText());
        }

        if (! $this->consume("\r\n")) {
            $this->readUntil("\n");
            $this->advance();

            throw new ImapParserException('Invalid response text');
        }

        $tokens[] = new Crlf("\r\n");

        yield from $tokens;
    }

    /**
     * Locate the line ending without consuming it, skipping any literal bytes.
     */
    protected function bufferLine(int $skip = 0): ?int
    {
        $offset = $this->position + $skip;

        while (true) {
            $length = strlen($this->buffer);

            if ($offset < $length && ($end = strpos($this->buffer, "\n", $offset)) !== false) {
                return $end;
            }

            $offset = max($offset, $length);
            $data = $this->stream->fgets();

            if ($data === false || $data === '') {
                return null;
            }

            $this->buffer .= $data;
        }
    }

    /**
     * Read the next token, including bracket groups and partial offsets.
     */
    public function nextToken(): ?Token
    {
        return $this->readToken(allowBrackets: false);
    }

    /**
     * Read a token using the delimiters for the current response.
     */
    protected function readToken(bool $allowBrackets): ?Token
    {
        $this->skipWhitespace();

        $char = $this->peek();

        if ($char === null || $char === '') {
            return null;
        }

        if ($char === "\n") {
            // Discard a stray line feed so the next read can make progress.
            $this->resetBuffer();

            return null;
        }

        if ($char === "\r") {
            $this->advance();

            if (! $this->consume("\n")) {
                throw new ImapParserException('Expected LF after CR');
            }

            return new Crlf("\r\n");
        }

        // BINARY fetch responses use the same literal framing with a "~" prefix.
        if ($char === '~') {
            $this->fillBuffer(2);

            if (substr($this->buffer, $this->position, 2) === '~{') {
                $this->advance();

                return $this->readLiteral();
            }
        }

        return match (true) {
            $char === '(' => new ListOpen($this->take(1)),
            $char === ')' => new ListClose($this->take(1)),
            $char === '"' => $this->readQuotedString(),
            $char === '{' => $this->readLiteral(),
            $allowBrackets => $this->readNumberOrAtom(static::DATA_DELIMITERS),
            $char === '[' => new ResponseCodeOpen($this->take(1)),
            $char === ']' => new ResponseCodeClose($this->take(1)),
            $char === '<' => $this->readEmailAddress(),
            default => $this->readNumberOrAtom(static::STRUCTURED_DELIMITERS),
        };
    }

    /**
     * Parse the optional bracketed response code at the start of the response text.
     *
     * @return list<Token>
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#section-9
     */
    protected function readResponseCode(): array
    {
        if (! $this->consume(' [')) {
            return [];
        }

        $start = $this->position - 1;
        $name = $this->readText(' ]');

        if (! Assert::isAtom($name)) {
            return [];
        }

        $arguments = [];

        if ($this->consume(' ')) {
            $arguments = $this->readCodeArguments(strtoupper($name));

            if (! $arguments) {
                return [];
            }
        }

        if (! $this->consume(']')) {
            return [];
        }

        // Preserve bracketed text like "[Folder]name" verbatim.
        if (! in_array($this->peek(), [' ', "\r"], true)) {
            $prefix = substr($this->buffer, $start, $this->position - $start);

            return [new Text($prefix.$this->readText())];
        }

        return [new ResponseCodeOpen('['), new Atom($name), ...$arguments, new ResponseCodeClose(']')];
    }

    /**
     * Parse response code arguments, preserving unknown formats as text.
     *
     * @return list<Token>
     */
    protected function readCodeArguments(string $name): array
    {
        return match (ImapResponseCode::tryFrom($name)) {
            ImapResponseCode::BadCharset => $this->readCharsets(),
            ImapResponseCode::BadUrl, ImapResponseCode::Referral => [$this->readUrl($name)],
            ImapResponseCode::PermanentFlags, ImapResponseCode::MailboxId => $this->readAtomList(),
            ImapResponseCode::Capability, ImapResponseCode::AppendUid, ImapResponseCode::CopyUid,
            ImapResponseCode::Modified, ImapResponseCode::HighestModSeq, ImapResponseCode::UidNext,
            ImapResponseCode::UidValidity, ImapResponseCode::Unseen, ImapResponseCode::MessageLimit => $this->readCodeAtoms(),
            default => [new Text($this->readText(']'))],
        };
    }

    /**
     * Read the atoms and numbers in a space-separated code.
     *
     * @return list<Number|Atom>
     */
    protected function readCodeAtoms(): array
    {
        return array_map(
            fn (string $value): Atom|Number => ctype_digit($value) ? new Number($value) : new Atom($value),
            preg_split('/ +/', $this->readText(']'), flags: PREG_SPLIT_NO_EMPTY)
        );
    }

    /**
     * Read a parenthesized list and treat every value as an atom.
     *
     * @return list<Token>
     */
    protected function readAtomList(): array
    {
        $value = $this->readText(']');

        if (! str_starts_with($value, '(') || ! str_ends_with($value, ')')) {
            return [];
        }

        $atoms = preg_split('/ +/', substr($value, 1, -1), flags: PREG_SPLIT_NO_EMPTY);

        return [
            new ListOpen('('),
            ...array_map(fn (string $atom) => new Atom($atom), $atoms),
            new ListClose(')'),
        ];
    }

    /**
     * Read the character sets listed in a BADCHARSET response code.
     *
     * @return list<Token>
     */
    protected function readCharsets(): array
    {
        $this->skipWhitespace();

        if ($this->peek() !== '(') {
            return [new Text($this->readText(']'))];
        }

        $tokens = [$this->nextToken()];

        while (true) {
            $this->skipWhitespace();

            if ($this->peek() === ')') {
                $tokens[] = $this->nextToken();

                return $tokens;
            }

            // An unquoted charset name can contain a closing bracket.
            $tokens[] = $this->readString(' )');

            if (! in_array($this->peek(), [' ', ')'], true)) {
                throw new ImapParserException('Expected a space or closing parenthesis after charset');
            }
        }
    }

    /**
     * Read the URL from a BADURL or REFERRAL response code.
     */
    protected function readUrl(string $name): Token
    {
        $url = $name === ImapResponseCode::Referral->value && $this->peek() === '{'
            ? new Atom($this->readText(']'))
            : $this->readString(']');

        // The first closing bracket may belong to an IPv6 address in the URL.
        if ($url instanceof Atom && str_contains($url->value(), '[') && $this->consume(']')) {
            return new Atom($url->value().']'.$this->readText(']'));
        }

        return $url;
    }

    /**
     * Read a response code argument as a quoted string, literal or atom.
     */
    protected function readString(string $delimiters): Token
    {
        if ($this->peek() === '"') {
            return $this->readQuotedString();
        }

        if ($this->peek() === '{') {
            $length = $this->readLiteralLength();

            if ($this->bufferLine($length) === null) {
                throw new ImapParserException('Incomplete response code literal');
            }

            return $this->readLiteral($length);
        }

        $value = $this->readText($delimiters);

        if ($value === '') {
            throw new ImapParserException('Expected a string in response code');
        }

        return new Atom($value);
    }

    /**
     * Consume the given bytes only if they are next in the stream.
     */
    protected function consume(string $value): bool
    {
        $length = strlen($value);

        $this->fillBuffer($length);

        if (substr($this->buffer, $this->position, $length) !== $value) {
            return false;
        }

        $this->advance($length);

        return true;
    }

    /**
     * Read text up to a delimiter, a line break, or a NUL byte.
     */
    protected function readText(string $delimiters = ''): string
    {
        return $this->readUntil($delimiters."\r\n\0");
    }

    /**
     * Read up to the first delimiter, even when the value spans several buffers.
     */
    protected function readUntil(string $delimiters): string
    {
        $value = '';

        while (true) {
            $this->fillBuffer(1);

            $length = strcspn($this->buffer, $delimiters, $this->position);

            if ($length === 0) {
                return $value;
            }

            $value .= $this->take($length);
        }
    }

    /**
     * Skips whitespace characters (spaces and tabs only, preserving CRLF).
     */
    protected function skipWhitespace(): void
    {
        while (true) {
            $this->fillBuffer(1);

            $length = strspn($this->buffer, " \t", $this->position);

            if ($length === 0) {
                return;
            }

            $this->advance($length);
        }
    }

    /**
     * Read a quoted string and decode its escape sequences.
     */
    protected function readQuotedString(): QuotedString
    {
        // Skip the opening quote.
        $this->advance();

        $value = '';

        while (true) {
            $value .= $this->readUntil("\"\\\r\n");
            $char = $this->peek();

            if ($char === '"') {
                $this->advance();

                return new QuotedString($value);
            }

            if ($char !== '\\') {
                throw new ImapParserException(sprintf(
                    'Unterminated quoted string at buffer offset %d. Buffer: "%s"',
                    $this->position,
                    substr($this->buffer, max(0, $this->position - 10), 20)
                ));
            }

            $this->advance(); // Skip the backslash.
            $this->fillBuffer(1);

            $escaped = $this->peek();

            if ($escaped === null || $escaped === "\r" || $escaped === "\n") {
                throw new ImapParserException('Unterminated escape sequence in quoted string');
            }

            $value .= $escaped;
            $this->advance();
        }
    }

    /**
     * Read the literal byte count and leave the cursor at the start of the data.
     */
    protected function readLiteralLength(): int
    {
        // Skip the opening '{'.
        $this->advance();

        $numStr = $this->readUntil("}\r\n");

        if ($this->peek() !== '}') {
            throw new ImapParserException('Unterminated literal specifier');
        }

        if (! preg_match('/^\d+\+?$/D', $numStr)) {
            throw new ImapParserException('Invalid literal length');
        }

        $this->advance();
        $this->fillBuffer(2);

        if (substr($this->buffer, $this->position, 2) !== "\r\n") {
            throw new ImapParserException('Expected CRLF after literal specifier');
        }

        // advance() could discard the marker before we confirm the code.
        $this->position += 2;

        return (int) $numStr;
    }

    /**
     * Read a literal, reusing the length when parsing a response code.
     */
    protected function readLiteral(?int $length = null): Literal
    {
        $length ??= $this->readLiteralLength();

        return new Literal($this->newLiteralBuffer($length));
    }

    /**
     * Choose storage before reading the first byte of the literal.
     */
    protected function newLiteralBuffer(int $length): LiteralBufferInterface
    {
        $chunks = $this->literalChunks($length);

        return $length > StreamBuffer::MEMORY_LIMIT
            ? new StreamBuffer($chunks)
            : new StringBuffer(implode('', iterator_to_array($chunks, false)));
    }

    /**
     * Consume exactly the declared bytes, starting with any already buffered data.
     *
     * @return Generator<int, string>
     */
    protected function literalChunks(int $remaining): Generator
    {
        while ($remaining > 0) {
            $length = min(8192, $remaining);
            $chunk = $this->take($length);

            if ($chunk === '') {
                $chunk = $this->stream->read($length);
            }

            if ($chunk === false || $chunk === '') {
                throw new ImapStreamException('Unexpected end of stream while trying to fill the buffer');
            }

            $remaining -= strlen($chunk);

            yield $chunk;
        }
    }

    /**
     * Read a number, NIL or an atom using the delimiters for this response.
     */
    protected function readNumberOrAtom(string $delimiters): Token
    {
        $value = $this->readAtomValue($delimiters.static::CONTROL_CHARACTERS);
        $next = $this->peek();

        if (ctype_digit($value) && ($next === null || str_contains($delimiters, $next))) {
            return new Number($value);
        }

        return strcasecmp($value, 'NIL') === 0 ? new Nil($value) : new Atom($value);
    }

    /**
     * Read at least one character using the delimiters for the current field.
     */
    protected function readAtomValue(string $delimiters): string
    {
        $value = $this->readUntil($delimiters);

        if ($value === '') {
            $char = $this->peek();

            if ($char === null) {
                throw new ImapStreamException('Unexpected end of stream while reading atom');
            }

            throw new ImapParserException(sprintf(
                'Unexpected byte 0x%02X in response at buffer offset %d',
                ord($char),
                $this->position
            ));
        }

        return $value;
    }

    /**
     * Read an email address enclosed in angle brackets.
     */
    protected function readEmailAddress(): EmailAddress
    {
        $this->advance();

        $value = $this->readUntil('>');

        if ($this->peek() === null) {
            throw new ImapParserException('Unterminated email address, expected ">"');
        }

        $this->advance();

        return new EmailAddress($value);
    }

    /**
     * Buffer the requested number of bytes or stop when the stream returns no data.
     */
    protected function fillBuffer(int $length): void
    {
        if (isset($this->buffer[$this->position + $length - 1])) {
            return;
        }

        // Read until the requested number of bytes is available.
        while ((strlen($this->buffer) - $this->position) < $length) {
            $data = $this->stream->fgets();

            // If the stream did not return any data, we will stop
            // filling the buffer until another read is attempted.
            if ($data === false || $data === '') {
                return;
            }

            $this->buffer .= $data;
        }
    }

    /**
     * Peeks at the current character in the buffer without advancing the position.
     */
    protected function peek(): ?string
    {
        return $this->buffer[$this->position] ?? null;
    }

    /**
     * Consume up to the given number of bytes from the current buffer.
     */
    protected function take(int $length): string
    {
        $value = substr($this->buffer, $this->position, $length);

        $this->advance(strlen($value));

        return $value;
    }

    /**
     * Advance the buffer position by the given number of bytes.
     */
    protected function advance(int $n = 1): void
    {
        $this->position += $n;

        // If we have consumed the entire buffer, reset it.
        if ($this->position >= strlen($this->buffer)) {
            $this->resetBuffer();
        }
    }

    /**
     * Reset the buffer and its position.
     */
    protected function resetBuffer(): void
    {
        $this->buffer = '';
        $this->position = 0;
    }
}
