<?php

namespace DirectoryTree\Imap\Connection;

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
use DirectoryTree\Imap\Exceptions\ImapParserException;
use DirectoryTree\Imap\Exceptions\ImapStreamException;
use Generator;

class ImapTokenizer
{
    /**
     * Response token delimiters. Only readLiteral() treats "}" as a delimiter.
     */
    protected const DELIMITERS = ' ()[]{<>';

    /**
     * Atom delimiters, control characters (0x00–0x1F), and DEL (0x7F).
     */
    protected const ATOM_DELIMITERS = self::DELIMITERS
        ."\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F"
        ."\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F";

    /**
     * The current position in the buffer.
     */
    protected int $position = 0;

    /**
     * The buffer of characters read from the stream.
     */
    protected string $buffer = '';

    /**
     * Keep the original bytes until a leading bracket group is confirmed as a code.
     */
    protected bool $readingText = false;

    /**
     * Constructor.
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
     * A status or continuation can start with a code followed by free-form text.
     *
     * @return Generator<int, Token>
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#section-7.1
     */
    public function responseText(): Generator
    {
        $this->readingText = true;

        try {
            foreach ($this->readResponsePrefix() as $token) {
                yield $token;
            }

            if ($this->consume(' ')) {
                yield new Text($this->readUntil("\r\n\0"));
            }

            if ($this->consume("\r\n")) {
                yield new Crlf("\r\n");
            }
        } finally {
            $this->readingText = false;

            if ($this->peek() === null) {
                $this->resetBuffer();
            }
        }
    }

    /**
     * Returns the next token from the stream.
     */
    public function nextToken(): ?Token
    {
        $this->skipWhitespace();

        // Retry if whitespace scanning stopped after an empty read.
        $this->fillBuffer(1);

        $char = $this->peek();

        if ($char === null || $char === '') {
            return null;
        }

        // Check for line feed.
        if ($char === "\n") {
            // With a valid IMAP response, we should never reach this point,
            // but in case we receive a malformed response, we will reset
            // the buffer and return null to prevent an infinite loop.
            $this->resetBuffer();

            return null;
        }

        // Check for carriage return. (\r\n)
        if ($char === "\r") {
            $this->advance(); // Consume CR

            $this->fillBuffer(1);

            if ($this->peek() !== "\n") {
                throw new ImapParserException('Expected LF after CR');
            }

            $this->advance(); // Consume LF (\n)

            return new Crlf("\r\n");
        }

        // Check for parameter list opening.
        if ($char === '(') {
            $this->advance();

            return new ListOpen('(');
        }

        // Check for a parameter list closing.
        if ($char === ')') {
            $this->advance();

            return new ListClose(')');
        }

        // Check for a response group open.
        if ($char === '[') {
            $this->advance();

            return new ResponseCodeOpen('[');
        }

        // Check for response group close.
        if ($char === ']') {
            $this->advance();

            return new ResponseCodeClose(']');
        }

        // Check for angle bracket open (email addresses).
        if ($char === '<') {
            $this->advance();

            return $this->readEmailAddress();
        }

        // Check for quoted string.
        if ($char === '"') {
            return $this->readQuotedString();
        }

        // Check for literal block open.
        if ($char === '{') {
            return $this->readLiteral();
        }

        // BINARY fetch responses use the same literal framing with a "~" prefix.
        if ($char === '~') {
            $this->fillBuffer(2);

            if (substr($this->buffer, $this->position, 2) === '~{') {
                $this->advance();

                return $this->readLiteral();
            }
        }

        // Otherwise, parse a number or atom.
        return $this->readNumberOrAtom();
    }

    /**
     * Only a complete bracket group followed by a space or CRLF is a code.
     *
     * @return list<Token>
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#section-9
     */
    protected function readResponsePrefix(): array
    {
        if (! $this->consume(' [')) {
            return [];
        }

        $start = $this->position;
        $name = $this->readUntil(" ]\r\n\0");
        $arguments = $this->consume(' ') ? $this->readCodeArguments(strtoupper($name)) : [];

        if ($name === '' || ! $this->consume(']') || ! $this->isTextBoundary()) {
            $prefix = substr($this->buffer, $start, $this->position - $start);

            return [new Text('['.$prefix.$this->readUntil("\r\n\0"))];
        }

        return [new ResponseCodeOpen('['), new Atom($name), ...$arguments, new ResponseCodeClose(']')];
    }

    /**
     * Determine whether the code is separated from any following text.
     */
    protected function isTextBoundary(): bool
    {
        $this->fillBuffer(1);

        return in_array($this->peek(), [' ', "\r"], true);
    }

    /**
     * Keep extension arguments as text unless their syntax is known.
     *
     * @return list<Token>
     */
    protected function readCodeArguments(string $name): array
    {
        return match ($name) {
            'BADCHARSET', 'PERMANENTFLAGS' => $this->readCodeList(),
            'BADURL', 'REFERRAL' => [$this->readUrl()],
            'CAPABILITY', 'APPENDUID', 'COPYUID', 'MODIFIED', 'HIGHESTMODSEQ',
            'UIDNEXT', 'UIDVALIDITY', 'UNSEEN' => $this->readCodeAtoms(),
            default => [new Text($this->readUntil("]\r\n\0"))],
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
            preg_split('/ +/', $this->readUntil("]\r\n\0"), flags: PREG_SPLIT_NO_EMPTY)
        );
    }

