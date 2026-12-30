<?php

use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\LiteralStream;
use DirectoryTree\Imap\Connection\Loggers\FakeLogger;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Exceptions\ImapCommandException;
use DirectoryTree\Imap\Exceptions\ImapStreamException;
use DirectoryTree\Imap\Fetch\ChangedSince;
use DirectoryTree\Imap\FetchItemInterface;

test('append streams only the declared bytes after continuation and handles short writes', function () {
    $socket = new class extends FakeStream
    {
        /**
         * Bytes accepted across partial writes.
         */
        public string $wire = '';

        public function fwrite(string $data): int
        {
            $part = substr($data, 0, 137);
            $this->wire .= $part;

            return strlen($part);
        }
    };
    $socket->feed(['* PREAUTH Ready', '+ send literal', 'TAG1 OK [APPENDUID 1 42] Appended', 'TAG2 OK Done']);
    $logger = new FakeLogger;
    $connection = new ImapConnection($socket, $logger);
    $connection->connect('localhost');

    $body = str_repeat("é\r\nabc", 4000);
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, 'skip'.$body.'tail');
    fseek($stream, 4);

    $result = $connection->append('INBOX', new LiteralStream($stream, strlen($body)), ['\\Seen'], new DateTimeImmutable('2025-04-18 UTC'));
    $connection->noop();

    $logger->assertSent('[streamed '.strlen($body).' bytes]');
    $logger->assertNotSent($body);
    expect($result->uid())->toBe(42)
        ->and(stream_get_contents($stream))->toBe('tail')
        ->and($socket->wire)->toBe('TAG1 APPEND "INBOX" (\Seen) "18-Apr-2025 00:00:00 +0000" {'.strlen($body)."}\r\n".$body."\r\nTAG2 NOOP\r\n");
});

test('a rejected append leaves the source untouched and the session usable', function () {
    $connection = ImapConnection::fake(['* PREAUTH Ready', 'TAG1 NO Over quota', 'TAG2 OK Done']);
    $connection->connect('localhost');
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, 'message');
    rewind($stream);

    expect(fn () => $connection->append('INBOX', new LiteralStream($stream, 7)))->toThrow(ImapCommandException::class);
    expect(ftell($stream))->toBe(0);
    $connection->noop();
    $connection->stream()->assertNotWritten('message');
});

test('a failed upload closes the unfinished session', function (string $body, string $exception) {
    $connection = ImapConnection::fake(['* PREAUTH Ready', '+ Ready']);
    $connection->connect('localhost');
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, str_repeat('x', 8192).$body);
    rewind($stream);

    expect(fn () => $connection->append('INBOX', new LiteralStream($stream, 8195)))->toThrow($exception);
    expect($connection->connected())->toBeFalse();
})->with([
    'short source' => ['a', ImapStreamException::class],
    'NUL in second chunk' => ["a\0b", InvalidArgumentException::class],
]);

test('fetch buffers literals in bounded reads and logs only the byte count', function () {
    $socket = new class extends FakeStream
    {
        public function read(int $length): string|false
        {
            if ($length > 8192) {
                throw new RuntimeException('Read exceeded chunk size.');
            }

            return parent::read(min($length, 4096));
        }
    };

    $body = str_repeat("hello\r\n", 10000);
    $socket->feed(['* PREAUTH Ready', 'TAG1 OK Selected', '* 3 FETCH (UID 42 BODY[] {70000}']);
    $socket->feedRaw($body.")\r\nTAG2 OK Done\r\n* 3 FETCH (UID 42 BODY[] {3}\r\nabc)\r\nTAG3 OK Done\r\n");
    $logger = new FakeLogger;
    $connection = new ImapConnection($socket, $logger);
    $connection->connect('localhost');
    $connection->select();

    $result = $connection->fetch(42, 'BODY.PEEK[]');
    $message = $result->messages()->find(42);
    $stream = $message->stream('BODY[]');

    expect(fstat($stream)['size'])->toBe(strlen($body))
        ->and(fread($stream, 5))->toBe('hello')
        ->and($message->get('BODY[]'))->toBe($body)
        ->and($message->toArray()['BODY[]'])->toBe($body)
        ->and(ftell($stream))->toBe(5)
        ->and(stream_get_contents($stream))->toBe(substr($body, 5))
        ->and(stream_get_contents($message->stream('BODY.PEEK[]')))->toBe($body)
        ->and($result->responses()[0]->toArray()[3][4])->toBe($body)
        ->and((string) $result->responses()[0])->toBe("* 3 FETCH (UID 42 BODY [] {70000}\r\n".$body.')')
        ->and($connection->fetch(42, 'BODY.PEEK[]')->messages()->first()->get('BODY[]'))->toBe('abc');

    $socket->assertWritten('TAG2 UID FETCH 42 (BODY.PEEK[])');
    $logger->assertReceived('* 3 FETCH (UID 42 BODY [] [streamed 70000 bytes])');
});

