<script setup lang="ts">
import { Extension, getSchema, Node, type Extensions } from '@tiptap/core'
import StarterKit from '@tiptap/starter-kit'
import { TableKit } from '@tiptap/extension-table'
import { Node as ProseMirrorNode, Schema } from '@tiptap/pm/model'
import { EditorState, Plugin, PluginKey } from '@tiptap/pm/state'
import { Decoration, DecorationSet, EditorView } from '@tiptap/pm/view'
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { computeStructuralDiff, type StructuralDiffResult } from '../compare/structuralDiff'
import {
  buildSemanticHistoryDiff,
  resolveHistoryNavigationTarget,
  type HistoryEditEvidenceLike,
  type HistoryTargetInput,
  type HistoryTargetMatch,
  type SemanticChangeItem,
  type SemanticHistoryResult,
} from '../compare/semanticHistory'
import type {
  CompareLayout,
  DocumentRevisionSummary,
  RevisionApproval,
  RevisionHold,
  RevisionPin,
} from '../types/review'

const props = withDefaults(
  defineProps<{
    /** Base immutable revision TipTap JSON content (or single preview content when `mode === 'preview'`). */
    fromContent: Record<string, unknown>
    /** Target immutable revision TipTap JSON content (ignored when `mode === 'preview'`). */
    toContent?: Record<string, unknown> | null
    mode?: 'compare' | 'preview'
    extensions?: Extensions
    nodeId?: string
    revisions?: DocumentRevisionSummary[]
    pins?: RevisionPin[]
    holds?: RevisionHold[]
    approvals?: RevisionApproval[]
    approvalConflictId?: string | null
    focusBlockId?: string | null
    activeChangeKey?: string | null
    editEvidence?: HistoryEditEvidenceLike | null
    initialLayout?: CompareLayout
    /** Optional externally controlled layout ('inline' | 'side-by-side' | 'before-only' | 'after-only'). */
    layout?: CompareLayout | 'before-only' | 'after-only'
    hideToolbar?: boolean
    collapseUnchanged?: boolean
    allowHistoricalImages?: boolean
  }>(),
  {
    toContent: null,
    mode: 'compare',
    extensions: undefined,
    nodeId: undefined,
    revisions: () => [],
    pins: () => [],
    holds: () => [],
    approvals: () => [],
    focusBlockId: null,
    activeChangeKey: null,
    editEvidence: null,
    initialLayout: 'inline',
    layout: undefined,
    hideToolbar: false,
    collapseUnchanged: false,
    allowHistoricalImages: false,
  },
)

const emit = defineEmits<{
  compared: [result: StructuralDiffResult]
  semanticCompared: [result: SemanticHistoryResult]
  measured: [timings: { compareMs: number; firstChangeMs: number | null; renderMs: number }]
  layoutChange: [layout: CompareLayout]
  'update:activeChangeKey': [key: string | null]
  pin: [revisionId: string]
  unpin: [revisionId: string]
  restore: [revisionId: string]
  selectRevision: [revisionId: string]
  exportRevision: [revisionId: string]
}>()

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

function createIsolatedSchema(custom?: Extensions): Schema {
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

const COMPARE_DECORATION_KEY = new PluginKey('vaulterIsolatedCompareDecorations')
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
    if (safeMarks.length > 0) next.marks = safeMarks
    else delete next.marks
  }
  if (Array.isArray(obj.content)) {
    next.content = sanitizeTipTapNode(obj.content, schema, allowImages)
  }
  return next
}

function formatAttrVal(v: unknown): string {
  if (v === null || v === undefined) return 'none'
  return typeof v === 'object' ? JSON.stringify(v) : String(v)
}

