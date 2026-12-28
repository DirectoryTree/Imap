<?php

use Amp\ByteStream\BufferedReader;
use Amp\Cancellation;
use Amp\Dns\DnsRecord;
use Amp\Dns\DnsResolver;
use Amp\Socket\BindContext;
use Amp\Socket\Certificate;
use Amp\Socket\ServerTlsContext;
use Amp\TimeoutCancellation;
use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Streams\AmpStream;
use DirectoryTree\Imap\Exceptions\ImapConnectionClosedException;
use DirectoryTree\Imap\Exceptions\ImapConnectionFailedException;
use DirectoryTree\Imap\Exceptions\ImapConnectionTimedOutException;

use function Amp\async;
use function Amp\delay;
use function Amp\Dns\dnsResolver;
use function Amp\Socket\listen;

test('a second inbox can receive and finish IDLE while the first is waiting for the rest of a line', function () {
    $server = listen('127.0.0.1:0');
    $timeout = new TimeoutCancellation(5);
    $watchers = [];
    $sockets = [];
    $readers = [];

    foreach (['work', 'personal'] as $name) {
        $watchers[$name] = async(function () use ($server) {
            $connection = new ImapConnection(new AmpStream);

            try {
                $connection->connect('127.0.0.1', $server->getAddress()->getPort(), ['timeout' => 5]);
                $connection->examine('INBOX');

                $idle = $connection->idle();
                $update = $idle->responses(timeout: 5)->current();
                $remaining = $idle->finish(timeout: 5);

                return [$update->number(), $remaining->first()?->number()];
            } finally {
                $connection->disconnect();
            }
        });

        $socket = $server->accept($timeout);
        $reader = new BufferedReader($socket);

        $socket->write("* PREAUTH [CAPABILITY IMAP4rev1 IDLE] Ready\r\n");
        expect($reader->readUntil("\r\n", $timeout))->toBe('TAG1 EXAMINE "INBOX"');

        $socket->write("TAG1 OK [READ-ONLY] Selected\r\n");
        expect($reader->readUntil("\r\n", $timeout))->toBe('TAG2 IDLE');

        $socket->write("+ idling\r\n");

        $sockets[$name] = $socket;
        $readers[$name] = $reader;
    }

    $sockets['work']->write('* 4 EX');
    $sockets['personal']->write("* 7 EXISTS\r\n");

    expect($readers['personal']->readUntil("\r\n", $timeout))->toBe('DONE');
    $sockets['personal']->write("* 8 EXISTS\r\nTAG2 OK Done\r\n");

    expect($watchers['personal']->await($timeout))->toBe([7, 8]);
    expect($watchers['work']->isComplete())->toBeFalse();

    $sockets['work']->write("ISTS\r\n");
    expect($readers['work']->readUntil("\r\n", $timeout))->toBe('DONE');
    $sockets['work']->write("TAG2 OK Done\r\n");

    expect($watchers['work']->await($timeout))->toBe([4, null]);
});

test('a quiet IDLE session can finish and restore the previous read timeout', function () {
    $server = listen('127.0.0.1:0');
    $timeout = new TimeoutCancellation(5);

    $peer = async(function () use ($server, $timeout) {
        $socket = $server->accept($timeout);
        $reader = new BufferedReader($socket);
        $socket->write("* PREAUTH [CAPABILITY IMAP4rev1 IDLE] Ready\r\n");

        expect($reader->readUntil("\r\n", $timeout))->toBe('TAG1 IDLE');
        $socket->write("+ idling\r\n");

        expect($reader->readUntil("\r\n", $timeout))->toBe('DONE');
        $socket->write("TAG1 OK Done\r\n");

        expect($reader->readUntil("\r\n", $timeout))->toBe('TAG2 NOOP');
        $socket->write("TAG2 OK NOOP completed\r\n");
    });

    $stream = new AmpStream;
    $connection = new ImapConnection($stream);

    try {
        $connection->connect('127.0.0.1', $server->getAddress()->getPort(), ['timeout' => 5]);
        $idle = $connection->idle();

        expect(fn () => $idle->responses(timeout: 1)->current())->toThrow(ImapConnectionTimedOutException::class);
        expect($idle->active())->toBeTrue();
        expect($idle->finish(timeout: 2))->toBeEmpty();
        expect($stream->timeout())->toBe(5);
        expect($connection->noop()->successful())->toBeTrue();

        $peer->await($timeout);
    } finally {
        $connection->disconnect();
    }
});

