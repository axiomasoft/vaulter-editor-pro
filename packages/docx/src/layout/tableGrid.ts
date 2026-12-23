import type { CellMarginsDxa, OoxmlWidth } from '../model/types'

export type TableLayoutMode = 'fixed' | 'autofit'

export interface TableGridCellLike {
  colspan: number
  rowspan?: number
  width?: OoxmlWidth | null
}

export interface TableGridRowLike {
  cells: readonly TableGridCellLike[]
}

export interface TableGridInput {
  /** Section width minus left and right margins, in dxa. */
  availableWidthDxa: number
  indentDxa?: number | null
  layout?: TableLayoutMode | null
  tableWidth?: OoxmlWidth | null
  /**
   * Raw grid column widths in dxa, preserving positions of missing/unknown widths
   * as `null`, `undefined`, `0`, or `NaN`.
   */
  gridColsDxa?: ReadonlyArray<number | null | undefined>
  /** Optional minimum content widths per logical column in dxa (used for autofit). */
  minContentWidthsDxa?: ReadonlyArray<number | null | undefined>
  margins?: CellMarginsDxa | null
  /** Optional rows for merge consistency checks and cell count validation. */
  rows?: readonly TableGridRowLike[]
  depth?: number
  maxDepth?: number
  cellCount?: number
  maxCells?: number
}

export type TableGridWarningCode =
  | 'MISSING_GRID_COL'
  | 'WIDTH_CONFLICT'
  | 'OVERFLOW_DEPTH'
  | 'OVERFLOW_CELLS'
  | 'MERGE_MISMATCH'
  | 'NEGATIVE_OR_ZERO_WIDTH'

export interface TableGridWarning {
  code: TableGridWarningCode
  message: string
  colIndex?: number
  rowIndex?: number
}

export interface TableGridResult {
  targetWidthDxa: number
  gridColsDxa: number[]
  layout: TableLayoutMode
  overflow: boolean
  warnings: TableGridWarning[]
}

export const DEFAULT_MAX_TABLE_DEPTH = 6
export const DEFAULT_MAX_TABLE_CELLS = 10_000
export const MIN_COL_WIDTH_DXA = 1

function isPositiveFinite(v: number | null | undefined): v is number {
  return typeof v === 'number' && Number.isFinite(v) && v > 0
}

/**
 * Resolve an OOXML table width specification against an available width in dxa.
 * In OOXML, `pct` values are expressed in 50ths of a percent (5000 = 100%).
 */
export function resolveTableTargetWidthDxa(
  availableWidthDxa: number,
  tableWidth: OoxmlWidth | null | undefined,
  indentDxa?: number | null,
): number {
  const safeAvailable = Math.max(
    MIN_COL_WIDTH_DXA,
    Math.floor(Number.isFinite(availableWidthDxa) ? availableWidthDxa : 0) - Math.max(0, Math.floor(indentDxa ?? 0)),
  )
  if (!tableWidth || !Number.isFinite(tableWidth.value) || tableWidth.value <= 0) {
    return safeAvailable
  }
  if (tableWidth.unit === 'pct') {
    const pct = Math.max(0, tableWidth.value) / 5000
    return Math.max(MIN_COL_WIDTH_DXA, Math.floor(safeAvailable * pct))
  }
  return Math.max(MIN_COL_WIDTH_DXA, Math.floor(tableWidth.value))
}

/**
 * Distribute integer remainder across logical columns in order so that the sum
 * matches `targetSum` exactly while keeping every column width >= MIN_COL_WIDTH_DXA.
 */
export function distributeRemainder(widths: readonly number[], targetSum: number): number[] {
  if (widths.length === 0) return []
  const result = widths.map((w) => Math.max(MIN_COL_WIDTH_DXA, Math.floor(w)))
  const safeTarget = Math.max(result.length * MIN_COL_WIDTH_DXA, Math.floor(targetSum))
  let currentSum = result.reduce((acc, w) => acc + w, 0)
  let diff = safeTarget - currentSum

  if (diff > 0) {
    for (let i = 0; diff > 0; i = (i + 1) % result.length) {
      result[i] += 1
      diff -= 1
    }
  } else if (diff < 0) {
    let toRemove = -diff
    let safety = result.length * (currentSum + 1)
    while (toRemove > 0 && safety > 0) {
      let shrunk = false
      for (let i = 0; i < result.length && toRemove > 0; i += 1) {
        if (result[i] > MIN_COL_WIDTH_DXA) {
          result[i] -= 1
          toRemove -= 1
          shrunk = true
        }
      }
      if (!shrunk) break
      safety -= 1
    }
  }

  return result
}

/**
 * Pure integer-dxa table grid calculation.
 * Preserves the logical position of missing widths (e.g. `[1800, null, 1800]`
 * with target width `7200` produces `[1800, 3600, 1800]`).
 */
