<?php

namespace DirectoryTree\Imap\Connection;

use DirectoryTree\Imap\Connection\Streams\FakeStream;

class FakeConnection extends ImapConnection
{
    /**
     * Create a connection with the given server responses.
     */
    public function __construct(array $responses = [])
    {
        $stream = new FakeStream;

        $stream->open();
        $stream->feed($responses);

        parent::__construct($stream);
    }

    /**
     * Get the fake stream to queue responses or assert what was written.
     */
    public function stream(): FakeStream
    {
        return $this->stream;
    }
}
