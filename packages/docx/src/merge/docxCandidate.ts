export type DocxCoverage = 'complete' | 'partial' | 'blocked'

export interface DocxMergeMeta {
  origin: string | null
  coverage: DocxCoverage
  projection: string
  signed?: boolean
}

export interface DocxLossEntry {
  code: string
  location: string
  severity: 'info' | 'warning' | 'blocking'
  action: 'degraded' | 'blocked' | 'dropped'
}

export interface DocxCandidateDecision {
  decision: 'merge' | 'copy' | 'conflict' | 'blocked'
  reason?: string
  artifact?: 'rebuild_copy'
  losses: DocxLossEntry[]
}

/**
 * Validates DOCX origin, coverage, projection, and signature guards before attempting a three-way merge.
 * Never modifies the original archive.
 */
export function evaluateDocxCandidate(
  base: DocxMergeMeta,
  local: DocxMergeMeta,
  remote: DocxMergeMeta,
): DocxCandidateDecision {
  if (local.origin === null || remote.origin === null || local.origin !== base.origin || remote.origin !== base.origin) {
    return { decision: 'copy', reason: 'unmapped_origin', losses: [] }
  }
  if (local.coverage === 'blocked' || remote.coverage === 'blocked') {
    return {
      decision: 'blocked',
      reason: 'unsafe_import',
      losses: [{ code: 'DOCX_BLOCKED', location: 'document', severity: 'blocking', action: 'blocked' }],
    }
  }
  if (local.coverage === 'partial' || remote.coverage === 'partial') {
    return {
      decision: 'copy',
      reason: 'partial_import',
      losses: [{ code: 'DOCX_PARTIAL', location: 'document', severity: 'warning', action: 'degraded' }],
    }
  }
  if (local.projection !== base.projection || remote.projection !== base.projection) {
    return { decision: 'conflict', reason: 'projection_mismatch', losses: [] }
  }
  if (local.signed === true || remote.signed === true) {
    return { decision: 'copy', reason: 'signed_package', losses: [] }
  }
  return { decision: 'merge', artifact: 'rebuild_copy', losses: [] }
}
