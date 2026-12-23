<?php

namespace DirectoryTree\Imap;

interface RequiresEnablementInterface
{
    /**
     * Get the capability that must be enabled for this request, if any.
     */
    public function capability(): ?string;
}
