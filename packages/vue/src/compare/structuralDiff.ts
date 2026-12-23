import { Fragment, type Mark, type Node as ProseMirrorNode, type Schema } from '@tiptap/pm/model'
import { StepMap } from '@tiptap/pm/transform'
import { ChangeSet, type Span, type TokenEncoder } from 'prosemirror-changeset'

export type DiffSpanKind = 'insert' | 'delete' | 'replace' | 'mark_change' | 'attr_change'

export interface MarkChangeDetail {
  before: Array<{ type: string; attrs: Record<string, unknown> }>
  after: Array<{ type: string; attrs: Record<string, unknown> }>
}

export interface AttrChangeEntry {
  nodeType: string
  blockId: string | null
  attr: string
  oldValue: unknown
  newValue: unknown
  fromB: number
  toB: number
}

export interface BlockAlignment {
  kind: 'matched' | 'inserted' | 'deleted'
  blockId: string | null
  fromNode: ProseMirrorNode | null
  toNode: ProseMirrorNode | null
  fromPosA: number | null
  toPosA: number | null
  fromPosB: number | null
  toPosB: number | null
  moved: boolean
  /** One-based positions for an actual reordering among surviving siblings. */
  move?: { from: number; to: number }
}

export interface InlineDiffSpan {
  kind: 'insert' | 'delete' | 'mark_change'
  fromA: number
  toA: number
  fromB: number
  toB: number
  text: string
  marksBefore: Array<{ type: string; attrs: Record<string, unknown> }>
  marksAfter: Array<{ type: string; attrs: Record<string, unknown> }>
}

export interface StructuralDiffResult {
  alignments: BlockAlignment[]
  inlineSpans: InlineDiffSpan[]
  attrChanges: AttrChangeEntry[]
  hasChanges: boolean
}

function canonicalSortObject(value: unknown): unknown {
  if (Array.isArray(value)) {
    return value.map(canonicalSortObject)
  }
  if (value !== null && typeof value === 'object') {
    const out: Record<string, unknown> = {}
    for (const key of Object.keys(value as Record<string, unknown>).sort()) {
      out[key] = canonicalSortObject((value as Record<string, unknown>)[key])
    }
    return out
  }
  return value
}

function encodeMarks(marks: readonly Mark[]): string {
  if (marks.length === 0) {
    return ''
  }
  const normalized = marks
    .map((m) => `${m.type.name}:${JSON.stringify(canonicalSortObject(m.attrs))}`)
    .sort()
  return normalized.join('|')
}

function encodeAttrsWithoutBlockId(attrs: Record<string, unknown>): string {
  const copy: Record<string, unknown> = {}
  for (const key of Object.keys(attrs).sort()) {
    if (key !== 'blockId') {
      copy[key] = canonicalSortObject(attrs[key])
    }
  }
  return JSON.stringify(copy)
}

/**
 * Custom `TokenEncoder` encoding active marks (name + sorted attrs) directly into
 * character tokens so `prosemirror-changeset` detects formatting changes (`bold`, `link` `href`, etc.)
 * rather than ignoring marks like `DefaultEncoder` does.
 */
export const MarkAwareEncoder: TokenEncoder<string> = {
  encodeCharacter(char: number, marks: readonly Mark[]): string {
    return `c:${char}:${encodeMarks(marks)}`
  },
  encodeNodeStart(node: ProseMirrorNode): string {
    return `s:${node.type.name}:${encodeAttrsWithoutBlockId(node.attrs)}`
  },
  encodeNodeEnd(node: ProseMirrorNode): string {
    return `e:${node.type.name}`
  },
  compareTokens(a: string, b: string): boolean {
    return a === b
  },
}

