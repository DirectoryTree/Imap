<?php

namespace DirectoryTree\Imap\Connection\Events;

use DirectoryTree\Imap\Connection\Responses\Response;

readonly class ResponseReceived
{
    /**
     * Record the response and whether TLS was active when it arrived.
     */
    public function __construct(
        public Response $response,
        public bool $encrypted,
    ) {}
}
