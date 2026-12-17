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
     * Escape a string for use in a list.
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
        // If the string doesn't contain any '&' character, it's not UTF-7 encoded.
        if (! str_contains($string, '&')) {
            return $string;
        }

        // Handle the special case of '&-' which represents '&' in UTF-7.
        if ($string === '&-') {
            return '&';
        }

        // Direct implementation of IMAP's modified UTF-7 decoding.
        return preg_replace_callback('/&([^-]*)-?/', function (array $matches) {
            /** @var array{0: string, 1: string, 2?: string} $matches */
            // If it's just an ampersand.
            if ($matches[1] === '') {
                return '&';
            }

            // If it's the special case for ampersand.
            if ($matches[1] === '-') {
                return '&';
            }

            // Convert modified base64 to standard base64.
            $base64 = strtr($matches[1], ',', '/');

            // Add padding if necessary.
            switch (strlen($base64) % 4) {
                case 1: $base64 .= '===';
                    break;
                case 2: $base64 .= '==';
                    break;
                case 3: $base64 .= '=';
                    break;
            }

            // Decode base64 to binary.
            $binary = base64_decode($base64, true);

            if ($binary === false) {
                // If decoding fails, return the original string.
                return '&'.$matches[1].($matches[2] ?? '');
            }

            $result = '';

            // Convert binary UTF-16BE to UTF-8.
            for ($i = 0; $i < strlen($binary); $i += 2) {
                if (isset($binary[$i + 1])) {
                    $char = (ord($binary[$i]) << 8) | ord($binary[$i + 1]);

                    if ($char < 0x80) {
                        $result .= chr($char);
                    } elseif ($char < 0x800) {
                        $result .= chr(0xC0 | ($char >> 6)).chr(0x80 | ($char & 0x3F));
                    } else {
                        $result .= chr(0xE0 | ($char >> 12)).chr(0x80 | (($char >> 6) & 0x3F)).chr(0x80 | ($char & 0x3F));
                    }
                }
            }

            return $result;
        }, $string);
    }

    /**
     * Encode a UTF-8 string to modified UTF-7 (IMAP specific).
     */
    public static function toImapUtf7(string $string): string
    {
        $result = '';
        $buffer = '';

        // Iterate over each character in the UTF-8 string.
        for ($i = 0; $i < mb_strlen($string, 'UTF-8'); $i++) {
            $char = mb_substr($string, $i, 1, 'UTF-8');

            // Convert character to its UTF-16BE code unit (for deciding if ASCII).
            $ord = unpack('n', mb_convert_encoding($char, 'UTF-16BE', 'UTF-8'))[1];

            // Handle printable ASCII characters (0x20 - 0x7E) except '&'
            if ($ord >= 0x20 && $ord <= 0x7E && $char !== '&') {
                // If there is any buffered non-ASCII content, flush it as a base64 section.
                if ($buffer !== '') {
                    // Encode the buffer to UTF-16BE, then to base64, swap '/' for ',', trim '=' padding, and wrap with '&' and '-'.
                    $result .= '&'.rtrim(strtr(base64_encode(mb_convert_encoding($buffer, 'UTF-16BE', 'UTF-8')), '/', ','), '=').'-';
                    $buffer = '';
                }

                // Append the ASCII character as-is.
                $result .= $char;

                continue;
            }

            // Special handling for literal '&' which becomes '&-'
            if ($char === '&') {
                // Flush any buffered non-ASCII content first.
                if ($buffer !== '') {
                    $result .= '&'.rtrim(strtr(base64_encode(mb_convert_encoding($buffer, 'UTF-16BE', 'UTF-8')), '/', ','), '=').'-';
                    $buffer = '';
                }

                // '&' is encoded as '&-'
                $result .= '&-';

                continue;
            }

            // Buffer non-ASCII characters for later base64 encoding.
            $buffer .= $char;
        }

        // After the loop, flush any remaining buffered non-ASCII content.
        if ($buffer !== '') {
            $result .= '&'.rtrim(strtr(base64_encode(mb_convert_encoding($buffer, 'UTF-16BE', 'UTF-8')), '/', ','), '=').'-';
        }

        return $result;
    }
}
