<?php

namespace DirectoryTree\Imap\Connection\Responses\Data;

use DirectoryTree\Imap\Connection\Tokens\Token;

class ListData extends Data
{
    /**
     * Find the immediate successor token of the given field in the list.
     */
    public function lookup(string $field): Data|Token|null
    {
        foreach ($this->tokens as $index => $token) {
            if ((string) $token === $field) {
                return $this->tokenAt(++$index);
            }
        }

        return null;
    }

    /**
     * Convert alternating key/value tokens to an associative array.
     */
    public function toKeyValuePairs(): array
    {
        $pairs = [];

        for ($i = 0; $i < count($this->tokens) - 1; $i += 2) {
            $key = strtolower($this->tokens[$i]->value());

            $pairs[$key] = $this->tokens[$i + 1]->value();
        }

        return $pairs;
    }

    /**
     * Enclose the list in parentheses.
     */
    protected function format(array $tokens): string
    {
        return sprintf('(%s)', implode(' ', $tokens));
    }
}
