<?php

use DirectoryTree\Imap\Connection\Buffers\LiteralBufferInterface;
use DirectoryTree\Imap\Connection\Buffers\StreamBuffer;
use DirectoryTree\Imap\Connection\Buffers\StringBuffer;
use DirectoryTree\Imap\Connection\ImapTokenizer;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Connection\Tokens\Literal;

test('the declared byte count selects the literal buffer at 64 KiB', function (int $length, string $expected) {
    $stream = new FakeStream;
    $stream->open();
    $bytes = str_repeat('a', $length);
    $stream->feedRaw(["{{$length}}\r\n", $bytes.' NEXT']);

    $tokenizer = new class($stream) extends ImapTokenizer
    {
        /**
         * Buffer selected for the last literal.
         */
        public LiteralBufferInterface $selected;

        protected function newLiteralBuffer(int $length): LiteralBufferInterface
        {
            return $this->selected = parent::newLiteralBuffer($length);
        }
    };

    $literal = $tokenizer->nextToken();

    expect($tokenizer->selected)->toBeInstanceOf($expected)
        ->and($literal)->toBeInstanceOf(Literal::class)
        ->and($literal->value)->toBe($bytes)
        ->and(stream_get_contents($literal->stream()))->toBe($bytes)
        ->and($tokenizer->nextToken()->value)->toBe('NEXT');
})->with([
    [0, StringBuffer::class],
    [65535, StringBuffer::class],
    [65536, StringBuffer::class],
    [65537, StreamBuffer::class],
]);

test('literal buffers preserve bytes and the reader position across string reads', function (string $class) {
    $buffer = new $class;

    expect($buffer->length())->toBe(0)
        ->and($buffer->contents())->toBe('')
        ->and(stream_get_contents($buffer->stream()))->toBe('');

    $buffer->write("a\0");
    $buffer->write("\r\nb");

    $reader = $buffer->stream();

    expect(fread($reader, 2))->toBe("a\0")
        ->and($buffer->contents())->toBe("a\0\r\nb")
        ->and(ftell($reader))->toBe(2)
        ->and(stream_get_contents($reader))->toBe("\r\nb")
        ->and(ftell($buffer->stream()))->toBe(0);

    $buffer->write('c');

    expect($buffer->length())->toBe(6)
        ->and(stream_get_contents($buffer->stream()))->toBe("a\0\r\nbc");
})->with([StringBuffer::class, StreamBuffer::class]);

test('literal tokens preserve public value reads, writes and JSON encoding', function (string $class) {
    $buffer = new $class;
    $buffer->write('original');
    $literal = new Literal($buffer);

    expect(isset($literal->value))->toBeTrue()
        ->and($literal->is('original'))->toBeTrue()
        ->and(json_encode($literal))->toBe('{"value":"original"}');

    $restored = unserialize(serialize($literal));

    expect($restored->value)->toBe('original')
        ->and(stream_get_contents($restored->stream()))->toBe('original');

    $literal->value = 'updated';

    expect($literal->value)->toBe('updated')
        ->and((string) $literal)->toBe("{7}\r\nupdated")
        ->and(stream_get_contents($literal->stream()))->toBe('updated');
})->with([StringBuffer::class, StreamBuffer::class]);

test('indirect edits to a literal update its string, stream and byte count', function (string $class) {
    $buffer = new $class;
    $buffer->write('hello');
    $literal = new Literal($buffer);
    $reader = $literal->stream();

    $literal->value[0] = 'H';
    $value = &$literal->value;
    $value .= '!';

    expect($literal->value)->toBe('Hello!')
        ->and((string) $literal)->toBe("{6}\r\nHello!")
        ->and($literal->toLog())->toBe('[streamed 6 bytes]')
        ->and(stream_get_contents($literal->stream()))->toBe('Hello!')
        ->and(stream_get_contents($reader))->toBe('hello');
})->with([StringBuffer::class, StreamBuffer::class]);

test('logging and replacing a literal leave the original contents unread', function () {
    $buffer = new class extends StringBuffer
    {
        public function contents(): string
        {
            throw new RuntimeException('Unexpected read of the original literal.');
        }
    };
    $buffer->write('hello');

    $literal = new Literal($buffer);
    expect($literal->toLog())->toBe('[streamed 5 bytes]');

    $literal->value = 'updated';

    expect($literal->toLog())->toBe('[streamed 7 bytes]')
        ->and(stream_get_contents($literal->stream()))->toBe('updated');
});