/** Deterministic 64-bit string simhash (Fowler-Noll-Vo shingle digest) for fallback block LCS alignment. */
export function textSimhash(text: string): string {
  const normalized = text.trim().toLowerCase().replace(/\s+/g, ' ')
  if (normalized.length === 0) {
    return '00000000'
  }
  let h1 = 0x811c9dc5
  let h2 = 0x811c9dc5
  for (let i = 0; i < normalized.length; i++) {
    const code = normalized.charCodeAt(i)
    h1 ^= code
    h1 = Math.imul(h1, 0x01000193)
    h2 ^= (code + (i & 0xff))
    h2 = Math.imul(h2, 0x01000193)
  }
  return (h1 >>> 0).toString(16).padStart(8, '0') + (h2 >>> 0).toString(16).padStart(8, '0')
}

interface AlignItem {
  index: number
  node: ProseMirrorNode
  pos: number
  blockId: string | null
  signature: string
  /** Trimmed text content, read once: the LCS fallback compares every pair of unmatched items. */
  text: string
  /** Lower-cased word set of `text`, built on first use by signatureSimilarity. */
  words: Set<string> | null
}

/** Alignment units for the direct children of `parent` (top-level blocks, list items, table rows). */
function collectAlignItems(parent: ProseMirrorNode): AlignItem[] {
  const items: AlignItem[] = []
  let pos = 0
  for (let i = 0; i < parent.childCount; i++) {
    const child = parent.child(i)
    const rawBlockId = child.attrs?.blockId
    const blockId = typeof rawBlockId === 'string' && rawBlockId !== '' ? rawBlockId : null
    const text = child.textContent
    items.push({
      index: i,
      node: child,
      pos,
      blockId,
      signature: `${child.type.name}:${textSimhash(text)}`,
      text: text.trim(),
      words: null,
    })
    pos += child.nodeSize
  }
  return items
}

function wordsOf(item: AlignItem): Set<string> {
  item.words ??= new Set(
    item.text
      .toLowerCase()
      .split(/\s+/)
      .map((word) => word.replace(/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/gu, ''))
      .filter((word) => word.length > 0),
  )
  return item.words
}

function signatureSimilarity(a: AlignItem, b: AlignItem): boolean {
  if (a.node.type.name !== b.node.type.name) {
    return false
  }
  if (a.signature === b.signature) {
    return true
  }
  const ta = a.text
  const tb = b.text
  if (ta.length === 0 && tb.length === 0) {
    return true
  }
  const minLen = Math.min(ta.length, tb.length)
  if (minLen === 0) {
    return false
  }
  // Pair blocks only when most of the shorter text is the same. One shared word,
  // or any two lists, is not the same block.
  const wordsA = wordsOf(a)
  const wordsB = wordsOf(b)
  const denom = Math.min(wordsA.size, wordsB.size)
  let shared = 0
  if (denom > 0) {
    for (const word of wordsA) {
      if (wordsB.has(word)) {
        shared++
      }
    }
    if (shared / denom >= 0.8) {
      return true
    }
  }
  let prefix = 0
  while (prefix < minLen && ta[prefix] === tb[prefix]) {
    prefix++
  }

  return prefix >= 24 && prefix / Math.max(ta.length, tb.length) >= 0.5
}

function uniqueItems(items: AlignItem[], key: 'blockId' | 'signature'): Map<string, AlignItem | null> {
  const index = new Map<string, AlignItem | null>()
  for (const item of items) {
    const value = item[key]
    if (value !== null) index.set(value, index.has(value) ? null : item)
  }
  return index
}

// Keep the fallback table within 1 MiB even on pasted documents with no block IDs.
const MAX_LCS_CELLS = 262_144

