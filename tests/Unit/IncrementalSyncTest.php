<?php

use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Enums\ImapResponseType;
use DirectoryTree\Imap\Exceptions\ImapCapabilityException;
use DirectoryTree\Imap\Fetch\ChangedSince;
use DirectoryTree\Imap\Selection\CondStore;
use DirectoryTree\Imap\Selection\QuickResync;
use DirectoryTree\Imap\Store\UnchangedSince;

test('select returns typed condstore metadata', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        '* 3 EXISTS',
        '* 0 RECENT',
        '* OK [UIDVALIDITY 777] UIDs valid',
        '* OK [UIDNEXT 10] Predicted next UID',
        '* OK [HIGHESTMODSEQ 42] Highest',
        '* OK [PERMANENTFLAGS (\\Seen \\*)] Flags permitted',
        'TAG1 OK SELECT completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $result = $connection->select('INBOX', new CondStore);

    $stream->assertWritten('TAG1 SELECT "INBOX" (CONDSTORE)');
    expect($result->exists())->toBe(3);
    expect($result->recent())->toBe(0);
    expect($result->uidValidity())->toBe(777);
    expect($result->uidNext())->toBe(10);
    expect($result->highestModSequence())->toBe(42);
    expect($result->permanentFlags())->toBe(['\\Seen', '\\*']);
    expect($result->supportsModSequences())->toBeTrue();
});

test('select reports when mod sequences are unavailable', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        '* OK [NOMODSEQ] No persistent mod sequences',
        'TAG1 OK SELECT completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $result = $connection->select('INBOX', new CondStore);

    expect($result->highestModSequence())->toBeNull();
    expect($result->supportsModSequences())->toBeFalse();
});

test('select does not assume mod sequences are supported without a response code', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        '* OK [UIDVALIDITY 777] UIDs valid',
        'TAG1 OK SELECT completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $result = $connection->select('INBOX');

    expect($result->highestModSequence())->toBeNull();
    expect($result->supportsModSequences())->toBeFalse();
});

test('quick resync requires enablement before opening a mailbox', function (string $method) {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 ENABLE QRESYNC] Ready',
        '* ENABLED QRESYNC',
        'TAG1 OK ENABLE completed',
        'TAG2 OK Mailbox opened',
    ]);
    $connection->connect('imap.example.com');

    $option = new QuickResync(777, 42);

    expect(fn () => $connection->{$method}('INBOX', $option))->toThrow(ImapCapabilityException::class, 'QRESYNC');
    $connection->stream()->assertNotWritten('TAG');

    $connection->enable('QRESYNC');
    $connection->{$method}('INBOX', $option);

    $connection->stream()->assertWritten('TAG2 '.strtoupper($method).' "INBOX" (QRESYNC (777 42))');
})->with(['select', 'examine']);

test('quick resync must be enabled again after reconnecting', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        '* ENABLED QRESYNC',
        'TAG1 OK ENABLE completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('QRESYNC');
    $connection->disconnect();

    $connection->stream()->feed('* PREAUTH Ready');
    $connection->connect('imap.example.com');

    expect(fn () => $connection->select('INBOX', new QuickResync(777, 42)))
        ->toThrow(ImapCapabilityException::class, 'QRESYNC');
    $connection->stream()->assertNotWritten('TAG2');
});

test('quick resync selection includes the saved checkpoint', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        '* ENABLED QRESYNC',
        'TAG1 OK ENABLE completed',
        '* 1 FETCH (UID 3 FLAGS (\\Seen) MODSEQ (43))',
        '* VANISHED (EARLIER) 2',
        'TAG2 OK SELECT completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->enable('QRESYNC');
    $result = $connection->select(
        'INBOX',
        new QuickResync(777, 42, [1, 2, 3, 7]),
    );

    $stream->assertWritten('TAG2 SELECT "INBOX" (QRESYNC (777 42 1:3,7))');
    expect($result->changes()->messages()[0]->uid())->toBe(3);
    expect($result->changes()->vanishedUids()->all())->toBe([2]);
});

