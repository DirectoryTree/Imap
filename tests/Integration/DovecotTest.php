<?php

use DirectoryTree\Imap\Connection\CommandInterface;
use DirectoryTree\Imap\Connection\Events\ResponseReceived;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Enums\ImapRedaction;
use DirectoryTree\Imap\Enums\ImapSessionState;
use DirectoryTree\Imap\Enums\ImapSortKey;
use DirectoryTree\Imap\ImapSort;
use DirectoryTree\Imap\ImapSortCriterion;
use DirectoryTree\Imap\Selection\CondStore;
use DirectoryTree\Imap\Selection\QuickResync;

class NotifyArchive implements CommandInterface
{
    public function __construct(protected string $archive) {}

    public function name(): string
    {
        return 'NOTIFY';
    }

    public function tokens(): array
    {
        return ['SET', '(mailboxes "'.$this->archive.'" (MessageNew MessageExpunge))'];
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

test('status returns the count for the requested mailbox during an Archive update', function () {
    $connection = connection();
    $archive = mailbox('Archive');
    $spare = mailbox('Spare');

    $connection->custom(new NotifyArchive($archive));

    $counts = [];

    $connection->listen(function (ResponseReceived $event) use (&$counts) {
        $response = $event->response;

        if ($response instanceof UntaggedResponse && $response->is('STATUS')) {
            [$mailbox, $items] = $response->data();
            $counts[$mailbox->value] = $items->toKeyValuePairs()['messages'];
        }
    });

    $writer = connection();
    $writer->append($archive, "Subject: Archived\r\n\r\nTest message.\r\n");

    // Dovecot delivers mailbox notifications asynchronously.
    $deadline = microtime(true) + 5;

    do {
        usleep(100000);
        $status = $connection->status($spare, ['MESSAGES']);
    } while (! isset($counts[$archive]) && microtime(true) < $deadline);

    [$mailbox, $items] = $status->data();

    expect($counts)->toHaveKey($archive, '1')
        ->and($mailbox->value)->toBe($spare)
        ->and($items->toKeyValuePairs()['messages'])->toBe('0');
});

test('fetch keeps a new message even when its lazy preview is unavailable', function () {
    $connection = connection();
    $folder = mailbox();

    $uid = $connection->append($folder, "Subject: Preview\r\n\r\nHello from Dovecot.\r\n")->uid();
    $connection->select($folder);

    $message = $connection->fetch($uid, ['FLAGS', 'PREVIEW (LAZY)'])->messages()->find($uid);

    expect($message)->not->toBeNull()
        ->and($message->has('FLAGS'))->toBeTrue()
        ->and($message->has('PREVIEW'))->toBeTrue()
        ->and($message->get('PREVIEW'))->toBeIn([null, 'Hello from Dovecot.']);
});

test('QRESYNC returns changed flags and vanished UIDs after reconnecting', function () {
    $connection = connection();
    $folder = mailbox();
    $archive = mailbox('Archive');

    foreach (['First', 'Second', 'Third'] as $subject) {
        $connection->append($folder, "Subject: $subject\r\n\r\nTest message.\r\n");
    }

    $checkpoint = $connection->select($folder, new CondStore);
    $uids = $connection->search(['ALL'])->identifiers()->all();

    $connection->store($uids[0], '\Flagged');
    $connection->move($uids[2], $archive);
    $connection->logout();

    $connection = connection();
    $connection->enable('QRESYNC');

    $reopened = $connection->select($folder, new QuickResync(
        uidValidity: $checkpoint->uidValidity(),
        highestModSequence: $checkpoint->highestModSequence(),
        knownUids: $uids,
    ));

    $changes = $reopened->changes();

    expect($reopened->uidValidity())->toBe($checkpoint->uidValidity())
        ->and($changes->messages()->find($uids[0])->flags())->toContain('\Flagged')
        ->and($changes->vanishedUids()->all())->toBe([$uids[2]])
        ->and($changes->vanished()->first()->earlier())->toBeTrue();
});

test('extended sort returns the count and UIDs in subject order', function () {
    $connection = connection();
    $folder = mailbox();

    $second = $connection->append($folder, "Subject: Bravo\r\n\r\nTest message.\r\n")->uid();
    $first = $connection->append($folder, "Subject: Alpha\r\n\r\nTest message.\r\n")->uid();
    $connection->select($folder);

    $sort = new ImapSort(new ImapSortCriterion(ImapSortKey::Subject));
    $result = $connection->sort($sort, ['ALL'], return: ['COUNT', 'ALL']);

    expect($result->count())->toBe(2)
        ->and($result->identifiers()->all())->toBe([$first, $second]);
});
