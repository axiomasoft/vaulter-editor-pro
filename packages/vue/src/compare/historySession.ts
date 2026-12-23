/** Minimal checkpoint metadata. Callers keep their concrete revision type in the selected pair. */
export interface HistoryCheckpoint {
  id: string
  created_at: string
  created_by?: string | null
  label?: string | null
  is_autosave: boolean
}

export interface RevisionWorkGroup {
  id: string
  fromRevisionId: string
  toRevisionId: string
  startAt: string
  endAt: string
  actors: string[]
  revisionIds: string[]
  label: string | null
  hasReviewPin: boolean
}

export type DefaultCompareMode = 'empty' | 'single' | 'compare' | 'no_changes_since_review'

export interface DefaultCompareSelection<T extends HistoryCheckpoint = HistoryCheckpoint> {
  mode: DefaultCompareMode
  from: T | null
  to: T | null
  basis: 'review_pin' | 'work_group' | 'previous' | 'last_seen' | 'manual' | 'single' | 'empty'
}

/** Group revisions (newest first) into work periods bounded by named versions, review pins, or long idle gaps. */
export function groupRevisionsByWorkSession(
  revisions: readonly HistoryCheckpoint[],
  options: { pinIds?: ReadonlySet<string>; maxGapMs?: number } = {},
): RevisionWorkGroup[] {
  const maxGapMs = options.maxGapMs ?? 45 * 60_000
  const pinIds = options.pinIds ?? new Set<string>()
  const groups: RevisionWorkGroup[] = []
  let current: HistoryCheckpoint[] = []

  const flush = () => {
    if (!current.length) return
    const newest = current[0]
    const oldest = current[current.length - 1]
    const actors = [...new Set(
      current.map((r) => r.created_by).filter((x): x is string => typeof x === 'string' && x !== ''),
    )]
    groups.push({
      id: `${oldest.id}:${newest.id}`,
      fromRevisionId: oldest.id,
      toRevisionId: newest.id,
      startAt: oldest.created_at,
      endAt: newest.created_at,
      actors,
      revisionIds: current.map((r) => r.id),
      label: current.find((r) => r.label)?.label ?? null,
      hasReviewPin: current.some((r) => pinIds.has(r.id)),
    })
    current = []
  }

  for (const rev of revisions) {
    if (!current.length) {
      current.push(rev)
      continue
    }
    const prev = current[current.length - 1]
    const boundary = !rev.is_autosave || !prev.is_autosave || pinIds.has(rev.id) || pinIds.has(prev.id)
      || Boolean(rev.label) || Boolean(prev.label)
      || Math.abs(Date.parse(prev.created_at) - Date.parse(rev.created_at)) > maxGapMs
    if (boundary) flush()
    current.push(rev)
  }
  flush()
  return groups
}

/** Select default comparison pair: latest review pin -> before latest work group -> previous available -> single/empty. */
export function pickDefaultComparisonPair<T extends HistoryCheckpoint>(
  revisions: readonly T[],
  options: { reviewPinId?: string | null; pinIds?: ReadonlySet<string> } = {},
): DefaultCompareSelection<T> {
  if (!revisions.length) return { mode: 'empty', from: null, to: null, basis: 'empty' }
  const head = revisions[0]
  if (revisions.length === 1) return { mode: 'single', from: null, to: head, basis: 'single' }

  const pinId = options.reviewPinId
  if (pinId) {
    if (pinId === head.id) {
      return { mode: 'no_changes_since_review', from: head, to: head, basis: 'review_pin' }
    }
    const pinRev = revisions.find((r) => r.id === pinId)
    if (pinRev) return { mode: 'compare', from: pinRev, to: head, basis: 'review_pin' }
  }

  const groups = groupRevisionsByWorkSession(revisions, { pinIds: options.pinIds })
  if (groups.length > 1) {
    const beforeGroup = revisions.find((r) => r.id === groups[1].toRevisionId)
    if (beforeGroup && beforeGroup.id !== head.id) {
      return { mode: 'compare', from: beforeGroup, to: head, basis: 'work_group' }
    }
  }
  return { mode: 'compare', from: revisions[1], to: head, basis: 'previous' }
}