test('selection ignores response names in status text', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Welcome',
        '* 4 EXISTS',
        '* OK EXISTS updated',
        '* OK FETCH completed',
        'TAG1 OK SELECT completed',
    ]);
    $connection->connect('imap.example.com');

    $result = $connection->select('INBOX');

    expect($result->exists())->toBe(4);
    expect($result->changes()->messages())->toBeEmpty();
    expect($result->responses()->untagged(ImapResponseType::Ok))->toHaveCount(2);
    $connection->disconnect();
});

test('quick resync only applies changes after the previous folder closes', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Welcome',
        '* ENABLED QRESYNC', 'TAG1 OK ENABLE completed',
        '* OK [UIDVALIDITY 111]', 'TAG2 OK SELECT completed',
        '* 6 FETCH (UID 42 FLAGS (\\Seen) MODSEQ (44))',
        '* VANISHED 7:8',
        '* 2 RECENT',
        '* OK [CLOSED] Previous folder closed',
        '* 1 EXISTS',
        '* OK [UIDVALIDITY 222]',
        '* OK [HIGHESTMODSEQ 10]',
        '* Vanished (EARLIER) 3',
        '* 1 Fetch (UID 7 FLAGS (\\Flagged) MODSEQ (10))',
        'TAG3 OK SELECT completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('QRESYNC');
    $connection->select('INBOX');

    $result = $connection->select('Archive', new QuickResync(222, 9, [3, 7]));

    expect($result->changes()->vanishedUids()->all())->toBe([3]);
    $messages = $result->changes()->messages();
    expect($messages)->toHaveCount(1);
    expect($messages[0]->uid())->toBe(7);
    expect((string) $result->changes()->responses()->first())->toBe('* 1 EXISTS');
    expect($result->exists())->toBe(1);
    expect($result->recent())->toBeNull();
    expect($result->uidValidity())->toBe(222);
    expect($result->highestModSequence())->toBe(10);

    expect($result->responses()->fetches())->toHaveCount(2);
    expect($result->responses()->vanished())->toHaveCount(2);
    expect((string) $result->responses()[3])->toBe('* OK [CLOSED] Previous folder closed');
    expect((string) $result->responses()->last())->toBe('TAG3 OK SELECT completed');
    $connection->disconnect();
});

test('enable sends one or more capabilities', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        '* ENABLED QRESYNC',
        'TAG1 OK ENABLE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $responses = $connection->enable('QRESYNC');

    $stream->assertWritten('TAG1 ENABLE QRESYNC');
    expect($responses->count())->toBe(1);
});

test('fetch can request changes without vanished uids when the server only enables condstore', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 ENABLE CONDSTORE QRESYNC] Ready',
        '* ENABLED CONDSTORE',
        'TAG1 OK ENABLE completed',
        'TAG2 OK SELECT completed',
        'TAG3 OK FETCH completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('CONDSTORE', 'QRESYNC');
    $connection->select('INBOX');

    expect(fn () => $connection->fetch(1, 'FLAGS', modifiers: new ChangedSince(42, vanished: true)))
        ->toThrow(ImapCapabilityException::class, 'QRESYNC');
    $connection->stream()->assertNotWritten('FETCH');

    $connection->fetch(1, 'FLAGS', modifiers: new ChangedSince(42));

    $connection->stream()->assertWritten('TAG3 UID FETCH 1 (FLAGS) (CHANGEDSINCE 42)');
});

test('fetch changes returns changed and vanished messages', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        '* ENABLED QRESYNC',
        'TAG1 OK ENABLE completed',
        'TAG2 OK SELECT completed',
        '* 2 FETCH (UID 7 FLAGS (\\Seen) MODSEQ (43))',
        '* VANISHED (EARLIER) 3:4,6',
        'TAG3 OK FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->enable('QRESYNC');
    $connection->select('INBOX');

    $changes = $connection->fetch([1, 2, 3, 4, 6, 7], 'FLAGS', modifiers: new ChangedSince(42, vanished: true));

    $stream->assertWritten('TAG3 UID FETCH 1:4,6:7 (FLAGS) (CHANGEDSINCE 42 VANISHED)');
    expect($changes->messages())->toHaveCount(1);
    expect($changes->messages()[0]->uid())->toBe(7);
    expect($changes->messages()[0]->flags())->toBe(['\\Seen']);
    expect($changes->messages()[0]->modSequence())->toBe(43);
    expect($changes->vanished())->toHaveCount(1);
    expect($changes->vanished()[0]->uids()->all())->toBe([3, 4, 6]);
    expect($changes->vanished()[0]->earlier())->toBeTrue();
    expect($changes->vanishedUids()->all())->toBe([3, 4, 6]);
});