function buildCompareDecorations(
  doc: ProseMirrorNode,
  diff: StructuralDiffResult | null,
  semantic: SemanticHistoryResult | null,
  activeKey: string | null,
  revealedRewrites: ReadonlySet<string>,
  revealedExact: ReadonlySet<string>,
  expandedRuns: ReadonlySet<string>,
  collapseUnchanged: boolean,
  onExpandRun?: (runId: string) => void,
  onToggleRewrite?: (key: string) => void,
  onToggleExact?: (key: string) => void,
): DecorationSet {
  if (!diff || !diff.hasChanges) {
    return DecorationSet.empty
  }

  const size = doc.content.size
  const decorations: Decoration[] = []

  // Highlight active semantic block & attach rewrite/exact reveal toggles when needed.
  const itemByPos = new Map<number, SemanticChangeItem>()
  if (semantic) {
    for (const item of semantic.allItems) {
      if (item.posB !== null && item.toPosB !== null && item.posB >= 0 && item.toPosB <= size) {
        itemByPos.set(item.posB, item)
        const isActive = item.key === activeKey
        if (item.kind === 'rewrite' && item.beforeText) {
          const widgetPos = Math.min(size, item.toPosB)
          decorations.push(Decoration.widget(widgetPos, () => {
            const box = document.createElement('div')
            box.className = 'vaulter-diff-rewrite-box'
            box.dataset.changeKey = item.key
            const btn = document.createElement('button')
            btn.type = 'button'
            btn.className = 'vaulter-diff-action-btn'
            btn.textContent = revealedRewrites.has(item.key) ? 'Скрыть прежний абзац' : 'Показать прежний абзац'
            btn.addEventListener('click', (ev) => { ev.stopPropagation(); onToggleRewrite?.(item.key) })
            box.appendChild(btn)
            if (item.exactTokens.length > 0) {
              const exactBtn = document.createElement('button')
              exactBtn.type = 'button'
              exactBtn.className = 'vaulter-diff-action-btn'
              exactBtn.textContent = revealedExact.has(item.key) ? 'Скрыть точные отличия' : 'Показать точные отличия'
              exactBtn.addEventListener('click', (ev) => { ev.stopPropagation(); onToggleExact?.(item.key) })
              box.appendChild(exactBtn)
            }
            if (revealedRewrites.has(item.key)) {
              const prev = document.createElement('del')
              prev.className = 'vaulter-diff-prev-block'
              prev.textContent = item.beforeText
              box.appendChild(prev)
            }
            if (revealedExact.has(item.key)) {
              const exact = document.createElement('div')
              exact.className = 'vaulter-diff-exact-inline'
              for (const tok of item.exactTokens) {
                const el = document.createElement(tok.kind === 'delete' ? 'del' : tok.kind === 'insert' ? 'ins' : 'span')
                if (tok.critical) el.dataset.critical = tok.critical
                el.textContent = tok.text
                exact.appendChild(el)
              }
              box.appendChild(exact)
            }
            return box
          }, { side: 1 }))
        }
        if (item.posB < item.toPosB) {
          decorations.push(Decoration.node(item.posB, item.toPosB, {
            class: isActive ? 'vaulter-diff-block vaulter-diff-block--active' : 'vaulter-diff-block',
            'data-change-key': item.key,
            'data-change-kind': item.kind,
          }))
        }
      } else if (item.kind === 'delete' && item.beforeText) {
        const pos = Math.max(0, Math.min(size, item.posB ?? 0))
        const isActive = item.key === activeKey
        decorations.push(Decoration.widget(pos, () => {
          const el = document.createElement('div')
          el.className = isActive
            ? 'vaulter-diff-deleted-block vaulter-diff-block--active'
            : 'vaulter-diff-deleted-block'
          el.dataset.changeKey = item.key
          el.dataset.changeKind = 'delete'
          el.dataset.diffKind = 'delete'
          const badge = document.createElement('span')
          badge.className = 'vaulter-diff-kind-badge'
          badge.textContent = 'Удалено'
          const text = document.createElement('del')
          text.textContent = item.beforeText
          el.appendChild(badge)
          el.appendChild(text)
          return el
        }, { side: -1 }))
      }
    }

    if (collapseUnchanged && semantic.unchangedRuns.length > 0) {
      for (const run of semantic.unchangedRuns) {
        if (expandedRuns.has(run.id)) continue
        const from = Math.max(0, Math.min(size, run.fromPosB))
        const to = Math.max(from, Math.min(size, run.toPosB))
        if (to <= from) continue
        decorations.push(Decoration.node(from, to, {
          class: 'vaulter-diff-collapsed-node',
          'data-unchanged-run': run.id,
        }))
        decorations.push(Decoration.widget(from, () => {
          const btn = document.createElement('button')
          btn.type = 'button'
          btn.className = 'vaulter-diff-expand-run'
          btn.dataset.expandRun = run.id
          btn.textContent = `Показать неизменённые абзацы (${run.count})`
          btn.addEventListener('click', (ev) => { ev.stopPropagation(); onExpandRun?.(run.id) })
          return btn
        }, { side: -1 }))
      }
    }
  }

  for (const span of diff.inlineSpans) {
    // Avoid duplicating deleted whole blocks that already render as rich semantic deleted blocks.
    const parentSemantic = semantic?.allItems.find((i) => i.kind === 'delete' && i.beforeText === span.text && (i.posB ?? 0) === span.fromB)
    if (span.kind === 'delete' && parentSemantic) continue

    if (span.kind === 'insert') {
      const from = Math.max(0, Math.min(size, span.fromB))
      const to = Math.max(from, Math.min(size, span.toB))
      if (to > from) {
        decorations.push(
          Decoration.inline(from, to, {
            class: 'vaulter-diff-insert',
            'data-diff-kind': 'insert',
          }),
        )
      }
    } else if (span.kind === 'mark_change') {
      const from = Math.max(0, Math.min(size, span.fromB))
      const to = Math.max(from, Math.min(size, span.toB))
      if (to > from) {
        decorations.push(
          Decoration.inline(from, to, {
            class: 'vaulter-diff-mark-change',
            'data-diff-kind': 'mark_change',
          }),
        )
      }
    } else if (span.kind === 'delete' && span.text.length > 0) {
      const pos = Math.max(0, Math.min(size, span.fromB))
      decorations.push(
        Decoration.widget(
          pos,
          () => {
            const el = document.createElement('span')
            el.className = 'vaulter-diff-delete'
            el.dataset.diffKind = 'delete'
            el.textContent = span.text
            return el
          },
          { side: -1 },
        ),
      )
    }
  }

  for (const attrChange of diff.attrChanges) {
    const pos = Math.max(0, Math.min(size, attrChange.fromB))
    decorations.push(
      Decoration.widget(
        pos,
        () => {
          const badge = document.createElement('span')
          badge.className = 'vaulter-diff-attr-badge'
          badge.dataset.diffKind = 'attr_change'
          badge.dataset.attr = attrChange.attr
          badge.textContent = attrChange.attr === 'position'
            ? `Перенесено: ${formatAttrVal(attrChange.oldValue)} → ${formatAttrVal(attrChange.newValue)}`
            : `${attrChange.nodeType}.${attrChange.attr}: ${formatAttrVal(attrChange.oldValue)} -> ${formatAttrVal(attrChange.newValue)}`
          return badge
        },
        { side: -1 },
      ),
    )
  }

  return DecorationSet.create(doc, decorations)
}

