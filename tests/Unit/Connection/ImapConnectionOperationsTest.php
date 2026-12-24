<?php

use DirectoryTree\Imap\Connection\CommandArgumentFormatter;
use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Enums\ImapSortKey;
use DirectoryTree\Imap\Exceptions\ImapCommandException;
use DirectoryTree\Imap\Exceptions\ImapConnectionClosedException;
use DirectoryTree\Imap\Exceptions\ImapResponseException;
use DirectoryTree\Imap\ImapSort;
use DirectoryTree\Imap\ImapSortCriterion;
use DirectoryTree\Imap\SearchResult;
use DirectoryTree\Imap\Store\ModifierInterface;
use DirectoryTree\Imap\Store\UnchangedSince;
use DirectoryTree\Imap\StoreResult;

test('store supports adding removing and replacing flags', function (?string $mode, bool $silent, string $item) {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        'TAG2 OK STORE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $result = $connection->store([1, 2, 4], '\\Seen', mode: $mode, silent: $silent);

    $stream->assertWritten("TAG2 UID STORE 1:2,4 $item (\\Seen)");
    expect($result)->toBeInstanceOf(StoreResult::class);
    expect($result->response()->successful())->toBeTrue();
})->with([
    'add' => ['+', false, '+FLAGS'],
    'remove' => ['-', false, '-FLAGS'],
    'replace' => [null, false, 'FLAGS'],
    'add silently' => ['+', true, '+FLAGS.SILENT'],
    'remove silently' => ['-', true, '-FLAGS.SILENT'],
    'replace silently' => [null, true, 'FLAGS.SILENT'],
]);

test('non silent store combines split message attributes and retains raw responses', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        '* 1 FETCH (UID 7 FLAGS (\\Seen))',
        '* 1 FETCH (UID 7 MODSEQ (44))',
        'TAG2 OK STORE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $result = $connection->store(7, '\\Seen', silent: false);

    $stream->assertWritten('TAG2 UID STORE 7 +FLAGS (\\Seen)');
    expect($result->messages())->toHaveCount(1);
    expect($result->messages()[0]->uid())->toBe(7);
    expect($result->messages()[0]->flags())->toBe(['\\Seen']);
    expect($result->messages()[0]->modSequence())->toBe(44);
    expect($result->responses())->toHaveCount(3);
    expect($result->modified()->all())->toBe([]);
});

test('silent store retains returned modification sequences', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        '* 1 FETCH (UID 7 MODSEQ (44))',
        'TAG2 OK STORE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $result = $connection->store(7, '\\Seen');

    $stream->assertWritten('TAG2 UID STORE 7 +FLAGS.SILENT (\\Seen)');
    expect($result->messages()[0]->modSequence())->toBe(44);
});

test('conditional store returns conflicting sequence numbers', function (string $status) {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        '* 1 FETCH (FLAGS (\\Seen) MODSEQ (44))',
        "TAG2 $status [MODIFIED 2:3] Conditional STORE completed",
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $result = $connection->store(
        '1:3', '\\Seen', mode: null, silent: false,
        identifier: ImapIdentifier::SequenceNumber,
        modifiers: new UnchangedSince(43),
    );

    $stream->assertWritten('TAG2 STORE 1:3 (UNCHANGEDSINCE 43) FLAGS (\\Seen)');
    expect($result->modified()->all())->toBe([2, 3]);
    expect($result->messages()[0]->flags())->toBe(['\\Seen']);
    expect($result->messages()[0]->modSequence())->toBe(44);
    expect($result->response()->successful())->toBe($status === 'OK');
})->with(['OK', 'NO']);

test('the command after a conditional store conflict still requires an OK response', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        'tag2 BAD Unrelated command',
        'TAG2 NO [MODIFIED 7] Message changed',
        'TAG3 NO Permission denied',
    ]);
    $connection->connect('localhost');
    $connection->select('INBOX');

    $result = $connection->store(7, '\\Seen', modifiers: new UnchangedSince(43));

    expect($result->modified()->all())->toBe([7]);
    expect(fn (): TaggedResponse => $connection->noop())
        ->toThrow(ImapCommandException::class, 'TAG3 NO Permission denied');

    $connection->disconnect();
});

