<?php

use DirectoryTree\Imap\Connection\ImapConnection;
use Tests\IntegrationTestCase;

uses(IntegrationTestCase::class)->in('Integration');

function connection(): ImapConnection
{
    return test()->createConnection();
}

function mailbox(string $prefix = 'Test'): string
{
    return test()->createMailbox($prefix);
}
