import { expect, test } from '@playwright/test'

const user = id => ({ 'X-E2E-User': String(id), 'Accept': 'application/json' })
const text = value => ({
  type: 'doc',
  content: [{ type: 'paragraph', attrs: { blockId: 'income' }, content: [{ type: 'text', text: value }] }],
})

async function fixture(request) {
  const base = process.env.E2E_BASE_URL
  const post = async (path, data) => {
    const response = await request.post(base + '/e2e/' + path, { headers: user(1), data })
    expect(response.status(), path).toBe(200)
    return response.json()
  }
  const { node_id: node, first_revision_id: assigned } = await post('setup', { content: text('Annual estimate 35') })
  const { id } = await post('inbox', { node, revision: assigned })
  const { revision_id: draft } = await post('document/' + node + '/revision', { content: text('Unapproved draft 72') })
  expect(draft).not.toBe(assigned)
  return {
    node, assigned, draft, id,
    inbox: base + '/e2e/inbox',
    url: base + '/e2e/inbox/' + id,
    link: base + '/?mode=inbox&user=2&assignment=' + id,
    delegate: () => post('inbox/' + id + '/delegate', {}),
    revoke: () => post('inbox/' + id + '/revoke', {}),
  }
}

test('notification opens A, compares with working B and approves only A', async ({ request, page }) => {
  const f = await fixture(request)
  const direct = process.env.E2E_BASE_URL + '/api/vaulter/v1/review/documents/' + f.node
  expect((await request.get(direct + '/approvals', { headers: user(2) })).status()).toBe(403)
  for (const path of ['/revisions/' + f.assigned + '/approvals', '/approvals/' + f.id + '/outcome']) {
    expect((await request.post(direct + path, { headers: user(1), data: {} })).status()).toBe(403)
  }
  const premature = await request.post(f.url + '/vote', { headers: user(2), data: { revision: f.assigned } })
  expect(premature.status()).toBe(409)
  await page.goto(f.link)
  await expect(page.getByRole('heading', { name: 'Assigned revision ' + f.assigned })).toBeVisible()
  await expect(page.locator('[data-pane="base"]')).toHaveText('Annual estimate 35')
  await expect(page.locator('[data-pane="target"]')).toContainText('Unapproved draft 72')
  await expect(page.getByText('Working draft', { exact: false })).toBeVisible()
  const vote = page.getByRole('button', { name: 'Approve revision ' + f.assigned })
  await expect(vote).toBeDisabled()
  await page.getByRole('button', { name: 'Inline' }).click()
  await expect(page.locator('[data-pane="base"]')).toHaveCount(0)
  await page.getByRole('button', { name: 'Side-by-side' }).click()
  await expect(page.locator('[data-pane="base"]')).toHaveText('Annual estimate 35', { timeout: 3000 })
  await page.getByRole('checkbox', { name: 'I reviewed revision ' + f.assigned }).check()
  const basis = await (await request.get(f.url, { headers: user(2) })).json()
  const mismatched = await request.post(f.url + '/vote', { headers: user(2), data: { revision: f.draft, proof: basis.proof } })
  expect(mismatched.status()).toBe(409)
  await vote.click()
  await expect(page.getByRole('status')).toHaveText('Approved revision ' + f.assigned)
  await expect(page.getByRole('link', { name: 'Review revision ' + f.assigned })).toHaveCount(0)
  const state = await (await request.get(process.env.E2E_BASE_URL + '/e2e/document/' + f.node + '/state')).json()
  expect(state.current_revision_id).toBe(f.draft)
  expect(state.content.content[0].content[0].text).toBe('Unapproved draft 72')
  const result = await (await request.get(f.url + '/receipt', { headers: user(1) })).json()
  expect(result).toEqual({ revision: f.assigned, state: 'approved', voter: '2', version: 2 })
})

