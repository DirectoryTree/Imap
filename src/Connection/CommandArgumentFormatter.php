<?php

namespace DirectoryTree\Imap\Connection;

use DirectoryTree\Imap\Support\Assert;
use DirectoryTree\Imap\Support\Str;
use InvalidArgumentException;
use SensitiveParameter;

class CommandArgumentFormatter
{
    /**
     * Format the values as a parenthesized IMAP list, including nested lists.
     */
    public static function list(array $list): string
    {
        $values = [];

        foreach ($list as $value) {
            if (is_array($value)) {
                $values[] = static::list($value);
            } else {
                $values[] = $value;
            }
        }

        return sprintf('(%s)', implode(' ', $values));
    }

    /**
     * Format one or more strings as quoted strings or IMAP literals.
     */
    public static function literal(#[SensitiveParameter] array|string $string): array|string
    {
        if (is_array($string)) {
            $result = [];

            foreach ($string as $value) {
                $result[] = static::literal($value);
            }

            return $result;
        }

        Assert::hasNoNullBytes($string);

        if (preg_match('/[^\x20-\x7E]/', $string)) {
            return ['{'.strlen($string).'}', $string];
        }

        return '"'.Str::escape($string).'"';
    }

    /**
     * Validate the charset name and quote it when needed.
     */
    public static function charset(string $charset): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $charset)) {
            throw new InvalidArgumentException('Invalid IMAP charset.');
        }

        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $charset)) {
            return $charset;
        }

        return '"'.Str::escape($charset).'"';
    }

    /**
     * Validate and return an IMAP atom.
     */
    public static function atom(string $atom): string
    {
        if (! Assert::isAtom($atom)) {
            throw new InvalidArgumentException('Invalid IMAP atom.');
        }

        return $atom;
    }

    /**
     * Validate the atoms in a list, preserving nested lists.
     */
    public static function atoms(array $atoms): array
    {
        return array_map(
            fn (array|string $atom) => is_array($atom)
                ? static::atoms($atom)
                : static::atom($atom),
            $atoms,
        );
    }

    /**
     * Validate and return an IMAP flag.
     */
    public static function flag(string $flag): string
    {
        Assert::isValidFlag($flag);

        return $flag;
    }

    /**
     * Validate and return a SASL mechanism name.
     */
    public static function mechanism(string $mechanism): string
    {
        if (! preg_match('/\A[A-Z0-9_-]{1,20}\z/', $mechanism)) {
            throw new InvalidArgumentException('Invalid SASL mechanism.');
        }

        return $mechanism;
    }

    /**
     * Make a parenthesized list of strings or NIL values, preserving literal boundaries.
     *
     * @param  array<string|null>  $values
     */
    public static function literalList(array $values): array
    {
        if (! $values) {
            return ['()'];
        }

        $tokens = array_map(
            fn (?string $value) => is_null($value) ? 'NIL' : static::literal($value),
            array_values($values)
        );

        $last = count($tokens) - 1;

        if (is_array($tokens[0])) {
            $tokens[0][0] = '('.$tokens[0][0];
        } else {
            $tokens[0] = '('.$tokens[0];
        }

        if (is_array($tokens[$last])) {
            $tokens[$last] = new ImapCommandArgument([$tokens[$last], ')']);
        } else {
            $tokens[$last] .= ')';
        }

        return $tokens;
    }
}
