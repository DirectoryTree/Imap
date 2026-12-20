<?php

namespace DirectoryTree\Imap\Connection;

use InvalidArgumentException;
use Stringable;

class ImapCommand implements Stringable
{
    private bool $redacted = false;

    /**
     * The compiled command lines.
     *
     * @var ImapCommandLine[]|null
     */
    protected ?array $compiled = null;

    /**
     * Constructor.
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

        $line = trim(new CommandPart($this->tag).' '.new CommandPart($this->command));

        foreach ($this->parts() as $token) {
            if (is_array($token)) {
                // For tokens provided as arrays, the first element is a placeholder
                // (for example, "{20}") that signals a literal value will follow.
                // The second element holds the actual literal content.
                if (count($token) !== 2 || ! is_string($token[0]) || ! is_string($token[1])) {
                    throw new InvalidArgumentException('Invalid IMAP literal token.');
                }

                [$length, $literal] = $token;

                $length = (string) new CommandPart($length);

                if (! preg_match('/\A\(?\{(\d+)\+?\}\z/', $length, $matches)) {
                    throw new InvalidArgumentException('Invalid IMAP literal marker.');
                }

                // Redacted commands retain the original marker for display only.
                if (! $this->redacted && (int) $matches[1] !== strlen($literal)) {
                    throw new InvalidArgumentException('IMAP literal length does not match its byte count.');
                }

                if (str_contains($literal, "\0")) {
                    throw new InvalidArgumentException('IMAP strings cannot contain NUL bytes.');
                }

                $lines[] = new ImapCommandLine(
                    value: $line.$length,
                    synchronizing: ! str_contains($length, '+'),
                );

                $line = $literal;
            } else {
                $line .= new CommandPart($token);
            }
        }

        $lines[] = new ImapCommandLine($line);

        return $this->compiled = $lines;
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
