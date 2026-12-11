<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Unit;

use Itspirit\JobRunnerBundle\Installer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;

/**
 * Every translation key the Job Runner names literally (Studio plugin, PHP)
 * and its permissions exist in English and German, and both files have the
 * same keys - Studio shows a missing key as is.
 */
final class TranslationsTest extends TestCase
{
    private const string BUNDLE = __DIR__.'/../..';

    /** Names that look like keys but are browser storage keys or event names. */
    private const array NOT_TRANSLATED = ['job-runner.jobs-view', 'job-runner.runs-refresh', 'job-runner.run-ended'];

    public function testUsedKeysAndPermissionsAreTranslatedInEnglishAndGerman(): void
    {
        $en = Yaml::parseFile(self::BUNDLE.'/translations/studio.en.yaml');
        $de = Yaml::parseFile(self::BUNDLE.'/translations/studio.de.yaml');
        self::assertSame([], array_values(array_diff(array_keys($en), array_keys($de))), 'only in English');
        self::assertSame([], array_values(array_diff(array_keys($de), array_keys($en))), 'only in German');

        $used = array_map(static fn (string $permission) => 'user-management.permissions.'.$permission, Installer::PERMISSIONS);
        foreach ((new Finder())->files()->in([self::BUNDLE.'/assets/studio/js/src', self::BUNDLE.'/src'])->name(['*.ts', '*.tsx', '*.php']) as $file) {
            preg_match_all('/[\'"`](job-runner\.[A-Za-z0-9_.\-]*[A-Za-z0-9_\-])[\'"`]/', $file->getContents(), $matches);
            $used = [...$used, ...$matches[1]];
        }
        $missing = array_values(array_diff(array_unique($used), array_keys($en), self::NOT_TRANSLATED));
        self::assertSame([], $missing);
    }
}
