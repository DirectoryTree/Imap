<?php

use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Tokens\Atom;
use DirectoryTree\Imap\Enums\ImapResponseType;

test('filtered responses retain their original offsets and order', function () {
    $first = new UntaggedResponse([new Atom('*'), new Atom('OK')]);
    $last = new UntaggedResponse([new Atom('*'), new Atom('BYE')]);
    $responses = new ResponseCollection([2 => $first, 9 => $last]);

    expect($responses)->toHaveCount(2);
    expect($responses->first())->toBe($first);
    expect($responses->last())->toBe($last);
    expect(iterator_to_array($responses->untagged(ImapResponseType::Bye)))->toBe([9 => $last]);
    expect(isset($responses[2]))->toBeTrue();
    expect($responses[2])->toBe($first);
    expect($responses[0])->toBeNull();

    $empty = $responses->tagged();

    expect($empty->isEmpty())->toBeTrue();
    expect($empty->first())->toBeNull();
    expect($empty->last())->toBeNull();
});

test('responses cannot be appended, replaced or removed through array access', function () {
    $response = new UntaggedResponse([new Atom('*'), new Atom('OK')]);
    $responses = new ResponseCollection([$response]);

    expect(function () use ($responses, $response): void {
        $responses[] = $response;
    })->toThrow(LogicException::class);

    expect(function () use ($responses, $response): void {
        $responses[0] = $response;
    })->toThrow(LogicException::class);

    expect(function () use ($responses): void {
        unset($responses[0]);
    })->toThrow(LogicException::class);

    expect($responses->all())->toBe([$response]);
});
