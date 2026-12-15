<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Unit;

use Itspirit\JobRunnerBundle\Run\RunLog;
use PHPUnit\Framework\TestCase;

final class RunLogTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/job-runner-test-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/job-runner/*') ?: []);
        @rmdir($this->dir.'/job-runner');
        @rmdir($this->dir);
    }

    public function testAppendWritesEveryLineWithTimeAndStderrMarker(): void
    {
        $log = new RunLog($this->dir);
        self::assertSame(['', 0], $log->readFrom(7, 0));

        $log->append(7, "first\nsecond\n");
        $log->append(7, 'broken', true);

        $lines = explode("\n", rtrim($log->readFrom(7, 0)[0]));
        self::assertCount(3, $lines);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d \| first$/', $lines[0]);
        self::assertStringEndsWith(' | second', $lines[1]);
        self::assertStringEndsWith(' ! broken', $lines[2]);
        self::assertSame($this->dir.'/job-runner/7.log', $log->path(7));
    }

    public function testReadingContinuesWhereTheLastCallEnded(): void
    {
        $log = new RunLog($this->dir);
        $log->append(1, 'one');
        [$first, $offset] = $log->readFrom(1, 0);
        $log->append(1, 'two');
        file_put_contents($log->path(1), 'incomplete', \FILE_APPEND); // line still being written

        [$second, $next] = $log->readFrom(1, $offset);

        self::assertStringEndsWith("| one\n", $first);
        self::assertStringEndsWith("| two\n", $second);
        self::assertStringNotContainsString('one', $second);
        self::assertSame(['', $next], [$log->readFrom(1, $next)[0], $next]);
    }

    public function testATooLongLogIsCutToItsEndFromALineStart(): void
    {
        $log = new RunLog($this->dir);
        for ($i = 1; $i <= 100; ++$i) {
            $log->append(1, 'line '.$i);
        }

        [$tail, $offset] = $log->readFrom(1, 0, 100);

        self::assertLessThanOrEqual(100, \strlen($tail));
        self::assertMatchesRegularExpression('/^\d{4}-/', $tail);
        self::assertStringEndsWith("| line 100\n", $tail);
        self::assertSame(filesize($log->path(1)), $offset);
    }

    public function testALogStopsAtItsLimitWithALineSayingSo(): void
    {
        $log = new RunLog($this->dir, 1024 * 1024);
        $line = str_repeat('ä', 1000); // 2000 bytes
        for ($i = 0; $i < 600; ++$i) {
            $log->append(7, $line);
        }

        $text = (string) file_get_contents($log->path(7));
        self::assertLessThan(1024 * 1024 + 200, \strlen($text));
        self::assertTrue(mb_check_encoding($text, 'UTF-8'));
        self::assertStringEndsWith("Log truncated: it reached 1 MB (job_runner.max_log_size) - further output is dropped.\n", $text);
        self::assertSame(1, substr_count($text, 'Log truncated'));
    }
}
