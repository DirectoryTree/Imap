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
    case UidCopy = 'UID COPY';
    case UidExpunge = 'UID EXPUNGE';
    case UidFetch = 'UID FETCH';
    case UidMove = 'UID MOVE';
    case UidSearch = 'UID SEARCH';
    case UidSort = 'UID SORT';
    case UidStore = 'UID STORE';
    case Unselect = 'UNSELECT';
    case Unsubscribe = 'UNSUBSCRIBE';

    /**
     * Determine whether the command carries credentials.
     */
    public function isSensitive(): bool
    {
        return $this === self::Login || $this === self::Authenticate;
    }
}
