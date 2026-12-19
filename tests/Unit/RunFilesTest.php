<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Unit;

use Itspirit\JobRunnerBundle\Run\RunFiles;
use PHPUnit\Framework\TestCase;

final class RunFilesTest extends TestCase
{
    private string $dir;

    private string $source;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/job-runner-files-'.bin2hex(random_bytes(4));
        $this->source = (string) tempnam(sys_get_temp_dir(), 'job-runner-source');
        file_put_contents($this->source, 'data');
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/3/*') ?: []);
        @rmdir($this->dir.'/3');
        (new RunFiles($this->dir))->deleteUploadsBefore(\PHP_INT_MAX);
        @rmdir($this->dir.'/uploads');
        @rmdir($this->dir);
        @unlink($this->source);
    }

    public function testFilesAreCopiedWithUniqueSafeNames(): void
    {
        $files = new RunFiles($this->dir);

        self::assertSame('export.csv', $files->store(3, $this->source, 'export.csv'));
        self::assertSame('export-2.csv', $files->store(3, $this->source, 'export.csv'));
        self::assertSame('passwd', $files->store(3, $this->source, '../../etc/passwd'));
        self::assertSame('Bericht _Mai_.pdf', $files->store(3, $this->source, 'Bericht (Mai).pdf'));

        self::assertSame('data', file_get_contents((string) $files->path(3, 'export-2.csv')));
        self::assertNull($files->path(3, '../3/export.csv'));
        self::assertNull($files->path(3, 'missing.csv'));
        self::assertNull($files->path(4, 'export.csv'));
    }

    public function testAnUploadBelongsToItsUploader(): void
    {
        $files = new RunFiles($this->dir);
        $token = $files->storeUpload($this->source, 'import.csv', 12);

        self::assertNotNull($files->uploadPath($token));
        self::assertNotNull($files->uploadPath($token, 12));
        self::assertNull($files->uploadPath($token, 13));
        self::assertNull($files->uploadPath(explode('/', $token)[0].'/.owner'));
    }

    public function testFileTypesAreCheckedByTheExtensionOfTheSafeName(): void
    {
        self::assertTrue(RunFiles::hasType('Import.CSV', ['csv', 'xlsx']));
        self::assertTrue(RunFiles::hasType('anything.exe', []));
        self::assertFalse(RunFiles::hasType('import.csv.php', ['csv']));
        self::assertFalse(RunFiles::hasType('csv', ['csv']));
        self::assertFalse(RunFiles::hasType('import.csv ', ['txt']));
    }
}
