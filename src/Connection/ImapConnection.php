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
use DirectoryTree\Imap\Enums\ImapCommandName;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Enums\ImapRedaction;
use DirectoryTree\Imap\Enums\ImapResponseType;
use DirectoryTree\Imap\Enums\ImapThreadAlgorithm;
use DirectoryTree\Imap\Exceptions\Exception as ImapException;
use DirectoryTree\Imap\Exceptions\ImapCapabilityException;
use DirectoryTree\Imap\Exceptions\ImapCommandException;
use DirectoryTree\Imap\Exceptions\ImapConnectionClosedException;
use DirectoryTree\Imap\Exceptions\ImapConnectionFailedException;
use DirectoryTree\Imap\Exceptions\ImapConnectionTimedOutException;
use DirectoryTree\Imap\Exceptions\ImapStreamException;
use DirectoryTree\Imap\ExpungeResult;
use DirectoryTree\Imap\Fetch\ModifierInterface as FetchModifierInterface;
use DirectoryTree\Imap\FetchedResponse;
use DirectoryTree\Imap\FetchItemInterface;
use DirectoryTree\Imap\FetchResult;
use DirectoryTree\Imap\ImapSort;
use DirectoryTree\Imap\SearchResult;
use DirectoryTree\Imap\Selection\OptionInterface;
use DirectoryTree\Imap\SelectionResult;
use DirectoryTree\Imap\Store\ModifierInterface as StoreModifierInterface;
use DirectoryTree\Imap\StoreResult;
use DirectoryTree\Imap\Support\SequenceSet;
use DirectoryTree\Imap\ThreadResult;
use DirectoryTree\Imap\TransferResult;
use Generator;
use InvalidArgumentException;
use LogicException;
use SensitiveParameter;
use Throwable;

class ImapConnection implements ConnectionInterface
{
    /**
     * Sequence number used to generate unique command tags.
     */
    protected int $sequence = 0;

