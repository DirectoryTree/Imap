<?php

use DirectoryTree\Imap\Connection\CommandArgumentFormatter;

test('literal returns a double-quoted escaped string when no newline is present', function () {
    expect(CommandArgumentFormatter::literal('hello'))->toBe('"hello"');
    expect(CommandArgumentFormatter::literal('He said: "Hi"'))->toBe('"He said: \\"Hi\\""');
});

test('charset uses atoms when possible and quotes other names', function () {
    expect(CommandArgumentFormatter::charset('UTF-8'))->toBe('UTF-8');
    expect(CommandArgumentFormatter::charset('US-ASCII'))->toBe('US-ASCII');
    expect(CommandArgumentFormatter::charset('UTF "8"'))->toBe('"UTF \\"8\\""');
});

test('charset rejects control characters', function (string $charset) {
    expect(fn () => CommandArgumentFormatter::charset($charset))->toThrow(InvalidArgumentException::class);
})->with(["UTF\0-8", "UTF\t-8", "UTF\r-8", "UTF\n-8", "UTF\x7f-8"]);

test('atom accepts valid IMAP atoms', function (string $atom) {
    expect(CommandArgumentFormatter::atom($atom))->toBe($atom);
})->with(['QRESYNC', 'UTF8=ACCEPT', 'X-GOOD-IDEA', 'project}alpha']);

test('atom rejects invalid IMAP atoms', function (string $atom) {
    expect(fn () => CommandArgumentFormatter::atom($atom))->toThrow(InvalidArgumentException::class);
})->with(['', 'BAD CAPABILITY', "BAD\r\nCAPABILITY", 'BAD]CAPABILITY', 'BAD\\CAPABILITY', 'project{alpha']);

test('mechanism accepts valid SASL mechanism names', function (string $mechanism) {
    expect(CommandArgumentFormatter::mechanism($mechanism))->toBe($mechanism);
})->with(['PLAIN', 'XOAUTH2', 'X-CUSTOM_MECHANISM']);

test('mechanism rejects invalid SASL mechanism names', function (string $mechanism) {
    expect(fn () => CommandArgumentFormatter::mechanism($mechanism))->toThrow(InvalidArgumentException::class);
})->with(['', 'plain', 'BAD MECHANISM', "BAD\r\nMECHANISM", str_repeat('A', 21)]);

test('literal preserves carriage returns and newlines using literals', function (string $input) {
    $expected = ['{'.strlen($input).'}', $input];
    expect(CommandArgumentFormatter::literal($input))->toBe($expected);
})->with(["hello\nworld", "hello\rworld", "hello\r\nworld"]);

test('literal handles an array of literals', function () {
    expect(CommandArgumentFormatter::literal(['first', 'second']))->toBe(['"first"', '"second"']);
});

test('list returns a properly formatted parenthesized list for a flat array', function () {
    expect(CommandArgumentFormatter::list(['"a"', '"b"', '"c"']))->toBe('("a" "b" "c")');
});

test('list handles nested arrays recursively', function () {
    expect(CommandArgumentFormatter::list(['"a"', ['"b"', '"c"']]))->toBe('("a" ("b" "c"))');
});

test('list returns empty parentheses for an empty array', function () {
    expect(CommandArgumentFormatter::list([]))->toBe('()');
});

test('flag preserves system flags and keywords', function (string $flag) {
    expect(CommandArgumentFormatter::flag($flag))->toBe($flag);
})->with(['\\Seen', '\\Draft', '\\Custom', 'Important', '$Junk']);

test('flag rejects control characters', function () {
    expect(fn () => CommandArgumentFormatter::flag("Important\r\nX1 NOOP"))
        ->toThrow(InvalidArgumentException::class);
});

test('literal preserves control and non-ASCII bytes', function (string $input) {
    expect(CommandArgumentFormatter::literal($input))->toBe(['{'.strlen($input).'}', $input]);
})->with(["password\tvalue", "value\x01", "value\x7f", 'café', "value\xff"]);

test('literal rejects NUL bytes', function () {
    expect(fn () => CommandArgumentFormatter::literal("pass\0word"))->toThrow(InvalidArgumentException::class);
});
