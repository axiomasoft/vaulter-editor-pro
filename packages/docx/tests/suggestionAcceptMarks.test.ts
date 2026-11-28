import { describe, expect, it } from 'vitest'
import { decorateDocumentForExport } from '../src/node'

const crossed = {
  type: 'doc' as const,
  content: [{
    type: 'paragraph',
    attrs: { blockId: 'p1' },
    content: [
      { type: 'text', text: 'Hello', marks: [{ type: 'bold' }] },
      { type: 'text', text: ' world' },
    ],
  }],
}

const suggestion = {
  id: 's1',
  kind: 'replace' as const,
  group_id: 'g1',
  author: 'ada',
  target_block_id: 'p1',
  from_utf16: 3,
  to_utf16: 8,
  before: 'lo wo',
  after: 'X',
}

describe('suggestion accept mark preservation', () => {
  it('accepts one replacement across a mark boundary and keeps the first run marks', () => {
    const proposed = decorateDocumentForExport(crossed, [suggestion], 'proposed')
    expect(proposed.content?.[0]?.content).toEqual([
      { type: 'text', text: 'Hel', marks: [{ type: 'bold' }] },
      { type: 'text', text: 'X', marks: [{ type: 'bold' }] },
      { type: 'text', text: 'rld' },
    ])
  })

  it('shows the deleted slices once each and a single insertion in review', () => {
    const review = decorateDocumentForExport(crossed, [suggestion], 'review')
    const runs = review.content?.[0]?.content ?? []
    expect(runs.map((run) => run.text)).toEqual(['Hel', 'lo', ' wo', 'X', 'rld'])
    expect(runs.filter((run) => run.text === 'X')).toHaveLength(1)
    expect(runs[1]?.marks?.map((mark) => mark.type === 'suggestion' ? mark.attrs?.type : mark.type)).toEqual([
      'bold',
      'replaceDeletion',
    ])
    expect(runs[3]?.marks?.some((mark) => mark.type === 'bold')).toBe(true)
    expect(runs[3]?.marks?.some((mark) => mark.attrs?.type === 'replaceInsertion')).toBe(true)
  })

  it('keeps bold and italic on an accepted replacement inside one run, counting UTF-16 units', () => {
    const doc = {
      type: 'doc' as const,
      content: [{
        type: 'paragraph',
        attrs: { blockId: 'p1' },
        content: [
          { type: 'text', text: '🦊 red', marks: [{ type: 'bold' }, { type: 'italic' }] },
          { type: 'text', text: ' blue' },
        ],
      }],
    }
    const proposed = decorateDocumentForExport(doc, [{
      id: 'e1',
      kind: 'replace',
      target_block_id: 'p1',
      from_utf16: 3,
      to_utf16: 6,
      before: 'red',
      after: 'green',
    }], 'proposed')
    expect(proposed.content?.[0]?.content).toEqual([
      { type: 'text', text: '🦊 ', marks: [{ type: 'bold' }, { type: 'italic' }] },
      { type: 'text', text: 'green', marks: [{ type: 'bold' }, { type: 'italic' }] },
      { type: 'text', text: ' blue' },
    ])
  })
})
