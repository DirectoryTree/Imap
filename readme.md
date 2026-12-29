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

## Index

- [Introduction](#introduction)
- [Installation](#installation)
- [Retrieving Unread Messages](#retrieving-unread-messages)
- [Connecting and Authenticating](#connecting-and-authenticating)
    - [Sharing a Connection Between Fibers](#sharing-a-connection-between-fibers)
- [Working with Mailboxes](#working-with-mailboxes)
- [Searching and Sorting Messages](#searching-and-sorting-messages)
- [Fetching and Managing Messages](#fetching-and-managing-messages)
- [Monitoring a Mailbox](#monitoring-a-mailbox)
    - [Monitoring Multiple Inboxes](#monitoring-multiple-inboxes)
- [Synchronizing Changes](#synchronizing-changes)
- [Sending Custom Commands](#sending-custom-commands)
- [Testing and Debugging](#testing-and-debugging)

## Introduction

With `directorytree/imap`, you can search a mailbox, download individual parts
of a message, and listen for new mail using PHP's native streams. You don't
need to install the PHP IMAP extension.

If you'd prefer to work with a query builder, read a message's HTML, or download
its attachments, take a look at [ImapEngine](https://imapengine.com).

## Installation

You'll need a 64-bit installation of PHP 8.2 or later with the `ctype` and `mbstring`
extensions. You can install the package via Composer.

```bash
composer require "directorytree/imap:^2.0"
```

If you're working from a checkout, run `composer install` in the repository root.

To [monitor multiple inboxes](#monitoring-multiple-inboxes) in one PHP process,
you can also install `amphp/socket`. It's optional when using `ImapStream`.

## Retrieving Unread Messages

Let's print the subject of up to ten unread messages in your inbox. We'll open
the inbox in read-only mode so you can run the script without marking any mail as read.

Save the following as `unread.php` alongside your `composer.json` file.

```php
<?php

use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Streams\ImapStream;

require __DIR__.'/vendor/autoload.php';

$connection = new ImapConnection(new ImapStream);

$greeting = $connection->connect(getenv('IMAP_HOST'), options: ['encryption' => 'tls']);

try {
    if ($greeting->isOk()) {
        $connection->login(getenv('IMAP_USERNAME'), getenv('IMAP_PASSWORD'));
    }

    $connection->examine('INBOX');

    $uids = $connection->search(['UNSEEN'])->identifiers()->take(10)->all();

    if (! $uids) {
        echo "No unread messages.\n";

        return;
    }

    $messages = $connection->fetch($uids, 'ENVELOPE')->messages();

    foreach ($messages as $message) {
        $subject = $message->get('ENVELOPE')[1] ?? '(no subject)';

        printf("#%d %s\n", $message->uid(), $subject);
    }
} finally {
    $connection->logout();
}
```

This example uses password authentication over TLS on port 993. If your provider
requires an access token, see [Authenticating with OAuth 2.0](#authenticating-with-oauth-20).

Set the three environment variables in your shell and run `php unread.php`.
For example, in Bash or Zsh, enter your password when `read` waits for input.

```bash
export IMAP_HOST=imap.example.com
export IMAP_USERNAME=alex@example.com
read -rs IMAP_PASSWORD
export IMAP_PASSWORD
php unread.php
```

If you have unread mail, you'll see output like this.

```text
#42 Your order has shipped
#57 Meeting notes
```

The numbers are the unique identifiers (UIDs) of the matching messages.
`search()` finds the UIDs, then `fetch()` retrieves just the envelope for each
message. The subject is the second item in the envelope, at index `1`. The
message bodies and attachments stay on the server.

[Back to index](#index)

## Connecting and Authenticating

An `ImapConnection` represents a single session with your mail server. You can
use the same connection to open several mailboxes, one at a time.

### Connecting with a Username and Password

Pass an `ImapStream` to the connection and call `connect()` with your provider's
IMAP hostname. For example, let's connect and print the total number of messages
in the inbox.

```php
use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Streams\ImapStream;

$connection = new ImapConnection(new ImapStream);

$greeting = $connection->connect('imap.example.com', options: [
    'encryption' => 'tls',
    'timeout' => 15,
]);

try {
    if ($greeting->isOk()) {
        $connection->login(getenv('IMAP_USERNAME'), getenv('IMAP_PASSWORD'));
    }

    $inbox = $connection->examine('INBOX');

    echo $inbox->exists(), PHP_EOL;
} finally {
    $connection->logout();
}
```

Most servers greet you with `OK`, which means you can now log in. A server
that has already authenticated you sends `PREAUTH`. In that case, you can
open the inbox immediately. Calling `login()` again would throw a `LogicException`.

In the examples that follow, `$connection` refers to an authenticated connection.
To try a mailbox example, replace the `examine()` and `echo` lines above.
Put any `use` statements at the top of your PHP file.

### Configuring TLS

Use `tls` to connect over TLS on port 993. If your provider specifies STARTTLS,
use `starttls` to open a connection on port 143 and upgrade it before logging in.

```php
$greeting = $connection->connect('imap.example.com', options: [
    'encryption' => 'starttls',
]);
```

You can override the port with the second argument to `connect()`. The `timeout`
option controls how many seconds to wait when connecting or reading a reply
and defaults to 30. Certificate verification is on by default. To trust your
organization's certificate authority, pass its certificate file in `tls`.

```php
$greeting = $connection->connect('imap.example.com', 9993, [
    'encryption' => 'tls',
    'tls' => ['cafile' => '/etc/ssl/mail-ca.pem'],
]);
```

Omitting `encryption` opens a plain TCP connection. Both `login()` and the
built-in authenticators below require TLS. If the server advertises
`LOGINDISABLED`, `login()` throws an `ImapCapabilityException` before sending
your credentials.

### Authenticating with OAuth 2.0

If your provider supports `XOAUTH2`, set `IMAP_ACCESS_TOKEN` to an access token
that grants IMAP access. Add the two imports at the top of your file and
replace the `login()` call in [the password example](#connecting-with-a-username-and-password)
or in [unread.php](#retrieving-unread-messages).

```php
use DirectoryTree\Imap\Authentication;
use DirectoryTree\Imap\Authentication\XOAuth2;

$auth = new Authentication($connection, new XOAuth2(
    getenv('IMAP_USERNAME'),
    getenv('IMAP_ACCESS_TOKEN'),
));

$auth->authenticate();
```

Pass the access token as issued. `XOAuth2` adds the `Bearer` prefix and
`Authentication` handles the exchange with the server. Your application is
responsible for refreshing expired tokens.

### Using Other Authentication Methods

Some servers accept a username and password through `AUTH=PLAIN` even when
they disable `LOGIN`. You can use the `Plain` authenticator for these accounts.

```php
use DirectoryTree\Imap\Authentication;
use DirectoryTree\Imap\Authentication\Plain;

$connection->capabilities()->require('AUTH=PLAIN');

$auth = new Authentication($connection, new Plain(
    getenv('IMAP_USERNAME'),
    getenv('IMAP_PASSWORD'),
));

$auth->authenticate();
```

For servers that identify you by a TLS client certificate, pass `local_cert`
and, if needed, `local_pk` in the `tls` options. Then use
`DirectoryTree\Imap\Authentication\External` in place of `Plain`.

By default, `Authentication` waits for the server's challenge. Calling
`$auth->authenticate(initial: true)` sends the first response with the
`AUTHENTICATE` command when the server has advertised `SASL-IR` or the session
is using IMAP4rev2. If support is unknown or unavailable, the client waits
for the challenge without issuing a separate `CAPABILITY` command.

For a custom SASL mechanism, extend `DirectoryTree\Imap\Authenticator` and
return its name from `mechanism()`. Override `initial()` to supply an initial
response or `respond()` to answer a decoded challenge. By default, the
authenticator waits for a challenge and cancels the exchange if it receives one.
You can also implement `DirectoryTree\Imap\AuthenticatorInterface` directly.

### Checking Server Capabilities

IMAP servers support different extensions. For example, before offering to
move a message, you can check whether the server supports `MOVE`.

```php
$capabilities = $connection->capabilities();

$canMove = $capabilities->isSupported('MOVE');
```

Use `isSupported()` when deciding whether you can use a feature. A server
running IMAP4rev2 supports `MOVE` even if it doesn't list it separately.
If your application requires the feature, `require('MOVE')` throws an
`ImapCapabilityException` when it's unavailable.

| Method | What it tells you |
| --- | --- |
| `advertised()` | The names the server supplied |
| `isAdvertised('AUTH=PLAIN')` | Whether the server listed that exact mechanism |
| `enabled()` | The extensions the server has enabled for this session |
| `isEnabled('QRESYNC')` | Whether the server confirmed that extension |
| `usesImap4Rev2()` | Whether this session is using IMAP4rev2 |
| `usesUtf8()` | Whether you can use UTF-8 in this session |

Names are case-insensitive. `capabilities()` returns a snapshot and requests
the list if it's unknown. STARTTLS clears the advertised list. After login,
the connection uses the new list from the authentication reply, if present.
Call `capability()` to force a refresh and retrieve the server's raw reply.

#### Enabling Extensions

Some extensions require you to opt in. For example, to [synchronize mailbox
changes](#synchronizing-changes) with `QRESYNC`, enable it after authentication and
before opening your first mailbox.

```php
$connection->capabilities()->require('QRESYNC');

$connection->enable('QRESYNC');

$connection->capabilities()->require('QRESYNC', enabled: true);
```

The first `require()` checks whether the server supports `QRESYNC`. After
`enable()`, pass `enabled: true` on a fresh snapshot to require confirmation
on this connection. If the server didn't enable it, `require()` throws an
`ImapCapabilityException`. Use `isEnabled('QRESYNC')` if you have a fallback.

Once the server answers `select()` or `examine()` with `OK` or `NO`, you'll
need a new connection to enable additional extensions.

If an IMAP4rev1 server advertises [`UTF8=ONLY`](https://www.rfc-editor.org/rfc/rfc9755.html#section-7),
call `$connection->enable('UTF8=ACCEPT')` before opening a mailbox.
`isSupported('UTF8=ACCEPT')` returns `true` even though the server omits
that name from its capability list. `usesUtf8()` returns `true` once the
server confirms `* ENABLED UTF8=ACCEPT`.

### Sharing a Connection Between Fibers

A connection can only have one mailbox open at a time. If one fiber opens
`INBOX` and another opens `Archive` before the first searches, both searches
could run against `Archive`.

To share a connection, install the optional AMP packages.

```bash
composer require "amphp/socket:^2.4" "amphp/sync:^2.3"
```

Use `new ImapConnection(new AmpStream)` when [connecting](#connecting-with-a-username-and-password).
Once authenticated, wrap the connection **once** and pass the same
`SharedConnection` to each fiber.

```php
use DirectoryTree\Imap\Connection\ConnectionInterface;
use DirectoryTree\Imap\Connection\SharedConnection;
use DirectoryTree\Imap\Connection\Streams\AmpStream;

use function Amp\async;
use function Amp\Future\await;

$shared = new SharedConnection($connection);

$unread = function (string $folder) use ($shared) {
    return $shared->run(function (ConnectionInterface $imap) use ($folder) {
        $imap->examine($folder);

        return $imap->search(['UNSEEN'])->identifiers()->all();
    });
};

[$inbox, $archive] = await([
    async($unread, 'INBOX'),
    async($unread, 'Archive'),
]);
```

While one callback runs, other fibers calling `run()` wait until it returns
or throws. Keep every step that depends on the selected mailbox inside the
callback. Calling the underlying connection directly bypasses the lock.

Finish IDLE and consume any generators inside the callback too. A queued
command won't interrupt IDLE. To [monitor multiple inboxes](#monitoring-multiple-inboxes)
at the same time, give each watcher its own connection.

### Disconnecting

`logout()` tells the server you're finished and closes the stream. To close
the stream immediately, use `disconnect()`. `connected()` tells you whether
the stream is open. It doesn't send a command to check if the server is responding.

[Back to index](#index)

## Working with Mailboxes

In IMAP, a mailbox is a folder such as `INBOX`, `Sent`, or `Archive`. Once you've
[authenticated](#connecting-and-authenticating), you can list folders and check their message
counts without opening them.

### Listing Mailboxes

The `list()` method returns a collection of server responses. Each `LIST`
response contains the mailbox attributes, the separator used for nested
mailboxes, and the full name you can pass to `select()` or `examine()`.

```php
$mailboxes = $connection->list()->untagged('LIST');

foreach ($mailboxes as $mailbox) {
    [$attributes, $delimiter, $name] = $mailbox->data();

    echo $name->value, PHP_EOL;
}
```

For example, given the following reply, `$attributes->values()` returns
`['\HasNoChildren']`, `$delimiter->value` is `/`, and `$name->value` is
`Receipts/Travel`.

```text
* LIST (\HasNoChildren) "/" "Receipts/Travel"
```

A mailbox with the `\Noselect` attribute can appear in the hierarchy even
though you can't open it. The separator varies between servers, so use the
name returned by `list()` when opening a nested mailbox.

#### Filtering by Name

The default pattern, `*`, matches across all levels. Use `%` to match a single
level. On a server that uses `/` as its separator, you can list just the
immediate children of `Receipts`.

```php
$folders = $connection->list(pattern: 'Receipts/%')->untagged('LIST');
```

### Encoding Mailbox Names

Pass mailbox names in the encoding your current session uses. For example,
to create a mailbox named `Réunion & Fils`, check `usesUtf8()` before sending
the name to the server.

```php
use DirectoryTree\Imap\Support\Str;

$displayName = 'Réunion & Fils';
$utf8 = $connection->capabilities()->usesUtf8();
$mailbox = $utf8 ? $displayName : Str::toImapUtf7($displayName);

$connection->create($mailbox);
```

With modified UTF-7, the name becomes `R&AOk-union &- Fils`. Even a literal
ampersand needs encoding as `&-`.

On the same connection, you can pass the name returned by `list()` directly
to `select()`. Only decode it for display.

```php
$response = $connection->list(pattern: $mailbox)->untagged('LIST')->firstOrFail();
[$attributes, $delimiter, $name] = $response->data();

$connection->select($name->value);

echo $utf8 ? $name->value : Str::fromImapUtf7($name->value);
```

### Counting Unread Messages

If you're displaying an unread count beside a folder, you can request that
count directly. There's no need to download the message identifiers.

```php
$status = $connection->status('INBOX', ['MESSAGES', 'UNSEEN']);

[$mailbox, $items] = $status->data();

$counts = $items->toKeyValuePairs();

$total = (int) $counts['messages'];
$unread = (int) $counts['unseen'];
```

For a reply of `* STATUS INBOX (MESSAGES 25 UNSEEN 3)`, `$total` is `25` and
`$unread` is `3`. `toKeyValuePairs()` lowercases the keys and leaves the values
as strings. If you omit the second argument, `status()` also requests
`UIDNEXT` and `UIDVALIDITY`.

The server can also send `STATUS` updates for other mailboxes. [Listeners](#listening-for-responses)
receive every reply in order. `status()` returns the first matching reply and
ignores case only for `INBOX`. If the command succeeds without a matching reply,
`status()` throws an `ImapResponseException`.

### Opening a Mailbox

Use `examine()` when you only need to read messages. Use `select()` when you
plan to change flags, move messages, or delete them. Both methods default to
`INBOX` and return a `SelectionResult`.

```php
$inbox = $connection->select('INBOX');

$total = $inbox->exists();
$uidValidity = $inbox->uidValidity();
$nextUid = $inbox->uidNext();
$flags = $inbox->permanentFlags();
```

`exists()` is the total message count. `uidNext()` is the predicted next UID.
UIDs can have gaps, so subtracting one from `uidNext()` won't reliably give
you the newest message.

If you store [UIDs](https://www.rfc-editor.org/rfc/rfc9051.html#section-2.3.1.1)
between sessions, save `uidValidity()` alongside the account and mailbox
name. If that value changes, discard the old UID mapping and
[search the mailbox again](#searching-and-sorting-messages). The same UID may now identify a
different message.

#### Switching Mailboxes

Opening another mailbox switches the target of subsequent message commands.
For example, this search runs in `Archive`.

```php
$connection->examine('Archive');

$uids = $connection->search(['FLAGGED'])->identifiers();
```

If several parts of your application share a connection, use `isSelected()`
to check whether a previous `select()` or `examine()` result is still current.
The check runs locally. Opening the same mailbox again also replaces the
previous selection.

```php
$inbox = $connection->select('INBOX');

$connection->examine('Archive');

if (! $connection->isSelected($inbox)) {
    $inbox = $connection->select('INBOX');
}
```

If the server rejects the switch with `NO`, it has already closed the
previous mailbox. Open a mailbox again before searching. A `BAD` reply
leaves the previous selection in place.

To close the mailbox and stay logged in, call `unselect()`. This requires
IMAP4rev2 or the `UNSELECT` extension.

> [!WARNING]
> Calling `close()` on a writable mailbox permanently removes **all** messages
> marked `\Deleted`, including those marked by other clients. Use `unselect()`
> to leave the mailbox without removing messages.

### Creating and Renaming Mailboxes

You can create a mailbox and subscribe to it so it appears in mail clients
that show subscribed folders.

```php
$connection->create('Receipts');
$connection->subscribe('Receipts');
```

To change its name, pass the current name followed by the new one. Subscriptions
refer to mailbox names, so update the subscription as well.

```php
$connection->unsubscribe('Receipts');
$connection->rename('Receipts', 'Invoices');
$connection->subscribe('Invoices');
```

`unsubscribe()` only removes the subscription. Calling `delete('Invoices')`
removes the mailbox and its messages.

[Back to index](#index)

## Searching and Sorting Messages

To find messages, [open a mailbox](#opening-a-mailbox) and pass an
array of IMAP search criteria to `search()`. For example, to find unread
messages that haven't been marked for deletion, use `UNSEEN` and `UNDELETED`.

```php
$connection->examine('INBOX');

$result = $connection->search(['UNSEEN', 'UNDELETED']);

$uids = $result->identifiers()->all(); // [42, 57, 83]
```

`search()` returns a `SearchResult`. By default, `identifiers()` gives you the
UIDs of the matching messages in the order the server returned them. You can
iterate over them directly or call `all()` to get an array of integers.

When the server groups identifiers into ranges, each range expands from
lowest to highest. For example, `19,8:7,4` becomes `[19, 7, 8, 4]`.

### Searching by Sender, Subject, or Date

Let's find unread invoices from a particular sender received during March.
Each search key goes before its value. The server matches all of the criteria
you supply.

```php
use DirectoryTree\Imap\Connection\CommandArgumentFormatter;

$sender = 'billing@example.com';
$subject = 'Your invoice';

$result = $connection->search([
    'UNSEEN',
    'FROM', CommandArgumentFormatter::literal($sender),
    'SUBJECT', CommandArgumentFormatter::literal($subject),
    'SINCE', '1-Mar-2026',
    'BEFORE', '1-Apr-2026',
]);

$uids = $result->identifiers();
```

The client sends the criteria as IMAP syntax. Use `CommandArgumentFormatter::literal()`
for text supplied by your application. It quotes and escapes the value or sends
it as a byte-counted literal when needed.

`SINCE` includes March 1 and `BEFORE` excludes April 1. Both use the
message's internal date on the server. To search the sender's `Date` header
instead, use `SENTSINCE` and `SENTBEFORE`.

#### Matching Either of Two Criteria

Place `OR` before the two criteria you want to match. This example finds
unread messages that are either flagged or from Alex.

```php
use DirectoryTree\Imap\Connection\CommandArgumentFormatter;

$result = $connection->search([
    'UNSEEN',
    'OR', 'FLAGGED', 'FROM', CommandArgumentFormatter::literal('alex@example.com'),
]);
```

#### Searching with UTF-8

Once the server confirms [`UTF8=ACCEPT`](https://www.rfc-editor.org/rfc/rfc9755.html#section-3),
omit the `charset` argument from `search()`. Passing a charset, even `UTF-8`,
throws an `InvalidArgumentException` before the client sends `SEARCH` or
`UID SEARCH`. If you supply raw IMAP criteria, omit the `CHARSET` clause
yourself. The client passes those criteria through as supplied.

[IMAP4rev2](https://www.rfc-editor.org/rfc/rfc9051.html#section-6.4.4) uses UTF-8
by default and allows an explicit charset unless you've also enabled `UTF8=ACCEPT`.
You can omit the charset in both cases.

```php
use DirectoryTree\Imap\Connection\CommandArgumentFormatter;

$result = $connection->search(
    ['SUBJECT', CommandArgumentFormatter::literal('Café')],
    charset: $connection->capabilities()->usesUtf8() ? null : 'UTF-8',
);
```

### Fetching the Matches

Suppose you only need the first 25 headers. Call `take()` before expanding
the identifiers into an array, then pass the array to `fetch()`.

```php
$uids = $connection->search(['UNSEEN'])->identifiers()->take(25)->all();

if ($uids) {
    $messages = $connection->fetch($uids, 'BODY.PEEK[HEADER]')->messages();

    foreach ($messages as $message) {
        echo $message->head(), PHP_EOL;
    }
}
```

`take()` limits what you fetch. It doesn't change the search sent to the server.
When nothing matches, `all()` returns an empty array.
Skip the fetch in that case, since IMAP requires at least one identifier.

### Handling Partial Results

Some servers limit how many messages they process in a single command.
For example, suppose you search UIDs 2000 through 5000 and the server
replies with `OK [MESSAGELIMIT 1000 3221]`.

```php
$result = $connection->search(['UID', '2000:5000', 'UNDELETED']);

$result->identifiers()->all(); // [4999, 4880]
$result->isPartial();          // true
$result->messageLimit();       // 1000
$result->lowestProcessedUid(); // 3221
```

The server examined 1000 messages, but only two matched. It worked from
the highest UID down to 3221, so the remaining range is `2000:3220`.
If the server only reports the limit, `lowestProcessedUid()` returns `null`.

You can also check for partial results after `fetch()`, `store()`, `move()`
and `expunge($uids)`. The client keeps the results and leaves retries to you.
If `copy()` exceeds the limit, the server copies nothing and the client
throws an [ImapCommandException](#handling-command-failures).

### Sorting Messages

When you need the most recent arrivals first, ask the server to sort the
matches before taking the first 25. This requires the
[SORT extension](https://www.rfc-editor.org/rfc/rfc5256.html#section-3).
`sort()` always sends a charset and defaults to `UTF-8`.

```php
use DirectoryTree\Imap\Enums\ImapSortDirection;
use DirectoryTree\Imap\Enums\ImapSortKey;
use DirectoryTree\Imap\ImapSort;
use DirectoryTree\Imap\ImapSortCriterion;

$connection->capabilities()->require('SORT');

$sort = new ImapSort(
    new ImapSortCriterion(ImapSortKey::Arrival, ImapSortDirection::Descending),
);

$uids = $connection->sort($sort, ['UNSEEN'])->identifiers()->take(25)->all();
```

`Arrival` sorts by the server's internal date. Use `ImapSortKey::Date` to sort
by the date the sender supplied. When you [fetch the messages](#fetching-and-managing-messages),
the server may return them in a different order. To display them in sorted
order, iterate over `$uids` and look each one up with `$messages->find($uid)`.

If the server advertises `ESORT`, you can request `MIN`, `MAX`, `COUNT` and
`ALL` using the same `return` argument as `search()`. This example returns
the number of unread messages and their UIDs in arrival order, newest first.

```php
$result = $connection->sort($sort, ['UNSEEN'], return: ['COUNT', 'ALL']);

$result->count(); // 4
$result->identifiers()->all(); // [19, 7, 8, 4]
```

If you only request `COUNT`, the server can omit the UIDs and
`identifiers()` returns an empty sequence.

### Grouping Messages into Conversations

Use `thread()` to ask the server to group matching messages by their reply
headers (`References`) or by subject (`OrderedSubject`). The server must
advertise the corresponding `THREAD=REFERENCES` or `THREAD=ORDEREDSUBJECT`
capability. The connection checks this for you.

```php
use DirectoryTree\Imap\Enums\ImapThreadAlgorithm;

$result = $connection->thread(ImapThreadAlgorithm::References, ['ALL']);

foreach ($result->threads() as $root) {
    $uid = $root->identifier;
    $replies = $root->children;
}
```

Each conversation starts with a `ThreadNode`. Its `children` are the direct
replies, each with its own children. If the server groups replies under a
missing parent, that node's `identifier` is `null`. If no messages match,
`threads()` returns an empty array.

Like `sort()`, `thread()` defaults to UTF-8 and UIDs. Pass
`identifier: ImapIdentifier::SequenceNumber` to request sequence numbers.

### Counting and Saving Results

On servers that support `ESEARCH`, you can request a count or the lowest
and highest matching UIDs without transferring every UID.

```php
$connection->capabilities()->require('ESEARCH');

$result = $connection->search(['UNSEEN'], return: ['COUNT', 'MIN', 'MAX']);

$count = $result->count();
$lowestUid = $result->min();
$highestUid = $result->max();
```

Each method returns `null` if the server omitted that value. A count of `0`
means nothing matched. Include `ALL` in `return` if you also need the identifiers.

If your server supports [SEARCHRES](https://www.rfc-editor.org/rfc/rfc5182.html#section-2.1),
you can save the matches on the server
and refer to them as `$` in a subsequent command. Both `ESEARCH` and `SEARCHRES`
are included in IMAP4rev2.

```php
$connection->capabilities()->require('SEARCHRES');

$result = $connection->search(['UNSEEN'], return: ['COUNT', 'SAVE']);

if ($result->count() > 0) {
    $messages = $connection->fetch('$', 'FLAGS')->messages();
}
```

Use `$` on the same connection while the same mailbox is selected. The next
saved search replaces it. If you request only `SAVE`, `response()` returns
`null` and `identifiers()` is empty.

[Back to index](#index)

## Fetching and Managing Messages

Once you've [found a message](#searching-and-sorting-messages), pass its UID and the attributes
you'd like to retrieve to `fetch()`. The examples below use UID `42` in
`INBOX`. Replace it with a UID from your own search.

### Fetching a Message

For a list of messages, you might only need their flags and sizes. You can
retrieve both without downloading any message content.

```php
$connection->examine('INBOX');

$result = $connection->fetch(42, ['FLAGS', 'RFC822.SIZE']);

$message = $result->messages()->find(42);

if ($message) {
    echo $message->size(), " bytes\n";

    print_r($message->flags());
}
```

`messages()` returns a collection of `FetchedMessageData` objects.
`find()` returns `null` when the collection doesn't contain that UID. This
can happen if another client removed the message between your search and fetch.

#### Fetching Multiple Messages

You can pass an array of UIDs or an inclusive range such as `'42:57'`. For
example, let's fetch the headers of three messages in a single command.

```php
$messages = $connection->fetch([42, 57, 83], 'BODY.PEEK[HEADER]')->messages();

foreach ($messages as $message) {
    echo $message->uid(), PHP_EOL;
    echo $message->head(), PHP_EOL;
}
```

#### Choosing What to Download

Use `BODY.PEEK` to read a section without marking the message as read. Requesting
the same section with `BODY` can set the `\Seen` flag in a writable mailbox.

| To retrieve | Request | Read from the message |
| --- | --- | --- |
| Flags | `FLAGS` | `$message->flags()` |
| Size in bytes | `RFC822.SIZE` | `$message->size()` |
| Subject | `ENVELOPE` | `$message->get('ENVELOPE')[1]` |
| Preview when readily available | `PREVIEW (LAZY)` | `$message->get('PREVIEW')` |
| Headers | `BODY.PEEK[HEADER]` | `$message->head()` |
| Body without the top-level headers | `BODY.PEEK[TEXT]` | `$message->body()` |
| Entire message | `BODY.PEEK[]` | `$message->get('BODY[]')` |
| MIME structure | `BODYSTRUCTURE` | `$message->bodyStructure()` |

These methods read the data already fetched. For example, `body()` returns
an empty string if you only fetched headers. Use `has('BODY[TEXT]')` to
distinguish a missing section from an empty one.

The body contains the raw MIME data. For a multipart message, that can include
HTML, plain text, and encoded attachments. For decoded parts and attachments,
see [ImapEngine's message documentation](https://imapengine.com/docs/usage/messages).

On servers that support [PREVIEW](https://www.rfc-editor.org/rfc/rfc8970.html#section-4.1),
use `PREVIEW (LAZY)` to request a preview when it's readily available.
If the server replies with `PREVIEW NIL`, the message is still included.
`has('PREVIEW')` returns `true` and `get('PREVIEW')` returns `null`.

#### Saving a Message as an EML File

To save the original message with its headers and attachments, fetch
`BODY.PEEK[]`. The server drops `.PEEK` from the name in its reply.

```php
$message = $connection->fetch(42, 'BODY.PEEK[]')->messages()->find(42);

if ($message) {
    file_put_contents('message-42.eml', $message->get('BODY[]'));
}
```

### UIDs and Sequence Numbers

A UID identifies a message within a mailbox until its
[UID validity changes](#opening-a-mailbox). A sequence number
is the message's current position. For example, if the first message is
removed, the second message becomes the first. Its UID stays the same.

Message commands use UIDs by default. To retrieve the first message by
position, pass `ImapIdentifier::SequenceNumber` and explicitly request its UID.

```php
use DirectoryTree\Imap\Enums\ImapIdentifier;

$result = $connection->fetch(1, ['UID', 'FLAGS'], ImapIdentifier::SequenceNumber);

$message = $result->messages()->first();

if ($message) {
    echo $message->sequenceNumber(), PHP_EOL; // 1
    echo $message->uid(), PHP_EOL;            // 42
}
```

#### Using UIDONLY

If you track messages by UID, you can ask the server to use UIDs for
[mailbox updates](#monitoring-a-mailbox) too. Enable
[`UIDONLY`](https://www.rfc-editor.org/rfc/rfc9586.html#section-3) after
authentication and before opening a mailbox.

```php
$connection->capabilities()->require('UIDONLY');
$connection->enable('UIDONLY');
$connection->capabilities()->require('UIDONLY', enabled: true);

$connection->select('INBOX');

$message = $connection->fetch(42, 'FLAGS')->messages()->first();
```

For a reply like `* 42 UIDFETCH (FLAGS (\Seen))`, `$message->uid()` returns
`42` and `$message->sequenceNumber()` returns `null`. The leading UID stays
available after `$message->only('FLAGS')`. Use `uid()` to read it, since
`get('UID')` only reads a UID included in the attribute list.

The server reports removals with `VANISHED`, so you can use
`$result->vanishedUids()` on an `expunge()` result even without `QRESYNC`.

Once the server confirms `* ENABLED UIDONLY`, the connection throws an
`InvalidArgumentException` if you use `ImapIdentifier::SequenceNumber` or
provide sequence match data to `QuickResync`.

You still supply the raw criteria for `search()`, `sort()` and `thread()`. Use
`['UID', '1:10']` to match UIDs 1 through 10. A bare `['1:10']` refers to
message positions.

### Marking Messages as Read or Unread

Open the mailbox with `select()` before making changes. The `store()` method
adds flags by default. Pass `mode: '-'` to remove a flag while preserving
the others.

```php
$connection->select('INBOX');

// Mark two messages as read.
$connection->store([42, 57], '\Seen');

// Mark one of them as unread again.
$connection->store(42, '\Seen', mode: '-');
```

Pass `mode: null` to replace the entire set of flags. This can clear other
flags, such as `\Flagged` or `\Answered`.

By default, `store()` asks the server to skip sending the updated flags back.
To read the flags after starring a message, pass `silent: false`.

```php
$result = $connection->store(42, '\Flagged', silent: false);

$flags = $result->messages()->find(42)?->flags();
```

### Copying and Moving Messages

Pass the destination mailbox name as the second argument to `copy()` or
`move()`. These examples assume you've selected `INBOX` and that `Archive`
already exists.

```php
$copy = $connection->copy(42, 'Archive');

$archiveUid = $copy->uid();
```

To remove the original from the inbox as part of the transfer, use `move()`
instead. It requires IMAP4rev2 or the `MOVE` extension.

```php
$connection->capabilities()->require('MOVE');

$move = $connection->move(42, 'Archive');

$archiveUid = $move->uid();
```

For a single message, `uid()` returns its UID in the **destination** mailbox
when the server supplies a `COPYUID` response. Otherwise, it returns `null`.
Both commands leave the source mailbox selected.

For several messages, use `uidMap()` to see which UID each message received
in the destination mailbox. Suppose UID 8 was deleted just before the copy
and the server returned `[COPYUID 777 7,9:10 41:43]`.

```php
$result = $connection->copy([7, 8, 9, 10], 'Archive');

$result->uidValidity(); // 777

foreach ($result->uidMap() as $sourceUid => $destinationUid) {
    echo "$sourceUid -> $destinationUid", PHP_EOL;
}

// 7 -> 41
// 9 -> 42
// 10 -> 43
```

The mapping comes from the server's reply, so UID 8 is skipped. You can
iterate over large ranges one pair at a time. If the server omits `COPYUID`,
`uidValidity()` returns `null` and `uidMap()` yields no pairs.

### Appending a Message

You can import an existing `.eml` file into a mailbox with `append()`. For
example, let's save the message we downloaded earlier as a read message in
`Archive`. This stores a copy on the server without sending it to the recipients.

```php
$result = $connection->append('Archive', file_get_contents('message-42.eml'), ['\Seen']);

$uid = $result->uid();
$uidValidity = $result->uidValidity();
```

Both values are `null` if the server didn't return an `APPENDUID` response.
You can pass a `DateTimeInterface` as the fourth argument to preserve the
original internal date during an import.

### Deleting Messages

Deletion takes two steps. First, mark the message with `\Deleted`. Then
expunge it to remove it permanently. Check for `UIDPLUS` before changing
any flags so you can [limit the expunge to the intended UID](https://www.rfc-editor.org/rfc/rfc9051.html#section-6.4.9).

```php
$connection->select('INBOX');
$connection->capabilities()->require('UIDPLUS');

$connection->store(42, '\Deleted');

$connection->expunge(42);
```

Until the message is expunged, you can undo the first step with
`$connection->store(42, '\Deleted', mode: '-')`.

> [!WARNING]
> Calling `expunge()` without UIDs permanently removes **every** message marked
> `\Deleted` in the selected mailbox, including messages marked by other clients.

[Back to index](#index)

## Monitoring a Mailbox

An IMAP server can tell you about new mail, flag changes, and removals while
you're issuing other commands. You can [listen for these responses](#listening-for-responses)
or use `IDLE` to wait for a change without repeatedly polling the server.

### Waiting for New Mail

Let's wait up to a minute for the server to report a new message count. When
the count changes or the wait expires, we'll check the inbox for unread mail.

```php
use DirectoryTree\Imap\Exceptions\ImapConnectionTimedOutException;

$connection->capabilities()->require('IDLE');
$connection->examine('INBOX');

$idle = $connection->idle();

try {
    foreach ($idle->responses(timeout: 60) as $response) {
        if ($response->is('EXISTS')) {
            break;
        }
    }
} catch (ImapConnectionTimedOutException $e) {
    if (! $idle->active()) {
        throw $e;
    }
} finally {
    $idle->finish();
}

$unread = $connection->search(['UNSEEN'])->identifiers();
```

An `EXISTS` response contains the current **total** number of messages in the
mailbox. For example, `* 18 EXISTS` means there are 18 messages. To identify
unread messages, run a search once you've finished idling.

You can consume `responses()` once per IDLE session. While that session is
active, you can't send another command on the connection, even `logout()`.
Calling `finish()` ends the wait and returns any updates that arrived before
the server confirmed completion. If you're keeping a local count, process
those updates too.

A quiet connection can time out while you're waiting. The example above
finishes the active session and checks the inbox anyway. If the server never
acknowledges the start of IDLE, the client closes the connection and throws
an `ImapConnectionClosedException`. [Reconnect](#connecting-and-authenticating) and reopen the
mailbox before starting a new session.

### Monitoring Multiple Inboxes

To wait for mail on two accounts at once, give each inbox its own connection
and use `AmpStream`. While one inbox is waiting for a reply, [AMP](https://amphp.org/amp)
can resume the other. Install the optional socket package first.

```bash
composer require "amphp/socket:^2.4"
```

Save this as `watch.php` alongside your `composer.json` file. Set `WORK_IMAP_HOST`,
`WORK_IMAP_USERNAME` and `WORK_IMAP_PASSWORD` for the first account, then set the
same variables with the `PERSONAL_` prefix for the second. Both default to port
993. Set `WORK_IMAP_PORT` or `PERSONAL_IMAP_PORT` to change it. Run `php watch.php`.

```php
<?php

use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Streams\AmpStream;
use DirectoryTree\Imap\Exceptions\ImapConnectionException;
use DirectoryTree\Imap\Exceptions\ImapConnectionTimedOutException;
use DirectoryTree\Imap\Exceptions\ImapStreamException;

use function Amp\async;
use function Amp\delay;
use function Amp\Future\await;

require __DIR__.'/vendor/autoload.php';

function idleOnce(ImapConnection $connection, Closure $report): void
{
    $idle = $connection->idle();

    try {
        foreach ($idle->responses(timeout: 25 * 60) as $response) {
            $report($response);
        }
    } catch (ImapConnectionTimedOutException $e) {
        if (! $idle->active()) {
            throw $e;
        }
    } finally {
        foreach ($idle->finish() as $response) {
            $report($response);
        }
    }
}

$watchers = [];

foreach (['WORK', 'PERSONAL'] as $account) {
    $watchers[] = async(function () use ($account) {
        $retryIn = 1;
        $host = getenv("{$account}_IMAP_HOST");
        $port = (int) (getenv("{$account}_IMAP_PORT") ?: 993);

        $report = function (UntaggedResponse $response) use ($account) {
            if ($response->is('EXISTS')) {
                echo "[$account] INBOX now has {$response->number()} messages\n";
            }
        };

        while (true) {
            $connection = new ImapConnection(new AmpStream);

            try {
                $greeting = $connection->connect($host, $port, ['encryption' => 'tls']);

                if ($greeting->isOk()) {
                    $connection->login(
                        getenv("{$account}_IMAP_USERNAME"),
                        getenv("{$account}_IMAP_PASSWORD"),
                    );
                }

                $connection->capabilities()->require('IDLE');
                $count = $connection->examine('INBOX')->exists();

                if ($count !== null) {
                    echo "[$account] Opened INBOX with $count messages\n";
                }

                while (true) {
                    idleOnce($connection, $report);
                    $retryIn = 1;
                }
            } catch (ImapConnectionException|ImapStreamException $e) {
                fprintf(STDERR, "[%s] %s. Retrying in %ds\n", $account, $e::class, $retryIn);
            } catch (Exception $e) {
                fprintf(STDERR, "[%s] Stopped (%s)\n", $account, $e::class);

                return;
            } finally {
                $connection->disconnect();
            }

            delay($retryIn);
            $retryIn = min(60, $retryIn * 2);
        }
    });
}

await($watchers);
```

Each account renews IDLE every 25 minutes. If a connection drops, that account
reconnects and opens its inbox again. The first retry waits one second. Each
subsequent wait doubles up to a minute. `Amp\delay()` lets the other inbox
keep listening during the wait. If the server rejects a login, only that
account stops.

Reopening the inbox gives you its current message count. To process mail
that arrived while you were disconnected, [synchronize changes](#synchronizing-changes)
after `examine()` and before starting IDLE again.

`AmpStream` supports direct connections with TLS or STARTTLS. It requires
certificate and hostname verification and accepts `cafile`, `capath` and
`peer_name` in `tls`. Use `ImapStream` if you need a proxy or other TLS options.

With `AmpStream`, DNS lookup and all connection attempts share one `timeout`.
Each address gets a share of the remaining time. During ordinary reads, the
timeout restarts each time more data arrives, so a long SEARCH response can
take longer than the timeout. For uploads, each chunk of up to 64 KiB must
finish writing within the timeout.

IDLE keeps a fixed deadline for the entire response. If that deadline expires
after the parser has started reading a response, the connection closes so
the watcher can reconnect safely.

### Listening for Responses

For a mailbox counter, you can start with the number reported when you open
the inbox. Then update it whenever the server reports a change. Calling
`noop()` gives the server a chance to send pending updates.

```php
use DirectoryTree\Imap\Connection\Events\ResponseReceived;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;

$count = $connection->examine('INBOX')->exists();

$connection->listen(function (ResponseReceived $event) use (&$count) {
    $response = $event->response;

    if (! $response instanceof UntaggedResponse) {
        return;
    }

    if ($response->is('EXISTS')) {
        $count = $response->number();
    } elseif ($response->is('EXPUNGE')) {
        $count--;
    }
});

$connection->noop();

echo $count, PHP_EOL;
```

An `EXPUNGE` response gives the removed message's sequence number. If you
receive `* 3 EXPUNGE` twice, two messages were removed. After the first
removal, the message in position four moved into position three.

With [UIDONLY](#using-uidonly), listen for `VANISHED` instead. A single reply
can report several removals. Use `Vanished::fromResponse($response)->uids()`
to iterate over the affected UIDs.

When `QRESYNC` is enabled, `VANISHED (EARLIER)` reports historical removals.
Remove those UIDs from your local cache without decrementing the current
mailbox count.

Listeners run in registration order as the connection reads each reply,
including during IDLE. They see replies to your own commands too. If you
process a `FETCH` or `UIDFETCH` in a listener, take care to avoid processing
it a second time from the command result.

Inside a listener, `capabilities()` returns the current snapshot without
contacting the server. Call `isKnown()` on the snapshot to check whether
the server has supplied a list.

> [!IMPORTANT]
> Wait until the current command finishes before sending another command.
> Calling `connect()` or issuing a command on the same connection inside a
> listener throws a `LogicException`. An exception that escapes a listener
> closes the connection and propagates to the caller.

#### Tracking Updates Across Mailboxes

The counter above assumes you're watching one mailbox. A server can send
updates for the previous mailbox while you're opening the next one. Initialize
the new count from the completed selection.

```php
$archive = $connection->examine('Archive');

$count = $archive->exists();
$updates = $archive->updates();
```

`updates()` returns `EXISTS`, `RECENT`, `EXPUNGE`, `VANISHED`, `FLAGS`, `FETCH`
and `UIDFETCH` replies in order. If the server sends a `[CLOSED]` marker, it
excludes updates before that marker. `responses()` includes the entire exchange.

### Receiving Server Alerts

To receive alerts sent with the opening greeting, register your listener
before calling `connect()`. The `encrypted` property tells you whether TLS
was active when the response arrived.

```php
use DirectoryTree\Imap\Connection\Events\ResponseReceived;
use DirectoryTree\Imap\Enums\ImapResponseCode;

$alerts = [];

$connection->listen(function (ResponseReceived $event) use (&$alerts) {
    if ($event->encrypted && $event->response->code()?->is(ImapResponseCode::Alert)) {
        $alerts[] = $event->response->text();
    }
});
```

For `* OK [ALERT] Password expires tomorrow`, `text()` returns
`Password expires tomorrow`. Both `code()` and `text()` return `null` if that
part of the response is absent. This example [ignores alerts received before
TLS](https://www.rfc-editor.org/rfc/rfc9051.html#section-7.1).

[Back to index](#index)

## Synchronizing Changes

Suppose you keep a local copy of the flags on each message in an inbox.
On your next connection, you'd like to know which messages changed while
you were offline. The [CONDSTORE and QRESYNC extensions](https://www.rfc-editor.org/rfc/rfc7162.html)
let you ask the server for those changes.

### Recording the Mailbox State

With `CONDSTORE`, the server assigns a number to each change. This is called
a modification sequence. When opening the mailbox, request the highest
modification sequence along with the mailbox's UID validity.

```php
use DirectoryTree\Imap\Selection\CondStore;

$connection->capabilities()->require('CONDSTORE');

$inbox = $connection->examine('INBOX', new CondStore);

$uidValidity = $inbox->uidValidity();
$highestModSequence = $inbox->highestModSequence();
```

Save these two values with your first successful import. If
`supportsModSequences()` returns `false`, the mailbox doesn't provide a
persistent modification sequence. In that case, [fetch the current flags](#fetching-and-managing-messages)
and compare them with your local copy.

### Retrieving Changes Since Your Last Import

Imagine the values you saved were `777` and `120`. On your next connection,
open the same mailbox and pass the **saved** sequence to `ChangedSince`.

```php
use DirectoryTree\Imap\Fetch\ChangedSince;
use DirectoryTree\Imap\Selection\CondStore;

$inbox = $connection->examine('INBOX', new CondStore);

if ($inbox->uidValidity() === 777 && $inbox->supportsModSequences()) {
    $result = $connection->fetch('1:*', 'FLAGS', modifiers: new ChangedSince(120));

    $flags = [];

    foreach ($result->messages() as $message) {
        $flags[$message->uid()] = $message->flags();
    }
}
```

If [UID validity](#opening-a-mailbox) has changed, rebuild your local
copy. An old UID may refer to a different message. Otherwise, save the new
`highestModSequence()` only after you've applied the changes.

`ChangedSince` alone can't tell you which messages disappeared. You can compare
your local UIDs with a search for `ALL`, or use `QRESYNC` to request removals.

### Retrieving Removed UIDs with QRESYNC

On a fresh [authenticated connection](#connecting-and-authenticating), enable `QRESYNC` **before**
opening a mailbox. Pass the previous UID validity, modification sequence, and
the UIDs you already have to `QuickResync`.

```php
use DirectoryTree\Imap\Selection\QuickResync;

$connection->capabilities()->require('QRESYNC');
$connection->enable('QRESYNC');

if ($connection->capabilities()->isEnabled('QRESYNC')) {
    $inbox = $connection->examine('INBOX', new QuickResync(
        uidValidity: 777,
        highestModSequence: 120,
        knownUids: [42, 57, 83],
    ));

    if ($inbox->uidValidity() === 777 && $inbox->supportsModSequences()) {
        $changes = $inbox->changes();

        $updated = $changes->messages();
        $removed = $changes->vanishedUids()->all();
    }
}
```

For example, if the server replies `* VANISHED (EARLIER) 57`, `$removed`
contains `[57]`. You can remove that UID from your local copy. The example
requests changes for three known UIDs, so [search for new messages](#searching-and-sorting-messages)
separately.

Both `select()` and `examine()` check for `* ENABLED QRESYNC` when you pass
`QuickResync`. The same check applies to `fetch()` with `new ChangedSince(120, vanished: true)`.
If the server hasn't confirmed `QRESYNC`, the connection throws an
`ImapCapabilityException` before sending the command. You can still use
`new ChangedSince(120)` with `CONDSTORE` and check for removals separately.

### Avoiding Conflicting Flag Changes

Another mail client may have updated a message since you last read it. If
you fetched UID `42` with a `modSequence()` of `118`, you can ask the server
to flag it only if it hasn't changed since then.

```php
use DirectoryTree\Imap\Selection\CondStore;
use DirectoryTree\Imap\Store\UnchangedSince;

$inbox = $connection->select('INBOX', new CondStore);

if ($inbox->uidValidity() === 777 && $inbox->supportsModSequences()) {
    $result = $connection->store(42, '\Flagged', modifiers: new UnchangedSince(118));

    $conflicts = $result->modified()->all();
}
```

`modified()` contains the identifiers the server **skipped** because they
changed. If it contains `42`, fetch the current flags before deciding whether
to retry.

[Back to index](#index)

## Sending Custom Commands

If your server supports a command that isn't available on the
[connection](src/Connection/ConnectionInterface.php), you can send it with
`custom()`. For example, let's use [GETACL](https://www.rfc-editor.org/rfc/rfc4314.html#section-3.3)
to find out who has access to a mailbox.

### Defining a Command

Create a class that implements `CommandInterface`. `GETACL` accepts a mailbox
name and requires an authenticated connection.

```php
use DirectoryTree\Imap\Connection\CommandArgumentFormatter;
use DirectoryTree\Imap\Connection\CommandInterface;
use DirectoryTree\Imap\Enums\ImapRedaction;
use DirectoryTree\Imap\Enums\ImapSessionState;

class GetAcl implements CommandInterface
{
    public function __construct(protected string $mailbox) {}

    public function name(): string
    {
        return 'GETACL';
    }

    public function tokens(): array
    {
        return [CommandArgumentFormatter::literal($this->mailbox)];
    }

    public function isAllowedIn(ImapSessionState $state): bool
    {
        return $state !== ImapSessionState::NotAuthenticated;
    }

    public function redaction(): ImapRedaction
    {
        return ImapRedaction::None;
    }
}
```

The connection assigns the tag, separates the arguments, and adds line endings.
Return just the command name from `name()`. It must be a single IMAP atom.
Built-in commands, `UID`, `COMPRESS`, and `UNAUTHENTICATE` are reserved.

If your command uses message positions, implement
[`UsesSequenceNumbersInterface`](src/UsesSequenceNumbersInterface.php).
Returning `true` from `usesSequenceNumbers()` prevents the connection from
sending that command when [UIDONLY](#using-uidonly) is enabled.

`tokens()` returns the arguments in the order the server expects them.
`CommandArgumentFormatter::literal()` handles names containing spaces, quotes,
and non-ASCII characters. The connection handles continuations for literals.
For authentication challenges, use [Authentication](#using-other-authentication-methods).

### Reading the Reply

After [authenticating](#connecting-and-authenticating), check for the `ACL` extension and pass
your command to `custom()`.

```php
$connection->capabilities()->require('ACL');

$responses = $connection->custom(new GetAcl('INBOX'));

$acl = $responses->untagged('ACL')->firstOrFail();

foreach (array_chunk($acl->tokensAfter(3), 2) as [$user, $rights]) {
    printf("%s has %s\n", $user->value, $rights->value);
}
```

For example, the server might send these two lines.

```text
* ACL INBOX alex lr sam lrsw
TAG1 OK GETACL completed
```

The first line is an **untagged** response. It contains the data we requested.
`tokensAfter(3)` skips `*`, `ACL`, and `INBOX`, leaving pairs of usernames and
permissions. The second line is the **tagged** response. Its tag identifies
the command that just completed.

`custom()` returns a `ResponseCollection` containing every reply in order.
Use `untagged()`, `tagged()`, or `continuation()` to narrow the collection.
If the server rejects the command, the connection throws an
[ImapCommandException](#handling-command-failures).

### Redacting Arguments

Use `redaction()` to control how the connection handles errors thrown by the
stream during a write and what it records in [protocol logs](#logging-commands-and-responses)
after a successful write.

| Redaction policy | Stream write errors | Outgoing protocol logs |
| --- | --- | --- |
| `ImapRedaction::None` | Original exception | Original line |
| `ImapRedaction::Exceptions` | Generic `ImapStreamException` | Original line |
| `ImapRedaction::Always` | Generic `ImapStreamException` | `[redacted]` |

If your command sends credentials, return `ImapRedaction::Always`.
The server still receives the original arguments, and its replies remain visible.

### Sending Literals

Usually, `CommandArgumentFormatter::literal()` will choose the correct
representation for you. If you're building tokens by hand, specify the
length in **bytes**. For example, `['{5}', 'café']` tells the server to
expect five bytes and waits for permission to send them.

`['{5+}', 'café']` sends the text immediately. This requires `LITERAL-`,
`LITERAL+`, or an active IMAP4rev2 session. Above 4,096 bytes, only
`LITERAL+` permits this form. These rules also apply to literals passed
to `search()`, `sort()` and `thread()`.

[Back to index](#index)

## Testing and Debugging

### Faking a Connection

You can test code that talks to an IMAP server without a mail account.
`ImapConnection::fake()` creates a connection backed by an in-memory stream.
Supply the replies in the order your application will receive them.

For example, let's test a function that finds unread messages without
requesting write access to the inbox.

```php
use DirectoryTree\Imap\Connection\ConnectionInterface;

function unreadUids(ConnectionInterface $connection): array
{
    $connection->examine('INBOX');

    return $connection->search(['UNSEEN'])->identifiers()->all();
}
```

In your test, pass the fake connection to the function. You can use the
stream's PHPUnit assertions to check which commands your code sent.

```php
use DirectoryTree\Imap\Connection\ImapConnection;

test('it finds unread messages in a read-only inbox', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        '* 3 EXISTS',
        'TAG1 OK [READ-ONLY] EXAMINE completed',
        '* SEARCH 42 57',
        'TAG2 OK SEARCH completed',
    ]);

    $connection->connect('imap.example.com');

    expect(unreadUids($connection))->toBe([42, 57]);

    $connection->stream()->assertWritten('TAG1 EXAMINE "INBOX"');
    $connection->stream()->assertWritten('TAG2 UID SEARCH UNSEEN');

    $connection->disconnect();
});
```

The `PREAUTH` greeting lets you skip the login step. The first command gets
the tag `TAG1`, the second gets `TAG2`, and so on. The greeting doesn't
consume a tag. Use `$connection->stream()->feed(...)` to queue more replies.

#### Testing a Failed Login

To exercise password authentication, supply an `OK` greeting and connect
with TLS. Including the capabilities in the greeting avoids an extra
`CAPABILITY` command before `LOGIN`.

```php
use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Exceptions\ImapCommandException;

test('it reports a rejected password', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Ready',
        'TAG1 NO [AUTHENTICATIONFAILED] Invalid credentials',
    ]);

    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect(fn () => $connection->login('alex@example.com', 'wrong-password'))
        ->toThrow(ImapCommandException::class);

    $connection->disconnect();
});
```

### Handling Command Failures

When the server rejects a command, `ImapCommandException` includes the command
name and the server's reply. The connection omits the arguments for every
command. For example, a rejected `APPEND` might produce this message.

```text
IMAP command "APPEND" failed. Response: "TAG1 NO [OVERQUOTA] Mailbox full"
```

Check the response code to decide whether you can recover. For example, a
`TRYCREATE` response to `COPY` means the destination mailbox doesn't exist
and the server suggests creating it.

```php
use DirectoryTree\Imap\Enums\ImapResponseCode;
use DirectoryTree\Imap\Exceptions\ImapCommandException;

$connection->select('INBOX');

try {
    $connection->copy(42, 'Archive');
} catch (ImapCommandException $e) {
    if (! $e->response()->code()?->is(ImapResponseCode::TryCreate)) {
        throw $e;
    }

    $connection->create('Archive');
    $connection->copy(42, 'Archive');
}
```

`$e->command()->name()` gives you the command name, such as `UID COPY`.
`$e->response()->text()` returns the server's explanation without the response
code. Use `code()?->is('X-INFO')` to check an extension code by name.

#### Troubleshooting Connection Errors

| Exception | What to check |
| --- | --- |
| `ImapConnectionFailedException` | Verify the IMAP host, port, TLS settings, and server greeting. |
| `ImapConnectionTimedOutException` | Check the read timeout and whether the server is responding. |
| `ImapConnectionClosedException` | Reconnect, authenticate, and reopen the mailbox. |
| `ImapCapabilityException` | Check the [capabilities](#checking-server-capabilities) for the current session. |
| `LogicException` | Check the order of your commands. For example, select a mailbox before searching. |

The first three exceptions extend `DirectoryTree\Imap\Exceptions\ImapConnectionException`.
If you lose the connection while appending a message, check whether the server
saved it before retrying. A second `append()` could create a duplicate.

### Logging Commands and Responses

For a local command-line script, pass an `EchoLogger` to the connection to
print each command and reply as it happens.

```php
use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Loggers\EchoLogger;
use DirectoryTree\Imap\Connection\Streams\ImapStream;

$connection = new ImapConnection(new ImapStream, new EchoLogger);
```

To write to a file, use `DirectoryTree\Imap\Connection\Loggers\FileLogger`
with a path your application can write to.

> [!WARNING]
> Protocol logs can contain complete messages and attachments from `APPEND`
> and `FETCH`. Outgoing `LOGIN` and `AUTHENTICATE` lines are redacted. Server
> replies are logged as received. Review logs before sharing them.

For custom commands, you can [redact sensitive arguments](#redacting-arguments).

[Back to index](#index)
