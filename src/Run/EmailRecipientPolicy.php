<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Run;

/**
 * Where e-mail loggers may send run reports: with job_runner.email_domains
 * only to addresses of these domains. Asked when a definition is saved and
 * again right before a mail is sent - definitions of the configuration, older
 * ones and ones saved before the domains changed never pass the first check
 * (ADR-0022).
 */
final readonly class EmailRecipientPolicy
{
    /** @var list<string> */
    private array $domains;

    /** @param list<string> $domains lower case, without "@"; empty = any */
    public function __construct(array $domains = [])
    {
        $this->domains = array_map(static fn (string $domain) => strtolower(ltrim(trim($domain), '@')), $domains);
    }

    public function allows(string $email): bool
    {
        if (false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        return [] === $this->domains || \in_array(strtolower(substr((string) strrchr($email, '@'), 1)), $this->domains, true);
    }

    /**
     * @param list<string> $emails
     *
     * @return array{0: list<string>, 1: list<string>} allowed and refused addresses
     */
    public function split(array $emails): array
    {
        $allowed = array_values(array_filter($emails, $this->allows(...)));

        return [$allowed, array_values(array_diff($emails, $allowed))];
    }
}
