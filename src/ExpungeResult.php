<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Collections\VanishedCollection;
use DirectoryTree\Imap\Enums\ImapResponseType;

class ExpungeResult
{
    use HasMessageLimit;

    /**
     * Record expunged sequence numbers, vanished UIDs and the original replies.
     *
     * @param  list<int>  $sequenceNumbers
     */
    public function __construct(
        protected array $sequenceNumbers = [],
        protected VanishedCollection $vanished = new VanishedCollection,
        protected ResponseCollection $responses = new ResponseCollection,
    ) {}

    /**
     * Collect removal identifiers without mixing sequence numbers and UIDs.
     */
    public static function fromResponses(ResponseCollection $responses): static
    {
        $numbers = [];

        foreach ($responses->untagged(ImapResponseType::Expunge) as $response) {
            if (($number = $response->number()) !== null) {
                $numbers[] = $number;
            }
        }

        return new static($numbers, Vanished::collect($responses), $responses);
    }

    /**
     * Get expunged sequence numbers in server order, including repeated positions.
     *
     * @return list<int>
     */
    public function sequenceNumbers(): array
    {
        return $this->sequenceNumbers;
    }

    /**
     * Get the vanished UID groups reported by QRESYNC or UIDONLY.
     */
    public function vanished(): VanishedCollection
    {
        return $this->vanished;
    }

    /**
     * Get unique vanished UIDs without mixing them with sequence numbers.
     */
    public function vanishedUids(): Identifiers
    {
        return $this->vanished->uids();
    }

    /**
     * Get the raw server responses, including unsolicited updates.
     */
    public function responses(): ResponseCollection
    {
        return $this->responses;
    }
}
