import type { Node as ProseMirrorNode } from '@tiptap/pm/model'
import { computeStructuralDiff, type BlockAlignment, type StructuralDiffResult } from './structuralDiff'

export interface HistoryEditRangeLike {
  unit: 'text' | 'node'
  path: number[]
  offset: number
  insert: number
  remove: number
  format: number
  block_id?: string
}

export interface HistoryEditItemLike {
  actor: string
  at: string
  revision_id?: string
  ranges: HistoryEditRangeLike[]
  truncated: boolean
  ai_assisted?: boolean
}

export interface HistoryEditEvidenceLike {
  items: HistoryEditItemLike[]
  truncated: boolean
  epochChanged?: boolean
  missingRevisions?: boolean
}

export type SemanticChangeKind =
  | 'local_edit'
  | 'rewrite'
  | 'insert'
  | 'delete'
  | 'move'
  | 'format_only'
  | 'structure'
  | 'table_change'

export interface SemanticInlineToken {
  kind: 'equal' | 'insert' | 'delete'
  text: string
  critical?: 'number' | 'date' | 'negation' | 'unit' | 'amount'
}

export interface SemanticCriticalChange {
  category: 'number' | 'date' | 'negation' | 'unit' | 'amount'
  before: string
  after: string
}

export interface ProvenAttribution {
  actor: string
  aiAssisted: boolean
  basis: 'block_id' | 'section' | 'group'
  firstAt: string
  lastAt: string
}

export interface SemanticChangeItem {
  key: string
  kind: SemanticChangeKind
  nodeType: string
  blockId: string | null
  sectionPath: string[]
  alignIndex: number
  posA: number | null
  posB: number | null
  toPosB: number | null
  beforeText: string
  afterText: string
  neighborBefore: string
  neighborAfter: string
  tokens: SemanticInlineToken[]
  exactTokens: SemanticInlineToken[]
  collapsedAsRewrite: boolean
  criticalChanges: SemanticCriticalChange[]
  formatSummary: string[]
  movedFrom?: number
  movedTo?: number
  attributions: ProvenAttribution[]
  attributionCompleteness: 'complete' | 'partial' | 'unavailable'
  attributionBasis: 'block_id' | 'section' | 'group' | 'none'
  aiAssisted: boolean
}

export interface UnchangedBlockRun {
  id: string
  startAlignIndex: number
  endAlignIndex: number
  count: number
  fromPosB: number
  toPosB: number
}

export interface SemanticHistoryResult {
  diff: StructuralDiffResult
  items: SemanticChangeItem[]
  formatItems: SemanticChangeItem[]
  allItems: SemanticChangeItem[]
  unchangedRuns: UnchangedBlockRun[]
  attributionSummary: {
    completeness: 'complete' | 'partial' | 'unavailable'
    actors: string[]
    truncated: boolean
    reason: string | null
  }
  hasChanges: boolean
}

export interface SemanticHistoryOptions {
  editEvidence?: HistoryEditEvidenceLike | null
  unchangedCollapseThreshold?: number
  rewriteWordThreshold?: number
  rewriteMinWords?: number
}

export interface HistoryTargetInput {
  blockId?: string | null
  changeKey?: string | null
  fallbackQuote?: string | null
}

export interface HistoryTargetMatch {
  found: boolean
  changeKey: string | null
  blockId: string | null
  reason?: string
}

const DATE_RE = /^\d{1,2}[./]\d{1,2}[./]\d{2,4}$|^\d{4}-\d{2}-\d{2}$/
const AMOUNT_OR_NUMBER_RE = /^\d+(?:[.,\u00A0 ]\d+)*(?:[₽$€%]|%)?$/
const UNIT_RE = /^(?:дн(?:я|ей|ь)|рабоч(?:их|ий|его)?|час(?:а|ов)?|мес(?:\.|яц(?:а|ев)?)?|год(?:а|ов)?|лет|руб(?:\.|лей|ля)?|usd|eur|rub|шт\.?|кг|м²?|км|%|₽|\$|€)$/i
const NEGATION_RE = /^(?:не|нет|без|ни|никогда|нельзя|запрещ(?:ено|ается)|not|no|never|without)$/i

