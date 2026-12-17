<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Collections\VanishedCollection;
use DirectoryTree\Imap\Connection\Responses\Data\ListData;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Support\MessageSetMatcher;
use DirectoryTree\Imap\Support\SequenceSet;
use Illuminate\Support\LazyCollection;

class Vanished
{
    /**
     * Constructor.
     */
    public function __construct(
        protected string $uids,
        protected bool $earlier = false,
    ) {}

    /**
     * Create vanished message data from an IMAP VANISHED response.
     */
    public static function fromResponse(UntaggedResponse $response): static
    {
        $data = $response->tokenAt(2);
        $earlier = $data instanceof ListData
            && strtoupper((string) ($data->values()[0] ?? '')) === 'EARLIER';
        $sequenceSet = $response->tokenAt($earlier ? 3 : 2);

        return new static($sequenceSet->value, $earlier);
    }

    /**
     * Parse vanished responses from a collection of raw IMAP responses.
     */
    public static function collect(ResponseCollection $responses): VanishedCollection
    {
        return new VanishedCollection(
            $responses->vanished()
                ->map(fn (UntaggedResponse $response) => static::fromResponse($response))
                ->values()
        );
    }

    /**
     * Filter UIDs, intersecting compact server ranges before expanding them.
     */
    public function forMessageSet(MessageSetMatcher $matcher): static
    {
        return new static($matcher->intersect($this->uids), $this->earlier);
    }

    /**
     * Get the vanished message UIDs.
     *
     * @return LazyCollection<int, int>
     */
    public function uids(): LazyCollection
    {
        return SequenceSet::parse($this->uids);
    }

    /**
     * Determine if the messages vanished before the requested checkpoint.
     */
    public function earlier(): bool
    {
        return $this->earlier;
    }
}