for (const action of ['delegate', 'revoke']) {
  test('refreshes the inbox and removes stale content after ' + action, async ({ request, page }) => {
    const f = await fixture(request)
    await page.goto(f.link)
    await page.getByRole('checkbox').check()
    await f[action]()
    const response = page.waitForResponse(f.url + '/vote')
    await page.getByRole('button', { name: 'Approve revision ' + f.assigned }).click()
    expect((await response).status()).toBe(404)
    await expect(page.getByRole('status')).toHaveText('Assignment unavailable')
    await expect(page.locator('[data-pane], a[href*="' + f.id + '"], input')).toHaveCount(0)
    await expect(page.locator('body')).not.toContainText('Annual estimate')
    const old = await request.get(f.url, { headers: user(2) })
    expect(old.status()).toBe(404)
    expect(await old.json()).toEqual({ error: 'unavailable' })
    expect(await (await request.get(f.inbox, { headers: user(2) })).json()).not.toContainEqual({ id: f.id, revision: f.assigned })
    if (action === 'delegate') {
      await page.goto(process.env.E2E_BASE_URL + '/?mode=inbox&user=3')
      await page.getByRole('link', { name: 'Review revision ' + f.assigned }).click()
      await expect(page.locator('[data-pane="base"]')).toHaveText('Annual estimate 35')
      await page.getByRole('checkbox').check()
      await page.getByRole('button', { name: 'Approve revision ' + f.assigned }).click()
      await expect(page.getByRole('status')).toHaveText('Approved revision ' + f.assigned)
    }
    const result = await (await request.get(f.url + '/receipt', { headers: user(1) })).json()
    expect(result).toEqual(action === 'delegate'
      ? { revision: f.assigned, state: 'approved', voter: '3', version: 3 }
      : { revision: f.assigned, state: 'pending', voter: null, version: 1 })
  })
}

test('restoring focus refreshes the assignment before another vote', async ({ request, page }) => {
  const f = await fixture(request)
  await page.goto(f.link)
  await page.getByRole('checkbox').check()
  await f.delegate()
  await page.evaluate(() => window.dispatchEvent(new Event('focus')))
  await expect(page.getByRole('status')).toHaveText('Assignment unavailable')
  await expect(page.locator('[data-pane], a[href*="' + f.id + '"], input')).toHaveCount(0)
})

test('changing the working draft after comparison requires a new preview', async ({ request, page }) => {
  const f = await fixture(request)
  await page.goto(f.link)
  await page.getByRole('checkbox').check()
  const changed = await request.post(process.env.E2E_BASE_URL + '/e2e/document/' + f.node + '/revision', {
    headers: user(1), data: { content: text('Late edit 90') },
  })
  expect(changed.ok()).toBe(true)
  await page.getByRole('button', { name: 'Approve revision ' + f.assigned }).click()
  await expect(page.getByRole('status')).toHaveText('Comparison changed. Reopen the assignment.')
  await page.getByRole('link', { name: 'Review revision ' + f.assigned }).click()
  const target = page.locator('[data-pane="target"]')
  await expect(target.locator('[data-diff-kind="delete"]').first()).toHaveCSS('text-decoration-line', 'line-through')
  expect(await target.evaluate(el => {
    const draft = el.cloneNode(true)
    draft.querySelectorAll('[data-diff-kind="delete"]').forEach(node => node.remove())
    return draft.textContent
  })).toBe('Late edit 90')
  await expect(page.getByRole('checkbox')).not.toBeChecked()
})

test('losing a committed response leaves the decision unconfirmed without retry', async ({ request, page }) => {
  const f = await fixture(request)
  await page.goto(f.link)
  await page.getByRole('checkbox').check()
  let deliveries = 0
  await page.route(f.url + '/vote', async route => {
    deliveries++
    const response = await route.fetch()
    expect(response.ok()).toBe(true)
    await route.abort()
  })
  await page.getByRole('button', { name: 'Approve revision ' + f.assigned }).click()
  await expect(page.getByRole('status')).toContainText('Decision unconfirmed')
  await expect(page.getByRole('link', { name: 'Review revision ' + f.assigned })).toHaveCount(0)
  expect(await (await request.get(f.url + '/receipt', { headers: user(1) })).json())
    .toEqual({ revision: f.assigned, state: 'approved', voter: '2', version: 2 })
  expect(deliveries).toBe(1)
})
