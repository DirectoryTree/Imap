<?php

use DirectoryTree\Imap\Connection\Streams\ImapStream;

test('a stream created from a string preserves line endings and literal bytes', function () {
    $stream = ImapStream::fromString("{3}\r\na\0b");

    expect($stream->fgets())->toBe("{3}\r\n");
    expect($stream->read(3))->toBe("a\0b");
    expect($stream->fgets())->toBeFalse();
});
