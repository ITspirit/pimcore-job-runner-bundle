<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Execution;

/**
 * Output of a process as whole lines: the chunks of a pipe end anywhere, a
 * line split between two chunks must not become two log lines (ADR-0019).
 * Lines end with "\n" ("\r\n" too).
 * Separate for stdout and stderr; the rest without line end is written by
 * flush() (end of the process) - or when it grows beyond MAX_LINE.
 */
final class LogLines
{
    /** A "line" this long is written even without line end. */
    public const int MAX_LINE = 64 * 1024;

    /** @var array{0: string, 1: string} incomplete line of stdout, stderr */
    private array $rest = ['', ''];

    private bool $received = false;

    /** @param \Closure(string, bool): void $write text of whole lines, whether from stderr */
    public function __construct(private readonly \Closure $write)
    {
    }

    public function add(string $output, bool $error): void
    {
        $this->received = true;
        $stream = (int) $error;
        $text = $this->rest[$stream].$output;
        $end = strrpos($text, "\n");
        if (false === $end) {
            if (\strlen($text) < self::MAX_LINE) {
                $this->rest[$stream] = $text;

                return;
            }
            $end = \strlen($text) - 1;
        }
        $this->rest[$stream] = (string) substr($text, $end + 1);
        ($this->write)(substr($text, 0, $end + 1), $error);
    }

    /** Whether output came since the last call. */
    public function received(): bool
    {
        $received = $this->received;
        $this->received = false;

        return $received;
    }

    /** Writes what is left of both streams. */
    public function flush(): void
    {
        foreach ($this->rest as $stream => $text) {
            if ('' !== $text) {
                $this->rest[$stream] = '';
                ($this->write)($text, 1 === $stream);
            }
        }
    }
}
