<?php

use DirectoryTree\Imap\Connection\ImapParser;
use DirectoryTree\Imap\Connection\ImapTokenizer;
use DirectoryTree\Imap\Connection\Responses\ContinuationResponse;
use DirectoryTree\Imap\Connection\Responses\Data\ListData;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Connection\Tokens\Atom;
use DirectoryTree\Imap\Connection\Tokens\Literal;
use DirectoryTree\Imap\Connection\Tokens\QuotedString;
use DirectoryTree\Imap\Connection\Tokens\Text;
use DirectoryTree\Imap\Enums\ImapResponseCode;
use DirectoryTree\Imap\Exceptions\ImapParserException;
use DirectoryTree\Imap\FetchedMessageData;

test('parses an untagged response including the asterisk token', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed('* OK Dovecot ready.');

    $tokenizer = new ImapTokenizer($stream);
    $parser = new ImapParser($tokenizer);

    $response = $parser->next();

    expect($response)->toBeInstanceOf(UntaggedResponse::class);
    expect($response->tokens())->toHaveCount(3);
    expect($response->tokenAt(2))->toEqual(new Text('Dovecot ready.'));
    expect((string) $response)->toEqual('* OK Dovecot ready.');
});

test('reading a response code preserves the original tokens', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed('* Ok [PermanentFlags (\Seen CustomFlag)] Flags permitted');

    $response = (new ImapParser(new ImapTokenizer($stream)))->next();

    expect($response->isOk())->toBeTrue()
        ->and($response->code()->is(ImapResponseCode::PermanentFlags))->toBeTrue()
        ->and($response->code()->is('permanentflags'))->toBeTrue()
        ->and($response->code()->is(ImapResponseCode::Alert))->toBeFalse()
        ->and($response->code()->name())->toBe('PERMANENTFLAGS')
        ->and((string) $response)->toBe('* Ok [PermanentFlags (\Seen CustomFlag)] Flags permitted');
});

test('only a leading bracket group in the response data is a code', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '+ [ALERT] Continue',
        '* NO Failed [ALERT]',
    ]);

    $parser = new ImapParser(new ImapTokenizer($stream));

    expect($parser->next()->code()->is(ImapResponseCode::Alert))->toBeTrue();

    $response = $parser->next();

    expect($response->isOk())->toBeFalse()
        ->and($response->code())->toBeNull()
        ->and($response->toArray())->toBe(['*', 'NO', 'Failed [ALERT]']);
});

test('status text cannot consume the next response', function (string $line) {
    $stream = new FakeStream;
    $stream->open();
    $stream->feedRaw($line."\r\n* 2 FETCH (UID 42)\r\n");

    $parser = new ImapParser(new ImapTokenizer($stream));
    $response = $parser->next();

    expect((string) $response)->toBe($line)
        ->and($response->code())->toBeNull()
        ->and($parser->next()->toArray())->toBe(['*', '2', 'FETCH', ['UID', '42']]);
})->with([
    'A1 OK completed (offline',
    'A2 NO Missing [folder',
    '123 bAd "Unrecognized command',
    '* OK [unfinished',
    'A1 OK [done(offline)] finished',
    'A1 OK [PERMANENTFLAGS (offline]suffix',
    'A1 OK [PERMANENTFLAGS (offline] finished',
    'A1 NO [BADCHARSET ({5}',
    'A1 NO [BADURL {5}',
    'A1 NO [REFERRAL {5}',
    'A1 OK [PERMANENTFLAGS (\Seen {5}',
    '* NO [Folder]name does not exist',
    '* OK [PERMANENTFLAGS (\Seen)]name is available',
    '* NO [UIDNEXT  42]suffix',
    '* BAD <invalid address',
    '* PREAUTH Welcome > user',
    '* BYE Server closing {3}',
    '+ (ready for data',
    "A3 OK  repeated  spaces\tand trailing space ",
]);

test('fragmented bracketed text retains its original bytes', function () {
    $stream = new FakeStream;
    $stream->open();
    $text = "[BADCHARSET ({5}\r\nUTF-8)]suffix";
    $stream->feedRaw(str_split("A1 NO $text\r\n"))->feed('* 1 EXISTS');

    $parser = new ImapParser(new ImapTokenizer($stream));
    $response = $parser->next();

    expect($response->code())->toBeNull()
        ->and($response->data())->toEqual([new Text($text)])
        ->and((string) $parser->next())->toBe('* 1 EXISTS');
});

