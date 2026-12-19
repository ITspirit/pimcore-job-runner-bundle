#!/usr/bin/env node
// Every known vulnerability of the plugin's npm dependencies must be assessed (ADR-0024):
//
//   npm audit --json | node tools/check-vulnerabilities.mjs      (cwd: assets/studio)
//
// fails if
// - an advisory npm reports has no statement in docs/security/vex.openvex.json,
// - a statement says "not_affected / component_not_present" for a package whose code is in the
//   plugin archive (docs/security/studio-runtime-packages.json),
// - an advisory hits a package that is in the archive and is not stated "fixed" or "not_affected",
// - THIRD_PARTY_LICENSES.md does not name a package that is in the archive.
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const read = (file) => JSON.parse(fs.readFileSync(path.join(root, file), 'utf8'))
const audit = JSON.parse(fs.readFileSync(0, 'utf8'))
const vex = read('docs/security/vex.openvex.json')
const runtime = new Set(read('docs/security/studio-runtime-packages.json').map((p) => p.name))
const licenses = fs.readFileSync(path.join(root, 'THIRD_PARTY_LICENSES.md'), 'utf8')
const errors = []

// advisory id -> packages npm names for it
const advisories = new Map()
for (const [name, entry] of Object.entries(audit.vulnerabilities ?? {})) {
  for (const via of entry.via ?? []) {
    if (typeof via !== 'object' || typeof via.url !== 'string') continue
    const id = via.url.split('/').pop()
    advisories.set(id, (advisories.get(id) ?? new Set()).add(via.name ?? name))
  }
}
const statements = new Map()
for (const statement of vex.statements ?? []) {
  statements.set(statement.vulnerability?.name, statement)
}
for (const [id, names] of advisories) {
  const statement = statements.get(id)
  const inArchive = [...names].filter((name) => runtime.has(name))
  if (statement === undefined) {
    errors.push(`${id} (${[...names].join(', ')}): no statement in docs/security/vex.openvex.json`)
    continue
  }
  if (inArchive.length > 0 && statement.status === 'not_affected' && statement.justification === 'component_not_present') {
    errors.push(`${id}: stated "component_not_present", but ${inArchive.join(', ')} is in the plugin archive`)
  }
  if (inArchive.length > 0 && !['fixed', 'not_affected'].includes(statement.status)) {
    errors.push(`${id}: ${inArchive.join(', ')} is in the plugin archive and the statement is "${statement.status}"`)
  }
}
for (const name of runtime) {
  if (!licenses.includes(name)) errors.push(`THIRD_PARTY_LICENSES.md does not name ${name}, which is in the plugin archive`)
}
for (const id of statements.keys()) {
  if (!advisories.has(id)) console.log(`note: ${id} is stated in the VEX document but no longer reported by npm audit`)
}
if (errors.length > 0) {
  console.error(errors.join('\n'))
  process.exit(1)
}
console.log(`${advisories.size} advisories reported by npm audit, all assessed; ${runtime.size} packages in the plugin archive, all listed`)
