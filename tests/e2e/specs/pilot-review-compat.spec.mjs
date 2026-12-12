import { expect, test } from '@playwright/test'
import { randomUUID } from 'node:crypto'
import { readFileSync } from 'node:fs'

const fixturePath = new URL('../fixtures/review-exchange-cases.json', import.meta.url)
const { mixed_review: matrix, anchor } = JSON.parse(readFileSync(fixturePath))
const headers = { 'X-E2E-User': '3', 'X-Vaulter-Review-Build': 'review-local-e2e' }
const api = () => process.env.E2E_BASE_URL + '/pilot-api/vaulter/v1'
const fixture = () => process.env.E2E_BASE_URL + '/pilot-e2e'
const review = node => `${api()}/review/documents/${node}/suggestions`
const paragraph = (blockId, text) => ({ type: 'paragraph', attrs: { blockId }, content: [{ type: 'text', text }] })
const list = items => ({
  type: 'bulletList', content: items.map(({ text, children }) => ({
    type: 'listItem', content: [paragraph('item-' + text, text), ...(children ? [list(children)] : [])],
  })),
})

async function seed(request) {
  const reply = await request.post(fixture() + '/setup', {
    data: { title: 'Pilot Review P2.4', content: { type: 'doc', content: [paragraph(anchor.block_id, anchor.text), list(matrix.seed_list)] } },
  })
  expect(reply.ok()).toBe(true)
  return (await reply.json()).node_id
}

async function open(page, node) {
  await page.goto(`${process.env.E2E_BASE_URL}/pilot-review.html?node=${node}&user=3`)
  await expect(page.getByTestId('pilot-review-status')).toHaveText('ready')
}

function rows(page) {
  return page.locator('[data-suggestion-id]')
}

function head(request, node) {
  return request.get(`${fixture()}/pilot-review/${node}/head`).then(reply => reply.json())
}

function documentList(request, node) {
  return request.get(`${api()}/documents/${node}/content`, { headers }).then(async reply => {
    if (!reply.ok()) return null
    return (await reply.json()).data.content.content.find(node => node.type === 'bulletList')
  })
}

function displayedList(editor) {
  return editor.locator('.tiptap > ul').evaluate(list => {
    function tree(list) {
      return Array.from(list.children, item => {
        const children = item.querySelector(':scope > ul')
        return { text: item.querySelector(':scope > p').textContent, ...(children ? { children: tree(children) } : {}) }
      })
    }
    return tree(list)
  })
}

async function saveOutdent(page) {
  await page.getByTestId('pilot-review-editor').locator('[data-block-id="item-B"]').click()
  const response = page.waitForResponse(r => r.url().endsWith('/suggestions') && r.request().method() === 'POST')
  await page.keyboard.press('Shift+Tab')
  const saved = await response
  expect(saved.status(), await saved.text()).toBe(201)
  expect((await saved.json()).data).toMatchObject({ kind: 'list_change', payload: { listOp: matrix.capability } })
  await expect(page.getByTestId('review-save-status')).toHaveText('saved')
}

test('opens mixed_review in a fresh context and previews both trees without writing Yjs', async ({ page, browser, request }, testInfo) => {
  const node = await seed(request)
  let capabilities
  let allowCapabilities
  const waitForCapabilities = new Promise(resolve => { allowCapabilities = resolve })
  await page.route(`**/review/documents/${node}/suggestions/capabilities`, async route => {
    await waitForCapabilities
    const reply = await route.fetch()
    capabilities = (await reply.json()).data
    await route.fulfill({ response: reply })
  })
  try {
    await page.goto(`${process.env.E2E_BASE_URL}/pilot-review.html?node=${node}`)
    await expect(page.getByTestId('outdent-item')).toBeDisabled()
  } finally {
    allowCapabilities()
  }
  await expect(page.getByTestId('outdent-item')).toBeEnabled()
  expect(capabilities.list_operations).toContain(matrix.capability)
  const before = await head(request, node)
  expect(before.head).toBeGreaterThan(0)
  await saveOutdent(page)

  const fresh = await browser.newContext()
  try {
    const reader = await fresh.newPage()
    await open(reader, node)
    const preview = reader.getByTestId('pilot-review-preview')
    const trees = {}
    for (const [mode, expected] of [['original', matrix.compatible_original], ['proposed', matrix.proposed_list]]) {
      await reader.locator(`[data-projection="${mode}"]`).click()
      trees[mode] = await displayedList(preview)
      expect(trees[mode]).toEqual(expected)
      await expect(reader.getByTestId('yjs-updates')).toHaveText('0')
      expect(await head(request, node)).toEqual(before)
    }
    await reader.locator('[data-projection="review"]').click()
    await rows(reader).locator('.vaulter-tracked-changes__accept').click()
    await expect.poll(async () => (await head(request, node)).head).toBe(before.head + 1)
    await expect.poll(() => documentList(request, node)).toMatchObject(list(matrix.proposed_list))
    await reader.reload()
    await expect(reader.getByTestId('pilot-review-status')).toHaveText('ready')
    trees.saved = await displayedList(reader.getByTestId('pilot-review-editor'))
    expect(trees.saved).toEqual(matrix.proposed_list)
    await testInfo.attach('pilot-review-trees', { body: JSON.stringify({ capabilities, trees, confirmedUpdates: 1 }), contentType: 'application/json' })
  } finally {
    await fresh.close()
  }
})