function alignSequence(
  itemsA: AlignItem[],
  itemsB: AlignItem[],
): BlockAlignment[] {
  const matchedA = new Set<number>()
  const matchedB = new Set<number>()
  const pairs: Array<{ a: AlignItem; b: AlignItem; moved: boolean }> = []

  // Stage 1a: Exact attrs.blockId matching (tracks moves across positions too).
  const unchanged = itemsA.length === itemsB.length && itemsA.every((a, i) => a.node.eq(itemsB[i].node))
  const byIdA = uniqueItems(itemsA, 'blockId')
  const byIdB = uniqueItems(itemsB, 'blockId')
  for (const a of itemsA) {
    if (a.blockId === null || (!unchanged && byIdA.get(a.blockId) !== a)) {
      continue
    }
    const b = unchanged ? itemsB[a.index] : byIdB.get(a.blockId)
    if (b && !matchedB.has(b.index)) {
      matchedA.add(a.index)
      matchedB.add(b.index)
      pairs.push({ a, b, moved: a.index !== b.index })
    }
  }

  // Distinct IDs cannot be paired on text alone. In legacy documents,
  // ambiguous repeated runs are deletions/insertions after a sequence change.
  const legacyA = itemsA.filter(item => item.blockId === null)
  const legacyB = itemsB.filter(item => item.blockId === null)
  const sameOrder = legacyA.length === legacyB.length && legacyA.every((a, i) =>
    a.index === legacyB[i].index && a.signature === legacyB[i].signature && a.text === legacyB[i].text)
  const uniqueA = uniqueItems(legacyA, 'signature')
  const uniqueB = uniqueItems(legacyB, 'signature')
  const remA = legacyA.filter(a => uniqueA.get(a.signature) === a && uniqueB.get(a.signature) !== null)
  const remB = legacyB.filter(b => uniqueB.get(b.signature) === b && uniqueA.get(b.signature) !== null)

  if (sameOrder || (remA.length + 1) * (remB.length + 1) > MAX_LCS_CELLS) {
    for (const a of sameOrder ? legacyA : remA) {
      const b = sameOrder ? itemsB[a.index] : uniqueB.get(a.signature)
      if (!b || b.text !== a.text) continue
      matchedA.add(a.index)
      matchedB.add(b.index)
      pairs.push({ a, b, moved: a.index !== b.index })
    }
  } else if (remA.length > 0 && remB.length > 0) {
    const n = remA.length
    const m = remB.length
    // One flat (n+1) x (m+1) table: a nested number[][] costs an array object per row.
    const width = m + 1
    const dp = new Int32Array((n + 1) * width)
    for (let i = n - 1; i >= 0; i--) {
      for (let j = m - 1; j >= 0; j--) {
        const cell = i * width + j
        dp[cell] = signatureSimilarity(remA[i], remB[j])
          ? 1 + dp[cell + width + 1]
          : Math.max(dp[cell + width], dp[cell + 1])
      }
    }

    let i = 0
    let j = 0
    while (i < n && j < m) {
      if (signatureSimilarity(remA[i], remB[j])) {
        matchedA.add(remA[i].index)
        matchedB.add(remB[j].index)
        pairs.push({ a: remA[i], b: remB[j], moved: false })
        i++
        j++
      } else if (dp[(i + 1) * width + j] >= dp[i * width + j + 1]) {
        i++
      } else {
        j++
      }
    }
  }

  const sourceOrder = new Map(pairs.slice().sort((x, y) => x.a.index - y.a.index)
    .map((pair, i) => [pair.a.index, i] as const))
  pairs.sort((p1, p2) => p1.b.index - p2.b.index)

  const alignments: BlockAlignment[] = []
  let cursorA = 0
  let cursorB = 0

  for (const [order, pair] of pairs.entries()) {
    while (cursorA < pair.a.index) {
      const a = itemsA[cursorA]
      if (!matchedA.has(a.index)) {
        alignments.push({
          kind: 'deleted',
          blockId: a.blockId,
          fromNode: a.node,
          toNode: null,
          fromPosA: a.pos,
          toPosA: a.pos + a.node.nodeSize,
          fromPosB: null,
          toPosB: null,
          moved: false,
        })
      }
      cursorA++
    }
    while (cursorB < pair.b.index) {
      const b = itemsB[cursorB]
      if (!matchedB.has(b.index)) {
        alignments.push({
          kind: 'inserted',
          blockId: b.blockId,
          fromNode: null,
          toNode: b.node,
          fromPosA: null,
          toPosA: null,
          fromPosB: b.pos,
          toPosB: b.pos + b.node.nodeSize,
          moved: false,
        })
      }
      cursorB++
    }

    alignments.push({
      kind: 'matched',
      blockId: pair.b.blockId ?? pair.a.blockId,
      fromNode: pair.a.node,
      toNode: pair.b.node,
      fromPosA: pair.a.pos,
      toPosA: pair.a.pos + pair.a.node.nodeSize,
      fromPosB: pair.b.pos,
      toPosB: pair.b.pos + pair.b.node.nodeSize,
      moved: pair.moved && sourceOrder.get(pair.a.index) !== order,
      ...(pair.moved && sourceOrder.get(pair.a.index) !== order
        ? { move: { from: pair.a.index + 1, to: pair.b.index + 1 } } : {}),
    })

    if (pair.a.index === cursorA) {
      cursorA++
    }
    if (pair.b.index === cursorB) {
      cursorB++
    }
  }

  while (cursorA < itemsA.length) {
    const a = itemsA[cursorA]
    if (!matchedA.has(a.index)) {
      alignments.push({
        kind: 'deleted',
        blockId: a.blockId,
        fromNode: a.node,
        toNode: null,
        fromPosA: a.pos,
        toPosA: a.pos + a.node.nodeSize,
        fromPosB: null,
        toPosB: null,
        moved: false,
      })
    }
    cursorA++
  }

  while (cursorB < itemsB.length) {
    const b = itemsB[cursorB]
    if (!matchedB.has(b.index)) {
      alignments.push({
        kind: 'inserted',
        blockId: b.blockId,
        fromNode: null,
        toNode: b.node,
        fromPosA: null,
        toPosA: null,
        fromPosB: b.pos,
        toPosB: b.pos + b.node.nodeSize,
        moved: false,
      })
    }
    cursorB++
  }

  for (const alignment of alignments) {
    const id = alignment.blockId
    if (id && (byIdA.get(id) === null || byIdB.get(id) === null)) alignment.blockId = null
  }
  return alignments
}

