<?php

namespace DirectoryTree\Imap\Connection\Responses;

use DirectoryTree\Imap\Enums\ImapResponseCode;

class MessageResponseParser
{
    /**
     * Get the destination UID from a single-message COPYUID response.
     */
    public static function getUidFromCopy(TaggedResponse|UntaggedResponse $response): ?int
    {
        $code = $response->code();

        if (! $code?->is(ImapResponseCode::CopyUid)) {
            return null;
        }

        $uid = $code->tokenAt(3)?->value;

        return $uid && ctype_digit($uid) ? (int) $uid : null;
    }
}