test('fetch keeps separate streams for each message and section even when the UID arrives last', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready', 'TAG1 OK Selected',
        "* 3 FETCH (BODY[1] {3}\r\nabc BODY[2] {4}\r\ndefg UID 45 RFC822.SIZE 7)",
        "* 2 FETCH (UID 43 BODY[1] {5}\r\nother)",
        "* 1 FETCH (UID 42 RFC822.SIZE 5 BODY[1] {2}\r\nhi BODY[2] \"bye\")",
        'TAG2 OK Done', 'TAG3 OK Done',
    ]);
    $connection->connect('localhost');
    $connection->select();

    $result = $connection->fetch([42, 45], ['RFC822.SIZE', 'BODY.PEEK[1]', 'BODY.PEEK[2]']);
    $connection->noop();

    $messages = $result->messages();
    $first = $messages->find(42)->stream('BODY[1]');
    $second = $messages->find(45)->stream('BODY[1]');

    expect($messages)->toHaveCount(2)
        ->and(fread($first, 1))->toBe('h')
        ->and(stream_get_contents($second))->toBe('abc')
        ->and(stream_get_contents($first))->toBe('i')
        ->and(stream_get_contents($messages->find(42)->stream('BODY[2]')))->toBe('bye')
        ->and(stream_get_contents($messages->find(45)->stream('BODY[2]')))->toBe('defg')
        ->and($messages->find(45)->size())->toBe(7);

    $connection->stream()->assertWritten('TAG2 UID FETCH 42,45 (RFC822.SIZE BODY.PEEK[1] BODY.PEEK[2])');
});

test('fetch handles UIDFETCH literal8 data with embedded NUL and line breaks', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 ENABLE UIDONLY BINARY] Ready',
        '* ENABLED UIDONLY', 'TAG1 OK Enabled', 'TAG2 OK Selected',
        "* 42 UIDFETCH (BINARY[1] ~{5}\r\na\0\r\nb)", 'TAG3 OK Done',
    ]);
    $connection->connect('localhost');
    $connection->enable('UIDONLY');
    $connection->select();

    $message = $connection->fetch(42, 'BINARY.PEEK[1]')->messages()->find(42);

    expect(stream_get_contents($message->stream('BINARY[1]')))->toBe("a\0\r\nb")
        ->and($message->get('BINARY.PEEK[1]'))->toBe("a\0\r\nb");
});

test('fetch distinguishes missing and empty sections', function (string $reply, ?string $expected) {
    $connection = ImapConnection::fake(['* PREAUTH Ready', 'TAG1 OK Selected', $reply, 'TAG2 OK Done']);
    $connection->connect('localhost');
    $connection->select();

    $message = $connection->fetch(42, 'BODY.PEEK[]')->messages()->first();
    $stream = $message?->stream('BODY[]');

    expect($stream === null ? null : stream_get_contents($stream))->toBe($expected)
        ->and($message?->get('BODY[]'))->toBe($expected)
        ->and($message?->stream('BODY[missing]'))->toBeNull();
})->with([
    ['* 2 FETCH (UID 42 BODY[] NIL)', null],
    ['* 2 FETCH (UID 42 BODY[] "hello")', 'hello'],
    ['* 2 FETCH (UID 42 BODY[] "")', ''],
    ["* 2 FETCH (UID 42 BODY[] {0}\r\n)", ''],
    ["* 2 FETCH (UID 43 BODY[] {3}\r\nabc)", null],
]);

test('a truncated download disconnects before another command can use the stream', function () {
    $connection = ImapConnection::fake(['* PREAUTH Ready', 'TAG1 OK Selected']);
    $connection->stream()->feedRaw("* 1 FETCH (UID 42 BODY[] {20}\r\nabc");
    $connection->connect('localhost');
    $connection->select();

    expect(fn () => $connection->fetch(42, 'BODY.PEEK[]'))->toThrow(ImapStreamException::class);
    expect($connection->connected())->toBeFalse();
});

test('an empty upload still terminates its literal before the next command', function () {
    $connection = ImapConnection::fake(['* PREAUTH Ready', '+ Ready', 'TAG1 OK Appended', 'TAG2 OK Done']);
    $connection->connect('localhost');
    $source = fopen('php://temp', 'w+b');

    $connection->append('INBOX', new LiteralStream($source, 0));
    $connection->noop();

    $connection->stream()->assertWritten("TAG1 APPEND \"INBOX\" {0}\r\n");
    $connection->stream()->assertWritten("\r\n");
    $connection->stream()->assertWritten("TAG2 NOOP\r\n");
});

