<?php

use DirectoryTree\Imap\Connection\ImapCommand;
use DirectoryTree\Imap\Connection\ImapCommandResult;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Tokens\Atom;

test('response collections remain snapshots as the result receives more responses', function () {
    $first = new UntaggedResponse([new Atom('*'), new Atom('OK')]);
    $second = new UntaggedResponse([new Atom('*'), new Atom('BYE')]);

    $result = new ImapCommandResult(new ImapCommand('TAG1', 'NOOP'));

    expect($result->responses()->isEmpty())->toBeTrue();

    $result->addResponse($first);
    $snapshot = $result->responses();

    $result->addResponse($second);

    expect($snapshot->all())->toBe([$first]);
    expect($result->responses()->all())->toBe([$first, $second]);
});
