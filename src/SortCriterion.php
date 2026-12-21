<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Enums\ImapSortKey;
use DirectoryTree\Imap\Enums\SortDirection;

class SortCriterion
{
    /**
     * Define the field and direction to sort by.
     */
    public function __construct(
        public ImapSortKey $key,
        public SortDirection $direction = SortDirection::Ascending,
    ) {}

    /**
     * Get the IMAP SORT criterion.
     */
    public function toImap(): string
    {
        return match ($this->direction) {
            SortDirection::Ascending => $this->key->value,
            SortDirection::Descending => "REVERSE {$this->key->value}",
        };
    }
}
