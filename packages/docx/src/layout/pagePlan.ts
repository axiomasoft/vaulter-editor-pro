export const MAX_FOLLOW_UP_PASSES = 6

export interface PaginationSectionGeometry {
  sectionId: string
  contentWidthDxa: number
  contentHeightDxa: number
  marginTopDxa: number
  marginRightDxa: number
  marginBottomDxa: number
  marginLeftDxa: number
  headerDxa?: number
  footerDxa?: number
}

export interface PaginationBlockInput {
  id: string
  kind: 'paragraph' | 'heading' | 'table' | 'tableRow' | 'pageBreak' | 'other'
  heightPx: number
  keepWithNext?: boolean
  keepLines?: boolean
  cantSplit?: boolean
  isHeader?: boolean
  footnoteHeightPx?: number
  contentHash?: string
}

export interface BlockIndexEntry {
  id: string
  pageIndex: number
  topPx: number
  bottomPx: number
}

/**
 * Fast lookup index for blocks by page, id, or vertical coordinate.
 */
export class BlockIndex {
  private readonly entries: BlockIndexEntry[] = []
  private readonly byId = new Map<string, BlockIndexEntry>()
  private readonly byPage = new Map<number, BlockIndexEntry[]>()

  add(entry: BlockIndexEntry): void {
    this.entries.push(entry)
    this.byId.set(entry.id, entry)
    const list = this.byPage.get(entry.pageIndex)
    if (list) {
      list.push(entry)
    } else {
      this.byPage.set(entry.pageIndex, [entry])
    }
  }

  get(id: string): BlockIndexEntry | undefined {
    return this.byId.get(id)
  }

  findByPage(pageIndex: number): BlockIndexEntry[] {
    return this.byPage.get(pageIndex) ?? []
  }

  findByY(pageIndex: number, yPx: number): BlockIndexEntry | undefined {
    const pageEntries = this.byPage.get(pageIndex)
    if (!pageEntries) return undefined
    for (const entry of pageEntries) {
      if (yPx >= entry.topPx && yPx < entry.bottomPx) {
        return entry
      }
    }
    return undefined
  }

  get size(): number {
    return this.entries.length
  }
}

export interface PagePlanPage {
  pageIndex: number
  sectionId: string
  blockIds: string[]
  repeatedHeaderIds: string[]
  footnoteHeightPx: number
  contentHeightPx: number
  overflowPx: number
}

export interface PagePlan {
  pages: PagePlanPage[]
  blockIndex: BlockIndex
  fontKey: string
  signature: string
  warnings: string[]
  clippedBlockIds: string[]
}

function computePlanSignature(pages: readonly PagePlanPage[]): string {
  return pages
    .map(
      (p) =>
        `${p.pageIndex}:${p.sectionId}:[${p.blockIds.join(',')}]:h=${Math.round(p.contentHeightPx)}:fn=${Math.round(p.footnoteHeightPx)}`,
    )
    .join('|')
}

/**
 * Pure pagination planner separating break rules from DOM measurement.
 */
