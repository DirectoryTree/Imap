<?php

namespace DirectoryTree\Imap\Connection;

use Closure;
use DateTimeInterface;
use DirectoryTree\Imap\AppendResult;
use DirectoryTree\Imap\Capabilities;
use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\Events\ResponseReceived;
use DirectoryTree\Imap\Connection\Loggers\LoggerInterface;
use DirectoryTree\Imap\Connection\Responses\ContinuationResponse;
use DirectoryTree\Imap\Connection\Responses\Response;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Streams\StreamInterface;
use DirectoryTree\Imap\Connection\Tokens\Token;
use DirectoryTree\Imap\Enums\ImapAuthMechanism;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Enums\ImapResponseCode;
use DirectoryTree\Imap\Enums\ImapResponseType;
use DirectoryTree\Imap\Exceptions\Exception as ImapException;
use DirectoryTree\Imap\Exceptions\ImapCapabilityException;
use DirectoryTree\Imap\Exceptions\ImapCommandException;
use DirectoryTree\Imap\Exceptions\ImapConnectionClosedException;
use DirectoryTree\Imap\Exceptions\ImapConnectionFailedException;
use DirectoryTree\Imap\Exceptions\ImapConnectionTimedOutException;
use DirectoryTree\Imap\Exceptions\ImapResponseException;
use DirectoryTree\Imap\Exceptions\ImapStreamException;
use DirectoryTree\Imap\ExpungeResult;
use DirectoryTree\Imap\Fetch\ModifierInterface as FetchModifierInterface;
use DirectoryTree\Imap\FetchedResponse;
use DirectoryTree\Imap\FetchResult;
use DirectoryTree\Imap\ImapSort;
use DirectoryTree\Imap\SearchResult;
use DirectoryTree\Imap\Selection\OptionInterface;
use DirectoryTree\Imap\SelectionResult;
use DirectoryTree\Imap\Store\ModifierInterface as StoreModifierInterface;
use DirectoryTree\Imap\StoreResult;
use DirectoryTree\Imap\Support\SequenceSet;
use DirectoryTree\Imap\TransferResult;
use Generator;
use InvalidArgumentException;
use LogicException;
use SensitiveParameter;
use SensitiveParameterValue;
use Throwable;

class ImapConnection implements ConnectionInterface
{
    /**
     * Sequence number used to generate unique command tags.
     */
    protected int $sequence = 0;

    /**
     * The advertised and enabled capabilities for the current session.
     */
    protected Capabilities $capabilities;

    /**
     * The result instance.
     */
    protected ?ImapCommandResult $result = null;

    /**
     * The current IDLE session open on the connection.
     */
    protected ?IdleSession $idle = null;

    /**
     * The parser instance.
     */
    protected ?ImapParser $parser = null;

    /**
     * Listeners for incoming responses.
     *
     * @var list<Closure(ResponseReceived): void>
     */
    protected array $listeners = [];

    /**
     * Whether listeners are handling a response on this connection.
     */
    protected bool $dispatching = false;

    /**
     * Create an IMAP connection using the given stream and optional logger.
     */
    public function __construct(
        protected StreamInterface $stream,
        protected ?LoggerInterface $logger = null,
    ) {
        $this->capabilities = Capabilities::unknown();
    }

    /**
     * Create a new connection with a fake stream.
     */
    public static function fake(array $responses = []): FakeConnection
    {
        return new FakeConnection($responses);
    }

    /**
     * Tear down the connection.
     */
    public function __destruct()
    {
        if (! $this->connected()) {
            return;
        }

        try {
            @$this->logout();
        } catch (Throwable) {
            // Implicit logout must not interrupt application shutdown.
        }
    }

