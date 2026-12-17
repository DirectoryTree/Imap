<?php

namespace DirectoryTree\Imap\Selection;

class CondStore implements OptionInterface
{
    /**
     * {@inheritDoc}
     */
    public function capability(): string
    {
        return 'CONDSTORE';
    }

    /**
     * {@inheritDoc}
     */
    public function toImap(): string
    {
        return 'CONDSTORE';
    }
}
