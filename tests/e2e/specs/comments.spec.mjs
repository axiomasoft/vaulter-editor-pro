import { expect, test } from '@playwright/test'

test.describe('COMMENTS', () => {
  test('2 browser contexts: create, reply, live overlayEvents, reanchor under edits, resolve', async ({ browser }) => {
    const baseUrl = process.env.E2E_BASE_URL
    const setupRes = await fetch(`${baseUrl}/e2e/setup`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ title: 'Comments E2E' }),
    })
    if (!setupRes.ok) {
      throw new Error(`setup failed (${setupRes.status}): ${await setupRes.text()}`)
    }
    const { node_id: nodeId } = await setupRes.json()

    const ctxA = await browser.newContext()
    const ctxB = await browser.newContext()
    const pageA = await ctxA.newPage()
    const pageB = await ctxB.newPage()

    try {
      await Promise.all([
        pageA.goto(`${baseUrl}/?mode=comments&node=${nodeId}&user=1`),
        pageB.goto(`${baseUrl}/?mode=comments&node=${nodeId}&user=3`),
      ])

      await expect(pageA.locator('[data-testid="collab-status"]')).toHaveAttribute('data-status', 'connected:writable')
      await expect(pageB.locator('[data-testid="collab-status"]')).toHaveAttribute('data-status', 'connected:writable')

      const initialOverlayCountB = Number(await pageB.locator('[data-testid="overlay-events-count"]').textContent())

      // Context A selects phrase and creates anchored comment
      await pageA.locator('[data-testid="select-target-phrase"]').click()
      await pageA.locator('.vaulter-range-comments__create-input').fill('Check target wording')
      await pageA.locator('[data-testid="create-comment-form"] [data-action="create"]').click()

      await expect(pageA.locator('.vaulter-range-comments__thread')).toContainText('Check target wording')

      // Context B receives live overlayEvents over Hub WebSocket without reload
      await expect
        .poll(async () => Number(await pageB.locator('[data-testid="overlay-events-count"]').textContent()))
        .toBeGreaterThan(initialOverlayCountB)
      await expect(pageB.locator('.vaulter-range-comments__thread')).toContainText('Check target wording')

      // Context B replies; Context A receives live overlayEvents
      const initialOverlayCountA = Number(await pageA.locator('[data-testid="overlay-events-count"]').textContent())
      await pageB.locator('.vaulter-range-comments__reply-input').fill('Agreed, updated')
      await pageB.locator('.vaulter-range-comments__reply-form [data-action="reply"]').click()

      await expect
        .poll(async () => Number(await pageA.locator('[data-testid="overlay-events-count"]').textContent()))
        .toBeGreaterThan(initialOverlayCountA)
      await expect(pageA.locator('.vaulter-range-comments__reply')).toContainText('Agreed, updated')

      // Context B edits document BEFORE the anchored range; Yjs CRDT syncs and anchor stays valid
      await pageB.locator('[data-testid="prepend-prefix"]').click()
      await expect(pageA.locator('[data-testid="collab-editor"]')).toContainText('Prefix added by peer')

      // Context A reanchors onto second paragraph
      await pageA.locator('.vaulter-range-comments__body').first().click()
      await pageA.locator('[data-testid="select-second-paragraph"]').click()
      await pageA.locator('[data-testid="confirm-reanchor"]').click()
      await expect(pageA.locator('.vaulter-range-comments__quote')).toHaveText('Second paragraph')

      // Context A resolves thread; Context B reflects resolved state live
      await pageA.locator('[data-action="resolve"]').first().click()
      await expect(pageA.locator('.vaulter-range-comments__thread').first()).toHaveAttribute('data-resolved', 'true')
      await expect(pageB.locator('.vaulter-range-comments__thread').first()).toHaveAttribute('data-resolved', 'true')

      // Verify PostgreSQL persistence via REST API
      const commentsRes = await fetch(`${baseUrl}/api/vaulter/v1/review/nodes/${nodeId}/comments`, {
        headers: { Accept: 'application/json', 'X-E2E-User': '1' },
      })
      expect(commentsRes.ok).toBe(true)
      const commentsJson = await commentsRes.json()
      expect(commentsJson.data.length).toBeGreaterThanOrEqual(1)
      expect(commentsJson.data[0].resolved_at).not.toBeNull()
    } finally {
      await Promise.all([
        pageA.goto('about:blank').catch(() => {}),
        pageB.goto('about:blank').catch(() => {}),
      ])
      await Promise.all([ctxA.close().catch(() => {}), ctxB.close().catch(() => {})])
    }
  })
})

test('removing a Unicode quote does not move it to the identical paragraph until its author chooses', async ({ browser }) => {
  const base = process.env.E2E_BASE_URL
  const setup = await fetch(base + '/e2e/setup', {
    method: 'POST', headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ content: { type: 'doc', content: ['blk_1', 'blk_2'].map(blockId => ({
      type: 'paragraph', attrs: { blockId }, content: [{ type: 'text', text: 'Team 👩‍💻 review' }],
    })) } }),
  })
  expect(setup.ok).toBe(true)
  const { node_id: id } = await setup.json()
  const author = await browser.newPage()
  const peer = await browser.newPage()
  try {
    await Promise.all([author, peer].map(async (page, index) => {
      await page.goto(base + '/?mode=comments&node=' + id + '&user=' + (index ? 3 : 1))
      await expect(page.getByTestId('collab-status')).toHaveAttribute('data-status', 'connected:writable')
      await expect(page.getByTestId('collab-editor')).toContainText('Team 👩‍💻 review')
    }))
    await author.getByTestId('select-unicode').click()
    await author.locator('.vaulter-range-comments__create-input').fill('Review the role')
    await author.locator('[data-action=create]').press('Enter')
    const thread = author.locator('.vaulter-range-comments__thread')
    await expect(thread).toHaveAttribute('data-actuality', 'current')
    await peer.getByTestId('select-unicode').click()
    await peer.getByTestId('delete-selection').click()
    await expect(thread).toHaveAttribute('data-actuality', 'detached')
    await expect(thread.locator('blockquote')).toHaveText('👩‍💻')
    await thread.locator('[data-action=reanchor]').press('Enter')
    await expect(author.getByTestId('confirm-reanchor')).toBeDisabled()
    await author.getByTestId('select-unicode-peer').click()
    await author.getByTestId('confirm-reanchor').press('Enter')
    await expect(thread).toHaveAttribute('data-actuality', 'current')
    const response = await fetch(base + '/api/vaulter/v1/review/nodes/' + id + '/comments', {
      headers: { Accept: 'application/json', 'X-E2E-User': '1' },
    })
    expect((await response.json()).data[0].anchor).toMatchObject({ block_id: 'blk_2', quote_text: '👩‍💻' })
  } finally {
    await Promise.all([author.close(), peer.close()])
  }
})
