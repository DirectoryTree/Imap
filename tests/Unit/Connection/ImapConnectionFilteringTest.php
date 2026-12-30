<?php

use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Enums\ImapResponseType;
use DirectoryTree\Imap\FetchedMessageData;

test('filtering untagged responses by name preserves keys and server order', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        '* 0 Exists',
        '* Ok [UIDVALIDITY 42] UIDs valid',
        '* 0 Recent',
        'TAG1 OK SELECT completed',
    ]);
    $connection->connect('imap.example.com');

    $result = $connection->select('INBOX');
    $responses = $result->responses();

    expect($result->exists())->toBe(0);
    expect($result->recent())->toBe(0);
    expect(array_keys($responses->untagged()->all()))->toBe([0, 1, 2]);
    expect(array_keys($responses->untagged(ImapResponseType::Recent, ImapResponseType::Exists)->all()))->toBe([0, 2]);
    expect($responses->untagged(ImapResponseType::Fetch))->toBeEmpty();

    $matches = $responses->untagged('ok');
    expect($matches)->toHaveCount(1);
    $status = $matches->first();
    expect($status->name())->toBe('OK');
    expect($status->number())->toBeNull();
    expect($status->type()->value())->toBe('Ok');
    expect((string) $responses->first())->toBe('* 0 Exists');
    $connection->disconnect();
});

test('response types and extension names can be matched together without changing the original tokens', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        '* 3 ExIsTs',
        '* OK Still here',
        '* X-Notice enabled',
        'TAG1 OK SELECT completed',
    ]);
    $connection->connect('imap.example.com');

    $responses = $connection->select('INBOX')->responses();
    $matches = $responses->untagged('x-notice', ImapResponseType::Exists);

    expect($matches->all())->toBe([0 => $responses[0], 2 => $responses[2]]);
    expect($matches[0]->is(ImapResponseType::Exists))->toBeTrue();
    expect($matches[0]->is(ImapResponseType::Recent))->toBeFalse();
    expect($matches[0]->number())->toBe(3);
    expect($matches[2]->is('x-notice'))->toBeTrue();
    expect($matches[2]->name())->toBe('X-NOTICE');
    expect($matches[2]->type()->value())->toBe('X-Notice');
});

test('fetch and store exclude updates outside the requested message set', function (array|int|string $set, string $command, ImapIdentifier $identifier) {
    $uid = $identifier === ImapIdentifier::Uid ? 7 : 70;
    $number = $identifier === ImapIdentifier::Uid ? 3 : 7;
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* 99 FETCH (FLAGS (\\Answered))',
        '* 8 FETCH (UID 8 FLAGS (\\Flagged))',
        "* $number FETCH (UID $uid FLAGS (\\Seen))",
        'TAG2 OK Completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $result = $command === 'fetch'
        ? $connection->fetch($set, 'FLAGS', identifier: $identifier)
        : $connection->store($set, '\\Seen', silent: false, identifier: $identifier);

    expect($result->messages())->toHaveCount(1);
    expect($result->messages()[0]->uid())->toBe($uid);
    expect($result->messages()[0]->flags())->toBe(['\\Seen']);
    expect($result->responses())->toHaveCount(4);
    expect((string) $result->responses()->untagged()[1])->toBe('* 8 FETCH (UID 8 FLAGS (\\Flagged))');
})->with([
    'integer' => [7],
    'array' => [[1, 7, 9]],
    'string' => ['7'],
    'ascending range' => ['5:7'],
    'descending range' => ['7:5'],
    'mixed ranges' => ['1,5:7,9'],
])->with(['fetch', 'store'])->with([ImapIdentifier::Uid, ImapIdentifier::SequenceNumber]);

test('sequence addressed results do not require a uid', function (string $command) {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* 8 FETCH (FLAGS (\\Flagged))',
        '* 7 FETCH (FLAGS (\\Seen))',
        'TAG2 OK Completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $result = $command === 'fetch'
        ? $connection->fetch(7, 'FLAGS', identifier: ImapIdentifier::SequenceNumber)
        : $connection->store(7, '\\Seen', identifier: ImapIdentifier::SequenceNumber);

    expect($result->messages())->toHaveCount(1);
    expect($result->messages()[0]->sequenceNumber())->toBe(7);
    expect($result->messages()[0]->flags())->toBe(['\\Seen']);
    expect($result->responses())->toHaveCount(3);
})->with(['fetch', 'store']);

test('fetch and store filter large sparse message sets', function (string $command) {
    $set = range(1, 1999, 2);
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* 1 FETCH (UID 1 FLAGS (\\Seen))',
        '* 2 FETCH (UID 1000 FLAGS (\\Flagged))',
        '* 3 FETCH (UID 1001 FLAGS (\\Seen))',
        '* 4 FETCH (UID 1999 FLAGS (\\Seen))',
        'TAG2 OK Completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $result = $command === 'fetch'
        ? $connection->fetch($set, 'FLAGS')
        : $connection->store($set, '\\Seen', silent: false);

    expect(array_map(fn (FetchedMessageData $message): int => $message->uid(), $result->messages()->all()))->toBe([1, 1001, 1999]);
})->with(['fetch', 'store']);

test('fetch and store filter overlapping message ranges', function (string $command, ImapIdentifier $identifier) {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* 4 FETCH (UID 4 FLAGS (\\Flagged))',
        '* 7 FETCH (UID 7 FLAGS (\\Seen))',
        '* 10 FETCH (UID 10 FLAGS (\\Seen))',
        '* 17 FETCH (UID 17 FLAGS (\\Flagged))',
        '* 19 FETCH (UID 19 FLAGS (\\Seen))',
        'TAG2 OK Completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $result = $command === 'fetch'
        ? $connection->fetch('10:5,1:7,20:18', 'FLAGS', identifier: $identifier)
        : $connection->store('10:5,1:7,20:18', '\\Seen', silent: false, identifier: $identifier);

    expect(array_map(fn (FetchedMessageData $message): int => $message->uid(), $result->messages()->all()))->toBe([4, 7, 10, 19]);
})->with(['fetch', 'store'])->with([ImapIdentifier::Uid, ImapIdentifier::SequenceNumber]);

test('server resolved sets do not discard potentially requested messages', function (string $set, string $command) {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* 3 FETCH (UID 7 FLAGS (\\Seen))',
        'TAG2 OK Completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $result = $command === 'fetch'
        ? $connection->fetch($set, 'FLAGS')
        : $connection->store($set, '\\Seen');

    expect($result->messages())->toHaveCount(1);
    expect($result->messages()[0]->uid())->toBe(7);
})->with(['*', '999:*', '*:999', '$', '1:4294967295'])->with(['fetch', 'store']);
