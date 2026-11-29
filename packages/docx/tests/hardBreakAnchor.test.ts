import { describe, expect, it } from 'vitest'
import { exportDocx } from '../src/node'

const note = {
  id: 'c1',
  author: 'ada',
  createdAt: '2026-01-01T00:00:00.000Z',
  bodyParagraphs: ['note'],
}

describe('snapshot comment anchors across a hard break', () => {
  it('tags the second line, not the characters shifted by the break', async () => {
    const exported = await exportDocx({
      document: {
        type: 'doc',
        content: [{
          type: 'paragraph',
          attrs: { blockId: 'p1' },
          content: [
            { type: 'text', text: 'first' },
            { type: 'hardBreak' },
            { type: 'text', text: 'line' },
          ],
        }],
      },
      discussions: [{
        id: 'c1',
        anchorState: 'attached',
        quoteText: 'line',
        blockId: 'p1',
        sourcePosition: 6,
        resolved: false,
        comments: [note],
      }],
    }, { profile: 'discussions' })

    const paragraph = exported.model.sections[0]?.blocks.find((block) => block.type === 'paragraph')
    expect(paragraph?.type).toBe('paragraph')
    if (paragraph?.type !== 'paragraph') {
      return
    }
    expect(paragraph.inlines.map((inline) => (
      inline.type === 'text'
        ? { type: inline.type, text: inline.text, commentIds: inline.commentIds }
        : { type: inline.type, commentIds: 'commentIds' in inline ? inline.commentIds : undefined }
    ))).toEqual([
      { type: 'text', text: 'first', commentIds: undefined },
      { type: 'hardBreak', commentIds: undefined },
      { type: 'text', text: 'line', commentIds: ['c1'] },
    ])
  })
})
