<?php

namespace DirectoryTree\Imap\Connection;

use DirectoryTree\Imap\Support\Assert;
use InvalidArgumentException;
use Stringable;

class ImapCommand implements Stringable
{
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
     * Create a tagged IMAP command with the given arguments.
     *
     * @param  array<string|array{string, string}|ImapCommandArgument>  $tokens
     */
    public function __construct(
        protected string $tag,
        protected string $command,
        protected array $tokens = [],
    ) {}

    /**
     * Get the IMAP tag.
     */
    public function tag(): string
    {
        return $this->tag;
    }

    /**
     * Get the IMAP command.
     */
    public function command(): string
    {
        return $this->command;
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

        $line = trim(new ImapCommandPart($this->tag).' '.new ImapCommandPart($this->command));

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

            $lines[] = new ImapCommandLine(
                value: $line.$marker,
                synchronizing: $synchronizing,
                capability: match (true) {
                    $synchronizing => null,
                    $size > 4096 => 'LITERAL+',
                    default => 'LITERAL-',
                },
            );

            $line = $literal;
        }

        $lines[] = new ImapCommandLine($line);

        return $this->compiled = $lines;
    }

    /**
     * Parse the byte count declared by a literal marker.
     */
    protected function parseLiteralSize(string $marker): int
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
     * Determine if the command contains sensitive arguments.
     */
    public function isSensitive(): bool
    {
        return in_array(strtoupper($this->command), ['LOGIN', 'AUTHENTICATE'], true);
    }

    /**
     * Get a redacted version of the command for safe exposure.
     */
    public function redacted(): ImapCommand
    {
        $command = new static($this->tag, $this->command, array_map(
            function (mixed $token) {
                return is_array($token)
                    ? [$token[0], '[redacted]']
                    : '[redacted]';
            }, $this->tokens)
        );

        $command->redacted = true;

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
