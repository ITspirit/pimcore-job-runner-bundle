<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Webpack;

use Pimcore\Bundle\StudioUiBundle\Build\BuildArchive;
use Pimcore\Bundle\StudioUiBundle\Build\BuildArchiveExtractionTrait;
use Pimcore\Bundle\StudioUiBundle\Build\BuildArchiveProviderInterface;

/**
 * The Studio plugin ships as archive (build-dist/), extracted to
 * public/studio/build by Studio's cache warmer - like Pimcore's own bundles.
 */
final class WebpackEntryPointProvider implements BuildArchiveProviderInterface
{
    use BuildArchiveExtractionTrait;

    public function getEntryPoints(): array
    {
        return ['exposeRemote'];
    }

    public function getOptionalEntryPoints(): array
    {
        return [];
    }

    protected function buildArchive(): BuildArchive
    {
        return new BuildArchive(
            archiveGlob: __DIR__.'/../../build-dist/build*.zip',
            targetDir: __DIR__.'/../../public/studio/build',
        );
    }
}