const mountEl = ref<HTMLElement | null>(null)
const fromMountEl = ref<HTMLElement | null>(null)
const panesEl = ref<HTMLElement | null>(null)
const view = shallowRef<EditorView | null>(null)
const fromView = shallowRef<EditorView | null>(null)
const internalLayout = ref<CompareLayout | 'before-only' | 'after-only'>(props.layout ?? props.initialLayout)
const activeKeyInternal = ref<string | null>(props.activeChangeKey ?? null)
const revealedRewrites = ref<Set<string>>(new Set())
const revealedExact = ref<Set<string>>(new Set())
const expandedRuns = ref<Set<string>>(new Set())
const diffResult = shallowRef<StructuralDiffResult | null>(null)
const semanticResult = shallowRef<SemanticHistoryResult | null>(null)
const fromDoc = shallowRef<ProseMirrorNode | null>(null)
const toDoc = shallowRef<ProseMirrorNode | null>(null)

const effectiveLayout = computed(() => props.layout ?? internalLayout.value)
const effectiveActiveKey = computed(() => props.activeChangeKey ?? activeKeyInternal.value)
const effectiveMode = computed<'compare' | 'preview'>(() =>
  props.mode === 'preview' || effectiveLayout.value === 'before-only' ? 'preview' : 'compare',
)

