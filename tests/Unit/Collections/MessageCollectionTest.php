<?php

use DirectoryTree\Imap\Collections\MessageCollection;
use DirectoryTree\Imap\FetchedMessageData;

test('find returns the first message with the requested UID and skips messages without one', function (): void {
    $first = new FetchedMessageData(['UID' => '42']);
    $messages = new MessageCollection([
        new FetchedMessageData(sequenceNumber: 42),
        $first,
        new FetchedMessageData(['UID' => 42]),
    ]);

    expect($messages->find(42))->toBe($first);
    expect($messages->find(1))->toBeNull();
});
