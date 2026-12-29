<?php

use Amp\ByteStream\BufferedReader;
use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use DirectoryTree\Imap\Connection\ConnectionInterface;
use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\SharedConnection;
use DirectoryTree\Imap\Connection\Streams\AmpStream;

use function Amp\async;
use function Amp\Socket\listen;

test('a mailbox stays selected until the entire operation finishes', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK Selected',
        '* SEARCH 12',
        'TAG2 OK Searched',
        'TAG3 OK Selected',
        '* SEARCH 34',
        'TAG4 OK Searched',
    ]);
    $connection->connect('localhost');
    $shared = new SharedConnection($connection);
    $timeout = new TimeoutCancellation(5);
    $selected = new DeferredFuture;
    $waiting = new DeferredFuture;

    $inbox = async(fn () => $shared->run(function (ConnectionInterface $imap) use ($selected, $waiting, $timeout) {
        $imap->select('INBOX');
        $selected->complete();
        $waiting->getFuture()->await($timeout);

        return $imap->search(['UNSEEN'])->identifiers()->all();
    }));

    $selected->getFuture()->await($timeout);

    $archive = async(function () use ($shared, $waiting) {
        $waiting->complete();

        return $shared->run(function (ConnectionInterface $imap) {
            $imap->select('Archive');

            return $imap->search(['UNSEEN'])->identifiers()->all();
        });
    });

    expect($inbox->await($timeout))->toBe([12]);
    expect($archive->await($timeout))->toBe([34]);
});

test('a failed operation releases the connection and preserves the exception', function () {
    $connection = ImapConnection::fake(['* PREAUTH Ready', 'TAG1 OK Done']);
    $connection->connect('localhost');
    $shared = new SharedConnection($connection);
    $exception = new RuntimeException('Operation failed');

    expect(fn () => $shared->run(fn () => throw $exception))
        ->toThrow(fn (RuntimeException $e) => expect($e)->toBe($exception));

    $next = async(fn () => $shared->run(fn (ConnectionInterface $imap) => $imap->noop()));

    expect($next->await(new TimeoutCancellation(5))->successful())->toBeTrue();
});

test('a queued command waits for IDLE to finish reading its tagged response', function () {
    $server = listen('127.0.0.1:0');
    $timeout = new TimeoutCancellation(5);
    $connection = new ImapConnection(new AmpStream);
    $shared = new SharedConnection($connection);

    $watcher = async(fn () => $shared->run(function (ConnectionInterface $imap) use ($server) {
        $imap->connect('127.0.0.1', $server->getAddress()->getPort(), ['timeout' => 5]);
        $idle = $imap->idle();

        try {
            return $idle->responses()->current()->number();
        } finally {
            $idle->finish();
        }
    }));

    $socket = $server->accept($timeout);
    $reader = new BufferedReader($socket);

    try {
        $socket->write("* PREAUTH [CAPABILITY IMAP4rev1 IDLE] Ready\r\n");
        expect($reader->readUntil("\r\n", $timeout))->toBe('TAG1 IDLE');

        $next = async(fn () => $shared->run(fn (ConnectionInterface $imap) => $imap->noop()));

        $socket->write("+ idling\r\n* 3 EXISTS\r\n");
        expect($reader->readUntil("\r\n", $timeout))->toBe('DONE');
        expect($next->isComplete())->toBeFalse();

        $socket->write("TAG1 OK Done\r\n");
        expect($reader->readUntil("\r\n", $timeout))->toBe('TAG2 NOOP');
        $socket->write("TAG2 OK Done\r\n");

        expect($watcher->await($timeout))->toBe(3);
        expect($next->await($timeout)->successful())->toBeTrue();
    } finally {
        $connection->disconnect();
        $socket->close();
    }
});

test('separate connections can run operations at the same time', function () {
    $work = ImapConnection::fake(['* PREAUTH Ready', 'TAG1 OK Done']);
    $personal = ImapConnection::fake(['* PREAUTH Ready', 'TAG1 OK Done']);
    $work->connect('localhost');
    $personal->connect('localhost');

    $first = new SharedConnection($work);
    $second = new SharedConnection($personal);

    $first->run(function (ConnectionInterface $imap) use ($second) {
        $other = async(fn () => $second->run(fn (ConnectionInterface $imap) => $imap->noop()));

        expect($other->await(new TimeoutCancellation(5))->successful())->toBeTrue();
        expect($imap->noop()->successful())->toBeTrue();
    });
});