    /**
     * {@inheritDoc}
     */
    public function connect(string $host, ?int $port = null, #[SensitiveParameter] array $options = []): UntaggedResponse
    {
        $transport = strtolower($options['encryption'] ?? '') ?: 'tcp';

        if (in_array($transport, ['ssl', 'tls'])) {
            $port ??= 993;
        } else {
            $port ??= 143;
        }

        $this->capabilities = Capabilities::unknown();
        $this->result = null;

        $this->setParser(
            $this->newParser($this->stream),
        );

        $this->stream->open(
            $transport === 'starttls' ? 'tcp' : $transport,
            $host,
            $port,
            $options['timeout'] ?? 30,
            $this->getSocketOptions($transport, $options),
        );

        $greeting = $this->assertNextResponse(
            fn (Response $response) => $response instanceof UntaggedResponse,
            fn (UntaggedResponse $response) => $response->isOk() || $response->is(ImapResponseType::PreAuth),
            fn () => new ImapConnectionFailedException("Connection to $host:$port failed"),
        );

        if ($transport === 'starttls') {
            if ($greeting->is(ImapResponseType::PreAuth)) {
                $this->disconnect();

                throw new ImapConnectionFailedException('Cannot issue STARTTLS after a PREAUTH greeting.');
            }

            $this->startTls();
        }

        return $greeting;
    }

    /**
     * Build the socket options for the given transport, TLS settings and proxy.
     *
     * @param  'ssl'|'tls'|'starttls'|'tcp'  $transport
     */
    protected function getSocketOptions(string $transport, #[SensitiveParameter] array $options = []): array
    {
        $socketOptions = [];

        $key = match ($transport) {
            'ssl', 'tls' => 'ssl',
            'starttls', 'tcp' => 'tcp',
        };

        if ($tlsOptions = $this->getTlsOptions($transport, $options)) {
            $socketOptions['ssl'] = $tlsOptions;
        }

        if ($proxyOptions = $this->getProxyOptions($options['proxy'] ?? [])) {
            $socketOptions[$key] = array_replace($socketOptions[$key] ?? [], $proxyOptions);
        }

        return $socketOptions;
    }

    /**
     * Get the TLS stream options for the given transport.
     */
    protected function getTlsOptions(string $transport, #[SensitiveParameter] array $options): array
    {
        $tls = $options['tls'] ?? [];

        if ($transport !== 'tcp') {
            $validateCert = $options['validate_cert'] ?? true;

            return [
                'verify_peer' => $validateCert,
                'verify_peer_name' => $validateCert,
                ...$tls,
            ];
        }

        if ($tls) {
            throw new InvalidArgumentException('TLS options require an encrypted connection.');
        }

        return [];
    }

    /**
     * Get the socket options for the configured proxy.
     */
    protected function getProxyOptions(array $proxy): array
    {
        if (! isset($proxy['socket'])) {
            return [];
        }

        $options = [
            'proxy' => $proxy['socket'],
            'request_fulluri' => $proxy['request_fulluri'] ?? false,
        ];

        if (isset($proxy['username'])) {
            $auth = base64_encode($proxy['username'].':'.$proxy['password']);

            $options['header'] = ["Proxy-Authorization: Basic $auth"];
        }

        return $options;
    }

    /**
     * {@inheritDoc}
     */
    public function disconnect(): void
    {
        $this->capabilities = Capabilities::unknown();
        $this->idle?->invalidate();
        $this->idle = null;

        if ($this->connected()) {
            $this->stream->close();
        }
    }

    /**
     * {@inheritDoc}
     */
    public function connected(): bool
    {
        return $this->stream->opened();
    }

    /**
     * Require an open connection, preserving the server's reason for closing it.
     */
    protected function assertConnected(): void
    {
        if (! $this->connected()) {
            $bye = $this->result?->responses()->untagged(ImapResponseType::Bye)->first();

            throw new ImapConnectionClosedException($bye ? (string) $bye : 'The IMAP connection is closed.');
        }
    }

    /**
     * Determine whether the stream is encrypted with TLS.
     */
    protected function encrypted(): bool
    {
        return ! empty($this->stream->meta()['crypto']['protocol']);
    }

    /**
     * {@inheritDoc}
     */
    public function listen(Closure $listener): static
    {
        $this->listeners[] = $listener;

        return $this;
    }

    /**
     * Dispatch the event to all registered listeners.
     */
    protected function dispatch(ResponseReceived $event): void
    {
        $this->dispatching = true;

        try {
            foreach ($this->listeners as $listener) {
                $listener($event);
            }
        } finally {
            $this->dispatching = false;
        }
    }

    /**
     * {@inheritDoc}
     */
    public function login(#[SensitiveParameter] string $user, #[SensitiveParameter] string $password): TaggedResponse
    {
        $this->assertConnected();

        if (! $this->encrypted()) {
            throw new LogicException('LOGIN requires a TLS connection.');
        }

        $this->assertLoginEnabled();

        $response = $this->execute('LOGIN', CommandArgumentFormatter::literal([$user, $password]));

        $this->capabilities = Capabilities::fromResponse($response);

        return $response;
    }

    /**
     * Ensure the server still permits LOGIN before sending credentials.
     */
    protected function assertLoginEnabled(): void
    {
        if ($this->capabilities()->isAdvertised('LOGINDISABLED')) {
            throw new ImapCapabilityException('The IMAP server has disabled LOGIN (LOGINDISABLED).');
        }
    }

    /**
     * {@inheritDoc}
     */
    public function logout(): void
    {
        if (! $this->connected()) {
            return;
        }

        try {
            $this->execute('LOGOUT');
        } finally {
            $this->disconnect();
        }
    }

    /**
     * {@inheritDoc}
     */
    public function authenticate(string $mechanism, #[SensitiveParameter] ?string $initial = null): Generator
    {
        $this->assertConnected();

        $requiresTls = in_array($mechanism, [
            ImapAuthMechanism::External->value,
            ImapAuthMechanism::Plain->value,
        ], true);

        if ($requiresTls && ! $this->encrypted()) {
            throw new LogicException("$mechanism authentication requires a TLS connection.");
        }

        $tokens = [CommandArgumentFormatter::mechanism($mechanism)];

        if ($initial !== null) {
            $tokens[] = $initial === '' ? '=' : base64_encode($initial);
        }

        $command = $this->send('AUTHENTICATE', $tokens);

        try {
            while (true) {
                $response = $this->nextResponse(fn (Response $response) => (
                    $response instanceof ContinuationResponse
                    || ($response instanceof TaggedResponse && $response->tag()->is($command->tag()))
                ));

                if ($response instanceof TaggedResponse) {
                    break;
                }

                $answer = yield base64_decode(trim(substr((string) $response, 1)));

                if (! $this->connected() || ! $this->result?->isPending($command)) {
                    throw new ImapConnectionClosedException('The authentication exchange is no longer active.');
                }

                if ($answer instanceof SensitiveParameterValue) {
                    $answer = $answer->getValue();
                }

                $this->write($answer === null ? '*' : base64_encode($answer), sensitive: true);
            }
        } finally {
            $this->disconnectIfPending($command);
        }

        if (! $response->successful()) {
            throw ImapCommandException::make($command, $response);
        }

        $this->capabilities = Capabilities::fromResponse($response);

        return $response;
    }

    /**
     * {@inheritDoc}
     */
    public function startTls(): void
    {
        $this->execute('STARTTLS');

        $this->assertConnected();

        if ($this->stream->setCrypto(true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
            $this->disconnect();

            throw new ImapConnectionFailedException('Unable to establish TLS encryption.');
        }

        $this->capabilities = Capabilities::unknown();
    }

    /**
     * {@inheritDoc}
     */
    public function enable(string ...$capabilities): ResponseCollection
    {
        if (! $capabilities) {
            throw new InvalidArgumentException('At least one capability is required.');
        }

        $this->execute('ENABLE', CommandArgumentFormatter::atoms($capabilities));

        return $this->result->responses()->untagged(ImapResponseType::Enabled);
    }

    /**
     * {@inheritDoc}
     */
    public function select(string $folder = 'INBOX', OptionInterface ...$options): SelectionResult
    {
        return $this->examineOrSelect('SELECT', $folder, $options);
    }

    /**
     * {@inheritDoc}
     */
    public function examine(string $folder = 'INBOX', OptionInterface ...$options): SelectionResult
    {
        return $this->examineOrSelect('EXAMINE', $folder, $options);
    }

    /**
     * Open the mailbox with SELECT or EXAMINE and return the selection result.
     */
    protected function examineOrSelect(string $command = 'EXAMINE', string $folder = 'INBOX', array $options = []): SelectionResult
    {
        $tokens = [CommandArgumentFormatter::literal($folder)];

        if ($options) {
            $tokens[] = CommandArgumentFormatter::list(array_map(
                fn (OptionInterface $option) => $option->toImap(),
                $options,
            ));
        }

        $this->execute($command, $tokens);

        return SelectionResult::fromResponses($this->result->responses());
    }

    /**
     * {@inheritDoc}
     */
    public function check(): TaggedResponse
    {
        return $this->execute('CHECK');
    }

    /**
     * {@inheritDoc}
     */
    public function close(): TaggedResponse
    {
        return $this->execute('CLOSE');
    }

    /**
     * {@inheritDoc}
     */
    public function unselect(): TaggedResponse
    {
        return $this->execute('UNSELECT');
    }

    /**
     * {@inheritDoc}
     */
    public function status(string $folder = 'INBOX', array $items = ['MESSAGES', 'UNSEEN', 'UIDNEXT', 'UIDVALIDITY']): UntaggedResponse
    {
        if (! $items) {
            throw new InvalidArgumentException('At least one status item is required.');
        }

        $this->execute('STATUS', [
            CommandArgumentFormatter::literal($folder),
            CommandArgumentFormatter::list(CommandArgumentFormatter::atoms($items)),
        ]);

        return $this->result->responses()->untagged(ImapResponseType::Status)->firstOrFail();
    }

    /**
     * {@inheritDoc}
     */
    public function create(string $folder): ResponseCollection
    {
        $this->execute('CREATE', [CommandArgumentFormatter::literal($folder)]);

        return $this->result->responses()->untagged(ImapResponseType::List);
    }

    /**
     * {@inheritDoc}
     */
    public function delete(string $folder): TaggedResponse
    {
        return $this->execute('DELETE', [CommandArgumentFormatter::literal($folder)]);
    }

    /**
     * {@inheritDoc}
     */
    public function rename(string $oldPath, string $newPath): TaggedResponse
    {
        return $this->execute('RENAME', CommandArgumentFormatter::literal([$oldPath, $newPath]));
    }

    /**
     * {@inheritDoc}
     */
    public function subscribe(string $folder): TaggedResponse
    {
        return $this->execute('SUBSCRIBE', [CommandArgumentFormatter::literal($folder)]);
    }

    /**
     * {@inheritDoc}
     */
    public function unsubscribe(string $folder): TaggedResponse
    {
        return $this->execute('UNSUBSCRIBE', [CommandArgumentFormatter::literal($folder)]);
    }

    /**
     * {@inheritDoc}
     */
    public function getQuota(string $root): UntaggedResponse
    {
        $this->execute('GETQUOTA', [CommandArgumentFormatter::literal($root)]);

        return $this->result->responses()->untagged(ImapResponseType::Quota)->firstOrFail();
    }

    /**
     * {@inheritDoc}
     */
    public function getQuotaRoot(string $mailbox): ResponseCollection
    {
        $this->execute('GETQUOTAROOT', [CommandArgumentFormatter::literal($mailbox)]);

        return $this->result->responses()->untagged(ImapResponseType::QuotaRoot, ImapResponseType::Quota);
    }

    /**
     * {@inheritDoc}
     */
    public function list(string $reference = '', array|string $pattern = '*', array $selection = [], array $return = []): ResponseCollection
    {
        if ($pattern === []) {
            throw new InvalidArgumentException('At least one mailbox pattern is required.');
        }

        $tokens = $selection ? [CommandArgumentFormatter::list(CommandArgumentFormatter::atoms($selection))] : [];

        $tokens[] = CommandArgumentFormatter::literal($reference);

        array_push($tokens, ...(is_array($pattern) ? CommandArgumentFormatter::literalList($pattern) : [CommandArgumentFormatter::literal($pattern)]));

        if ($return) {
            $tokens[] = 'RETURN';
            $tokens[] = CommandArgumentFormatter::list(CommandArgumentFormatter::atoms($return));
        }

        $this->execute('LIST', $tokens);

        return $this->result->responses()->untagged();
    }

    /**
     * {@inheritDoc}
     */
    public function lsub(string $reference = '', string $pattern = '*'): ResponseCollection
    {
        $this->execute('LSUB', CommandArgumentFormatter::literal([$reference, $pattern]));

        return $this->result->responses()->untagged(ImapResponseType::Lsub);
    }

    /**
     * {@inheritDoc}
     */
    public function namespace(): UntaggedResponse
    {
        $this->execute('NAMESPACE');

        return $this->result->responses()->untagged(ImapResponseType::Namespace)->firstOrFail();
    }

    /**
     * {@inheritDoc}
     */
    public function append(string $folder, string $message, ?array $flags = null, ?DateTimeInterface $date = null): AppendResult
    {
        $tokens = [];

        $tokens[] = CommandArgumentFormatter::literal($folder);

        if ($flags) {
            $tokens[] = CommandArgumentFormatter::list(array_map([CommandArgumentFormatter::class, 'flag'], $flags));
        }

        if ($date) {
            $tokens[] = CommandArgumentFormatter::literal($date->format('d-M-Y H:i:s O'));
        }

        $tokens[] = ['{'.strlen($message).'}', $message];

        return AppendResult::fromResponse($this->execute('APPEND', $tokens));
    }

    /**
     * {@inheritDoc}
     */
    public function copy(array|int|string $set, string $folder, ImapIdentifier $identifier = ImapIdentifier::Uid): TransferResult
    {
        return $this->copyOrMove('COPY', $set, $folder, $identifier);
    }

    /**
     * {@inheritDoc}
     */
    public function move(array|int|string $set, string $folder, ImapIdentifier $identifier = ImapIdentifier::Uid): TransferResult
    {
        return $this->copyOrMove('MOVE', $set, $folder, $identifier);
    }

    /**
     * Copy or move the specified messages and return the transfer result.
     */
    protected function copyOrMove(string $command, array|int|string $set, string $folder, ImapIdentifier $identifier): TransferResult
    {
        $response = $this->execute($identifier->command($command), [
            SequenceSet::format($set),
            CommandArgumentFormatter::literal($folder),
        ]);

        return new TransferResult($response, $this->result->responses());
    }

    /**
     * {@inheritDoc}
     */
    public function store(array|int|string $set, array|string $flags, ?string $mode = '+', bool $silent = true, ImapIdentifier $identifier = ImapIdentifier::Uid, StoreModifierInterface ...$modifiers): StoreResult
    {
        if (! in_array($mode, [null, '+', '-'], true)) {
            throw new InvalidArgumentException('Invalid IMAP store mode.');
        }

        $tokens = [SequenceSet::format($set)];

        if ($modifiers) {
            $tokens[] = CommandArgumentFormatter::list(array_map(
                fn (StoreModifierInterface $modifier) => $modifier->toImap(),
                $modifiers,
            ));
        }

        $tokens[] = $mode.'FLAGS'.($silent ? '.SILENT' : '');
        $tokens[] = CommandArgumentFormatter::list(array_map([CommandArgumentFormatter::class, 'flag'], (array) $flags));

        $command = $this->send($identifier->command('STORE'), $tokens);

        $response = $this->assertTaggedResponse($command, strict: false);

        $responses = $this->result->responses();

        $fetches = FetchedResponse::collect($responses)->forMessageSet($tokens[0], $identifier);

        $result = StoreResult::fromResponses($responses, $response, $fetches);

        if ($response->hasStatus('BAD') || ($response->hasStatus('NO') && $result->modified()->isEmpty())) {
            throw ImapCommandException::make($command, $response);
        }

        return $result;
    }

    /**
     * {@inheritDoc}
     */
    public function search(array $criteria, ?string $charset = null, ImapIdentifier $identifier = ImapIdentifier::Uid, array $return = []): SearchResult
    {
        if (! $criteria) {
            throw new InvalidArgumentException('At least one search criterion is required.');
        }

        $tokens = [];

        if ($return) {
            $tokens[] = 'RETURN';
            $tokens[] = CommandArgumentFormatter::list(array_map([CommandArgumentFormatter::class, 'atom'], $return));
        }

        if ($charset !== null) {
            $tokens[] = 'CHARSET';
            $tokens[] = CommandArgumentFormatter::charset($charset);
        }

        $response = $this->execute($identifier->command('SEARCH'), [...$tokens, ...$criteria]);

        return SearchResult::fromSearch($this->result->responses(), $response->tag()->value, $identifier, $return);
    }

    /**
     * {@inheritDoc}
     */
    public function sort(ImapSort $sort, array $criteria, string $charset = 'UTF-8', ImapIdentifier $identifier = ImapIdentifier::Uid): SearchResult
    {
        if (! $criteria) {
            throw new InvalidArgumentException('At least one search criterion is required.');
        }

        $this->execute($identifier->command('SORT'), [
            "({$sort->toImap()})",
            CommandArgumentFormatter::charset($charset),
            ...$criteria,
        ]);

        return SearchResult::fromSort($this->result->responses());
    }

    /**
     * {@inheritDoc}
     */
    public function capabilities(): Capabilities
    {
        $this->assertConnected();

        if (! $this->capabilities->isKnown()) {
            $this->capability();
        }

        return $this->capabilities;
    }

    /**
     * {@inheritDoc}
     */
    public function capability(): UntaggedResponse
    {
        $this->execute('CAPABILITY');

        $this->assertConnected();

        $responses = $this->result->responses()->untagged();

        $capability = $responses->untagged(ImapResponseType::Capability)->last()
            ?? throw new ImapResponseException('Expected CAPABILITY response missing from server reply.');

        // A later [CAPABILITY ...] code can supersede the raw list we return.
        foreach ($responses as $response) {
            $this->updateCapabilities($response);
        }

        return $capability;
    }

    /**
     * Determine whether the response updates the current session's capabilities.
     */
    protected function isCapabilityUpdate(UntaggedResponse $response): bool
    {
        return match ($response->name()) {
            ImapResponseType::Capability->value => true,
            ImapResponseType::Ok->value,
            ImapResponseType::PreAuth->value => $response->code()?->is(ImapResponseCode::Capability) ?? false,
            ImapResponseType::Enabled->value => $this->result?->isPending('ENABLE') ?? false,
            default => false,
        };
    }

    /**
     * Update the advertised or enabled capabilities for the current session.
     */
    protected function updateCapabilities(UntaggedResponse $response): void
    {
        if (! $this->isCapabilityUpdate($response)) {
            return;
        }

        // An explicit refresh must succeed before we can trust the new list.
        if ($this->result?->isPending('CAPABILITY')) {
            $this->capabilities = $this->capabilities->withoutAdvertised();

            return;
        }

        $tokens = $response->code()?->tokensAfter(1) ?? $response->data();
        $names = array_map(fn (Token $token) => $token->value, $tokens);

        $this->capabilities = $response->is(ImapResponseType::Enabled)
            ? $this->capabilities->withEnabled(...$names)
            : $this->capabilities->withAdvertised(...$names);
    }

    /**
     * {@inheritDoc}
     */
    public function id(?array $parameters = null): UntaggedResponse
    {
        $values = [];

        foreach ($parameters ?? [] as $field => $value) {
            $values[] = $field;
            $values[] = $value;
        }

        $this->execute('ID', $parameters === null ? ['NIL'] : CommandArgumentFormatter::literalList($values));

        return $this->result->responses()->untagged(ImapResponseType::Id)->firstOrFail();
    }

    /**
     * {@inheritDoc}
     */
    public function expunge(array|int|string|null $uids = null): ExpungeResult
    {
        $this->execute(
            $uids === null ? 'EXPUNGE' : 'UID EXPUNGE',
            $uids === null ? [] : [SequenceSet::format($uids)],
        );

        return ExpungeResult::fromResponses($this->result->responses());
    }

    /**
     * {@inheritDoc}
     */
    public function noop(): TaggedResponse
    {
        return $this->execute('NOOP');
    }

    /**
     * {@inheritDoc}
     */
    public function idle(): IdleSession
    {
        return $this->idle = $this->newIdleSession($this->send('IDLE'));
    }

    /**
     * Send a command and return it with sensitive arguments redacted.
     *
     * @param  array<string|array{string, string}|ImapCommandArgument>  $tokens
     */
    protected function send(string $name, #[SensitiveParameter] array $tokens = []): ImapCommand
    {
        $this->assertConnected();

        if ($this->dispatching) {
            throw new LogicException('Cannot send a command from a response listener.');
        }

        if ($this->idle?->active()) {
            throw new LogicException('Finish the active IDLE session before sending another command.');
        }

        if ($this->result?->isPending('AUTHENTICATE')) {
            throw new LogicException('Finish authentication before sending another command.');
        }

        $command = new ImapCommand('TAG'.++$this->sequence, $name, $tokens);

        $lines = $command->compile();

        foreach ($lines as $line) {
            if ($line->capability !== null) {
                $this->capabilities()->require($line->capability);
            }
        }

        $sensitive = $command->isSensitive();

        if ($sensitive) {
            $command = $command->redacted();
        }

        $this->setResult(new ImapCommandResult($command));

        try {
            foreach ($lines as $line) {
                // The server may have updated its capabilities while we waited for a continuation.
                if ($line->capability !== null) {
                    $this->capabilities->require($line->capability);
                }

                $this->write($line->value, sensitive: $sensitive);

                if ($line->synchronizing) {
                    $this->assertContinuationResponse($command);
                }
            }
        } catch (Throwable $e) {
            $this->disconnectIfPending($command);

            throw $e;
        }

        return $command;
    }

    /**
     * Close the connection only if this command still owns the unfinished exchange.
     */
    protected function disconnectIfPending(ImapCommand $command): void
    {
        if ($this->result?->isPending($command)) {
            $this->disconnect();
        }
    }

    /**
     * Write a complete protocol line, redacting sensitive data from the log.
     */
    protected function write(#[SensitiveParameter] string $data, bool $sensitive = false): void
    {
        $line = $data."\r\n";
        $offset = 0;

        while ($offset < strlen($line)) {
            // Limit retries to avoid repeatedly copying the rest of a large literal.
            $chunk = $offset === 0 ? $line : substr($line, $offset, 8192);

            try {
                $written = $this->stream->fwrite($chunk);
            } catch (Throwable $e) {
                if (! $sensitive) {
                    throw $e;
                }

                // The original exception trace may contain the credentials passed to fwrite().
                $written = false;
            }

            if ($written === false || $written === 0) {
                $this->disconnect();

                throw new ImapStreamException('Failed to write data to stream');
            }

            $offset += $written;
        }

        $this->logger?->sent($sensitive ? '[redacted]' : $data);
    }

    /**
     * {@inheritDoc}
     */
    public function fetch(array|int|string $set, array|string $items, ImapIdentifier $identifier = ImapIdentifier::Uid, FetchModifierInterface ...$modifiers): FetchResult
    {
        if ($items === []) {
            throw new InvalidArgumentException('At least one fetch item is required.');
        }

        $items = $this->expandFetchItems((array) $items);

        $tokens = [
            SequenceSet::format($set),
            CommandArgumentFormatter::list($items),
        ];

        if ($modifiers) {
            $tokens[] = CommandArgumentFormatter::list(array_map(
                fn (FetchModifierInterface $modifier) => $modifier->toImap($identifier),
                $modifiers,
            ));
        }

        $this->execute($identifier->command('FETCH'), $tokens);

        return FetchResult::fromCommand($this->result->responses(), $tokens[0], $items, $identifier);
    }

    /**
     * Expand FETCH macros into individual message attributes.
     *
     * @return list<string>
     */
    protected function expandFetchItems(array $items): array
    {
        $expanded = [];

        foreach ($items as $item) {
            $attributes = match (strtoupper($item)) {
                'ALL' => ['FLAGS', 'INTERNALDATE', 'RFC822.SIZE', 'ENVELOPE'],
                'FAST' => ['FLAGS', 'INTERNALDATE', 'RFC822.SIZE'],
                'FULL' => ['FLAGS', 'INTERNALDATE', 'RFC822.SIZE', 'ENVELOPE', 'BODY'],
                default => [$item],
            };

            array_push($expanded, ...$attributes);
        }

        return $expanded;
    }

    /**
     * Send a command and wait for its successful tagged response.
     */
    protected function execute(string $name, #[SensitiveParameter] array $tokens = []): TaggedResponse
    {
        return $this->assertTaggedResponse($this->send($name, $tokens));
    }

    /**
     * Set the current result instance.
     */
    protected function setResult(ImapCommandResult $result): void
    {
        $this->result = $result;
    }

    /**
     * Set the current parser instance.
     */
    protected function setParser(ImapParser $parser): void
    {
        $this->parser = $parser;
    }

    /**
     * Create a session for the active IDLE command.
     */
    protected function newIdleSession(ImapCommand $command): IdleSession
    {
        return new IdleSession(
            command: $command,
            connection: $this,
            stream: $this->stream,
            read: $this->read(...),
            done: fn () => $this->write('DONE'),
        );
    }

    /**
     * Create a new parser instance.
     */
    protected function newParser(StreamInterface $stream): ImapParser
    {
        return new ImapParser($this->newTokenizer($stream));
    }

    /**
     * Create a new tokenizer instance.
     */
    protected function newTokenizer(StreamInterface $stream): ImapTokenizer
    {
        return new ImapTokenizer($stream);
    }

    /**
     * Read the matching tagged response, requiring an OK status in strict mode.
     */
    protected function assertTaggedResponse(ImapCommand $command, bool $strict = true): TaggedResponse
    {
        try {
            return $this->assertNextResponse(
                fn (Response $response): bool => (
                    $response instanceof TaggedResponse && $response->tag()->is($command->tag())
                ),
                fn (TaggedResponse $response): bool => ! $strict || $response->successful(),
                fn (TaggedResponse $response): ImapCommandException => (
                    ImapCommandException::make($command, $response)
                ),
            );
        } catch (Throwable $e) {
            $this->disconnectIfPending($command);

            throw $e;
        }
    }

    /**
     * Assert the server is ready to receive literal data.
     */
    protected function assertContinuationResponse(#[SensitiveParameter] ImapCommand $command): void
    {
        $this->assertNextResponse(
            fn (Response $response) => (
                $response instanceof ContinuationResponse || (
                    $response instanceof TaggedResponse
                    && $response->tag()->is($command->tag())
                )
            ),
            fn (Response $response) => $response instanceof ContinuationResponse,
            fn (Response $response) => ImapCommandException::make($command, $response),
        );

        if ($command->command() === 'LOGIN') {
            $this->assertLoginEnabled();
        }
    }

    /**
     * Assert the next response matches the given filter and assertion.
     *
     * @template T of Response
     *
     * @param  callable(Response): bool  $filter
     * @param  callable(T): bool  $assertion
     * @param  callable(T): Throwable  $exception
     * @return T
     */
    protected function assertNextResponse(callable $filter, callable $assertion, callable $exception): Response
    {
        $response = $this->nextResponse($filter);

        if (! $assertion($response)) {
            throw $exception($response);
        }

        return $response;
    }

    /**
     * Returns the next response matching the given filter.
     *
     * @template T of Response
     *
     * @param  callable(T): bool  $filter
     * @return T
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#section-7.1.5
     */
    protected function nextResponse(callable $filter): Response
    {
        $bye = null;

        try {
            while (true) {
                $response = $this->read();

                $this->result?->addResponse($response);

                if ($response instanceof UntaggedResponse && $response->is(ImapResponseType::Bye)) {
                    $bye ??= $response;
                }

                // After BYE, only a matching tagged completion can finish the command.
                if ((! $bye || $response instanceof TaggedResponse) && $filter($response)) {
                    return $response;
                }
            }
        } catch (ImapException $e) {
            if (! $bye || ! $this->connected()) {
                throw $e;
            }

            throw $this->result
                ? new ImapConnectionClosedException((string) $bye, previous: $e)
                : new ImapConnectionFailedException((string) $bye, previous: $e);
        } finally {
            if ($bye) {
                $this->disconnect();
            }
        }
    }

    /**
     * Read the next complete server response.
     */
    protected function read(): Response
    {
        if (! $this->parser) {
            throw new LogicException('No parser instance set');
        }

        while ($reply = $this->parser->next()) {
            try {
                $this->logger?->received($reply);

                if (! $reply instanceof Response) {
                    continue;
                }

                if ($reply instanceof UntaggedResponse) {
                    $this->updateCapabilities($reply);
                }

                if ($this->listeners) {
                    $this->dispatch(new ResponseReceived($reply, $this->encrypted()));
                }

                return $reply;
            } catch (Throwable $e) {
                $this->disconnect();

                throw $e;
            }
        }

        $meta = $this->stream->meta();

        throw match (true) {
            $meta['timed_out'] ?? false => new ImapConnectionTimedOutException('Stream timed out, no response'),
            $meta['eof'] ?? false => new ImapConnectionClosedException('Server closed the connection (EOF)'),
            default => new ImapConnectionFailedException('Unknown stream error. Metadata: '.json_encode($meta)),
        };
    }
}
