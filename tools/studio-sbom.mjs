#!/usr/bin/env node
// CycloneDX SBOM of the npm packages whose code is in the Studio plugin archive - from
// docs/security/studio-runtime-packages.json, which the build writes (ADR-0024).
// "npm sbom --omit=dev" does not say this: it lists what Studio provides at runtime and leaves out
// the runtime code build tools add.
//
//   node tools/studio-sbom.mjs <version> > job-runner-studio-runtime.cdx.json
import { createHash } from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const version = process.argv[2] ?? JSON.parse(fs.readFileSync(path.join(root, 'assets/studio/package.json'), 'utf8')).version
const packages = JSON.parse(fs.readFileSync(path.join(root, 'docs/security/studio-runtime-packages.json'), 'utf8'))
const purl = (name, v) => `pkg:npm/${name.startsWith('@') ? '%40' + name.slice(1) : name}@${v}`
const archives = fs.readdirSync(path.join(root, 'build-dist')).filter((file) => file.endsWith('.zip')).sort()

const bom = {
  bomFormat: 'CycloneDX',
  specVersion: '1.5',
  version: 1,
  metadata: {
    // no timestamp: the same sources give the same document
    component: {
      type: 'application',
      'bom-ref': 'job-runner-studio-plugin',
      name: 'job-runner-studio-plugin',
      version,
      description: 'Studio plugin archive of itspirit/pimcore-job-runner-bundle (build-dist)',
      licenses: [{ license: { id: 'MIT' } }],
      hashes: archives.map((file) => ({ alg: 'SHA-256', content: createHash('sha256').update(fs.readFileSync(path.join(root, 'build-dist', file))).digest('hex') }))
    }
  },
  components: packages.map((p) => ({
    type: 'library',
    'bom-ref': purl(p.name, p.version),
    name: p.name,
    version: p.version,
    purl: purl(p.name, p.version),
    ...(p.license === '' ? {} : { licenses: [{ license: { id: p.license } }] })
  })),
  dependencies: [{ ref: 'job-runner-studio-plugin', dependsOn: packages.map((p) => purl(p.name, p.version)) }]
}
process.stdout.write(JSON.stringify(bom, null, 2) + '\n')
