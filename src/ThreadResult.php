<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\Responses\Data\ListData;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Enums\ImapResponseType;

/**
 * @see https://www.rfc-editor.org/rfc/rfc5256.html#section-4.2
 */
class ThreadResult
{
    protected UntaggedResponse $response;

    /**
     * Find the THREAD response among the server's replies.
     */
    public function __construct(protected ResponseCollection $responses)
    {
        $this->response = $responses->untagged(ImapResponseType::Thread)->firstOrFail();
    }

    /**
     * Get the conversations in the order returned by the server.
     *
     * @return list<ThreadNode>
     */
    public function threads(): array
    {
        return array_map($this->parseThread(...), $this->response->data());
    }

    /**
     * Get the matching THREAD response.
     */
    public function response(): UntaggedResponse
    {
        return $this->response;
    }

    /**
     * Get all server responses, including unsolicited updates.
     */
    public function responses(): ResponseCollection
    {
        return $this->responses;
    }

    /**
     * Build a conversation from a list of messages and their replies.
     */
    protected function parseThread(ListData $list): ThreadNode
    {
        $identifiers = $children = [];

        foreach ($list->tokens() as $token) {
            if ($token instanceof ListData) {
                $children[] = $this->parseThread($token);
            } else {
                $identifiers[] = (int) $token->value();
            }
        }

        // Consecutive identifiers form a chain, with nested replies belonging to the last message.
        while (count($identifiers) > 1) {
            $children = [new ThreadNode(array_pop($identifiers), $children)];
        }

        return new ThreadNode($identifiers[0] ?? null, $children);
    }
}
