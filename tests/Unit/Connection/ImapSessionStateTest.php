<?php

use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Exceptions\ImapCommandException;
use DirectoryTree\Imap\Exceptions\ImapConnectionClosedException;

test('commands requiring authentication are rejected before writing', function () {
    $connection = ImapConnection::fake(['* OK Ready', 'TAG1 OK NOOP completed']);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->select())->toThrow(LogicException::class, 'SELECT');
    expect(fn () => $connection->enable('QRESYNC'))->toThrow(LogicException::class, 'ENABLE');
    expect(fn () => $connection->idle())->toThrow(LogicException::class, 'IDLE');
    expect(fn () => $connection->list())->toThrow(LogicException::class, 'LIST');
    expect(fn () => $connection->list(return: ['SPECIAL-USE']))->toThrow(LogicException::class, 'LIST');
    $connection->stream()->assertNotWritten('TAG');

    expect($connection->noop()->successful())->toBeTrue();
});

test('a pre-authenticated session rejects authentication before looking up capabilities', function () {
    $connection = ImapConnection::fake(['* PREAUTH Ready']);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect(fn () => $connection->login('user', 'secret'))->toThrow(LogicException::class, 'LOGIN');
    expect(fn () => $connection->authenticate('XOAUTH2')->current())->toThrow(LogicException::class, 'AUTHENTICATE');
    $connection->stream()->assertNotWritten('TAG');
});

test('STARTTLS requires an unauthenticated plaintext connection', function (string $greeting, string $encryption) {
    $connection = ImapConnection::fake([$greeting]);
    $connection->connect('imap.example.com', options: ['encryption' => $encryption]);

    expect(fn () => $connection->startTls())->toThrow(LogicException::class);
    $connection->stream()->assertNotWritten('STARTTLS');
})->with([
    ['* PREAUTH Ready', 'tcp'],
    ['* OK Ready', 'tls'],
]);

test('only successful authentication advances the session', function (string $method) {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Ready',
        'TAG1 NO Invalid credentials',
        'TAG2 OK Authenticated',
        'TAG3 OK SELECT completed',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    $authenticate = $method === 'login'
        ? fn () => $connection->login('user', 'secret')
        : fn () => $connection->authenticate('XOAUTH2', 'token')->current();

    expect($authenticate)->toThrow(ImapCommandException::class);
    expect(fn () => $connection->select())->toThrow(LogicException::class);

    $authenticate();

    expect($authenticate)->toThrow(LogicException::class);
    $connection->select();
    $connection->stream()->assertWritten('TAG3 SELECT "INBOX"');
})->with(['login', 'authenticate']);

test('message commands require a selected mailbox before any capability lookup', function () {
    $connection = ImapConnection::fake(['* PREAUTH Ready']);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->search(['TEXT', ['{4+}', 'test']]))->toThrow(LogicException::class, 'UID SEARCH');
    expect(fn () => $connection->fetch(1, 'FLAGS', ImapIdentifier::SequenceNumber))->toThrow(LogicException::class, 'FETCH');
    expect(fn () => $connection->close())->toThrow(LogicException::class, 'CLOSE');
    $connection->stream()->assertNotWritten('TAG');
});

test('search stops if the server closes the mailbox during a capability lookup', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK Selected',
        '* OK [CLOSED] Mailbox closed',
        '* CAPABILITY IMAP4rev1 LITERAL+',
        'TAG3 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    expect(fn () => $connection->search(['TEXT', ['{4+}', 'test']]))->toThrow(LogicException::class, 'UID SEARCH');

    $connection->stream()->assertWritten('TAG3 CAPABILITY');
    $connection->stream()->assertNotWritten('SEARCH');
    $connection->stream()->assertNotWritten('test');
    expect($connection->connected())->toBeTrue();
});

test('only the latest successful selection is current, even when reopening the same mailbox', function (): void {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK Selected',
        'TAG2 OK NOOP completed',
        'TAG3 OK Selected',
        '* OK [CLOSED] Previous mailbox closed',
        'TAG4 OK [READ-ONLY] Examined',
    ]);
    $connection->connect('imap.example.com');

    $inbox = $connection->select();
    $connection->noop();

    expect($connection->isSelected($inbox))->toBeTrue();

    $archive = $connection->select('Archive');

    expect($connection->isSelected($inbox))->toBeFalse();
    expect($connection->isSelected($archive))->toBeTrue();

    $examined = $connection->examine('Archive');

    expect($connection->isSelected($archive))->toBeFalse();
    expect($connection->isSelected($examined))->toBeTrue();
});