const pinnedIds = computed(() => new Set(props.pins.map((p) => p.revision_id)))

const activeHoldsByRevision = computed(() => {
  const map = new Map<string, RevisionHold[]>()
  for (const h of props.holds) {
    if (h.released_at) continue
    const list = map.get(h.revision_id) ?? []
    list.push(h)
    map.set(h.revision_id, list)
  }
  return map
})

const approvalsByRevision = computed(() => {
  const map = new Map<string, RevisionApproval[]>()
  for (const a of props.approvals) {
    const list = map.get(a.revision_id) ?? []
    list.push(a)
    map.set(a.revision_id, list)
  }
  return map
})

const currentChangeIndex = ref(0)
const totalChanges = computed(() => {
  if (semanticResult.value && semanticResult.value.items.length > 0) {
    return semanticResult.value.items.length
  }
  if (!diffResult.value) return 0
  return diffResult.value.inlineSpans.length + diffResult.value.attrChanges.length
})

const insertCount = computed(() => diffResult.value?.inlineSpans.filter((s) => s.kind === 'insert').length ?? 0)
const deleteCount = computed(() => diffResult.value?.inlineSpans.filter((s) => s.kind === 'delete').length ?? 0)
const markChangeCount = computed(() => diffResult.value?.inlineSpans.filter((s) => s.kind === 'mark_change').length ?? 0)
const attrChangeCount = computed(() => diffResult.value?.attrChanges.length ?? 0)

let syncLock: 'base' | 'target' | null = null
let syncFrame: number | undefined

function attachScrollSync(): void {
  const baseEl = fromMountEl.value
  const targetEl = mountEl.value
  if (!baseEl || !targetEl || effectiveLayout.value !== 'side-by-side') return
  const sync = (source: 'base' | 'target', from: HTMLElement, to: HTMLElement) => {
    if (syncLock && syncLock !== source) return
    syncLock = source
    const maxFrom = Math.max(1, from.scrollHeight - from.clientHeight)
    const maxTo = Math.max(1, to.scrollHeight - to.clientHeight)
    const ratio = from.scrollTop / maxFrom
    to.scrollTop = Math.round(ratio * maxTo)
    if (syncFrame !== undefined) cancelAnimationFrame(syncFrame)
    syncFrame = requestAnimationFrame(() => { syncLock = null; syncFrame = undefined })
  }
  baseEl.onscroll = () => sync('base', baseEl, targetEl)
  targetEl.onscroll = () => sync('target', targetEl, baseEl)
}

function detachScrollSync(): void {
  if (syncFrame !== undefined) {
    cancelAnimationFrame(syncFrame)
    syncFrame = undefined
  }
  syncLock = null
  if (fromMountEl.value) fromMountEl.value.onscroll = null
  if (mountEl.value) mountEl.value.onscroll = null
}

function scrollToFocusedBlock(): void {
  const blockId = props.focusBlockId
  if (!blockId || !mountEl.value) return
  const target = mountEl.value.querySelector(`[data-block-id="${CSS.escape(blockId)}"]`)
  if (target instanceof HTMLElement && typeof target.scrollIntoView === 'function') {
    target.scrollIntoView({ block: 'center', behavior: prefersReducedMotion() ? 'auto' : 'smooth' })
  }
}

function prefersReducedMotion(): boolean {
  return typeof window !== 'undefined'
    && typeof window.matchMedia === 'function'
    && window.matchMedia('(prefers-reduced-motion: reduce)').matches
}

function scrollToChangeKey(key: string): boolean {
  if (!mountEl.value) return false
  const el = mountEl.value.querySelector(`[data-change-key="${CSS.escape(key)}"]`)
  if (el instanceof HTMLElement && typeof el.scrollIntoView === 'function') {
    el.scrollIntoView({ block: 'center', behavior: prefersReducedMotion() ? 'auto' : 'smooth' })
    return true
  }
  return false
}

