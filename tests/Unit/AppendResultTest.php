<?php

use DirectoryTree\Imap\AppendResult;
use DirectoryTree\Imap\Connection\Responses\Data\ResponseCodeData;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;
use DirectoryTree\Imap\Connection\Tokens\Atom;

test('it creates a result from an APPENDUID response', function () {
    $response = new TaggedResponse([
        new Atom('TAG1'),
        new Atom('OK'),
        new ResponseCodeData([
            new Atom('APPENDUID'),
            new Atom('1234567890'),
            new Atom('42'),
        ]),
        new Atom('APPEND completed'),
    ]);

    $result = AppendResult::fromResponse($response);

    expect($result->uidValidity())->toBe(1234567890)
        ->and($result->uid())->toBe(42);
});

test('it creates a result without identifiers when APPENDUID is unavailable', function () {
    $response = new TaggedResponse([
        new Atom('TAG1'),
        new Atom('OK'),
        new Atom('APPEND completed'),
    ]);

    $result = AppendResult::fromResponse($response);

    expect($result->uidValidity())->toBeNull()
        ->and($result->uid())->toBeNull();
});