test('an incomplete literal in a response code leaves the next reply available', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feedRaw(str_split("A1 NO [BADCHARSET ({5}\r\n* 2 FETCH (UID 42)\r\n"));

    $parser = new ImapParser(new ImapTokenizer($stream));

    expect($parser->next()->toArray())->toBe(['A1', 'NO', '[BADCHARSET ({5}'])
        ->and($parser->next()->toArray())->toBe(['*', '2', 'FETCH', ['UID', '42']]);
});

test('a mailbox ID remains a list in a status response', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed('* OK [MAILBOXID (F123)] Selected');

    $response = (new ImapParser(new ImapTokenizer($stream)))->next();

    expect($response->code()->tokenAt(1))->toBeInstanceOf(ListData::class)
        ->and($response->toArray())->toBe(['*', 'OK', ['MAILBOXID', ['F123']], 'Selected']);
});

test('a response without a message has no text token', function (string $line, array $expected) {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed($line);

    $response = (new ImapParser(new ImapTokenizer($stream)))->next();

    expect($response->text())->toBeNull()
        ->and($response->toArray())->toBe($expected);
})->with([
    ['+', ['+']],
    ['A1 OK', ['A1', 'OK']],
    ['* OK [UIDNEXT 42]', ['*', 'OK', ['UIDNEXT', '42']]],
]);

test('only the leading response code is structured when status text is fragmented', function (string $prefix) {
    $stream = new FakeStream;
    $stream->open();
    $line = $prefix.' [PERMANENTFLAGS (\Seen \*)] "Flags (permitted [here]';
    $stream->feedRaw(str_split($line."\r\n"))->timeoutWhenEmpty();

    $response = (new ImapParser(new ImapTokenizer($stream)))->next();

    expect($response->code()->is(ImapResponseCode::PermanentFlags))->toBeTrue()
        ->and($response->code()->tokenAt(1)->values())->toBe(['\Seen', '\*'])
        ->and($response->data()[1])->toEqual(new Text('"Flags (permitted [here]'))
        ->and($response->text())->toBe('"Flags (permitted [here]')
        ->and((string) $response)->toBe($line)
        ->and($stream->meta()['timed_out'])->toBeFalse();
})->with(['A1 OK', '* oK', '+']);

test('response codes can contain literals and quoted closing brackets', function (string $charset, string $value, string $type) {
    $stream = new FakeStream;
    $stream->open();
    $line = "A1 NO [BADCHARSET ($charset)] Unsupported (charset";
    $stream->feedRaw(str_split($line."\r\n"))->timeoutWhenEmpty();

    $parser = new ImapParser(new ImapTokenizer($stream));
    $response = $parser->next();

    expect($response->code()->values())->toBe(['BADCHARSET', [$value]])
        ->and($response->code()->tokenAt(1)->first())->toBeInstanceOf($type)
        ->and((string) $response)->toBe($line)
        ->and($stream->meta()['timed_out'])->toBeFalse();

    $stream->feed('* 2 FETCH (UID 42)');

    expect($parser->next()->toArray())->toBe(['*', '2', 'FETCH', ['UID', '42']]);
})->with([
    ["{5}\r\nUTF-8", 'UTF-8', Literal::class],
    ["{5}\r\nUTF]8", 'UTF]8', Literal::class],
    ["{5}\r\nA\r\nBC", "A\r\nBC", Literal::class],
    ['UTF]8', 'UTF]8', Atom::class],
    ['"UTF]8"', 'UTF]8', QuotedString::class],
    ['"UTF] 8"', 'UTF] 8', QuotedString::class],
]);

test('brackets around an IPv6 address are part of the response code URL', function (string $name, string $url) {
    $stream = new FakeStream;
    $stream->open();
    $line = "A1 NO [$name $url] Try again";
    $stream->feedRaw(str_split($line."\r\n"));

    $response = (new ImapParser(new ImapTokenizer($stream)))->next();

    expect($response->code()->values())->toBe([$name, 'imap://[2001:db8::1]/INBOX'])
        ->and((string) $response)->toBe($line);
})->with([
    ['BADURL', '"imap://[2001:db8::1]/INBOX"'],
    ['REFERRAL', 'imap://[2001:db8::1]/INBOX'],
    ['BADURL', "{26}\r\nimap://[2001:db8::1]/INBOX"],
]);

