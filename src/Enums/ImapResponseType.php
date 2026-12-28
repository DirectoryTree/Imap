<?php

namespace DirectoryTree\Imap\Enums;

enum ImapResponseType: string
{
    case Bad = 'BAD';
    case Bye = 'BYE';
    case Capability = 'CAPABILITY';
    case Enabled = 'ENABLED';
    case ESearch = 'ESEARCH';
    case Exists = 'EXISTS';
    case Expunge = 'EXPUNGE';
    case Fetch = 'FETCH';
    case Flags = 'FLAGS';
    case Id = 'ID';
    case List = 'LIST';
    case Lsub = 'LSUB';
    case Namespace = 'NAMESPACE';
    case No = 'NO';
    case Ok = 'OK';
    case PreAuth = 'PREAUTH';
    case Quota = 'QUOTA';
    case QuotaRoot = 'QUOTAROOT';
    case Recent = 'RECENT';
    case Search = 'SEARCH';
    case Sort = 'SORT';
    case Status = 'STATUS';
    case Thread = 'THREAD';
    case UidFetch = 'UIDFETCH';
    case Vanished = 'VANISHED';

    /**
     * The response names that introduce a list of message attributes.
     */
    public const FETCHES = [self::Fetch->value, self::UidFetch->value];

    /**
     * Get the uppercase response name, including names introduced by extensions.
     */
    public static function normalize(self|string $type): string
    {
        return $type instanceof self ? $type->value : strtoupper($type);
    }

    /**
     * Determine whether this response introduces status text.
     */
    public function hasStatusText(): bool
    {
        return in_array($this, [self::Ok, self::No, self::Bad, self::PreAuth, self::Bye], true);
    }
}
