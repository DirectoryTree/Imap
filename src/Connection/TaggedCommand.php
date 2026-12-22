<?php

namespace DirectoryTree\Imap\Connection;

use DirectoryTree\Imap\Connection\Responses\Response;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;
use DirectoryTree\Imap\Enums\ImapCommandName;
use DirectoryTree\Imap\Support\Assert;
use InvalidArgumentException;
use SensitiveParameter;
use Stringable;

class TaggedCommand implements Stringable
{
    /**
     * The command name as sent to the server.
     */
    protected string $name;

    /**
     * The arguments for this execution of the command.
     *
     * @var array<string|array{string, string}|ImapCommandArgument>
     */
    protected array $tokens;

    /**
     * Whether the command's arguments must be redacted.
     */
    protected bool $sensitive;

    /**
     * Redacted commands retain the original literal markers for display.
     */
    protected bool $redacted = false;

    /**
     * The compiled command lines.
     *
     * @var ImapCommandLine[]|null
     */
    protected ?array $compiled = null;

    /**
     * Capture the command's arguments for a single tagged exchange.
     */
    public function __construct(protected string $tag, #[SensitiveParameter] CommandInterface $command)
    {
        $this->name = $command->name();

        // Only built-in commands can supply the state and redaction rules for reserved names.
        if ($command::class !== ImapCommand::class) {
            Assert::isValidExtensionCommandName($this->name);
        }

        $this->tokens = $command->tokens();
        $this->sensitive = $command->isSensitive();
    }

    /**
     * Get the IMAP tag.
     */
    public function tag(): string
    {
        return $this->tag;
    }

    /**
     * Get the IMAP command name.
     */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * Get the built-in command type, if any.
     */
    public function type(): ?ImapCommandName
    {
        return ImapCommandName::tryFrom($this->name);
    }

    /**
     * Determine whether the command's arguments must be redacted.
     */
    public function isSensitive(): bool
    {
        return $this->sensitive;
    }

    /**
     * Determine whether the response completes this command.
     */
    public function isCompletedBy(Response $response): bool
    {
        return $response instanceof TaggedResponse && $response->tag()->is($this->tag);
    }

    /**
     * Get the IMAP tokens.
     *
     * @return array<string|array{string, string}|ImapCommandArgument>
     */
    public function tokens(): array
    {
        return $this->tokens;
    }

    /**
     * Compile the command into lines for transmission.
     *
     * @return ImapCommandLine[]
     */
    public function compile(): array
    {
        if (is_array($this->compiled)) {
            return $this->compiled;
        }

        $lines = [];

        $line = trim(new ImapCommandPart($this->tag).' '.$this->name);

        foreach ($this->parts() as $token) {
            if (! is_array($token)) {
                $line .= new ImapCommandPart($token);

                continue;
            }

            Assert::isValidLiteralToken($token);

            [$marker, $literal] = $token;

            $size = $this->parseLiteralSize($marker);

            if (! $this->redacted) {
                Assert::hasValidLiteralSize($literal, $size);
            }

            Assert::hasNoNullBytes($literal);

            $synchronizing = ! str_contains($marker, '+');

            // Only the final line of APPEND contains the message itself.
            $lines[] = new ImapCommandLine(
                value: $line.$marker,
                synchronizing: $synchronizing,
                capability: match (true) {
                    $synchronizing => null,
                    $size > 4096 => 'LITERAL+',
                    default => 'LITERAL-',
                },
                sensitive: $this->sensitive && $this->type() !== ImapCommandName::Append,
            );

            $line = $literal;
        }

        $lines[] = new ImapCommandLine($line, sensitive: $this->sensitive);

        return $this->compiled = $lines;
    }

    /**
     * Parse the byte count declared by a literal marker.
     */
    protected function parseLiteralSize(#[SensitiveParameter] string $marker): int
    {
        if (! preg_match('/\A\(?\{(\d+)\+?\}\z/', $marker, $matches)) {
            throw new InvalidArgumentException('Invalid IMAP literal marker.');
        }

        return (int) $matches[1];
    }

    /**
     * Separate command arguments with spaces while preserving their internal syntax.
     *
     * @return iterable<string|array{string, string}>
     */
    protected function parts(): iterable
    {
        foreach ($this->tokens as $token) {
            yield ' ';

            if ($token instanceof ImapCommandArgument) {
                yield from $token->parts;
            } else {
                yield $token;
            }
        }
    }

    /**
     * Redact sensitive arguments while preserving the original literal markers.
     */
    public function redacted(): static
    {
        if (! $this->sensitive || $this->redacted) {
            return $this;
        }

        $command = clone $this;
        $command->compiled = null;
        $command->redacted = true;
        $command->tokens = array_map(
            fn ($token) => is_array($token) ? [$token[0], '[redacted]'] : '[redacted]',
            $this->tokens,
        );

        return $command;
    }

    /**
     * Get the command as a string.
     */
    public function __toString(): string
    {
        return implode("\r\n", $this->compile());
    }
}
