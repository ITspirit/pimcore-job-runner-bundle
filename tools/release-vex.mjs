#!/usr/bin/env node
// The VEX document of a release: docs/security/vex.openvex.json with the product named by its
// version, so that it stays clear which version an assessment was made for (ADR-0027).
//
//   node tools/release-vex.mjs <version> <timestamp> > job-runner-bundle.openvex.json
//
// <timestamp>: ISO 8601, e.g. the date of the tagged commit - not the clock, so that the same
// tag gives the same document.
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const [version, timestamp] = process.argv.slice(2)
if (!/^\d+\.\d+\.\d+(-[0-9A-Za-z.]+)?$/.test(version ?? '') || Number.isNaN(Date.parse(timestamp ?? ''))) {
  console.error('usage: release-vex.mjs <version> <ISO timestamp>')
  process.exit(1)
}
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const vex = JSON.parse(fs.readFileSync(path.join(root, 'docs/security/vex.openvex.json'), 'utf8'))
const product = 'pkg:composer/itspirit/pimcore-job-runner-bundle'

vex['@id'] = `https://github.com/itspirit/pimcore-job-runner-bundle/releases/download/v${version}/job-runner-bundle.openvex.json`
vex.timestamp = new Date(timestamp).toISOString()
for (const statement of vex.statements) {
  for (const entry of statement.products) {
    if (entry['@id'] !== product) {
      console.error(`unexpected product ${entry['@id']} in the VEX document`)
      process.exit(1)
    }
    entry['@id'] = `${product}@${version}`
  }
}
process.stdout.write(JSON.stringify(vex, null, 2) + '\n')