    /**
     * An unquoted character set can itself contain a closing bracket.
     *
     * @return list<Token>
     */
    protected function readCodeList(): array
    {
        $this->skipWhitespace();

        if ($this->peek() !== '(') {
            return [new Text($this->readUntil("]\r\n\0"))];
        }

        $tokens = [$this->nextToken()];

        while (true) {
            $this->skipWhitespace();

            if ($this->peek() === ')') {
                $tokens[] = $this->nextToken();

                return $tokens;
            }

            $tokens[] = $this->readString(' )');
        }
    }

    /**
     * A URL may contain a bracketed IPv6 address.
     */
    protected function readUrl(): Token
    {
        $url = $this->readString(']');

        if ($url instanceof Atom && str_contains($url->value, '[') && $this->consume(']')) {
            $url->value .= ']'.$this->readUntil("]\r\n\0");
        }

        return $url;
    }

    /**
     * Read a response code string in any of its three forms.
     */
    protected function readString(string $delimiters): Token
    {
        $this->fillBuffer(1);

        if (in_array($this->peek(), ['"', '{'], true)) {
            return $this->nextToken();
        }

        $value = $this->readUntil($delimiters."\r\n\0");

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

            $value .= substr($this->buffer, $this->position, $length);

            $this->advance($length);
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
     * Reads a quoted string token.
     *
     * Quoted strings are enclosed in double quotes and may contain escaped characters.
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
     * Reads a literal token.
     *
     * Literal blocks in IMAP have the form {<length>}\r\n<data>.
     */
    protected function readLiteral(): Literal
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

        if (! $this->consume("\r\n")) {
            throw new ImapParserException('Expected CRLF after literal specifier');
        }

        $length = (int) $numStr;
        $literal = substr($this->buffer, $this->position, $length);
        $this->advance(strlen($literal));

        $remaining = $length - strlen($literal);

        if ($remaining > 0) {
            $data = $this->stream->read($remaining);

            if ($data === false || strlen($data) !== $remaining) {
                throw new ImapStreamException('Unexpected end of stream while trying to fill the buffer');
            }

            if ($this->readingText) {
                $this->buffer .= $data;
                $this->advance($remaining);
            }

            $literal .= $data;
        }

        return new Literal($literal);
    }

    /**
     * Reads a number or atom token.
     */
    protected function readNumberOrAtom(): Token
    {
        $length = 0;

        // Look ahead without consuming digits until we can classify the token.
        do {
            $this->fillBuffer($length + 1);

            $digits = strspn($this->buffer, '0123456789', $this->position + $length);

            $length += $digits;
        } while ($digits > 0 && ! isset($this->buffer[$this->position + $length]));

        $next = $this->buffer[$this->position + $length] ?? null;

        if ($length === 0 || ($next !== null && ! $this->isDelimiter($next))) {
            return $this->readAtom();
        }

        $value = substr($this->buffer, $this->position, $length);

        $this->advance($length);

        return new Number($value);
    }

    /**
     * Reads an atom token.
     *
     * ATOMs are sequences of non-control characters that do not contain delimiters.
     */
    protected function readAtom(): Atom
    {
        $value = $this->readUntil(static::ATOM_DELIMITERS);

        // If no value was read, we will throw an exception since
        // an atom must contain at least one valid character.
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

        if (strcasecmp($value, 'NIL') === 0) {
            return new Nil($value);
        }

        return new Atom($value);
    }

    /**
     * Reads an email address token enclosed in angle brackets.
     *
     * Email addresses are enclosed in angle brackets ("<" and ">").
     *
     * For example "<johndoe@email.com>"
     */
    protected function readEmailAddress(): ?EmailAddress
    {
        $value = $this->readUntil('>');

        if ($this->peek() === null) {
            throw new ImapParserException('Unterminated email address, expected ">"');
        }

        $this->advance();

        return new EmailAddress($value);
    }

    /**
     * Fills the buffer with at least the given length in characters from the stream.
     */
    protected function fillBuffer(int $length): void
    {
        if (isset($this->buffer[$this->position + $length - 1])) {
            return;
        }

        // Read until the requested number of bytes is available.
        while ((strlen($this->buffer) - $this->position) < $length) {
            $data = $this->stream->fgets();

            if ($this->readingText && $data === '') {
                $data = $this->stream->fgets();
            }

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
     * Advances the internal pointer by the given number of characters.
     */
    protected function advance(int $n = 1): void
    {
        $this->position += $n;

        // If we have consumed the entire buffer, reset it.
        if (! $this->readingText && $this->position >= strlen($this->buffer)) {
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

    /**
     * Determine if the given character is a delimiter for tokenizing responses.
     */
    protected function isDelimiter(string $char): bool
    {
        return str_contains(static::DELIMITERS, $char);
    }
}
