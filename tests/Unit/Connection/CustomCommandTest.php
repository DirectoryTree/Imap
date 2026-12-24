<?php

use DirectoryTree\Imap\Connection\CommandArgumentFormatter;
use DirectoryTree\Imap\Connection\CommandInterface;
use DirectoryTree\Imap\Connection\ImapCommand;
use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Loggers\FakeLogger;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Enums\ImapCommandName;
use DirectoryTree\Imap\Enums\ImapRedaction;
use DirectoryTree\Imap\Enums\ImapSessionState;
use DirectoryTree\Imap\Exceptions\ImapCommandException;
use DirectoryTree\Imap\UsesSequenceNumbersInterface;

class CustomCommand implements CommandInterface
{
    public function __construct(
        protected string $name,
        protected array $tokens = [],
        protected ImapRedaction $redaction = ImapRedaction::None,
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function tokens(): array
    {
        return $this->tokens;
    }

    public function isAllowedIn(ImapSessionState $state): bool
    {
        return $state !== ImapSessionState::NotAuthenticated;
    }

    public function redaction(): ImapRedaction
    {
        return $this->redaction;
    }
}

test('custom returns the ordered responses through the matching tagged completion', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 ACL] Ready',
        '* ACL "INBOX" "alice" lr',
        '* 4 EXISTS',
        'TAG1 OK GETACL completed',
        'TAG2 OK NOOP completed',
    ]);
    $connection->connect('imap.example.com');

    $responses = $connection->custom(new CustomCommand('GETACL', [CommandArgumentFormatter::literal('INBOX')]));
    $connection->noop();

    $connection->stream()->assertWritten('TAG1 GETACL "INBOX"');
    expect($responses->untagged('ACL')->firstOrFail()->data()[0]->value)->toBe('INBOX');
    expect($responses->toArray())->toBe([
        ['*', 'ACL', 'INBOX', 'alice', 'lr'],
        ['*', '4', 'EXISTS'],
        ['TAG1', 'OK', 'GETACL completed'],
    ]);
});

test('custom commands can declare when they use message sequence numbers', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        '* ENABLED UIDONLY',
        'TAG1 OK Enabled',
        'TAG2 OK Selected',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('UIDONLY');
    $connection->select();

    $command = new class('THREAD', ['REFERENCES', 'UTF-8', 'ALL']) extends CustomCommand implements UsesSequenceNumbersInterface
    {
        public function usesSequenceNumbers(): bool
        {
            return true;
        }
    };

    expect(fn () => $connection->custom($command))->toThrow(InvalidArgumentException::class, 'UIDONLY');
    $connection->stream()->assertNotWritten('TAG3');
});

test('custom rejects built-in commands before writing to the stream', function () {
    $connection = ImapConnection::fake(['* OK Ready', 'TAG1 OK NOOP completed']);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->custom(new ImapCommand(ImapCommandName::StartTls)))
        ->toThrow(InvalidArgumentException::class);

    $connection->stream()->assertNotWritten('STARTTLS');
    expect($connection->noop()->tag()->value)->toBe('TAG1');
});

test('a custom command checks the session and gets a new tag on each execution', function () {
    $connection = ImapConnection::fake([
        '* OK Ready',
        '* PREAUTH [CAPABILITY IMAP4rev1 QUOTASET] Ready',
        'TAG1 OK Quota set',
        'TAG2 OK Selected',
        'TAG3 OK Quota set',
        'TAG4 OK CHECK completed',
    ]);
    $command = new CustomCommand('SETQUOTA', [CommandArgumentFormatter::literal('user'), '(STORAGE 512)']);

    $connection->connect('imap.example.com');
    expect(fn () => $connection->custom($command))->toThrow(LogicException::class, 'SETQUOTA');
    $connection->stream()->assertNotWritten('SETQUOTA');

    $connection->connect('imap.example.com');
    $connection->custom($command);
    $connection->select();
    $connection->custom($command);
    expect($connection->check()->successful())->toBeTrue();

    $connection->stream()->assertWritten('TAG1 SETQUOTA "user" (STORAGE 512)');
    $connection->stream()->assertWritten('TAG3 SETQUOTA "user" (STORAGE 512)');
});

test('custom command names must be a single unreserved atom', function (string $name) {
    $connection = ImapConnection::fake(['* PREAUTH Ready']);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->custom(new CustomCommand($name)))->toThrow(InvalidArgumentException::class);
    $connection->stream()->assertNotWritten('TAG');
})->with(['', 'login', 'sElEcT', 'UID', 'UID FETCH', 'unauthenticate', 'X-TEST arg', "X-TEST\r\nTAG2 NOOP"]);

test('rejected sensitive custom command tokens are hidden in stack traces', function (string|array $token) {
    $connection = ImapConnection::fake(['* PREAUTH Ready']);
    $connection->connect('imap.example.com');
    $command = new CustomCommand('X-TOKEN', [$token], redaction: ImapRedaction::Always);

    $ignoreArgs = ini_set('zend.exception_ignore_args', '0');

    try {
        expect(fn () => $connection->custom($command))
            ->toThrow(function (InvalidArgumentException $exception) {
                expect($exception->getTrace()[0]['args'][0])->toBeInstanceOf(SensitiveParameterValue::class);
            });
    } finally {
        ini_set('zend.exception_ignore_args', $ignoreArgs);
    }

    $connection->stream()->assertNotWritten('TAG');
})->with([
    'command part' => ["secret\r"],
    'literal marker' => [['secret', 'value']],
]);

test('a rejected custom command omits arguments from the exception and keeps them in the protocol log', function () {
    $stream = new FakeStream;
    $stream->feed(['* PREAUTH Ready', 'TAG1 NO Command rejected']);
    $logger = new FakeLogger;
    $connection = new ImapConnection($stream, $logger);
    $connection->connect('imap.example.com');

    $command = new CustomCommand('X-NOTE', ['"draft"'], redaction: ImapRedaction::Exceptions);

    expect(fn () => $connection->custom($command))->toThrow(function (ImapCommandException $e) {
        expect((string) $e->command())->toBe('TAG1 X-NOTE');
        expect($e->getMessage())->not->toContain('draft');
    });

    $stream->assertWritten('TAG1 X-NOTE "draft"');
    $logger->assertSent('TAG1 X-NOTE "draft"');
});

test('a sensitive custom command keeps literal framing and redacts its arguments after sending', function () {
    $stream = new FakeStream;
    $stream->feed(['* PREAUTH Ready', '+ Send literal', 'TAG1 NO Command rejected']);
    $logger = new FakeLogger;
    $connection = new ImapConnection($stream, $logger);
    $connection->connect('imap.example.com');

    $command = new CustomCommand('X-TOKEN', [['{6}', 'secret']], redaction: ImapRedaction::Always);

    expect(fn () => $connection->custom($command))->toThrow(function (ImapCommandException $e) {
        expect((string) $e->command())->toBe('TAG1 X-TOKEN');
        expect($e->command()->type())->toBeNull();
        expect($e->command()->tokens())->toBeEmpty();
        expect($e->getMessage())->not->toContain('secret');
    });

    $stream->assertWritten('TAG1 X-TOKEN {6}');
    $stream->assertWritten('secret');
    $logger->assertSent('[redacted]', times: 2);
    expect(var_export($connection, true))->not->toContain('secret');
    expect($command->tokens())->toBe([['{6}', 'secret']]);
});
