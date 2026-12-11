<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle;

use Pimcore\Db;
use Pimcore\Extension\Bundle\Installer\SettingsStoreAwareInstaller;
use Pimcore\Model\User\Permission\Definition;

/**
 * Creates the user permissions of the Job Runner (category "Job Runner");
 * uninstalling removes them again. Admins have every permission anyway.
 */
final class Installer extends SettingsStoreAwareInstaller
{
    public const string CATEGORY = 'Job Runner';

    /** See the job, its runs and logs */
    public const string VIEW = 'job_runner_view';
    /** Start released jobs, cancel own runs */
    public const string EXECUTE = 'job_runner_execute';
    /** Create and edit job definitions */
    public const string DEFINE = 'job_runner_define';
    /** Everything: settings, all runs */
    public const string ADMIN = 'job_runner_admin';

    public const array PERMISSIONS = [self::VIEW, self::EXECUTE, self::DEFINE, self::ADMIN];

    public function install(): void
    {
        foreach (self::PERMISSIONS as $permission) {
            Definition::create($permission)->setCategory(self::CATEGORY)->save();
        }

        parent::install();
    }

    public function uninstall(): void
    {
        // Pimcore's permission definition has no delete(), like its own bundle installers.
        foreach (self::PERMISSIONS as $permission) {
            Db::get()->delete('users_permission_definitions', ['`key`' => $permission]);
        }

        parent::uninstall();
    }
}
