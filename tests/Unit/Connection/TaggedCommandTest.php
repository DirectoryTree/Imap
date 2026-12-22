<?php

use DirectoryTree\Imap\Connection\ImapCommand;
use DirectoryTree\Imap\Connection\ImapCommandLine;
use DirectoryTree\Imap\Connection\Responses\Response;
use DirectoryTree\Imap\Connection\TaggedCommand;
use DirectoryTree\Imap\Enums\ImapCommandName;
use DirectoryTree\Imap\Exceptions\ImapCommandException;

test('command exceptions redact authentication arguments without changing the original command', function (ImapCommandName $name) {
    $command = new TaggedCommand('A001', new ImapCommand($name, ['user', 'secret']));

    $exception = ImapCommandException::make($command, new Response([]));

    expect($exception->getMessage())->toContain("A001 {$name->value} [redacted] [redacted]");
    expect($exception->command()->name())->toBe($name->value);
    expect($exception->command()->type())->toBe($name);
    expect($exception->command()->tokens())->toBe(['[redacted]', '[redacted]']);
    expect($command->tokens())->toBe(['user', 'secret']);
})->with([ImapCommandName::Login, ImapCommandName::Authenticate]);

test('command exceptions preserve ordinary command arguments', function () {
    $command = new TaggedCommand('A001', new ImapCommand(ImapCommandName::Select, ['INBOX']));

    $exception = ImapCommandException::make($command, new Response([]));

    expect($exception->getMessage())->toContain('A001 SELECT INBOX');
    expect($exception->command())->toBe($command);
});

test('compile rejects control characters in command syntax', function (string $tag, ImapCommandName $name, array $tokens) {
    expect(fn () => (new TaggedCommand($tag, new ImapCommand($name, $tokens)))->compile())
        ->toThrow(InvalidArgumentException::class);
})->with([
    ["A001\r\nX1 NOOP", ImapCommandName::Noop, []],
    ['A001', ImapCommandName::UidSearch, ["UID 1\r\nX1 SELECT Secret"]],
    ['A001', ImapCommandName::Noop, ["foo\rbar"]],
    ['A001', ImapCommandName::Noop, ["foo\nbar"]],
    ['A001', ImapCommandName::Noop, ["foo\0bar"]],
    ['A001', ImapCommandName::Append, [["{5}\r\nX1 NOOP", 'hello']]],
    ['A001', ImapCommandName::Append, [['{5}', 'hello'], "foo\r\nX1 NOOP"]],
]);

test('compile preserves control characters in literal content', function () {
    $literal = "Subject: Test\r\n\r\nX1 NOOP\r\n";
    $command = new TaggedCommand('A001', new ImapCommand(ImapCommandName::Append, [
        '"INBOX"', ['{'.strlen($literal).'}', $literal],
    ]));

    $lines = $command->compile();

    expect($lines)->toHaveCount(2);
    expect($lines[1]->value)->toBe($literal);
});

test('compile returns correct command lines for no tokens', function () {
    $cmd = new TaggedCommand('A001', new ImapCommand(ImapCommandName::Noop));

    $lines = $cmd->compile();

    expect($lines)->toHaveCount(1);
    expect($lines[0])->toBeInstanceOf(ImapCommandLine::class);
    expect((string) $lines[0])->toBe('A001 NOOP');
    expect($lines[0]->synchronizing)->toBeFalse();
    expect($lines[0]->sensitive)->toBeFalse();
});

test('compile returns correct command lines for string tokens', function () {
    $cmd = new TaggedCommand('A002', new ImapCommand(ImapCommandName::Login, ['user', 'pass']));

    $lines = $cmd->compile();

    expect($lines)->toHaveCount(1);
    expect((string) $lines[0])->toBe('A002 LOGIN user pass');
    expect($lines[0]->sensitive)->toBeTrue();
});

test('redacted returns command lines with tokens redacted for safety', function () {
    $cmd = new TaggedCommand('A002', new ImapCommand(ImapCommandName::Login, ['user', 'pass']));

    $cmd->compile();
    $lines = $cmd->redacted()->compile();

    expect($lines)->toHaveCount(1);
    expect((string) $lines[0])->toBe('A002 LOGIN [redacted] [redacted]');
});

test('redacted preserves literal framing while hiding its contents', function () {
    $cmd = new TaggedCommand('A002', new ImapCommand(ImapCommandName::Login, [['{4}', 'user']]));

    $lines = $cmd->redacted()->compile();

    expect($lines)->toHaveCount(2);
    expect((string) $lines[0])->toBe('A002 LOGIN {4}');
    expect((string) $lines[1])->toBe('[redacted]');
});