function diffOwnNodeAttributes(
  nodeA: ProseMirrorNode,
  nodeB: ProseMirrorNode,
  posB: number,
  out: AttrChangeEntry[],
): void {
  if (nodeA.type.name !== nodeB.type.name) {
    return
  }
  const blockId = typeof nodeB.attrs?.blockId === 'string' ? nodeB.attrs.blockId : null
  const keys = new Set([...Object.keys(nodeA.attrs), ...Object.keys(nodeB.attrs)])
  for (const attr of keys) {
    if (attr === 'blockId') {
      continue
    }
    const oldVal = nodeA.attrs[attr]
    const newVal = nodeB.attrs[attr]
    if (JSON.stringify(canonicalSortObject(oldVal)) !== JSON.stringify(canonicalSortObject(newVal))) {
      out.push({
        nodeType: nodeB.type.name,
        blockId,
        attr,
        oldValue: oldVal,
        newValue: newVal,
        fromB: posB,
        toB: posB + nodeB.nodeSize,
      })
    }
  }
}

function diffNodeAttributesRecursive(
  nodeA: ProseMirrorNode,
  nodeB: ProseMirrorNode,
  posB: number,
  out: AttrChangeEntry[],
): void {
  diffOwnNodeAttributes(nodeA, nodeB, posB, out)

  // Descend pairwise for structural subtrees (tableRow -> tableCell -> paragraph, etc.).
  if (!nodeA.isText && !nodeB.isText) {
    const count = Math.min(nodeA.childCount, nodeB.childCount)
    let childOffsetB = posB + 1
    for (let i = 0; i < count; i++) {
      const childA = nodeA.child(i)
      const childB = nodeB.child(i)
      diffNodeAttributesRecursive(childA, childB, childOffsetB, out)
      childOffsetB += childB.nodeSize
    }
  }
}