test('an extension code preserves its arguments as text', function (string $text) {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        "A1 NO [X-INFO $text] Try again",
        'A2 OK [UIDNEXT 42] Predicted next UID',
    ]);

    $parser = new ImapParser(new ImapTokenizer($stream));
    $response = $parser->next();

    expect($response->code()->is('x-info'))->toBeTrue()
        ->and($response->code()->is(ImapResponseCode::Alert))->toBeFalse()
        ->and($response->code()->values())->toBe(['X-INFO', $text])
        ->and($response->code()->tokenAt(1))->toEqual(new Text($text))
        ->and((string) $response)->toBe("A1 NO [X-INFO $text] Try again")
        ->and($parser->next()->toArray())->toBe(['A2', 'OK', ['UIDNEXT', '42'], 'Predicted next UID']);
})->with([
    'Missing (folder',
    'Missing) folder',
    'a<b>c',
    'a  "quoted"  message',
    '{5}',
]);

test('a run of spaces in status text does not create a token for each space', function () {
    $stream = new FakeStream;
    $stream->open();
    $line = 'A1 OK Message'.str_repeat(' ', 65536).'received ';
    $stream->feed($line);

    $response = (new ImapParser(new ImapTokenizer($stream)))->next();

    expect($response->tokens())->toHaveCount(3)
        ->and($response->tokenAt(2))->toBeInstanceOf(Text::class)
        ->and((string) $response)->toBe($line);
});

test('an empty read interrupts an incomplete status line without reading ahead', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feedRaw(['A1 OK completed ', '', "later\r\n"]);

    $parser = new ImapParser(new ImapTokenizer($stream));

    expect(fn () => $parser->next())->toThrow(ImapParserException::class, 'Unterminated tagged response');
    expect($stream->fgets())->toBe("later\r\n");
});

test('the parser reads response codes and text across stream chunks', function (array $chunks, string $line) {
    $stream = new FakeStream;
    $stream->open();
    $stream->feedRaw($chunks)->feed('* 2 FETCH (UID 42)');

    $parser = new ImapParser(new ImapTokenizer($stream));

    expect((string) $parser->next())->toBe($line)
        ->and($parser->next()->toArray())->toBe(['*', '2', 'FETCH', ['UID', '42']]);
})->with([
    [['A1 OK completed ', "(offline\r\n"], 'A1 OK completed (offline'],
    [
        ['A1 NO ', '[BADCHARSET ({5', "}\r\nUTF-8)] Unsupported\r", "\n"],
        "A1 NO [BADCHARSET ({5}\r\nUTF-8)] Unsupported",
    ],
    [
        ['A1 NO [BADURL "imap://[', '::1]"] Try again'."\r\n"],
        'A1 NO [BADURL "imap://[::1]"] Try again',
    ],
]);

test('the parser resumes at the next reply after a malformed status line', function (string $line) {
    $stream = new FakeStream;
    $stream->open();
    $stream->feedRaw($line."\r\n* 2 FETCH (UID 42)\r\n");

    $parser = new ImapParser(new ImapTokenizer($stream));

    expect(fn () => $parser->next())->toThrow(ImapParserException::class)
        ->and($parser->next()->toArray())->toBe(['*', '2', 'FETCH', ['UID', '42']]);
})->with([
    'A1 NO [BADCHARSET ("unfinished)] Invalid',
    'A1 NO [BADCHARSET ({5)] Invalid',
    'A1 NO [BADCHARSET ({5x}',
    'A1 NO [BADCHARSET ({5x} (more',
    'A1 NO [BADCHARSET ("UTF-8"{2}',
    "A1 NO invalid\0 (more",
    "A1 NO invalid\r (more",
    'A1 NO [BADCHARSET (UTF-8] Invalid',
    'A1 NO [BADURL "imap://unfinished] Invalid',
]);

test('a standalone value leaves the next token untouched until requested', function (string $value) {
    $stream = new FakeStream;
    $stream->open();
    $stream->feedRaw([$value, '>']);

    $parser = new ImapParser(new ImapTokenizer($stream));

    expect((string) $parser->next())->toBe($value)
        ->and(fn () => $parser->next())->toThrow(ImapParserException::class, 'Unexpected byte 0x3E');
})->with(['"hello"', "{5}\r\nhello", '(A (B C))', '[UIDNEXT 42]']);

test('parses a list response', function () {
    $stream = new FakeStream;
    $stream->open();

    // A simple list response.
    $stream->feed('(A B C)');

    $tokenizer = new ImapTokenizer($stream);
    $parser = new ImapParser($tokenizer);

    $response = $parser->next();

    expect($response)->toBeInstanceOf(ListData::class);
    expect($response->tokens())->toHaveCount(3);
    expect((string) $response)->toEqual('(A B C)');
});

