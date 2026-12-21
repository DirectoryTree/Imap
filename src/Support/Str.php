<?php

namespace DirectoryTree\Imap\Support;

class Str
{
    /**
     * Determine if the given string contains only ASCII characters.
     */
    public static function isAscii(string $value): bool
    {
        return ! preg_match('/[^\x00-\x7F]/', $value);
    }

    /**
     * Remove control characters and escape backslashes and double quotes for an IMAP quoted string.
     */
    public static function escape(string $string): string
    {
        // Remove newlines and control characters (ASCII 0-31 and 127).
        $string = preg_replace('/[\r\n\x00-\x1F\x7F]/', '', $string);

        // Escape backslashes first to avoid double-escaping and then escape double quotes.
        return str_replace(['\\', '"'], ['\\\\', '\\"'], $string);
    }

    /**
     * Decode a modified UTF-7 string (IMAP specific) to UTF-8.
     */
    public static function fromImapUtf7(string $string): string
    {
        return preg_replace_callback('/&[A-Za-z0-9+,]*-/', function (array $matches): string {
            return mb_check_encoding($matches[0], 'UTF7-IMAP')
                ? mb_convert_encoding($matches[0], 'UTF-8', 'UTF7-IMAP')
                : $matches[0];
        }, $string);
    }

    /**
     * Encode a UTF-8 string to modified UTF-7 (IMAP specific).
     */
    public static function toImapUtf7(string $string): string
    {
        return mb_convert_encoding($string, 'UTF7-IMAP', 'UTF-8');
    }
}
