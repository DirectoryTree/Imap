<?php

use DirectoryTree\Imap\Connection\Events\ResponseReceived;
use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Enums\ImapResponseType;

test('listeners receive mailbox updates in order without changing the NOOP result', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* 12 EXISTS',
        '* OK [ALERT] Mailbox almost full',
        '* 3 EXPUNGE',
        '* 3 EXPUNGE',
        '* FLAGS (\Seen Important)',
        '* 4 FETCH (UID 7 FLAGS (\Seen))',
        'TAG2 OK NOOP completed',
    ]);
    $connection->connect('localhost');
    $connection->select('INBOX');

    $updates = [];
    $connection->listen(function (ResponseReceived $event) use (&$updates) {
        if ($event->response instanceof UntaggedResponse) {
            $updates[] = (string) $event->response;
        }
    });

    expect((string) $connection->noop())->toBe('TAG2 OK NOOP completed');
    expect($updates)->toBe([
        '* 12 EXISTS',
        '* OK [ALERT] Mailbox almost full',
        '* 3 EXPUNGE',
        '* 3 EXPUNGE',
        '* FLAGS (\Seen Important)',
        '* 4 FETCH (UID 7 FLAGS (\Seen))',
    ]);
});

test('listeners see both requested and unsolicited FETCH data while the result stays filtered', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK EXAMINE completed',
        '* 1 FETCH (UID 5 FLAGS (\Seen))',
        '* 2 FETCH (UID 7 FLAGS (\Flagged))',
        'TAG2 OK FETCH completed',
    ]);
    $connection->connect('localhost');
    $connection->examine('Archive');

    $updates = [];
    $connection->listen(function (ResponseReceived $event) use (&$updates) {
        if ($event->response instanceof UntaggedResponse && $event->response->is(ImapResponseType::Fetch)) {
            $updates[] = $event->response;
        }
    });

    $result = $connection->fetch(7, 'FLAGS');

    expect($updates)->toBe($result->responses()->fetches()->all());
    expect($result->messages())->toHaveCount(1);
    expect($result->messages()->first()->uid())->toBe(7);
});

test('listeners see all updates while the selection only includes those after CLOSED', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* 3 EXPUNGE',
        '* 2 RECENT',
        '* OK [CLOSED] Previous mailbox closed',
        '* FLAGS (\Seen)',
        '* 4 EXISTS',
        '* 1 RECENT',
        'TAG2 OK EXAMINE completed',
    ]);
    $connection->connect('localhost');
    $connection->select('INBOX');

    $replies = [];
    $connection->listen(function (ResponseReceived $event) use (&$replies) {
        $replies[] = $event->response;
    });

    $selection = $connection->examine('Archive');
    $responses = $selection->responses();

    expect($replies)->toBe($responses->all());
    expect($selection->recent())->toBe(1);
    expect($selection->updates()->all())->toBe([$responses[3], $responses[4], $responses[5]]);
});

test('selection includes all mailbox updates when the server omits CLOSED', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* 2 EXISTS',
        '* 1 RECENT',
        '* OK [UIDVALIDITY 123] UIDs valid',
        '* FLAGS (\Seen)',
        'TAG2 OK SELECT completed',
    ]);
    $connection->connect('localhost');
    $connection->select('INBOX');

    $selection = $connection->select('Archive');

    expect($selection->updates()->all())->toBe([
        0 => $selection->responses()[0],
        1 => $selection->responses()[1],
        3 => $selection->responses()[3],
    ]);
});

test('listeners receive IDLE updates through DONE without consuming them', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '+ idling',
        '* 12 EXISTS',
        '* 3 EXPUNGE',
        'TAG2 OK IDLE completed',
    ]);
    $connection->connect('localhost');
    $connection->select('INBOX');

    $updates = [];
    $connection->listen(function (ResponseReceived $event) use (&$updates) {
        if ($event->response instanceof UntaggedResponse) {
            $updates[] = $event->response;
        }
    });

    $session = $connection->idle();
    $first = $session->responses()->current();
    $remaining = $session->finish();

    expect($updates)->toBe([$first, $remaining->first()]);
});