test('compile returns correct command lines with a literal token', function () {
    $cmd = new TaggedCommand('A003', new ImapCommand(ImapCommandName::Append, [
        '"INBOX"',
        ['{12}', 'literal-data'],
    ]));

    $lines = $cmd->compile();

    expect($lines)->toHaveCount(2);
    expect((string) $lines[0])->toBe('A003 APPEND "INBOX" {12}');
    expect($lines[0]->synchronizing)->toBeTrue();
    expect($lines[0]->sensitive)->toBeFalse();
    expect((string) $lines[1])->toBe('literal-data');
    expect($lines[1]->synchronizing)->toBeFalse();
    expect($lines[1]->sensitive)->toBeTrue();
});

test('compile marks only the APPEND message as sensitive when the mailbox is a literal', function () {
    $cmd = new TaggedCommand('A003', new ImapCommand(ImapCommandName::Append, [
        ['{5}', 'Café'],
        ['{12}', 'literal-data'],
    ]));

    $lines = $cmd->compile();

    expect(array_column($lines, 'sensitive'))->toBe([false, false, true]);
});

test('compile marks non-synchronizing literal command lines', function () {
    $cmd = new TaggedCommand('A003', new ImapCommand(ImapCommandName::Append, [
        '"INBOX"',
        ['{12+}', 'literal-data'],
    ]));

    $lines = $cmd->compile();

    expect($lines)->toHaveCount(2);
    expect((string) $lines[0])->toBe('A003 APPEND "INBOX" {12+}');
    expect($lines[0]->synchronizing)->toBeFalse();
    expect((string) $lines[1])->toBe('literal-data');
});

test('compile returns correct command lines with multiple tokens including a literal', function () {
    $cmd = new TaggedCommand('A004', new ImapCommand(ImapCommandName::UidSearch, [
        'SUBJECT',
        ['{3}', 'LIT'],
        'UNSEEN',
    ]));

    $lines = $cmd->compile();

    expect($lines)->toHaveCount(2);
    expect((string) $lines[0])->toBe('A004 UID SEARCH SUBJECT {3}');
    expect($lines[0]->synchronizing)->toBeTrue();
    expect((string) $lines[1])->toBe('LIT UNSEEN');
});

test('compile tracks synchronization and required capabilities for each command line', function () {
    $cmd = new TaggedCommand('A004', new ImapCommand(ImapCommandName::Rename, [
        ['{5+}', 'FIRST'],
        ['{6}', 'SECOND'],
    ]));

    $lines = $cmd->compile();

    expect($lines)->toHaveCount(3);
    expect((string) $lines[0])->toBe('A004 RENAME {5+}');
    expect($lines[0]->synchronizing)->toBeFalse();
    expect($lines[0]->capability)->toBe('LITERAL-');
    expect((string) $lines[1])->toBe('FIRST {6}');
    expect($lines[1]->synchronizing)->toBeTrue();
    expect($lines[1]->capability)->toBeNull();
    expect((string) $lines[2])->toBe('SECOND');
    expect($lines[2]->synchronizing)->toBeFalse();
    expect($lines[2]->capability)->toBeNull();
});

test('to string returns the command lines joined by CRLF', function () {
    $cmd = new TaggedCommand('A003', new ImapCommand(ImapCommandName::Append, [
        '"INBOX"',
        ['{12}', 'literal-data'],
    ]));

    $expected = "A003 APPEND \"INBOX\" {12}\r\nliteral-data";

    expect((string) $cmd)->toBe($expected);
});

test('compile caches result on subsequent calls', function () {
    $cmd = new TaggedCommand('A005', new ImapCommand(ImapCommandName::Noop));

    $firstCall = $cmd->compile();
    $secondCall = $cmd->compile();

    expect($firstCall)->toBe($secondCall);
});

test('compile rejects malformed literal tokens', function (array $token) {
    $cmd = new TaggedCommand('A001', new ImapCommand(ImapCommandName::Append, [$token]));

    expect(fn () => $cmd->compile())->toThrow(InvalidArgumentException::class, 'Invalid IMAP literal token.');
})->with([
    'missing payload' => [['{4}']],
    'non-string marker' => [[4, 'test']],
    'non-string payload' => [['{4}', 1234]],
    'missing numeric keys' => [['marker' => '{4}', 'literal' => 'test']],
]);

test('compile rejects invalid literal markers', function (string $marker) {
    $cmd = new TaggedCommand('A001', new ImapCommand(ImapCommandName::Append, [[$marker, 'test']]));

    expect(fn () => $cmd->compile())->toThrow(InvalidArgumentException::class, 'Invalid IMAP literal marker.');
})->with([
    '{four}',
    "{4}\r\nA002 LOGOUT",
]);

test('compile preserves control characters inside literal contents', function () {
    $cmd = new TaggedCommand('A001', new ImapCommand(ImapCommandName::Append, [['{12}', "hello\r\nworld"]]));

    $lines = $cmd->compile();

    expect((string) $lines[0])->toBe('A001 APPEND {12}');
    expect((string) $lines[1])->toBe("hello\r\nworld");
});
