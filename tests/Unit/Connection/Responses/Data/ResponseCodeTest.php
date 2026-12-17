<?php

use DirectoryTree\Imap\Connection\Responses\Data\ListData;
use DirectoryTree\Imap\Connection\Responses\Data\ResponseCodeData;
use DirectoryTree\Imap\Connection\Tokens\Atom;

test('a response code without a leading token has no name', function () {
    $empty = new ResponseCodeData([]);
    $nested = new ResponseCodeData([new ListData([new Atom('Seen')])]);

    expect($empty->name())->toBeNull()
        ->and($nested->name())->toBeNull();
});

test('to string', function () {
    $response = new ResponseCodeData([
        new Atom('a'),
        new Atom('b'),
        new Atom('c'),
    ]);

    expect((string) $response)->toEqual('[a b c]');
});