function jumpToChangeKey(key: string): boolean {
  const sem = semanticResult.value
  if (!sem) return false
  const idx = sem.items.findIndex((i) => i.key === key)
  if (idx >= 0) currentChangeIndex.value = idx
  activeKeyInternal.value = key
  emit('update:activeChangeKey', key)
  updateDecorationsOnly()
  return scrollToChangeKey(key)
}

function jumpToBlockId(blockId: string): HistoryTargetMatch {
  const sem = semanticResult.value
  if (!sem) return { found: false, changeKey: null, blockId: null, reason: 'not_ready' }
  const match = resolveHistoryNavigationTarget(sem, { blockId })
  if (match.found && match.changeKey) {
    jumpToChangeKey(match.changeKey)
    return match
  }
  if (mountEl.value) {
    const el = mountEl.value.querySelector(`[data-block-id="${CSS.escape(blockId)}"]`)
    if (el instanceof HTMLElement && typeof el.scrollIntoView === 'function') {
      el.scrollIntoView({ block: 'center', behavior: prefersReducedMotion() ? 'auto' : 'smooth' })
      return { found: true, changeKey: null, blockId }
    }
  }
  return match
}

function jumpToTarget(target: HistoryTargetInput): HistoryTargetMatch {
  const sem = semanticResult.value
  if (!sem) return { found: false, changeKey: null, blockId: null, reason: 'not_ready' }
  const match = resolveHistoryNavigationTarget(sem, target)
  if (match.found && match.changeKey) {
    jumpToChangeKey(match.changeKey)
  } else if (match.blockId) {
    jumpToBlockId(match.blockId)
  }
  return match
}

function jumpToChange(index: number): void {
  const total = totalChanges.value
  if (total === 0) {
    currentChangeIndex.value = 0
    return
  }
  const normalized = ((index % total) + total) % total
  currentChangeIndex.value = normalized
  const sem = semanticResult.value
  if (sem && sem.items[normalized]) {
    jumpToChangeKey(sem.items[normalized].key)
    return
  }
  const els = mountEl.value?.querySelectorAll('[data-diff-kind]')
  const target = els?.[normalized]
  if (target instanceof HTMLElement && typeof target.scrollIntoView === 'function') {
    target.scrollIntoView({ block: 'center', behavior: prefersReducedMotion() ? 'auto' : 'smooth' })
  }
}

function nextChange(): void {
  jumpToChange(currentChangeIndex.value + 1)
}

function prevChange(): void {
  jumpToChange(currentChangeIndex.value - 1)
}

function setLayout(next: CompareLayout): void {
  if (internalLayout.value === next) return
  internalLayout.value = next
  emit('layoutChange', next)
}

function revealRewrite(key: string): void {
  const next = new Set(revealedRewrites.value)
  if (next.has(key)) next.delete(key)
  else next.add(key)
  revealedRewrites.value = next
  updateDecorationsOnly()
}

function revealExactDiff(key: string): void {
  const next = new Set(revealedExact.value)
  if (next.has(key)) next.delete(key)
  else next.add(key)
  revealedExact.value = next
  updateDecorationsOnly()
}

function expandUnchangedRun(runId: string): void {
  const next = new Set(expandedRuns.value)
  next.add(runId)
  expandedRuns.value = next
  updateDecorationsOnly()
}

function updateDecorationsOnly(): void {
  if (!view.value || !diffResult.value) return
  // Re-dispatch a lightweight state refresh so decorations reflect active key / expanded runs without re-diffing!
  const schema = view.value.state.schema
  const activeKey = effectiveActiveKey.value
  const currentDiff = diffResult.value
  const currentSemantic = semanticResult.value
  const nextState = EditorState.create({
    schema,
    doc: view.value.state.doc,
    plugins: [
      new Plugin({
        key: COMPARE_DECORATION_KEY,
        props: {
          decorations(st) {
            return buildCompareDecorations(
              st.doc,
              currentDiff,
              currentSemantic,
              activeKey,
              revealedRewrites.value,
              revealedExact.value,
              expandedRuns.value,
              props.collapseUnchanged,
              expandUnchangedRun,
              revealRewrite,
              revealExactDiff,
            )
          },
        },
      }),
    ],
  })
  view.value.updateState(nextState)
}

