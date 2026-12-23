import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import { registerHooks } from 'node:module'
import { resolve, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'

const __dirname = dirname(fileURLToPath(import.meta.url))
const repoRoot = resolve(__dirname, '../..')

registerHooks({
  resolve(specifier, ctx, next) {
    try {
      return next(specifier, ctx)
    } catch (err) {
      if (specifier.startsWith('./') || specifier.startsWith('../')) {
        return next(specifier + '.ts', ctx)
      }
      throw err
    }
  },
})

const manifestRaw = await readFile(resolve(repoRoot, 'contracts/host/v1/module.json'), 'utf8')
const manifest = JSON.parse(manifestRaw)

assert.equal(manifest.schema, 'vaulter.host.module/v1')
assert.equal(manifest.module, '@vaulter/editor-pro-docx')
assert.ok(Array.isArray(manifest.capabilities) && manifest.capabilities.includes('docx.roundtrip'))
assert.ok(Array.isArray(manifest.ports?.required) && manifest.ports.required.includes('zipReader'))
assert.ok(Array.isArray(manifest.ports?.optional) && manifest.ports.optional.includes('externalProvider'))

const docx = await import(resolve(repoRoot, 'packages/docx/src/index.ts'))
for (const name of manifest.exports.pipeline) {
  assert.equal(typeof docx[name], 'function', `Missing pipeline export: ${name}`)
}
for (const name of manifest.exports.validation) {
  assert.ok(name in docx, `Missing validation export: ${name}`)
}

// Verify minimal port installation without optional provider and context switch.
const exportedA = await docx.exportDocx(
  { type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text: 'ctx-a' }] }] },
  { profile: 'strict-ooxml', sourceMarker: { documentId: 'doc-a', generation: 1, position: 1 } },
)
assert.equal(exportedA.blocked, false)
assert.ok(exportedA.binary instanceof Uint8Array)

const importedA = await docx.importDocx(exportedA.binary, {
  profile: 'strict-ooxml',
  zipReader: docx.browserZipReader,
})
assert.equal(importedA.blocked, false)
assert.deepEqual(importedA.semantic.paragraphs, ['ctx-a'])

// Switch context to a different documentId/generation and verify isolation.
const exportedB = await docx.exportDocx(
  { type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text: 'ctx-b' }] }] },
  { profile: 'discussions', sourceMarker: { documentId: 'doc-b', generation: 2, position: 5 } },
)
assert.equal(exportedB.blocked, false)
assert.equal(exportedB.report.source_marker?.documentId, 'doc-b')
assert.equal(exportedB.report.profile, 'discussions')

console.log('host-contract: OK')
