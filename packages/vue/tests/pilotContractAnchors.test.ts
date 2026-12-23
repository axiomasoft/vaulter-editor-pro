import { Editor, type JSONContent } from '@tiptap/core'
import StarterKit from '@tiptap/starter-kit'
import { prosemirrorToYXmlFragment, ySyncPlugin, ySyncPluginKey } from '@tiptap/y-tiptap'
import { BlockId } from '@vaulter/vue'
import { expect, it } from 'vitest'
import * as Y from 'yjs'
import {
  buildSnapshotUtf16Payload, evaluateAnchorActuality, extractSnapshotSelectionRange, resolveSnapshotUtf16Anchor,
} from '../src/anchors/snapshotUtf16'
import { buildYjsRelativePayload } from '../src/yjs/safeResolveRelativePos'
import type { AnchoredComment, SnapshotUtf16Payload } from '../src/types/review'

const text = '🧾 Срок оплаты — 15 рабочих дней.'
const anchor: SnapshotUtf16Payload = { schema: 1, block_id: 'p42', from_utf16: 17, to_utf16: 19 }
const block = (...content: JSONContent[]): JSONContent => ({
  type: 'doc',
  content: [{ type: 'paragraph', attrs: { blockId: anchor.block_id }, content }],
})

it('resolves anchor at the same UTF-16 offsets as PHP and detaches when context is lost', () => {
  const editor = new Editor({ extensions: [StarterKit, BlockId], content: block({ type: 'text', text }) })
  try {
    expect(text.slice(0, 2)).toBe('🧾')
    expect(text.slice(17, 19)).toBe('15')
    const hit = extractSnapshotSelectionRange(editor.state.doc, 18, 20)!
    const payload = buildSnapshotUtf16Payload(hit)
    expect(payload).toMatchObject(anchor)
    expect(resolveSnapshotUtf16Anchor(editor.state.doc, payload, '15')).toMatchObject({ state: 'attached', from: 18, to: 20 })
    editor.commands.setContent(block({ type: 'text', text: '15 или 15' }))
    for (const context of [anchor, payload]) {
      expect(resolveSnapshotUtf16Anchor(editor.state.doc, context, '15')).toMatchObject({ state: 'detached', from: null, to: null })
    }
  } finally {
    editor.destroy()
  }
})

it('rejects anchor.hard_break_variant inside the same blockId', () => {
  const editor = new Editor({
    extensions: [StarterKit, BlockId],
    content: block({ type: 'text', text: '🧾 Срок оплаты — 15' }, { type: 'hardBreak' }, { type: 'text', text: 'рабочих дней.' }),
  })
  try {
    const doc = editor.state.doc
    expect(doc.firstChild?.attrs.blockId).toBe('p42')
    expect(resolveSnapshotUtf16Anchor(doc, anchor, '15').state).toBe('attached')
    const acrossBreak = { ...anchor, to_utf16: 17 + '15рабочих'.length }
    expect(resolveSnapshotUtf16Anchor(doc, acrossBreak, '15рабочих').state).toBe('detached')
  } finally {
    editor.destroy()
  }
})

it('resolves yjs_relative in its own generation and marks it stale after restore', () => {
  const editor = new Editor({ extensions: [StarterKit, BlockId], content: block({ type: 'text', text }) })
  const ydoc = new Y.Doc()
  try {
    const fragment = ydoc.getXmlFragment('default')
    prosemirrorToYXmlFragment(editor.state.doc, fragment)
    editor.registerPlugin(ySyncPlugin(fragment))
    const sync = ySyncPluginKey.getState(editor.state)
    if (!sync) throw new Error('The Yjs position mapping must be installed')
    const { mapping } = sync.binding
    const payload = buildYjsRelativePayload(ydoc, fragment, 18, 20, 'p42', mapping)
    expect(payload).not.toBeNull()
    expect(payload).not.toHaveProperty('from_utf16')
    const comment = { anchor: {
      generation: 1, selector_kind: 'yjs_relative', selector_payload: payload, quote_text: '15', anchor_state: 'attached',
    } } as AnchoredComment
    const context = { currentGeneration: 1, doc: editor.state.doc, ydoc, fragment, mapping }
    expect(evaluateAnchorActuality(comment, context)).toMatchObject({ status: 'current', resolvedQuote: '15', from: 18, to: 20 })
    expect(evaluateAnchorActuality(comment, { currentGeneration: 2 })).toMatchObject({ status: 'stale_generation', needsReanchor: true })
  } finally {
    editor.destroy()
    ydoc.destroy()
  }
})

it('selects the inner paragraph and keeps whole characters at the UTF-16 window edges', () => {
  const padding = 'a'.repeat(23)
  const editor = new Editor({
    extensions: [StarterKit, BlockId],
    content: { type: 'doc', content: [{ type: 'bulletList', content: [{ type: 'listItem', content: [
      { type: 'paragraph', attrs: { blockId: 'outer' }, content: [{ type: 'text', text: 'X' }] },
      { type: 'bulletList', content: [{ type: 'listItem', content: [
        { type: 'paragraph', attrs: { blockId: 'inner' }, content: [
          { type: 'text', text: '😀' + padding + 'X' + padding + '😀' }, { type: 'hardBreak' }, { type: 'text', text: 'X' },
        ] },
      ] }] },
    ] }] }] },
  })
  try {
    let pos = 0
    const doc = editor.state.doc
    doc.descendants((node, at) => { if (node.attrs.blockId === 'inner') pos = at + 1 })
    expect(pos).toBeGreaterThan(0)
    expect(extractSnapshotSelectionRange(doc, pos, pos + 1)).toBeNull()
    const hit = extractSnapshotSelectionRange(doc, pos + 25, pos + 26)!
    expect(hit).toMatchObject({ blockId: 'inner', quoteText: 'X', prefix: padding, suffix: padding })
    expect(resolveSnapshotUtf16Anchor(doc, buildSnapshotUtf16Payload(hit), 'X')).toMatchObject({ from: pos + 25, to: pos + 26 })
    const afterBreak = extractSnapshotSelectionRange(doc, pos + 52, pos + 53)!
    expect(afterBreak).toMatchObject({ blockId: 'inner', fromUtf16: 52, quoteText: 'X' })
  } finally {
    editor.destroy()
  }
})

it('selects full emoji [1, 3) in "А😀Б" and rejects splitting the surrogate pair', () => {
  const sample = 'А😀Б'
  const editor = new Editor({
    extensions: [StarterKit, BlockId],
    content: block({ type: 'text', text: sample }),
  })
  try {
    expect(sample.slice(1, 3)).toBe('😀')
    const hit = extractSnapshotSelectionRange(editor.state.doc, 2, 4)
    expect(hit).toMatchObject({ blockId: 'p42', fromUtf16: 1, toUtf16: 3, quoteText: '😀' })
    expect(extractSnapshotSelectionRange(editor.state.doc, 2, 3)).toBeNull()
    expect(extractSnapshotSelectionRange(editor.state.doc, 3, 4)).toBeNull()
  } finally {
    editor.destroy()
  }
})
