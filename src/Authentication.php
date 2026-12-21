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

        $sent = $initial && $response !== null;

        $exchange = $this->connection->authenticate(
            $this->authenticator->mechanism(),
            $sent ? $response : null,
        );

        while ($exchange->valid()) {
            $challenge = $exchange->current();

            try {
                if (! $sent && $response !== null) {
                    $answer = $response;
                    $sent = true;
                } else {
                    $answer = $this->authenticator->respond($challenge);
                }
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
