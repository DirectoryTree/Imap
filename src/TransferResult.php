<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\Responses\MessageResponseParser;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Enums\ImapResponseCode;
use DirectoryTree\Imap\Enums\ImapResponseType;
use DirectoryTree\Imap\Exceptions\ImapResponseException;
use Generator;

class TransferResult
{
    use HasMessageLimit;

    /**
     * Record the completion and server replies for a COPY or MOVE command.
     */
    public function __construct(
        protected TaggedResponse $response,
        protected ResponseCollection $responses,
    ) {}

    /**
     * Get the destination UID for a single copied or moved message.
     *
     * @see https://www.rfc-editor.org/rfc/rfc6851#section-4.3
     */
    public function uid(): ?int
    {
        $response = $this->copyUidResponse();

        return $response ? MessageResponseParser::getUidFromCopy($response) : null;
    }

    /**
     * Get the UID validity of the destination mailbox, if reported.
     */
    public function uidValidity(): ?int
    {
        $validity = $this->copyUidResponse()?->code()->tokenAt(1);

        return $validity ? (int) $validity->value : null;
    }

    /**
     * Yield destination UIDs keyed by source UID in the order the messages were copied.
     *
     * @return Generator<int, int>
     *
     * @see https://www.rfc-editor.org/rfc/rfc4315#section-3
     */
    public function uidMap(): Generator
    {
        if (! $code = $this->copyUidResponse()?->code()) {
            return;
        }

        $sources = $this->copyUids($code->tokenAt(2)->value);
        $destinations = $this->copyUids($code->tokenAt(3)->value);

        foreach ($sources as $source) {
            if (! $destinations->valid()) {
                throw new ImapResponseException('Missing destination UID in COPYUID response.');
            }

            yield $source => $destinations->current();

            $destinations->next();
        }

        if ($destinations->valid()) {
            throw new ImapResponseException('Missing source UID in COPYUID response.');
        }
    }

    /**
     * Get the tagged response that completed the COPY or MOVE command.
     */
    public function response(): TaggedResponse
    {
        return $this->response;
    }

    /**
     * Get the raw IMAP responses.
     */
    public function responses(): ResponseCollection
    {
        return $this->responses;
    }

    /**
     * Expand each COPYUID range in ascending order while preserving the order of the groups.
     *
     * @return Generator<int, int>
     */
    protected function copyUids(string $set): Generator
    {
        foreach (explode(',', $set) as $sequence) {
            $bounds = array_map('intval', explode(':', $sequence, 2));
            $end = max($bounds);

            for ($uid = min($bounds); $uid <= $end; $uid++) {
                yield $uid;
            }
        }
    }

    /**
     * Find the COPYUID response, which may arrive before MOVE completes.
     *
     * @see https://www.rfc-editor.org/rfc/rfc6851#section-4.3
     */
    protected function copyUidResponse(): TaggedResponse|UntaggedResponse|null
    {
        if ($this->response->code()?->is(ImapResponseCode::CopyUid)) {
            return $this->response;
        }

        return $this->responses->untagged(ImapResponseType::Ok)->first(
            fn (UntaggedResponse $response) => $response->code()?->is(ImapResponseCode::CopyUid)
        );
    }
}
