/**
 * Patch plan builder and applier for lossless DOCX saving (DO04).
 *
 * Compares revisionId, part digest, blockId uniqueness, semanticDigest,
 * allowed marks, dependent relIds, and regionType. If any invariant fails
 * (or signed/active content/policy change is detected), returns an explicit
 * fallback-to-copy decision instead of mutating the original archive.
 */

import {
  computeSha256Hex,
  decodeXmlPartUtf8Strict,
  validateSourceMapRanges,
  type DocxSourceMap,
  type SourceMapFragment,
  type SourceMapPart,
} from './sourceMap'

export type PatchFallbackReason =
  | 'revision_mismatch'
  | 'part_digest_mismatch'
  | 'part_missing'
  | 'duplicate_block_id'
  | 'rel_changed'
  | 'missing_media_asset'
  | 'mark_set_changed'
  | 'region_type_changed'
  | 'signed_original'
  | 'active_content'
  | 'policy_changed'
  | 'range_invalid'

export interface PatchBlockInput {
  blockId: string
  ordinal: number
  text: string
  semanticDigest: string
  relIds?: string[]
  markKey?: string
  regionType?: string
  /** XML snippet to emit when this block is modified (simple paragraph in v1). */
  generatedXml?: string
}

export interface PatchPlanRequest {
  sourceMap: DocxSourceMap
  revisionId: string
  partName: string
  originalPartBytes: Uint8Array
  blocks: PatchBlockInput[]
  availableMediaRelIds?: Set<string>
  signedOriginal?: boolean
  hasActiveContent?: boolean
  policyChanged?: boolean
}

export interface PatchSegment {
  kind: 'original' | 'generated'
  blockId: string
  xml: string
}

export interface PatchPlanResult {
  mode: 'noop' | 'patch' | 'copy_fallback'
  reason?: PatchFallbackReason
  message?: string
  segments?: PatchSegment[]
  outputBytes?: Uint8Array
}

function sortedUnique(items: string[] | undefined): string[] {
  return Array.from(new Set(items ?? [])).sort()
}

function arraysEqual(a: string[], b: string[]): boolean {
  if (a.length !== b.length) {
    return false
  }
  for (let i = 0; i < a.length; i++) {
    if (a[i] !== b[i]) {
      return false
    }
  }
  return true
}

function escapeXmlText(text: string): string {
  return text
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
}

function findPart(sourceMap: DocxSourceMap, partName: string): SourceMapPart | undefined {
  return sourceMap.parts.find((p) => p.name === partName)
}