test('parses a quoted string', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed('"Hello, world!"');

    $tokenizer = new ImapTokenizer($stream);
    $parser = new ImapParser($tokenizer);

    $response = $parser->next();

    expect($response)->toBeInstanceOf(QuotedString::class);
    expect((string) $response)->toEqual('"Hello, world!"');
});

test('parses a literal block', function () {
    $stream = new FakeStream;
    $stream->open();

    // Literal block: {<size>}\r\n followed immediately by that many characters.
    $stream->feed("{5}\r\nHello");

    $tokenizer = new ImapTokenizer($stream);
    $parser = new ImapParser($tokenizer);

    $response = $parser->next();

    expect($response)->toBeInstanceOf(Literal::class);
    expect((string) $response)->toEqual("{5}\r\nHello");
});

test('parses a nested list response', function () {
    $stream = new FakeStream;
    $stream->open();

    // A nested list: (A (B C) D)
    $stream->feed("(A (B C) D)\r\n");

    $tokenizer = new ImapTokenizer($stream);
    $parser = new ImapParser($tokenizer);

    $response = $parser->next();

    expect($response)->toBeInstanceOf(ListData::class);
    expect($response->tokens())->toHaveCount(3);

    $nestedList = $response->tokens()[1];

    expect($nestedList)->toBeInstanceOf(ListData::class);
    expect($nestedList->tokens())->toHaveCount(2);
});

test('parses a several lines', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* 2 FETCH (UID 102)',

        'TAG1 OK FETCH completed',

        '* 3 FETCH (UID 101 RFC822.HEADER {28}',
        'Subject: Foo',
        'Subject: Foo',
        ')',

        '* 4 FETCH (UID 102 RFC822.HEADER {14}',
        'Subject: Bar',
        ')',

        'TAG2 OK FETCH completed',
    ]);

    $tokenizer = new ImapTokenizer($stream);

    $parser = new ImapParser($tokenizer);

    $response1 = $parser->next();
    $response2 = $parser->next();
    $response3 = $parser->next();
    $response4 = $parser->next();
    $response5 = $parser->next();

    expect($response1)->toBeInstanceOf(UntaggedResponse::class);
    expect($response1->tokens())->toHaveCount(4);
    expect((string) $response1)->toBe('* 2 FETCH (UID 102)');

    expect($response2)->toBeInstanceOf(TaggedResponse::class);
    expect($response2->tokens())->toHaveCount(3);
    expect((string) $response2)->toBe('TAG1 OK FETCH completed');
    expect($response2->tag())->toBeInstanceOf(Atom::class);
    expect((string) $response2->tag())->toBe('TAG1');

    expect($response3)->toBeInstanceOf(UntaggedResponse::class);
    expect($response3->tokens())->toHaveCount(4);
    expect((string) $response3)->toBe("* 3 FETCH (UID 101 RFC822.HEADER {28}\r\nSubject: Foo\r\nSubject: Foo\r\n)");

    expect($response4)->toBeInstanceOf(UntaggedResponse::class);
    expect($response4->tokens())->toHaveCount(4);
    expect((string) $response4)->toBe("* 4 FETCH (UID 102 RFC822.HEADER {14}\r\nSubject: Bar\r\n)");

    expect($response5)->toBeInstanceOf(TaggedResponse::class);
    expect($response5->tokens())->toHaveCount(3);
    expect((string) $response5)->toBe('TAG2 OK FETCH completed');
});

test('parses tagged response text containing 8-bit bytes', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feedRaw("TAG2 NO DELETE failed. No such folder : Missing_\xE0\xE8\xEC\r\n");

    $tokenizer = new ImapTokenizer($stream);
    $parser = new ImapParser($tokenizer);

    $response = $parser->next();

    expect($response)->toBeInstanceOf(TaggedResponse::class);
    expect($response->failed())->toBeTrue();
    expect((string) $response)->toBe("TAG2 NO DELETE failed. No such folder : Missing_\xE0\xE8\xEC");
});