function collectMarksInRange(doc: ProseMirrorNode, from: number, to: number): Array<{ type: string; attrs: Record<string, unknown> }> {
  const seen = new Map<string, { type: string; attrs: Record<string, unknown> }>()
  doc.nodesBetween(Math.max(0, from), Math.min(doc.content.size, to), (node) => {
    for (const mark of node.marks) {
      const key = `${mark.type.name}:${JSON.stringify(canonicalSortObject(mark.attrs))}`
      if (!seen.has(key)) {
        seen.set(key, { type: mark.type.name, attrs: { ...mark.attrs } })
      }
    }
    return true
  })
  return [...seen.values()]
}

function splitMarkRuns(
  docA: ProseMirrorNode,
  fromA: number,
  toA: number,
  docB: ProseMirrorNode,
  fromB: number,
  toB: number,
  offsetA: number,
  offsetB: number,
  out: InlineDiffSpan[],
): void {
  // Compute boundary offsets relative to range start where inline mark sets change on either side.
  const cuts = new Set<number>([0, toA - fromA])
  const collectCuts = (doc: ProseMirrorNode, from: number, to: number): void => {
    let cursor = 0
    doc.nodesBetween(from, to, (node, pos) => {
      if (!node.isText) {
        return true
      }
      const start = Math.max(pos, from) - from
      const end = Math.min(pos + node.nodeSize, to) - from
      if (end > start) {
        cuts.add(start)
        cuts.add(end)
        cursor = end
      }
      return false
    })
    if (cursor > 0) {
      cuts.add(cursor)
    }
  }
  collectCuts(docA, fromA, toA)
  collectCuts(docB, fromB, toB)

  const sorted = [...cuts].sort((a, b) => a - b)
  for (let i = 0; i < sorted.length - 1; i++) {
    const segStart = sorted[i]
    const segEnd = sorted[i + 1]
    if (segEnd <= segStart) {
      continue
    }
    const segFromA = fromA + segStart
    const segToA = fromA + segEnd
    const segFromB = fromB + segStart
    const segToB = fromB + segEnd
    const marksBefore = collectMarksInRange(docA, segFromA, segToA)
    const marksAfter = collectMarksInRange(docB, segFromB, segToB)
    const sigBefore = marksBefore.map((m) => `${m.type}:${JSON.stringify(canonicalSortObject(m.attrs))}`).sort().join('|')
    const sigAfter = marksAfter.map((m) => `${m.type}:${JSON.stringify(canonicalSortObject(m.attrs))}`).sort().join('|')
    if (sigBefore !== sigAfter) {
      out.push({
        kind: 'mark_change',
        fromA: offsetA + segFromA,
        toA: offsetA + segToA,
        fromB: offsetB + segFromB,
        toB: offsetB + segToB,
        text: docB.textBetween(segFromB, segToB, '\n', '\n'),
        marksBefore,
        marksAfter,
      })
    }
  }
}

