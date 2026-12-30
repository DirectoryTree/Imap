<?php

use DirectoryTree\Imap\Connection\ImapParser;
use DirectoryTree\Imap\Connection\ImapTokenizer;
use DirectoryTree\Imap\Connection\Responses\Data\ListData;
use DirectoryTree\Imap\Connection\Responses\Data\ResponseCodeData;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Connection\Tokens\Atom;
use DirectoryTree\Imap\Connection\Tokens\EmailAddress;
use DirectoryTree\Imap\Connection\Tokens\Literal;
use DirectoryTree\Imap\Connection\Tokens\Number;
use DirectoryTree\Imap\Connection\Tokens\QuotedString;
use DirectoryTree\Imap\FetchedMessageData;
use DirectoryTree\Imap\FetchItemInterface;

test('custom fetch items use their case-insensitive response key and preserve explicit nulls', function () {
    $item = new class implements FetchItemInterface
    {
        public function key(): string
        {
            return 'threadid';
        }

        public function toImap(): string
        {
            return 'THREADID';
        }
    };

    $data = new FetchedMessageData(['THREADID' => null]);

    expect($data->has($item))->toBeTrue();
    expect($data->get($item, 'missing'))->toBeNull();
    expect($data->only($item)->toArray())->toBe(['THREADID' => null]);
});

test('only keeps the requested attributes and sequence number without changing the original', function () {
    $data = new FetchedMessageData([
        'UID' => 7,
        'BODY[TEXT]<0>' => 'abc',
        'FLAGS' => [],
        'MODSEQ' => ['6'],
    ], sequenceNumber: 2);

    $updates = $data->only('flags', 'MODSEQ', 'missing');

    expect($updates->toArray())->toBe(['FLAGS' => [], 'MODSEQ' => [6]])
        ->and($updates->sequenceNumber())->toBe(2)
        ->and($updates->uid())->toBeNull()
        ->and($data->only('body.peek[text]<0.3>')->toArray())->toBe(['BODY[TEXT]<0>' => 'abc'])
        ->and($data->only()->toArray())->toBe([])
        ->and($data->uid())->toBe(7);
});

test('only keeps the leading UID independently of the fetched attributes', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed('* 42 UIDFETCH (FLAGS (\Seen) BODY[TEXT] "hello")');

    $response = (new ImapParser(new ImapTokenizer($stream)))->next();
    $data = FetchedMessageData::fromResponse($response);
    $flags = $data->only('FLAGS');

    expect($data->uid())->toBe(42)
        ->and($data->has('UID'))->toBeFalse()
        ->and($data->get('UID'))->toBeNull()
        ->and($flags->uid())->toBe(42)
        ->and($flags->sequenceNumber())->toBeNull()
        ->and($flags->toArray())->toBe(['FLAGS' => ['\Seen']]);
});

test('merging partial updates carries the leading UID forward', function () {
    $original = new FetchedMessageData(['FLAGS' => ['\Seen']]);
    $changes = new FetchedMessageData(['MODSEQ' => [43]], uid: 42);

    $merged = $original->merge($changes)->merge(['FLAGS' => []]);

    expect($original->uid())->toBeNull()
        ->and($merged->uid())->toBe(42)
        ->and($merged->toArray())->toBe(['FLAGS' => [], 'MODSEQ' => [43]]);
});

test('only preserves the original body structure tokens', function () {
    $structure = new ListData([new Atom('TEXT'), new Atom('PLAIN')]);
    $data = new FetchedMessageData(['UID' => 7, 'BODYSTRUCTURE' => $structure]);

    expect($data->only('BODYSTRUCTURE')->bodyStructure())->toBe($structure);
});

test('it preserves multiple body sections and partial offsets', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed('* 1 FETCH (UID 7 BODY[1.2] "complete" BODY[1.2]<0> "first" BODY[1.2]<5> "second" BODY[HEADER.FIELDS (SUBJECT FROM)] "headers" BODY[] "raw message" BODY ("TEXT" "PLAIN") BINARY.SIZE[1.2] 100)');

    $response = (new ImapParser(new ImapTokenizer($stream)))->next();
    $data = FetchedMessageData::fromResponse($response);

    expect($data->get('body[1.2]'))->toBe('complete');
    expect($data->get('BODY[1.2]<0>'))->toBe('first');
    expect($data->get('BODY[1.2]<5>'))->toBe('second');
    expect($data->get('BODY[HEADER.FIELDS (SUBJECT FROM)]'))->toBe('headers');
    expect($data->get('BODY[]'))->toBe('raw message');
    expect($data->get('BODY'))->toBe(['TEXT', 'PLAIN']);
    expect($data->get('BINARY.SIZE[1.2]'))->toBe(100);
});