test('parses list response', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* LIST (\Marked \NoInferiors) "/" "inbox"',
        '* LIST () "/" "Fruit"',
        '* LIST () "/" "Fruit/Apple"',
        '* LIST () "/" "Fruit/Banana"',
    ]);

    $tokenizer = new ImapTokenizer($stream);
    $parser = new ImapParser($tokenizer);

    $response1 = $parser->next();
    $response2 = $parser->next();
    $response3 = $parser->next();
    $response4 = $parser->next();

    expect($response1)->toBeInstanceOf(UntaggedResponse::class);
    expect($response1->tokens())->toHaveCount(5);
    expect((string) $response1)->toBe('* LIST (\Marked \NoInferiors) "/" "inbox"');

    expect($response2)->toBeInstanceOf(UntaggedResponse::class);
    expect($response2->tokens())->toHaveCount(5);
    expect((string) $response2)->toBe('* LIST () "/" "Fruit"');

    expect($response3)->toBeInstanceOf(UntaggedResponse::class);
    expect($response3->tokens())->toHaveCount(5);
    expect((string) $response3)->toBe('* LIST () "/" "Fruit/Apple"');

    expect($response4)->toBeInstanceOf(UntaggedResponse::class);
    expect($response4->tokens())->toHaveCount(5);
    expect((string) $response4)->toBe('* LIST () "/" "Fruit/Banana"');
});

test('parses quota response', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* QUOTA "#user/testuser" (STORAGE 512 1024)',
        'TAG1 OK GETQUOTA completed',
    ]);

    $tokenizer = new ImapTokenizer($stream);
    $parser = new ImapParser($tokenizer);

    $response1 = $parser->next();
    $response2 = $parser->next();

    expect($response1)->toBeInstanceOf(UntaggedResponse::class);
    expect($response1->tokens())->toHaveCount(4);
    expect((string) $response1)->toBe('* QUOTA "#user/testuser" (STORAGE 512 1024)');

    expect($response2)->toBeInstanceOf(TaggedResponse::class);
    expect($response2->tokens())->toHaveCount(3);
    expect((string) $response2)->toBe('TAG1 OK GETQUOTA completed');
});

test('parses bodystructure', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* 1 FETCH (BODYSTRUCTURE (("text" "plain" ("charset" "utf-8") NIL NIL "quoted-printable" 11 1 NIL NIL NIL) ("text" "html" ("charset" "utf-8") NIL NIL "quoted-printable" 18 1 NIL NIL NIL) "alternative" ("boundary" "Aq14h3UL") NIL NIL) UID 1)',
    ]);

    $tokenizer = new ImapTokenizer($stream);
    $parser = new ImapParser($tokenizer);

    $response = $parser->next();

    expect($response)->toBeInstanceOf(UntaggedResponse::class);
    expect($response->tokens())->toHaveCount(4);
    expect((string) $response)->toBe('* 1 FETCH (BODYSTRUCTURE (("text" "plain" ("charset" "utf-8") NIL NIL "quoted-printable" 11 1 NIL NIL NIL) ("text" "html" ("charset" "utf-8") NIL NIL "quoted-printable" 18 1 NIL NIL NIL) "alternative" ("boundary" "Aq14h3UL") NIL NIL) UID 1)');
});

test('parses response tokens', function (array|string $feed, string $type, string $value) {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed($feed);

    $tokenizer = new ImapTokenizer($stream);
    $parser = new ImapParser($tokenizer);
    $response = $parser->next();

    expect($response)->toBeInstanceOf($type);
    expect((string) $response)->toBe($value);
})->with([
    ['()', ListData::class, '()'],
    ['(A B C)', ListData::class, '(A B C)'],
    [['{0}', ''], Literal::class, "{0}\r\n"],
    ['(A (B C) D)', ListData::class, '(A (B C) D)'],
    [['{5}', 'Hello'], Literal::class, "{5}\r\nHello"],
    ['((A) (B (C)))', ListData::class, '((A) (B (C)))'],
    ['"Hello, world!"', QuotedString::class, '"Hello, world!"'],
    [['{12}', 'Hello', 'Bye'], Literal::class, "{12}\r\nHello\r\nBye\r\n"],
    ['* OK Dovecot ready.', UntaggedResponse::class, '* OK Dovecot ready.'],
    ['* 2 FETCH (UID 102)', UntaggedResponse::class, '* 2 FETCH (UID 102)'],
    ['TAG1 OK FETCH completed', TaggedResponse::class, 'TAG1 OK FETCH completed'],
    [
        '* QUOTA "#user/testuser" (STORAGE 512 1024)',
        UntaggedResponse::class, '* QUOTA "#user/testuser" (STORAGE 512 1024)',
    ],
    ['* SEARCH 1 2 3', UntaggedResponse::class, '* SEARCH 1 2 3'],
    ['A007 NO [ALERT] System busy', TaggedResponse::class, 'A007 NO [ALERT] System busy'],
    [
        [
            '* 1 FETCH (BODY {14}',
            'Hello World!',
            ')',
        ],
        UntaggedResponse::class,
        "* 1 FETCH (BODY {14}\r\nHello World!\r\n)",
    ],
]);

