<?php

use DirectoryTree\Imap\Connection\Responses\Data\ListData;
use DirectoryTree\Imap\Connection\Responses\Data\ResponseCodeData;
use DirectoryTree\Imap\Connection\Tokens\Atom;
use DirectoryTree\Imap\Connection\Tokens\Literal;
use DirectoryTree\Imap\Support\FetchItemKey;

test('string and parsed sections share a reusable key for escaped header names', function () {
    $section = new ResponseCodeData([
        new Atom('1.header.fields'),
        new ListData([new Literal('"Subject"'), new Atom('From')]),
    ]);

    $key = FetchItemKey::fromSection('body', $section);

    expect($key)->toBe('BODY[1.HEADER.FIELDS ("\"SUBJECT\"" FROM)]')
        ->and(FetchItemKey::normalize($key))->toBe($key)
        ->and(FetchItemKey::normalize('body.peek[1.header.fields (From "\"Subject\"")]'))->toBe($key);
});

test('other section lists retain their order and repeated values', function () {
    $section = new ResponseCodeData([
        new Atom('X-EXTENSION'),
        new ListData([new Atom('B'), new Atom('A'), new Atom('B')]),
    ]);

    expect(FetchItemKey::fromSection('BODY', $section))->toBe('BODY[X-EXTENSION (B A B)]')
        ->and(FetchItemKey::normalize('body[x-extension (b a b)]'))->toBe('BODY[X-EXTENSION (B A B)]');
});
