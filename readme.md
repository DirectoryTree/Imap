<h1 align="center">IMAP</h1>

<p align="center">Manage IMAP mailboxes, search by UID and fetch raw messages in native PHP.</p>

<p align="center">
    <a href="https://github.com/DirectoryTree/Imap/actions/workflows/run-tests.yml"><img src="https://img.shields.io/github/actions/workflow/status/DirectoryTree/Imap/run-tests.yml?branch=master&amp;style=flat-square" alt="Tests"></a>
    <a href="https://packagist.org/packages/directorytree/imap"><img src="https://img.shields.io/packagist/dt/directorytree/imap.svg?style=flat-square" alt="Total Downloads"></a>
    <a href="https://packagist.org/packages/directorytree/imap"><img src="https://img.shields.io/packagist/v/directorytree/imap.svg?style=flat-square" alt="Latest Version"></a>
    <a href="https://github.com/DirectoryTree/Imap/blob/master/license.md"><img src="https://img.shields.io/github/license/DirectoryTree/Imap?style=flat-square" alt="License"></a>
</p>

<p align="center">
    <a href="https://packagist.org/packages/directorytree/imap">Packagist</a>
    <span> · </span>
    <a href="https://github.com/DirectoryTree/Imap/blob/master/src/Connection/ConnectionInterface.php">Connection API</a>
    <span> · </span>
    <a href="https://github.com/DirectoryTree/ImapEngine" title="Fluent queries, MIME parsing and attachments">ImapEngine</a>
</p>

## Installation

IMAP requires 64-bit PHP 8.2 or later with the `ctype` and `mbstring` extensions.

```bash
composer require directorytree/imap
```

## Basic usage

Let's fetch the headers of up to ten unread messages from your inbox without marking them as read.

Set the `IMAP_HOST`, `IMAP_USERNAME` and `IMAP_PASSWORD` environment variables for your account.
This example connects over TLS on port 993 and uses password authentication.

```php
use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Streams\ImapStream;

$connection = new ImapConnection(new ImapStream);

$greeting = $connection->connect(getenv('IMAP_HOST'), options: ['encryption' => 'tls']);

try {
    if ($greeting->isOk()) {
        $connection->login(getenv('IMAP_USERNAME'), getenv('IMAP_PASSWORD'));
    }

    $connection->select('INBOX');

    $uids = $connection->search(['UNSEEN'])->identifiers()->take(10)->all();

    if ($uids) {
        $result = $connection->fetch($uids, 'BODY.PEEK[HEADER]');

        foreach ($result->messages() as $message) {
            echo $message->head(), PHP_EOL;
        }
    }
} finally {
    $connection->logout();
}
```

Both `search()` and `fetch()` use message UIDs by default. The `PEEK` in `BODY.PEEK[HEADER]`
tells the server to leave the message's read status unchanged.

For fluent queries, MIME parsing and attachment handling, see [ImapEngine](https://imapengine.com).

## Search return options

You can count unread messages and save the matches on the server without downloading every UID.
Use `$` to fetch those messages on the same connection while the mailbox is still selected.

```php
$result = $connection->search(['UNSEEN'], return: ['COUNT', 'SAVE']);

if ($result->count() > 0) {
    $messages = $connection->fetch('$', 'FLAGS')->messages();
}
```

Use `MIN`, `MAX` and `COUNT` to request the values returned by `min()`, `max()` and `count()`.
Each returns `null` when the server omits that value. A count of zero means no messages matched.
Include `ALL` to read the matches through `identifiers()`. With `SAVE` alone, `response()` returns
`null` and `identifiers()` is empty.

IMAP4rev2 includes these options. IMAP4rev1 servers need `ESEARCH` for result values
and `SEARCHRES` for `SAVE`.
