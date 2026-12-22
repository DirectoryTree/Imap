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

## Session state

The connection throws a `LogicException` before sending a command that the current
session doesn't allow. An `OK` greeting requires authentication before you can open
a mailbox. A `PREAUTH` greeting means you're already authenticated.

Call `enable()` after authentication and before your first `select()` or `examine()`.
Once the server responds to either command with `OK` or `NO`, you can't enable
more extensions until you reconnect.

Commands such as `search()` and `fetch()` require an open mailbox. If you switch
mailboxes and the server replies `NO`, the previous mailbox closes. Select or
examine a mailbox again before issuing message commands. A `BAD` reply leaves
the current selection unchanged.

## Server capabilities

Use `capabilities()` to get a read-only snapshot of the current connection.

```php
$capabilities = $connection->capabilities();

$advertised = $capabilities->advertised();
$enabled = $capabilities->enabled();

$isAdvertised = $capabilities->isAdvertised('CONDSTORE');
$isEnabled = $capabilities->isEnabled('CONDSTORE');
$isSupported = $capabilities->isSupported('CONDSTORE');
```

Both lists contain uppercase names. All checks are case-insensitive. `isAdvertised()`
and `isEnabled()` check exact names in their respective lists. `isSupported()` checks
both lists and recognizes capability families such as `AUTH` for `AUTH=PLAIN`.

For example, advertising `QRESYNC` implies support for `CONDSTORE`. If the server replies with
`* ENABLED CONDSTORE QRESYNC`, both extensions appear in `enabled()` even if only
`QRESYNC` appears in `advertised()`.

Call `$connection->capabilities()` again after `$connection->enable('QRESYNC')`
to see which extensions the server enabled. The connection records each `ENABLED`
reply before notifying listeners. If the exchange is interrupted before the server
finishes the command, the connection closes.

Use `usesImap4Rev2()` and `usesUtf8()` to check the current session mode. For example,
an IMAP4rev2-only session uses UTF-8 even when `isEnabled('UTF8=ACCEPT')` is false.

The connection remembers the capabilities in the server greeting and discards them after
`STARTTLS`. When `login()` or `authenticate()` succeeds, the connection replaces the list
with the one in the server's `[CAPABILITY ...]` response code. If the server omits the
list, the next call to `capabilities()` outside a response listener requests it.

Listeners see the updated list when they receive a successful authentication reply
with a `[CAPABILITY ...]` code. The connection also applies unsolicited `CAPABILITY`
responses and `[CAPABILITY ...]` codes on untagged `OK` and `PREAUTH` replies before
notifying listeners.

Call `capability()` to force a refresh and get the last raw `CAPABILITY` response.
The connection uses the latest list once the command succeeds and preserves enabled
extensions. If the server sends a list but rejects the command, the next call to
`capabilities()` requests a fresh list. If the refresh times out, the connection closes.

You can also build a snapshot without sending any commands.

```php
use DirectoryTree\Imap\Capabilities;

$capabilities = Capabilities::from('IMAP4rev1', 'ENABLE', 'QRESYNC')
    ->withEnabled('QRESYNC', 'CONDSTORE');
```

`withAdvertised()` replaces the advertised list and `withEnabled()` adds enabled
extensions. `withoutAdvertised()` keeps enabled extensions and marks the advertised
list as unknown. Use `isKnown()` to distinguish an unknown list from an empty one.

`authenticate()` requires TLS for `PLAIN`, `EXTERNAL` and `XOAUTH2`. Set the
`encryption` option to `tls` or `starttls` when calling `connect()`.

While `authenticate()` is waiting for a challenge response, you can read cached
capabilities. Finish the exchange before issuing another command, including a refresh.
If the exchange times out or you discard the generator before it finishes, the
connection closes.

`login()` requires TLS and refuses to send credentials if the server advertises
`LOGINDISABLED`. If the connection has no current list, `login()` requests it first.
If the server disables `LOGIN` while the client waits to send a username or password
literal, the client closes the connection before sending the literal.

