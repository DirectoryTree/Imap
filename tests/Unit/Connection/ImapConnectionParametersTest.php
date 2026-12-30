<?php

use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Enums\ImapResponseType;
use DirectoryTree\Imap\Enums\ImapSortKey;
use DirectoryTree\Imap\Exceptions\ImapCapabilityException;
use DirectoryTree\Imap\Fetch\ChangedSince;
use DirectoryTree\Imap\FetchItemInterface;
use DirectoryTree\Imap\ImapSort;
use DirectoryTree\Imap\ImapSortCriterion;
use DirectoryTree\Imap\Selection\QuickResync;

test('authenticate rejects invalid SASL mechanisms before writing', function (string $mechanism) {
    $stream = new FakeStream;
    $stream->feed('* OK Ready');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->authenticate($mechanism)->current())
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
})->with(['', 'plain', 'BAD MECHANISM', "XOAUTH2\r\nTAG2 LOGOUT", str_repeat('A', 21)]);

test('enable rejects invalid capability names before writing', function (string $capability) {
    $stream = new FakeStream;
    $stream->feed('* OK Ready');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->enable($capability))
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
})->with(['', 'BAD CAPABILITY', "QRESYNC\r\nTAG2 LOGOUT", 'BAD]CAPABILITY']);

test('enable rejects an empty capability list before writing', function () {
    $stream = new FakeStream;
    $stream->feed('* OK Ready');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->enable())
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
});

test('id preserves field names and nil values', function (?array $parameters, string $expected) {
    $stream = new FakeStream;
    $stream->feed([
        '* OK Ready',
        '* ID NIL',
        'TAG1 OK ID completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->id($parameters);

    $stream->assertWritten("TAG1 ID $expected");
})->with([
    [null, 'NIL'],
    [[], '()'],
    [['name' => 'ImapEngine', 'version' => null], '("name" "ImapEngine" "version" NIL)'],
]);

test('id frames literals at either end of a list without counting its parentheses', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK Ready',
        '+ Ready for field',
        '+ Ready for value',
        '* ID NIL',
        'TAG1 OK ID completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->id(["na\nme" => "v\n2"]);

    $stream->assertWritten('TAG1 ID ({5}');
    $stream->assertWritten("na\nme {3}");
    $stream->assertWritten("v\n2)");
});

test('append always sends an exact message literal', function (string $message) {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Ready',
        '+ Ready for message',
        'TAG1 OK APPEND completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->append('INBOX', $message);

    $stream->assertWritten('TAG1 APPEND "INBOX" {'.strlen($message)."}\r\n");
    $stream->assertWritten($message."\r\n");
})->with(['', 'A "quoted" message with a \\ slash', 'Bonjour été']);

test('append rejects NUL in ordinary message literals before writing', function () {
    $stream = new FakeStream;
    $stream->feed('* PREAUTH Ready');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->append('INBOX', "A\0B"))
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
});

test('append rejects injected flags before writing', function () {
    $stream = new FakeStream;
    $stream->feed('* OK Ready');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->append('INBOX', 'Message', ["\\Seen\r\nTAG2 LOGOUT"]))
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
});

test('fetch expands macros into valid data item lists', function (array|string $request, string $items, string $extra) {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* 1 FETCH (FLAGS () INTERNALDATE "02-Sep-2026 10:00:00 +0000" RFC822.SIZE 20'.$extra.')',
        '* 2 FETCH (FLAGS (\\Seen))',
        'TAG2 OK FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');
    $result = $connection->fetch('1:*', $request, identifier: ImapIdentifier::SequenceNumber);

    $stream->assertWritten("TAG2 FETCH 1:* ($items)");
    expect($result->messages())->toHaveCount(1);
    expect($result->messages()[0]->size())->toBe(20);
})->with([
    ['ALL', 'FLAGS INTERNALDATE RFC822.SIZE ENVELOPE', ' ENVELOPE NIL'],
    ['fast', 'FLAGS INTERNALDATE RFC822.SIZE', ''],
    ['FULL', 'FLAGS INTERNALDATE RFC822.SIZE ENVELOPE BODY', ' ENVELOPE NIL BODY NIL'],
    [['macro' => 'FAST', 'identifier' => 'UID'], 'FLAGS INTERNALDATE RFC822.SIZE UID', ' UID 42'],
]);

