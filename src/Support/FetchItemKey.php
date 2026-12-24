<?php

namespace DirectoryTree\Imap\Support;

use DirectoryTree\Imap\Connection\Responses\Data\ListData;
use DirectoryTree\Imap\Connection\Responses\Data\ResponseCodeData;
use DirectoryTree\Imap\Connection\Tokens\QuotedString;
use DirectoryTree\Imap\FetchItemInterface;

class FetchItemKey
{
    protected const HEADER_FIELDS = '(?:\d+\.)*HEADER\.FIELDS(?:\.NOT)?';

    /**
     * Get the response key for a requested fetch item or attribute name.
     */
    public static function normalize(FetchItemInterface|string $item): string
    {
        $key = strtoupper($item instanceof FetchItemInterface ? $item->key() : $item);

        if (str_starts_with($key, 'PREVIEW (') && str_ends_with($key, ')')) {
            return 'PREVIEW';
        }

        // Responses omit PEEK and the requested length, keeping only the offset.
        if (str_contains($key, '.PEEK[')) {
            $key = preg_replace('/^(BODY|BINARY)\.PEEK\[/', '$1[', $key);
        }

        if (str_starts_with($key, 'BODY[') || str_starts_with($key, 'BINARY[')) {
            $key = preg_replace('/<(\d+)\.\d+>$/', '<$1>', $key);
        }

        if (! str_contains($key, 'HEADER.FIELDS')
            || ! preg_match('/\ABODY\[('.static::HEADER_FIELDS.') \((.+)\)\](<\d+>)?\z/s', $key, $matches)) {
            return $key;
        }

        $fields = array_map(static::decodeHeaderField(...), explode(' ', $matches[2]));

        return static::headerFields($matches[1], $fields).($matches[3] ?? '');
    }

    /**
     * Build the key from a parsed section, using the field names decoded by the tokenizer.
     */
    public static function fromSection(string $item, ResponseCodeData $section): string
    {
        $item = strtoupper($item);

        if ($item === 'BODY' && static::isHeaderFieldList($section)) {
            return static::headerFields($section->name(), $section->tokenAt(1)->values());
        }

        return $item.strtoupper((string) $section);
    }

    /**
     * Determine whether the section selects or excludes a list of header fields.
     */
    public static function isHeaderFieldList(?ResponseCodeData $section): bool
    {
        return $section?->tokenAt(1) instanceof ListData
            && preg_match('/\A'.static::HEADER_FIELDS.'\z/', $section->name());
    }

    /**
     * Decode a quoted or literal field name in a string lookup.
     */
    protected static function decodeHeaderField(string $field): string
    {
        return match (true) {
            str_starts_with($field, '"') => strtr(substr($field, 1, -1), ['\\"' => '"', '\\\\' => '\\']),
            str_contains($field, "\r\n") => explode("\r\n", $field, 2)[1],
            default => $field,
        };
    }

    /**
     * Equivalent header lists share one key regardless of case, order or duplicates.
     *
     * @param  list<string>  $fields
     */
    protected static function headerFields(string $section, array $fields): string
    {
        $names = [];

        foreach ($fields as $field) {
            $name = strtoupper($field);

            $names[$name] = Assert::isAtom($name) ? $name : new QuotedString($name);
        }

        ksort($names, SORT_STRING);

        return 'BODY['.$section.' ('.implode(' ', $names).')]';
    }
}
