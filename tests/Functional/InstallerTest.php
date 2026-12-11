<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Tests\Functional;

use Itspirit\JobRunnerBundle\Installer;
use Pimcore\Db;
use Pimcore\Test\KernelTestCase;

/** Job Runner permissions are created on install and removed on uninstall (ADR-0094). */
final class InstallerTest extends KernelTestCase
{
    public function testInstallCreatesThePermissionsAndUninstallRemovesThem(): void
    {
        self::bootKernel();
        $installer = \Pimcore::getContainer()->get(Installer::class);

        try {
            $installer->uninstall();
            self::assertSame([], $this->permissions());
            self::assertFalse($installer->isInstalled());

            $installer->install();
            $installer->install(); // idempotent

            self::assertTrue($installer->isInstalled());
            self::assertSame(array_fill_keys(Installer::PERMISSIONS, Installer::CATEGORY), $this->permissions());
        } finally {
            if (!$installer->isInstalled()) {
                $installer->install();
            }
        }
    }

    /** @return array<string, string> key => category */
    private function permissions(): array
    {
        $rows = Db::get()->fetchAllKeyValue('SELECT `key`, category FROM users_permission_definitions WHERE `key` LIKE ? ORDER BY FIELD(`key`, ?, ?, ?, ?)', ['job_runner_%', ...Installer::PERMISSIONS]);

        return array_map('strval', $rows);
    }
}