test('fetch requires a connection greeting even when the stream is already open', function () {
    $connection = ImapConnection::fake();

    expect(fn () => $connection->fetch(42, 'FLAGS'))->toThrow(LogicException::class);

    $connection->stream()->assertNotWritten('FETCH');
});

test('the same fetch item can request and retrieve a partial body section', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready', 'TAG1 OK Selected',
        '* 1 FETCH (UID 42 BODY[TEXT]<5> "hello")', 'TAG2 OK Done',
    ]);
    $connection->connect('localhost');
    $connection->select();

    $item = new class implements FetchItemInterface
    {
        public function key(): string
        {
            return 'BODY[TEXT]<5>';
        }

        public function toImap(): string
        {
            return 'BODY.PEEK[TEXT]<5.10>';
        }
    };

    $message = $connection->fetch(42, $item)->messages()->find(42);

    $connection->stream()->assertWritten('TAG2 UID FETCH 42 (BODY.PEEK[TEXT]<5.10>)');

    expect($message->get($item))->toBe('hello')
        ->and(stream_get_contents($message->stream($item)))->toBe('hello');
});

test('UID fetch combines equivalent header sections across replies', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* 1 FETCH (UID 7 BODY[HEADER.FIELDS ("Subject" From)] "first")',
        '* 1 FETCH (BODY[HEADER.FIELDS (FROM SUBJECT)] "second")',
        'TAG2 OK FETCH completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    $item = 'BODY.PEEK[HEADER.FIELDS (SUBJECT FROM)]';
    $result = $connection->fetch(7, $item);

    expect($result->messages())->toHaveCount(1)
        ->and($result->messages()->first()->get($item))->toBe('second')
        ->and($result->messages()->first()->only($item)->toArray())->toBe([
            'BODY[HEADER.FIELDS (FROM SUBJECT)]' => 'second',
        ])
        ->and($result->responses()->fetches())->toHaveCount(2)
        ->and((string) $result->responses()->fetches()->first())->toContain('[HEADER.FIELDS ("Subject" From)]');
});

test('sequence fetch accepts request and response keys and returns normalized attributes', function (string $request, string $attribute, ?string $normalized = null) {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* 1 FETCH ('.$attribute.' {5}',
        'hello)',
        '* 2 FETCH (FLAGS (\\Seen))',
        'TAG2 OK FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');
    $result = $connection->fetch(1, $request, identifier: ImapIdentifier::SequenceNumber);

    $stream->assertWritten("TAG2 FETCH 1 ($request)");

    $messages = $result->messages();
    expect($messages)->toHaveCount(1);
    $message = $messages[0];
    $normalized ??= $attribute;

    expect($message->has($request))->toBeTrue();
    expect($message->get($request))->toBe('hello');
    expect($message->get($attribute))->toBe('hello');
    expect($message->toArray())->toBe([$normalized => 'hello']);
    expect($message->get($normalized))->toBe('hello');
})->with([
    ['BODY.PEEK[]', 'BODY[]'],
    ['BODY.PEEK[TEXT]', 'BODY[TEXT]'],
    ['body.peek[header]', 'BODY[HEADER]'],
    ['BODY.PEEK[TEXT]<0.5>', 'BODY[TEXT]<0>'],
    ['BODY[1]<10.5>', 'BODY[1]<10>'],
    ['BINARY.PEEK[1]<10.5>', 'BINARY[1]<10>'],
    ['BODY.PEEK[HEADER.FIELDS (SUBJECT FROM)]', 'BODY[HEADER.FIELDS (SUBJECT FROM)]', 'BODY[HEADER.FIELDS (FROM SUBJECT)]'],
    ['BODY.PEEK[HEADER.FIELDS (Subject From)]', 'BODY[HEADER.FIELDS ("SUBJECT" FROM)]', 'BODY[HEADER.FIELDS (FROM SUBJECT)]'],
    ['BODY.PEEK[HEADER.FIELDS (FROM "\"Subject\"")]', 'BODY[HEADER.FIELDS ("\"SUBJECT\"" FROM)]'],
    ['BODY.PEEK[HEADER.FIELDS ("X-\\\\\\\\Trace" From)]', 'BODY[HEADER.FIELDS (FROM "X-\\\\\\\\TRACE")]'],
    ['BODY.PEEK[HEADER.FIELDS (SUBJECT FROM)]', 'BODY[HEADER.FIELDS (FROM SUBJECT)]'],
    ['BODY.PEEK[HEADER.FIELDS (SUBJECT FROM)]', "BODY[HEADER.FIELDS ({4}\r\nFROM SUBJECT)]", 'BODY[HEADER.FIELDS (FROM SUBJECT)]'],
    ['BODY.PEEK[1.2.HEADER.FIELDS.NOT ("To" Cc)]<10.5>', 'BODY[1.2.HEADER.FIELDS.NOT (CC TO)]<10>'],
]);

