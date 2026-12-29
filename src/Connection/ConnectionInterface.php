<?php

namespace DirectoryTree\Imap\Connection;

use Closure;
use DateTimeInterface;
use DirectoryTree\Imap\AppendResult;
use DirectoryTree\Imap\Capabilities;
use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\Events\ResponseReceived;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Enums\ImapThreadAlgorithm;
use DirectoryTree\Imap\ExpungeResult;
use DirectoryTree\Imap\Fetch\ModifierInterface as FetchModifierInterface;
use DirectoryTree\Imap\FetchItemInterface;
use DirectoryTree\Imap\FetchResult;
use DirectoryTree\Imap\ImapSort;
use DirectoryTree\Imap\SearchResult;
use DirectoryTree\Imap\Selection\OptionInterface;
use DirectoryTree\Imap\SelectionResult;
use DirectoryTree\Imap\Store\ModifierInterface as StoreModifierInterface;
use DirectoryTree\Imap\StoreResult;
use DirectoryTree\Imap\ThreadResult;
use DirectoryTree\Imap\TransferResult;
use Generator;
use SensitiveParameter;
use SensitiveParameterValue;

interface ConnectionInterface
{
    /**
     * Open a new connection and return the server's initial OK or PREAUTH greeting.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-state-and-flow-diagram
     */
    public function connect(string $host, ?int $port = null, #[SensitiveParameter] array $options = []): UntaggedResponse;

    /**
     * Close the current connection.
     */
    public function disconnect(): void;

    /**
     * Determine if the current session is connected.
     */
    public function connected(): bool;

    /**
     * Register a listener for each response received from the server.
     *
     * @param  Closure(ResponseReceived): void  $listener
     */
    public function listen(Closure $listener): static;

    /**
     * Execute a custom command and return its responses in the order received.
     */
    public function custom(#[SensitiveParameter] CommandInterface $command): ResponseCollection;

    /**
     * Authenticate with a username and password over TLS.
     *
     * The server must not advertise LOGINDISABLED.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-login-command
     */
    public function login(#[SensitiveParameter] string $user, #[SensitiveParameter] string $password): TaggedResponse;

    /**
     * End the current session and close the connection.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-logout-command
     */
    public function logout(): void;

    /**
     * Authenticate using a SASL mechanism, yielding decoded challenges.
     *
     * An initial response is sent with the command when SASL-IR is supported.
     * Otherwise, it answers the first continuation.
     * Send replies through Generator::send() or send null to cancel the exchange.
     *
     * @return Generator<int, string, SensitiveParameterValue|string|null, TaggedResponse>
     *
     * @see https://datatracker.ietf.org/doc/html/rfc4959
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-authenticate-command
     */
    public function authenticate(string $mechanism, #[SensitiveParameter] ?string $initial = null): Generator;

    /**
     * Upgrade a plaintext connection to TLS before authenticating.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-starttls-command
     */
    public function startTls(): void;

    /**
     * Start an IDLE session to receive unsolicited server updates.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-idle-command
     */
    public function idle(): IdleSession;

    /**
     * Poll the server for updates.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-noop-command
     */
    public function noop(): TaggedResponse;

    /**
     * Enable extensions after authentication and before the first SELECT or EXAMINE attempt.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc5161
     */
    public function enable(string ...$capabilities): ResponseCollection;

    /**
     * Permanently remove messages marked for deletion, optionally limited to the given UIDs.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-expunge-command
     */
    public function expunge(array|int|string|null $uids = null): ExpungeResult;

    /**
     * Get the advertised and enabled capabilities for this connection.
     *
     * Outside response listeners, request the advertised list if it is unknown.
     */
    public function capabilities(): Capabilities;

    /**
     * Refresh the advertised capabilities and return the raw CAPABILITY response.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-capability-command
     */
    public function capability(): UntaggedResponse;

    /**
     * Search the selected mailbox and return matching UIDs by default.
     *
     * Omit the charset once the server confirms UTF8=ACCEPT.
     *
     * @param  array<ImapCommandArgument|string|array{string, string}>  $criteria
     * @param  list<string>  $return  Search return options (MIN, MAX, COUNT, ALL, SAVE).
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-search-command
     * @see https://www.rfc-editor.org/rfc/rfc9755#section-3
     * @see https://www.rfc-editor.org/rfc/rfc9051#section-7.3.4
     */
    public function search(array $criteria, ?string $charset = null, ImapIdentifier $identifier = ImapIdentifier::Uid, array $return = []): SearchResult;

    /**
     * Get matching message identifiers in the requested sort order, using UIDs by default.
     *
     * @param  array<ImapCommandArgument|string|array{string, string}>  $criteria
     * @param  list<string>  $return  Sort return options (MIN, MAX, COUNT, ALL). Requires ESORT.
     *
     * @see https://www.rfc-editor.org/rfc/rfc5267#section-3.1
     * @see https://datatracker.ietf.org/doc/html/rfc5256
     */
    public function sort(ImapSort $sort, array $criteria, string $charset = 'UTF-8', ImapIdentifier $identifier = ImapIdentifier::Uid, array $return = []): SearchResult;

    /**
     * Group matching messages into conversations, using UIDs by default.
     *
     * @param  array<ImapCommandArgument|string|array{string, string}>  $criteria
     *
     * @see https://www.rfc-editor.org/rfc/rfc5256.html#section-3
     */
    public function thread(ImapThreadAlgorithm $algorithm, array $criteria, string $charset = 'UTF-8', ImapIdentifier $identifier = ImapIdentifier::Uid): ThreadResult;

    /**
     * Exchange client and server identification information.
     *
     * @param  array<string, string|null>|null  $parameters
     *
     * @see https://datatracker.ietf.org/doc/html/rfc2971.
     */
    public function id(?array $parameters = null): UntaggedResponse;

    /**
     * Retrieve the requested message attributes from the selected mailbox.
     *
     * Specify individual items or an ALL, FAST, or FULL macro.
     * Message sets accept an ID, an array of IDs, or a sequence string such as '1:*'.
     *
     * @param  FetchItemInterface|array<FetchItemInterface|string>|string  $items
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-fetch-command
     * @see https://datatracker.ietf.org/doc/html/rfc7162#section-3.1.4
     */
    public function fetch(array|int|string $set, FetchItemInterface|array|string $items, ImapIdentifier $identifier = ImapIdentifier::Uid, FetchModifierInterface ...$modifiers): FetchResult;

    /**
     * Open a mailbox and return its status and updates.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-select-command
     */
    public function select(string $folder = 'INBOX', OptionInterface ...$options): SelectionResult;

    /**
     * Open a mailbox in read-only mode and return its status and updates.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-examine-command
     */
    public function examine(string $folder = 'INBOX', OptionInterface ...$options): SelectionResult;

    /**
     * Determine whether this SELECT or EXAMINE result still represents the active mailbox.
     */
    public function isSelected(SelectionResult $selection): bool;

    /**
     * Request a checkpoint of the selected mailbox on IMAP4rev1.
     *
     * @see https://www.rfc-editor.org/rfc/rfc3501#section-6.4.1
     */
    public function check(): TaggedResponse;

    /**
     * Close the selected mailbox and keep the session authenticated.
     *
     * Closing a writable mailbox permanently removes messages marked for deletion.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#section-6.4.1
     */
    public function close(): TaggedResponse;

    /**
     * Close the selected mailbox without expunging messages.
     *
     * Requires IMAP4rev2 or the UNSELECT capability on IMAP4rev1.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#section-6.4.2
     * @see https://www.rfc-editor.org/rfc/rfc3691#section-2
     */
    public function unselect(): TaggedResponse;

    /**
     * List matching mailboxes and include any data requested by the return options.
     *
     * IMAP4rev2 includes the SUBSCRIBED, REMOTE and RECURSIVEMATCH selection
     * options and the SUBSCRIBED, CHILDREN and STATUS return options. On
     * IMAP4rev1, options require LIST-EXTENDED and STATUS needs LIST-STATUS.
     *
     * Multiple patterns always require LIST-EXTENDED. RECURSIVEMATCH needs
     * a base selection option such as SUBSCRIBED. SPECIAL-USE requires its
     * own capability whether used for selection or as a return option.
     *
     * @return ResponseCollection<array-key, UntaggedResponse>
     *
     * @see https://datatracker.ietf.org/doc/html/rfc5258
     * @see https://datatracker.ietf.org/doc/html/rfc5819
     * @see https://datatracker.ietf.org/doc/html/rfc6154#section-2
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-list-command
     */
    public function list(string $reference = '', array|string $pattern = '*', array $selection = [], array $return = []): ResponseCollection;

    /**
     * List subscribed mailboxes and their hierarchy placeholders on IMAP4rev1.
     *
     * @return ResponseCollection<array-key, UntaggedResponse>
     *
     * @see https://www.rfc-editor.org/rfc/rfc3501#section-6.3.9
     */
    public function lsub(string $reference = '', string $pattern = '*'): ResponseCollection;

    /**
     * Get the personal, other users' and shared mailbox namespaces.
     *
     * Requires IMAP4rev2 or the NAMESPACE capability on IMAP4rev1.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#section-6.3.10
     * @see https://www.rfc-editor.org/rfc/rfc2342#section-5
     */
    public function namespace(): UntaggedResponse;

    /**
     * Get the requested status items for a mailbox without selecting it.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-status-command
     */
    public function status(string $folder = 'INBOX', array $items = ['MESSAGES', 'UNSEEN', 'UIDNEXT', 'UIDVALIDITY']): UntaggedResponse;

    /**
     * Add, remove, or replace message flags using '+', '-', or null as the mode.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-store-command
     * @see https://datatracker.ietf.org/doc/html/rfc7162#section-3.1.3
     */
    public function store(array|int|string $set, array|string $flags, ?string $mode = '+', bool $silent = true, ImapIdentifier $identifier = ImapIdentifier::Uid, StoreModifierInterface ...$modifiers): StoreResult;

    /**
     * Add a message to a mailbox with optional flags and an internal date.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-append-command
     */
    public function append(string $folder, #[SensitiveParameter] LiteralStream|string $message, ?array $flags = null, ?DateTimeInterface $date = null): AppendResult;

    /**
     * Copy messages from the selected mailbox to the destination mailbox.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-copy-command
     */
    public function copy(array|int|string $set, string $folder, ImapIdentifier $identifier = ImapIdentifier::Uid): TransferResult;

    /**
     * Move messages from the selected mailbox to the destination mailbox.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-move-command
     */
    public function move(array|int|string $set, string $folder, ImapIdentifier $identifier = ImapIdentifier::Uid): TransferResult;

    /**
     * Create a mailbox and return any LIST responses from the server.
     *
     * @return ResponseCollection<array-key, UntaggedResponse>
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-create-command
     */
    public function create(string $folder): ResponseCollection;

    /**
     * Delete the specified mailbox.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-delete-command
     */
    public function delete(string $folder): TaggedResponse;

    /**
     * Rename an existing mailbox.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-rename-command
     */
    public function rename(string $oldPath, string $newPath): TaggedResponse;

    /**
     * Add a mailbox to the subscription list.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-subscribe-command
     */
    public function subscribe(string $folder): TaggedResponse;

    /**
     * Remove a mailbox from the subscription list.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-unsubscribe-command
     */
    public function unsubscribe(string $folder): TaggedResponse;

    /**
     * Get resource usage and limits for a quota root.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9208#name-getquota
     */
    public function getQuota(string $root): UntaggedResponse;

    /**
     * Get the quota roots for a mailbox and their associated quota information.
     *
     * @return ResponseCollection<array-key, UntaggedResponse>
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9208#name-getquotaroot
     */
    public function getQuotaRoot(string $mailbox): ResponseCollection;
}
