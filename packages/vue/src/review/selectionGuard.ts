export interface SelectionRange {
  from: number
  to: number
}

export type KnownSelectionStepKind = 'replace' | 'insert' | 'delete' | 'attr' | 'mark'

export interface SelectionStep {
  kind: string
  from: number
  to: number
  insertedLength?: number
}

export type SelectionGuardReason = 'invalid_range' | 'unknown_step' | 'out_of_scope'

export interface SelectionGuardResult {
  allowed: boolean
  finalRange: SelectionRange
  affectedRanges: SelectionRange[]
  rejectedAtIndex?: number
  reason?: SelectionGuardReason
}

const KNOWN_STEP_KINDS: ReadonlySet<string> = new Set<KnownSelectionStepKind>([
  'replace',
  'insert',
  'delete',
  'attr',
  'mark',
])

export function isValidSelectionRange(range: SelectionRange): boolean {
  return (
    Number.isInteger(range.from)
    && Number.isInteger(range.to)
    && range.from >= 0
    && range.to >= range.from
  )
}

export function shiftSelectionRange(range: SelectionRange, step: SelectionStep): SelectionRange {
  if (step.kind === 'attr' || step.kind === 'mark') {
    return { from: range.from, to: range.to }
  }

  const deletedLength = Math.max(0, step.to - step.from)
  const insertedLength = step.kind === 'delete' ? 0 : Math.max(0, step.insertedLength ?? 0)
  const delta = insertedLength - deletedLength

  return {
    from: range.from,
    to: Math.max(range.from, range.to + delta),
  }
}

export function guardSelectionSteps(
  initialRange: SelectionRange,
  steps: readonly SelectionStep[],
): SelectionGuardResult {
  if (!isValidSelectionRange(initialRange)) {
    return {
      allowed: false,
      finalRange: { ...initialRange },
      affectedRanges: [],
      rejectedAtIndex: 0,
      reason: 'invalid_range',
    }
  }

  let currentRange: SelectionRange = { ...initialRange }
  const affectedRanges: SelectionRange[] = []

  for (let i = 0; i < steps.length; i++) {
    const step = steps[i]
    if (!KNOWN_STEP_KINDS.has(step.kind)) {
      return {
        allowed: false,
        finalRange: currentRange,
        affectedRanges,
        rejectedAtIndex: i,
        reason: 'unknown_step',
      }
    }

    const stepRange: SelectionRange = { from: step.from, to: step.to }
    if (!isValidSelectionRange(stepRange)) {
      return {
        allowed: false,
        finalRange: currentRange,
        affectedRanges,
        rejectedAtIndex: i,
        reason: 'invalid_range',
      }
    }

    if (step.from < currentRange.from || step.to > currentRange.to) {
      return {
        allowed: false,
        finalRange: currentRange,
        affectedRanges,
        rejectedAtIndex: i,
        reason: 'out_of_scope',
      }
    }

    affectedRanges.push(stepRange)
    currentRange = shiftSelectionRange(currentRange, step)
  }

  return {
    allowed: true,
    finalRange: currentRange,
    affectedRanges,
  }
}

export function aiScopeAllows(
  initialRange: SelectionRange,
  steps: readonly SelectionStep[],
): boolean {
  return guardSelectionSteps(initialRange, steps).allowed
}