test('a selection belongs only to the connection and session that opened it', function (): void {
    $first = ImapConnection::fake(['* PREAUTH Ready', 'TAG1 OK Selected']);
    $second = ImapConnection::fake(['* PREAUTH Ready', 'TAG1 OK Selected']);
    $first->connect('imap.example.com');
    $second->connect('imap.example.com');

    $selection = $first->select();
    $second->select();

    expect($second->isSelected($selection))->toBeFalse();

    $first->disconnect();
    expect($first->isSelected($selection))->toBeFalse();

    $first->stream()->feed(['* PREAUTH Ready', 'TAG2 OK Selected']);
    $first->connect('imap.example.com');
    $first->select();

    expect($first->isSelected($selection))->toBeFalse();
});

test('listeners see the selection end on CLOSED or BYE during NOOP', function (string $response): void {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK Selected',
        '* 4 EXISTS',
        $response,
        'TAG2 OK NOOP completed',
    ]);
    $connection->connect('imap.example.com');
    $selection = $connection->select();

    $observed = [];
    $connection->listen(function () use ($connection, $selection, &$observed): void {
        $observed[] = $connection->isSelected($selection);
    });

    $connection->noop();

    expect($observed)->toBe([true, false, false]);
    expect($connection->isSelected($selection))->toBeFalse();
})->with([
    'CLOSED' => '* OK [CLOSED] Mailbox closed',
    'BYE' => '* BYE Server shutting down',
]);

test('a NO response to the first selection still ends the window for ENABLE', function () {
    $connection = ImapConnection::fake(['* PREAUTH Ready', 'TAG1 NO Mailbox unavailable']);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->select('café'))->toThrow(ImapCommandException::class);
    expect(fn () => $connection->enable('QRESYNC'))->toThrow(LogicException::class, 'ENABLE');
    $connection->stream()->assertNotWritten('ENABLE');
});

test('a NO response to a mailbox switch clears the selection and does not allow ENABLE', function (string $method) {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK Selected',
        'TAG2 NO Mailbox unavailable',
        'TAG3 OK Selected',
        'TAG4 OK CHECK completed',
    ]);
    $connection->connect('imap.example.com');
    $selection = $connection->select();

    expect(fn () => $connection->{$method}('Missing'))->toThrow(ImapCommandException::class);
    expect($connection->isSelected($selection))->toBeFalse();
    expect(fn () => $connection->check())->toThrow(LogicException::class, 'CHECK');
    expect(fn () => $connection->enable('QRESYNC'))->toThrow(LogicException::class, 'ENABLE');
    $connection->stream()->assertNotWritten('TAG3');

    $connection->{$method}('Archive');
    expect($connection->check()->successful())->toBeTrue();
})->with(['select', 'examine']);

test('a BAD response to a mailbox switch preserves the current selection', function (string $method) {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK Selected',
        'TAG2 BAD Invalid arguments',
        'TAG3 OK CHECK completed',
    ]);
    $connection->connect('imap.example.com');
    $selection = $connection->select('INBOX');

    expect(fn () => $connection->{$method}('Archive'))->toThrow(ImapCommandException::class);
    expect($connection->isSelected($selection))->toBeTrue();
    expect($connection->check()->successful())->toBeTrue();
})->with(['select', 'examine']);

test('leaving a mailbox requires success and never reopens ENABLE', function (string $method) {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK Selected',
        'TAG2 NO Try again',
        'TAG3 OK Closed',
        'TAG4 OK CREATE completed',
    ]);
    $connection->connect('imap.example.com');
    $selection = $connection->examine();

    expect(fn () => $connection->enable('QRESYNC'))->toThrow(LogicException::class);
    expect(fn () => $connection->{$method}())->toThrow(ImapCommandException::class);
    expect($connection->isSelected($selection))->toBeTrue();
    expect($connection->{$method}()->successful())->toBeTrue();
    expect($connection->isSelected($selection))->toBeFalse();

    expect(fn () => $connection->enable('QRESYNC'))->toThrow(LogicException::class);
    expect(fn () => $connection->expunge())->toThrow(LogicException::class);
    $connection->stream()->assertNotWritten('ENABLE');
    $connection->stream()->assertNotWritten('EXPUNGE');

    $connection->create('Archive');
    $connection->stream()->assertWritten('TAG4 CREATE "Archive"');
})->with(['close', 'unselect']);

