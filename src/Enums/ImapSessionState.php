<?php

namespace DirectoryTree\Imap\Enums;

use LogicException;

/**
 * @see https://www.rfc-editor.org/rfc/rfc9051#section-3
 */
enum ImapSessionState: string
{
    case NotAuthenticated = 'not authenticated';
    case Authenticated = 'authenticated';
    case Selected = 'selected';
    case Deselected = 'deselected';

    /**
     * Ensure the current session state allows the given command.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#section-6.3.1
     */
    public function assertAllowed(ImapCommandName $command): void
    {
        $allowed = match ($command) {
            ImapCommandName::Capability,
            ImapCommandName::Id,
            ImapCommandName::Logout,
            ImapCommandName::Noop => true,

            ImapCommandName::Authenticate,
            ImapCommandName::Login,
            ImapCommandName::StartTls => $this === self::NotAuthenticated,

            ImapCommandName::Enable => $this === self::Authenticated,

            ImapCommandName::Append,
            ImapCommandName::Create,
            ImapCommandName::Delete,
            ImapCommandName::Examine,
            ImapCommandName::GetQuota,
            ImapCommandName::GetQuotaRoot,
            ImapCommandName::Idle,
            ImapCommandName::List,
            ImapCommandName::Lsub,
            ImapCommandName::Namespace,
            ImapCommandName::Rename,
            ImapCommandName::Select,
            ImapCommandName::Status,
            ImapCommandName::Subscribe,
            ImapCommandName::Unsubscribe => $this !== self::NotAuthenticated,

            ImapCommandName::Check,
            ImapCommandName::Close,
            ImapCommandName::Copy,
            ImapCommandName::Expunge,
            ImapCommandName::Fetch,
            ImapCommandName::Move,
            ImapCommandName::Search,
            ImapCommandName::Sort,
            ImapCommandName::Store,
            ImapCommandName::UidCopy,
            ImapCommandName::UidExpunge,
            ImapCommandName::UidFetch,
            ImapCommandName::UidMove,
            ImapCommandName::UidSearch,
            ImapCommandName::UidSort,
            ImapCommandName::UidStore,
            ImapCommandName::Unselect => $this === self::Selected,
        };

        if (! $allowed) {
            throw new LogicException("Cannot issue $command->value in the $this->value state.");
        }
    }

    /**
     * Get the session state after the command succeeds or fails.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#section-6.3.2
     */
    public function after(ImapCommandName $command, bool $successful): self
    {
        return match ($command) {
            ImapCommandName::Login, ImapCommandName::Authenticate => $successful ? self::Authenticated : $this,
            ImapCommandName::Select, ImapCommandName::Examine => $successful ? self::Selected : self::Deselected,
            ImapCommandName::Close, ImapCommandName::Unselect => $successful ? self::Deselected : $this,
            default => $this,
        };
    }
}
