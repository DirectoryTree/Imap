<?php

use DirectoryTree\Imap\Authentication;
use DirectoryTree\Imap\Authentication\Plain;
use DirectoryTree\Imap\Connection\CommandArgumentFormatter;
use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Enums\ImapResponseType;

// https://www.rfc-editor.org/rfc/rfc3501.html#section-8
test('IMAP4rev1 selects the inbox, fetches a message and marks it for deletion', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Ready',
        'TAG1 OK Logged in',
        '* 18 EXISTS',
        '* FLAGS (\\Answered \\Flagged \\Deleted \\Seen \\Draft)',
        '* 2 RECENT',
        '* OK [UNSEEN 17] First unseen message',
        '* OK [UIDVALIDITY 3857529045] UIDs valid',
        'TAG2 OK [READ-WRITE] SELECT completed',
        '* 12 FETCH (FLAGS (\\Seen) INTERNALDATE "17-Jul-1996 02:44:25 -0700" RFC822.SIZE 4286 '
            .'ENVELOPE ("Wed, 17 Jul 1996 02:23:25 -0700" "Meeting minutes" '
            .'(("Alex" NIL "alex" "example.com")) NIL NIL ((NIL NIL "team" "example.com")) '
            .'NIL NIL NIL "<minutes@example.com>") '
            .'BODY ("TEXT" "PLAIN" ("CHARSET" "US-ASCII") NIL NIL "7BIT" 3028 92))',
        'TAG3 OK FETCH completed',
        '* 12 FETCH (FLAGS (\\Seen \\Deleted))',
        'TAG4 OK Flags updated',
        '* BYE Logging out',
        'TAG5 OK LOGOUT completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    $login = $connection->login('mrc', 'secret');

    $stream->assertWritten("TAG1 LOGIN \"mrc\" \"secret\"\r\n");
    expect($login->successful())->toBeTrue();

    $mailbox = $connection->select('inbox');

    $stream->assertWritten("TAG2 SELECT \"inbox\"\r\n");
    expect($mailbox->exists())->toBe(18);
    expect($mailbox->recent())->toBe(2);
    expect($mailbox->uidValidity())->toBe(3857529045);
    expect($mailbox->responses()->untagged(ImapResponseType::Ok)->first()->code()->values())->toBe(['UNSEEN', '17']);

    $fetch = $connection->fetch(12, 'FULL', ImapIdentifier::SequenceNumber);

    $stream->assertWritten("TAG3 FETCH 12 (FLAGS INTERNALDATE RFC822.SIZE ENVELOPE BODY)\r\n");
    $message = $fetch->messages()->first();
    expect($message->sequenceNumber())->toBe(12);
    expect($message->flags())->toBe(['\\Seen']);
    expect($message->size())->toBe(4286);
    expect($message->get('ENVELOPE')[1])->toBe('Meeting minutes');
    expect($message->get('BODY')[2])->toBe(['CHARSET', 'US-ASCII']);

    $store = $connection->store(12, '\\Deleted', silent: false, identifier: ImapIdentifier::SequenceNumber);

    $stream->assertWritten("TAG4 STORE 12 +FLAGS (\\Deleted)\r\n");
    expect($store->messages()->first()->flags())->toBe(['\\Seen', '\\Deleted']);

    $connection->logout();

    $stream->assertWritten("TAG5 LOGOUT\r\n");
    expect($connection->connected())->toBeFalse();
});