// Group numbers with decimal commas/dots, dates, compound words, and whitespace while keeping emojis/graphemes whole.
const TOKEN_PATTERN = /\d{4}-\d{2}-\d{2}|\d{1,2}[./]\d{1,2}[./]\d{2,4}|\d+(?:[.,]\d+)+|\d+[₽$€%]?|[\p{L}\p{N}_'-]+|\s+|[^\s]/gu

function tokenizeSemantic(text: string): string[] {
  if (text === '') return []
  const raw = text.match(TOKEN_PATTERN) ?? []
  // Re-attach any dangling UTF-16 surrogate pair safety via Intl.Segmenter when splitting non-word runs.
  if (typeof Intl !== 'undefined' && 'Segmenter' in Intl) {
    const out: string[] = []
    const seg = new Intl.Segmenter(undefined, { granularity: 'grapheme' })
    for (const tok of raw) {
      if (tok.length > 1 && /[\uD800-\uDBFF]/u.test(tok) && !/[\p{L}\p{N}\d]/u.test(tok)) {
        for (const part of seg.segment(tok)) out.push(part.segment)
      } else {
        out.push(tok)
      }
    }
    return out
  }
  return raw
}

function classifyToken(tok: string): SemanticInlineToken['critical'] | undefined {
  const t = tok.trim()
  if (!t) return undefined
  if (DATE_RE.test(t)) return 'date'
  if (NEGATION_RE.test(t)) return 'negation'
  if (AMOUNT_OR_NUMBER_RE.test(t)) return /[.,₽$€%]/.test(t) ? 'amount' : 'number'
  if (UNIT_RE.test(t)) return 'unit'
  return undefined
}

function computeTokenDiff(before: string, after: string): SemanticInlineToken[] {
  if (before === after) return before ? [{ kind: 'equal', text: before }] : []
  const a = tokenizeSemantic(before)
  const b = tokenizeSemantic(after)
  // Fast trim for common prefix/suffix keeps large paragraphs snappy (O(n) common case).
  let start = 0
  while (start < a.length && start < b.length && a[start] === b[start]) start++
  let endA = a.length
  let endB = b.length
  while (endA > start && endB > start && a[endA - 1] === b[endB - 1]) {
    endA--
    endB--
  }
  const midA = a.slice(start, endA)
  const midB = b.slice(start, endB)
  const tokens: SemanticInlineToken[] = []
  const push = (kind: SemanticInlineToken['kind'], text: string) => {
    if (!text) return
    const crit = kind === 'equal' ? undefined : classifyToken(text)
    const prev = tokens[tokens.length - 1]
    if (prev && prev.kind === kind && prev.critical === crit) {
      prev.text += text
    } else {
      tokens.push(crit ? { kind, text, critical: crit } : { kind, text })
    }
  }
  for (let i = 0; i < start; i++) push('equal', a[i])

  const n = midA.length
  const m = midB.length
  if (n > 0 && m > 0 && n * m <= 40_000) {
    const w = m + 1
    const dp = new Int32Array((n + 1) * w)
    for (let i = n - 1; i >= 0; i--) {
      for (let j = m - 1; j >= 0; j--) {
        dp[i * w + j] = midA[i] === midB[j]
          ? 1 + dp[(i + 1) * w + j + 1]
          : Math.max(dp[(i + 1) * w + j], dp[i * w + j + 1])
      }
    }
    let i = 0
    let j = 0
    while (i < n && j < m) {
      if (midA[i] === midB[j]) {
        push('equal', midA[i])
        i++
        j++
      } else if (dp[(i + 1) * w + j] >= dp[i * w + j + 1]) {
        push('delete', midA[i])
        i++
      } else {
        push('insert', midB[j])
        j++
      }
    }
    while (i < n) push('delete', midA[i++])
    while (j < m) push('insert', midB[j++])
  } else {
    for (const tok of midA) push('delete', tok)
    for (const tok of midB) push('insert', tok)
  }

  for (let i = endA; i < a.length; i++) push('equal', a[i])
  return tokens
}

function wordList(text: string): string[] {
  return text.toLowerCase().match(/[\p{L}\p{N}]+/gu) ?? []
}

function longestCommonWordPhrase(a: string[], b: string[]): number {
  if (!a.length || !b.length || a.length * b.length > 25_000) return 0
  let best = 0
  const prev = new Int32Array(b.length + 1)
  for (let i = 1; i <= a.length; i++) {
    let diag = 0
    for (let j = 1; j <= b.length; j++) {
      const tmp = prev[j]
      if (a[i - 1] === b[j - 1]) {
        prev[j] = diag + 1
        if (prev[j] > best) best = prev[j]
      } else {
        prev[j] = 0
      }
      diag = tmp
    }
  }
  return best
}

function detectCriticalChanges(tokens: SemanticInlineToken[]): SemanticCriticalChange[] {
  const out: SemanticCriticalChange[] = []
  for (let i = 0; i < tokens.length; i++) {
    const cur = tokens[i]
    if (cur.kind === 'equal') continue
    const next = tokens[i + 1]
    if (cur.kind === 'delete' && next?.kind === 'insert') {
      const cat = cur.critical ?? next.critical
      if (cat) {
        out.push({ category: cat, before: cur.text.trim(), after: next.text.trim() })
      }
      i++
      continue
    }
    if (cur.critical) {
      out.push({
        category: cur.critical,
        before: cur.kind === 'delete' ? cur.text.trim() : '',
        after: cur.kind === 'insert' ? cur.text.trim() : '',
      })
    }
  }
  return out
}

function stableHash(input: string): string {
  let h1 = 0x811c9dc5
  let h2 = 0x01000193
  for (let i = 0; i < input.length; i++) {
    const c = input.charCodeAt(i)
    h1 = Math.imul(h1 ^ c, 0x01000193)
    h2 = Math.imul(h2 ^ (c + i), 0x811c9dc5)
  }
  return ((h1 >>> 0).toString(16).padStart(8, '0') + (h2 >>> 0).toString(16).padStart(8, '0'))
}

function neighborExcerpt(alignment: BlockAlignment | undefined): string {
  if (!alignment) return ''
  const raw = (alignment.toNode ?? alignment.fromNode)?.textContent.trim() ?? ''
  return raw.length > 90 ? `${raw.slice(0, 90)}…` : raw
}

function formatMarkLabel(mark: { type: string; attrs: Record<string, unknown> }): string {
  if (mark.type === 'link') {
    const href = typeof mark.attrs?.href === 'string' ? mark.attrs.href : ''
    return href ? `Ссылка → ${href}` : 'Ссылка'
  }
  if (mark.type === 'bold') return 'Жирный'
  if (mark.type === 'italic') return 'Курсив'
  if (mark.type === 'strike') return 'Зачёркнутый'
  if (mark.type === 'code') return 'Код'
  if (mark.type === 'underline') return 'Подчёркнутый'
  return mark.type
}

function buildAttributionIndex(evidence: HistoryEditEvidenceLike | null | undefined) {
  const byBlockId = new Map<string, Map<string, ProvenAttribution>>()
  const allActors = new Set<string>()
  let hasAnyTruncated = false
  if (!evidence) {
    return { byBlockId, allActors, truncated: false, epochChanged: false, missingRevisions: false, available: false }
  }
  hasAnyTruncated = evidence.truncated || evidence.items.some((item) => item.truncated)
  for (const item of evidence.items) {
    allActors.add(item.actor)
    for (const range of item.ranges) {
      if (!range.block_id) continue
      let actorMap = byBlockId.get(range.block_id)
      if (!actorMap) {
        actorMap = new Map()
        byBlockId.set(range.block_id, actorMap)
      }
      const existing = actorMap.get(item.actor)
      if (!existing) {
        actorMap.set(item.actor, {
          actor: item.actor,
          aiAssisted: Boolean(item.ai_assisted),
          basis: 'block_id',
          firstAt: item.at,
          lastAt: item.at,
        })
      } else {
        existing.aiAssisted = existing.aiAssisted || Boolean(item.ai_assisted)
        if (item.at < existing.firstAt) existing.firstAt = item.at
        if (item.at > existing.lastAt) existing.lastAt = item.at
      }
    }
  }
  return {
    byBlockId,
    allActors,
    truncated: hasAnyTruncated,
    epochChanged: Boolean(evidence.epochChanged),
    missingRevisions: Boolean(evidence.missingRevisions),
    available: evidence.items.length > 0 && !evidence.epochChanged,
  }
}

function resolveItemAttribution(
  blockId: string | null,
  attrIndex: ReturnType<typeof buildAttributionIndex>,
): Pick<SemanticChangeItem, 'attributions' | 'attributionCompleteness' | 'attributionBasis' | 'aiAssisted'> {
  if (!attrIndex.available || attrIndex.epochChanged) {
    return { attributions: [], attributionCompleteness: 'unavailable', attributionBasis: 'none', aiAssisted: false }
  }
  if (blockId) {
    const matched = attrIndex.byBlockId.get(blockId)
    if (matched && matched.size > 0) {
      const list = [...matched.values()].sort((a, b) => a.firstAt.localeCompare(b.firstAt))
      return {
        attributions: list,
        attributionCompleteness: attrIndex.truncated || attrIndex.missingRevisions ? 'partial' : 'complete',
        attributionBasis: 'block_id',
        aiAssisted: list.some((a) => a.aiAssisted),
      }
    }
  }
  return {
    attributions: [],
    attributionCompleteness: 'unavailable',
    attributionBasis: 'none',
    aiAssisted: false,
  }
}

/**
 * Single unified semantic comparison model shared by summary cards and sheet highlights.
 * Never infers authorship from presence, snapshot creator, or timestamp proximity.
 */
export function buildSemanticHistoryDiff(
  fromDoc: ProseMirrorNode,
  toDoc: ProseMirrorNode,
  options: SemanticHistoryOptions = {},
): SemanticHistoryResult {
  const diff = computeStructuralDiff(fromDoc, toDoc)
  const attrIndex = buildAttributionIndex(options.editEvidence)
  const collapseThreshold = options.unchangedCollapseThreshold ?? 4
  const rewriteWordThreshold = options.rewriteWordThreshold ?? 0.6
  const rewriteMinWords = options.rewriteMinWords ?? 8

  const items: SemanticChangeItem[] = []
  const formatItems: SemanticChangeItem[] = []
  const unchangedRuns: UnchangedBlockRun[] = []
  const headingStack: Array<{ level: number; text: string }> = []
  let runStart: number | null = null
  let runCount = 0
  let runFromB = 0
  let runToB = 0

  const flushRun = (endIdx: number) => {
    if (runStart !== null && runCount >= collapseThreshold) {
      unchangedRuns.push({
        id: `unchanged-${runStart}-${endIdx}`,
        startAlignIndex: runStart,
        endAlignIndex: endIdx,
        count: runCount,
        fromPosB: runFromB,
        toPosB: runToB,
      })
    }
    runStart = null
    runCount = 0
  }

  for (let idx = 0; idx < diff.alignments.length; idx++) {
    const align = diff.alignments[idx]
    const node = align.toNode ?? align.fromNode
    if (!node) continue

    const isHeading = node.type.name === 'heading'
    const headingLevel = isHeading ? Number(node.attrs?.level ?? 1) : 0
    if (isHeading) {
      const hText = node.textContent.trim()
      while (headingStack.length > 0 && headingStack[headingStack.length - 1].level >= headingLevel) {
        headingStack.pop()
      }
      if (hText) headingStack.push({ level: headingLevel, text: hText })
    }
    const sectionPath = isHeading
      ? headingStack.slice(0, -1).map((h) => h.text)
      : headingStack.map((h) => h.text)

    const blockAttrChanges = diff.attrChanges.filter((a) =>
      align.fromPosB !== null && align.toPosB !== null && a.fromB >= align.fromPosB && a.fromB < align.toPosB,
    )
    const blockSpans = diff.inlineSpans.filter((s) =>
      align.kind === 'deleted'
        ? align.fromPosA !== null && align.toPosA !== null && s.fromA >= align.fromPosA && s.toA <= align.toPosA
        : align.fromPosB !== null && align.toPosB !== null && s.fromB >= align.fromPosB && s.fromB < align.toPosB,
    )
    const changed = align.kind !== 'matched' || align.moved || blockAttrChanges.length > 0 || blockSpans.length > 0
      || (align.fromNode && align.toNode ? !align.fromNode.eq(align.toNode) : true)

    if (!changed) {
      if (runStart === null) {
        runStart = idx
        runFromB = align.fromPosB ?? 0
      }
      runCount++
      runToB = align.toPosB ?? runFromB
      continue
    }
    flushRun(idx - 1)

    const beforeText = align.fromNode?.textContent ?? ''
    const afterText = align.toNode?.textContent ?? ''
    const neighborBefore = neighborExcerpt(diff.alignments[idx - 1])
    const neighborAfter = neighborExcerpt(diff.alignments[idx + 1])
    const exactTokens = computeTokenDiff(beforeText, afterText)
    const criticalChanges = detectCriticalChanges(exactTokens)
    const markChanges = blockSpans.filter((s) => s.kind === 'mark_change')
    const hasTextDelta = beforeText !== afterText
    const isTable = node.type.name === 'table'
    const onlyFormatting = align.kind === 'matched' && !align.moved && !hasTextDelta
      && (markChanges.length > 0 || blockAttrChanges.some((a) => a.attr !== 'position'))

    let kind: SemanticChangeKind
    let collapsedAsRewrite = false
    if (align.kind === 'inserted') {
      kind = 'insert'
    } else if (align.kind === 'deleted') {
      kind = 'delete'
    } else if (align.moved && !hasTextDelta && markChanges.length === 0) {
      kind = 'move'
    } else if (isTable) {
      kind = 'table_change'
    } else if (onlyFormatting) {
      kind = 'format_only'
    } else if (align.fromNode?.type.name !== align.toNode?.type.name) {
      kind = 'structure'
    } else if (hasTextDelta) {
      const wordsA = wordList(beforeText)
      const wordsB = wordList(afterText)
      const maxWords = Math.max(wordsA.length, wordsB.length)
      const changedWordCount = exactTokens
        .filter((t) => t.kind !== 'equal')
        .reduce((sum, t) => sum + wordList(t.text).length, 0)
      const lcp = longestCommonWordPhrase(wordsA, wordsB)
      const changeRatio = maxWords > 0 ? Math.min(1, changedWordCount / (wordsA.length + wordsB.length || 1)) : 0
      const hasCriticalAnchor = criticalChanges.length > 0 && maxWords <= 14 && lcp >= 2
      if (maxWords > rewriteMinWords && changeRatio >= rewriteWordThreshold && lcp < 4 && !hasCriticalAnchor) {
        kind = 'rewrite'
        collapsedAsRewrite = true
      } else {
        kind = 'local_edit'
      }
    } else {
      kind = 'structure'
    }

    const formatSummary: string[] = []
    for (const mc of markChanges) {
      const labels = [
        ...mc.marksBefore.map(formatMarkLabel),
        ...mc.marksAfter.map(formatMarkLabel),
      ]
      for (const lbl of labels) {
        const entry = mc.text ? `${lbl}: «${mc.text.slice(0, 40)}»` : lbl
        if (!formatSummary.includes(entry)) formatSummary.push(entry)
      }
    }
    for (const ac of blockAttrChanges) {
      if (ac.attr === 'position') continue
      formatSummary.push(`${ac.nodeType}.${ac.attr}: ${String(ac.oldValue ?? '—')} → ${String(ac.newValue ?? '—')}`)
    }

    const keySeed = `${align.blockId ?? ''}|${node.type.name}|${kind}|${align.fromPosA ?? ''}:${align.fromPosB ?? ''}|${stableHash(beforeText)}:${stableHash(afterText)}`
    const key = `chg-${stableHash(keySeed)}`
    const attribution = resolveItemAttribution(align.blockId, attrIndex)

    const item: SemanticChangeItem = {
      key,
      kind,
      nodeType: node.type.name,
      blockId: align.blockId,
      sectionPath,
      alignIndex: idx,
      posA: align.fromPosA,
      posB: align.fromPosB,
      toPosB: align.toPosB,
      beforeText,
      afterText,
      neighborBefore,
      neighborAfter,
      tokens: collapsedAsRewrite ? [{ kind: 'insert', text: afterText }] : exactTokens,
      exactTokens,
      collapsedAsRewrite,
      criticalChanges,
      formatSummary,
      movedFrom: align.move?.from,
      movedTo: align.move?.to,
      ...attribution,
    }

    if (kind === 'format_only') {
      formatItems.push(item)
    } else {
      items.push(item)
    }
  }
  flushRun(diff.alignments.length - 1)

  const completeness: SemanticHistoryResult['attributionSummary']['completeness'] = !attrIndex.available
    ? 'unavailable'
    : (attrIndex.truncated || attrIndex.missingRevisions || items.some((i) => i.attributionBasis === 'none'))
        ? 'partial'
        : 'complete'

  let reason: string | null = null
  if (!attrIndex.available) {
    reason = attrIndex.epochChanged
      ? 'generation_changed'
      : 'not_recorded'
  } else if (attrIndex.truncated) {
    reason = 'truncated'
  } else if (attrIndex.missingRevisions) {
    reason = 'missing_revisions'
  }

  return {
    diff,
    items,
    formatItems,
    allItems: [...items, ...formatItems],
    unchangedRuns,
    attributionSummary: {
      completeness,
      actors: [...attrIndex.allActors],
      truncated: attrIndex.truncated,
      reason,
    },
    hasChanges: items.length > 0 || formatItems.length > 0 || diff.hasChanges,
  }
}

/** Public lookup helper for V-AI -> V-HISTORY «Показать правку» navigation. */
export function resolveHistoryNavigationTarget(
  result: SemanticHistoryResult,
  target: HistoryTargetInput,
): HistoryTargetMatch {
  if (target.changeKey) {
    const byKey = result.allItems.find((item) => item.key === target.changeKey)
    if (byKey) return { found: true, changeKey: byKey.key, blockId: byKey.blockId }
  }
  if (target.blockId) {
    const byBlock = result.allItems.find((item) => item.blockId === target.blockId)
    if (byBlock) return { found: true, changeKey: byBlock.key, blockId: byBlock.blockId }
  }
  if (target.fallbackQuote && target.fallbackQuote.trim().length >= 3) {
    const q = target.fallbackQuote.trim()
    const matches = result.allItems.filter((item) => item.afterText.includes(q) || item.beforeText.includes(q))
    if (matches.length === 1) {
      return { found: true, changeKey: matches[0].key, blockId: matches[0].blockId }
    }
    if (matches.length > 1) {
      return { found: false, changeKey: null, blockId: null, reason: 'ambiguous_quote' }
    }
  }
  return { found: false, changeKey: null, blockId: null, reason: 'not_found' }
}