test('message operations accept raw sequence sets', function (string $method, array $arguments, string $command) {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        'TAG2 OK Completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');
    $connection->{$method}('1:3,7:*', ...$arguments);

    $stream->assertWritten("TAG2 $command");
})->with([
    ['fetch', ['FLAGS'], 'UID FETCH 1:3,7:* (FLAGS)'],
    ['store', ['\\Seen'], 'UID STORE 1:3,7:* +FLAGS.SILENT (\\Seen)'],
    ['copy', ['Archive'], 'UID COPY 1:3,7:* "Archive"'],
    ['move', ['Archive'], 'UID MOVE 1:3,7:* "Archive"'],
    ['expunge', [], 'UID EXPUNGE 1:3,7:*'],
]);

test('message operations reject injected sequence sets before writing', function (string $method, array $arguments) {
    $stream = new FakeStream;
    $stream->feed('* OK Ready');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->{$method}("1\r\nTAG2 LOGOUT", ...$arguments))
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
})->with([
    ['fetch', ['FLAGS']],
    ['store', ['\\Seen']],
    ['copy', ['Archive']],
    ['move', ['Archive']],
    ['expunge', []],
]);

test('quick resync rejects injected message sets before selecting', function (array|int|string $knownUids, ?array $sequenceMatch) {
    $stream = new FakeStream;
    $stream->feed('* OK Ready');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->select('INBOX', new QuickResync(777, 42, $knownUids, $sequenceMatch)))
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
})->with([
    ["1\r\nTAG2 LOGOUT", null],
    [[1, "2\r\nTAG2 LOGOUT"], null],
    [[], [["1\r\nTAG2 LOGOUT"], [2]]],
    [0, null],
    ['', null],
    ['*', null],
    ['$', null],
]);

test('quick resync rejects invalid sequence match data before selecting', function (array $sequenceMatch) {
    $stream = new FakeStream;
    $stream->feed('* OK Ready');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->select('INBOX', new QuickResync(777, 42, [], $sequenceMatch)))
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
})->with([
    'missing uid set' => [[[1, 2]]],
    'additional set' => [[[1, 2], [5, 6], [9, 10]]],
    'associative pair' => [['messages' => [1, 2], 'uids' => [5, 6]]],
    'unequal cardinality' => [[[1, 2, 3], [5, 6]]],
    'descending sequence numbers' => [[[3, 2, 1], [5, 6, 9]]],
    'descending uids' => [[[1, 2, 3], [9, 6, 5]]],
    'duplicate sequence numbers' => [['1:3,3:4', '5:9']],
    'wildcard sequence numbers' => [['1:*', '5:9']],
    'wildcard uids' => [['1:3', '5:*']],
]);

test('quick resync accepts sequence match data without known uids', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Ready',
        '* ENABLED QRESYNC',
        'TAG1 OK ENABLE completed',
        'TAG2 OK SELECT completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->enable('QRESYNC');
    $connection->select('INBOX', new QuickResync(777, 42, [], [[1, 2], [5, 6]]));

    $stream->assertWritten('TAG2 SELECT "INBOX" (QRESYNC (777 42 (1:2 5:6)))');
});

test('search accepts an explicit charset separately from criteria', function (ImapIdentifier $identifier, string $command) {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* SEARCH 7',
        'TAG2 OK SEARCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');
    $connection->search(['SUBJECT', '"été"'], 'UTF-8', $identifier);

    $stream->assertWritten('TAG2 '.$command.' CHARSET UTF-8 SUBJECT "été"');
})->with([
    [ImapIdentifier::Uid, 'UID SEARCH'],
    [ImapIdentifier::SequenceNumber, 'SEARCH'],
]);

