<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\Responses\Data\ListData;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Enums\ImapResponseCode;
use DirectoryTree\Imap\Enums\ImapResponseType;

class SelectionResult
{
    /**
     * Record the mailbox status, changes and server replies from SELECT or EXAMINE.
     */
    public function __construct(
        protected ?int $exists = null,
        protected ?int $recent = null,
        protected ?int $uidValidity = null,
        protected ?int $uidNext = null,
        protected ?int $highestModSequence = null,
        protected array $permanentFlags = [],
        protected FetchResult $changes = new FetchResult,
        protected ResponseCollection $responses = new ResponseCollection,
    ) {}

    /**
     * Create a selection result from IMAP responses.
     */
    public static function fromResponses(ResponseCollection $responses): static
    {
        $current = static::forSelectedFolder($responses);

        $exists = null;
        $recent = null;
        $uidValidity = null;
        $uidNext = null;
        $highestModSequence = null;
        $permanentFlags = [];

        foreach ($current->untagged() as $response) {
            match ($response->name()) {
                ImapResponseType::Exists->value => $exists = $response->number(),
                ImapResponseType::Recent->value => $recent = $response->number(),
                default => null,
            };

            if (! $code = $response->code()) {
                continue;
            }

            $value = $code->tokenAt(1);

            match ($code->name()) {
                ImapResponseCode::NoModSeq->value => $highestModSequence = null,
                ImapResponseCode::UidNext->value => $uidNext = (int) $value->value(),
                ImapResponseCode::UidValidity->value => $uidValidity = (int) $value->value(),
                ImapResponseCode::HighestModSeq->value => $highestModSequence = (int) $value->value(),
                ImapResponseCode::PermanentFlags->value => $permanentFlags = $value instanceof ListData
                    ? $value->values()
                    : [],
                default => null,
            };
        }

        return new static(
            exists: $exists,
            recent: $recent,
            uidValidity: $uidValidity,
            uidNext: $uidNext,
            highestModSequence: $highestModSequence,
            permanentFlags: $permanentFlags,
            changes: FetchResult::fromResponses($current),
            responses: $responses,
        );
    }

    /**
     * Get the responses for the selected folder, starting after the CLOSED marker if present.
     *
     * @see https://www.rfc-editor.org/rfc/rfc7162#section-3.2.11
     */
    protected static function forSelectedFolder(ResponseCollection $responses): ResponseCollection
    {
        $offset = 0;

        foreach ($responses as $response) {
            $offset++;

            if ($response instanceof UntaggedResponse
                && $response->isOk()
                && $response->code()?->is(ImapResponseCode::Closed)) {
                return new ResponseCollection(array_slice($responses->all(), $offset));
            }
        }

        return $responses;
    }

    /**
     * Get the number of messages in the folder.
     */
    public function exists(): ?int
    {
        return $this->exists;
    }

    /**
     * Get the number of messages with the recent flag.
     */
    public function recent(): ?int
    {
        return $this->recent;
    }

    /**
     * Get the folder UID validity value.
     */
    public function uidValidity(): ?int
    {
        return $this->uidValidity;
    }

    /**
     * Get the predicted next message UID.
     */
    public function uidNext(): ?int
    {
        return $this->uidNext;
    }

    /**
     * Get the highest modification sequence in the folder.
     */
    public function highestModSequence(): ?int
    {
        return $this->highestModSequence;
    }

    /**
     * Get the flags that can be permanently changed.
     */
    public function permanentFlags(): array
    {
        return $this->permanentFlags;
    }

    /**
     * Determine if the folder supports persistent modification sequences.
     */
    public function supportsModSequences(): bool
    {
        return ! is_null($this->highestModSequence);
    }

    /**
     * Get the changes and responses for the selected folder only.
     */
    public function changes(): FetchResult
    {
        return $this->changes;
    }

    /**
     * Get mailbox updates for the newly selected folder in arrival order.
     *
     * @return ResponseCollection<array-key, UntaggedResponse>
     */
    public function updates(): ResponseCollection
    {
        return $this->changes->responses()->untagged(
            ImapResponseType::Exists,
            ImapResponseType::Recent,
            ImapResponseType::Expunge,
            ImapResponseType::Flags,
            ImapResponseType::Vanished,
            ...ImapResponseType::FETCHES,
        );
    }

    /**
     * Get all raw IMAP responses, including updates for the previous folder.
     */
    public function responses(): ResponseCollection
    {
        return $this->responses;
    }
}
