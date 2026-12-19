// Studio plugin of the bundle (Module Federation remote, like Pimcore's studio-example-bundle).
// Output: ../../public/studio/build/<build-id>/, packed into ../../build-dist/build-<id>.zip
// (committed) by `npm run build`; served via assets:install at /bundles/jobrunner/.
import { defineConfig, type RsbuildPlugin } from '@rsbuild/core'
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

/**
 * Writes the npm packages whose code is in the built files (name, version, license) to
 * docs/security/studio-runtime-packages.json: the base of the runtime SBOM, of
 * THIRD_PARTY_LICENSES.md and of the VEX check (ADR-0024). package.json's "dependencies" do not say
 * this: some are provided by Studio at runtime, and build tools add runtime code of their own.
 * Outside assets/studio, whose files make the build id.
 */
const runtimePackagesFile = path.resolve(__dirname, '..', '..', 'docs', 'security', 'studio-runtime-packages.json')
const pluginRuntimePackages = (): RsbuildPlugin => ({
  name: 'job-runner:runtime-packages',
  setup (api) {
    api.onAfterBuild(({ stats }) => {
      const packages = new Map<string, { name: string, version: string, license: string }>()
      const visit = (modules: Array<{ nameForCondition?: string, modules?: unknown[] }> = []): void => {
        for (const module of modules) {
          visit(module.modules as Array<{ nameForCondition?: string, modules?: unknown[] }> | undefined)
          const file = module.nameForCondition ?? ''
          const at = file.lastIndexOf('/node_modules/')
          if (at === -1) continue
          const parts = file.slice(at + '/node_modules/'.length).split('/')
          const dir = path.join(file.slice(0, at), 'node_modules', ...(parts[0].startsWith('@') ? parts.slice(0, 2) : parts.slice(0, 1)))
          const manifest = JSON.parse(fs.readFileSync(path.join(dir, 'package.json'), 'utf8')) as { name: string, version: string, license?: string }
          packages.set(`${manifest.name}@${manifest.version}`, { name: manifest.name, version: manifest.version, license: manifest.license ?? '' })
        }
      }
      visit(stats?.toJson({ all: false, modules: true, nestedModules: true }).modules)
      const list = [...packages.values()].sort((a, b) => `${a.name}@${a.version}`.localeCompare(`${b.name}@${b.version}`))
      fs.mkdirSync(path.dirname(runtimePackagesFile), { recursive: true })
      fs.writeFileSync(runtimePackagesFile, JSON.stringify(list, null, 2) + '\n')
    })
  }
})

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
    pluginRuntimePackages(),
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