function renderIsolatedView(): void {
  if (!mountEl.value) return

  const started = performance.now()
  const schema = createIsolatedSchema(props.extensions)
  const sanitizedFrom = sanitizeTipTapNode(props.fromContent, schema, props.allowHistoricalImages) as Record<string, unknown>
  const parsedFrom = schema.nodeFromJSON(sanitizedFrom)
  const isBeforeOnly = effectiveLayout.value === 'before-only'
  const effectiveToJson = isBeforeOnly
    ? props.fromContent
    : (props.mode === 'compare' && props.toContent !== null ? props.toContent : props.fromContent)
  const parsedTo = effectiveToJson === props.fromContent
    ? parsedFrom
    : schema.nodeFromJSON(sanitizeTipTapNode(effectiveToJson, schema, props.allowHistoricalImages) as Record<string, unknown>)

  fromDoc.value = parsedFrom
  toDoc.value = parsedTo

  let firstChangeMs: number | null = null
  const computedDiff = computeStructuralDiff(parsedFrom, parsedTo, () => {
    firstChangeMs = performance.now() - started
  })
  const semantic = props.mode === 'compare' && effectiveLayout.value !== 'before-only' && effectiveLayout.value !== 'after-only'
    ? buildSemanticHistoryDiff(parsedFrom, parsedTo, { editEvidence: props.editEvidence })
    : buildSemanticHistoryDiff(parsedFrom, parsedTo, { editEvidence: props.editEvidence })
  const compared = performance.now()

  diffResult.value = computedDiff
  semanticResult.value = semantic

  const showDecorations = effectiveMode.value === 'compare' && effectiveLayout.value !== 'after-only' && effectiveLayout.value !== 'before-only'
  const state = EditorState.create({
    schema,
    doc: isBeforeOnly ? parsedFrom : parsedTo,
    plugins: showDecorations ? [
      new Plugin({
        key: COMPARE_DECORATION_KEY,
        props: {
          decorations(st) {
            return buildCompareDecorations(
              st.doc,
              computedDiff,
              semantic,
              effectiveActiveKey.value,
              revealedRewrites.value,
              revealedExact.value,
              expandedRuns.value,
              props.collapseUnchanged,
              expandUnchangedRun,
              revealRewrite,
              revealExactDiff,
            )
          },
        },
      }),
    ] : [],
  })

  if (view.value) {
    view.value.updateState(state)
  } else {
    // Isolated read-only EditorView: never bound to Yjs or any live editor.
    view.value = new EditorView(mountEl.value, {
      state,
      editable: () => false,
      dispatchTransaction() {
        // Read-only immutable history preview/compare blocks any transaction mutations.
      },
    })
  }

  detachScrollSync()
  if (effectiveLayout.value === 'side-by-side' && props.mode === 'compare' && fromMountEl.value) {
    const fromState = EditorState.create({ schema, doc: parsedFrom })
    if (fromView.value) {
      fromView.value.updateState(fromState)
    } else {
      fromView.value = new EditorView(fromMountEl.value, {
        state: fromState,
        editable: () => false,
        dispatchTransaction() {
          // Read-only base pane.
        },
      })
    }
    attachScrollSync()
  } else if (fromView.value) {
    fromView.value.destroy()
    fromView.value = null
  }

  emit('measured', { compareMs: compared - started, firstChangeMs, renderMs: performance.now() - compared })
  emit('compared', computedDiff)
  emit('semanticCompared', semantic)
  if (effectiveActiveKey.value) {
    scrollToChangeKey(effectiveActiveKey.value)
  } else {
    scrollToFocusedBlock()
  }
}

onMounted(() => {
  renderIsolatedView()
})

