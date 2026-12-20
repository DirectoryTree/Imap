<?php

namespace DirectoryTree\Imap\Connection\Events;

use DirectoryTree\Imap\Connection\Responses\Response;

class ResponseReceived
{
    /**
     * The parsed response and whether TLS was active when it arrived.
     */
    public function __construct(
        public readonly Response $response,
        public readonly bool $encrypted,
    ) {}
}
