<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle;

use Itspirit\JobRunnerBundle\DependencyInjection\LogChannelPass;
use Pimcore\Bundle\GenericExecutionEngineBundle\PimcoreGenericExecutionEngineBundle;
use Pimcore\Extension\Bundle\AbstractPimcoreBundle;
use Pimcore\Extension\Bundle\Installer\InstallerInterface;
use Pimcore\HttpKernel\Bundle\DependentBundleInterface;
use Pimcore\HttpKernel\BundleCollection\BundleCollection;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Job Runner: background jobs for Pimcore Studio. Configuration key and
 * permissions are named job_runner(_*), without vendor prefix.
 */
final class JobRunnerBundle extends AbstractPimcoreBundle implements DependentBundleInterface
{
    /** Every run is a run of Pimcore's Generic Execution Engine - enabled with this bundle. */
    public static function registerDependentBundles(BundleCollection $collection): void
    {
        $collection->addBundle(new PimcoreGenericExecutionEngineBundle());
    }

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new LogChannelPass());
    }

    public function getNiceName(): string
    {
        return 'Job Runner';
    }

    public function getDescription(): string
    {
        return 'Define, start, schedule and monitor background jobs in Pimcore Studio.';
    }

    public function getInstaller(): InstallerInterface
    {
        /** @var Installer */
        return $this->container->get(Installer::class);
    }

    public function getPath(): string
    {
        return \dirname(__DIR__);
    }
}
