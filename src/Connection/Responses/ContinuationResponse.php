<?php

namespace DirectoryTree\Imap\Connection\Responses;

class ContinuationResponse extends Response
{
    /**
     * Continuation data begins immediately after the "+" marker.
     */
    protected const DATA_OFFSET = 1;
}