test('conditional store returns updated messages', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        '* 2 FETCH (UID 7 FLAGS (\\Seen \\Flagged) MODSEQ (44))',
        'TAG2 OK STORE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $result = $connection->store(7, '\\Flagged', modifiers: new UnchangedSince(43));

    $stream->assertWritten('TAG2 UID STORE 7 (UNCHANGEDSINCE 43) +FLAGS.SILENT (\\Flagged)');
    expect($result->response()->successful())->toBeTrue();
    expect($result->modified()->all())->toBe([]);
    expect($result->messages())->toHaveCount(1);
    expect($result->messages()[0]->modSequence())->toBe(44);
});

test('conditional store returns conflicting message uids', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        'TAG2 NO [MODIFIED 8:9] Conditional STORE failed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $result = $connection->store([7, 8, 9], '\\Seen', modifiers: new UnchangedSince(43));

    expect($result->response()->successful())->toBeFalse();
    expect($result->modified()->all())->toBe([8, 9]);
});

test('the maximum rfc7162 checkpoint round trips without losing precision', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Ready',
        '* ENABLED QRESYNC',
        'TAG1 OK ENABLE completed',
        '* OK [HIGHESTMODSEQ 9223372036854775807] Highest',
        'TAG2 OK SELECT completed',
        '* 1 FETCH (UID 7 FLAGS () MODSEQ (9223372036854775807))',
        'TAG3 OK FETCH completed',
        'TAG4 OK STORE completed',
        'TAG5 OK SELECT completed',
    ]);
    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->enable('QRESYNC');
    $checkpoint = $connection->select('INBOX', new CondStore)->highestModSequence();
    $result = $connection->fetch(7, 'FLAGS', modifiers: new ChangedSince($checkpoint));
    $connection->store(7, '\\Seen', modifiers: new UnchangedSince($result->messages()[0]->modSequence()));
    $connection->select('INBOX', new QuickResync(777, $checkpoint));

    expect($checkpoint)->toBe(9223372036854775807);
    expect($result->messages()[0]->modSequence())->toBe($checkpoint);
    $stream->assertWritten('TAG3 UID FETCH 7 (FLAGS) (CHANGEDSINCE 9223372036854775807)');
    $stream->assertWritten('TAG4 UID STORE 7 (UNCHANGEDSINCE 9223372036854775807) +FLAGS.SILENT (\\Seen)');
    $stream->assertWritten('TAG5 SELECT "INBOX" (QRESYNC (777 9223372036854775807))');
});

test('large vanished ranges can be consumed without expanding the entire response', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Welcome',
        '* ENABLED QRESYNC',
        'TAG1 OK ENABLE completed',
        'TAG2 OK SELECT completed',
        '* VANISHED (EARLIER) 1:4294967295',
        'TAG3 OK FETCH completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('QRESYNC');
    $connection->select('INBOX');

    $result = $connection->fetch('1:*', 'FLAGS', modifiers: new ChangedSince(1, true));
    $connection->disconnect();

    expect($result->vanished()[0]->uids()->take(3)->all())->toBe([1, 2, 3]);

    $restored = unserialize(serialize($result));

    expect($restored->vanished()[0]->uids()->take(3)->all())->toBe([1, 2, 3]);
});

test('large modified ranges do not expand when checking a rejected store', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Welcome',
        'TAG1 OK SELECT completed',
        'TAG2 NO [MODIFIED 1:4294967295] Conditional STORE failed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $result = $connection->store('1:*', '\\Seen', modifiers: new UnchangedSince(1));
    $connection->disconnect();

    expect($result->response()->successful())->toBeFalse();
    expect($result->modified()->take(3)->all())->toBe([1, 2, 3]);

    $restored = unserialize(serialize($result));

    expect($restored->modified()->take(3)->all())->toBe([1, 2, 3]);
});
