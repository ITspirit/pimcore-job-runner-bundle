<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Unit;

use Itspirit\JobRunnerBundle\Execution\LogLines;
use PHPUnit\Framework\TestCase;

final class LogLinesTest extends TestCase
{
    public function testLinesSplitBetweenChunksStayOneLinePerStream(): void
    {
        $written = [];
        $lines = new LogLines(static function (string $text, bool $error) use (&$written): void {
            $written[] = [$text, $error];
        });

        $lines->add('Step 1 of', false);
        $lines->add('half an err', true);
        self::assertSame([], $written);
        self::assertTrue($lines->received());
        self::assertFalse($lines->received());

        $lines->add(" 3\nStep 2", false);
        $lines->add("or\r\n", true);
        $lines->add(' of 3', false);
        $lines->flush();

        self::assertSame([["Step 1 of 3\n", false], ["half an error\r\n", true], ['Step 2 of 3', false]], $written);
    }

    public function testAVeryLongLineIsWrittenWithoutItsEnd(): void
    {
        $written = [];
        $lines = new LogLines(static function (string $text) use (&$written): void {
            $written[] = \strlen($text);
        });

        $lines->add(str_repeat('x', LogLines::MAX_LINE), false);
        $lines->add("y\n", false);

        self::assertSame([LogLines::MAX_LINE, 2], $written);
    }
}
