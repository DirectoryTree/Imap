<?php

namespace DirectoryTree\Imap;

use DirectoryTree\Imap\Connection\ConnectionInterface;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;
use SensitiveParameterValue;
use Throwable;

class Authentication
{
    /**
     * Configure a SASL exchange for the given connection and authenticator.
     */
    public function __construct(
        protected ConnectionInterface $connection,
        protected AuthenticatorInterface $authenticator,
    ) {}

    /**
     * Complete the SASL exchange using the configured authenticator.
     */
    public function authenticate(bool $initial = false): TaggedResponse
    {
        $response = $this->authenticator->initial();

        $exchange = $this->connection->authenticate(
            $this->authenticator->mechanism(),
            $initial ? $response : null,
        );

        if (! $initial && $response !== null && $exchange->valid()) {
            $exchange->send(new SensitiveParameterValue($response));
        }

        while ($exchange->valid()) {
            try {
                $answer = $this->authenticator->respond($exchange->current());
            } catch (Throwable $e) {
                $this->connection->disconnect();

                throw $e;
            }

            // Generator::send() would otherwise expose the reply in exception traces.
            $exchange->send($answer === null ? null : new SensitiveParameterValue($answer));
        }

        return $exchange->getReturn();
    }
}
