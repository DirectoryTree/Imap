<?php

use DirectoryTree\Imap\Connection\FakeConnection;
use DirectoryTree\Imap\Connection\ImapCommand;
use DirectoryTree\Imap\Connection\ImapCommandResult;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\TaggedCommand;
use DirectoryTree\Imap\Connection\Tokens\Atom;
use DirectoryTree\Imap\Enums\ImapCommandName;

test('the connection sends command arguments but omits them from the result', function () {
    $connection = new class(['* PREAUTH Ready', 'TAG1 OK SELECT completed']) extends FakeConnection
    {
        public function result(): ImapCommandResult
        {
            return $this->session->result();
        }
    };
    $connection->connect('imap.example.com');
    $connection->select('Archive');

    $connection->stream()->assertWritten('TAG1 SELECT "Archive"');

    $command = $connection->result()->command();

    expect($command->tag())->toBe('TAG1');
    expect($command->name())->toBe('SELECT');
    expect($command->type())->toBe(ImapCommandName::Select);
    expect($command->tokens())->toBeEmpty();
    expect((string) $command)->toBe('TAG1 SELECT');
});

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