test('rejects a normal suggestion in Review and routes an AI proposal to Workspace', async ({ page, request }) => {
  const node = await seed(request)
  await open(page, node)
  const before = await head(request, node)
  await saveOutdent(page)
  await rows(page).locator('.vaulter-tracked-changes__reject').click()
  await expect.poll(async () => {
    const result = await request.get(review(node), { headers })
    return (await result.json()).data?.[0]?.state
  }).toBe('rejected')
  expect(await head(request, node)).toEqual(before)

  const reply = await request.post(`${fixture()}/pilot-review/${node}/proposal`)
  expect(reply.ok()).toBe(true)
  const proposal = await reply.json()
  expect(proposal.result).toBe('projected')
  await page.getByTestId('review-refresh').click()
  const row = rows(page).filter({ has: page.locator(`[data-proposal-id="${proposal.proposal_id}"]`) })
  await expect(row.getByRole('link', { name: 'Open in Office Workspace' })).toHaveAttribute('href', `/office/workspace?proposal_id=${proposal.proposal_id}`)
  await expect(row.locator('.vaulter-tracked-changes__accept,.vaulter-tracked-changes__reject')).toHaveCount(0)
})

test('replays legacy lift as an unwrap on the new server and displays the saved tree in N', async ({ page, request }) => {
  const node = await seed(request)
  await open(page, node)
  const caps = await request.get(review(node) + '/capabilities', { headers })
  const { draft_base: base } = (await caps.json()).data
  const id = randomUUID()
  const save = await request.post(review(node), {
    headers: { ...headers, 'Idempotency-Key': id }, data: {
      id, group_id: id, generation: base.generation, base_position: base.position, schema_version: 2,
      kind: 'list_change', target_block_id: 'item-B', payload: { listOp: matrix.legacy_saved_lift.stored_operation },
    },
  })
  expect(save.status(), await save.text()).toBe(201)
  await page.getByTestId('review-refresh').click()
  await rows(page).locator('.vaulter-tracked-changes__accept').click()
  await expect.poll(async () => {
    const tree = await documentList(request, node)
    return tree?.content.map(item => ({ paragraphs: item.content.map(p => p.content[0].text) }))
  }).toEqual(matrix.legacy_saved_lift.expected_list_items)
  await page.reload()
  const items = page.getByTestId('pilot-review-editor').locator('.tiptap > ul > li')
  await expect(items).toHaveCount(2)
  expect(await items.evaluateAll(els => els.map(item => ({
    paragraphs: Array.from(item.querySelectorAll(':scope > p'), p => p.textContent),
  })))).toEqual(matrix.legacy_saved_lift.expected_list_items)
})


test('declining a proposal leaves text intact and permits a manual change with the assistant disabled', async ({ page, request }) => {
  const node = await seed(request)
  await open(page, node)
  const before = await head(request, node)
  const endpoint = fixture() + '/pilot-review/' + node + '/proposal'
  const prepared = await request.post(endpoint)
  expect(prepared.ok()).toBe(true)
  const proposal = await prepared.json()
  await page.getByTestId('review-refresh').click()
  const row = rows(page).filter({ has: page.locator('[data-proposal-id="' + proposal.proposal_id + '"]') })
  await expect(row).toContainText('Awaiting proposal decision')
  // The host's decision handler invokes ProposalMirrorPort outside the editor.
  const reply = await request.post(endpoint, { data: { declined: true, proposal_id: proposal.proposal_id } })
  expect((await reply.json()).result).toBe('projected')
  await page.goto(process.env.E2E_BASE_URL + '/pilot-review.html?assistant=off&node=' + node + '&user=3')
  await expect(page.getByTestId('pilot-review-status')).toHaveText('ready')
  await expect(row).toContainText('Proposal declined')
  await expect(row.getByRole('link')).toHaveCount(0)
  await expect(row.locator('del')).toHaveText('15')
  await expect(row.locator('ins')).toHaveText('30')
  await expect(page.getByTestId('pilot-review-editor').locator('[data-block-id="p42"]')).toHaveText(anchor.text)
  expect(await head(request, node)).toEqual(before)
  await saveOutdent(page)
  await rows(page).locator('.vaulter-tracked-changes__accept').click()
  await expect.poll(async () => (await head(request, node)).head).toBe(before.head + 1)
  await expect.poll(() => documentList(request, node)).toMatchObject(list(matrix.proposed_list))
  await expect(row).toHaveCount(1)
})
