import { describe, expect, it } from 'vitest'
import {
  LegacyImportRegistry,
  createDocLegacyAdapter,
  createOdtLegacyAdapter,
  detectLegacyFormat,
  exportDocx,
  mergeLegacyDiagnostics,
  type LegacyDiagnostic,
} from '../src'

function makeFakeZipBytes(marker: string): Uint8Array {
  const header = new Uint8Array([0x50, 0x4b, 0x03, 0x04])
  const body = new TextEncoder().encode(`mimetype${marker}`)
  const out = new Uint8Array(header.length + body.length)
  out.set(header, 0)
  out.set(body, header.length)
  return out
}

function makeFakeOle2Bytes(marker: string): Uint8Array {
  const header = new Uint8Array([0xd0, 0xcf, 0x11, 0xe0, 0xa1, 0xb1, 0x1a, 0xe1])
  const body = new TextEncoder().encode(marker)
  const out = new Uint8Array(header.length + body.length)
  out.set(header, 0)
  out.set(body, header.length)
  return out
}

async function makeMinimalDocxBytes(text = 'Hello from legacy conversion'): Promise<Uint8Array> {
  const res = await exportDocx({
    type: 'doc',
    content: [
      {
        type: 'paragraph',
        content: [{ type: 'text', text }],
      },
    ],
  })
  if (!res.binary) {
    throw new Error('Failed to build minimal DOCX fixture')
  }
  return res.binary
}

describe('DO09 legacy import adapters & registry', () => {
  it('detects format by signature regardless of renamed extension', () => {
    const odtBytes = makeFakeZipBytes('application/vnd.oasis.opendocument.text')
    const detected = detectLegacyFormat(odtBytes, 'renamed.doc')

    expect(detected.format).toBe('odt')
    expect(detected.ambiguous).toBe(false)
    expect(detected.extensionMatches).toBe(false)
    expect(detected.extension).toBe('doc')
  })

  it('does not promise DOC support when only ODT adapter is registered', () => {
    const registry = new LegacyImportRegistry()
    registry.register(createOdtLegacyAdapter())

    expect(registry.has('odt')).toBe(true)
    expect(registry.has('doc')).toBe(false)
  })

  it('preserves ODT stage diagnostics even when final DOCX import is clean', async () => {
    const cleanDocx = await makeMinimalDocxBytes('ODT list and image')
    const registry = new LegacyImportRegistry()
    registry.register(
      createOdtLegacyAdapter({
        converter: async () => ({
          docxBytes: cleanDocx,
          uncompressedBytes: 1024,
          diagnostics: [
            {
              code: 'odt_list_style_simplified',
              severity: 'warning',
              feature: 'list',
              location: 'content.xml',
              action: 'degraded',
              message: 'Custom ODT list numbering simplified.',
              stageId: 'convert',
              sourceCoord: 'odt:content.xml#list[1]',
            },
          ],
        }),
      }),
    )

    const odtBytes = makeFakeZipBytes('application/vnd.oasis.opendocument.text')
    const result = await registry.importDocument(odtBytes, { fileName: 'sample.odt' })

    expect(result.cancelled).toBe(false)
    expect(result.blocked).toBe(false)
    expect(result.docxBytes).not.toBeNull()
    expect(result.diagnostics.some((d) => d.code === 'odt_list_style_simplified' && d.stageId === 'convert' && d.sourceCoord === 'odt:content.xml#list[1]')).toBe(true)
  })

  it('blocks encrypted files and keeps original bytes unchanged', async () => {
    const encrypted = makeFakeOle2Bytes('EncryptedPackage')
    const snapshot = new Uint8Array(encrypted)
    const registry = new LegacyImportRegistry()
    registry.register(createDocLegacyAdapter())

    const result = await registry.importDocument(encrypted, { fileName: 'secret.doc' })

    expect(result.blocked).toBe(true)
    expect(result.docxBytes).toBeNull()
    expect(result.sourcePreserved).toBe(true)
    expect(encrypted).toEqual(snapshot)
  })

  it('enforces shared budget across stages including final DOCX import', async () => {
    const cleanDocx = await makeMinimalDocxBytes('Budget check')
    const registry = new LegacyImportRegistry()
    registry.register(
      createOdtLegacyAdapter({
        converter: async () => ({
          docxBytes: cleanDocx,
          uncompressedBytes: 1000,
        }),
      }),
    )

    const odtBytes = makeFakeZipBytes('application/vnd.oasis.opendocument.text')
    const result = await registry.importDocument(odtBytes, {
      fileName: 'budget.odt',
      maxUncompressedBytes: 1500, // 1000 in convert + >500 in DOCX import
    })

    expect(result.blocked).toBe(true)
    expect(result.docxBytes).toBeNull()
    expect(result.diagnostics.some((d) => d.code === 'legacy_budget_exceeded' && d.stageId === 'import_docx')).toBe(true)
  })

  it('handles cancellation between conversion and output delivery with cleanup', async () => {
    const cleanDocx = await makeMinimalDocxBytes('Cancel check')
    const controller = new AbortController()
    let cleanedUp = false

    const registry = new LegacyImportRegistry()
    registry.register(
      createDocLegacyAdapter({
        converter: async () => {
          controller.abort()
          return { docxBytes: cleanDocx, uncompressedBytes: 100 }
        },
      }),
    )

    const docBytes = makeFakeOle2Bytes('WordDocument table')
    const snapshot = new Uint8Array(docBytes)
    const result = await registry.importDocument(docBytes, {
      fileName: 'report.doc',
      signal: controller.signal,
      onCleanup: () => {
        cleanedUp = true
      },
    })

    expect(result.cancelled).toBe(true)
    expect(result.blocked).toBe(true)
    expect(result.docxBytes).toBeNull()
    expect(cleanedUp).toBe(true)
    expect(docBytes).toEqual(snapshot)
  })

  it('rolls back cleanly by unregistering a format adapter', async () => {
    const registry = new LegacyImportRegistry()
    registry.register(createOdtLegacyAdapter())
    expect(registry.unregister('odt')).toBe(true)
    expect(registry.has('odt')).toBe(false)

    const odtBytes = makeFakeZipBytes('application/vnd.oasis.opendocument.text')
    const result = await registry.importDocument(odtBytes, { fileName: 'after-rollback.odt' })
    expect(result.docxBytes).toBeNull()
    expect(result.diagnostics.some((d) => d.code === 'converter_unavailable')).toBe(true)
  })

  it('merges diagnostics by strictest severity', () => {
    const info: LegacyDiagnostic = {
      code: 'i',
      severity: 'info',
      feature: 'f',
      location: 'l',
      action: 'degraded',
      message: 'info',
      stageId: 'convert',
      sourceCoord: 'odt:1',
    }
    const err: LegacyDiagnostic = {
      code: 'e',
      severity: 'error',
      feature: 'f',
      location: 'l',
      action: 'blocked',
      message: 'err',
      stageId: 'convert',
      sourceCoord: 'odt:2',
    }
    const merged = mergeLegacyDiagnostics([[info], [err]])
    expect(merged.blocked).toBe(true)
    expect(merged.diagnostics[0].code).toBe('e')
  })
})