test('IDLE disconnects if a FETCH response times out after its literal', function () {
    $server = listen('127.0.0.1:0');
    $timeout = new TimeoutCancellation(5);

    $peer = async(function () use ($server, $timeout) {
        $socket = $server->accept($timeout);
        $reader = new BufferedReader($socket);
        $socket->write("* PREAUTH [CAPABILITY IMAP4rev1 IDLE] Ready\r\n");

        expect($reader->readUntil("\r\n", $timeout))->toBe('TAG1 IDLE');
        $socket->write("+ idling\r\n* 1 FETCH (BODY[] {3}\r\nabc");

        return $socket;
    });

    $connection = new ImapConnection(new AmpStream);
    $connection->connect('127.0.0.1', $server->getAddress()->getPort());
    $idle = $connection->idle();
    $socket = $peer->await($timeout);

    try {
        expect(fn () => $idle->responses(timeout: 1)->current())->toThrow(ImapConnectionClosedException::class);
        expect($idle->active())->toBeFalse();
        expect($connection->connected())->toBeFalse();
        expect($socket->read($timeout))->toBeNull();
    } finally {
        $connection->disconnect();
    }
});

test('line and literal reads share the same buffer', function () {
    $server = listen('127.0.0.1:0');
    $stream = new AmpStream;
    $stream->open('tcp', '127.0.0.1', $server->getAddress()->getPort(), 5);

    $socket = $server->accept(new TimeoutCancellation(5));
    $socket->write("* 1 FETCH (BODY[] {6}\r\nab\r\ncd)\r\nTAG1 OK Done\r\n");

    expect($stream->fgets())->toBe("* 1 FETCH (BODY[] {6}\r\n");
    expect($stream->read(6))->toBe("ab\r\ncd");
    expect($stream->fgets())->toBe(")\r\n");
    expect($stream->fgets())->toBe("TAG1 OK Done\r\n");

    $stream->close();

    expect($stream->opened())->toBeFalse();
    expect($stream->meta())->toBeEmpty();
});

test('a literal can take longer than the timeout while data keeps arriving', function () {
    $server = listen('127.0.0.1:0');
    $stream = new AmpStream;
    $stream->open('tcp', '127.0.0.1', $server->getAddress()->getPort(), 1);

    $socket = $server->accept(new TimeoutCancellation(5));
    $socket->write("* 1 FETCH (BODY[] {6}\r\nab");

    $sender = async(function () use ($socket) {
        delay(0.6);
        $socket->write("\r\n");
        delay(0.6);
        $socket->write("cd)\r\n");
    });

    try {
        expect($stream->fgets())->toBe("* 1 FETCH (BODY[] {6}\r\n");
        expect($stream->read(6))->toBe("ab\r\ncd");
        expect($stream->fgets())->toBe(")\r\n");
        $sender->await();
    } finally {
        $stream->close();
    }
});

test('a truncated literal closes the stream', function () {
    $server = listen('127.0.0.1:0');
    $stream = new AmpStream;
    $stream->open('tcp', '127.0.0.1', $server->getAddress()->getPort(), 5);

    $socket = $server->accept(new TimeoutCancellation(5));
    $socket->write('ab');
    $socket->close();

    expect(fn () => $stream->read(3))->toThrow(ImapConnectionClosedException::class);
    expect($stream->opened())->toBeFalse();
});

test('a stalled write closes the stream when the timeout expires', function () {
    $server = listen('127.0.0.1:0');
    $stream = new AmpStream;
    $stream->open('tcp', '127.0.0.1', $server->getAddress()->getPort(), 1);

    // Keep the peer connected without draining its receive buffer.
    $socket = $server->accept(new TimeoutCancellation(5));
    $write = async(fn () => $stream->fwrite(str_repeat('x', 8 * 1024 * 1024)));

    try {
        expect($write->await(new TimeoutCancellation(4)))->toBeFalse();
        expect($stream->opened())->toBeFalse();
    } finally {
        $stream->close();
        $socket->close();
    }
});

test('a completed write does not close the socket when its deadline passes', function () {
    $server = listen('127.0.0.1:0');
    $stream = new AmpStream;
    $stream->open('tcp', '127.0.0.1', $server->getAddress()->getPort(), 1);

    $socket = $server->accept(new TimeoutCancellation(5));
    expect($stream->fwrite("DONE\r\n"))->toBe(6);

    delay(1.1);

    expect($stream->opened())->toBeTrue();
    expect($socket->read(new TimeoutCancellation(5)))->toBe("DONE\r\n");
    $stream->close();
});

test('the connection timeout includes DNS resolution', function () {
    $server = listen('127.0.0.1:0');
    $resolver = dnsResolver();

    dnsResolver(new class implements DnsResolver
    {
        public function resolve(string $name, ?int $typeRestriction = null, ?Cancellation $cancellation = null): array
        {
            delay(1.5, cancellation: $cancellation);

            return [new DnsRecord('127.0.0.1', DnsRecord::A)];
        }

        public function query(string $name, int $type, ?Cancellation $cancellation = null): array
        {
            throw new LogicException('Unexpected DNS query.');
        }
    });

    $stream = new AmpStream;

    try {
        expect(fn () => $stream->open('tcp', 'imap.example.test', $server->getAddress()->getPort(), 1))
            ->toThrow(ImapConnectionFailedException::class);

        expect($stream->opened())->toBeFalse();
    } finally {
        dnsResolver($resolver);
        $stream->close();
    }
});

