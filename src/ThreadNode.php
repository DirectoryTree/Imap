<?php

namespace DirectoryTree\Imap;

class ThreadNode
{
    /**
     * A missing parent groups replies without identifying a message.
     *
     * @param  list<ThreadNode>  $children
     */
    public function __construct(
        public readonly ?int $identifier,
        public readonly array $children = [],
    ) {}
}