## Listening for responses

Use `listen()` to receive a `ResponseReceived` event for each tagged, untagged and continuation
response, including during IDLE. Register before `connect()` to include the server greeting.

The event contains the parsed response and tells you whether TLS was active when it arrived.
For example, you can collect server alerts received over TLS.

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

`code()` returns `null` when the reply has no response code. You can also match an extension
by name with `$response->code()?->is('X-INFO')`. Names are case-insensitive.

`text()` returns the message without the response code, or `null` if there is no message.
[IMAP4rev2](https://www.rfc-editor.org/rfc/rfc9051.html#section-7.1) recommends ignoring alerts
received over an unencrypted connection. If you display them, clearly mark them as potentially suspicious.

Listeners run in registration order while the connection reads a reply. Inside a listener,
`capabilities()` returns the current snapshot without sending a command. Use `isKnown()` to
check whether the server's advertised list is available.

Calling `connect()` or sending a command on the same connection from a listener throws a
`LogicException`. This includes an explicit `capability()` refresh. To reconnect, wait until
the current operation returns.

If an exception escapes a listener, the connection closes and the exception propagates to
the caller. The destructor suppresses listener errors during automatic logout.

### Mailbox updates

A server can report new messages or removals while you're running another command.
For example, you can track the message count while `noop()` returns its usual tagged reply.

```php
use DirectoryTree\Imap\Connection\Events\ResponseReceived;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Enums\ImapResponseType;

$selection = $connection->select('INBOX');
$count = $selection->exists();

$connection->listen(function (ResponseReceived $event) use (&$count) {
    $response = $event->response;

    if (! $response instanceof UntaggedResponse) {
        return;
    }

    if ($response->is(ImapResponseType::Exists)) {
        $count = $response->number();
    } elseif ($response->is(ImapResponseType::Expunge)) {
        $count--;
    }
});

$connection->noop();
```

Listeners receive untagged `EXISTS`, `RECENT`, `EXPUNGE`, `FLAGS` and `FETCH` responses in order, including during IDLE.
An `EXPUNGE` number is the position of the removed message. Two removals can have the same
number because the remaining messages shift down. A requested `FETCH` also reaches the listener,
so avoid applying the same change again from the command result.

During `select()` or `examine()`, listeners can receive updates for both mailboxes.
Initialize the new mailbox from the completed selection. `$selection->updates()` excludes
updates before [`[CLOSED]`](https://www.rfc-editor.org/rfc/rfc9051.html#section-7.1).
If the server omits that marker, it returns all mailbox updates from the selection.

You can also filter a collection by response type. Both `untagged()` and `is()` accept
case-insensitive strings, so you can match server extensions alongside known types.

```php
$responses = $selection->responses()->untagged(ImapResponseType::Exists, 'X-NOTICE');
```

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

When passing a literal to `search()` or `sort()`, use its byte count. For example,
`['{5}', 'café']` waits for the server to signal that it's ready. The `{5+}` form
sends the text immediately and requires `LITERAL-`, `LITERAL+` or an active IMAP4rev2
session. Only `LITERAL+` allows this form above 4,096 bytes.

## Connection API changes in v2

Use the connection's command methods to send commands and `listen()` to observe replies.
The connection now handles `send()`, `write()` and `read()` internally.

If you configure a custom stream, keep a reference to the stream you pass to `ImapConnection`.
In tests, `ImapConnection::fake()` still exposes `stream()` for queuing responses and checking
what was written.

### Commands

An `ImapCommand` contains a built-in command name and its arguments. The connection
assigns a new tag each time it sends the command. To compile a command yourself,
wrap it in a `TaggedCommand`.

```php
use DirectoryTree\Imap\Connection\ImapCommand;
use DirectoryTree\Imap\Connection\TaggedCommand;
use DirectoryTree\Imap\Enums\ImapCommandName;

$command = new ImapCommand(ImapCommandName::UidFetch, ['1:*', '(FLAGS)']);
$tagged = new TaggedCommand('A001', $command);

echo $command->name(), PHP_EOL; // UID FETCH
echo $tagged; // A001 UID FETCH 1:* (FLAGS)
```

The protected `execute()` method returns an `ImapCommandResult`. Use `response()`
for the matching tagged completion and `responses()` for all replies in order.

The connection omits command arguments from both results and exceptions.
`ImapCommandResult::command()` and `ImapCommandException::command()` return a
`TaggedCommand` with its `tag()`, `name()` and `type()` intact. Its `tokens()`
method returns an empty array. For custom commands, `type()` returns `null`.

`ImapIdentifier::command()` accepts and returns an `ImapCommandName`.
To check a pending command by name, use `$result->isPending(ImapCommandName::Enable)`.

If the server rejects a command, the exception includes the command name and
the server's reply. For example, a rejected `APPEND` might produce this message.

```text
IMAP command "APPEND" failed. Response: "TAG1 NO [OVERQUOTA] Mailbox full"
```

If you enable protocol logging, both `APPEND` commands and `FETCH` responses can
include entire messages and their attachments.

### Custom commands

If your server supports a command the library doesn't implement, pass a
`CommandInterface` instance to `custom()`. For example,
[GETACL](https://www.rfc-editor.org/rfc/rfc4314.html#section-3.3) returns a
mailbox's access control list in an untagged `ACL` response.

```php
$connection->capabilities()->require('ACL');

$responses = $connection->custom(new GetAcl('INBOX'));
$acl = $responses->untagged('ACL')->firstOrFail();
```

`custom()` returns a `ResponseCollection` with all replies in order, including
the matching tagged response. It throws an `ImapCommandException` if the
server rejects the command.

The command supplies its name, formatted arguments, allowed session states
and redaction policy.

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

Use a single IMAP atom for the name. Built-in commands and the `UID` prefix are
reserved. `custom()` also rejects [`UNAUTHENTICATE`](https://datatracker.ietf.org/doc/html/rfc8437#section-3)
because it resets the session's authentication state and enabled extensions.

The connection supplies the tag and line endings. It handles continuations for
literals only. Use `redaction()` to control how the connection handles errors
thrown by the stream during a write and what it logs after a successful write.

| Redaction policy | Stream write errors | Outgoing protocol logs |
| --- | --- | --- |
| `ImapRedaction::None` | Original exception | Original line |
| `ImapRedaction::Exceptions` | Generic `ImapStreamException` | Original line |
| `ImapRedaction::Always` | Generic `ImapStreamException` | `[redacted]` |

Use `ImapRedaction::Always` for credentials. Redaction leaves the data sent to
the server and the server's replies unchanged.

### Capabilities

Pass names directly to `Capabilities::from()`. The individual `Capability` class has been
removed. If a response omits its capability list, `Capabilities::fromResponse()` returns
a snapshot whose `isKnown()` method returns `false`.

| Previous call | v2 equivalent |
| --- | --- |
| `all()` or `items()` | `advertised()` returns a list of names |
| `has($name)` | `isAdvertised($name)` |
| `supports($name)` | `isSupported($name)` |
| `enabled($name)` | `isEnabled($name)` |

Use `enabled()` without arguments to get all enabled names.

### Renamed types and stream method

Update any imports or type hints that use these names. All paths are relative to
`DirectoryTree\Imap`.

| Previous name | v2 name |
| --- | --- |
| `Connection\CommandArgument` | `Connection\CommandArgumentFormatter` |
| `Connection\CommandPart` | `Connection\ImapCommandPart` |
| `Connection\Result` | `Connection\ImapCommandResult` |
| `Enums\ParseContext` | `Enums\ImapParseContext` |
| `Enums\SortDirection` | `Enums\ImapSortDirection` |
| `Selection\Result` | `SelectionResult` |
| `SortCriterion` | `ImapSortCriterion` |

If you implement `StreamInterface`, rename `setSocketSetCrypto()` to `setCrypto()`.
The parameters and return type are unchanged.
