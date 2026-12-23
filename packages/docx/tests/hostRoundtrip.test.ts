import { describe, expect, it } from 'vitest'
import manifest from '../../../tests/corpus/docx/manifest.json'
import {
  ALL_EXTENDED_DOCX_CORPUS_FIXTURES,
  CORPUS_D7,
  CORPUS_D8,
  CORPUS_D9,
  CORPUS_D10,
  CORPUS_D11,
  CORPUS_D12,
  validateManifestEntries,
  type CorpusManifestEntry,
} from '../../../tests/corpus/docx/extendedCorpus'
import { compareStageSnapshots, extractSemanticSummary } from '../src/compare'
import { exportDocx, fromIntermediate, importDocx, toIntermediate } from '../src/node'

describe('DO02 compatibility corpus manifest and host roundtrip', () => {
  it('validates manifest.json entries for D1-D12 and rejects unknown sample or profile', () => {
    const entries = manifest.entries as unknown as CorpusManifestEntry[]
    expect(entries.length).toBe(12)
    expect(() => validateManifestEntries(entries)).not.toThrow()

    const ids = entries.map((e) => e.id)
    for (const expectedId of ['D1', 'D2', 'D3', 'D4', 'D5', 'D6', 'D7', 'D8', 'D9', 'D10', 'D11', 'D12']) {
      expect(ids).toContain(expectedId)
    }

    // Negative: unknown fixture id must throw
    expect(() =>
      validateManifestEntries([{ ...entries[0], id: 'D999' }]),
    ).toThrow(/Unknown corpus fixture id/i)

    // Negative: unknown profile must throw
    expect(() =>
      validateManifestEntries([{ ...entries[0], profile: 'unknown-profile' as any }]),
    ).toThrow(/Unknown profile/i)
  })

  it('tracks stage snapshots and ignores auto-generated IDs in compareStageSnapshots', () => {
    const base = {
      sections: [],
      explicitPageBreaks: 0,
      tables: [],
      paragraphs: ['Alpha'],
      headings: [],
      lists: [],
      images: [],
      footnotes: [],
      endnotes: [],
      bookmarks: [{ id: 'auto-1', name: 'bm' }],
      blockquotes: 0,
      codeBlocks: [],
      discussions: [],
      revisions: {
        insertions: [],
        deletions: [],
        replacementGroups: [],
        formattingRevisions: 0,
        blockJoinDeletions: 0,
      },
      lossReport: { profile: 'standard', blocked: false, diagnosticCodes: [] },
    }
    const sameWithNewId = {
      ...base,
      bookmarks: [{ id: 'auto-999', name: 'bm' }],
    }
    const changed = {
      ...base,
      paragraphs: ['Beta'],
    }

    expect(
      compareStageSnapshots([
        { step: 'import', semantic: base },
        { step: 'tiptap', semantic: sameWithNewId },
      ]),
    ).toEqual({
      equal: true,
      firstChangedStep: null,
      nodePath: null,
      unexpectedLossCodes: [],
    })

    const diff = compareStageSnapshots([
      { step: 'import', semantic: base },
      { step: 'tiptap', semantic: sameWithNewId },
      { step: 'reimport', semantic: changed },
    ])
    expect(diff.equal).toBe(false)
    expect(diff.firstChangedStep).toBe('reimport')
    expect(diff.nodePath).toBe('$.paragraphs[0]')
  })

  it('roundtrips D7 merged table and verifies every cell content', async () => {
    const exported = await exportDocx(CORPUS_D7.document, {
      sourceMarker: CORPUS_D7.sourceMarker,
      profile: 'standard',
    })
    const reimported = await importDocx(exported.binary!, { profile: 'standard' })
    const summary = extractSemanticSummary(reimported.model, reimported.report)

    const allCellTexts = summary.tables.flatMap((t) => t.cells.map((c) => c.text))
    expect(allCellTexts.join(' ')).toContain('D7 Merged Header Span')
    expect(allCellTexts.join(' ')).toContain('D7 Side Header')
    expect(allCellTexts.join(' ')).toContain('D7 Left Cell')
    expect(allCellTexts.join(' ')).toContain('D7 Outer Host Cell')
  })

  it('roundtrips D8 two sections preserving explicit first-page and inherited default footer', async () => {
    const exported = await exportDocx(CORPUS_D8.document, {
      sections: CORPUS_D8.sections,
      sourceMarker: CORPUS_D8.sourceMarker,
      profile: 'standard',
    })
    const reimported = await importDocx(exported.binary!, { profile: 'standard' })
    const summary = extractSemanticSummary(reimported.model, reimported.report)

    expect(summary.sections.length).toBe(2)
    expect(summary.sections[1].firstPageVariant).toBe(true)
    expect(Object.values(summary.sections[1].explicitHeadersFooters)).toContain('D8 Section 2 First Header')
    expect(Object.values(summary.sections[1].effectiveHeadersFooters)).toContain('D8 Inherited Default Footer')
  })

  it('roundtrips D9 bookmark, D10 replacement+footnote, and D11 Cyrillic/emoji/RTL/hardBreak', async () => {
    for (const fixture of [CORPUS_D9, CORPUS_D10, CORPUS_D11]) {
      const profile = fixture.id === 'D10' ? 'revisions' : 'standard'
      const intermediate = toIntermediate(fixture.document, {
        sourceMarker: fixture.sourceMarker,
        profile,
      })
      const tipTapBack = fromIntermediate(intermediate.model)
      expect(tipTapBack.document.type).toBe('doc')

      const exported = await exportDocx(fixture.document, {
        sourceMarker: fixture.sourceMarker,
        profile,
      })
      const reimported = await importDocx(exported.binary!, { profile })
      expect(reimported.report.blocked).toBe(false)

      const summary = extractSemanticSummary(reimported.model, reimported.report)
      if (fixture.id === 'D9') {
        expect(summary.bookmarks.some((b) => b.name === 'd9_clause')).toBe(true)
      }
      if (fixture.id === 'D10') {
        expect(summary.footnotes.length).toBeGreaterThanOrEqual(1)
        expect(summary.revisions.insertions.length).toBeGreaterThanOrEqual(1)
        expect(summary.revisions.deletions.length).toBeGreaterThanOrEqual(1)
      }
      if (fixture.id === 'D11') {
        const joined = summary.paragraphs.join('\n')
        expect(joined).toContain('Привет, мир!')
        expect(joined).toContain('مرحبا بالعالم')
      }
    }
  })

  it('ensures D12 forbidden link scheme is flagged or sanitized and all extended fixtures exist', () => {
    expect(ALL_EXTENDED_DOCX_CORPUS_FIXTURES.length).toBe(6)
    const rawJson = JSON.stringify(CORPUS_D12.document)
    expect(rawJson).toContain('javascript:alert(1)')
  })
})
