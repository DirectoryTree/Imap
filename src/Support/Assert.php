<?php

namespace DirectoryTree\Imap\Support;

use DirectoryTree\Imap\Enums\ImapCommandName;
use InvalidArgumentException;
use SensitiveParameter;

class Assert
{
    /**
     * Ensure the search text is valid UTF-8.
     */
    public static function isValidUtf8(string $value): void
    {
        if (! mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException('IMAP search text must be valid UTF-8.');
        }
    }

    /**
     * Ensure the command token contains no control characters.
     */
    public static function hasNoControlCharacters(string $token): void
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $token)) {
            throw new InvalidArgumentException('IMAP command syntax cannot contain control characters.');
        }
    }

    /**
     * Ensure the extension command name is a single unreserved IMAP atom.
     */
    public static function isValidExtensionCommandName(string $name): void
    {
        $name = strtoupper($name);

        if (! static::isAtom($name)
            || ImapCommandName::tryFrom($name)
            || in_array($name, ['UID', 'UNAUTHENTICATE', 'COMPRESS'], true)) {
            throw new InvalidArgumentException('Invalid or reserved IMAP extension command name.');
        }
    }

    /**
     * Check the stream mode before committing to a literal transfer.
     */
    public static function isReadableStream(mixed $stream): void
    {
        if (! is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new InvalidArgumentException('Expected a stream resource.');
        }

        $meta = stream_get_meta_data($stream);

        if (! strpbrk($meta['mode'], 'r+')) {
            throw new InvalidArgumentException('Expected a readable stream.');
        }

        // Some streams, including php://temp, omit the blocking flag.
        if (($meta['blocked'] ?? true) === false) {
            throw new InvalidArgumentException('Expected a blocking stream.');
        }
    }

    /**
     * Ensure an IMAP string contains no NUL bytes.
     */
    public static function hasNoNullBytes(#[SensitiveParameter] string $value): void
    {
        if (str_contains($value, "\0")) {
            throw new InvalidArgumentException('IMAP strings cannot contain NUL bytes.');
        }
    }

    /**
     * Ensure a literal token contains a marker and a string payload.
     */
    public static function isValidLiteralToken(#[SensitiveParameter] array $token): void
    {
        if (count($token) !== 2 || ! is_string($token[0] ?? null) || ! is_string($token[1] ?? null)) {
            throw new InvalidArgumentException('Invalid IMAP literal token.');
        }
    }

    /**
     * Ensure the literal contains the declared number of bytes.
     */
    public static function hasValidLiteralSize(#[SensitiveParameter] string $literal, int $size): void
    {
        if (strlen($literal) !== $size) {
            throw new InvalidArgumentException('IMAP literal length does not match its byte count.');
        }
    }

    /**
     * Ensure the client can send the flag in STORE and APPEND commands.
     */
    public static function isValidFlag(string $flag): void
    {
        if (strcasecmp($flag, '\\Recent') === 0) {
            throw new InvalidArgumentException('Only the server can set the \\Recent flag.');
        }

        $atom = str_starts_with($flag, '\\') ? substr($flag, 1) : $flag;

        if (! static::isAtom($atom)) {
            throw new InvalidArgumentException('Invalid IMAP flag.');
        }
    }

    /**
     * Ensure a search keyword contains a valid IMAP atom.
     *
     * @throws InvalidArgumentException
     */
    public static function isValidKeyword(string $keyword): void
    {
        if (! static::isAtom($keyword)) {
            throw new InvalidArgumentException('Invalid IMAP keyword.');
        }
    }

    /**
     * Ensure the value is a non-zero unsigned 32-bit IMAP number.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#section-9
     */
    public static function isValidNumber(int|string $number): void
    {
        if (! preg_match('/\A[1-9][0-9]*\z/', (string) $number) || $number > 4294967295) {
            throw new InvalidArgumentException('Invalid IMAP number.');
        }
    }

    /**
     * Ensure the value identifies a single BODY section, without the surrounding brackets.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#section-9
     */
    public static function isValidBodySection(string $section): void
    {
        if ($section === '') {
            return;
        }

        if (preg_match('/\A([0-9]+(?:\.[0-9]+)*)(?:\.(.+))?\z/', $section, $matches)) {
            foreach (explode('.', $matches[1]) as $number) {
                static::isValidNumber($number);
            }

            if (! isset($matches[2]) || strcasecmp($matches[2], 'MIME') === 0) {
                return;
            }

            $section = $matches[2];
        }

        if (in_array(strtoupper($section), ['HEADER', 'TEXT'], true)) {
            return;
        }

        if (! preg_match('/\AHEADER\.FIELDS(?:\.NOT)? \((.+)\)\z/i', $section, $matches)) {
            throw new InvalidArgumentException('Invalid IMAP body section.');
        }

        foreach (explode(' ', $matches[1]) as $field) {
            static::isValidHeaderName($field);

            if (strpbrk($field, '(){%*"\\') === false) {
                continue;
            }

            if (! preg_match('/\A"(?:[^"\\\\]|\\\\["\\\\])+"\z/', $field)) {
                throw new InvalidArgumentException('Invalid quoted IMAP header field name.');
            }
        }
    }

    /**
     * Ensure a header field name contains only printable ASCII excluding spaces and colons.
     */
    public static function isValidHeaderName(string $header): void
    {
        if (! preg_match('/\A[\x21-\x39\x3B-\x7E]+\z/', $header)) {
            throw new InvalidArgumentException('Invalid IMAP header field name.');
        }
    }

    /**
     * Determine if the value is a valid IMAP atom.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#section-9
     */
    public static function isAtom(string $value): bool
    {
        return $value !== '' && ! preg_match('/[^\x21-\x7E]/', $value) && strpbrk($value, '(){%*"\\]') === false;
    }
}
