<?php

namespace DirectoryTree\Imap\Connection;

use DirectoryTree\Imap\Capabilities;
use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\Responses\Response;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Tokens\Token;
use DirectoryTree\Imap\Enums\ImapCommandName;
use DirectoryTree\Imap\Enums\ImapResponseCode;
use DirectoryTree\Imap\Enums\ImapResponseType;
use DirectoryTree\Imap\Enums\ImapSessionState;
use DirectoryTree\Imap\Exceptions\ImapResponseException;
use DirectoryTree\Imap\RequiresEnablementInterface;
use DirectoryTree\Imap\SelectionResult;
use DirectoryTree\Imap\UsesSequenceNumbersInterface;
use InvalidArgumentException;
use LogicException;
use SensitiveParameter;

/**
 * @internal
 */
class ImapSession
{
    /**
     * The capabilities advertised or enabled for this session.
     */
    protected Capabilities $capabilities;

    /**
     * The IDLE exchange that owns the connection, if any.
     */
    protected ?IdleSession $idle = null;

    /**
     * The current command and its responses, retained until the next command.
     */
    protected ?ImapCommandResult $result = null;

    /**
     * The current authentication and mailbox selection state.
     */
    protected ImapSessionState $state = ImapSessionState::NotAuthenticated;

    /**
     * The reply that confirmed the last successful SELECT or EXAMINE.
     */
    protected ?TaggedResponse $selection = null;

    /**
     * Start a fresh session before reading the server greeting.
     */
    public function __construct()
    {
        $this->capabilities = Capabilities::unknown();
    }

    /**
     * Begin collecting responses for the next command.
     */
    public function startCommand(TaggedCommand $command): void
    {
        $this->result = new ImapCommandResult($command);
    }

    /**
     * Get the result of the current command.
     */
    public function result(): ImapCommandResult
    {
        return $this->result ?? throw new LogicException('No command has been issued.');
    }

    /**
     * Determine whether the given command is awaiting completion.
     */
    public function isPending(ImapCommandName|TaggedCommand $command): bool
    {
        return $this->result?->isPending($command) ?? false;
    }

    /**
     * Get the responses collected for the current command.
     */
    public function responses(): ResponseCollection
    {
        return $this->result?->responses() ?? new ResponseCollection;
    }

    /**
     * Get the current snapshot without issuing a CAPABILITY command.
     */
    public function capabilities(): Capabilities
    {
        return $this->capabilities;
    }

    /**
     * Compare the reply objects because two connections can use the same command tag.
     */
    public function isSelected(SelectionResult $selection): bool
    {
        return $this->state === ImapSessionState::Selected
            && $this->selection === $selection->responses()->last()
            && $this->responses()->untagged(ImapResponseType::Bye)->isEmpty();
    }

    /**
     * Ensure the command and its parameters are compatible with the enabled extensions.
     */
    public function assertCapabilities(#[SensitiveParameter] object ...$parameters): void
    {
        foreach ($parameters as $parameter) {
            if ($parameter instanceof RequiresEnablementInterface
                && ($capability = $parameter->capability()) !== null) {
                $this->capabilities->require($capability, enabled: true);
            }

            if ($parameter instanceof UsesSequenceNumbersInterface
                && $this->capabilities->isEnabled('UIDONLY')
                && $parameter->usesSequenceNumbers()) {
                throw new InvalidArgumentException('Message sequence numbers cannot be used after enabling UIDONLY.');
            }
        }
    }

    /**
     * Apply a successful refresh and return the last raw CAPABILITY response.
     */
    public function applyCapabilityRefresh(): UntaggedResponse
    {
        $responses = $this->responses()->untagged();

        $capability = $responses->untagged(ImapResponseType::Capability)->last()
            ?? throw new ImapResponseException('Expected CAPABILITY response missing from server reply.');

        // A later [CAPABILITY ...] code can supersede the raw list we return.
        foreach ($responses as $response) {
            $this->updateCapabilities($response);
        }

        return $capability;
    }

    /**
     * Ensure the session permits a new command.
     */
    public function assertAllowed(#[SensitiveParameter] CommandInterface $command): void
    {
        if ($this->idle?->active()) {
            throw new LogicException('Finish the active IDLE session before sending another command.');
        }

        if ($this->isPending(ImapCommandName::Authenticate)) {
            throw new LogicException('Finish authentication before sending another command.');
        }

        if (! $command->isAllowedIn($this->state)) {
            throw new LogicException("Cannot issue {$command->name()} in the {$this->state->value} state.");
        }

        $this->assertCapabilities($command);
    }

    /**
     * Remember the IDLE exchange until it finishes or the session ends.
     */
    public function startIdle(IdleSession $idle): IdleSession
    {
        return $this->idle = $idle;
    }

    /**
     * Update the session and record the response for the current command.
     */
    public function handleResponse(Response $response): void
    {
        if ($response instanceof UntaggedResponse) {
            $this->handleUntagged($response);

            // IDLE streams updates directly to the caller. Keep only the shutdown reason.
            if ($this->idle?->active() && ! $response->is(ImapResponseType::Bye)) {
                return;
            }
        }

        if ($completion = $this->result?->addResponse($response)) {
            $this->handleCompletion($completion);
        }
    }

    /**
     * Update the session state and capabilities from an untagged response.
     */
    protected function handleUntagged(UntaggedResponse $response): void
    {
        if ($this->result === null && $response->is(ImapResponseType::PreAuth)) {
            $this->state = ImapSessionState::Authenticated;
        }

        if ($this->state === ImapSessionState::Selected
            && $response->isOk()
            && $response->code()?->is(ImapResponseCode::Closed)) {
            $this->state = ImapSessionState::Deselected;
        }

        $this->updateCapabilities($response);
    }

    /**
     * Update the session state and capabilities when a command completes.
     */
    protected function handleCompletion(TaggedResponse $response): void
    {
        if (! $name = $this->result->command()->type()) {
            return;
        }

        $successful = $response->successful();

        if (! $response->hasStatus('BAD')) {
            $this->state = $this->state->after($name, $successful);
        }

        if ($name === ImapCommandName::Idle) {
            $this->releaseIdle();
        }

        if ($successful) {
            match ($name) {
                ImapCommandName::Select, ImapCommandName::Examine => $this->selection = $response,
                ImapCommandName::Login, ImapCommandName::Authenticate => $this->capabilities = Capabilities::fromResponse($response),
                ImapCommandName::StartTls => $this->capabilities = Capabilities::unknown(),
                default => null,
            };
        }
    }

    /**
     * Update the advertised list or record extensions confirmed during ENABLE.
     */
    protected function updateCapabilities(UntaggedResponse $response): void
    {
        $update = match ($response->name()) {
            ImapResponseType::Capability->value => true,
            ImapResponseType::Ok->value,
            ImapResponseType::PreAuth->value => $response->code()?->is(ImapResponseCode::Capability),
            ImapResponseType::Enabled->value => $this->isPending(ImapCommandName::Enable),
            default => false,
        };

        if (! $update) {
            return;
        }

        // An explicit refresh must succeed before we can trust the new list.
        if ($this->isPending(ImapCommandName::Capability)) {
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
     * Invalidate the active IDLE session and release its handle.
     */
    public function releaseIdle(): void
    {
        $this->idle?->invalidate();
        $this->idle = null;
    }
}