function diffAlignedBlockWithChangeSet(
  schema: Schema,
  blockA: ProseMirrorNode,
  blockB: ProseMirrorNode,
  offsetA: number,
  offsetB: number,
  spansOut: InlineDiffSpan[],
  attrsOut: AttrChangeEntry[],
  parent?: ProseMirrorNode,
): void {
  if (blockA.eq(blockB)) return
  // If container holds nested alignable children (listItem/tableRow), diff own attrs once then align children recursively.
  if (
    blockA.type.name === blockB.type.name
    && (blockA.type.name === 'bulletList' || blockA.type.name === 'orderedList' || blockA.type.name === 'table')
  ) {
    diffOwnNodeAttributes(blockA, blockB, offsetB, attrsOut)
    const childAlignments = alignSequence(collectAlignItems(blockA), collectAlignItems(blockB))
    for (const sub of childAlignments) {
      if (sub.kind === 'matched' && sub.fromNode && sub.toNode && sub.fromPosA !== null && sub.fromPosB !== null) {
        if (sub.move) {
          const target = offsetB + 1 + sub.fromPosB
          attrsOut.push({
            nodeType: sub.toNode.type.name,
            blockId: sub.blockId,
            attr: 'position',
            oldValue: sub.move.from,
            newValue: sub.move.to,
            fromB: target,
            toB: target + sub.toNode.nodeSize,
          })
        }
        diffAlignedBlockWithChangeSet(
          schema,
          sub.fromNode,
          sub.toNode,
          offsetA + 1 + sub.fromPosA,
          offsetB + 1 + sub.fromPosB,
          spansOut,
          attrsOut,
          blockA,
        )
      } else if (sub.kind === 'inserted' && sub.toNode && sub.fromPosB !== null) {
        spansOut.push({
          kind: 'insert',
          fromA: offsetA,
          toA: offsetA,
          fromB: offsetB + 1 + sub.fromPosB,
          toB: offsetB + 1 + sub.fromPosB + sub.toNode.nodeSize,
          text: sub.toNode.textContent,
          marksBefore: [],
          marksAfter: [],
        })
      } else if (sub.kind === 'deleted' && sub.fromNode && sub.fromPosA !== null) {
        spansOut.push({
          kind: 'delete',
          fromA: offsetA + 1 + sub.fromPosA,
          toA: offsetA + 1 + sub.fromPosA + sub.fromNode.nodeSize,
          fromB: offsetB + 1,
          toB: offsetB + 1,
          text: sub.fromNode.textContent,
          marksBefore: [],
          marksAfter: [],
        })
      }
    }
    return
  }

  diffNodeAttributesRecursive(blockA, blockB, offsetB, attrsOut)

  // A list item or row requires its parent in a valid document. Account for the
  // synthetic parent’s opening token when translating the diff back to the original document.
  const docA = schema.topNodeType.createAndFill(null, parent ? parent.copy(Fragment.from(blockA)) : blockA)
  const docB = schema.topNodeType.createAndFill(null, parent ? parent.copy(Fragment.from(blockB)) : blockB)
  if (!docA || !docB) {
    return
  }
  const docOffsetA = parent ? offsetA - 1 : offsetA
  const docOffsetB = parent ? offsetB - 1 : offsetB

  const cs = ChangeSet.create<number>(docA, (a, b) => (a === b ? a : a), MarkAwareEncoder)
  const map = new StepMap([0, docA.content.size, docB.content.size])
  const nextCs = cs.addSteps(docB, [map], 1)

  for (const ch of nextCs.changes) {
    const absFromA = docOffsetA + ch.fromA
    const absToA = docOffsetA + ch.toA
    const absFromB = docOffsetB + ch.fromB
    const absToB = docOffsetB + ch.toB

    const textA = docA.textBetween(ch.fromA, ch.toA, '\n', '\n')
    const textB = docB.textBetween(ch.fromB, ch.toB, '\n', '\n')
    const marksA = collectMarksInRange(docA, ch.fromA, ch.toA)
    const marksB = collectMarksInRange(docB, ch.fromB, ch.toB)

    // Identical text with changed marks/attrs detected by MarkAwareEncoder!
    if (textA.length > 0 && textA === textB) {
      const beforeCount = spansOut.length
      splitMarkRuns(docA, ch.fromA, ch.toA, docB, ch.fromB, ch.toB, docOffsetA, docOffsetB, spansOut)
      if (spansOut.length === beforeCount) {
        spansOut.push({
          kind: 'mark_change',
          fromA: absFromA,
          toA: absToA,
          fromB: absFromB,
          toB: absToB,
          text: textB,
          marksBefore: marksA,
          marksAfter: marksB,
        })
      }
      continue
    }

    const delLen = ch.deleted.reduce((sum: number, s: Span<number>) => sum + s.length, 0)
    const insLen = ch.inserted.reduce((sum: number, s: Span<number>) => sum + s.length, 0)

    if (delLen > 0) {
      spansOut.push({
        kind: 'delete',
        fromA: absFromA,
        toA: absToA,
        fromB: absFromB,
        toB: absFromB,
        text: textA,
        marksBefore: marksA,
        marksAfter: [],
      })
    }

    if (insLen > 0) {
      spansOut.push({
        kind: 'insert',
        fromA: absFromA,
        toA: absToA,
        fromB: absFromB,
        toB: absToB,
        text: textB,
        marksBefore: [],
        marksAfter: marksB,
      })
    }
  }
}