test('search rejects a charset after UTF8=ACCEPT is enabled', function (ImapIdentifier $identifier, string $command) {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        '* ENABLED UTF8=ACCEPT',
        'TAG1 OK ENABLE completed',
        'TAG2 OK SELECT completed',
        '* SEARCH 7',
        'TAG3 OK SEARCH completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('UTF8=ACCEPT');
    $connection->select('INBOX');

    expect(fn () => $connection->search(['ALL'], charset: 'UTF-8', identifier: $identifier))
        ->toThrow(InvalidArgumentException::class, 'UTF8=ACCEPT');
    $connection->stream()->assertNotWritten('TAG3');

    $result = $connection->search(['ALL'], identifier: $identifier);

    $connection->stream()->assertWritten("TAG3 $command ALL\r\n");
    expect($result->identifiers()->all())->toBe([7]);
})->with([
    [ImapIdentifier::Uid, 'UID SEARCH'],
    [ImapIdentifier::SequenceNumber, 'SEARCH'],
]);

test('search accepts a charset when UTF8=ACCEPT is advertised without confirmation', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 ENABLE UTF8=ACCEPT] Ready',
        '* ENABLED',
        'TAG1 OK ENABLE completed',
        'TAG2 OK SELECT completed',
        '* SEARCH',
        'TAG3 OK SEARCH completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('UTF8=ACCEPT');
    $connection->select('INBOX');

    $connection->search(['ALL'], charset: 'UTF-8');

    $connection->stream()->assertWritten("TAG3 UID SEARCH CHARSET UTF-8 ALL\r\n");
});

test('search rejects control characters in the charset before writing', function () {
    $stream = new FakeStream;
    $stream->feed('* OK Ready');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->search(['ALL'], "UTF-8\r\nTAG2 LOGOUT"))
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
});

test('sort keeps its required charset after enabling UTF8=ACCEPT', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        '* ENABLED UTF8=ACCEPT',
        'TAG1 OK ENABLE completed',
        'TAG2 OK SELECT completed',
        '* SORT',
        'TAG3 OK SORT completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('UTF8=ACCEPT');
    $connection->select('INBOX');

    $connection->sort(new ImapSort(new ImapSortCriterion(ImapSortKey::Arrival)), ['ALL']);

    $connection->stream()->assertWritten("TAG3 UID SORT (ARRIVAL) UTF-8 ALL\r\n");
});

test('sort accepts an explicit charset separately from criteria', function (ImapIdentifier $identifier, string $command) {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* SORT 7',
        'TAG2 OK SORT completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');
    $connection->sort(new ImapSort(new ImapSortCriterion(ImapSortKey::Arrival)), ['ALL'], 'US-ASCII', $identifier);

    $stream->assertWritten('TAG2 '.$command.' (ARRIVAL) US-ASCII ALL');
})->with([
    [ImapIdentifier::Uid, 'UID SORT'],
    [ImapIdentifier::SequenceNumber, 'SORT'],
]);

test('sort quotes charsets that are not atoms and rejects control characters', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* SORT 7',
        'TAG2 OK SORT completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');
    $sort = new ImapSort(new ImapSortCriterion(ImapSortKey::Arrival));

    $connection->sort($sort, ['ALL'], 'UTF 8');

    $stream->assertWritten('TAG2 UID SORT (ARRIVAL) "UTF 8" ALL');

    expect(fn () => $connection->sort($sort, ['ALL'], "UTF-8\r\nTAG2 LOGOUT"))
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG3 UID SORT');
});

test('list supports selection options multiple patterns and status return data', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH [CAPABILITY IMAP4rev1 LIST-EXTENDED LIST-STATUS] Ready',
        '* LIST (\\Subscribed) "/" "INBOX"',
        '* STATUS "INBOX" (MESSAGES 5 UNSEEN 2)',
        'TAG1 OK LIST completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $responses = $connection->list(
        pattern: ['INBOX', 'Shared/*'],
        selection: ['SUBSCRIBED', 'RECURSIVEMATCH'],
        return: ['CHILDREN', 'STATUS', ['MESSAGES', 'UNSEEN']],
    );

    $stream->assertWritten('TAG1 LIST (SUBSCRIBED RECURSIVEMATCH) "" ("INBOX" "Shared/*") RETURN (CHILDREN STATUS (MESSAGES UNSEEN))');
    expect($responses)->toHaveCount(2);
    expect($responses->last()->is(ImapResponseType::Status))->toBeTrue();
});

