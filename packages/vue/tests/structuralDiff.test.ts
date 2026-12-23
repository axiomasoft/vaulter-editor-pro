import { describe, expect, it, vi } from 'vitest'
import { Extension, getSchema } from '@tiptap/core'
import StarterKit from '@tiptap/starter-kit'
import { TableKit } from '@tiptap/extension-table'
import { Node as ProseMirrorNode } from '@tiptap/pm/model'
import { BlockId } from '@vaulter/vue'
import { computeStructuralDiff, textSimhash } from '../src/compare/structuralDiff'
import { compareStories, isInsideSurrogatePair, isValidUtf16Range, STORY_KINDS } from '../src/compare/storyDiff'

const TableAlignExt = Extension.create({
  name: 'testTableCellAlign',
  addGlobalAttributes() {
    return [
      { types: ['tableRow', 'listItem', 'table', 'bulletList'], attributes: { blockId: { default: null } } },
      {
        types: ['tableCell', 'tableHeader'],
        attributes: {
          align: { default: null },
        },
      },
    ]
  },
})

const schema = getSchema([
  StarterKit.configure({ link: { openOnClick: false } }),
  TableKit,
  BlockId,
  TableAlignExt,
])

describe('Two-stage structural diff (prosemirror-changeset + MarkAwareEncoder + attr_change)', () => {
  it('never pairs a deleted repeat with a new one or misattributes a duplicate ID', () => {
    const doc = (...ids: Array<string | null>) => schema.nodeFromJSON({
      type: 'doc',
      content: ids.map(blockId => ({ type: 'paragraph', attrs: { blockId }, content: [{ type: 'text', text: 'Repeated' }] })),
    })
    expect(computeStructuralDiff(doc('old', 'keep'), doc('keep', 'new')).alignments
      .filter(a => a.kind === 'matched').map(a => a.blockId)).toEqual(['keep'])
    expect(computeStructuralDiff(doc('bad', 'bad'), doc('bad')).alignments.some(a => a.kind === 'matched')).toBe(false)
    expect(computeStructuralDiff(doc(null, null), doc(null)).alignments.some(a => a.kind === 'matched')).toBe(false)
    expect(computeStructuralDiff(doc(null, null), doc(null, null)).hasChanges).toBe(false)
  })

  it('bounds legacy alignment while preserving the exact locations of unique blocks', () => {
    const doc = (edit: boolean) => schema.nodeFromJSON({
      type: 'doc',
      content: Array.from({ length: 2000 }, (_, i) => ({
        type: 'paragraph', content: [{ type: 'text', text: edit && i === 700 ? 'Rewritten' : 'Clause ' + i }],
      })),
    })
    const first = vi.fn()
    const result = computeStructuralDiff(doc(false), doc(true), first)
    expect(first).toHaveBeenCalledOnce()
    expect(result.alignments.filter(a => a.kind === 'matched')).toHaveLength(1999)
    expect(result.inlineSpans.map(span => span.text)).toEqual(['Clause 700', 'Rewritten'])
  })

  it.each(['table', 'bulletList'])('shows position changes when %s children move intact', type => {
    const doc = (...ids: string[]) => schema.nodeFromJSON({
      type: 'doc', content: [{ type, attrs: { blockId: 'parent' }, content: ids.map(blockId => {
        const paragraph = { type: 'paragraph', content: [{ type: 'text', text: blockId }] }
        return type === 'table'
          ? { type: 'tableRow', attrs: { blockId }, content: [{ type: 'tableCell', content: [paragraph] }] }
          : { type: 'listItem', attrs: { blockId }, content: [paragraph] }
      }) }],
    })
    const from = doc('a', 'b')
    const to = doc('b', 'a')
    const diff = computeStructuralDiff(from, to)
    expect(diff.hasChanges).toBe(true)
    expect(diff.attrChanges).toHaveLength(2)
    expect(diff.attrChanges[0]).toMatchObject({ blockId: 'b', attr: 'position', oldValue: 2, newValue: 1 })
    expect(to.nodeAt(diff.attrChanges[0].fromB)?.attrs.blockId).toBe('b')
  })

  it('does not treat one shared word as the same paragraph', () => {
    const docA = schema.nodeFromJSON({
      type: 'doc',
      content: [{ type: 'paragraph', content: [{ type: 'text', text: 'the cat sat' }] }],
    })
    const docB = schema.nodeFromJSON({
      type: 'doc',
      content: [{ type: 'paragraph', content: [{ type: 'text', text: 'the dog ran' }] }],
    })
    const diff = computeStructuralDiff(docA, docB)
    expect(diff.alignments.map((item) => item.kind)).toEqual(['deleted', 'inserted'])
  })

  it('keeps the surviving paragraphs when a similar middle paragraph is deleted', () => {
    const paragraph = (text: string) => ({ type: 'paragraph', content: [{ type: 'text', text }] })
    const docA = schema.nodeFromJSON({
      type: 'doc',
      content: [
        paragraph('please review the timeline'),
        paragraph('please review the budget'),
        paragraph('please review the roster'),
      ],
    })
    const docB = schema.nodeFromJSON({
      type: 'doc',
      content: [
        paragraph('please review the timeline'),
        paragraph('please review the roster'),
      ],
    })
    const diff = computeStructuralDiff(docA, docB)
    const matched = diff.alignments.filter((item) => item.kind === 'matched').map((item) => item.fromNode?.textContent)
    expect(matched).toEqual(['please review the timeline', 'please review the roster'])
    expect(diff.alignments.filter((item) => item.kind === 'deleted').map((item) => item.fromNode?.textContent))
      .toEqual(['please review the budget'])
  })

  it.each(['list', 'table'])('reports mark-only edits at document positions inside a %s', (kind) => {
    const makeDoc = (bold: boolean) => {
      const paragraph = {
        type: 'paragraph',
        content: [{ type: 'text', text: 'target', marks: bold ? [{ type: 'bold' }] : [] }],
      }
      const container = kind === 'list'
        ? { type: 'bulletList', content: [{ type: 'listItem', content: [paragraph] }] }
        : { type: 'table', content: [{ type: 'tableRow', content: [{ type: 'tableCell', content: [paragraph] }] }] }
      return schema.nodeFromJSON({ type: 'doc', content: [{ type: 'paragraph' }, container] })
    }

    const before = makeDoc(false)
    const after = makeDoc(true)
    const { inlineSpans } = computeStructuralDiff(before, after)
    expect(inlineSpans).toHaveLength(1)
    const [span] = inlineSpans
    expect(span).toMatchObject({ kind: 'mark_change', text: 'target', marksAfter: [{ type: 'bold' }] })
    expect(before.textBetween(span.fromA, span.toA)).toBe('target')
    expect(after.textBetween(span.fromB, span.toB)).toBe('target')
  })

  it('aligns moved blocks by attrs.blockId and falls back to type + simhash LCS without blockId', () => {
    const docA = schema.nodeFromJSON({
      type: 'doc',
      content: [
        { type: 'paragraph', attrs: { blockId: 'blk_1' }, content: [{ type: 'text', text: 'Alpha paragraph' }] },
        { type: 'paragraph', attrs: { blockId: 'blk_2' }, content: [{ type: 'text', text: 'Beta paragraph' }] },
        { type: 'paragraph', content: [{ type: 'text', text: 'Legacy block without id' }] },
      ],
    })
    const docB = schema.nodeFromJSON({
      type: 'doc',
      content: [
        { type: 'paragraph', attrs: { blockId: 'blk_2' }, content: [{ type: 'text', text: 'Beta paragraph edited' }] },
        { type: 'paragraph', attrs: { blockId: 'blk_1' }, content: [{ type: 'text', text: 'Alpha paragraph' }] },
        { type: 'paragraph', content: [{ type: 'text', text: 'Legacy block without id!' }] },
      ],
    })

    const diff = computeStructuralDiff(docA, docB)
    expect(diff.hasChanges).toBe(true)

    const matchedBlk2 = diff.alignments.find((a) => a.blockId === 'blk_2')
    expect(matchedBlk2?.kind).toBe('matched')
    expect(matchedBlk2?.moved).toBe(true)

    const legacyMatch = diff.alignments.find((a) => a.blockId === null && a.kind === 'matched')
    expect(legacyMatch).toBeDefined()
    expect(diff.inlineSpans.some((s) => s.kind === 'insert' && s.text.includes('edited'))).toBe(true)
    expect(diff.inlineSpans.some((s) => s.kind === 'insert' && s.text.includes('!'))).toBe(true)
    expect(textSimhash('Alpha  Paragraph')).toBe(textSimhash('alpha paragraph'))
  })

  it('detects bold and link href mark changes via MarkAwareEncoder plus heading/table attr_change', () => {
    const docA = schema.nodeFromJSON({
      type: 'doc',
      content: [
        {
          type: 'heading',
          attrs: { blockId: 'blk_h1', level: 1 },
          content: [{ type: 'text', text: 'Title' }],
        },
        {
          type: 'paragraph',
          attrs: { blockId: 'blk_p1' },
          content: [
            { type: 'text', text: 'Amount: 15' },
            { type: 'text', text: ' docs', marks: [{ type: 'link', attrs: { href: 'https://old.example' } }] },
          ],
        },
        {
          type: 'table',
          content: [
            {
              type: 'tableRow',
              content: [
                {
                  type: 'tableCell',
                  attrs: { colspan: 1, rowspan: 1, colwidth: [120], align: 'left' },
                  content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Cell' }] }],
                },
              ],
            },
          ],
        },
      ],
    })

    const docB = schema.nodeFromJSON({
      type: 'doc',
      content: [
        {
          type: 'heading',
          attrs: { blockId: 'blk_h1', level: 2 },
          content: [{ type: 'text', text: 'Title' }],
        },
        {
          type: 'paragraph',
          attrs: { blockId: 'blk_p1' },
          content: [
            { type: 'text', text: 'Amount: ' },
            { type: 'text', text: '15', marks: [{ type: 'bold' }] },
            { type: 'text', text: ' docs', marks: [{ type: 'link', attrs: { href: 'https://new.example' } }] },
          ],
        },
        {
          type: 'table',
          content: [
            {
              type: 'tableRow',
              content: [
                {
                  type: 'tableCell',
                  attrs: { colspan: 1, rowspan: 1, colwidth: [240], align: 'right' },
                  content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Cell' }] }],
                },
              ],
            },
          ],
        },
      ],
    })

    const diff = computeStructuralDiff(docA, docB)

    const markChanges = diff.inlineSpans.filter((s) => s.kind === 'mark_change')
    expect(markChanges.length).toBeGreaterThanOrEqual(2)
    expect(markChanges.some((s) => s.text === '15' && s.marksAfter.some((m) => m.type === 'bold'))).toBe(true)
    expect(
      markChanges.some(
        (s) =>
          s.text.includes('docs')
          && s.marksBefore.some((m) => m.type === 'link' && m.attrs.href === 'https://old.example')
          && s.marksAfter.some((m) => m.type === 'link' && m.attrs.href === 'https://new.example'),
      ),
    ).toBe(true)

    expect(diff.attrChanges.some((a) => a.nodeType === 'heading' && a.attr === 'level' && a.oldValue === 1 && a.newValue === 2)).toBe(true)
    expect(diff.attrChanges.some((a) => a.nodeType === 'tableCell' && a.attr === 'colwidth')).toBe(true)
    expect(diff.attrChanges.some((a) => a.nodeType === 'tableCell' && a.attr === 'align' && a.oldValue === 'left' && a.newValue === 'right')).toBe(true)
  })

  it('reads each block text once when the LCS fallback aligns documents without blockIds', () => {
    // Every block lacks a blockId, so all of them go through the quadratic LCS fallback; the
    // text it compares must come from a per-block cache, not a fresh textContent walk per pair.
    const n = 200
    const doc = (edited: boolean) => schema.nodeFromJSON({
      type: 'doc',
      content: Array.from({ length: n }, (_, i) => ({
        type: 'paragraph',
        content: [{ type: 'text', text: `block ${i} ${edited && i % 10 === 0 ? 'changed' : 'same'} words` }],
      })),
    })
    const before = doc(false)
    const after = doc(true)
    const textReads = vi.spyOn(ProseMirrorNode.prototype, 'textContent', 'get')
    try {
      const diff = computeStructuralDiff(before, after)
      // A one-word rewrite is not the same block, so every tenth paragraph is a delete plus an insert.
      expect(diff.alignments.filter((a) => a.kind === 'matched')).toHaveLength(n - 20)
      // Linear in the block count (two reads per block plus the changed blocks' inline diff), not ~n^2.
      expect(textReads.mock.calls.length).toBeLessThan(10 * n)
    } finally {
      textReads.mockRestore()
    }
  })

  it('compares body/header/footer/footnote/endnote/tableCell independently and reports unavailable/partial skips', () => {
    const p = (blockId: string, text: string) => schema.nodeFromJSON({
      type: 'doc',
      content: [{ type: 'paragraph', attrs: { blockId }, content: [{ type: 'text', text }] }],
    })
    const twoP = schema.nodeFromJSON({
      type: 'doc',
      content: [
        { type: 'paragraph', attrs: { blockId: 'b1' }, content: [{ type: 'text', text: 'First' }] },
        { type: 'paragraph', attrs: { blockId: 'b2' }, content: [{ type: 'text', text: 'Second' }] },
      ],
    })

    expect(STORY_KINDS).toEqual(['body', 'header', 'footer', 'footnote', 'endnote', 'tableCell'])

    const summary = compareStories(
      [
        { kind: 'body', sectionId: 's1', doc: p('b1', 'Body') },
        { kind: 'header', sectionId: 's1', doc: p('h1', 'Header A') },
        { kind: 'footer', sectionId: 's1', unavailable: true, reason: 'missing_part' },
        { kind: 'footnote', storyId: 'fn1', doc: twoP },
        { kind: 'endnote', storyId: 'en1', doc: p('e1', 'Endnote') },
        { kind: 'tableCell', storyId: 'tc1', doc: p('c1', 'Cell') },
      ],
      [
        { kind: 'body', sectionId: 's1', doc: p('b1', 'Body') },
        { kind: 'header', sectionId: 's1', doc: p('h1', 'Header B') },
        { kind: 'footer', sectionId: 's1', doc: p('f1', 'Footer') },
        { kind: 'footnote', storyId: 'fn1', doc: twoP },
        { kind: 'endnote', storyId: 'en1', doc: p('e1', 'Endnote') },
        { kind: 'tableCell', storyId: 'tc1', doc: p('c1', 'Cell') },
      ],
      { maxBlocksPerStory: 1 },
    )

    expect(summary.isEqual).toBe(false)
    expect(summary.hasChanges).toBe(true)
    expect(summary.unavailableCount).toBe(1)
    expect(summary.partialCount).toBe(1)
    expect(summary.skippedCount).toBe(2)
    expect(summary.status).toBe('partial')
    expect(summary.stories.find((s) => s.kind === 'body')?.status).toBe('equal')
    expect(summary.stories.find((s) => s.kind === 'header')?.status).toBe('changed')
    expect(summary.stories.find((s) => s.kind === 'footer')?.status).toBe('unavailable')
    expect(summary.stories.find((s) => s.kind === 'footnote')).toMatchObject({ status: 'partial', skippedCount: 1 })
    expect(summary.stories.find((s) => s.kind === 'endnote')?.status).toBe('equal')
    expect(summary.stories.find((s) => s.kind === 'tableCell')?.status).toBe('equal')
  })

  it('never reports equal when a story is unavailable or exceeds the block limit', () => {
    const doc = schema.nodeFromJSON({
      type: 'doc',
      content: [{ type: 'paragraph', attrs: { blockId: 'b1' }, content: [{ type: 'text', text: 'Same' }] }],
    })
    const unavailable = compareStories(
      [{ kind: 'body', doc: null, unavailable: true }],
      [{ kind: 'body', doc }],
    )
    expect(unavailable.isEqual).toBe(false)
    expect(unavailable.status).toBe('unavailable')
    expect(unavailable.skippedCount).toBe(1)

    const partial = compareStories(
      [{ kind: 'body', doc }],
      [{ kind: 'body', doc }],
      { maxBlocksPerStory: 0 },
    )
    expect(partial.isEqual).toBe(false)
    expect(partial.status).toBe('partial')
    expect(partial.skippedCount).toBe(1)
  })

  it('rejects UTF-16 ranges that split emoji surrogate pairs', () => {
    const sample = 'А😀Б'
    expect(sample.slice(1, 3)).toBe('😀')
    expect(isInsideSurrogatePair(sample, 1)).toBe(false)
    expect(isInsideSurrogatePair(sample, 2)).toBe(true)
    expect(isInsideSurrogatePair(sample, 3)).toBe(false)
    expect(isValidUtf16Range(sample, 1, 3)).toBe(true)
    expect(isValidUtf16Range(sample, 1, 2)).toBe(false)
    expect(isValidUtf16Range(sample, 2, 3)).toBe(false)
  })
})