test('parses fetch response with body text then header', function () {
    $stream = new FakeStream;
    $stream->open();

    // Simulating BODY[TEXT] before BODY[HEADER]
    $stream->feed([
        '* 1 FETCH (UID 123 FLAGS (\\Seen) BODY[TEXT] {13}',
        'Hello World',
        ' BODY[HEADER] {23}',
        'Subject: Test Message',
        ')',
    ]);

    $tokenizer = new ImapTokenizer($stream);
    $parser = new ImapParser($tokenizer);

    $response = $parser->next();

    expect($response)->toBeInstanceOf(UntaggedResponse::class);

    // Get the ListData at index 3 (the FETCH data)
    $data = $response->tokenAt(3);
    expect($data)->toBeInstanceOf(ListData::class);

    // Verify we can lookup UID
    $uid = $data->lookup('UID');
    expect($uid)->not->toBeNull();
    expect($uid->value())->toBe('123');

    // Verify we can lookup FLAGS
    $flags = $data->lookup('FLAGS');
    expect($flags)->not->toBeNull();

    // Verify we can lookup both BODY sections with correct content
    $text = $data->lookup('[TEXT]');
    expect($text)->not->toBeNull();
    expect($text->value())->toBe("Hello World\r\n");

    $header = $data->lookup('[HEADER]');
    expect($header)->not->toBeNull();
    expect($header->value())->toBe("Subject: Test Message\r\n");
});

test('parses fetch response with body header then text', function () {
    $stream = new FakeStream;
    $stream->open();

    // Simulating BODY[HEADER] before BODY[TEXT]
    $stream->feed([
        '* 1 FETCH (UID 456 FLAGS (\\Seen) BODY[HEADER] {26}',
        'From: sender@example.com',
        ' BODY[TEXT] {20}',
        'Message body here.',
        ')',
    ]);

    $tokenizer = new ImapTokenizer($stream);
    $parser = new ImapParser($tokenizer);

    $response = $parser->next();

    expect($response)->toBeInstanceOf(UntaggedResponse::class);

    // Get the ListData at index 3 (the FETCH data)
    $data = $response->tokenAt(3);
    expect($data)->toBeInstanceOf(ListData::class);

    // Verify we can lookup UID
    $uid = $data->lookup('UID');
    expect($uid)->not->toBeNull();
    expect($uid->value())->toBe('456');

    // Verify we can lookup FLAGS
    $flags = $data->lookup('FLAGS');
    expect($flags)->not->toBeNull();
    expect($flags->tokens())->toHaveCount(1);
    expect($flags->tokenAt(0)->value())->toBe('\\Seen');

    // Verify we can lookup both BODY sections with correct content
    $header = $data->lookup('[HEADER]');
    expect($header)->not->toBeNull();
    expect($header->value())->toBe("From: sender@example.com\r\n");

    $text = $data->lookup('[TEXT]');
    expect($text)->not->toBeNull();
    expect($text->value())->toBe("Message body here.\r\n");
});

test('parses fetch response with all metadata and body parts', function () {
    $stream = new FakeStream;
    $stream->open();

    // Full FETCH response with all common fields
    $stream->feed([
        '* 1 FETCH (UID 789 RFC822.SIZE 1024 FLAGS (\\Seen \\Flagged) BODY[TEXT] {25}',
        'This is the email body.',
        ' BODY[HEADER] {46}',
        'To: recipient@example.com',
        'Subject: Re: Test',
        ')',
    ]);

    $tokenizer = new ImapTokenizer($stream);
    $parser = new ImapParser($tokenizer);

    $response = $parser->next();

    expect($response)->toBeInstanceOf(UntaggedResponse::class);

    $data = $response->tokenAt(3);
    expect($data)->toBeInstanceOf(ListData::class);

    $flags = $data->lookup('FLAGS')->tokens();

    expect($flags)->toHaveCount(2);
    expect($flags[0]->value())->toBe('\\Seen');
    expect($flags[1]->value())->toBe('\\Flagged');
    expect($data->lookup('UID')?->value())->toBe('789');
    expect($data->lookup('RFC822.SIZE')?->value())->toBe('1024');
    expect($data->lookup('[TEXT]')->value())->toBe("This is the email body.\r\n");
    expect($data->lookup('[HEADER]')->value())->toBe("To: recipient@example.com\r\nSubject: Re: Test\r\n");
});