test('a refused connection reports an IMAP connection failure', function () {
    $server = listen('127.0.0.1:0');
    $port = $server->getAddress()->getPort();
    $server->close();

    $connection = new ImapConnection(new AmpStream);

    expect(fn () => $connection->connect('127.0.0.1', $port, ['timeout' => 1]))
        ->toThrow(ImapConnectionFailedException::class);

    expect($connection->connected())->toBeFalse();
});

test('unsupported connection options are rejected before connecting', function (array $options, string $message) {
    $connection = new ImapConnection(new AmpStream);

    expect(fn () => $connection->connect('127.0.0.1', 0, $options))
        ->toThrow(InvalidArgumentException::class, $message);

    expect($connection->connected())->toBeFalse();
})->with([
    'proxy' => [
        ['encryption' => 'starttls', 'proxy' => ['socket' => 'tcp://127.0.0.1:8080']],
        'AmpStream does not support proxy connections.',
    ],
    'disabled verification' => [
        ['encryption' => 'tls', 'validate_cert' => false],
        'AmpStream requires certificate and hostname verification.',
    ],
    'unsupported TLS option' => [
        ['encryption' => 'tls', 'tls' => ['local_cert' => 'client.pem']],
        'Unsupported AmpStream TLS options: local_cert',
    ],
]);

test('the connection can log in over TLS and STARTTLS', function (string $encryption) {
    $options = ['private_key_bits' => 2048, 'digest_alg' => 'sha256'];
    $key = openssl_pkey_new($options);
    $request = openssl_csr_new(['commonName' => 'localhost'], $key, $options);
    $certificate = openssl_csr_sign($request, null, $key, 1, $options);

    $certFile = tempnam(sys_get_temp_dir(), 'imap-cert');
    $keyFile = tempnam(sys_get_temp_dir(), 'imap-key');

    openssl_x509_export_to_file($certificate, $certFile);
    openssl_pkey_export_to_file($key, $keyFile);

    $tls = (new ServerTlsContext)->withDefaultCertificate(new Certificate($certFile, $keyFile));
    $server = listen('127.0.0.1:0', (new BindContext)->withTlsContext($tls));
    $timeout = new TimeoutCancellation(5);

    $peer = async(function () use ($server, $timeout, $encryption) {
        $socket = $server->accept($timeout);
        $reader = new BufferedReader($socket);

        if ($encryption === 'starttls') {
            $socket->write("* OK [CAPABILITY IMAP4rev1 STARTTLS] Ready\r\n");
            expect($reader->readUntil("\r\n", $timeout))->toBe('TAG1 STARTTLS');
            $socket->write("TAG1 OK Begin TLS\r\n");
        }

        $socket->setupTls($timeout);

        if ($encryption === 'starttls') {
            expect($reader->readUntil("\r\n", $timeout))->toBe('TAG2 CAPABILITY');
            $socket->write("* CAPABILITY IMAP4rev1\r\nTAG2 OK Done\r\n");
        } else {
            $socket->write("* OK [CAPABILITY IMAP4rev1] Ready\r\n");
        }

        $tag = $encryption === 'starttls' ? 'TAG3' : 'TAG1';
        expect($reader->readUntil("\r\n", $timeout))->toBe($tag.' LOGIN "user" "password"');
        $socket->write("$tag OK Logged in\r\n");
    });

    $connection = new ImapConnection(new AmpStream);

    try {
        $connection->connect('127.0.0.1', $server->getAddress()->getPort(), [
            'encryption' => $encryption,
            'timeout' => 5,
            'tls' => ['peer_name' => 'localhost', 'cafile' => $certFile],
        ]);

        expect($connection->login('user', 'password')->successful())->toBeTrue();
        $peer->await($timeout);
    } finally {
        $connection->disconnect();
        unlink($certFile);
        unlink($keyFile);
    }
})->with(['tls', 'ssl', 'starttls']);

test('a failed TLS handshake closes the connection', function () {
    $server = listen('127.0.0.1:0');
    $timeout = new TimeoutCancellation(5);
    $peer = async(function () use ($server, $timeout) {
        $socket = $server->accept($timeout);
        $socket->write("* OK Plaintext greeting\r\n");
        $socket->close();
    });

    $connection = new ImapConnection(new AmpStream);

    expect(fn () => $connection->connect('127.0.0.1', $server->getAddress()->getPort(), [
        'encryption' => 'tls',
        'timeout' => 5,
    ]))->toThrow(ImapConnectionFailedException::class);

    expect($connection->connected())->toBeFalse();
    $peer->await($timeout);
});
