<?php

namespace Tests;

use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Streams\ImapStream;
use PHPUnit\Framework\TestCase;

class IntegrationTestCase extends TestCase
{
    /** @var list<ImapConnection> */
    protected array $connections = [];

    /** @var list<string> */
    protected array $mailboxes = [];

    protected ?ImapConnection $mailboxConnection = null;

    /**
     * Open a fresh authenticated session for the current test.
     */
    public function createConnection(): ImapConnection
    {
        $host = getenv('MAILBOX_HOST');

        $connection = new ImapConnection(new ImapStream);
        $this->connections[] = $connection;

        $connection->connect($host, (int) getenv('MAILBOX_PORT'), [
            'encryption' => getenv('MAILBOX_ENCRYPTION'),
            'validate_cert' => ! in_array($host, ['localhost', '127.0.0.1'], true),
            'timeout' => 5,
        ]);

        $connection->login(getenv('MAILBOX_USERNAME'), getenv('MAILBOX_PASSWORD'));

        return $connection;
    }

    /**
     * Use a separate session so tests can log out without interrupting cleanup.
     */
    public function createMailbox(string $prefix): string
    {
        $this->mailboxConnection ??= $this->createConnection();

        $name = uniqid($prefix.'-');

        $this->mailboxConnection->create($name);

        $this->mailboxes[] = $name;

        return $name;
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->mailboxes as $mailbox) {
                $this->mailboxConnection->delete($mailbox);
            }
        } finally {
            foreach ($this->connections as $connection) {
                $connection->disconnect();
            }

            parent::tearDown();
        }
    }
}
