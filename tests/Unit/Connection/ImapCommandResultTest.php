<?php

use DirectoryTree\Imap\Connection\ImapCommand;
use DirectoryTree\Imap\Connection\ImapCommandResult;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Tokens\Atom;
use DirectoryTree\Imap\Enums\ImapCommandName;

test('a pending command matches its name or the exact command instance', function () {
    $command = new ImapCommand('TAG1', ImapCommandName::Enable, ['QRESYNC']);
    $result = new ImapCommandResult($command);

    expect($result->isPending($command))->toBeTrue();
    expect($result->isPending(ImapCommandName::Enable))->toBeTrue();
    expect($result->isPending(ImapCommandName::Capability))->toBeFalse();
    expect($result->isPending(clone $command))->toBeFalse();

    $result->addResponse(new TaggedResponse([new Atom('TAG1'), new Atom('OK')]));

    expect($result->isPending($command))->toBeFalse();
    expect($result->isPending(ImapCommandName::Enable))->toBeFalse();
});

test('response collections remain snapshots as the result receives more responses', function () {
    $first = new UntaggedResponse([new Atom('*'), new Atom('OK')]);
    $second = new UntaggedResponse([new Atom('*'), new Atom('BYE')]);

    $result = new ImapCommandResult(new ImapCommand('TAG1', ImapCommandName::Noop));

    expect($result->responses()->isEmpty())->toBeTrue();

    $result->addResponse($first);
    $snapshot = $result->responses();

    $result->addResponse($second);

    expect($snapshot->all())->toBe([$first]);
    expect($result->responses()->all())->toBe([$first, $second]);
});