test('invalid stream arguments are rejected before sending a command', function () {
    $connection = ImapConnection::fake(['* PREAUTH Ready', 'TAG1 OK Selected', 'TAG2 OK Done']);
    $connection->connect('localhost');
    $connection->select();
    $source = fopen(__FILE__, 'rb');

    expect(fn () => $connection->append('INBOX', new LiteralStream($source, -1)))->toThrow(InvalidArgumentException::class);
    fclose($source);
    expect(fn () => $connection->append('INBOX', new LiteralStream($source, 1)))->toThrow(InvalidArgumentException::class);

    $connection->noop();
    $connection->stream()->assertWritten('TAG2 NOOP');
});

test('append rejects a nonblocking source before sending the literal marker', function () {
    $connection = ImapConnection::fake(['* PREAUTH Ready', 'TAG1 OK Done']);
    $connection->connect('localhost');

    [$source, $writer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    stream_set_blocking($source, false);

    expect(fn () => $connection->append('INBOX', new LiteralStream($source, 3)))
        ->toThrow(InvalidArgumentException::class, 'Expected a blocking stream.');

    $connection->stream()->assertNotWritten('APPEND');
    expect($connection->noop()->successful())->toBeTrue();
});

test('append rechecks the stream mode when the source changes after construction', function () {
    $connection = ImapConnection::fake(['* PREAUTH Ready', 'TAG2 OK Done']);
    $connection->connect('localhost');

    [$source, $writer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    $literal = new LiteralStream($source, 3);
    stream_set_blocking($source, false);

    expect(fn () => $connection->append('INBOX', $literal))
        ->toThrow(InvalidArgumentException::class, 'Expected a blocking stream.');

    $connection->stream()->assertNotWritten('APPEND');
    expect($connection->noop()->successful())->toBeTrue();
});

test('a streamed literal follows the UID from an earlier FETCH unless an expunge invalidates it', function (bool $expunge) {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready', 'TAG1 OK Selected',
        '* 2 FETCH (UID 42 FLAGS ())',
        ...($expunge ? ['* 1 EXPUNGE'] : []),
        "* 2 FETCH (BODY[] {3}\r\nabc)", 'TAG2 OK Done',
    ]);
    $connection->connect('localhost');
    $connection->select();

    $message = $connection->fetch(42, 'BODY.PEEK[]')->messages()->first();
    $stream = $message?->stream('BODY[]');

    expect($stream ? stream_get_contents($stream) : null)->toBe($expunge ? null : 'abc');
})->with([true, false]);

test('fetch combines macros, custom items and streamed sections in one request', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready', 'TAG1 OK Selected',
        '* 1 FETCH (FLAGS () INTERNALDATE "02-Sep-2026 10:00:00 +0000" RFC822.SIZE 20'
            ." X-LABEL \"inbox\" BODY[TEXT]<0> {3}\r\nabc UID 42 MODSEQ (8))",
        'TAG2 OK Done',
    ]);
    $connection->connect('localhost');
    $connection->select();

    $label = new class implements FetchItemInterface
    {
        public function key(): string
        {
            return 'X-LABEL';
        }

        public function toImap(): string
        {
            return 'X-LABEL (SHORT)';
        }
    };

    $body = 'BODY.PEEK[TEXT]<0.3>';
    $items = ['fast', $label, $body, 'MODSEQ'];

    $result = $connection->fetch(42, $items, modifiers: new ChangedSince(7));

    $connection->stream()->assertWritten(
        'TAG2 UID FETCH 42 (FLAGS INTERNALDATE RFC822.SIZE X-LABEL (SHORT) BODY.PEEK[TEXT]<0.3> MODSEQ) (CHANGEDSINCE 7)'
    );

    $message = $result->messages()->find(42);

    expect($message->size())->toBe(20)
        ->and($message->get($label))->toBe('inbox')
        ->and(stream_get_contents($message->stream($label)))->toBe('inbox')
        ->and($message->get($body))->toBe('abc')
        ->and($message->modSequence())->toBe(8)
        ->and(stream_get_contents($message->stream($body)))->toBe('abc');
});

test('a fetched stream can be appended directly without reading it into a string', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready', 'TAG1 OK Selected',
        "* 2 FETCH (BODY[] {5}\r\na\r\nbc)", 'TAG2 OK Done',
        '+ Ready', 'TAG3 OK Appended', 'TAG4 OK Done',
    ]);
    $connection->connect('localhost');
    $connection->select();

    $message = $connection->fetch(2, 'BODY.PEEK[]', ImapIdentifier::SequenceNumber)->messages()->first();
    $stream = $message->stream('BODY[]');
    unset($message);

    $connection->append('Archive', new LiteralStream($stream, fstat($stream)['size']));
    $connection->noop();

    $connection->stream()->assertWritten('TAG3 APPEND "Archive" {5}');
    $connection->stream()->assertWritten("a\r\nbc");
    $connection->stream()->assertWritten('TAG4 NOOP');
});
