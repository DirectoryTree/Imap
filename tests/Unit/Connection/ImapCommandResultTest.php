<?php

use DirectoryTree\Imap\Connection\ImapCommand;
use DirectoryTree\Imap\Connection\ImapCommandResult;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\TaggedCommand;
use DirectoryTree\Imap\Connection\Tokens\Atom;
use DirectoryTree\Imap\Enums\ImapCommandName;

test('a pending command matches its name or the exact command instance', function () {
    $command = new TaggedCommand('TAG1', new ImapCommand(ImapCommandName::Enable, ['QRESYNC']));
    $result = new ImapCommandResult($command);

    expect($result->isPending($command))->toBeTrue();
    expect($result->isPending(ImapCommandName::Enable))->toBeTrue();
    expect($result->isPending(ImapCommandName::Capability))->toBeFalse();
    expect($result->isPending(clone $command))->toBeFalse();

    $result->addResponse(new TaggedResponse([new Atom('TAG1'), new Atom('OK')]));

    expect($result->isPending($command))->toBeFalse();
    expect($result->isPending(ImapCommandName::Enable))->toBeFalse();
});

test('only a matching tagged response completes the command', function () {
    $command = new TaggedCommand('TAG1', new ImapCommand(ImapCommandName::Noop));
    $result = new ImapCommandResult($command);

    $result->addResponse(new TaggedResponse([new Atom('TAG2'), new Atom('OK')]));

    expect($result->isPending($command))->toBeTrue();
    expect(fn () => $result->response())->toThrow(LogicException::class);

    $completion = new TaggedResponse([new Atom('TAG1'), new Atom('NO')]);
    $result->addResponse($completion);

    expect($result->isPending($command))->toBeFalse();
    expect($result->response())->toBe($completion);
    expect($result->responses()->last())->toBe($completion);
});

test('response collections remain snapshots as the result receives more responses', function () {
    $first = new UntaggedResponse([new Atom('*'), new Atom('OK')]);
    $second = new UntaggedResponse([new Atom('*'), new Atom('BYE')]);

    $result = new ImapCommandResult(new TaggedCommand('TAG1', new ImapCommand(ImapCommandName::Noop)));

    expect($result->responses()->isEmpty())->toBeTrue();

    $result->addResponse($first);
    $snapshot = $result->responses();

    $result->addResponse($second);

    expect($snapshot->all())->toBe([$first]);
    expect($result->responses()->all())->toBe([$first, $second]);
});