test('list accepts built-in rev2 options without LIST-EXTENDED', function () {
    $connection = ImapConnection::fake(['* PREAUTH [CAPABILITY IMAP4rev2] Ready', 'TAG1 OK LIST completed']);
    $connection->connect('imap.example.com');

    $connection->list(selection: ['subscribed', 'RECURSIVEMATCH'], return: ['CHILDREN', 'STATUS', ['MESSAGES']]);

    $connection->stream()->assertWritten('TAG1 LIST (subscribed RECURSIVEMATCH) "" "*" RETURN (CHILDREN STATUS (MESSAGES))');
});

test('list uses the active protocol version when both revisions are advertised', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 IMAP4rev2 ENABLE] Ready',
        '* ENABLED IMAP4rev2',
        'TAG1 OK ENABLE completed',
        'TAG2 OK LIST completed',
    ]);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->list(return: ['CHILDREN']))->toThrow(ImapCapabilityException::class, 'LIST-EXTENDED');
    $connection->stream()->assertNotWritten('TAG');

    $connection->enable('IMAP4rev2');
    $connection->list(return: ['CHILDREN']);

    $connection->stream()->assertWritten('TAG2 LIST "" "*" RETURN (CHILDREN)');
});

test('list looks up missing capabilities once for multiple patterns and special-use selection', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        '* CAPABILITY IMAP4rev2 LIST-EXTENDED SPECIAL-USE',
        'TAG1 OK CAPABILITY completed',
        'TAG2 OK LIST completed',
    ]);
    $connection->connect('imap.example.com');

    $connection->list(pattern: ['INBOX', 'Shared/*'], selection: ['SPECIAL-USE']);

    $connection->stream()->assertWritten('TAG1 CAPABILITY');
    $connection->stream()->assertWritten('TAG2 LIST (SPECIAL-USE) "" ("INBOX" "Shared/*")');
});

test('list rejects unsupported options before writing', function (string $advertised, array $arguments, string $required) {
    $connection = ImapConnection::fake(["* PREAUTH [CAPABILITY $advertised] Ready"]);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->list(...$arguments))->toThrow(ImapCapabilityException::class, $required);
    $connection->stream()->assertNotWritten('TAG');
})->with([
    'multiple patterns' => ['IMAP4rev2', ['pattern' => ['INBOX', 'Shared/*']], 'LIST-EXTENDED'],
    'selection' => ['IMAP4rev2', ['selection' => ['special-use']], 'SPECIAL-USE'],
    'return' => ['IMAP4rev2', ['return' => ['SPECIAL-USE']], 'SPECIAL-USE'],
    'status' => ['IMAP4rev1 LIST-EXTENDED', ['return' => ['STATUS', ['MESSAGES']]], 'LIST-STATUS'],
]);

test('list checks the capability for a stringable option before writing', function (string $argument) {
    $connection = ImapConnection::fake(['* PREAUTH [CAPABILITY IMAP4rev2] Ready', 'TAG1 OK LIST completed']);
    $connection->connect('imap.example.com');

    $option = new class implements Stringable
    {
        public function __toString(): string
        {
            return 'SPECIAL-USE';
        }
    };

    expect(fn () => $connection->list(...[$argument => [$option]]))
        ->toThrow(ImapCapabilityException::class, 'SPECIAL-USE');

    $connection->stream()->assertNotWritten('TAG');
})->with(['selection', 'return']);

test('list requires a base selection option for RECURSIVEMATCH', function (array $selection) {
    $connection = ImapConnection::fake(['* PREAUTH Ready']);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->list(selection: $selection))->toThrow(InvalidArgumentException::class, 'RECURSIVEMATCH');
    $connection->stream()->assertNotWritten('TAG');
})->with([
    [['RECURSIVEMATCH']],
    [['REMOTE', 'recursivematch']],
    [['SPECIAL-USE', 'RECURSIVEMATCH']],
]);

test('list preserves extension options and their nested arguments', function (string $capabilities) {
    $connection = ImapConnection::fake(["* PREAUTH [CAPABILITY $capabilities] Ready", 'TAG1 OK LIST completed']);
    $connection->connect('imap.example.com');

    $connection->list(selection: ['X-BASE', 'RECURSIVEMATCH'], return: ['X-ATTRS', ['SPECIAL-USE']]);

    $connection->stream()->assertWritten('TAG1 LIST (X-BASE RECURSIVEMATCH) "" "*" RETURN (X-ATTRS (SPECIAL-USE))');
})->with(['IMAP4rev2', 'IMAP4rev1 LIST-EXTENDED']);

