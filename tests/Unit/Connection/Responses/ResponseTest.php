<?php

use DirectoryTree\Imap\Connection\Responses\Data\ListData;
use DirectoryTree\Imap\Connection\Responses\Data\ResponseCodeData;
use DirectoryTree\Imap\Connection\Responses\Response;
use DirectoryTree\Imap\Connection\Tokens\Atom;
use DirectoryTree\Imap\Connection\Tokens\Literal;

test('tokens', function () {
    $response = new Response([
        new Atom('a'),
        new Atom('b'),
        new Atom('c'),
    ]);

    expect($response->tokens())->toEqual([
        new Atom('a'),
        new Atom('b'),
        new Atom('c'),
    ]);
});

test('to array', function () {
    $response = new Response([
        new Atom('a'),
        new Atom('b'),
        new Atom('c'),
    ]);

    expect($response->toArray())->toEqual([
        'a',
        'b',
        'c',
    ]);
});

test('to string', function () {
    $response = new Response([
        new Atom('a'),
        new Atom('b'),
        new Atom('c'),
    ]);

    expect((string) $response)->toEqual('a b c');
});

test('protocol logs preserve nested response formatting while replacing literal contents', function () {
    $response = new Response([
        new Atom('TAG1'),
        new Atom('NO'),
        new ResponseCodeData([
            new Atom('BADCHARSET'),
            new ListData([new Atom('US-ASCII'), new Literal('UTF-8')]),
        ]),
    ]);

    expect((string) $response)->toBe("TAG1 NO [BADCHARSET (US-ASCII {5}\r\nUTF-8)]")
        ->and($response->toLog())->toBe('TAG1 NO [BADCHARSET (US-ASCII [streamed 5 bytes])]');
});
