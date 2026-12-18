<?php

use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\ImapCommand;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Result;
use DirectoryTree\Imap\Connection\Tokens\Atom;

test('response collections remain snapshots as the result receives more responses', function () {
    $first = new UntaggedResponse([new Atom('*'), new Atom('OK')]);
    $second = new UntaggedResponse([new Atom('*'), new Atom('BYE')]);
    $responses = new ResponseCollection([$first]);
    $result = new Result(new ImapCommand('TAG1', 'NOOP'), $responses);
    $snapshot = $result->responses();

    $result->addResponse($second);

    expect($snapshot->all())->toBe([$first]);
    expect($responses->all())->toBe([$first]);
    expect($result->responses()->all())->toBe([$first, $second]);
});