test('finishing IDLE preserves the selected mailbox', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK Selected',
        '+ idling',
        'TAG2 OK IDLE completed',
        'TAG3 OK CHECK completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();
    $idle = $connection->idle();

    expect(fn () => $connection->close())->toThrow(LogicException::class, 'IDLE');
    $idle->finish();

    expect($connection->check()->successful())->toBeTrue();
});

test('an unsolicited CLOSED during IDLE leaves the mailbox without reopening ENABLE', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK Selected',
        '+ idling',
        '* OK [CLOSED] Mailbox closed',
        'TAG2 OK IDLE completed',
    ]);
    $connection->connect('imap.example.com');
    $selection = $connection->select();
    $connection->idle()->finish();

    expect($connection->isSelected($selection))->toBeFalse();
    expect(fn () => $connection->check())->toThrow(LogicException::class, 'CHECK');
    expect(fn () => $connection->enable('QRESYNC'))->toThrow(LogicException::class, 'ENABLE');
    $connection->stream()->assertNotWritten('TAG3');
});

test('logout ends the session and a new greeting determines the next state', function () {
    $connection = ImapConnection::fake(['* PREAUTH Ready', 'TAG1 OK Selected', '* BYE Closing', 'TAG2 OK Logged out']);
    $connection->connect('imap.example.com');
    $connection->select();
    $connection->logout();

    expect(fn () => $connection->check())->toThrow(ImapConnectionClosedException::class, '* BYE Closing');

    $connection->stream()->feed('* OK Ready');
    $connection->connect('imap.example.com');
    expect(fn () => $connection->select())->toThrow(LogicException::class);
    $connection->disconnect();
    expect(fn () => $connection->noop())->toThrow(ImapConnectionClosedException::class, 'The IMAP connection is closed.');

    $connection->stream()->feed(['* PREAUTH Ready', '* ENABLED QRESYNC', 'TAG3 OK Enabled']);
    $connection->connect('imap.example.com');
    expect($connection->enable('QRESYNC'))->toHaveCount(1);
});

test('a command can return its collected replies after the server closes the session', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        '* 3 EXISTS',
        '* BYE Server shutting down',
        'TAG1 OK SELECT completed',
    ]);
    $connection->connect('imap.example.com');

    $selection = $connection->select();

    expect($selection->exists())->toBe(3);
    expect($connection->isSelected($selection))->toBeFalse();
    expect($connection->connected())->toBeFalse();
    expect(fn () => $connection->noop())->toThrow(ImapConnectionClosedException::class, '* BYE Server shutting down');
});

test('a failed reconnect during IDLE closes the previous connection', function () {
    $connection = ImapConnection::fake(['* PREAUTH Ready']);
    $connection->connect('imap.example.com');
    $idle = $connection->idle();

    expect(fn () => $connection->connect('another.example.com', options: [
        'tls' => ['local_cert' => '/path/to/client.pem'],
    ]))->toThrow(InvalidArgumentException::class);

    expect($idle->active())->toBeFalse();
    expect($connection->connected())->toBeFalse();
    expect(fn () => $connection->noop())->toThrow(ImapConnectionClosedException::class);
    $connection->stream()->assertNotWritten('NOOP');
});

test('reconnecting during IDLE replaces the session and invalidates the old handle', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 IDLE ENABLE QRESYNC] Ready',
        '* ENABLED QRESYNC',
        'TAG1 OK Enabled',
        'TAG2 OK Selected',
        '+ idling',
        '* 2 EXISTS',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('QRESYNC');
    $connection->select();
    $idle = $connection->idle();
    $updates = $idle->responses();
    $updates->current();

    $connection->stream()->feed(['* OK [CAPABILITY IMAP4rev1] Ready', 'TAG4 OK NOOP completed']);
    $connection->connect('another.example.com');

    expect($idle->active())->toBeFalse();
    expect($idle->finish())->toBeEmpty();
    $updates->next();
    expect($updates->valid())->toBeFalse();
    expect($connection->capabilities()->advertised())->toBe(['IMAP4REV1']);
    expect($connection->capabilities()->enabled())->toBe([]);
    expect(fn () => $connection->select())->toThrow(LogicException::class);
    expect($connection->noop()->successful())->toBeTrue();
    $connection->stream()->assertNotWritten('DONE');
});
