// Tests of tools/check-vulnerabilities.mjs:  node --test tools/
import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'
import { test } from 'node:test'
import { fileURLToPath } from 'node:url'

const dir = path.dirname(fileURLToPath(import.meta.url))
const check = (input) => spawnSync(process.execPath, [path.join(dir, 'check-vulnerabilities.mjs')], { input: typeof input === 'string' ? input : JSON.stringify(input), encoding: 'utf8' })
const assessed = JSON.parse(fs.readFileSync(path.join(dir, '..', 'docs', 'security', 'vex.openvex.json'), 'utf8')).statements[0].vulnerability.name
const bundled = JSON.parse(fs.readFileSync(path.join(dir, '..', 'docs', 'security', 'studio-runtime-packages.json'), 'utf8'))[0].name

const report = (vulnerabilities) => ({
  auditReportVersion: 2,
  vulnerabilities,
  metadata: { vulnerabilities: { info: 0, low: 0, moderate: Object.keys(vulnerabilities).length, high: 0, critical: 0, total: Object.keys(vulnerabilities).length }, dependencies: { prod: 10, dev: 5, total: 15 } }
})
const advisory = (name, id) => ({ name, severity: 'moderate', via: [{ source: 1, name, url: `https://github.com/advisories/${id}`, severity: 'moderate', range: '<1' }], effects: [], range: '<1', nodes: [`node_modules/${name}`] })

test('an audit without advisories passes', () => {
  const result = check(report({}))
  assert.equal(result.status, 0, result.stderr)
  assert.match(result.stdout, /^0 advisories reported/m)
})

test('an audit whose advisories are all assessed passes', () => {
  const result = check(report({ 'some-build-tool': advisory('some-build-tool', assessed), parent: { name: 'parent', severity: 'moderate', via: ['some-build-tool'], effects: [], range: '*', nodes: [] } }))
  assert.equal(result.status, 0, result.stderr)
  assert.match(result.stdout, /^1 advisories reported/m)
})

test('an advisory without a statement fails', () => {
  const result = check(report({ 'some-build-tool': advisory('some-build-tool', 'GHSA-0000-0000-0000') }))
  assert.equal(result.status, 1)
  assert.match(result.stderr, /GHSA-0000-0000-0000.*no statement/)
})

test('"component not present" for a package that is in the archive fails', () => {
  const result = check(report({ [bundled]: advisory(bundled, assessed) }))
  assert.equal(result.status, 1)
  assert.match(result.stderr, /is in the plugin archive/)
})

test('an error of the registry is not "no advisories"', () => {
  for (const input of [
    { error: { code: 'ENOAUDIT', summary: 'audit endpoint returned an error' } },
    { message: 'request to https://registry.npmjs.org/-/npm/v1/security/advisories/bulk failed' },
    {},
    [],
    null
  ]) {
    const result = check(input)
    assert.equal(result.status, 1, JSON.stringify(input))
    assert.match(result.stderr, /did not return a valid report/)
    assert.equal(result.stdout, '')
  }
})

test('an incomplete report fails', () => {
  const noMetadata = report({})
  delete noMetadata.metadata
  const noVulnerabilities = report({})
  delete noVulnerabilities.vulnerabilities
  const otherVersion = { ...report({}), auditReportVersion: 3 }
  const nothingAudited = report({})
  nothingAudited.metadata.dependencies.total = 0
  const fewerEntries = report({})
  fewerEntries.metadata.vulnerabilities.total = 2
  const noVia = report({ broken: { name: 'broken', severity: 'high' } })
  for (const input of [noMetadata, noVulnerabilities, otherVersion, nothingAudited, fewerEntries, noVia, { ...report({}), vulnerabilities: [] }]) {
    const result = check(input)
    assert.equal(result.status, 1, JSON.stringify(input))
    assert.match(result.stderr, /valid report|incomplete/)
  }
})

test('input that is no JSON fails', () => {
  for (const input of ['', 'npm error audit endpoint returned an error', '{"auditReportVersion": 2, "vulnera']) {
    const result = check(input)
    assert.equal(result.status, 1, input)
    assert.match(result.stderr, /did not return JSON/)
  }
})