test('parsed responses retain independent tokens as parsing advances', function (string $prefix) {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        $prefix.' [PERMANENTFLAGS (SAME SAME)] First reply',
        $prefix.' [PERMANENTFLAGS (SAME OTHER)] Second reply',
    ]);

    $parser = new ImapParser(new ImapTokenizer($stream));

    $first = $parser->next();
    $second = $parser->next();

    expect($first->code()->values())->toBe(['PERMANENTFLAGS', ['SAME', 'SAME']]);
    expect($second->code()->values())->toBe(['PERMANENTFLAGS', ['SAME', 'OTHER']]);

    expect(fn () => $first->tokens()[0]->value = 'changed')->toThrow(Error::class);
    expect(fn () => $first->code()->first()->value = 'changed')->toThrow(Error::class);
    expect(fn () => $first->code()->tokenAt(1)->first()->value = 'changed')->toThrow(Error::class);

    expect((string) $first)->toBe($prefix.' [PERMANENTFLAGS (SAME SAME)] First reply');
    expect((string) $second)->toBe($prefix.' [PERMANENTFLAGS (SAME OTHER)] Second reply');
    expect($parser->next())->toBeNull();
})->with(['* OK', '+', 'A001 OK']);

test('standalone parsed tokens remain independent as parsing advances', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feedRaw('"same" "same" "last"');

    $parser = new ImapParser(new ImapTokenizer($stream));

    $first = $parser->next();
    $second = $parser->next();
    $third = $parser->next();

    expect($first)->not->toBe($second);
    expect($first->value())->toBe('same');
    expect($second->value())->toBe('same');
    expect($third->value())->toBe('last');

    expect(fn () => $first->value = 'changed')->toThrow(Error::class);

    expect($first->value())->toBe('same');
    expect($second->value())->toBe('same');
    expect($third->value())->toBe('last');
    expect($parser->next())->toBeNull();
});

test('the parser stops at the end of each response without reading ahead', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->timeoutWhenEmpty();

    $parser = new ImapParser(new ImapTokenizer($stream));

    $stream->feedRaw(["* 2 EXISTS\r", "\n"]);
    expect($parser->next())->toBeInstanceOf(UntaggedResponse::class);

    $stream->feed('+ Ready for literal data');
    expect($parser->next())->toBeInstanceOf(ContinuationResponse::class);

    $stream->feed('123 OK Done');
    expect($parser->next())->toBeInstanceOf(TaggedResponse::class);
    expect($stream->meta()['timed_out'])->toBeFalse();
});

test('the parser identifies the kind of response that ended before CRLF', function (string $line, string $type) {
    $stream = new FakeStream;
    $stream->open();
    $stream->feedRaw($line);

    $parser = new ImapParser(new ImapTokenizer($stream));

    expect(fn () => $parser->next())->toThrow(ImapParserException::class, "Unterminated $type response");
})->with([
    ['* OK Welcome', 'untagged'],
    ['+ Continue', 'continuation'],
    ['TAG1 OK Done', 'tagged'],
    ['123 OK Done', 'tagged'],
]);

test('preserves flag keywords without changing subsequent fetch fields', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed('* 1 FETCH (UID 7 FLAGS (work>done work[done work<done> NIL [first <last 001 \Seen) BODY[TEXT]<0> "text" THREADID NIL)');

    $response = (new ImapParser(new ImapTokenizer($stream)))->next();
    $message = FetchedMessageData::fromResponse($response);

    expect($message->flags())->toBe([
        'work>done', 'work[done', 'work<done>', 'NIL', '[first', '<last', '001', '\Seen',
    ]);
    expect($message->get('BODY[TEXT]<0>'))->toBe('text');
    expect($message->get('THREADID', 'missing'))->toBeNull();
});

test('preserves brackets in header names without consuming the section or offset', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* 1 FETCH (BODY[1.HEADER.FIELDS.NOT (X-Test[1] A>B X[A)]<0> "headers" BODY[TEXT]<5> "text")',
        'TAG1 OK Done',
    ]);

    $parser = new ImapParser(new ImapTokenizer($stream));
    $message = FetchedMessageData::fromResponse($parser->next());

    expect($message->get('BODY[1.HEADER.FIELDS.NOT (X-Test[1] A>B X[A)]<0>'))->toBe('headers');
    expect($message->get('BODY[TEXT]<5>'))->toBe('text');
    expect((string) $parser->next())->toBe('TAG1 OK Done');
});

