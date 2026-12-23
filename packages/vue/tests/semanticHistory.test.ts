import { describe, expect, it } from 'vitest'
import { getSchema } from '@tiptap/core'
import StarterKit from '@tiptap/starter-kit'
import { TableKit } from '@tiptap/extension-table'
import { BlockId } from '@vaulter/vue'
import {
  buildSemanticHistoryDiff,
  resolveHistoryNavigationTarget,
} from '../src/compare/semanticHistory'
import {
  groupRevisionsByWorkSession,
  pickDefaultComparisonPair,
} from '../src/compare/historySession'
import type { DocumentRevision } from '@vaulter/vue'

const schema = getSchema([
  StarterKit.configure({ link: { openOnClick: false } }),
  TableKit,
  BlockId,
])

const doc = (content: Record<string, unknown>[]) => schema.nodeFromJSON({ type: 'doc', content })

describe('Semantic history diff & attribution', () => {
  it('detects small critical edits (numbers, negations, dates, amounts) without collapsing', () => {
    const a = doc([
      { type: 'heading', attrs: { blockId: 'h1', level: 2 }, content: [{ type: 'text', text: 'Срок оплаты' }] },
      { type: 'paragraph', attrs: { blockId: 'p1' }, content: [{ type: 'text', text: 'Оплата за 10 рабочих дней до 15.12.2026 на сумму 1250,50 ₽' }] },
      { type: 'paragraph', attrs: { blockId: 'p2' }, content: [{ type: 'text', text: 'Поставщик вправе задержать отгрузку.' }] },
    ])
    const b = doc([
      { type: 'heading', attrs: { blockId: 'h1', level: 2 }, content: [{ type: 'text', text: 'Срок оплаты' }] },
      { type: 'paragraph', attrs: { blockId: 'p1' }, content: [{ type: 'text', text: 'Оплата за 15 рабочих дней до 23.12.2026 на сумму 1950,75 ₽' }] },
      { type: 'paragraph', attrs: { blockId: 'p2' }, content: [{ type: 'text', text: 'Поставщик не вправе задержать отгрузку.' }] },
    ])
    const result = buildSemanticHistoryDiff(a, b)
    expect(result.items).toHaveLength(2)
    expect(result.items[0].kind).toBe('local_edit')
    expect(result.items[0].sectionPath).toEqual(['Срок оплаты'])
    expect(result.items[0].criticalChanges.map((c) => c.category)).toEqual(
      expect.arrayContaining(['number', 'date', 'amount']),
    )
    expect(result.items[1].criticalChanges.some((c) => c.category === 'negation' && c.after === 'не')).toBe(true)
    // Exact numbers remain unsplit.
    expect(result.items[0].exactTokens.some((t) => t.kind === 'delete' && t.text === '10')).toBe(true)
    expect(result.items[0].exactTokens.some((t) => t.kind === 'insert' && t.text === '15')).toBe(true)
    expect(result.items[0].exactTokens.some((t) => t.kind === 'delete' && t.text === '1250,50')).toBe(true)
    expect(result.items[0].exactTokens.some((t) => t.kind === 'insert' && t.text === '1950,75')).toBe(true)
  })

  it('classifies heavily rewritten long paragraphs as rewrite with exact tokens preserved for reveal', () => {
    const a = doc([
      {
        type: 'paragraph',
        attrs: { blockId: 'rw1' },
        content: [{ type: 'text', text: 'Исполнитель обязуется доставить оборудование транспортом компании до центрального распределительного терминала строго по предварительной заявке.' }],
      },
    ])
    const b = doc([
      {
        type: 'paragraph',
        attrs: { blockId: 'rw1' },
        content: [{ type: 'text', text: 'Поставщик передаёт товар непосредственно на склад покупателя с оформлением универсального передаточного документа в электронном виде.' }],
      },
    ])
    const result = buildSemanticHistoryDiff(a, b)
    expect(result.items).toHaveLength(1)
    expect(result.items[0].kind).toBe('rewrite')
    expect(result.items[0].collapsedAsRewrite).toBe(true)
    expect(result.items[0].beforeText).toContain('Исполнитель')
    expect(result.items[0].exactTokens.length).toBeGreaterThan(0)
  })

  it('keeps formatting-only edits separate from semantic text changes', () => {
    const a = doc([
      {
        type: 'paragraph',
        attrs: { blockId: 'fmt1' },
        content: [
          { type: 'text', text: 'Договор ' },
          { type: 'text', text: 'подробнее', marks: [{ type: 'link', attrs: { href: 'https://old.example' } }] },
        ],
      },
    ])
    const b = doc([
      {
        type: 'paragraph',
        attrs: { blockId: 'fmt1' },
        content: [
          { type: 'text', text: 'Договор ', marks: [{ type: 'bold' }] },
          { type: 'text', text: 'подробнее', marks: [{ type: 'link', attrs: { href: 'https://new.example' } }] },
        ],
      },
    ])
    const result = buildSemanticHistoryDiff(a, b)
    expect(result.items).toHaveLength(0)
    expect(result.formatItems).toHaveLength(1)
    expect(result.formatItems[0].kind).toBe('format_only')
    expect(result.formatItems[0].formatSummary.some((s) => s.includes('https://new.example'))).toBe(true)
  })

  it('attributes changes honestly by verified block_id evidence and never leaks false authorship on truncation/epoch change', () => {
    const a = doc([
      { type: 'paragraph', attrs: { blockId: 'b1' }, content: [{ type: 'text', text: 'Original terms' }] },
      { type: 'paragraph', content: [{ type: 'text', text: 'Legacy without id' }] },
    ])
    const b = doc([
      { type: 'paragraph', attrs: { blockId: 'b-boris' }, content: [{ type: 'text', text: 'Inserted above' }] },
      { type: 'paragraph', attrs: { blockId: 'b1' }, content: [{ type: 'text', text: 'Updated terms together' }] },
      { type: 'paragraph', content: [{ type: 'text', text: 'Legacy without id edited' }] },
    ])

    const result = buildSemanticHistoryDiff(a, b, {
      editEvidence: {
        truncated: false,
        items: [
          { actor: 'boris', at: '2026-12-23T10:00:00Z', ranges: [{ unit: 'node', path: [], offset: 0, insert: 1, remove: 0, format: 0, block_id: 'b-boris' }], truncated: false },
          { actor: 'anna', at: '2026-12-23T10:05:00Z', ranges: [{ unit: 'text', path: [1, 0], offset: 0, insert: 7, remove: 0, format: 0, block_id: 'b1' }], truncated: false, ai_assisted: true },
          { actor: 'boris', at: '2026-12-23T10:10:00Z', ranges: [{ unit: 'text', path: [1, 0], offset: 12, insert: 9, remove: 0, format: 0, block_id: 'b1' }], truncated: false },
        ],
      },
    })
    const borisInsert = result.items.find((i) => i.blockId === 'b-boris')!
    expect(borisInsert.attributions.map((x) => x.actor)).toEqual(['boris'])
    const shared = result.items.find((i) => i.blockId === 'b1')!
    expect(shared.attributions.map((x) => x.actor)).toEqual(['anna', 'boris'])
    expect(shared.aiAssisted).toBe(true)
    const legacy = result.items.find((i) => i.blockId === null && i.afterText.includes('Legacy'))!
    expect(legacy.attributionCompleteness).toBe('unavailable')
    expect(legacy.attributions).toEqual([])

    // Epoch change marks everything unavailable.
    const epochChanged = buildSemanticHistoryDiff(a, b, {
      editEvidence: { truncated: false, epochChanged: true, items: [{ actor: 'anna', at: '2026-12-23T10:05:00Z', ranges: [], truncated: false }] },
    })
    expect(epochChanged.attributionSummary.completeness).toBe('unavailable')
    expect(epochChanged.attributionSummary.reason).toBe('generation_changed')
  })

  it('collapses long unchanged runs and supports V-AI navigation lookup by key, blockId, or unique quote', () => {
    const blocksA = Array.from({ length: 12 }, (_, i) => ({
      type: 'paragraph',
      attrs: { blockId: `p-${i}` },
      content: [{ type: 'text', text: `Paragraph number ${i} unchanged content.` }],
    }))
    const blocksB = blocksA.map((b, i) => i === 6
      ? { ...b, content: [{ type: 'text', text: 'Paragraph number 6 modified term.' }] }
      : b)
    const result = buildSemanticHistoryDiff(doc(blocksA), doc(blocksB), { unchangedCollapseThreshold: 4 })
    expect(result.unchangedRuns).toHaveLength(2)
    expect(result.items).toHaveLength(1)

    const target = result.items[0]
    expect(resolveHistoryNavigationTarget(result, { changeKey: target.key })).toEqual({
      found: true, changeKey: target.key, blockId: 'p-6',
    })
    expect(resolveHistoryNavigationTarget(result, { blockId: 'p-6' })).toEqual({
      found: true, changeKey: target.key, blockId: 'p-6',
    })
    expect(resolveHistoryNavigationTarget(result, { fallbackQuote: 'modified term' })).toEqual({
      found: true, changeKey: target.key, blockId: 'p-6',
    })
    expect(resolveHistoryNavigationTarget(result, { blockId: 'missing' })).toMatchObject({
      found: false, reason: 'not_found',
    })
  })

  it('handles work-session grouping and default pair selection across non-contiguous numbers and review pins', () => {
    const makeRev = (id: string, number: number, created_at: string, overrides: Partial<DocumentRevision> = {}): DocumentRevision => ({
      id, number, schema_version: 2, collab_protocol: '2', collab_state_format: 'yjs-v2',
      type: 'vaulter/rich-text', collab_epoch: 1, label: null, is_autosave: true, keep_forever: false,
      content_hash: id, is_head: false, created_by: null, created_at, ...overrides,
    })
    const rows = [
      makeRev('r4', 7, '2026-12-23T11:02:00Z', { is_head: true, created_by: 'anna' }),
      makeRev('r3', 5, '2026-12-23T10:32:00Z', { created_by: 'anna' }), // 30m pause stays in same session
      makeRev('r2', 4, '2026-12-23T08:00:00Z', { is_autosave: false, label: 'На проверке', created_by: 'boris' }),
      makeRev('r1', 1, '2026-12-22T15:00:00Z', { is_autosave: false, created_by: 'anna' }),
    ]
    const groups = groupRevisionsByWorkSession(rows, { pinIds: new Set(['r2']) })
    expect(groups).toHaveLength(3)
    expect(groups[0].revisionIds).toEqual(['r4', 'r3'])
    expect(pickDefaultComparisonPair(rows, { reviewPinId: 'r2' })).toMatchObject({
      mode: 'compare', basis: 'review_pin', from: { id: 'r2' }, to: { id: 'r4' },
    })
    expect(pickDefaultComparisonPair(rows, { reviewPinId: 'r4' })).toMatchObject({
      mode: 'no_changes_since_review', basis: 'review_pin',
    })
    expect(pickDefaultComparisonPair([rows[0]])).toMatchObject({ mode: 'single' })
    expect(pickDefaultComparisonPair([])).toMatchObject({ mode: 'empty' })
  })

  it('scales cleanly on 10, 100, and 1000 paragraphs', () => {
    for (const size of [10, 100, 1000]) {
      const a = doc(Array.from({ length: size }, (_, i) => ({
        type: 'paragraph', attrs: { blockId: `b-${i}` }, content: [{ type: 'text', text: `Clause ${i} pays 10 days.` }],
      })))
      const b = doc(Array.from({ length: size }, (_, i) => ({
        type: 'paragraph', attrs: { blockId: `b-${i}` },
        content: [{ type: 'text', text: i === Math.floor(size / 2) ? `Clause ${i} pays 15 days.` : `Clause ${i} pays 10 days.` }],
      })))
      const t0 = performance.now()
      const res = buildSemanticHistoryDiff(a, b)
      const ms = performance.now() - t0
      expect(res.items).toHaveLength(1)
      expect(ms).toBeLessThan(2000)
    }
  })
})

it('does not count shifts as moves or assign ambiguous identities', () => {
  const p = (blockId: string) => ({ type: 'paragraph', attrs: { blockId }, content: [{ type: 'text', text: blockId }] })
  const compare = (a: string[], b: string[]) => buildSemanticHistoryDiff(doc(a.map(p)), doc(b.map(p)), {
    editEvidence: { items: [{ actor: 'writer', at: 'now', truncated: false, ranges: [
      { unit: 'text', path: [0], offset: 0, insert: 1, remove: 0, format: 0, block_id: 'a' },
    ] }], truncated: false },
  })
  expect(compare(['a','b'], ['x','a','b']).items.map(i => i.kind)).toEqual(['insert'])
  expect(compare(['a','a'], ['a']).items.every(i => !i.attributions.length)).toBe(true)
  expect(compare(['a','b','c'], ['a','c']).items.map(i => i.kind)).toEqual(['delete'])
})
