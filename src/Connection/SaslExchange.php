<?php

namespace DirectoryTree\Imap\Connection;

use DirectoryTree\Imap\Capabilities;
use DirectoryTree\Imap\Connection\Responses\ContinuationResponse;
use DirectoryTree\Imap\Enums\ImapCommandName;
use Generator;
use SensitiveParameter;
use SensitiveParameterValue;

/**
 * @internal
 */
class SaslExchange
{
    /**
     * Keep the generator keys sequential across calls to respond().
     */
    protected int $challengeIndex = 0;

    /**
     * Start an exchange with an optional unencoded initial response.
     */
    public function __construct(
        protected string $mechanism,
        #[SensitiveParameter] protected ?string $initial,
    ) {}

    /**
     * Build the AUTHENTICATE command with an initial response when supported.
     */
    public function command(Capabilities $capabilities): ImapCommand
    {
        $tokens = [CommandArgumentFormatter::mechanism($this->mechanism)];

        if ($this->initial !== null && $capabilities->isSupported('SASL-IR')) {
            $tokens[] = $this->initial === '' ? '=' : base64_encode($this->initial);
            $this->initial = null;
        }

        return new ImapCommand(ImapCommandName::Authenticate, $tokens);
    }

    /**
     * Use the deferred initial response or yield the decoded challenge to the caller.
     *
     * @return Generator<int, string, string|SensitiveParameterValue|null, string>
     */
    public function respond(ContinuationResponse $response): Generator
    {
        if ($this->initial !== null) {
            $answer = $this->initial;
            $this->initial = null;
        } else {
            $answer = yield $this->challengeIndex++ => base64_decode($response->text() ?? '');
        }

        if ($answer instanceof SensitiveParameterValue) {
            $answer = $answer->getValue();
        }

        return $answer === null ? '*' : base64_encode($answer);
    }
}