test('store rejects failures that are not conditional conflicts', function (string $response) {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        $response,
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    expect(fn () => $connection->store(7, '\\Seen'))
        ->toThrow(ImapCommandException::class);
})->with([
    'TAG2 NO Permission denied',
    'TAG2 nO Permission denied',
    'TAG2 BAD Invalid arguments',
    'TAG2 BAD [MODIFIED 7] Invalid arguments',
    'TAG2 bAd [MODIFIED 7] Invalid arguments',
]);

test('store combines modifiers in one list and preserves a zero checkpoint', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        'TAG2 OK [MODIFIED 7] Conditional STORE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $custom = new class implements ModifierInterface
    {
        public function toImap(): string
        {
            return 'X-CUSTOM';
        }
    };

    $result = $connection->store(7, '\\Seen', '+', true, ImapIdentifier::Uid, new UnchangedSince(0), $custom);

    $stream->assertWritten('TAG2 UID STORE 7 (UNCHANGEDSINCE 0 X-CUSTOM) +FLAGS.SILENT (\\Seen)');
    expect($result->modified()->all())->toBe([7]);
});

test('search supports both identifier types without changing search criteria', function (ImapIdentifier $identifier, string $command) {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        '* ESEARCH (TAG "other") UID ALL 99',
        '* SEARCH 2 3',
        'TAG2 OK SEARCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $result = $connection->search(['UID 7:9'], identifier: $identifier);

    $stream->assertWritten("TAG2 $command UID 7:9");
    expect($result)->toBeInstanceOf(SearchResult::class)
        ->and($result->identifiers()->all())->toBe([2, 3])
        ->and((string) $result->response())->toBe('* SEARCH 2 3');
})->with([
    [ImapIdentifier::Uid, 'UID SEARCH'],
    [ImapIdentifier::SequenceNumber, 'SEARCH'],
]);

test('search returns the ESEARCH response for its command tag and identifier type', function (ImapIdentifier $identifier, string $expected, array $ids) {
    $connection = ImapConnection::fake([
        '* PREAUTH Welcome',
        'TAG1 OK SELECT completed',
        '* SEARCH 99',
        '* ESEARCH UID ALL 99',
        '* ESEARCH (TAG "tag2") UID ALL 88',
        '* ESEARCH (TAG "TAG2") ALL 1:3',
        '* ESEARCH (TAG "TAG2") UID ALL 7:9',
        '* SEARCH 77',
        'TAG2 OK SEARCH completed',
    ]);
    $connection->connect('localhost');
    $connection->select('INBOX');

    $result = $connection->search(['ALL'], identifier: $identifier);

    expect((string) $result->response())->toBe($expected)
        ->and($result->identifiers()->all())->toBe($ids);

    $connection->disconnect();
})->with([
    [ImapIdentifier::Uid, '* ESEARCH (TAG "TAG2") UID ALL 7:9', [7, 8, 9]],
    [ImapIdentifier::SequenceNumber, '* ESEARCH (TAG "TAG2") ALL 1:3', [1, 2, 3]],
]);

test('search saves results for a subsequent fetch without receiving identifiers', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Welcome',
        'TAG1 OK SELECT completed',
        '* 5 EXISTS',
        'TAG2 OK SEARCH completed',
        '* 2 FETCH (UID 7 FLAGS (\\Seen))',
        'TAG3 OK FETCH completed',
    ]);
    $connection->connect('localhost');
    $connection->select('INBOX');

    $result = $connection->search(['UNSEEN'], return: ['SAVE']);

    $connection->stream()->assertWritten("TAG2 UID SEARCH RETURN (SAVE) UNSEEN\r\n");
    expect($result->response())->toBeNull()
        ->and($result->identifiers()->isEmpty())->toBeTrue()
        ->and($result->count())->toBeNull()
        ->and($result->responses()->toArray())->toBe([
            ['*', '5', 'EXISTS'],
            ['TAG2', 'OK', 'SEARCH completed'],
        ]);

    $messages = $connection->fetch('$', 'FLAGS')->messages();

    $connection->stream()->assertWritten("TAG3 UID FETCH $ (FLAGS)\r\n");
    expect($messages->first()->uid())->toBe(7);
});