    /**
     * The current IMAP session.
     */
    protected ImapSession $session;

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
        $this->session = new ImapSession;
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
        try {
            @$this->logout();
        } catch (Throwable) {
            $this->disconnect();
        }
    }

    /**
     * {@inheritDoc}
     */
    public function connect(string $host, ?int $port = null, #[SensitiveParameter] array $options = []): UntaggedResponse
    {
        if ($this->dispatching) {
            throw new LogicException('Cannot connect from a response listener.');
        }

        $transport = strtolower($options['encryption'] ?? '') ?: 'tcp';

        if (in_array($transport, ['ssl', 'tls'])) {
            $port ??= 993;
        } else {
            $port ??= 143;
        }

        $this->session->releaseIdle();
        $this->session = new ImapSession;

        try {
            $this->parser = $this->newParser($this->stream);

            $this->stream->open(
                $transport === 'starttls' ? 'tcp' : $transport,
                $host,
                $port,
                $options['timeout'] ?? 30,
                $this->getSocketOptions($transport, $options),
            );

            $greeting = $this->read();

            if (! $greeting instanceof UntaggedResponse
                || ! ($greeting->isOk() || $greeting->is(ImapResponseType::PreAuth))) {
                throw new ImapConnectionFailedException("Connection to $host:$port failed: $greeting");
            }

            if ($transport !== 'starttls') {
                return $greeting;
            }

            if ($greeting->is(ImapResponseType::PreAuth)) {
                throw new ImapConnectionFailedException('Cannot issue STARTTLS after a PREAUTH greeting.');
            }

            $this->startTls();

            return $greeting;
        } catch (Throwable $e) {
            $this->disconnect();

            throw $e;
        }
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
        $this->session->releaseIdle();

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
            $bye = $this->session->responses()->untagged(ImapResponseType::Bye)->first();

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
    public function custom(#[SensitiveParameter] CommandInterface $command): ResponseCollection
    {
        if ($command instanceof ImapCommand) {
            throw new InvalidArgumentException('Use the corresponding connection method for built-in IMAP commands.');
        }

        return $this->execute($command)->responses();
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

        return $this->execute(new ImapCommand(
            ImapCommandName::Login,
            CommandArgumentFormatter::literal([$user, $password]),
        ))->response();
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

        $command = $this->send(new ImapCommand(ImapCommandName::Logout));

        try {
            $this->awaitResult($command);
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

        if (ImapAuthMechanism::tryFrom($mechanism) && ! $this->encrypted()) {
            throw new LogicException("$mechanism authentication requires a TLS connection.");
        }

        $exchange = new SaslExchange($mechanism, $initial);

        $command = $this->send($exchange->command($this->session->capabilities()));

        try {
            while (($response = $this->awaitResponse($command, continuation: true)) instanceof ContinuationResponse) {
                $answer = yield from $exchange->respond($response);

                if (! $this->connected() || ! $this->session->isPending($command)) {
                    throw new ImapConnectionClosedException('The authentication exchange is no longer active.');
                }

                $this->write($answer, $command->redaction);
            }
        } finally {
            $this->disconnectIfPending($command);
        }

        if (! $response->successful()) {
            throw ImapCommandException::make($command, $response);
        }

        return $response;
    }

    /**
     * {@inheritDoc}
     */
    public function startTls(): void
    {
        if ($this->connected() && $this->encrypted()) {
            throw new LogicException('TLS is already active on this connection.');
        }

        $this->execute(new ImapCommand(ImapCommandName::StartTls));

        $this->assertConnected();

        try {
            if ($this->stream->setCrypto(true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                throw new ImapConnectionFailedException('Unable to establish TLS encryption.');
            }
        } catch (Throwable $e) {
            $this->disconnect();

            throw $e;
        }
    }

    /**
     * {@inheritDoc}
     */
    public function enable(string ...$capabilities): ResponseCollection
    {
        if (! $capabilities) {
            throw new InvalidArgumentException('At least one capability is required.');
        }

        return $this->execute(new ImapCommand(ImapCommandName::Enable, CommandArgumentFormatter::atoms($capabilities)))
            ->responses()
            ->untagged(ImapResponseType::Enabled);
    }

    /**
     * {@inheritDoc}
     */
    public function select(string $folder = 'INBOX', OptionInterface ...$options): SelectionResult
    {
        return $this->examineOrSelect(ImapCommandName::Select, $folder, $options);
    }

    /**
     * {@inheritDoc}
     */
    public function examine(string $folder = 'INBOX', OptionInterface ...$options): SelectionResult
    {
        return $this->examineOrSelect(ImapCommandName::Examine, $folder, $options);
    }

    /**
     * Open the mailbox with SELECT or EXAMINE and return the selection result.
     */
    protected function examineOrSelect(ImapCommandName $command, string $folder, array $options): SelectionResult
    {
        $tokens = [CommandArgumentFormatter::literal($folder)];

        if ($options) {
            $tokens[] = CommandArgumentFormatter::list(array_map(
                fn (OptionInterface $option) => $option->toImap(),
                $options,
            ));

            $this->session->assertCapabilities(...$options);
        }

        $result = $this->execute(new ImapCommand($command, $tokens));

        return SelectionResult::fromResponses($result->responses());
    }

    /**
     * {@inheritDoc}
     */
    public function isSelected(SelectionResult $selection): bool
    {
        return $this->connected() && $this->session->isSelected($selection);
    }

    /**
     * {@inheritDoc}
     */
    public function check(): TaggedResponse
    {
        return $this->execute(new ImapCommand(ImapCommandName::Check))->response();
    }

    /**
     * {@inheritDoc}
     */
    public function close(): TaggedResponse
    {
        return $this->execute(new ImapCommand(ImapCommandName::Close))->response();
    }

    /**
     * {@inheritDoc}
     */
    public function unselect(): TaggedResponse
    {
        return $this->execute(new ImapCommand(ImapCommandName::Unselect))->response();
    }

    /**
     * {@inheritDoc}
     */
    public function status(string $folder = 'INBOX', array $items = ['MESSAGES', 'UNSEEN', 'UIDNEXT', 'UIDVALIDITY']): UntaggedResponse
    {
        if (! $items) {
            throw new InvalidArgumentException('At least one status item is required.');
        }

        $result = $this->execute(new ImapCommand(ImapCommandName::Status, [
            CommandArgumentFormatter::literal($folder),
            CommandArgumentFormatter::list(CommandArgumentFormatter::atoms($items)),
        ]));

        return $result->responses()
            ->untagged(ImapResponseType::Status)
            ->firstOrFail(function (UntaggedResponse $response) use ($folder): bool {
                $mailbox = $response->tokenAt(2);

                if (! $mailbox instanceof Token) {
                    return false;
                }

                return strcasecmp($folder, 'INBOX') === 0
                    ? strcasecmp($mailbox->value(), $folder) === 0
                    : $mailbox->is($folder);
            });
    }

    /**
     * {@inheritDoc}
     */
    public function create(string $folder): ResponseCollection
    {
        return $this->execute(new ImapCommand(ImapCommandName::Create, [CommandArgumentFormatter::literal($folder)]))
            ->responses()
            ->untagged(ImapResponseType::List);
    }

    /**
     * {@inheritDoc}
     */
    public function delete(string $folder): TaggedResponse
    {
        return $this->execute(new ImapCommand(
            ImapCommandName::Delete,
            [CommandArgumentFormatter::literal($folder)],
        ))->response();
    }

    /**
     * {@inheritDoc}
     */
    public function rename(string $oldPath, string $newPath): TaggedResponse
    {
        return $this->execute(new ImapCommand(
            ImapCommandName::Rename,
            CommandArgumentFormatter::literal([$oldPath, $newPath]),
        ))->response();
    }

    /**
     * {@inheritDoc}
     */
    public function subscribe(string $folder): TaggedResponse
    {
        return $this->execute(new ImapCommand(
            ImapCommandName::Subscribe,
            [CommandArgumentFormatter::literal($folder)],
        ))->response();
    }

    /**
     * {@inheritDoc}
     */
    public function unsubscribe(string $folder): TaggedResponse
    {
        return $this->execute(new ImapCommand(
            ImapCommandName::Unsubscribe,
            [CommandArgumentFormatter::literal($folder)],
        ))->response();
    }

    /**
     * {@inheritDoc}
     */
    public function getQuota(string $root): UntaggedResponse
    {
        return $this->execute(new ImapCommand(ImapCommandName::GetQuota, [CommandArgumentFormatter::literal($root)]))
            ->responses()
            ->untagged(ImapResponseType::Quota)
            ->firstOrFail();
    }

    /**
     * {@inheritDoc}
     */
    public function getQuotaRoot(string $mailbox): ResponseCollection
    {
        $result = $this->execute(new ImapCommand(
            ImapCommandName::GetQuotaRoot,
            [CommandArgumentFormatter::literal($mailbox)],
        ));

        return $result->responses()->untagged(ImapResponseType::QuotaRoot, ImapResponseType::Quota);
    }

    /**
     * {@inheritDoc}
     */
    public function list(string $reference = '', array|string $pattern = '*', array $selection = [], array $return = []): ResponseCollection
    {
        $patterns = array_values((array) $pattern);

        if (! $patterns) {
            throw new InvalidArgumentException('At least one mailbox pattern is required.');
        }

        $multiple = count($patterns) > 1;
        $tokens = [];

        if ($selection) {
            $selection = CommandArgumentFormatter::atoms($selection);

            $tokens[] = CommandArgumentFormatter::list($selection);
        }

        $tokens[] = CommandArgumentFormatter::literal($reference);

        if ($multiple) {
            array_push($tokens, ...CommandArgumentFormatter::literalList($patterns));
        } else {
            $tokens[] = CommandArgumentFormatter::literal($patterns[0]);
        }

        if ($return) {
            $return = CommandArgumentFormatter::atoms($return);

            $tokens[] = 'RETURN';
            $tokens[] = CommandArgumentFormatter::list($return);
        }

        $command = new ImapCommand(ImapCommandName::List, $tokens);

        if ($multiple || $selection || $return) {
            $this->assertCanSend($command);
            $this->assertListOptions($multiple, $selection, $return);
        }

        return $this->execute($command)->responses()->untagged();
    }

    /**
     * Ensure the requested LIST options are valid and supported by the server.
     */
    protected function assertListOptions(bool $multiple, array $selection, array $return): void
    {
        $selection = array_map('strtoupper', array_filter($selection, 'is_string'));
        $return = array_map('strtoupper', array_filter($return, 'is_string'));

        if (in_array('RECURSIVEMATCH', $selection, true)
            && ! array_diff($selection, ['RECURSIVEMATCH', 'REMOTE', 'SPECIAL-USE'])) {
            throw new InvalidArgumentException('RECURSIVEMATCH requires a base selection option such as SUBSCRIBED.');
        }

        $capabilities = $this->capabilities();

        if ($multiple || ! $capabilities->usesImap4Rev2()) {
            $capabilities->require('LIST-EXTENDED');
        }

        if (in_array('STATUS', $return, true)) {
            $capabilities->require('LIST-STATUS');
        }

        if (in_array('SPECIAL-USE', $selection, true) || in_array('SPECIAL-USE', $return, true)) {
            $capabilities->require('SPECIAL-USE');
        }
    }

    /**
     * {@inheritDoc}
     */
    public function lsub(string $reference = '', string $pattern = '*'): ResponseCollection
    {
        $result = $this->execute(new ImapCommand(
            ImapCommandName::Lsub,
            CommandArgumentFormatter::literal([$reference, $pattern]),
        ));

        return $result->responses()->untagged(ImapResponseType::Lsub);
    }

    /**
     * {@inheritDoc}
     */
    public function namespace(): UntaggedResponse
    {
        return $this->execute(new ImapCommand(ImapCommandName::Namespace))
            ->responses()
            ->untagged(ImapResponseType::Namespace)
            ->firstOrFail();
    }

    /**
     * {@inheritDoc}
     */
    public function append(string $folder, #[SensitiveParameter] LiteralStream|string $message, ?array $flags = null, ?DateTimeInterface $date = null): AppendResult
    {
        $tokens = [];

        $tokens[] = CommandArgumentFormatter::literal($folder);

        if ($flags) {
            $tokens[] = CommandArgumentFormatter::list(array_map([CommandArgumentFormatter::class, 'flag'], $flags));
        }

        if ($date) {
            $tokens[] = CommandArgumentFormatter::literal($date->format('d-M-Y H:i:s O'));
        }

        $tokens[] = $message instanceof LiteralStream ? $message : ['{'.strlen($message).'}', $message];

        $result = $this->execute(new ImapCommand(ImapCommandName::Append, $tokens));

        return AppendResult::fromResponse($result->response());
    }

    /**
     * {@inheritDoc}
     */
    public function copy(array|int|string $set, string $folder, ImapIdentifier $identifier = ImapIdentifier::Uid): TransferResult
    {
        return $this->copyOrMove(ImapCommandName::Copy, $set, $folder, $identifier);
    }

    /**
     * {@inheritDoc}
     */
    public function move(array|int|string $set, string $folder, ImapIdentifier $identifier = ImapIdentifier::Uid): TransferResult
    {
        return $this->copyOrMove(ImapCommandName::Move, $set, $folder, $identifier);
    }

    /**
     * Copy or move the specified messages and return the transfer result.
     */
    protected function copyOrMove(ImapCommandName $command, array|int|string $set, string $folder, ImapIdentifier $identifier): TransferResult
    {
        $result = $this->execute(new ImapCommand($identifier->command($command), [
            SequenceSet::format($set),
            CommandArgumentFormatter::literal($folder),
        ]));

        return new TransferResult($result->response(), $result->responses());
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

            $this->session->assertCapabilities(...$modifiers);
        }

        $tokens[] = $mode.'FLAGS'.($silent ? '.SILENT' : '');
        $tokens[] = CommandArgumentFormatter::list(array_map([CommandArgumentFormatter::class, 'flag'], (array) $flags));

        $command = $this->send(
            new ImapCommand($identifier->command(ImapCommandName::Store), $tokens)
        );

        $result = $this->awaitResult($command, strict: false);

        $response = $result->response();
        $responses = $result->responses();

        $fetches = FetchedResponse::groupByMessage($responses, $identifier)
            ->forMessageSet($tokens[0], $identifier);

        $store = StoreResult::fromResponses($responses, $response, $fetches);

        if ($response->hasStatus('BAD') || ($response->hasStatus('NO') && $store->modified()->isEmpty())) {
            throw ImapCommandException::make($command, $response);
        }

        return $store;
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
            if ($this->session->capabilities()->isEnabled('UTF8=ACCEPT')) {
                throw new InvalidArgumentException('Omit the SEARCH charset after enabling UTF8=ACCEPT.');
            }

            $tokens[] = 'CHARSET';
            $tokens[] = CommandArgumentFormatter::charset($charset);
        }

        $result = $this->execute(new ImapCommand(
            $identifier->command(ImapCommandName::Search),
            [...$tokens, ...$criteria],
        ));

        return SearchResult::fromSearch($result->responses(), $result->command()->tag(), $identifier, $return);
    }

    /**
     * {@inheritDoc}
     */
    public function sort(ImapSort $sort, array $criteria, string $charset = 'UTF-8', ImapIdentifier $identifier = ImapIdentifier::Uid, array $return = []): SearchResult
    {
        if (! $criteria) {
            throw new InvalidArgumentException('At least one search criterion is required.');
        }

        $tokens = [];

        if ($return) {
            $return = array_map('strtoupper', $return);

            if (array_diff($return, ['MIN', 'MAX', 'COUNT', 'ALL'])) {
                throw new InvalidArgumentException('SORT return options must be MIN, MAX, COUNT or ALL.');
            }

            $this->capabilities()->require('ESORT');

            $tokens[] = 'RETURN';
            $tokens[] = CommandArgumentFormatter::list($return);
        }

        $result = $this->execute(new ImapCommand($identifier->command(ImapCommandName::Sort), [
            ...$tokens,
            "({$sort->toImap()})",
            CommandArgumentFormatter::charset($charset),
            ...$criteria,
        ]));

        return $return
            ? SearchResult::fromSearch($result->responses(), $result->command()->tag(), $identifier, $return)
            : SearchResult::fromSort($result->responses());
    }

    /**
     * {@inheritDoc}
     */
    public function thread(ImapThreadAlgorithm $algorithm, array $criteria, string $charset = 'UTF-8', ImapIdentifier $identifier = ImapIdentifier::Uid): ThreadResult
    {
        if (! $criteria) {
            throw new InvalidArgumentException('At least one search criterion is required.');
        }

        $this->capabilities()->require("THREAD={$algorithm->value}");

        $result = $this->execute(new ImapCommand($identifier->command(ImapCommandName::Thread), [
            $algorithm->value,
            CommandArgumentFormatter::charset($charset),
            ...$criteria,
        ]));

        return new ThreadResult($result->responses());
    }

    /**
     * {@inheritDoc}
     */
    public function capabilities(): Capabilities
    {
        $this->assertConnected();

        if (! $this->dispatching && ! $this->session->capabilities()->isKnown()) {
            $this->capability();
        }

        return $this->session->capabilities();
    }

    /**
     * {@inheritDoc}
     */
    public function capability(): UntaggedResponse
    {
        $this->execute(new ImapCommand(ImapCommandName::Capability));

        $this->assertConnected();

        return $this->session->applyCapabilityRefresh();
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

        $result = $this->execute(new ImapCommand(
            ImapCommandName::Id,
            $parameters === null ? ['NIL'] : CommandArgumentFormatter::literalList($values),
        ));

        return $result->responses()->untagged(ImapResponseType::Id)->firstOrFail();
    }

    /**
     * {@inheritDoc}
     */
    public function expunge(array|int|string|null $uids = null): ExpungeResult
    {
        $result = $this->execute(new ImapCommand(
            $uids === null ? ImapCommandName::Expunge : ImapCommandName::UidExpunge,
            $uids === null ? [] : [SequenceSet::format($uids)],
        ));

        return ExpungeResult::fromResponses($result->responses());
    }

    /**
     * {@inheritDoc}
     */
    public function noop(): TaggedResponse
    {
        return $this->execute(new ImapCommand(ImapCommandName::Noop))->response();
    }

    /**
     * {@inheritDoc}
     */
    public function idle(): IdleSession
    {
        $command = $this->send(new ImapCommand(ImapCommandName::Idle));

        return $this->session->startIdle($this->newIdleSession($command));
    }

    /**
     * Execute a command and return its result after a successful tagged response.
     */
    protected function execute(#[SensitiveParameter] CommandInterface $command): ImapCommandResult
    {
        return $this->awaitResult($this->send($command));
    }

    /**
     * Ensure the connection and session both allow the command.
     */
    protected function assertCanSend(#[SensitiveParameter] CommandInterface $command): void
    {
        $this->assertConnected();

        if ($this->dispatching) {
            throw new LogicException('Cannot send a command from a response listener.');
        }

        $this->session->assertAllowed($command);
    }

    /**
     * Send a command and return its tagged copy without arguments.
     */
    protected function send(#[SensitiveParameter] CommandInterface $command): TaggedCommand
    {
        $this->assertCanSend($command);

        if ($command instanceof ImapCommand && $command->name() === ImapCommandName::Login->value) {
            $this->assertLoginEnabled();
        }

        $tagged = new TaggedCommand('TAG'.++$this->sequence, $command);
        $lines = $tagged->compile();

        foreach ($lines as $line) {
            if ($line->capability === null) {
                continue;
            }

            if (! $this->session->capabilities()->isKnown()) {
                $this->capability();

                // The server may have closed the selected mailbox during CAPABILITY.
                $this->session->assertAllowed($command);
            }

            $this->session->capabilities()->require($line->capability);
        }

        $tagged = $tagged->redacted();

        $this->session->startCommand($tagged);

        try {
            foreach ($lines as $line) {
                // The server may have updated its capabilities while we waited for a continuation.
                if ($line->capability !== null) {
                    $this->session->capabilities()->require($line->capability);
                }

                $this->write($line, $tagged->redaction);

                if ($line->synchronizing) {
                    $this->assertContinuationResponse($tagged);
                }
            }
        } catch (Throwable $e) {
            $this->disconnectIfPending($tagged);

            throw $e;
        }

        return $tagged;
    }

    /**
     * Close the connection only if this command still owns the unfinished exchange.
     */
    protected function disconnectIfPending(TaggedCommand $command): void
    {
        if ($this->session->isPending($command)) {
            $this->disconnect();
        }
    }

    /**
     * Write a complete protocol line and log it once the write succeeds.
     */
    protected function write(#[SensitiveParameter] ImapCommandLine|string $data, ImapRedaction $redaction): void
    {
        $line = is_string($data) ? new ImapCommandLine($data) : $data;

        if ($line->literal) {
            foreach ($line->literal->chunks() as $chunk) {
                $this->writeBytes($chunk, $redaction);
            }
        }

        $this->writeBytes($line->value."\r\n", $redaction);

        $this->logger?->sent($redaction->toLog((string) $line));
    }

    /**
     * Write all bytes, including any remainder after a short write.
     */
    protected function writeBytes(#[SensitiveParameter] string $line, ImapRedaction $redaction): void
    {
        $offset = 0;

        while ($offset < strlen($line)) {
            // Limit retries to avoid repeatedly copying the rest of a large literal.
            $chunk = $offset === 0 ? $line : substr($line, $offset, 8192);

            try {
                $written = $this->stream->fwrite($chunk);
            } catch (Throwable $e) {
                if ($redaction->isSafeToRethrow()) {
                    throw $e;
                }

                // The original exception and its trace can contain the data passed to fwrite().
                $written = false;
            }

            if ($written === false || $written === 0) {
                throw new ImapStreamException('Failed to write data to stream');
            }

            $offset += $written;
        }
    }

    /**
     * {@inheritDoc}
     */
    public function fetch(array|int|string $set, FetchItemInterface|array|string $items, ImapIdentifier $identifier = ImapIdentifier::Uid, FetchModifierInterface ...$modifiers): FetchResult
    {
        if ($items === []) {
            throw new InvalidArgumentException('At least one fetch item is required.');
        }

        $items = $this->expandFetchItems(is_array($items) ? $items : [$items]);

        $tokens = [
            SequenceSet::format($set),
            CommandArgumentFormatter::list(array_map(
                fn (FetchItemInterface|string $item) => is_string($item) ? $item : $item->toImap(),
                $items,
            )),
        ];

        if ($modifiers) {
            $tokens[] = CommandArgumentFormatter::list(array_map(
                fn (FetchModifierInterface $modifier) => $modifier->toImap($identifier),
                $modifiers,
            ));

            $this->session->assertCapabilities(...$modifiers);
        }

        $result = $this->execute(new ImapCommand($identifier->command(ImapCommandName::Fetch), $tokens));

        return FetchResult::fromCommand($result->responses(), $tokens[0], $items, $identifier);
    }

    /**
     * Expand FETCH macros into individual message attributes.
     *
     * @return list<FetchItemInterface|string>
     */
    protected function expandFetchItems(array $items): array
    {
        $expanded = [];

        foreach ($items as $item) {
            $attributes = match (is_string($item) ? strtoupper($item) : null) {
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
     * Create a session for the active IDLE command.
     */
    protected function newIdleSession(TaggedCommand $command): IdleSession
    {
        return new IdleSession(
            command: $command,
            connection: $this,
            stream: $this->stream,
            read: $this->read(...),
            done: fn () => $this->write('DONE', $command->redaction),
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
     * Wait for the command result, requiring an OK status in strict mode.
     */
    protected function awaitResult(TaggedCommand $command, bool $strict = true): ImapCommandResult
    {
        try {
            $response = $this->awaitResponse($command);

            if ($strict && ! $response->successful()) {
                throw ImapCommandException::make($command, $response);
            }

            return $this->session->result();
        } catch (Throwable $e) {
            $this->disconnectIfPending($command);

            throw $e;
        }
    }

    /**
     * Assert the server is ready to receive literal data.
     */
    protected function assertContinuationResponse(#[SensitiveParameter] TaggedCommand $command): void
    {
        $response = $this->awaitResponse($command, continuation: true);

        if (! $response instanceof ContinuationResponse) {
            throw ImapCommandException::make($command, $response);
        }

        if ($command->type() === ImapCommandName::Login) {
            $this->assertLoginEnabled();
        }
    }

    /**
     * Wait for the command to finish or, when requested, for a continuation.
     *
     * @return ($continuation is true ? ContinuationResponse|TaggedResponse : TaggedResponse)
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#section-7.1.5
     */
    protected function awaitResponse(TaggedCommand $command, bool $continuation = false): TaggedResponse|ContinuationResponse
    {
        $bye = null;

        try {
            while (true) {
                $response = $this->read();

                if ($response instanceof UntaggedResponse && $response->is(ImapResponseType::Bye)) {
                    $bye ??= $response;
                }

                // After BYE, only a matching tagged completion can finish the command.
                if ($command->isCompletedBy($response)) {
                    return $response;
                }

                if ($continuation && ! $bye && $response instanceof ContinuationResponse) {
                    return $response;
                }
            }
        } catch (ImapException $e) {
            if (! $bye || ! $this->connected()) {
                throw $e;
            }

            throw new ImapConnectionClosedException((string) $bye, previous: $e);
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
                $this->logger?->received($reply->toLog());

                if (! $reply instanceof Response) {
                    continue;
                }

                $this->session->handleResponse($reply);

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