test('header field lookups preserve the section, field set and partial offset', function () {
    $data = new FetchedMessageData([
        'BODY[1.HEADER.FIELDS ("Subject" From)]<0>' => 'headers',
        'BODY[1.HEADER.FIELDS.NOT (Subject From)]<0>' => 'other headers',
    ]);

    $key = 'BODY.PEEK[1.HEADER.FIELDS (FROM SUBJECT)]<0.20>';

    expect($data->only($key)->get($key))->toBe('headers')
        ->and($data->toArray())->toBe([
            'BODY[1.HEADER.FIELDS (FROM SUBJECT)]<0>' => 'headers',
            'BODY[1.HEADER.FIELDS.NOT (FROM SUBJECT)]<0>' => 'other headers',
        ])
        ->and($data->get('BODY[1.HEADER.FIELDS.NOT (FROM SUBJECT)]<0>'))->toBe('other headers')
        ->and($data->has('BODY[1.HEADER.FIELDS (FROM)]<0>'))->toBeFalse()
        ->and($data->has('BODY[2.HEADER.FIELDS (FROM SUBJECT)]<0>'))->toBeFalse()
        ->and($data->has('BODY[1.HEADER.FIELDS (FROM SUBJECT)]<5>'))->toBeFalse();
});

test('fetch uses decoded header names without rendering the field list', function () {
    $fields = new class([new QuotedString('Subject'), new Literal('From'), new Atom('FROM')]) extends ListData
    {
        public function __toString(): string
        {
            throw new RuntimeException('Header fields have already been parsed.');
        }
    };

    $message = FetchedMessageData::fromResponse(new UntaggedResponse([
        new Atom('*'), new Number('7'), new Atom('UIDFETCH'),
        new ListData([
            new Atom('BODY'), new ResponseCodeData([new Atom('1.HEADER.FIELDS.NOT'), $fields]),
            new EmailAddress('10'), new Literal('headers'),
            new Atom('RFC822.SIZE'), new Number('42'),
        ]),
    ]));

    expect($message->uid())->toBe(7)
        ->and($message->get('BODY.PEEK[1.HEADER.FIELDS.NOT (From Subject)]<10.20>'))->toBe('headers')
        ->and($message->toArray())->toBe([
            'BODY[1.HEADER.FIELDS.NOT (FROM SUBJECT)]<10>' => 'headers',
            'RFC822.SIZE' => 42,
        ]);
});

test('equivalent header lists identify one attribute even when the last value is NIL', function () {
    $data = new FetchedMessageData([
        'BODY[HEADER.FIELDS (Subject From)]' => 'first',
        'BODY[HEADER.FIELDS ("From" Subject FROM)]' => null,
    ]);

    $key = 'BODY.PEEK[HEADER.FIELDS (FROM SUBJECT)]';

    expect($data->has($key))->toBeTrue()
        ->and($data->get($key, 'missing'))->toBeNull()
        ->and($data->only($key)->toArray())->toBe(['BODY[HEADER.FIELDS (FROM SUBJECT)]' => null]);
});

test('equivalent header lists in a single reply keep the last value', function (string $fields) {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed('* 1 FETCH (BODY[HEADER.FIELDS (Subject From)] "first" BODY[HEADER.FIELDS ('.$fields.')] NIL)');

    $response = (new ImapParser(new ImapTokenizer($stream)))->next();

    expect(FetchedMessageData::fromResponse($response)->toArray())->toBe([
        'BODY[HEADER.FIELDS (FROM SUBJECT)]' => null,
    ]);
})->with(['"From" Subject', 'Subject From']);

test('repeated extension sections still keep the first value', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed('* 1 FETCH (BODY[X-EXTENSION (B A)] NIL BODY[X-EXTENSION (B A)] "second")');

    $response = (new ImapParser(new ImapTokenizer($stream)))->next();

    expect(FetchedMessageData::fromResponse($response)->toArray())->toBe([
        'BODY[X-EXTENSION (B A)]' => null,
    ]);
});

test('merging fetch requests keeps one response key per section and offset', function () {
    $data = new FetchedMessageData([
        'body.peek[1]' => 'complete',
        'BODY[1]<0>' => 'first',
        'BODY[1]<5>' => 'second',
    ]);

    $merged = $data->merge(['BODY.PEEK[1]<0.5>' => null]);

    expect($merged->has('BODY.PEEK[1]<0.5>'))->toBeTrue();
    expect($merged->get('BODY.PEEK[1]<0.5>', 'missing'))->toBeNull();
    expect($merged->get('BODY.PEEK[1]<10.5>', 'missing'))->toBe('missing');
    expect($merged->toArray())->toBe([
        'BODY[1]' => 'complete',
        'BODY[1]<0>' => null,
        'BODY[1]<5>' => 'second',
    ]);
});

test('it preserves binary literal content', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* 1 FETCH (UID 7 BINARY[1] ~{3}',
        "a\0b)",
    ]);

    $response = (new ImapParser(new ImapTokenizer($stream)))->next();
    $data = FetchedMessageData::fromResponse($response);

    expect($data->get('BINARY[1]'))->toBe("a\0b");
});

