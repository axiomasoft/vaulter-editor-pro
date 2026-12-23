import type { Node as ProseMirrorNode } from '@tiptap/pm/model'
import { computeStructuralDiff, type StructuralDiffResult } from './structuralDiff'

export const STORY_KINDS = [
  'body',
  'header',
  'footer',
  'footnote',
  'endnote',
  'tableCell',
] as const

export type StoryKind = (typeof STORY_KINDS)[number]

export type StoryDiffStatus = 'equal' | 'changed' | 'unavailable' | 'partial'

export interface StoryInput {
  kind: StoryKind
  sectionId?: string | null
  storyId?: string | null
  doc?: ProseMirrorNode | null
  unavailable?: boolean
  reason?: string
}

export interface StoryDiffOptions {
  /** Maximum number of top-level blocks compared per story before returning `partial`. */
  maxBlocksPerStory?: number
}

export interface StoryDiffEntry {
  key: string
  kind: StoryKind
  sectionId: string | null
  storyId: string | null
  status: StoryDiffStatus
  diff: StructuralDiffResult | null
  skippedCount: number
  ambiguousCount: number
  reason?: string
}

export interface StoryDiffSummary {
  stories: StoryDiffEntry[]
  hasChanges: boolean
  /** True only when every story was compared completely with zero changes, skips, or ambiguities. */
  isEqual: boolean
  unavailableCount: number
  partialCount: number
  skippedCount: number
  ambiguousCount: number
  status: StoryDiffStatus
}

export function storyKey(input: Pick<StoryInput, 'kind' | 'sectionId' | 'storyId'>): string {
  return `${input.kind}:${input.sectionId ?? ''}:${input.storyId ?? ''}`
}

/** Returns true when `utf16Offset` points at a low surrogate preceded by a high surrogate. */
export function isInsideSurrogatePair(text: string, utf16Offset: number): boolean {
  if (utf16Offset <= 0 || utf16Offset >= text.length) {
    return false
  }
  const prev = text.charCodeAt(utf16Offset - 1)
  const curr = text.charCodeAt(utf16Offset)
  return prev >= 0xD800 && prev <= 0xDBFF && curr >= 0xDC00 && curr <= 0xDFFF
}

/** Validates that `[fromUtf16, toUtf16)` is within `text` and never splits a UTF-16 surrogate pair. */
export function isValidUtf16Range(text: string, fromUtf16: number, toUtf16: number): boolean {
  if (
    !Number.isInteger(fromUtf16)
    || !Number.isInteger(toUtf16)
    || fromUtf16 < 0
    || toUtf16 < fromUtf16
    || toUtf16 > text.length
  ) {
    return false
  }
  return !isInsideSurrogatePair(text, fromUtf16) && !isInsideSurrogatePair(text, toUtf16)
}

function countAmbiguousBlocks(diff: StructuralDiffResult): number {
  const deletedByText = new Map<string, number>()
  const insertedByText = new Map<string, number>()
  let duplicates = 0

  const seenId = new Set<string>()
  for (const alignment of diff.alignments) {
    if (alignment.kind === 'deleted' && alignment.fromNode) {
      const text = alignment.fromNode.textContent.trim()
      if (text.length > 0) {
        deletedByText.set(text, (deletedByText.get(text) ?? 0) + 1)
      }
      if (alignment.blockId) {
        if (seenId.has(alignment.blockId)) duplicates++
        seenId.add(alignment.blockId)
      }
    } else if (alignment.kind === 'inserted' && alignment.toNode) {
      const text = alignment.toNode.textContent.trim()
      if (text.length > 0) {
        insertedByText.set(text, (insertedByText.get(text) ?? 0) + 1)
      }
    }
  }

  let ambiguous = duplicates
  for (const [text, delCount] of deletedByText.entries()) {
    const insCount = insertedByText.get(text) ?? 0
    if (insCount > 0 && (delCount > 1 || insCount > 1)) {
      ambiguous += Math.min(delCount, insCount)
    }
  }

  return ambiguous
}

/**
 * Compares document stories (`body`, `header`, `footer`, `footnote`, `endnote`, `tableCell`)
 * independently. Unavailable stories or stories exceeding `maxBlocksPerStory` are reported
 * with explicit `skippedCount` so callers never show "no differences" when zones were skipped.
 */
export function compareStories(
  fromStories: readonly StoryInput[],
  toStories: readonly StoryInput[],
  options: StoryDiffOptions = {},
): StoryDiffSummary {
  const maxBlocks = options.maxBlocksPerStory
  const fromMap = new Map<string, StoryInput>()
  const toMap = new Map<string, StoryInput>()
  const order: string[] = []

  for (const story of fromStories) {
    const key = storyKey(story)
    if (!fromMap.has(key)) order.push(key)
    fromMap.set(key, story)
  }
  for (const story of toStories) {
    const key = storyKey(story)
    if (!fromMap.has(key) && !toMap.has(key)) order.push(key)
    toMap.set(key, story)
  }

  const stories: StoryDiffEntry[] = []
  let unavailableCount = 0
  let partialCount = 0
  let skippedCount = 0
  let ambiguousCount = 0
  let hasChanges = false

  for (const key of order) {
    const from = fromMap.get(key)
    const to = toMap.get(key)
    const ref = to ?? from!
    const sectionId = ref.sectionId ?? null
    const storyId = ref.storyId ?? null

    if (from?.unavailable || to?.unavailable || !from?.doc || !to?.doc) {
      unavailableCount++
      skippedCount++
      stories.push({
        key,
        kind: ref.kind,
        sectionId,
        storyId,
        status: 'unavailable',
        diff: null,
        skippedCount: 1,
        ambiguousCount: 0,
        reason: from?.reason ?? to?.reason ?? 'story_unavailable',
      })
      continue
    }

    const totalBlocks = Math.max(from.doc.childCount, to.doc.childCount)
    if (typeof maxBlocks === 'number' && maxBlocks >= 0 && totalBlocks > maxBlocks) {
      const skipped = totalBlocks - maxBlocks
      partialCount++
      skippedCount += skipped
      stories.push({
        key,
        kind: ref.kind,
        sectionId,
        storyId,
        status: 'partial',
        diff: null,
        skippedCount: skipped,
        ambiguousCount: 0,
        reason: 'max_blocks_exceeded',
      })
      continue
    }

    const diff = computeStructuralDiff(from.doc, to.doc)
    const ambiguous = countAmbiguousBlocks(diff)
    ambiguousCount += ambiguous
    if (diff.hasChanges) {
      hasChanges = true
    }

    stories.push({
      key,
      kind: ref.kind,
      sectionId,
      storyId,
      status: diff.hasChanges ? 'changed' : (ambiguous > 0 ? 'partial' : 'equal'),
      diff,
      skippedCount: 0,
      ambiguousCount: ambiguous,
    })
  }

  const isEqual = !hasChanges && unavailableCount === 0 && partialCount === 0 && skippedCount === 0 && ambiguousCount === 0
  let status: StoryDiffStatus = 'equal'
  if (unavailableCount > 0 && stories.every((s) => s.status === 'unavailable')) {
    status = 'unavailable'
  } else if (partialCount > 0 || unavailableCount > 0) {
    status = 'partial'
  } else if (hasChanges) {
    status = 'changed'
  }

  return {
    stories,
    hasChanges,
    isEqual,
    unavailableCount,
    partialCount,
    skippedCount,
    ambiguousCount,
    status,
  }
}
