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
        ->and($literal->value())->toBe($bytes)
        ->and(stream_get_contents($literal->stream()))->toBe($bytes)
        ->and($tokenizer->nextToken()->value())->toBe('NEXT');
})->with([
    [0, StringBuffer::class],
    [65535, StringBuffer::class],
    [65536, StringBuffer::class],
    [65537, StreamBuffer::class],
]);

test('streams can be read, edited and closed independently of the literal', function (bool $large) {
    $bytes = $large ? str_repeat("a\0\r\nb", 15000) : "a\0\r\nb";
    $buffer = $large ? new StreamBuffer(str_split($bytes, 8192)) : new StringBuffer($bytes);
    $literal = new Literal($buffer);

    $first = $literal->stream();
    $second = $literal->stream();

    expect(fread($first, 2))->toBe("a\0")
        ->and($literal->value())->toBe($bytes)
        ->and(ftell($first))->toBe(2)
        ->and(ftell($second))->toBe(0);

    fwrite($first, 'changed');
    fclose($first);

    expect(stream_get_contents($second))->toBe($bytes)
        ->and($literal->value())->toBe($bytes)
        ->and($literal->toLog())->toBe('[streamed '.strlen($bytes).' bytes]')
        ->and(stream_get_contents($literal->stream()))->toBe($bytes);
})->with(['short literal' => false, 'large literal' => true]);

test('literal values remain immutable through JSON and PHP serialization', function (bool $streamed) {
    $literal = new Literal($streamed ? new StreamBuffer(['hel', 'lo']) : 'hello');

    expect(fn () => $literal->value = 'changed')->toThrow(Error::class);
    expect(fn () => $literal->value[0] = 'H')->toThrow(Error::class);

    expect($literal->value())->toBe('hello')
        ->and($literal->is('hello'))->toBeTrue()
        ->and($literal->isNot('hello'))->toBeFalse()
        ->and((string) $literal)->toBe("{5}\r\nhello")
        ->and(json_encode($literal))->toBe('{"value":"hello"}');

    $restored = unserialize(serialize($literal));

    expect($restored->value())->toBe('hello')
        ->and(stream_get_contents($restored->stream()))->toBe('hello');
})->with([false, true]);

test('logging and streaming a literal leave the full string unread', function () {
    $buffer = new class('hello') extends StringBuffer
    {
        public function contents(): string
        {
            throw new RuntimeException('Unexpected read of the literal contents.');
        }
    };

    $literal = new Literal($buffer);

    expect($literal->toLog())->toBe('[streamed 5 bytes]')
        ->and(stream_get_contents($literal->stream()))->toBe('hello');
});