/**
 * Computes the two-stage structural diff between two fixed ProseMirror documents:
 * - Stage 1: Align top-level blocks, list items, and table rows via `attrs.blockId`, with LCS `(type + simhash)` fallback.
 * - Stage 2: Run `prosemirror-changeset` with `MarkAwareEncoder` inside aligned pairs + emit explicit `attr_change` records.
 */
export function computeStructuralDiff(
  fromDoc: ProseMirrorNode,
  toDoc: ProseMirrorNode,
  onFirstChange?: () => void,
): StructuralDiffResult {
  const schema = toDoc.type.schema
  const itemsA = collectAlignItems(fromDoc)
  const itemsB = collectAlignItems(toDoc)
  const alignments = alignSequence(itemsA, itemsB)

  const inlineSpans: InlineDiffSpan[] = []
  const attrChanges: AttrChangeEntry[] = []

  let lastPosB = 0
  for (const item of alignments) {
    if (item.kind === 'matched' && item.fromNode && item.toNode && item.fromPosA !== null && item.fromPosB !== null) {
      if (item.move) {
        attrChanges.push({
          nodeType: item.toNode.type.name, blockId: item.blockId, attr: 'position',
          oldValue: item.move.from, newValue: item.move.to,
          fromB: item.fromPosB, toB: item.fromPosB + item.toNode.nodeSize,
        })
      }
      diffAlignedBlockWithChangeSet(
        schema,
        item.fromNode,
        item.toNode,
        item.fromPosA,
        item.fromPosB,
        inlineSpans,
        attrChanges,
      )
      lastPosB = item.toPosB ?? (item.fromPosB + item.toNode.nodeSize)
    } else if (item.kind === 'inserted' && item.toNode && item.fromPosB !== null && item.toPosB !== null) {
      inlineSpans.push({
        kind: 'insert',
        fromA: item.fromPosA ?? 0,
        toA: item.fromPosA ?? 0,
        fromB: item.fromPosB,
        toB: item.toPosB,
        text: item.toNode.textContent,
        marksBefore: [],
        marksAfter: collectMarksInRange(item.toNode, 0, item.toNode.content.size),
      })
      lastPosB = item.toPosB
    } else if (item.kind === 'deleted' && item.fromNode && item.fromPosA !== null && item.toPosA !== null) {
      const insertAtB = Math.max(0, Math.min(toDoc.content.size, lastPosB))
      inlineSpans.push({
        kind: 'delete',
        fromA: item.fromPosA,
        toA: item.toPosA,
        fromB: insertAtB,
        toB: insertAtB,
        text: item.fromNode.textContent,
        marksBefore: collectMarksInRange(item.fromNode, 0, item.fromNode.content.size),
        marksAfter: [],
      })
    }
    if (onFirstChange && (item.moved || inlineSpans.length > 0 || attrChanges.length > 0)) {
      onFirstChange()
      onFirstChange = undefined
    }
  }

  return {
    alignments,
    inlineSpans,
    attrChanges,
    hasChanges: inlineSpans.length > 0 || attrChanges.length > 0 || alignments.some((a) => a.moved),
  }
}