watch(() => props.focusBlockId, scrollToFocusedBlock, { flush: 'post' })
watch(() => props.activeChangeKey, (key) => {
  if (key && key !== activeKeyInternal.value) {
    activeKeyInternal.value = key
    const idx = semanticResult.value?.items.findIndex((i) => i.key === key) ?? -1
    if (idx >= 0) currentChangeIndex.value = idx
    updateDecorationsOnly()
    scrollToChangeKey(key)
  }
})
watch(
  () => [props.fromContent, props.toContent, props.mode, effectiveLayout.value, props.extensions, props.editEvidence, props.collapseUnchanged],
  () => {
    renderIsolatedView()
  },
  { deep: false, flush: 'post' },
)

onBeforeUnmount(() => {
  detachScrollSync()
  view.value?.destroy()
  view.value = null
  fromView.value?.destroy()
  fromView.value = null
})

defineExpose({
  view,
  fromView,
  layout: effectiveLayout,
  setLayout,
  diffResult,
  semanticResult,
  fromDoc,
  toDoc,
  insertCount,
  deleteCount,
  markChangeCount,
  attrChangeCount,
  totalChanges,
  currentChangeIndex,
  activeChangeKey: effectiveActiveKey,
  nextChange,
  prevChange,
  jumpToChangeKey,
  jumpToBlockId,
  jumpToTarget,
  revealRewrite,
  revealExactDiff,
  expandUnchangedRun,
})
</script>

<template>
  <div class="vaulter-history-compare" :data-mode="mode" :data-layout="effectiveLayout" data-readonly="true">
    <div v-if="mode === 'compare' && !hideToolbar" class="vaulter-history-compare__toolbar">
      <button
        type="button"
        data-layout-option="inline"
        :aria-pressed="effectiveLayout === 'inline'"
        @click="setLayout('inline')"
      >
        Inline
      </button>
      <button
        type="button"
        data-layout-option="side-by-side"
        :aria-pressed="effectiveLayout === 'side-by-side'"
        @click="setLayout('side-by-side')"
      >
        Side-by-side
      </button>
      <template v-if="totalChanges > 0">
        <button type="button" data-action="prev-change" @click="prevChange">Prev change</button>
        <button type="button" data-action="next-change" @click="nextChange">Next change</button>
        <span class="vaulter-history-compare__change-pos" data-role="change-index">
          {{ currentChangeIndex + 1 }} / {{ totalChanges }}
        </span>
      </template>
    </div>
    <div v-if="mode === 'compare' && !hideToolbar && diffResult" class="vaulter-history-compare__summary">
      <span class="vaulter-history-compare__stat" data-stat="inserts">+{{ insertCount }}</span>
      <span class="vaulter-history-compare__stat" data-stat="deletes">-{{ deleteCount }}</span>
      <span class="vaulter-history-compare__stat" data-stat="marks">~marks: {{ markChangeCount }}</span>
      <span class="vaulter-history-compare__stat" data-stat="attrs">attrs: {{ attrChangeCount }}</span>
    </div>
    <div class="vaulter-history-compare__body">
      <aside v-if="revisions.length > 0" class="vaulter-history-compare__timeline" data-testid="revision-timeline">
        <ul>
          <li
            v-for="rev in revisions"
            :key="rev.id"
            :data-revision-id="rev.id"
            :data-pinned="pinnedIds.has(rev.id) ? 'true' : 'false'"
          >
            <span>#{{ rev.number }} {{ rev.label || (rev.is_autosave ? 'Autosave' : 'Revision') }}</span>
            <span
              v-if="(activeHoldsByRevision.get(rev.id)?.length ?? 0) > 0"
              class="vaulter-history-compare__badge"
              data-role="hold-count"
              :data-hold-count="activeHoldsByRevision.get(rev.id)?.length ?? 0"
            >
              {{ activeHoldsByRevision.get(rev.id)?.length }} hold(s)
            </span>
            <span
              v-for="appr in (approvalsByRevision.get(rev.id) ?? [])"
              :key="appr.id"
              class="vaulter-history-compare__badge"
              data-role="approval-badge"
              :data-approval-state="appr.state"
            >
              {{ appr.external_system }}: {{ appr.state }}
              <span v-if="approvalConflictId === appr.id" role="status">
                <slot name="approvalConflict" :approval="appr">
                  The assignment changed. Your decision was not applied. The current state is {{ appr.state }}.
                </slot>
              </span>
            </span>
            <button type="button" data-action="select-revision" @click="emit('selectRevision', rev.id)">
              Compare
            </button>
            <button type="button" data-action="export-revision" @click="emit('exportRevision', rev.id)">
              Export
            </button>
            <button
              v-if="pinnedIds.has(rev.id)"
              type="button"
              data-action="unpin"
              @click="emit('unpin', rev.id)"
            >
              Unpin
            </button>
            <button
              v-else
              type="button"
              data-action="pin"
              @click="emit('pin', rev.id)"
            >
              Pin
            </button>
            <button type="button" data-action="restore" @click="emit('restore', rev.id)">
              Restore
            </button>
          </li>
        </ul>
      </aside>
      <div ref="panesEl" class="vaulter-history-compare__panes" :class="{ 'vaulter-history-compare__panes--split': effectiveLayout === 'side-by-side' }">
        <div
          v-if="effectiveLayout === 'side-by-side' && mode === 'compare'"
          ref="fromMountEl"
          class="vaulter-history-compare__surface vaulter-history-compare__surface--base"
          data-pane="base"
        />
        <div ref="mountEl" class="vaulter-history-compare__surface" data-pane="target" />
      </div>
    </div>
  </div>