test('preserves unquoted names and the following response', function (string $line, array $data) {
    $stream = new FakeStream;
    $stream->open();
    $stream->feedRaw(str_split($line."\r\n"));
    $stream->feed('TAG1 OK Done');

    $parser = new ImapParser(new ImapTokenizer($stream));

    expect($parser->next()->toArray())->toBe($data);
    expect((string) $parser->next())->toBe('TAG1 OK Done');
})->with([
    ['* LIST () "/" Projects[2025', ['*', 'LIST', [], '/', 'Projects[2025']],
    ['* LSUB () NIL A]B', ['*', 'LSUB', [], 'NIL', 'A]B']],
    ['* Status A>B (MESSAGES 4)', ['*', 'Status', 'A>B', ['MESSAGES', '4']]],
    ['* QUOTAROOT 123[work "root"', ['*', 'QUOTAROOT', '123[work', 'root']],
    ['* QUOTA user[home (STORAGE 1 2)', ['*', 'QUOTA', 'user[home', ['STORAGE', '1', '2']]],
    ['* X-LABELS (A>B [Inbox])', ['*', 'X-LABELS', ['A>B', '[Inbox]']]],
    ['* LIST () "/" <new> (OLDNAME (A>B))', ['*', 'LIST', [], '/', '<new>', ['OLDNAME', ['A>B']]]],
]);

test('keeps quoted and literal mailbox names intact', function (string $name, string $type) {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed('* LIST () "/" '.$name);

    $response = (new ImapParser(new ImapTokenizer($stream)))->next();

    expect($response->tokenAt(4))->toBeInstanceOf($type)
        ->and($response->tokenAt(4)->value())->toBe('[My Folder]');
})->with([
    ['"[My Folder]"', QuotedString::class],
    ["{11}\r\n[My Folder]", Literal::class],
]);

test('preserves capability names as atoms', function (string $type) {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed(["* $type IMAP4rev1 X>TEST X[ONE X<TWO>", 'TAG1 OK Done']);

    $parser = new ImapParser(new ImapTokenizer($stream));

    expect($parser->next()->toArray())->toBe(['*', $type, 'IMAP4rev1', 'X>TEST', 'X[ONE', 'X<TWO>']);
    expect((string) $parser->next())->toBe('TAG1 OK Done');
})->with(['CAPABILITY', 'Enabled']);

test('parses multiple personal namespaces', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed('* NAMESPACE (("" "/") ("Shared." ".")) NIL NIL');

    $response = (new ImapParser(new ImapTokenizer($stream)))->next();

    expect($response->tokenAt(2)->values())->toBe([['', '/'], ['Shared.', '.']]);
});

test('parses extended LIST data for mailboxes named like flag fields', function (string $name) {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed('* LIST () "/" '.$name.' ("CHILDINFO" ("SUBSCRIBED"))');

    $response = (new ImapParser(new ImapTokenizer($stream)))->next();

    expect($response->tokenAt(4)->value())->toBe($name);
    expect($response->tokenAt(5)->tokenAt(1))->toBeInstanceOf(ListData::class);
})->with(['FLAGS', 'PERMANENTFLAGS']);

test('preserves keywords in mailbox flags and permanent flags', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feedRaw(str_split("* Flags (work>done nIl 001)\r\n"));
    $stream->feed('* OK [PERMANENTFLAGS (work[done NIL \*)] Flags allowed');

    $parser = new ImapParser(new ImapTokenizer($stream));

    expect($parser->next()->tokenAt(2)->values())->toBe(['work>done', 'nIl', '001']);
    expect($parser->next()->code()->tokenAt(1)->values())->toBe(['work[done', 'NIL', '\*']);
});

test('rejects malformed flag lists', function (string $line, string $message) {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed($line);

    $parser = new ImapParser(new ImapTokenizer($stream));

    expect(fn () => $parser->next())->toThrow(ImapParserException::class, $message);
})->with([
    'missing closing parenthesis' => ['* FLAGS (work>done', 'Unterminated flag list'],
    'control byte in keyword' => ["* 1 FETCH (FLAGS (work\x01done))", 'Unexpected byte 0x01'],
]);
