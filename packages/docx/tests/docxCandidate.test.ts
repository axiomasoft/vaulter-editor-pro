import { describe, expect, it } from 'vitest'
import { evaluateDocxCandidate } from '../src/merge/docxCandidate'

const base = { origin: 'm1', coverage: 'complete' as const, projection: 'original' }

describe('evaluateDocxCandidate', () => {
  it('allows merge with rebuild_copy for matching complete original DOCX', () => {
    expect(evaluateDocxCandidate(base, base, base)).toEqual({
      decision: 'merge',
      artifact: 'rebuild_copy',
      losses: [],
    })
  })

  it('routes unmapped origin to copy', () => {
    expect(evaluateDocxCandidate(base, { ...base, origin: null }, base)).toEqual({
      decision: 'copy',
      reason: 'unmapped_origin',
      losses: [],
    })
  })

  it('routes partial import to copy with DOCX_PARTIAL warning', () => {
    expect(evaluateDocxCandidate(base, { ...base, coverage: 'partial' }, base)).toEqual({
      decision: 'copy',
      reason: 'partial_import',
      losses: [{ code: 'DOCX_PARTIAL', location: 'document', severity: 'warning', action: 'degraded' }],
    })
  })

  it('blocks unsafe import with DOCX_BLOCKED', () => {
    expect(evaluateDocxCandidate(base, { ...base, coverage: 'blocked' }, base)).toEqual({
      decision: 'blocked',
      reason: 'unsafe_import',
      losses: [{ code: 'DOCX_BLOCKED', location: 'document', severity: 'blocking', action: 'blocked' }],
    })
  })

  it('reports projection_mismatch conflict', () => {
    expect(evaluateDocxCandidate(base, { ...base, projection: 'review' }, base)).toEqual({
      decision: 'conflict',
      reason: 'projection_mismatch',
      losses: [],
    })
  })

  it('routes signed package to copy', () => {
    expect(evaluateDocxCandidate(base, { ...base, signed: true }, base)).toEqual({
      decision: 'copy',
      reason: 'signed_package',
      losses: [],
    })
  })
})
