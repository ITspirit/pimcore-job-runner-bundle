<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Unit;

use Itspirit\JobRunnerBundle\Execution\RunActionHandler;
use PHPUnit\Framework\TestCase;

final class RunActionHandlerTest extends TestCase
{
    public function testWebhookUrlsAreLoggedWithoutCredentialsQueryAndFragment(): void
    {
        self::assertSame('https://ci.example.org/build', RunActionHandler::loggedUrl('https://user:secret@ci.example.org/build?token=abc#x'));
        self::assertSame('http://localhost:8080/hook', RunActionHandler::loggedUrl('http://localhost:8080/hook'));
        self::assertSame('https://example.org', RunActionHandler::loggedUrl('https://example.org'));
        self::assertSame('(URL not shown)', RunActionHandler::loggedUrl('not a url'));
    }
}
