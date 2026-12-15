<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Requests of the Job Runner's API that change something (not GET/HEAD)
 * must carry the header X-Requested-With: XMLHttpRequest - as the Studio
 * plugin sends it. Another site cannot send this header with the user's
 * session cookie (the browser asks the API first, CORS), so it cannot start
 * jobs or delete runs in the user's name (CSRF, ADR-0019).
 */
final class RequestGuardSubscriber implements EventSubscriberInterface
{
    public const string HEADER = 'X-Requested-With';

    public const string VALUE = 'XMLHttpRequest';

    /** Route names of the Job Runner's API (JobRunnerController). */
    private const string ROUTE_PREFIX = 'job_runner_';

    public static function getSubscribedEvents(): array
    {
        // after routing (32), before the controller
        return [KernelEvents::REQUEST => ['onRequest', 16]];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (\in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)
            || !str_starts_with((string) $request->attributes->get('_route', ''), self::ROUTE_PREFIX)
            || self::VALUE === $request->headers->get(self::HEADER)) {
            return;
        }
        $event->setResponse(new JsonResponse(['message' => 'job-runner.error.request-header', 'params' => []], 403));
    }
}