export function buildBlockPlan(
  blocks: readonly PaginationBlockInput[],
  section: PaginationSectionGeometry,
  pageHeightPx: number,
  fontKey = 'default',
): PagePlan {
  const safePageHeight = Math.max(1, pageHeightPx)
  const pages: PagePlanPage[] = []
  const blockIndex = new BlockIndex()
  const warnings: string[] = []
  const clippedBlockIds: string[] = []

  let activeHeaderIds: string[] = []
  let activeHeaderHeight = 0

  let currentPage: PagePlanPage = {
    pageIndex: 0,
    sectionId: section.sectionId,
    blockIds: [],
    repeatedHeaderIds: [],
    footnoteHeightPx: 0,
    contentHeightPx: 0,
    overflowPx: 0,
  }

  const flushPage = (repeatHeaders: boolean) => {
    if (currentPage.contentHeightPx + currentPage.footnoteHeightPx > safePageHeight) {
      currentPage.overflowPx = currentPage.contentHeightPx + currentPage.footnoteHeightPx - safePageHeight
    }
    pages.push(currentPage)
    const nextPage: PagePlanPage = {
      pageIndex: pages.length,
      sectionId: section.sectionId,
      blockIds: [],
      repeatedHeaderIds: repeatHeaders && activeHeaderIds.length > 0 ? [...activeHeaderIds] : [],
      footnoteHeightPx: 0,
      contentHeightPx: repeatHeaders ? activeHeaderHeight : 0,
      overflowPx: 0,
    }
    currentPage = nextPage
  }

  for (let i = 0; i < blocks.length; i += 1) {
    const block = blocks[i]
    const h = Math.max(0, block.heightPx)
    const fnH = Math.max(0, block.footnoteHeightPx ?? 0)

    if (block.kind === 'pageBreak') {
      flushPage(false)
      activeHeaderIds = []
      activeHeaderHeight = 0
      continue
    }

    if (block.isHeader) {
      if (activeHeaderIds.length === 0 || !activeHeaderIds.includes(block.id)) {
        activeHeaderIds.push(block.id)
        activeHeaderHeight += h
      }
    } else if (block.kind !== 'tableRow') {
      activeHeaderIds = []
      activeHeaderHeight = 0
    }

    const nextHeight = currentPage.contentHeightPx + h + currentPage.footnoteHeightPx + fnH
    const shouldBreakForKeepNext =
      Boolean(block.keepWithNext) &&
      i + 1 < blocks.length &&
      nextHeight + Math.max(0, blocks[i + 1].heightPx) > safePageHeight &&
      currentPage.blockIds.length > 0

    if ((nextHeight > safePageHeight || shouldBreakForKeepNext) && currentPage.blockIds.length > 0) {
      flushPage(block.kind === 'tableRow' && !block.isHeader)
    }

    const topPx = currentPage.contentHeightPx
    currentPage.blockIds.push(block.id)
    currentPage.contentHeightPx += h
    currentPage.footnoteHeightPx += fnH

    blockIndex.add({
      id: block.id,
      pageIndex: currentPage.pageIndex,
      topPx,
      bottomPx: topPx + h,
    })

    if (h > safePageHeight) {
      clippedBlockIds.push(block.id)
      warnings.push(`Block "${block.id}" height (${h}px) exceeds page height (${safePageHeight}px).`)
    }
  }

  if (currentPage.blockIds.length > 0 || pages.length === 0) {
    if (currentPage.contentHeightPx + currentPage.footnoteHeightPx > safePageHeight) {
      currentPage.overflowPx = currentPage.contentHeightPx + currentPage.footnoteHeightPx - safePageHeight
    }
    pages.push(currentPage)
  }

  return {
    pages,
    blockIndex,
    fontKey,
    signature: computePlanSignature(pages),
    warnings,
    clippedBlockIds,
  }
}

export function comparePlanToBlocks(
  plan: PagePlan,
  measuredHeightsPx: ReadonlyMap<string, number>,
): { changedIds: string[]; maxDeltaPx: number } {
  const changedIds: string[] = []
  let maxDeltaPx = 0
  for (const [id, measured] of measuredHeightsPx.entries()) {
    const entry = plan.blockIndex.get(id)
    if (!entry) {
      changedIds.push(id)
      continue
    }
    const planned = entry.bottomPx - entry.topPx
    const delta = Math.abs(measured - planned)
    if (delta > maxDeltaPx) {
      maxDeltaPx = delta
    }
    if (delta > 0.5) {
      changedIds.push(id)
    }
  }
  return { changedIds, maxDeltaPx }
}

export type FollowUpStatus = 'continue' | 'stable' | 'cycle' | 'limit'

export interface FollowUpStepResult {
  status: FollowUpStatus
  plan: PagePlan
  passes: number
  warning?: string
}

/**
 * Guards pagination re-measurement passes against infinite loops (A -> B -> A)
 * and enforces the maximum of 6 additional follow-up passes.
 */
export class FollowUpChain {
  private readonly seenSignatures = new Set<string>()
  private lastPlan: PagePlan | null = null
  private passes = 0

  private readonly maxFollowUpPasses: number

  constructor(maxFollowUpPasses: number = MAX_FOLLOW_UP_PASSES) {
    this.maxFollowUpPasses = maxFollowUpPasses
  }

  record(plan: PagePlan): FollowUpStepResult {
    if (this.lastPlan && this.lastPlan.signature === plan.signature) {
      return {
        status: 'stable',
        plan,
        passes: this.passes,
      }
    }

    if (this.seenSignatures.has(plan.signature)) {
      const preserved = this.lastPlan ?? plan
      return {
        status: 'cycle',
        plan: preserved,
        passes: this.passes,
        warning: `Pagination cycle detected after ${this.passes} pass(es); preserving last complete layout.`,
      }
    }

    this.seenSignatures.add(plan.signature)
    this.lastPlan = plan
    this.passes += 1

    if (this.passes > this.maxFollowUpPasses) {
      return {
        status: 'limit',
        plan,
        passes: this.passes - 1,
        warning: `Pagination stopped at max ${this.maxFollowUpPasses} follow-up pass(es).`,
      }
    }

    return {
      status: 'continue',
      plan,
      passes: this.passes,
    }
  }
}

/**
 * Tracks convergence of footnote heights across pages.
 */
export class NotePageSettle {
  private previousSignature: string | null = null

  isSettled(pages: readonly PagePlanPage[]): boolean {
    const sig = pages.map((p) => `${p.pageIndex}:${Math.round(p.footnoteHeightPx)}`).join(',')
    if (this.previousSignature === sig) {
      return true
    }
    this.previousSignature = sig
    return false
  }

  reset(): void {
    this.previousSignature = null
  }
}
