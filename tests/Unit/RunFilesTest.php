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

    public function testLongNamesAreCutAndKeepTheirExtension(): void
    {
        $files = new RunFiles($this->dir);

        $token = $files->storeUpload($this->source, str_repeat('a', 300).'.csv', 12);
        [, $name] = explode('/', $token);
        self::assertSame(RunFiles::NAME_BYTES, \strlen($name));
        self::assertStringEndsWith('a.csv', $name);
        self::assertLessThanOrEqual(190, \strlen($token), 'fits the table of uploads');
        self::assertNotNull($files->uploadPath($token, 12));
        self::assertTrue(RunFiles::hasType($name, ['csv']));

        // multi-byte characters are not cut in the middle
        [, $name] = explode('/', $files->storeUpload($this->source, str_repeat('ä', 200).'.xlsx'));
        self::assertLessThanOrEqual(RunFiles::NAME_BYTES, \strlen($name));
        self::assertTrue(mb_check_encoding($name, 'UTF-8'));
        self::assertStringEndsWith('ä.xlsx', $name);
        // no extension to keep
        self::assertSame(RunFiles::NAME_BYTES, \strlen(explode('/', $files->storeUpload($this->source, str_repeat('b', 300)))[1]));
    }

    public function testAnUploadCanBeRemovedAgain(): void
    {
        $files = new RunFiles($this->dir);
        $token = $files->storeUpload($this->source, 'import.csv', 12);
        $other = $files->storeUpload($this->source, 'import.csv', 12);

        $files->deleteUpload($token);
        $files->deleteUpload('../'.$other);

        self::assertNull($files->uploadPath($token));
        self::assertDirectoryDoesNotExist($this->dir.'/uploads/'.explode('/', $token)[0]);
        self::assertNotNull($files->uploadPath($other));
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
