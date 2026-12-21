<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Enums\ImapSortKey;
use DirectoryTree\Imap\Enums\ImapSortDirection;

class ImapSortCriterion
{
    /**
     * Define the field and direction to sort by.
     */
    public function __construct(
        public ImapSortKey $key,
        public ImapSortDirection $direction = ImapSortDirection::Ascending,
    ) {}

    /**
     * Get the IMAP SORT criterion.
     */
    public function toImap(): string
    {
        return match ($this->direction) {
            ImapSortDirection::Ascending => $this->key->value,
            ImapSortDirection::Descending => "REVERSE {$this->key->value}",
        };
    }
}
