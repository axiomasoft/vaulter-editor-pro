export interface BlockMeasurementKey {
  sectionId: string
  fontKey: string
  blockId: string
  contentHash: string
}

export interface BlockMeasurementEntry {
  key: string
  sectionId: string
  fontKey: string
  blockId: string
  contentHash: string
  heightPx: number
}

function makeCacheKey(key: BlockMeasurementKey): string {
  return `${key.sectionId}\u0000${key.fontKey}\u0000${key.blockId}\u0000${key.contentHash}`
}

/**
 * Measurement cache keyed by block content hash, section geometry/id, and font set.
 * Changing a font invalidates only the affected entries.
 */
export class PageMeasurementCache {
  private readonly entries = new Map<string, BlockMeasurementEntry>()

  get(key: BlockMeasurementKey): number | undefined {
    return this.entries.get(makeCacheKey(key))?.heightPx
  }

  set(key: BlockMeasurementKey, heightPx: number): void {
    const cacheKey = makeCacheKey(key)
    this.entries.set(cacheKey, {
      key: cacheKey,
      sectionId: key.sectionId,
      fontKey: key.fontKey,
      blockId: key.blockId,
      contentHash: key.contentHash,
      heightPx: Math.max(0, heightPx),
    })
  }

  measureWithCache(key: BlockMeasurementKey, measure: () => number): { heightPx: number; hit: boolean } {
    const cached = this.get(key)
    if (cached !== undefined) {
      return { heightPx: cached, hit: true }
    }
    const heightPx = Math.max(0, measure())
    this.set(key, heightPx)
    return { heightPx, hit: false }
  }

  invalidateSection(sectionId: string): number {
    let removed = 0
    for (const [k, v] of this.entries.entries()) {
      if (v.sectionId === sectionId) {
        this.entries.delete(k)
        removed += 1
      }
    }
    return removed
  }

  invalidateFont(fontKey: string): number {
    let removed = 0
    for (const [k, v] of this.entries.entries()) {
      if (v.fontKey === fontKey) {
        this.entries.delete(k)
        removed += 1
      }
    }
    return removed
  }

  clear(): void {
    this.entries.clear()
  }

  get size(): number {
    return this.entries.size
  }
}
