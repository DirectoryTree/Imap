<?php

use DirectoryTree\Imap\Connection\ImapCommand;
use DirectoryTree\Imap\Connection\ImapCommandLine;
use DirectoryTree\Imap\Connection\Responses\Response;
use DirectoryTree\Imap\Exceptions\ImapCommandException;

test('command exceptions redact authentication arguments without changing the original command', function (string $name) {
    $command = new ImapCommand('A001', $name, ['user', 'secret']);

    $exception = ImapCommandException::make($command, new Response([]));

    expect($exception->getMessage())->toContain("A001 {$name} [redacted] [redacted]");
    expect($exception->command()->tokens())->toBe(['[redacted]', '[redacted]']);
    expect($command->tokens())->toBe(['user', 'secret']);
})->with(['login', 'Authenticate']);

test('command exceptions preserve ordinary command arguments', function () {
    $command = new ImapCommand('A001', 'SELECT', ['INBOX']);

    $exception = ImapCommandException::make($command, new Response([]));

    expect($exception->getMessage())->toContain('A001 SELECT INBOX');
    expect($exception->command())->toBe($command);
});

test('compile rejects control characters in command syntax', function (string $tag, string $command, array $tokens) {
    expect(fn () => (new ImapCommand($tag, $command, $tokens))->compile())
        ->toThrow(InvalidArgumentException::class);
})->with([
    ["A001\r\nX1 NOOP", 'NOOP', []],
    ['A001', "NOOP\r\nX1 NOOP", []],
    ['A001', 'UID SEARCH', ["UID 1\r\nX1 SELECT Secret"]],
    ['A001', 'NOOP', ["foo\rbar"]],
    ['A001', 'NOOP', ["foo\nbar"]],
    ['A001', 'NOOP', ["foo\0bar"]],
    ['A001', 'APPEND', [["{5}\r\nX1 NOOP", 'hello']]],
    ['A001', 'APPEND', [['{5}', 'hello'], "foo\r\nX1 NOOP"]],
]);

test('compile preserves control characters in literal content', function () {
    $literal = "Subject: Test\r\n\r\nX1 NOOP\r\n";
    $command = new ImapCommand('A001', 'APPEND', ['"INBOX"', ['{'.strlen($literal).'}', $literal]]);

    $lines = $command->compile();

    expect($lines)->toHaveCount(2);
    expect($lines[1]->value)->toBe($literal);
});

test('compile returns correct command lines for no tokens', function () {
    $cmd = new ImapCommand('A001', 'NOOP');

    $lines = $cmd->compile();

    expect($lines)->toHaveCount(1);
    expect($lines[0])->toBeInstanceOf(ImapCommandLine::class);
    expect((string) $lines[0])->toBe('A001 NOOP');
    expect($lines[0]->synchronizing)->toBeFalse();
});

test('compile returns correct command lines for string tokens', function () {
    $cmd = new ImapCommand('A002', 'LOGIN', ['user', 'pass']);

    $lines = $cmd->compile();

    expect($lines)->toHaveCount(1);
    expect((string) $lines[0])->toBe('A002 LOGIN user pass');
});

test('redacted returns command lines with tokens redacted for safety', function () {
    $cmd = new ImapCommand('A002', 'LOGIN', ['user', 'pass']);

    $lines = $cmd->redacted()->compile();

    expect($lines)->toHaveCount(1);
    expect((string) $lines[0])->toBe('A002 LOGIN [redacted] [redacted]');
});

test('redacted preserves literal framing while hiding its contents', function () {
    $cmd = new ImapCommand('A002', 'LOGIN', [['{4}', 'user']]);

    $lines = $cmd->redacted()->compile();

    expect($lines)->toHaveCount(2);
    expect((string) $lines[0])->toBe('A002 LOGIN {4}');
    expect((string) $lines[1])->toBe('[redacted]');
});

test('compile returns correct command lines with a literal token', function () {
    $cmd = new ImapCommand('A003', 'APPEND "INBOX"', [
        ['{12}', 'literal-data'],
    ]);

    $lines = $cmd->compile();

    expect($lines)->toHaveCount(2);
    expect((string) $lines[0])->toBe('A003 APPEND "INBOX" {12}');
    expect($lines[0]->synchronizing)->toBeTrue();
    expect((string) $lines[1])->toBe('literal-data');
    expect($lines[1]->synchronizing)->toBeFalse();
});

test('compile marks non-synchronizing literal command lines', function () {
    $cmd = new ImapCommand('A003', 'APPEND "INBOX"', [
        ['{12+}', 'literal-data'],
    ]);

    $lines = $cmd->compile();

    expect($lines)->toHaveCount(2);
    expect((string) $lines[0])->toBe('A003 APPEND "INBOX" {12+}');
    expect($lines[0]->synchronizing)->toBeFalse();
    expect((string) $lines[1])->toBe('literal-data');
});

test('compile returns correct command lines with multiple tokens including a literal', function () {
    $cmd = new ImapCommand('A004', 'COMMAND', [
        'TOKEN1',
        ['{3}', 'LIT'],
        'TOKEN2',
    ]);

    $lines = $cmd->compile();

    expect($lines)->toHaveCount(2);
    expect((string) $lines[0])->toBe('A004 COMMAND TOKEN1 {3}');
    expect($lines[0]->synchronizing)->toBeTrue();
    expect((string) $lines[1])->toBe('LIT TOKEN2');
});

test('compile tracks synchronization and required capabilities for each command line', function () {
    $cmd = new ImapCommand('A004', 'COMMAND', [
        ['{5+}', 'FIRST'],
        ['{6}', 'SECOND'],
    ]);

    $lines = $cmd->compile();

    expect($lines)->toHaveCount(3);
    expect((string) $lines[0])->toBe('A004 COMMAND {5+}');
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
    $cmd = new ImapCommand('A003', 'APPEND "INBOX"', [
        ['{12}', 'literal-data'],
    ]);

    $expected = "A003 APPEND \"INBOX\" {12}\r\nliteral-data";

    expect((string) $cmd)->toBe($expected);
});

test('compile caches result on subsequent calls', function () {
    $cmd = new ImapCommand('A005', 'NOOP');

    $firstCall = $cmd->compile();
    $secondCall = $cmd->compile();

    expect($firstCall)->toBe($secondCall);
});

test('compile rejects malformed literal tokens', function (array $token) {
    $cmd = new ImapCommand('A001', 'APPEND', [$token]);

    expect(fn () => $cmd->compile())->toThrow(InvalidArgumentException::class, 'Invalid IMAP literal token.');
})->with([
    'missing payload' => [['{4}']],
    'non-string marker' => [[4, 'test']],
    'non-string payload' => [['{4}', 1234]],
    'missing numeric keys' => [['marker' => '{4}', 'literal' => 'test']],
]);

test('compile rejects invalid literal markers', function (string $marker) {
    $cmd = new ImapCommand('A001', 'APPEND', [[$marker, 'test']]);

    expect(fn () => $cmd->compile())->toThrow(InvalidArgumentException::class, 'Invalid IMAP literal marker.');
})->with([
    '{four}',
    "{4}\r\nA002 LOGOUT",
]);

test('compile preserves control characters inside literal contents', function () {
    $cmd = new ImapCommand('A001', 'APPEND', [['{12}', "hello\r\nworld"]]);

    $lines = $cmd->compile();

    expect((string) $lines[0])->toBe('A001 APPEND {12}');
    expect((string) $lines[1])->toBe("hello\r\nworld");
});
