import { describe, expect, it } from 'vitest'
import {
  aiScopeAllows,
  guardSelectionSteps,
  isValidSelectionRange,
  shiftSelectionRange,
} from '../src/review/selectionGuard'

describe('selectionGuard', () => {
  it('allows a replacement strictly inside the selection and shifts end boundary', () => {
    const result = guardSelectionSteps(
      { from: 10, to: 20 },
      [{ kind: 'replace', from: 12, to: 16, insertedLength: 6 }],
    )

    expect(result.allowed).toBe(true)
    expect(result.finalRange).toEqual({ from: 10, to: 22 })
    expect(result.affectedRanges).toEqual([{ from: 12, to: 16 }])
  })

  it('tracks shifted boundaries across sequential steps including attr and mark', () => {
    const result = guardSelectionSteps(
      { from: 5, to: 15 },
      [
        { kind: 'insert', from: 6, to: 6, insertedLength: 4 },
        { kind: 'attr', from: 5, to: 19 },
        { kind: 'mark', from: 10, to: 19 },
        { kind: 'delete', from: 15, to: 19 },
      ],
    )

    expect(result.allowed).toBe(true)
    expect(result.finalRange).toEqual({ from: 5, to: 15 })
    expect(result.affectedRanges).toHaveLength(4)
  })

  it('rejects when a second step exceeds the shifted selection range', () => {
    const result = guardSelectionSteps(
      { from: 10, to: 20 },
      [
        { kind: 'delete', from: 12, to: 17 },
        { kind: 'replace', from: 14, to: 18, insertedLength: 2 },
      ],
    )

    expect(result.allowed).toBe(false)
    expect(result.rejectedAtIndex).toBe(1)
    expect(result.reason).toBe('out_of_scope')
    expect(result.finalRange).toEqual({ from: 10, to: 15 })
  })

  it('stops the entire operation on an unknown step kind', () => {
    const result = guardSelectionSteps(
      { from: 0, to: 10 },
      [{ kind: 'node_move', from: 0, to: 5 }],
    )

    expect(result.allowed).toBe(false)
    expect(result.rejectedAtIndex).toBe(0)
    expect(result.reason).toBe('unknown_step')
    expect(aiScopeAllows({ from: 0, to: 10 }, [{ kind: 'node_move', from: 0, to: 5 }])).toBe(false)
  })

  it('rejects invalid initial or step ranges', () => {
    expect(isValidSelectionRange({ from: -1, to: 5 })).toBe(false)
    expect(isValidSelectionRange({ from: 8, to: 4 })).toBe(false)

    const result = guardSelectionSteps(
      { from: 8, to: 4 },
      [{ kind: 'replace', from: 4, to: 5, insertedLength: 1 }],
    )
    expect(result.allowed).toBe(false)
    expect(result.reason).toBe('invalid_range')
  })

  it('shifts range directly without mutating input', () => {
    const initial = { from: 2, to: 10 }
    const shifted = shiftSelectionRange(initial, { kind: 'replace', from: 2, to: 6, insertedLength: 1 })
    expect(shifted).toEqual({ from: 2, to: 7 })
    expect(initial).toEqual({ from: 2, to: 10 })
  })
})