test('search sends return options before the charset and preserves literal criteria', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Welcome',
        'TAG1 OK SELECT completed',
        '+ Ready for literal',
        '* SEARCH 99',
        '* ESEARCH (TAG "TAG2") UID COUNT 10',
        '* ESEARCH (TAG "TAG2") max 7 X-INFO (MIN 1) count 3 all 3:4,7 min 3',
        'TAG2 OK SEARCH completed',
    ]);
    $connection->connect('localhost');
    $connection->select('INBOX');

    $result = $connection->search(
        ['SUBJECT', CommandArgumentFormatter::literal('café')],
        'UTF-8',
        ImapIdentifier::SequenceNumber,
        ['SAVE', 'MIN', 'MAX', 'COUNT', 'ALL'],
    );

    $connection->stream()->assertWritten("TAG2 SEARCH RETURN (SAVE MIN MAX COUNT ALL) CHARSET UTF-8 SUBJECT {5}\r\n");
    $connection->stream()->assertWritten("café\r\n");
    expect($result->min())->toBe(3)
        ->and($result->max())->toBe(7)
        ->and($result->count())->toBe(3)
        ->and($result->identifiers()->all())->toBe([3, 4, 7]);
});

test('search exposes only the values returned by the server', function (string $option, string $items, ?int $min, ?int $max, ?int $count, array $ids) {
    $connection = ImapConnection::fake([
        '* PREAUTH Welcome',
        'TAG1 OK SELECT completed',
        '* ESEARCH (TAG "TAG2") UID'.$items,
        'TAG2 OK SEARCH completed',
    ]);
    $connection->connect('localhost');
    $connection->select('INBOX');

    $result = $connection->search(['UNSEEN'], return: [$option]);

    expect($result->min())->toBe($min)
        ->and($result->max())->toBe($max)
        ->and($result->count())->toBe($count)
        ->and($result->identifiers()->all())->toBe($ids);
})->with([
    ['MIN', ' MIN 7', 7, null, null, []],
    ['MAX', ' MAX 9', null, 9, null, []],
    ['COUNT', ' COUNT 0', null, null, 0, []],
    ['ALL', ' ALL 7:9', null, null, null, [7, 8, 9]],
    ['MIN', '', null, null, null, []],
]);

test('search requires a matching response unless only saving results', function (array $return) {
    $connection = ImapConnection::fake([
        '* PREAUTH Welcome',
        'TAG1 OK SELECT completed',
        '* ESEARCH (TAG "other") UID COUNT 1',
        '* ESEARCH (TAG "TAG2") COUNT 1',
        ...($return ? ['* SEARCH 99'] : []),
        'TAG2 OK SEARCH completed',
    ]);
    $connection->connect('localhost');
    $connection->select('INBOX');

    expect(fn () => $connection->search(['ALL'], return: $return))->toThrow(ImapResponseException::class);
})->with([
    [[]],
    [['ALL']],
    [['SAVE', 'COUNT']],
]);

test('search propagates a rejected save', function () {
    $connection = ImapConnection::fake(['* PREAUTH Welcome', 'TAG1 OK SELECT completed', 'TAG2 NO [NOTSAVED] Cannot save results']);
    $connection->connect('localhost');
    $connection->select('INBOX');

    expect(fn () => $connection->search(['ALL'], return: ['save']))->toThrow(ImapCommandException::class);
});

test('extended search reads identifiers only from the top-level ALL item', function (string $reply, array $expected) {
    $connection = ImapConnection::fake([
        '* PREAUTH Welcome',
        'TAG1 OK SELECT completed',
        $reply,
        'TAG2 OK SEARCH completed',
    ]);
    $connection->connect('localhost');
    $connection->select('INBOX');

    $result = $connection->search(['ALL']);

    expect($result->identifiers()->all())->toBe($expected);

    $connection->disconnect();
})->with([
    'no matches' => ['* ESEARCH (TAG "TAG2") UID', []],
    'count only' => ['* ESEARCH (TAG "TAG2") UID COUNT 0', []],
    'mixed case and ranges' => ['* esearch (tag "TAG2") uid count 3 all 12,5:4 max 12', [12, 5, 4]],
    'nested extension' => ['* ESEARCH (TAG "TAG2") UID X-INFO (ALL 99) ALL 7:8', [7, 8]],
]);

test('extended search keeps ranges compact until the identifiers are read', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Welcome',
        'TAG1 OK SELECT completed',
        '* ESEARCH (TAG "TAG2") UID ALL 1:4294967295 MODSEQ 1236',
        'TAG2 OK SEARCH completed',
    ]);
    $connection->connect('localhost');
    $connection->select('INBOX');

    $result = $connection->search(['MODSEQ 1234']);

    expect(unserialize(serialize($result))->identifiers()->take(3)->all())->toBe([1, 2, 3]);

    $connection->disconnect();
});

