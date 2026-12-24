<?php

use DirectoryTree\Imap\Collections\FetchedResponseCollection;
use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\ImapParser;
use DirectoryTree\Imap\Connection\ImapTokenizer;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\FetchedResponse;

test('fetched responses retain the raw reply and distinguish UIDs from sequence numbers', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* 4 EXISTS',
        '* 2 FETCH (UID 7 FLAGS (\Seen))',
        '* 3 FETCH (FLAGS (\Flagged))',
        'TAG1 OK Completed',
    ]);

    $parser = new ImapParser(new ImapTokenizer($stream));
    $responses = new ResponseCollection([
        $parser->next(),
        $parser->next(),
        $parser->next(),
        $parser->next(),
    ]);

    $fetches = $responses->fetches();

    expect($fetches)->toBeInstanceOf(ResponseCollection::class);
    expect($fetches)->toHaveCount(2);
    expect($fetches[1])->toBeInstanceOf(UntaggedResponse::class);
    expect($fetches[1])->toBe($responses[1]);
    expect($fetches[2])->toBe($responses[2]);

    $parsed = FetchedResponse::collect($responses);
    $first = $parsed[0];
    $second = $parsed[1];

    expect($parsed)->toBeInstanceOf(FetchedResponseCollection::class);
    expect($parsed)->toHaveCount(2);
    expect($first->identifier(ImapIdentifier::SequenceNumber))->toBe(2);
    expect($first->identifier(ImapIdentifier::Uid))->toBe(7);
    expect($first->data()->uid())->toBe(7);
    expect($first->response())->toBe($responses[1]);
    expect($second->identifier(ImapIdentifier::SequenceNumber))->toBe(3);
    expect($second->identifier(ImapIdentifier::Uid))->toBeNull();
    expect($second->data()->uid())->toBeNull();
    expect($second->data()->flags())->toBe(['\Flagged']);
    expect($parsed->forMessageSet('3', ImapIdentifier::Uid))->toBeEmpty();
    expect($responses)->toHaveCount(4);
});