</template>

<style scoped>
.vaulter-history-compare__panes--split {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
  gap: 16px;
}
.vaulter-history-compare__surface {
  overflow: auto;
  min-width: 0;
}
:deep(.vaulter-diff-insert) {
  background: color-mix(in srgb, #18a058 18%, transparent);
  text-decoration: underline;
  text-decoration-color: #18a058;
  text-underline-offset: 2px;
  border-radius: 2px;
}
:deep(.vaulter-diff-delete) {
  background: color-mix(in srgb, #d03050 14%, transparent);
  text-decoration: line-through;
  text-decoration-color: #d03050;
  padding: 0 2px;
  border-radius: 2px;
}
:deep(.vaulter-diff-mark-change) {
  outline: 1.5px dashed #d97706;
  outline-offset: 1px;
  border-radius: 2px;
}
:deep(.vaulter-diff-block--active) {
  outline: 2px solid var(--color-action-primary, #2080f0);
  outline-offset: 4px;
  border-radius: 4px;
}
:deep(.vaulter-diff-deleted-block) {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 6px 10px;
  margin: 6px 0;
  border-left: 3px solid #d03050;
  background: color-mix(in srgb, #d03050 10%, transparent);
  border-radius: 4px;
}
:deep(.vaulter-diff-kind-badge) {
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.02em;
  text-transform: uppercase;
}
:deep(.vaulter-diff-attr-badge) {
  display: inline-block;
  font-size: 11px;
  padding: 1px 6px;
  margin-right: 4px;
  border-radius: 4px;
  border: 1px solid currentColor;
  opacity: 0.85;
}
:deep(.vaulter-diff-rewrite-box) {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin: 4px 0 8px;
}
:deep(.vaulter-diff-action-btn),
:deep(.vaulter-diff-expand-run) {
  font: inherit;
  font-size: 12px;
  padding: 3px 8px;
  border-radius: 6px;
  border: 1px solid var(--color-border, #d4d4d8);
  background: var(--color-bg-subtle, #f4f4f5);
  color: inherit;
  cursor: pointer;
}
:deep(.vaulter-diff-prev-block),
:deep(.vaulter-diff-exact-inline) {
  width: 100%;
  display: block;
  padding: 8px 10px;
  border-radius: 6px;
  background: color-mix(in srgb, #d03050 8%, transparent);
  white-space: pre-wrap;
}
:deep(.vaulter-diff-collapsed-node) {
  display: none;
}
@media (prefers-reduced-motion: reduce) {
  :deep(*) {
    scroll-behavior: auto !important;
    transition: none !important;
  }
}
</style>