export function buildAndApplyPatchPlan(request: PatchPlanRequest): PatchPlanResult {
  const { sourceMap, revisionId, partName, originalPartBytes, blocks } = request

  if (request.signedOriginal) {
    return {
      mode: 'copy_fallback',
      reason: 'signed_original',
      message: 'Signed original cannot be patched in place; export an explicit copy.',
    }
  }
  if (request.hasActiveContent) {
    return {
      mode: 'copy_fallback',
      reason: 'active_content',
      message: 'Active content detected; export an explicit copy.',
    }
  }
  if (request.policyChanged) {
    return {
      mode: 'copy_fallback',
      reason: 'policy_changed',
      message: 'Export policy changed; export an explicit copy.',
    }
  }
  if (sourceMap.revisionId !== revisionId) {
    return {
      mode: 'copy_fallback',
      reason: 'revision_mismatch',
      message: `Expected revision "${sourceMap.revisionId}", got "${revisionId}".`,
    }
  }

  const part = findPart(sourceMap, partName)
  if (!part) {
    return {
      mode: 'copy_fallback',
      reason: 'part_missing',
      message: `Part "${partName}" is missing from source map.`,
    }
  }

  const currentDigest = computeSha256Hex(originalPartBytes)
  if (currentDigest !== part.digest) {
    return {
      mode: 'copy_fallback',
      reason: 'part_digest_mismatch',
      message: `Part "${partName}" digest mismatch (expected ${part.digest}, got ${currentDigest}).`,
    }
  }

  let originalXml: string
  try {
    originalXml = decodeXmlPartUtf8Strict(originalPartBytes)
    validateSourceMapRanges(originalXml, part.fragments)
  } catch (err) {
    return {
      mode: 'copy_fallback',
      reason: 'range_invalid',
      message: err instanceof Error ? err.message : 'Invalid source map UTF-16 ranges.',
    }
  }

  // Check uniqueness of requested block IDs
  const seenBlockIds = new Set<string>()
  for (const block of blocks) {
    if (seenBlockIds.has(block.blockId)) {
      return {
        mode: 'copy_fallback',
        reason: 'duplicate_block_id',
        message: `Duplicate blockId "${block.blockId}" in patch request.`,
      }
    }
    seenBlockIds.add(block.blockId)
  }

  // Map original fragments by blockId
  const origById = new Map<string, SourceMapFragment>()
  for (const frag of part.fragments) {
    origById.set(frag.blockId, frag)
  }

  // Verify order and compatibility
  if (blocks.length !== part.fragments.length) {
    return {
      mode: 'copy_fallback',
      reason: 'region_type_changed',
      message: `Block count changed (${part.fragments.length} -> ${blocks.length}); export an explicit copy.`,
    }
  }

  const segments: PatchSegment[] = []
  let anyChanged = false
  let outputXml = ''
  let cursor = 0

  for (let i = 0; i < part.fragments.length; i++) {
    const orig = part.fragments[i]
    const req = blocks[i]
    if (!req || req.blockId !== orig.blockId) {
      return {
        mode: 'copy_fallback',
        reason: 'region_type_changed',
        message: `Block order or ID changed at index ${i} (${orig.blockId} vs ${req?.blockId}).`,
      }
    }

    const origRels = sortedUnique(orig.relIds)
    const reqRels = sortedUnique(req.relIds)

    if (!arraysEqual(origRels, reqRels)) {
      return {
        mode: 'copy_fallback',
        reason: 'rel_changed',
        message: `Relationship set changed for block "${orig.blockId}".`,
      }
    }

    if (request.availableMediaRelIds) {
      for (const relId of origRels) {
        if (!request.availableMediaRelIds.has(relId)) {
          return {
            mode: 'copy_fallback',
            reason: 'missing_media_asset',
            message: `Required media relationship "${relId}" is missing for block "${orig.blockId}".`,
          }
        }
      }
    }

    if (orig.regionType !== undefined && req.regionType !== orig.regionType) {
      return {
        mode: 'copy_fallback',
        reason: 'region_type_changed',
        message: `Region type changed for block "${orig.blockId}".`,
      }
    }

    if (orig.markKey !== undefined && req.markKey !== orig.markKey) {
      return {
        mode: 'copy_fallback',
        reason: 'mark_set_changed',
        message: `Mark set changed for block "${orig.blockId}".`,
      }
    }

    outputXml += originalXml.slice(cursor, orig.rangeUtf16.start)
    cursor = orig.rangeUtf16.end

    if (req.semanticDigest === orig.semanticDigest) {
      const slice = originalXml.slice(orig.rangeUtf16.start, orig.rangeUtf16.end)
      segments.push({ kind: 'original', blockId: orig.blockId, xml: slice })
      outputXml += slice
    } else {
      anyChanged = true
      const generated = req.generatedXml ?? `<w:p><w:r><w:t>${escapeXmlText(req.text)}</w:t></w:r></w:p>`
      segments.push({ kind: 'generated', blockId: orig.blockId, xml: generated })
      outputXml += generated
    }
  }

  outputXml += originalXml.slice(cursor)

  if (!anyChanged) {
    return {
      mode: 'noop',
      segments,
      outputBytes: originalPartBytes,
    }
  }

  return {
    mode: 'patch',
    segments,
    outputBytes: new TextEncoder().encode(outputXml),
  }
}
