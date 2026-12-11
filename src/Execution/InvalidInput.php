<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Execution;

use Symfony\Contracts\Translation\TranslatorInterface;

/** Invalid start input: translation key job-runner.error.* with its parameters, shown in Studio. */
final class InvalidInput extends \InvalidArgumentException
{
    /** @param array<string, string> $params */
    public function __construct(string $key, public readonly array $params = [])
    {
        parent::__construct($key);
    }

    /** The message as text (English, like the log and the system log), for where no Studio translates it. */
    public function text(TranslatorInterface $translator): string
    {
        $params = array_combine(array_map(static fn (string $name) => '{{'.$name.'}}', array_keys($this->params)), $this->params);

        return $translator->trans($this->getMessage(), $params, 'studio', 'en');
    }
}
