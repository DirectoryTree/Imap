<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\Responses\Data\ResponseCodeData;
use DirectoryTree\Imap\Connection\Tokens\Number;
use DirectoryTree\Imap\Enums\ImapResponseCode;
use DirectoryTree\Imap\Enums\ImapResponseType;

trait HasMessageLimit
{
    /**
     * Get the server responses for this command.
     */
    abstract public function responses(): ResponseCollection;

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

        return $limit instanceof Number ? (int) $limit->value() : null;
    }

    /**
     * Get the lowest UID processed by the server, if reported.
     */
    public function lowestProcessedUid(): ?int
    {
        $uid = $this->messageLimitCode()?->tokenAt(2);

        return $uid instanceof Number ? (int) $uid->value() : null;
    }

    /**
     * Find the message limit in the command's replies.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9738#section-3.1
     */
    protected function messageLimitCode(): ?ResponseCodeData
    {
        $responses = $this->responses();

        $code = $responses->last()?->code();

        if ($code?->is(ImapResponseCode::MessageLimit)) {
            return $code;
        }

        // With EXPUNGEISSUED, the server reports the limit separately in an untagged NO.
        foreach ($responses->untagged(ImapResponseType::No) as $response) {
            $code = $response->code();

            if ($code?->is(ImapResponseCode::MessageLimit)) {
                return $code;
            }
        }

        return null;
    }
}
