import { describe, expect, it } from 'vitest'
import {
  buildBlockPlan,
  comparePlanToBlocks,
  computeTableGrid,
  distributeRemainder,
  FollowUpChain,
  MAX_FOLLOW_UP_PASSES,
  NotePageSettle,
  resolveCellWidthDxa,
} from '../src'

describe('tableGrid', () => {
  it('preserves position of missing grid column width: [1800, null, 1800] at 7200 -> [1800, 3600, 1800]', () => {
    const result = computeTableGrid({
      availableWidthDxa: 7200,
      gridColsDxa: [1800, null, 1800],
      layout: 'fixed',
    })
    expect(result.gridColsDxa).toEqual([1800, 3600, 1800])
    expect(result.gridColsDxa.reduce((a, b) => a + b, 0)).toBe(7200)
    expect(result.warnings.some((w) => w.code === 'MISSING_GRID_COL' && w.colIndex === 1)).toBe(true)
    expect(result.overflow).toBe(false)
  })

  it('handles 80% target width of 9000 with grid 1800/3600/1800 and gridSpan=2', () => {
    const result = computeTableGrid({
      availableWidthDxa: 9000,
      tableWidth: { unit: 'pct', value: 4000 }, // 80% in OOXML 50ths of a percent
      gridColsDxa: [1800, 3600, 1800],
      layout: 'fixed',
    })
    expect(result.targetWidthDxa).toBe(7200)
    expect(result.gridColsDxa).toEqual([1800, 3600, 1800])
    expect(resolveCellWidthDxa(result.gridColsDxa, 0, 2)).toBe(5400)
    expect(resolveCellWidthDxa(result.gridColsDxa, 2, 1)).toBe(1800)
  })

  it('distributes integer remainder in logical column order', () => {
    expect(distributeRemainder([333, 333, 333], 1001)).toEqual([334, 334, 333])
    expect(distributeRemainder([10, 10, 10], 29)).toEqual([9, 10, 10])
  })

  it('reports overflow when depth or cell count exceeds limits', () => {
    const depthOverflow = computeTableGrid({
      availableWidthDxa: 7200,
      gridColsDxa: [3600, 3600],
      depth: 10,
      maxDepth: 6,
    })
    expect(depthOverflow.overflow).toBe(true)
    expect(depthOverflow.warnings.some((w) => w.code === 'OVERFLOW_DEPTH')).toBe(true)

    const cellOverflow = computeTableGrid({
      availableWidthDxa: 7200,
      gridColsDxa: [3600, 3600],
      cellCount: 50,
      maxCells: 10,
    })
    expect(cellOverflow.overflow).toBe(true)
    expect(cellOverflow.warnings.some((w) => w.code === 'OVERFLOW_CELLS')).toBe(true)
  })

  it('reports merge mismatch when row span sum exceeds grid columns', () => {
    const result = computeTableGrid({
      availableWidthDxa: 6000,
      gridColsDxa: [2000, 2000, 2000],
      rows: [{ cells: [{ colspan: 2 }, { colspan: 2 }] }],
    })
    expect(result.warnings.some((w) => w.code === 'MERGE_MISMATCH' && w.rowIndex === 0)).toBe(true)
  })
})

describe('pagePlan', () => {
  const section = {
    sectionId: 'sec-1',
    contentWidthDxa: 7200,
    contentHeightDxa: 12000,
    marginTopDxa: 1440,
    marginRightDxa: 1440,
    marginBottomDxa: 1440,
    marginLeftDxa: 1440,
  }

  it('builds a plan with repeated table headers, footnotes, and BlockIndex lookup', () => {
    const plan = buildBlockPlan(
      [
        { id: 'hdr', kind: 'tableRow', heightPx: 30, isHeader: true },
        { id: 'r1', kind: 'tableRow', heightPx: 50, footnoteHeightPx: 10 },
        { id: 'r2', kind: 'tableRow', heightPx: 50 },
      ],
      section,
      100,
      'Inter-12',
    )
    expect(plan.pages).toHaveLength(2)
    expect(plan.pages[1].repeatedHeaderIds).toEqual(['hdr'])
    expect(plan.blockIndex.findByY(0, 35)?.id).toBe('r1')
    expect(plan.clippedBlockIds).toEqual([])
  })

  it('detects A -> B -> A cycle and preserves last complete layout', () => {
    const chain = new FollowUpChain(MAX_FOLLOW_UP_PASSES)
    const planA = buildBlockPlan([{ id: 'a', kind: 'paragraph', heightPx: 40 }], section, 100, 'font-a')
    const planB = buildBlockPlan([{ id: 'a', kind: 'paragraph', heightPx: 60 }], section, 100, 'font-b')

    expect(chain.record(planA).status).toBe('continue')
    expect(chain.record(planB).status).toBe('continue')
    const cycle = chain.record(planA)
    expect(cycle.status).toBe('cycle')
    expect(cycle.plan.signature).toBe(planB.signature)
    expect(cycle.warning).toMatch(/cycle/i)
  })

  it('compares planned vs measured block heights and tracks NotePageSettle', () => {
    const plan = buildBlockPlan([{ id: 'p1', kind: 'paragraph', heightPx: 40 }], section, 100, 'f1')
    const diff = comparePlanToBlocks(plan, new Map([['p1', 42]]))
    expect(diff.changedIds).toEqual(['p1'])
    expect(diff.maxDeltaPx).toBe(2)

    const settle = new NotePageSettle()
    expect(settle.isSettled(plan.pages)).toBe(false)
    expect(settle.isSettled(plan.pages)).toBe(true)
  })
})
