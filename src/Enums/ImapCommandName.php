<?php

namespace DirectoryTree\Imap\Enums;

enum ImapCommandName: string
{
    case Append = 'APPEND';
    case Authenticate = 'AUTHENTICATE';
    case Capability = 'CAPABILITY';
    case Check = 'CHECK';
    case Close = 'CLOSE';
    case Copy = 'COPY';
    case Create = 'CREATE';
    case Delete = 'DELETE';
    case Enable = 'ENABLE';
    case Examine = 'EXAMINE';
    case Expunge = 'EXPUNGE';
    case Fetch = 'FETCH';
    case GetQuota = 'GETQUOTA';
    case GetQuotaRoot = 'GETQUOTAROOT';
    case Id = 'ID';
    case Idle = 'IDLE';
    case List = 'LIST';
    case Login = 'LOGIN';
    case Logout = 'LOGOUT';
    case Lsub = 'LSUB';
    case Move = 'MOVE';
    case Namespace = 'NAMESPACE';
    case Noop = 'NOOP';
    case Rename = 'RENAME';
    case Search = 'SEARCH';
    case Select = 'SELECT';
    case Sort = 'SORT';
    case StartTls = 'STARTTLS';
    case Status = 'STATUS';
    case Store = 'STORE';
    case Subscribe = 'SUBSCRIBE';
    case Thread = 'THREAD';
    case UidCopy = 'UID COPY';
    case UidExpunge = 'UID EXPUNGE';
    case UidFetch = 'UID FETCH';
    case UidMove = 'UID MOVE';
    case UidSearch = 'UID SEARCH';
    case UidSort = 'UID SORT';
    case UidStore = 'UID STORE';
    case UidThread = 'UID THREAD';
    case Unselect = 'UNSELECT';
    case Unsubscribe = 'UNSUBSCRIBE';

    /**
     * Determine whether the command can run in the given session state.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#section-6
     */
    public function isAllowedIn(ImapSessionState $state): bool
    {
        return match ($this) {
            self::Capability,
            self::Id,
            self::Logout,
            self::Noop => true,

            self::Authenticate,
            self::Login,
            self::StartTls => $state === ImapSessionState::NotAuthenticated,

            self::Enable => $state === ImapSessionState::Authenticated,

            self::Append,
            self::Create,
            self::Delete,
            self::Examine,
            self::GetQuota,
            self::GetQuotaRoot,
            self::Idle,
            self::List,
            self::Lsub,
            self::Namespace,
            self::Rename,
            self::Select,
            self::Status,
            self::Subscribe,
            self::Unsubscribe => $state !== ImapSessionState::NotAuthenticated,

            self::Check,
            self::Close,
            self::Copy,
            self::Expunge,
            self::Fetch,
            self::Move,
            self::Search,
            self::Sort,
            self::Store,
            self::Thread,
            self::UidCopy,
            self::UidExpunge,
            self::UidFetch,
            self::UidMove,
            self::UidSearch,
            self::UidSort,
            self::UidStore,
            self::UidThread,
            self::Unselect => $state === ImapSessionState::Selected,
        };
    }

    /**
     * Determine whether the command addresses messages by sequence number.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9586#section-3.2
     */
    public function usesSequenceNumbers(): bool
    {
        return match ($this) {
            self::Copy, self::Fetch, self::Move, self::Search, self::Sort, self::Store, self::Thread => true,
            default => false,
        };
    }

    /**
     * Get the command's redaction policy.
     */
    public function redaction(): ImapRedaction
    {
        return match ($this) {
            self::Login, self::Authenticate => ImapRedaction::Always,
            self::Append => ImapRedaction::Exceptions,
            default => ImapRedaction::None,
        };
    }
}
