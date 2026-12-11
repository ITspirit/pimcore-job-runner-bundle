// Studio plugin of the bundle (Module Federation remote, like Pimcore's studio-example-bundle).
// Output: ../../public/studio/build/<build-id>/, packed into ../../build-dist/build-<id>.zip
// (committed) by `npm run build`; served via assets:install at /bundles/jobrunner/.
import { defineConfig } from '@rsbuild/core'
import { pluginReact } from '@rsbuild/plugin-react'
import { pluginModuleFederation } from '@module-federation/rsbuild-plugin'
import { pluginGenerateEntrypoints, pluginWriteBuildId } from '@pimcore/studio-ui-bundle/rsbuild/plugins'
import { createDynamicRemote } from '@pimcore/studio-ui-bundle/rsbuild/utils'
import { getBuildGroupId } from '@pimcore/studio-ui-bundle/bundler/build-id'
import path from 'path'
import fs from 'fs'
import packages from './package.json'

const name = 'job_runner'
const buildId = getBuildGroupId(__dirname)
const buildRoot = path.resolve(__dirname, '..', '..', 'public', 'studio', 'build')
const buildPath = path.resolve(buildRoot, buildId)
const assetPrefix = '/bundles/jobrunner/studio/build/' + buildId

fs.rmSync(buildRoot, { recursive: true, force: true })
fs.mkdirSync(buildPath, { recursive: true })

export default defineConfig({
  mode: 'production',
  source: {
    entry: { main: './js/src/main.ts' },
    decorators: { version: 'legacy' }
  },
  output: {
    manifest: true,
    assetPrefix,
    distPath: { root: buildPath }
  },
  tools: {
    bundlerChain: (chain) => { chain.output.uniqueName(name) }
  },
  plugins: [
    pluginWriteBuildId({ buildId }),
    pluginGenerateEntrypoints(),
    pluginReact(),
    pluginModuleFederation({
      name,
      filename: 'static/js/remoteEntry.js',
      exposes: { '.': './js/src/plugins.ts' },
      dts: false,
      remotes: {
        '@pimcore/studio-ui-bundle': createDynamicRemote('pimcore_studio_ui_bundle')
      },
      shared: {
        ...packages.dependencies,
        react: { singleton: true, eager: true, requiredVersion: false },
        'react-dom': { singleton: true, eager: true, requiredVersion: false }
      }
    })
  ]
})
