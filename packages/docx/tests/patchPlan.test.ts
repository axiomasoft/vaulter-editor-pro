import { describe, expect, it } from 'vitest'
import {
  buildSourceMapPart,
  computeSha256Hex,
  createDocxSourceMap,
  decodeXmlPartUtf8Strict,
  extractRelIdsFromXmlSlice,
  reconstructPartBytesFromSlices,
  scanBodyParagraphRangesUtf16,
} from '../src/ooxml/sourceMap'
import { buildAndApplyPatchPlan } from '../src/ooxml/patchPlan'

describe('DO04 sourceMap and patchPlan', () => {
  const sampleXml =
    '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\r\n' +
    '<w:document><w:body>' +
    '<w:p><w:r><w:t>Alpha A</w:t></w:r></w:p>' +
    '😀<!-- comment before B -->\r\n' +
    '<w:p><w:r><w:t>Beta B</w:t></w:r></w:p>' +
    '<w:p><w:r><w:t>Gamma C</w:t></w:r><w:drawing r:embed="rIdChart1"/></w:p>' +
    '</w:body></w:document>'

  function makeFixture() {
    const originalBytes = new TextEncoder().encode(sampleXml)
    const xml = decodeXmlPartUtf8Strict(originalBytes)
    const ranges = scanBodyParagraphRangesUtf16(xml)
    expect(ranges).toHaveLength(3)

    const blocks = ranges.map((range, i) => {
      const slice = xml.slice(range.start, range.end)
      return {
        blockId: ['A', 'B', 'C'][i],
        ordinal: i,
        rangeUtf16: range,
        semanticDigest: computeSha256Hex(slice),
        relIds: extractRelIdsFromXmlSlice(slice),
        markKey: 'plain',
        regionType: 'paragraph',
      }
    })

    const part = buildSourceMapPart('word/document.xml', originalBytes, blocks)
    const sourceMap = createDocxSourceMap({
      sourceBytes: originalBytes,
      revisionId: 'rev-1',
      parts: [part],
    })

    return { originalBytes, xml, ranges, blocks, part, sourceMap }
  }

  it('reconstructs exact original bytes with emoji, XML comment, and CRLF using UTF-16 ranges', () => {
    const { originalBytes, xml, part } = makeFixture()
    const reconstructed = reconstructPartBytesFromSlices(xml, part.fragments)
    expect(reconstructed).toEqual(originalBytes)
  })

  it('returns identical bytes (noop) when nothing changes', () => {
    const { originalBytes, blocks, sourceMap } = makeFixture()
    const result = buildAndApplyPatchPlan({
      sourceMap,
      revisionId: 'rev-1',
      partName: 'word/document.xml',
      originalPartBytes: originalBytes,
      blocks: blocks.map((b) => ({
        blockId: b.blockId,
        ordinal: b.ordinal,
        text: b.blockId,
        semanticDigest: b.semanticDigest,
        relIds: b.relIds,
        markKey: b.markKey,
        regionType: b.regionType,
      })),
      availableMediaRelIds: new Set(['rIdChart1']),
    })

    expect(result.mode).toBe('noop')
    expect(result.outputBytes).toEqual(originalBytes)
  })

  it('patches only B in A/B/C while keeping A and C byte-for-byte identical', () => {
    const { originalBytes, xml, part, blocks, sourceMap } = makeFixture()
    const origA = xml.slice(part.fragments[0].rangeUtf16.start, part.fragments[0].rangeUtf16.end)
    const origC = xml.slice(part.fragments[2].rangeUtf16.start, part.fragments[2].rangeUtf16.end)

    const result = buildAndApplyPatchPlan({
      sourceMap,
      revisionId: 'rev-1',
      partName: 'word/document.xml',
      originalPartBytes: originalBytes,
      blocks: blocks.map((b, i) => ({
        blockId: b.blockId,
        ordinal: b.ordinal,
        text: i === 1 ? 'Beta B UPDATED' : b.blockId,
        semanticDigest: i === 1 ? computeSha256Hex('Beta B UPDATED') : b.semanticDigest,
        relIds: b.relIds,
        markKey: b.markKey,
        regionType: b.regionType,
      })),
      availableMediaRelIds: new Set(['rIdChart1']),
    })

    expect(result.mode).toBe('patch')
    expect(result.segments).toHaveLength(3)
    expect(result.segments?.[0]).toEqual({ kind: 'original', blockId: 'A', xml: origA })
    expect(result.segments?.[1].kind).toBe('generated')
    expect(result.segments?.[1].xml).toContain('Beta B UPDATED')
    expect(result.segments?.[2]).toEqual({ kind: 'original', blockId: 'C', xml: origC })

    const patchedXml = decodeXmlPartUtf8Strict(result.outputBytes!)
    expect(patchedXml).toContain('😀<!-- comment before B -->\r\n')
    expect(patchedXml).toContain(origA)
    expect(patchedXml).toContain(origC)
  })

  it('falls back to copy when a relationship changes', () => {
    const { originalBytes, blocks, sourceMap } = makeFixture()
    const result = buildAndApplyPatchPlan({
      sourceMap,
      revisionId: 'rev-1',
      partName: 'word/document.xml',
      originalPartBytes: originalBytes,
      blocks: blocks.map((b, i) => ({
        blockId: b.blockId,
        ordinal: b.ordinal,
        text: b.blockId,
        semanticDigest: b.semanticDigest,
        relIds: i === 2 ? ['rIdChart2'] : b.relIds,
        markKey: b.markKey,
        regionType: b.regionType,
      })),
      availableMediaRelIds: new Set(['rIdChart1', 'rIdChart2']),
    })

    expect(result.mode).toBe('copy_fallback')
    expect(result.reason).toBe('rel_changed')
  })

  it('falls back to copy when a required media asset is missing', () => {
    const { originalBytes, blocks, sourceMap } = makeFixture()
    const result = buildAndApplyPatchPlan({
      sourceMap,
      revisionId: 'rev-1',
      partName: 'word/document.xml',
      originalPartBytes: originalBytes,
      blocks: blocks.map((b) => ({
        blockId: b.blockId,
        ordinal: b.ordinal,
        text: b.blockId,
        semanticDigest: b.semanticDigest,
        relIds: b.relIds,
        markKey: b.markKey,
        regionType: b.regionType,
      })),
      availableMediaRelIds: new Set(),
    })

    expect(result.mode).toBe('copy_fallback')
    expect(result.reason).toBe('missing_media_asset')
  })

  it('falls back to copy when part digest changes externally', () => {
    const { blocks, sourceMap } = makeFixture()
    const modifiedBytes = new TextEncoder().encode(sampleXml + ' ')
    const result = buildAndApplyPatchPlan({
      sourceMap,
      revisionId: 'rev-1',
      partName: 'word/document.xml',
      originalPartBytes: modifiedBytes,
      blocks: blocks.map((b) => ({
        blockId: b.blockId,
        ordinal: b.ordinal,
        text: b.blockId,
        semanticDigest: b.semanticDigest,
        relIds: b.relIds,
        markKey: b.markKey,
        regionType: b.regionType,
      })),
    })

    expect(result.mode).toBe('copy_fallback')
    expect(result.reason).toBe('part_digest_mismatch')
  })
})
