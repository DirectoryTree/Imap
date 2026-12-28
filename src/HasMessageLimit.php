<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Connection\Responses\Data\ResponseCodeData;
use DirectoryTree\Imap\Connection\Tokens\Number;
use DirectoryTree\Imap\Enums\ImapResponseCode;
use DirectoryTree\Imap\Enums\ImapResponseType;

trait HasMessageLimit
{
    /**
     * Determine if the server stopped processing messages at its limit.
     */
    public function isPartial(): bool
    {
        return $this->messageLimit() !== null;
    }

    /**
     * Get the message limit reported for this command.
     */
    public function messageLimit(): ?int
    {
        $limit = $this->messageLimitCode()?->tokenAt(1);

        return $limit instanceof Number ? (int) $limit->value : null;
    }

    /**
     * Get the lowest UID processed, even if it didn't match the search.
     */
    public function lowestProcessedUid(): ?int
    {
        $uid = $this->messageLimitCode()?->tokenAt(2);

        return $uid instanceof Number ? (int) $uid->value : null;
    }

    /**
     * Find the message limit in the command's replies.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9738#section-3.1
     */
    protected function messageLimitCode(): ?ResponseCodeData
    {
        $code = $this->responses->last()?->code();

        if ($code?->is(ImapResponseCode::MessageLimit)) {
            return $code;
        }

        // EXPUNGEISSUED takes the tagged response, so the limit arrives in an untagged NO.
        foreach ($this->responses->untagged(ImapResponseType::No) as $response) {
            if ($response->code()?->is(ImapResponseCode::MessageLimit)) {
                return $response->code();
            }
        }

        return null;
    }
}
