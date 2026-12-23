import { describe, expect, it } from 'vitest'
import { PageMeasurementCache } from '../src/layout/pageMeasurements'

describe('PageMeasurementCache', () => {
  it('caches measurements by section, font, block id, and content hash', () => {
    const cache = new PageMeasurementCache()
    let calls = 0
    const key = { sectionId: 's1', fontKey: 'Inter', blockId: 'b1', contentHash: 'h1' }

    const first = cache.measureWithCache(key, () => {
      calls += 1
      return 48
    })
    const second = cache.measureWithCache(key, () => {
      calls += 1
      return 99
    })

    expect(first).toEqual({ heightPx: 48, hit: false })
    expect(second).toEqual({ heightPx: 48, hit: true })
    expect(calls).toBe(1)
  })

  it('invalidates only affected font or section entries', () => {
    const cache = new PageMeasurementCache()
    cache.set({ sectionId: 's1', fontKey: 'Inter', blockId: 'b1', contentHash: 'h1' }, 40)
    cache.set({ sectionId: 's1', fontKey: 'Roboto', blockId: 'b2', contentHash: 'h2' }, 50)
    cache.set({ sectionId: 's2', fontKey: 'Inter', blockId: 'b3', contentHash: 'h3' }, 60)

    expect(cache.invalidateFont('Inter')).toBe(2)
    expect(cache.size).toBe(1)
    expect(cache.get({ sectionId: 's1', fontKey: 'Roboto', blockId: 'b2', contentHash: 'h2' })).toBe(50)

    expect(cache.invalidateSection('s1')).toBe(1)
    expect(cache.size).toBe(0)
  })
})