export function computeTableGrid(input: TableGridInput): TableGridResult {
  const warnings: TableGridWarning[] = []
  const layout: TableLayoutMode = input.layout === 'autofit' ? 'autofit' : 'fixed'
  const maxDepth = input.maxDepth ?? DEFAULT_MAX_TABLE_DEPTH
  const maxCells = input.maxCells ?? DEFAULT_MAX_TABLE_CELLS
  let overflow = false

  if ((input.depth ?? 0) > maxDepth) {
    overflow = true
    warnings.push({
      code: 'OVERFLOW_DEPTH',
      message: `Table nesting depth ${input.depth} exceeds limit ${maxDepth}.`,
    })
  }

  const countedCells =
    input.cellCount ??
    (input.rows ? input.rows.reduce((sum, r) => sum + r.cells.length, 0) : 0)
  if (countedCells > maxCells) {
    overflow = true
    warnings.push({
      code: 'OVERFLOW_CELLS',
      message: `Table cell count ${countedCells} exceeds limit ${maxCells}.`,
    })
  }

  const targetWidthDxa = resolveTableTargetWidthDxa(
    input.availableWidthDxa,
    input.tableWidth,
    input.indentDxa,
  )

  const rawCols = input.gridColsDxa ?? []
  const inferredColCount =
    rawCols.length > 0
      ? rawCols.length
      : input.rows && input.rows.length > 0
        ? Math.max(
            ...input.rows.map((r) => r.cells.reduce((sum, c) => sum + Math.max(1, c.colspan), 0)),
          )
        : 0

  if (inferredColCount === 0) {
    return {
      targetWidthDxa,
      gridColsDxa: [],
      layout,
      overflow,
      warnings,
    }
  }

  // Validate merge span consistency across rows.
  if (input.rows) {
    for (let r = 0; r < input.rows.length; r += 1) {
      const spanSum = input.rows[r].cells.reduce((sum, c) => sum + Math.max(1, c.colspan), 0)
      if (spanSum > inferredColCount) {
        warnings.push({
          code: 'MERGE_MISMATCH',
          rowIndex: r,
          message: `Row ${r} column span sum (${spanSum}) exceeds grid column count (${inferredColCount}).`,
        })
      }
    }
  }

  const knownWidths: Array<number | null> = []
  const missingIndices: number[] = []
  let knownSum = 0

  for (let i = 0; i < inferredColCount; i += 1) {
    const raw = rawCols[i]
    if (isPositiveFinite(raw)) {
      const rounded = Math.floor(raw)
      knownWidths.push(rounded)
      knownSum += rounded
    } else {
      knownWidths.push(null)
      missingIndices.push(i)
      if (raw !== undefined && raw !== null && raw <= 0) {
        warnings.push({
          code: 'NEGATIVE_OR_ZERO_WIDTH',
          colIndex: i,
          message: `Grid column ${i} has non-positive width (${raw}).`,
        })
      } else {
        warnings.push({
          code: 'MISSING_GRID_COL',
          colIndex: i,
          message: `Grid column ${i} width is missing; position preserved.`,
        })
      }
    }
  }

  let resolved: number[]

  if (missingIndices.length > 0) {
    const remaining = Math.max(
      missingIndices.length * MIN_COL_WIDTH_DXA,
      targetWidthDxa - knownSum,
    )
    const perMissing = Math.floor(remaining / missingIndices.length)
    let rem = remaining - perMissing * missingIndices.length

    resolved = knownWidths.map((w) => {
      if (w !== null) return w
      const extra = rem > 0 ? 1 : 0
      rem -= extra
      return Math.max(MIN_COL_WIDTH_DXA, perMissing + extra)
    })

    if (knownSum + missingIndices.length * MIN_COL_WIDTH_DXA > targetWidthDxa) {
      warnings.push({
        code: 'WIDTH_CONFLICT',
        message: `Known grid widths (${knownSum} dxa) leave insufficient space for target width (${targetWidthDxa} dxa).`,
      })
    }
  } else if (layout === 'autofit' && input.minContentWidthsDxa && input.minContentWidthsDxa.length > 0) {
    const minWidths = knownWidths.map((w, i) => {
      const minW = input.minContentWidthsDxa?.[i]
      return Math.max(w ?? MIN_COL_WIDTH_DXA, isPositiveFinite(minW) ? Math.floor(minW) : MIN_COL_WIDTH_DXA)
    })
    const minSum = minWidths.reduce((a, b) => a + b, 0)
    if (minSum > targetWidthDxa) {
      warnings.push({
        code: 'WIDTH_CONFLICT',
        message: `Autofit minimum content widths (${minSum} dxa) exceed target width (${targetWidthDxa} dxa).`,
      })
    }
    const scaled = minWidths.map((w) => Math.floor((w * targetWidthDxa) / Math.max(1, minSum)))
    resolved = distributeRemainder(scaled, targetWidthDxa)
  } else if (knownSum !== targetWidthDxa) {
    if (input.tableWidth) {
      // Scale proportionally to explicit table width, distributing integer remainders in column order.
      const scaled = (knownWidths as number[]).map((w) =>
        Math.floor((w * targetWidthDxa) / Math.max(1, knownSum)),
      )
      resolved = distributeRemainder(scaled, targetWidthDxa)
    } else {
      // Keep explicit fixed grid widths when no conflicting explicit tableWidth is given.
      resolved = knownWidths as number[]
    }
  } else {
    resolved = knownWidths as number[]
  }

  return {
    targetWidthDxa,
    gridColsDxa: resolved,
    layout,
    overflow,
    warnings,
  }
}

/**
 * Sum logical column widths for a cell spanning `[colStart, colStart + colspan)`.
 */
export function resolveCellWidthDxa(
  gridColsDxa: readonly number[],
  colStart: number,
  colspan: number,
): number {
  const start = Math.max(0, Math.floor(colStart))
  const span = Math.max(1, Math.floor(colspan))
  let total = 0
  for (let i = start; i < start + span && i < gridColsDxa.length; i += 1) {
    total += gridColsDxa[i]
  }
  return total
}
