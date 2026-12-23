import { Extension, getSchema, Node, type Extensions } from '@tiptap/core'
import StarterKit from '@tiptap/starter-kit'
import { TableKit } from '@tiptap/extension-table'
import { Node as ProseMirrorNode, Schema } from '@tiptap/pm/model'

const ReviewBlockId = Extension.create({
  name: 'reviewBlockId',
  addGlobalAttributes() {
    return [{
      types: ['paragraph', 'heading', 'table', 'tableRow', 'bulletList', 'orderedList', 'listItem', 'image'],
      attributes: {
        blockId: {
          default: null,
          renderHTML: ({ blockId }) => typeof blockId === 'string' && blockId !== '' ? { 'data-block-id': blockId } : {},
        },
      },
    }]
  },
})

const ReviewImage = Node.create({
  name: 'image',
  group: 'block',
  addAttributes() {
    return {
      src: { default: null },
      alt: { default: null },
      title: { default: null },
      width: { default: null },
      height: { default: null },
    }
  },
  renderHTML({ HTMLAttributes }) {
    return ['img', HTMLAttributes]
  },
})

const ReviewTableCellAlign = Extension.create({
  name: 'reviewTableCellAlign',
  addGlobalAttributes() {
    return [
      {
        types: ['tableCell', 'tableHeader'],
        attributes: {
          align: { default: null },
        },
      },
    ]
  },
})

export function createIsolatedSchema(custom?: Extensions): Schema {
  if (custom && custom.length > 0) {
    return getSchema(custom)
  }
  return getSchema([
    StarterKit.configure({
      link: { openOnClick: false },
    }),
    TableKit,
    ReviewBlockId,
    ReviewImage,
    ReviewTableCellAlign,
  ])
}

const SAFE_URL_PROTOCOLS = new Set(['http:', 'https:', 'mailto:'])

function isSafePreviewUrl(raw: unknown): boolean {
  if (typeof raw !== 'string') return false
  // eslint-disable-next-line no-control-regex
  const cleaned = raw.replace(/[\u0000-\u0020\u007f]+/g, '').trim()
  if (cleaned === '') return false
  try {
    return SAFE_URL_PROTOCOLS.has(new URL(cleaned).protocol.toLowerCase())
  } catch {
    return false
  }
}

function sanitizeTipTapNode(node: unknown, schema: Schema, allowImages: boolean): unknown {
  if (Array.isArray(node)) {
    return node.map((child) => sanitizeTipTapNode(child, schema, allowImages)).filter((n) => n !== null)
  }
  if (node === null || typeof node !== 'object') {
    return node
  }
  const obj = node as Record<string, unknown>
  const nodeType = typeof obj.type === 'string' ? obj.type : ''
  if (nodeType === 'image') {
    const attrs = (obj.attrs ?? {}) as Record<string, unknown>
    if (!isSafePreviewUrl(attrs.src)) {
      return null
    }
    if (!allowImages) {
      // Never load external image assets while inspecting historical snapshots.
      const label = typeof attrs.alt === 'string' && attrs.alt.trim() !== ''
        ? `[Изображение: ${attrs.alt.trim()}]`
        : '[Изображение]'
      return {
        type: 'paragraph',
        attrs: typeof attrs.blockId === 'string' ? { blockId: attrs.blockId } : {},
        content: [{ type: 'text', text: label }],
      }
    }
  }
  if (nodeType !== '' && nodeType !== 'text' && !schema.nodes[nodeType]) {
    // Safe fallback for unknown historical node types (never execute HTML or drop silently).
    return {
      type: 'paragraph',
      content: [{ type: 'text', text: `[Неподдерживаемый блок: ${nodeType}]` }],
    }
  }
  const next: Record<string, unknown> = { ...obj }
  if (Array.isArray(obj.marks)) {
    const safeMarks = obj.marks.filter((mark) => {
      if (mark === null || typeof mark !== 'object') return false
      const m = mark as Record<string, unknown>
      if (m.type === 'link') {
        const attrs = (m.attrs ?? {}) as Record<string, unknown>
        return isSafePreviewUrl(attrs.href)
      }
      return typeof m.type === 'string' && Boolean(schema.marks[m.type])
    })
    if (safeMarks.length > 0) next.marks = safeMarks.map((mark) =>
      mark.type === 'link' ? { type: 'link', attrs: { href: mark.attrs.href, rel: 'noopener noreferrer', target: '_blank' } } : mark,
    )
    else delete next.marks
  }
  if (Array.isArray(obj.content)) {
    next.content = sanitizeTipTapNode(obj.content, schema, allowImages)
  }
  return next
}

export function parseHistorySnapshot(raw: unknown, schema: Schema = createIsolatedSchema(), allowImages = false): ProseMirrorNode {
  return schema.nodeFromJSON(sanitizeTipTapNode(raw, schema, allowImages))
}
