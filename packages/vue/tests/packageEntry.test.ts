import { expect, it, vi } from 'vitest'
import { computeStructuralDiff, createReviewClient } from '../src/index'

vi.mock('@vaulter/vue', () => {
  throw new Error('The optional @vaulter/vue package is unavailable')
})

it('loads the standalone diff from the package entry without @vaulter/vue', () => {
  expect(computeStructuralDiff).toBeTypeOf('function')
})

it('requests the paged envelope from history endpoints and forwards filters and page sizes', async () => {
  const fetch = vi.fn<typeof globalThis.fetch>(async () => new Response(JSON.stringify({ data: [], meta: { next_cursor: null } })))
  const client = createReviewClient({ fetch })
  await client.pins.page('doc')
  expect(fetch.mock.calls[0][0]).toContain('/pins?per_page=50')
  await client.suggestions.page('doc', { cursor: 'cursor' })
  expect(fetch.mock.calls[1][0]).toContain('/suggestions?cursor=cursor&per_page=50')
  await client.approvals.page('doc')
  expect(fetch.mock.calls[2][0]).toContain('/approvals?per_page=50')
  await client.holds.page('doc', { include_released: true, per_page: 2 })
  expect(fetch.mock.calls[3][0]).toContain('/holds?include_released=true&per_page=2')
  await client.exchange.releases.page('doc', { include_revoked: false, cursor: 'cursor' })
  expect(fetch.mock.calls[4][0]).toContain('/releases?include_revoked=false&cursor=cursor&per_page=50')
})
