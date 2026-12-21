<?php

namespace DirectoryTree\Imap\Enums;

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
