<?php

use DirectoryTree\Imap\Connection\Responses\ContinuationResponse;
use DirectoryTree\Imap\Connection\Tokens\Atom;

test('data', function () {
    $response = new ContinuationResponse([
        new Atom('+'),
        new Atom('b'),
        new Atom('c'),
    ]);

    expect($response->data())->toEqual([
        new Atom('b'),
        new Atom('c'),
    ]);
});
