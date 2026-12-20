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
use DirectoryTree\Imap\Enums\ImapResponseCode;
use DirectoryTree\Imap\Exceptions\ImapParserException;
use DirectoryTree\Imap\Exceptions\ImapStreamException;
use DirectoryTree\Imap\Support\Assert;
use Generator;

class ImapTokenizer
{
    /**
     * Response token delimiters. Only readLiteral() treats "}" as a delimiter.
     */
    protected const DELIMITERS = ' ()[]{<>';

    /**
     * Control characters (0x00–0x1F) and DEL (0x7F).
     */
    protected const CONTROL_CHARACTERS = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F"
        ."\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F";

    protected const ATOM_DELIMITERS = self::DELIMITERS.self::CONTROL_CHARACTERS;

    protected const FLAG_DELIMITERS = ' ()]{'.self::CONTROL_CHARACTERS;

    /**
     * The current position in the buffer.
     */
    protected int $position = 0;

    /**
     * The buffer of characters read from the stream.
     */
    protected string $buffer = '';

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
     * A status or continuation can start with a code followed by free-form text.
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

            // Retry once in case the stream paused in the middle of a line.
            if ($data === '') {
                $data = $this->stream->fgets();
            }

            if ($data === false || $data === '') {
                return null;
            }

            $this->buffer .= $data;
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
     * Keep extension arguments as text unless their syntax is known.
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
            ImapResponseCode::UidValidity, ImapResponseCode::Unseen => $this->readCodeAtoms(),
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
     * Flags and mailbox IDs are atoms, even when they look like numbers or NIL.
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
     * An unquoted character set can itself contain a closing bracket.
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

            $tokens[] = $this->readString(' )');

            if (! in_array($this->peek(), [' ', ')'], true)) {
                throw new ImapParserException('Expected a space or closing parenthesis after charset');
            }
        }
    }

    /**
     * A URL may contain a bracketed IPv6 address.
     */
    protected function readUrl(string $name): Token
    {
        $url = $name === ImapResponseCode::Referral->value && $this->peek() === '{'
            ? new Atom($this->readText(']'))
            : $this->readString(']');

        if ($url instanceof Atom && str_contains($url->value, '[') && $this->consume(']')) {
            $url->value .= ']'.$this->readText(']');
        }

        return $url;
    }

    /**
     * Read a response code string in any of its three forms.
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

            return new Literal($this->take($length));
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
     * Read a literal marker and leave the cursor at the start of its data.
     *
     * Literal blocks in IMAP have the form {<length>}\r\n<data>.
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
     * Read a literal from the buffer and stream.
     */
    protected function readLiteral(): Literal
    {
        $length = $this->readLiteralLength();

        $literal = $this->take($length);

        $remaining = $length - strlen($literal);

        if ($remaining > 0) {
            $data = $this->stream->read($remaining);

            if ($data === false || strlen($data) !== $remaining) {
                throw new ImapStreamException('Unexpected end of stream while trying to fill the buffer');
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

        return new Number($this->take($length));
    }

    /**
     * Read an atom, interpreting NIL in ordinary response data.
     */
    protected function readAtom(): Atom
    {
        $value = $this->readAtomValue(static::ATOM_DELIMITERS);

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
     * Advances the internal pointer by the given number of characters.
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

    /**
     * Determine if the given character is a delimiter for tokenizing responses.
     */
    protected function isDelimiter(string $char): bool
    {
        return str_contains(static::DELIMITERS, $char);
    }
}
