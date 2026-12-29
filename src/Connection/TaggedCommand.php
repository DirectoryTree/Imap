<?php

namespace DirectoryTree\Imap\Connection;

use DirectoryTree\Imap\Connection\Responses\Response;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;
use DirectoryTree\Imap\Enums\ImapCommandName;
use DirectoryTree\Imap\Enums\ImapRedaction;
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
     * @var array<ImapCommandArgument|LiteralStream|string|array{string, string}>
     */
    protected array $tokens;

    /**
     * The redaction policy for this command and its continuations.
     */
    public readonly ImapRedaction $redaction;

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
        $this->redaction = $command->redaction();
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
     * Determine whether the response completes this command.
     */
    public function isCompletedBy(Response $response): bool
    {
        return $response instanceof TaggedResponse && $response->tag()->is($this->tag);
    }

    /**
     * Get the IMAP tokens.
     *
     * @return array<ImapCommandArgument|LiteralStream|string|array{string, string}>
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
        $stream = null;

        $line = trim(new ImapCommandPart($this->tag).' '.$this->name);

        foreach ($this->parts() as $token) {
            if ($token instanceof LiteralStream) {
                $lines[] = new ImapCommandLine($line.'{'.$token->length.'}', synchronizing: true, literal: $stream);
                $stream = $token;
                $line = '';

                continue;
            }

            if (! is_array($token)) {
                $line .= new ImapCommandPart($token);

                continue;
            }

            Assert::isValidLiteralToken($token);

            [$marker, $literal] = $token;

            $size = $this->parseLiteralSize($marker);

            Assert::hasValidLiteralSize($literal, $size);
            Assert::hasNoNullBytes($literal);

            $synchronizing = ! str_contains($marker, '+');

            $lines[] = new ImapCommandLine(
                value: $line.$marker,
                synchronizing: $synchronizing,
                capability: match (true) {
                    $synchronizing => null,
                    $size > 4096 => 'LITERAL+',
                    default => 'LITERAL-',
                },
                literal: $stream,
            );

            $stream = null;
            $line = $literal;
        }

        $lines[] = new ImapCommandLine($line, literal: $stream);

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
     * @return iterable<LiteralStream|string|array{string, string}>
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
     * Get the tagged command without its arguments or compiled lines.
     */
    public function redacted(): static
    {
        if ($this->tokens === []) {
            return $this;
        }

        $command = clone $this;
        $command->tokens = [];
        $command->compiled = null;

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
