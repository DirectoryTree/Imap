<?php

use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Enums\ImapResponseCode;
use DirectoryTree\Imap\Enums\ImapResponseType;
use DirectoryTree\Imap\Enums\ImapSortKey;
use DirectoryTree\Imap\Exceptions\ImapCommandException;
use DirectoryTree\Imap\FetchedResponse;
use DirectoryTree\Imap\ImapSort;
use DirectoryTree\Imap\ImapSortCriterion;
use DirectoryTree\Imap\Selection\QuickResync;

test('uid fetch merges UIDFETCH attributes by UID without assigning sequence numbers', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        '* ENABLED UIDONLY',
        'TAG1 OK Enabled',
        'TAG2 OK Selected',
        '* 7 uidfetch (FLAGS (\Seen work[done))',
        '* 9 UIDFETCH (BODY[TEXT]<0> "two" UID 9 FLAGS ())',
        '* VANISHED 8',
        '* 7 UIDFETCH (BODY[TEXT]<0> "one")',
        '* 11 UIDFETCH (FLAGS () BODY[TEXT]<0> "old")',
        'TAG3 OK Fetched',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('UIDONLY');
    $connection->select();

    $result = $connection->fetch('7:9', ['uid', 'FLAGS', 'BODY.PEEK[TEXT]<0.3>']);
    $messages = $result->messages();

    expect($messages)->toHaveCount(2)
        ->and($messages->find(7)->sequenceNumber())->toBeNull()
        ->and($messages->find(7)->flags())->toBe(['\Seen', 'work[done'])
        ->and($messages->find(7)->get('BODY[TEXT]<0>'))->toBe('one')
        ->and($messages->find(9)->get('UID'))->toBe(9)
        ->and($messages->find(9)->only('FLAGS')->uid())->toBe(9)
        ->and($messages->find(9)->get('BODY[TEXT]<0>'))->toBe('two')
        ->and($result->vanishedUids()->all())->toBe([8])
        ->and($result->responses()->fetches())->toHaveCount(4);
});

test('uid store merges updates for the requested UID and preserves each UIDFETCH reply', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        '* ENABLED UIDONLY',
        'TAG1 OK Enabled',
        'TAG2 OK Selected',
        '* 7 UIDFETCH (FLAGS ())',
        '* 9 UIDFETCH (FLAGS (\Flagged))',
        '* 7 UIDFETCH (FLAGS (\Seen))',
        'TAG3 OK Stored',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('UIDONLY');
    $connection->select();

    $result = $connection->store(7, '\Seen', silent: false);
    $fetches = FetchedResponse::collect($result->responses());

    expect($result->messages())->toHaveCount(1)
        ->and($result->messages()->find(7)->flags())->toBe(['\Seen'])
        ->and($fetches)->toHaveCount(3)
        ->and($fetches[0]->response()->is(ImapResponseType::UidFetch))->toBeTrue()
        ->and($fetches[0]->identifier(ImapIdentifier::SequenceNumber))->toBeNull()
        ->and($fetches[0]->data()->flags())->toBe([])
        ->and($fetches[1]->identifier(ImapIdentifier::Uid))->toBe(9)
        ->and($fetches[2]->data()->flags())->toBe(['\Seen'])
        ->and($fetches->forMessageSet('1:*', ImapIdentifier::SequenceNumber))->toBeEmpty();
});

test('uidonly rejects commands using sequence numbers before writing', function (string $method, array $arguments) {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        '* ENABLED uidonly',
        'TAG1 OK Enabled',
        'TAG2 OK Selected',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('UIDONLY');
    $connection->select();

    expect(fn () => $connection->{$method}(...$arguments, identifier: ImapIdentifier::SequenceNumber))
        ->toThrow(InvalidArgumentException::class, 'UIDONLY');

    $connection->stream()->assertNotWritten('TAG3');
})->with([
    ['fetch', [1, 'FLAGS']],
    ['store', [1, '\Seen']],
    ['copy', [1, 'Archive']],
    ['move', [1, 'Archive']],
    ['search', [['ALL']]],
    ['sort', [new ImapSort(new ImapSortCriterion(ImapSortKey::Date)), ['ALL']]],
]);

test('advertising UIDONLY without confirming it still permits sequence numbers', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 ENABLE UIDONLY QRESYNC] Ready',
        '* ENABLED QRESYNC',
        'TAG1 OK Enabled',
        'TAG2 OK Selected',
        '* 1 FETCH (UID 7 FLAGS ())',
        'TAG3 OK Fetched',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('UIDONLY', 'QRESYNC');
    $connection->select('INBOX', new QuickResync(777, 42, 7, [1, 7]));

    $message = $connection->fetch(1, 'FLAGS', ImapIdentifier::SequenceNumber)->messages()->first();

    expect($message->uid())->toBe(7)
        ->and($message->sequenceNumber())->toBe(1);
});

test('uidonly permits quick resync without sequence match data', function (string $method) {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        '* ENABLED UIDONLY QRESYNC',
        'TAG1 OK Enabled',
        '* 1 EXISTS',
        '* VANISHED (EARLIER) 8',
        '* 7 UIDFETCH (FLAGS (\Seen) MODSEQ (43))',
        'TAG2 OK Selected',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('UIDONLY', 'QRESYNC');

    expect(fn () => $connection->{$method}('INBOX', new QuickResync(777, 42, '7:8', [1, 7])))
        ->toThrow(InvalidArgumentException::class, 'UIDONLY');
    $connection->stream()->assertNotWritten('TAG2');

    $selection = $connection->{$method}('INBOX', new QuickResync(777, 42, '7:8'));

    $connection->stream()->assertWritten('TAG2 '.strtoupper($method).' "INBOX" (QRESYNC (777 42 7:8))');
    expect($selection->changes()->messages()->find(7)->modSequence())->toBe(43)
        ->and($selection->changes()->vanishedUids()->all())->toBe([8])
        ->and($selection->updates()->all())->toBe(array_slice($selection->responses()->all(), 0, 3));
})->with(['select', 'examine']);

test('uidonly reports vanished UIDs for expunge without quick resync', function (?string $set, string $command) {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        '* ENABLED UIDONLY',
        'TAG1 OK Enabled',
        'TAG2 OK Selected',
        '* VANISHED 7:9',
        'TAG3 OK Expunged',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('UIDONLY');
    $connection->select();

    $result = $connection->expunge($set);

    $connection->stream()->assertWritten("TAG3 $command\r\n");
    expect($result->sequenceNumbers())->toBe([])
        ->and($result->vanishedUids()->all())->toBe([7, 8, 9]);
})->with([[null, 'EXPUNGE'], ['7:9', 'UID EXPUNGE 7:9']]);

test('uidonly leaves raw search criteria to the caller and exposes UIDREQUIRED errors', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        '* ENABLED UIDONLY',
        'TAG1 OK Enabled',
        'TAG2 OK Selected',
        'TAG3 BAD [UIDREQUIRED] Sequence numbers are not allowed',
        '* SEARCH 7',
        'TAG4 OK Searched',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('UIDONLY');
    $connection->select();

    expect(fn () => $connection->search(['1:10']))->toThrow(function (ImapCommandException $e) {
        expect($e->response()->code()->is(ImapResponseCode::UidRequired))->toBeTrue();
    });

    expect($connection->search(['UID', '1:10'])->identifiers()->all())->toBe([7]);
    $connection->stream()->assertWritten('TAG3 UID SEARCH 1:10');
    $connection->stream()->assertWritten('TAG4 UID SEARCH UID 1:10');
});
