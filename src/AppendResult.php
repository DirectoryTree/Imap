<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Connection\Responses\TaggedResponse;
use DirectoryTree\Imap\Enums\ImapResponseCode;

/**
 * @see https://datatracker.ietf.org/doc/html/rfc4315#section-3
 */
class AppendResult
{
    /**
     * Record the mailbox UID validity and message UID returned by APPEND, if available.
     */
    public function __construct(
        protected ?int $uidValidity = null,
        protected ?int $uid = null,
    ) {}

    /**
     * Create an append result from the tagged response.
     */
    public static function fromResponse(TaggedResponse $response): static
    {
        $code = $response->code();

        if (! $code?->is(ImapResponseCode::AppendUid)) {
            return new static;
        }

        return new static(
            uidValidity: (int) $code->tokenAt(1)->value(),
            uid: (int) $code->tokenAt(2)->value(),
        );
    }

    /**
     * Get the mailbox UID validity value.
     */
    public function uidValidity(): ?int
    {
        return $this->uidValidity;
    }

    /**
     * Get the appended message UID.
     */
    public function uid(): ?int
    {
        return $this->uid;
    }
}
