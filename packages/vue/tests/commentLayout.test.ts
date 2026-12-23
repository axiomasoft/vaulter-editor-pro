import { describe, expect, it } from 'vitest'
import {
  CARD_GAP,
  MAX_SHIFT,
  findMatchingRanges,
  formatDiscussionsLabel,
  formatGroupCounter,
  formatGroupNavigation,
  formatRepliesLabel,
  layoutMarginComments,
} from '../src/index'

describe('commentLayout', () => {
  it('formats English and Russian discussion, reply and group navigation labels accurately', () => {
    expect(formatDiscussionsLabel(1)).toBe('1 discussion')
    expect(formatDiscussionsLabel(3)).toBe('3 discussions')
    expect(formatDiscussionsLabel(1, 'ru')).toBe('1 обсуждение')
    expect(formatDiscussionsLabel(3, 'ru')).toBe('3 обсуждения')
    expect(formatDiscussionsLabel(10, 'ru')).toBe('10 обсуждений')
    expect(formatDiscussionsLabel(11, 'ru')).toBe('11 обсуждений')
    expect(formatDiscussionsLabel(21, 'ru')).toBe('21 обсуждение')

    expect(formatRepliesLabel(1)).toBe('1 reply')
    expect(formatRepliesLabel(4)).toBe('4 replies')
    expect(formatRepliesLabel(1, 'ru')).toBe('1 ответ')
    expect(formatRepliesLabel(4, 'ru')).toBe('4 ответа')
    expect(formatRepliesLabel(10, 'ru')).toBe('10 ответов')

    expect(formatGroupCounter(6, 10)).toBe('7 of 10')
    expect(formatGroupCounter(6, 10, 'ru')).toBe('7 из 10')
    expect(formatGroupCounter(99, 10, 'ru')).toBe('10 из 10')
    expect(formatGroupNavigation(6, 10, 'ru')).toBe('‹ 7 из 10 ›')
    expect(formatGroupNavigation(0, 10, 'en')).toBe('‹ 1 of 10 ›')
  })

  it('sorts deterministically by top, from, createdAt and id', () => {
    const slots = layoutMarginComments([
      { id: 'b', from: 10, top: 300, createdAt: '2026-12-22T09:00:00Z' },
      { id: 'a2', from: 1, top: 40, createdAt: '2026-12-22T09:00:00Z' },
      { id: 'a1', from: 1, top: 40, createdAt: '2026-12-22T09:00:00Z' },
    ])
    expect(slots).toHaveLength(2)
    expect(slots[0]).toMatchObject({ kind: 'group', top: 40, threadIds: ['a1', 'a2'] })
    expect(slots[1]).toMatchObject({ kind: 'thread', top: 300, threadId: 'b' })
  })

  it('keeps distant cards at first-line heights and shifts close neighbors within MAX_SHIFT', () => {
    const distant = layoutMarginComments([
      { id: 'a', from: 1, top: 40, createdAt: '2026-12-22T09:00:00Z', height: 100 },
      { id: 'b', from: 50, top: 420, createdAt: '2026-12-22T09:01:00Z', height: 100 },
    ])
    expect(distant).toEqual([
      { kind: 'thread', key: 'thread-a', top: 40, threadId: 'a' },
      { kind: 'thread', key: 'thread-b', top: 420, threadId: 'b' },
    ])

    const close = layoutMarginComments([
      { id: 'a', from: 1, top: 100, createdAt: '2026-12-22T09:00:00Z', height: 100 },
      { id: 'b', from: 20, top: 170, createdAt: '2026-12-22T09:01:00Z', height: 100 },
    ])
    expect(close).toHaveLength(2)
    expect(close[0]!.top).toBe(100)
    expect(close[1]!.top).toBe(100 + 100 + CARD_GAP)
    expect(close[1]!.top - 170).toBeLessThanOrEqual(MAX_SHIFT)
  })

  it('groups 10 discussions on one line into a single compact slot and pins the 7th when active', () => {
    const items = Array.from({ length: 10 }, (_, idx) => ({
      id: `t-${idx + 1}`,
      from: idx < 3 ? 1 : idx < 5 ? 8 : idx < 9 ? 19 : 1,
      top: 120 + (idx % 3),
      createdAt: `2026-12-22T10:${String(idx).padStart(2, '0')}:00Z`,
    }))

    const collapsed = layoutMarginComments(items, { locale: 'ru' })
    expect(collapsed).toHaveLength(1)
    expect(collapsed[0]).toMatchObject({
      kind: 'group',
      top: 120,
      label: '10 обсуждений',
    })
    if (collapsed[0]?.kind === 'group') {
      expect(collapsed[0].threadIds).toHaveLength(10)
    }

    const customLabel = layoutMarginComments(items, { formatGroupLabel: (n) => `${n} threads` })
    expect(customLabel[0]).toMatchObject({ kind: 'group', label: '10 threads' })

    const expanded = layoutMarginComments(items, { activeId: 't-7', locale: 'ru' })
    expect(expanded).toHaveLength(1)
    expect(expanded[0]).toMatchObject({
      kind: 'thread',
      top: 120,
      threadId: 't-7',
      totalInGroup: 10,
    })
    if (expanded[0]?.kind === 'thread') {
      expect(expanded[0].groupIds).toContain('t-7')
      expect(formatGroupNavigation(expanded[0].indexInGroup!, expanded[0].totalInGroup!, 'ru'))
        .toMatch(/^‹ \d+ из 10 ›$/)
    }
  })

  it('keeps the entire group clear of a measured draft even beyond MAX_SHIFT', () => {
    const items = Array.from({ length: 10 }, (_, i) => ({
      id: String(i), from: 1, top: 120, createdAt: '',
    }))
    for (const draftHeight of [175, 260]) {
      const slots = layoutMarginComments(items, { draftTop: 120, draftHeight })
      expect(slots).toHaveLength(1)
      expect(slots[0]).toMatchObject({ kind: 'group', top: 120 + draftHeight + CARD_GAP })
    }
  })

  it('propagates backward shifts before the pinned card', () => {
    const items = [100, 212, 288].map((top, i) => ({
      id: String(i), from: i, top, height: 100, createdAt: '',
    }))
    const slots = layoutMarginComments(items, { activeId: '2' })
    expect(slots.map((slot) => slot.top)).toEqual([64, 176, 288])
  })

  it('merges previous neighbors into active group when even a collapsed marker exceeds MAX_SHIFT', () => {
    const items = [
      { id: 'a', from: 1, top: 100, height: 100, createdAt: '' },
      { id: 'b', from: 2, top: 125, height: 100, createdAt: '' },
    ]
    const slots = layoutMarginComments(items, { activeId: 'b', maxShift: 10, markerHeight: 40 })
    expect(slots).toHaveLength(1)
    expect(slots[0]).toMatchObject({
      kind: 'thread',
      threadId: 'b',
      top: 125,
      groupIds: ['a', 'b'],
      indexInGroup: 1,
      totalInGroup: 2,
    })
  })

  it('regroups ranges when a word wraps to the next visual line', () => {
    const items = [
      { id: 'pay-1', from: 1, top: 100, createdAt: '2026-12-22T10:00:00Z' },
      { id: 'pay-2', from: 1, top: 100, createdAt: '2026-12-22T10:01:00Z' },
      { id: 'fri-1', from: 19, top: 260, createdAt: '2026-12-22T10:02:00Z' },
    ]
    const slots = layoutMarginComments(items, { locale: 'ru' })
    expect(slots).toHaveLength(2)
    expect(slots[0]).toMatchObject({ kind: 'group', top: 100, label: '2 обсуждения' })
    expect(slots[1]).toMatchObject({ kind: 'thread', top: 260, threadId: 'fri-1' })
  })

  it('findMatchingRanges returns exact overlap counts and excludes resolved unless active', () => {
    const ranges = [
      { commentId: 'o1', from: 1, to: 7, resolved: false },
      { commentId: 'o2', from: 1, to: 7, resolved: false },
      { commentId: 'o3', from: 1, to: 7, resolved: false },
      { commentId: 'p1', from: 8, to: 16, resolved: false },
      { commentId: 'p2', from: 8, to: 16, resolved: false },
      { commentId: 'f1', from: 19, to: 26, resolved: false },
      { commentId: 'f2', from: 19, to: 26, resolved: false },
      { commentId: 'f3', from: 19, to: 26, resolved: false },
      { commentId: 'f4', from: 19, to: 26, resolved: false },
      { commentId: 'all', from: 1, to: 26, resolved: false },
      { commentId: 'done', from: 1, to: 7, resolved: true },
    ]

    expect(findMatchingRanges(ranges, 2)).toHaveLength(4)
    expect(findMatchingRanges(ranges, 10)).toHaveLength(3)
    expect(findMatchingRanges(ranges, 20)).toHaveLength(5)
    expect(findMatchingRanges(ranges, 17)).toHaveLength(1)
    expect(findMatchingRanges(ranges, 2, 'done')).toHaveLength(5)
    expect(findMatchingRanges(ranges, 26)).toHaveLength(0)
  })
})