test('list rejects injected selection and return options before writing', function (array $selection, array $return) {
    $stream = new FakeStream;
    $stream->feed('* OK Ready');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->list(selection: $selection, return: $return))
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
})->with([
    'selection' => [["SUBSCRIBED\r\nTAG2 LOGOUT"], []],
    'return' => [[], ["CHILDREN\r\nTAG2 LOGOUT"]],
    'nested return' => [[], ['STATUS', ["MESSAGES\r\nTAG2 LOGOUT"]]],
]);

test('status accepts explicitly requested items including rev1 recent', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Ready',
        '* STATUS "INBOX" (RECENT 2)',
        'TAG1 OK STATUS completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->status(items: ['RECENT']);

    $stream->assertWritten('TAG1 STATUS "INBOX" (RECENT)');
});

test('status rejects injected items before writing', function () {
    $stream = new FakeStream;
    $stream->feed('* OK Ready');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->status(items: ["MESSAGES\r\nTAG2 LOGOUT"]))
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
});

test('status rejects an empty item list before writing', function () {
    $stream = new FakeStream;
    $stream->feed('* OK Ready');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->status(items: []))
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
});

test('list rejects an empty mailbox pattern list before writing', function () {
    $stream = new FakeStream;
    $stream->feed('* OK Ready');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->list(pattern: []))
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
});

test('search rejects an empty criteria list before writing', function () {
    $stream = new FakeStream;
    $stream->feed('* OK Ready');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->search([]))
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
});

test('sort rejects an empty criteria list before writing', function () {
    $stream = new FakeStream;
    $stream->feed('* OK Ready');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $sort = new ImapSort(new ImapSortCriterion(ImapSortKey::Date));

    expect(fn () => $connection->sort($sort, []))
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
});

test('fetch rejects an empty item list before writing', function () {
    $stream = new FakeStream;
    $stream->feed('* OK Ready');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->fetch(1, []))
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
});

test('fetch rejects vanished with sequence numbers before writing', function () {
    $stream = new FakeStream;
    $stream->feed('* OK Ready');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->fetch(
        1,
        'FLAGS',
        ImapIdentifier::SequenceNumber,
        new ChangedSince(42, vanished: true),
    ))->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
});

test('store rejects invalid modes and flags before writing', function (?string $mode, string $flag) {
    $stream = new FakeStream;
    $stream->feed('* OK Ready');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->store(1, $flag, mode: $mode))
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
})->with([
    'mode' => ["+\r\nTAG2 LOGOUT", '\\Seen'],
    'flag' => ['+', "\\Seen\r\nTAG2 LOGOUT"],
]);

test('quick resync includes paired sequence matches', function (array|int|string $knownUids, string $expected) {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Ready',
        '* ENABLED QRESYNC',
        'TAG1 OK ENABLE completed',
        'TAG2 OK SELECT completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->enable('QRESYNC');
    $connection->select('INBOX', new QuickResync(777, 42, $knownUids, [[1, 2, 3], [5, 6, 9]]));

    $stream->assertWritten('TAG2 SELECT "INBOX" (QRESYNC (777 42'.$expected.' (1:3 5:6,9)))');
})->with([
    [[5, 6, 9], ' 5:6,9'],
    ['5:6,9', ' 5:6,9'],
]);

test('uid fetch requires both uid and requested attributes while preserving raw updates', function (string $request, string $attribute) {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* 1 FETCH (UID 7 MODSEQ (43))',
        '* 1 FETCH (UID 7 FLAGS (\\Seen) MODSEQ (44))',
        '* 1 FETCH ('.$attribute.' "missing uid")',
        '* 1 FETCH (UID 7 '.$attribute.' "content" MODSEQ (45))',
        'TAG2 OK FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');
    $result = $connection->fetch(7, $request);

    expect($result->messages())->toHaveCount(1);
    expect($result->messages()[0]->get($attribute))->toBe('content');
    expect($result->responses()->untagged())->toHaveCount(4);
})->with([
    ['BODY.PEEK[1.2]', 'BODY[1.2]'],
    ['BODY.PEEK[TEXT]<0.7>', 'BODY[TEXT]<0>'],
    ['BINARY.PEEK[1]<10.7>', 'BINARY[1]<10>'],
]);
