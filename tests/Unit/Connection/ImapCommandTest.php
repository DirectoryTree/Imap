<?php

use DirectoryTree\Imap\Connection\ImapCommand;
use DirectoryTree\Imap\Enums\ImapCommandName;
use DirectoryTree\Imap\Enums\ImapRedaction;
use DirectoryTree\Imap\Enums\ImapSessionState;

test('a built-in command supplies its name, arguments and session requirements', function () {
    $command = new ImapCommand(ImapCommandName::UidFetch, ['1:*', '(FLAGS)']);

    expect($command->name())->toBe('UID FETCH');
    expect($command->tokens())->toBe(['1:*', '(FLAGS)']);
    expect($command->redaction())->toBe(ImapRedaction::None);
    expect($command->isAllowedIn(ImapSessionState::Authenticated))->toBeFalse();
    expect($command->isAllowedIn(ImapSessionState::Selected))->toBeTrue();
});