test('it distinguishes omitted attributes from empty or nil attributes', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* 1 FETCH (UID 7 MODSEQ (42))',
        '* 1 FETCH (UID 7 FLAGS () BODY[TEXT] "" THREADID NIL)',
    ]);

    $parser = new ImapParser(new ImapTokenizer($stream));
    $omitted = FetchedMessageData::fromResponse($parser->next());
    $empty = FetchedMessageData::fromResponse($parser->next());

    expect($omitted->has('FLAGS'))->toBeFalse();
    expect($omitted->flags())->toBe([]);
    expect($omitted->has('BODY[TEXT]'))->toBeFalse();
    expect($empty->has('FLAGS'))->toBeTrue();
    expect($empty->flags())->toBe([]);
    expect($empty->has('BODY[TEXT]'))->toBeTrue();
    expect($empty->body())->toBe('');
    expect($empty->has('THREADID'))->toBeTrue();
    expect($empty->get('THREADID'))->toBeNull();
});

test('merging partial updates preserves omitted attributes without mutating the original', function () {
    $original = new FetchedMessageData(
        [
            'UID' => 7,
            'FLAGS' => ['\\Seen'],
            'BODY[TEXT]' => 'Existing content',
            'THREADID' => ['T123'],
        ],
        sequenceNumber: 5,
    );
    $changes = new FetchedMessageData(['FLAGS' => [], 'MODSEQ' => [43], 'THREADID' => null], sequenceNumber: 4);

    $merged = $original->merge($changes)->merge(['emailid' => ['M123']]);

    expect($merged->uid())->toBe(7);
    expect($merged->sequenceNumber())->toBe(4);
    expect($merged->flags())->toBe([]);
    expect($merged->body())->toBe('Existing content');
    expect($merged->modSequence())->toBe(43);
    expect($merged->has('THREADID'))->toBeTrue();
    expect($merged->get('THREADID'))->toBeNull();
    expect($merged->get('EMAILID'))->toBe(['M123']);
    expect($original->sequenceNumber())->toBe(5);
    expect($original->flags())->toBe(['\\Seen']);
    expect($original->has('MODSEQ'))->toBeFalse();
});

test('scalar modification sequences retain the same list format as FETCH responses', function () {
    $data = new FetchedMessageData(['modseq' => 42]);
    $merged = $data->merge(['MODSEQ' => '43']);
    $cleared = $merged->merge(['MODSEQ' => null]);

    expect($data->modSequence())->toBe(42)
        ->and($data->get('MODSEQ'))->toBe([42])
        ->and($merged->modSequence())->toBe(43)
        ->and($merged->toArray())->toBe(['MODSEQ' => [43]])
        ->and($cleared->modSequence())->toBeNull()
        ->and($cleared->get('MODSEQ', 'missing'))->toBeNull();
});

test('merging numeric attributes preserves nulls and custom identifiers', function () {
    $data = new FetchedMessageData(['uid' => '7', 'X-ID' => '00042']);

    $merged = $data->merge(['RFC822.SIZE' => null, 'MODSEQ' => ['43']]);

    expect($data->get('RFC822.SIZE', 'missing'))->toBe('missing');
    expect($merged->get('RFC822.SIZE', 'missing'))->toBeNull();
    expect($merged->toArray())->toBe([
        'UID' => 7,
        'X-ID' => '00042',
        'RFC822.SIZE' => null,
        'MODSEQ' => [43],
    ]);
});

test('it compares message content using only the headers and text body', function () {
    $data = new FetchedMessageData([
        'BODY[HEADER]' => 'Subject: Weekly report',
        'BODY[TEXT]' => 'Meeting at noon',
    ]);

    expect($data->hasSameContentAs($data->merge(['FLAGS' => ['\\Seen']])))->toBeTrue();
    expect($data->hasSameContentAs($data->merge(['BODY[HEADER]' => 'Subject: Update'])))->toBeFalse();
    expect($data->hasSameContentAs($data->merge(['BODY[TEXT]' => ''])))->toBeFalse();
});

readonly class UnstringableLiteral extends Literal
{
    public function __toString(): string
    {
        throw new RuntimeException('Literal contents should not be stringified during field extraction.');
    }
}

test('fetch extracts fields without stringifying literals or nested lists', function () {
    $nested = new class([new Atom('UID'), new Number('99')]) extends ListData
    {
        public function __toString(): string
        {
            throw new RuntimeException('Nested lists should not be stringified during field extraction.');
        }
    };

    $message = FetchedMessageData::fromResponse(new UntaggedResponse([
        new Atom('*'), new Number('1'), new Atom('FETCH'),
        new ListData([
            new Atom('X-EXTENSION'), $nested,
            new Atom('BODY'), new ResponseCodeData([new Atom('TEXT')]), new UnstringableLiteral('message body'),
            new Atom('UID'), new Number('42'),
        ]),
    ]));

    expect($message->uid())->toBe(42);
    expect($message->body())->toBe('message body');
});