test('sort supports both identifier types', function (ImapIdentifier $identifier, string $command) {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        '* SORT 3 2',
        'TAG2 OK SORT completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');
    $sort = new ImapSort(new ImapSortCriterion(ImapSortKey::Arrival));

    $result = $connection->sort($sort, ['ALL'], identifier: $identifier);

    $stream->assertWritten("TAG2 $command (ARRIVAL) UTF-8 ALL");
    expect($result)->toBeInstanceOf(SearchResult::class)
        ->and($result->identifiers()->all())->toBe([3, 2])
        ->and((string) $result->response())->toBe('* SORT 3 2');
})->with([
    [ImapIdentifier::Uid, 'UID SORT'],
    [ImapIdentifier::SequenceNumber, 'SORT'],
]);

test('search results keep the modification sequence separate from identifiers', function (string $command) {
    $connection = ImapConnection::fake([
        '* PREAUTH Welcome',
        'TAG1 OK SELECT completed',
        '* 5 EXISTS',
        "* $command 42 7 (MODSEQ 1236)",
        "TAG2 OK $command completed",
    ]);
    $connection->connect('localhost');
    $connection->select('INBOX');

    $result = $command === 'SEARCH'
        ? $connection->search(['MODSEQ 1234'])
        : $connection->sort(new ImapSort(new ImapSortCriterion(ImapSortKey::Date)), ['MODSEQ 1234']);

    expect($result->identifiers()->all())->toBe([42, 7])
        ->and((string) $result->response())->toBe("* $command 42 7 (MODSEQ 1236)")
        ->and($result->responses()->toArray())->toBe([
            ['*', '5', 'EXISTS'],
            ['*', $command, '42', '7', ['MODSEQ', '1236']],
            ['TAG2', 'OK', "$command completed"],
        ]);

    $connection->disconnect();
})->with(['SEARCH', 'SORT']);

test('copy and move support both identifier types', function (string $method, ImapIdentifier $identifier, string $command) {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        "TAG2 OK $command completed",
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $result = $connection->{$method}('1:3', 'Archive', identifier: $identifier);

    $stream->assertWritten("TAG2 $command 1:3 \"Archive\"");
    expect($result->response()->successful())->toBeTrue();
})->with([
    ['copy', ImapIdentifier::Uid, 'UID COPY'],
    ['copy', ImapIdentifier::SequenceNumber, 'COPY'],
    ['move', ImapIdentifier::Uid, 'UID MOVE'],
    ['move', ImapIdentifier::SequenceNumber, 'MOVE'],
]);

test('get quota sends the matching command', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        '* QUOTA "root" (STORAGE 10 100)',
        'TAG1 OK GETQUOTA completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $response = $connection->getQuota('root');

    $stream->assertWritten('TAG1 GETQUOTA "root"');
    expect((string) $response)->toBe('* QUOTA "root" (STORAGE 10 100)');
});

test('get quota root preserves the mailbox mapping and each quota response', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        '* QUOTAROOT "INBOX" "root" "other"',
        '* QUOTA "root" (STORAGE 10 100)',
        '* QUOTA "other" (MESSAGE 2 20)',
        '* 5 EXISTS',
        'TAG1 OK GETQUOTAROOT completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $responses = $connection->getQuotaRoot('INBOX');

    $stream->assertWritten('TAG1 GETQUOTAROOT "INBOX"');
    expect($responses)->toHaveCount(3);
    expect((string) $responses->first())->toBe('* QUOTAROOT "INBOX" "root" "other"');
    expect((string) $responses->last())->toBe('* QUOTA "other" (MESSAGE 2 20)');
});

test('get quota root preserves a mailbox with no quota roots', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        '* QUOTAROOT "INBOX"',
        'TAG1 OK GETQUOTAROOT completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $responses = $connection->getQuotaRoot('INBOX');

    expect($responses)->toHaveCount(1);
    expect((string) $responses->first())->toBe('* QUOTAROOT "INBOX"');
});

test('logout closes the local connection when the server closes before completion', function () {
    $stream = new FakeStream;
    $stream->feed('* OK Welcome to IMAP');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $stream->setMeta('eof', true);

    expect(fn () => $connection->logout())->toThrow(ImapConnectionClosedException::class);
    expect($connection->connected())->toBeFalse();
    $stream->assertWritten('TAG1 LOGOUT');
});
