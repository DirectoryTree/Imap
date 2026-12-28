<?php

use DirectoryTree\Imap\Collections\VanishedCollection;
use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Fetch\ChangedSince;
use DirectoryTree\Imap\FetchResult;
use DirectoryTree\Imap\Identifiers;
use DirectoryTree\Imap\Vanished;

test('fetch applies later flag and modification sequence updates while preserving the original replies', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* 2 FETCH (UID 7 FLAGS (\Seen) MODSEQ (4) BODY[TEXT]<0> "abc")',
        '* 2 FETCH (MODSEQ (6))',
        '* 2 FETCH (UID 7 FLAGS (\Seen \Flagged))',
        'TAG2 OK Fetched',
    ]);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $result = $connection->fetch(7, 'BODY[TEXT]<0.3>');
    $message = $result->messages()->first();

    expect($result->messages())->toHaveCount(1)
        ->and($message->uid())->toBe(7)
        ->and($message->get('BODY[TEXT]<0>'))->toBe('abc')
        ->and($message->flags())->toBe(['\Seen', '\Flagged'])
        ->and($message->modSequence())->toBe(6)
        ->and($result->responses()->fetches())->toHaveCount(3)
        ->and((string) $result->responses()[1])->toBe('* 2 FETCH (MODSEQ (6))');
});

test('fetch matches requested items across interleaved replies for different messages', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* 1 FETCH (FLAGS (\Deleted))',
        '* 1 FETCH (UID 7 BODY[TEXT] "first")',
        '* 2 FETCH (UID 9 BODY[TEXT] "second")',
        '* 3 FETCH (UID 11 BODY[TEXT] "unrequested" MODSEQ (99))',
        '* 2 FETCH (MODSEQ (8))',
        '* 1 FETCH (MODSEQ (6))',
        '* 4 FETCH (UID 13 FLAGS (\Seen))',
        'TAG2 OK Fetched',
    ]);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $messages = $connection->fetch([7, 9, 13], ['BODY.PEEK[TEXT]', 'MODSEQ'])->messages();

    expect($messages)->toHaveCount(2)
        ->and($messages[0]->body())->toBe('first')
        ->and($messages[0]->modSequence())->toBe(6)
        ->and($messages[0]->has('FLAGS'))->toBeFalse()
        ->and($messages[1]->body())->toBe('second')
        ->and($messages[1]->modSequence())->toBe(8);
});

test('fetch keeps lazy previews returned as text, an empty string or NIL', function (string $preview) {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* 1 FETCH (UID 1 FLAGS (\Recent) PREVIEW NIL)',
        '* 2 FETCH (UID 2 FLAGS () PREVIEW "Hello")',
        '* 3 FETCH (UID 3 FLAGS () PREVIEW "")',
        '* 4 FETCH (UID 4 FLAGS (\Seen))',
        'TAG2 OK Fetched',
    ]);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $messages = $connection->fetch('1:4', ['FLAGS', $preview])->messages();

    $connection->stream()->assertWritten("TAG2 UID FETCH 1:4 (FLAGS {$preview})");

    expect($messages)->toHaveCount(3)
        ->and($messages->find(1)->flags())->toBe(['\Recent'])
        ->and($messages->find(1)->has('PREVIEW'))->toBeTrue()
        ->and($messages->find(1)->get('PREVIEW', 'missing'))->toBeNull()
        ->and($messages->find(2)->get('PREVIEW'))->toBe('Hello')
        ->and($messages->find(2)->get($preview))->toBe('Hello')
        ->and($messages->find(3)->get('PREVIEW'))->toBe('')
        ->and($messages->find(4))->toBeNull();
})->with(['PREVIEW (LAZY)', 'preview (lazy x-custom)']);

test('uid fetch stops matching by sequence number after a removal', function (string $removal) {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* 2 FETCH (UID 7 FLAGS (\Seen))',
        '* 2 FETCH (MODSEQ (6))',
        $removal,
        '* 2 FETCH (FLAGS () MODSEQ (8))',
        'TAG2 OK Fetched',
    ]);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $message = $connection->fetch(7, 'FLAGS')->messages()->first();

    expect($message->flags())->toBe(['\Seen'])
        ->and($message->modSequence())->toBe(6);
})->with(['* 1 EXPUNGE', '* VANISHED 3']);

test('historical removals leave current fetch sequence numbers intact', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        '* ENABLED QRESYNC',
        'TAG1 OK ENABLE completed',
        'TAG2 OK SELECT completed',
        '* 2 FETCH (UID 7 FLAGS (\Seen))',
        '* VANISHED (EARLIER) 3:4',
        '* 2 FETCH (MODSEQ (6))',
        'TAG3 OK Fetched',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('QRESYNC');
    $connection->select('INBOX');

    $result = $connection->fetch([3, 7], 'FLAGS', modifiers: new ChangedSince(4, vanished: true));

    expect($result->messages()->find(7)->modSequence())->toBe(6)
        ->and($result->vanishedUids()->all())->toBe([3]);
});

test('uid fetch follows an explicit uid when its sequence number changes', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* 2 FETCH (UID 7 BODY[TEXT] "first")',
        '* 1 EXPUNGE',
        '* 2 FETCH (UID 9 BODY[TEXT] "second")',
        '* 1 FETCH (UID 7 FLAGS ())',
        '* 2 FETCH (MODSEQ (8))',
        '* 1 FETCH (MODSEQ (6))',
        'TAG2 OK Fetched',
    ]);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $messages = $connection->fetch([7, 9], 'BODY[TEXT]')->messages();

    expect($messages)->toHaveCount(2)
        ->and($messages->find(7)->sequenceNumber())->toBe(1)
        ->and($messages->find(7)->modSequence())->toBe(6)
        ->and($messages->find(9)->modSequence())->toBe(8);
});

test('fetch by sequence number combines split attributes without requiring a UID', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* 2 FETCH (FLAGS ())',
        '* 2 FETCH (MODSEQ (6))',
        'TAG2 OK Fetched',
    ]);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $messages = $connection->fetch(2, ['FLAGS', 'MODSEQ'], ImapIdentifier::SequenceNumber)->messages();

    expect($messages)->toHaveCount(1)
        ->and($messages[0]->sequenceNumber())->toBe(2)
        ->and($messages[0]->modSequence())->toBe(6);
});

test('vanished uids remain lazy across groups and preserve unique encounter order', function () {
    $result = new FetchResult(vanished: new VanishedCollection([
        new Vanished('3,1,3'),
        new Vanished('1:4294967295'),
    ]));

    $uids = $result->vanishedUids();

    expect($uids)->toBeInstanceOf(Identifiers::class);
    expect($uids->take(5)->all())->toBe([3, 1, 2, 4, 5]);
    expect($uids->take(5)->all())->toBe([3, 1, 2, 4, 5]);

    $filtered = $result->vanished()->forMessageSet('1:3,4294967295');

    expect($filtered->uids()->all())->toBe([3, 1, 2, 4294967295]);
});

test('vanished UIDs expand each range in ascending order and skip duplicates across groups', function () {
    $groups = [
        new Vanished('7:4', earlier: true),
        new Vanished('5:9,4294967295'),
    ];

    $result = new FetchResult(vanished: new VanishedCollection($groups));

    $uids = $result->vanishedUids();
    $groups[] = new Vanished('4294967295,3');
    $updated = new FetchResult(vanished: new VanishedCollection($groups));

    expect($uids->all())->toBe([4, 5, 6, 7, 8, 9, 4294967295]);
    expect($updated->vanishedUids()->all())->toBe([4, 5, 6, 7, 8, 9, 4294967295, 3]);
});
