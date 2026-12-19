<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Unit;

use Itspirit\JobRunnerBundle\Run\EmailRecipientPolicy;
use PHPUnit\Framework\TestCase;

final class EmailRecipientPolicyTest extends TestCase
{
    public function testWithoutDomainsEveryValidAddressIsAllowed(): void
    {
        $policy = new EmailRecipientPolicy();

        self::assertTrue($policy->allows('ops@example.com'));
        self::assertFalse($policy->allows('not an address'));
    }

    public function testOnlyAddressesOfTheDomainsAreAllowed(): void
    {
        $policy = new EmailRecipientPolicy(['Example.com', '@example.org ']);

        self::assertTrue($policy->allows('ops@EXAMPLE.com'));
        self::assertTrue($policy->allows('ops@example.org'));
        self::assertFalse($policy->allows('ops@sub.example.com'));
        self::assertFalse($policy->allows('ops@example.com.evil.test'));
        self::assertSame([['a@example.com'], ['b@evil.test', 'c']], $policy->split(['a@example.com', 'b@evil.test', 'c']));
    }
}