// https://www.rfc-editor.org/rfc/rfc9051.html#section-6.2.2
// https://www.rfc-editor.org/rfc/rfc9051.html#section-8
test('IMAP4rev2 upgrades to TLS, enables rev2 and fetches a header literal', function () {
    $header = "From: Alex <alex@example.com>\r\nSubject: Meeting minutes\r\n\r\n";

    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev2 STARTTLS LOGINDISABLED] Ready',
        'TAG1 OK Begin TLS',
        '* CAPABILITY IMAP4rev2 AUTH=PLAIN',
        'TAG2 OK CAPABILITY completed',
        'TAG3 OK Authenticated',
        '* ENABLED IMAP4rev2',
        'TAG4 OK Enabled',
        '* 18 EXISTS',
        '* FLAGS (\\Answered \\Flagged \\Deleted \\Seen \\Draft)',
        '* OK [UIDVALIDITY 3857529045] UIDs valid',
        '* LIST () "/" INBOX ("OLDNAME" ("inbox"))',
        'TAG5 OK [READ-WRITE] SELECT completed',
        '* 12 FETCH (BODY[HEADER] {'.strlen($header).'}',
        $header.')',
        'TAG6 OK FETCH completed',
        '* BYE Logging out',
        'TAG7 OK LOGOUT completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com', options: ['encryption' => 'starttls']);

    $stream->assertWritten("TAG1 STARTTLS\r\n");
    expect($stream->meta()['crypto']['protocol'])->toBe('TLS');

    $capabilities = $connection->capability();

    $stream->assertWritten("TAG2 CAPABILITY\r\n");
    expect($capabilities->toArray())->toBe(['*', 'CAPABILITY', 'IMAP4rev2', 'AUTH=PLAIN']);

    $login = (new Authentication($connection, new Plain('test', 'test', 'test')))->authenticate(initial: true);

    $stream->assertWritten("TAG3 AUTHENTICATE PLAIN dGVzdAB0ZXN0AHRlc3Q=\r\n");
    expect($login->successful())->toBeTrue();

    $enabled = $connection->enable('IMAP4rev2');

    $stream->assertWritten("TAG4 ENABLE IMAP4rev2\r\n");
    expect($enabled->first()->toArray())->toBe(['*', 'ENABLED', 'IMAP4rev2']);

    $mailbox = $connection->select('inbox');

    $stream->assertWritten("TAG5 SELECT \"inbox\"\r\n");
    expect($mailbox->exists())->toBe(18);
    expect($mailbox->recent())->toBeNull();
    expect($mailbox->uidValidity())->toBe(3857529045);
    expect($mailbox->responses()->untagged(ImapResponseType::List)->first()->toArray())
        ->toBe(['*', 'LIST', [], '/', 'INBOX', ['OLDNAME', ['inbox']]]);

    $fetch = $connection->fetch(12, 'BODY[HEADER]', ImapIdentifier::SequenceNumber);

    $stream->assertWritten("TAG6 FETCH 12 (BODY[HEADER])\r\n");
    expect($fetch->messages()->first()->head())->toBe($header);

    $connection->logout();

    $stream->assertWritten("TAG7 LOGOUT\r\n");
    expect($connection->connected())->toBeFalse();
});

// https://www.rfc-editor.org/rfc/rfc3501.html#section-6.4.4
test('IMAP4rev1 SEARCH returns sequence numbers and an empty list for no matches', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Ready',
        'TAG1 OK Logged in',
        '* 900 EXISTS',
        '* 0 RECENT',
        'TAG2 OK [READ-WRITE] SELECT completed',
        '* SEARCH 2 84 882',
        'TAG3 OK SEARCH completed',
        '* SEARCH',
        'TAG4 OK SEARCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);
    $connection->login('mrc', 'secret');
    $connection->select('INBOX');

    $result = $connection->search([
        'FLAGGED', 'SINCE', '1-Feb-1994', 'NOT', 'FROM', CommandArgumentFormatter::literal('Smith'),
    ], identifier: ImapIdentifier::SequenceNumber);

    $stream->assertWritten("TAG3 SEARCH FLAGGED SINCE 1-Feb-1994 NOT FROM \"Smith\"\r\n");
    expect($result->identifiers()->all())->toBe([2, 84, 882]);

    $result = $connection->search([
        'TEXT', CommandArgumentFormatter::literal('missing'),
    ], identifier: ImapIdentifier::SequenceNumber);

    $stream->assertWritten("TAG4 SEARCH TEXT \"missing\"\r\n");
    expect($result->identifiers()->all())->toBe([]);

    $connection->disconnect();
});

// https://www.rfc-editor.org/rfc/rfc9051.html#section-6.4.4
test('IMAP4rev2 SEARCH expands ESEARCH ranges and sends UTF-8 text as a literal', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev2] Ready',
        'TAG1 OK Logged in',
        '* 900 EXISTS',
        'TAG2 OK [READ-WRITE] SELECT completed',
        '* ESEARCH (TAG "TAG3") ALL 2,10:11',
        'TAG3 OK SEARCH completed',
        '* ESEARCH (TAG "TAG4")',
        'TAG4 OK SEARCH completed',
        '+ Send search text',
        '* ESEARCH (TAG "TAG5") ALL 43',
        'TAG5 OK SEARCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);
    $connection->login('mrc', 'secret');
    $connection->select('INBOX');

    $result = $connection->search([
        'RETURN', '()', 'FLAGGED', 'SINCE', '1-Feb-1994', 'NOT', 'FROM', CommandArgumentFormatter::literal('Smith'),
    ], identifier: ImapIdentifier::SequenceNumber);

    $stream->assertWritten("TAG3 SEARCH RETURN () FLAGGED SINCE 1-Feb-1994 NOT FROM \"Smith\"\r\n");
    expect($result->identifiers()->all())->toBe([2, 10, 11]);

    $result = $connection->search([
        'TEXT', CommandArgumentFormatter::literal('missing'),
    ], identifier: ImapIdentifier::SequenceNumber);

    $stream->assertWritten("TAG4 SEARCH TEXT \"missing\"\r\n");
    expect($result->identifiers()->all())->toBe([]);

    $result = $connection->search([
        'TEXT', CommandArgumentFormatter::literal('отпуск'),
    ], 'UTF-8', ImapIdentifier::SequenceNumber);

    $stream->assertWritten("TAG5 SEARCH CHARSET UTF-8 TEXT {12}\r\n");
    $stream->assertWritten("отпуск\r\n");
    expect($result->identifiers()->all())->toBe([43]);

    $connection->disconnect();
});
