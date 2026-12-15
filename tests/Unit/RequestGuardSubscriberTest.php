<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Unit;

use Itspirit\JobRunnerBundle\EventSubscriber\RequestGuardSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class RequestGuardSubscriberTest extends TestCase
{
    public function testChangingRequestsOfTheJobRunnerNeedTheHeader(): void
    {
        self::assertSame(403, $this->guard('POST', 'job_runner_start')?->getStatusCode());
        self::assertSame(403, $this->guard('DELETE', 'job_runner_definition_delete')?->getStatusCode());
        self::assertNull($this->guard('POST', 'job_runner_start', ['X-Requested-With' => 'XMLHttpRequest']));
        self::assertNull($this->guard('GET', 'job_runner_runs'));
        self::assertNull($this->guard('POST', 'other_route'));
    }

    /** @param array<string, string> $headers */
    private function guard(string $method, string $route, array $headers = []): ?\Symfony\Component\HttpFoundation\Response
    {
        $request = Request::create('/pimcore-studio/api/job-runner/x', $method, server: array_combine(
            array_map(static fn (string $name) => 'HTTP_'.strtoupper(str_replace('-', '_', $name)), array_keys($headers)),
            array_values($headers),
        ));
        $request->attributes->set('_route', $route);
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
        (new RequestGuardSubscriber())->onRequest($event);

        return $event->getResponse();
    }
}
