<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Attribute;

/**
 * Registers a job class (implementing JobInterface) under a name, offered
 * like a console command when defining jobs (ADR-0008). The service must be
 * autoconfigured (as services of an application usually are).
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class AsJob
{
    public function __construct(
        public string $name,
        public string $description = '',
    ) {
    }
}
