// Manual profiling only. Each size/density pair runs in its own Node process.
import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { Schema } from '@tiptap/pm/model'
import { exportDocx, importDocx, fromIntermediate } from '@vaulter/editor-pro-docx/node'
import { computeStructuralDiff } from '../packages/vue/src/compare/structuralDiff.ts'

const block = { attrs: { blockId: { default: null } }, group: 'block' }
const schema = new Schema({ nodes: {
  doc: { content: 'block+' },
  text: { group: 'inline' },
  paragraph: { ...block, content: 'inline*' },
  image: { inline: true, group: 'inline', attrs: { src: {} } },
  table: { ...block, content: 'tableRow+' },
  tableRow: { content: 'tableCell+' },
  tableCell: { content: 'paragraph+' },
} })
const pixel = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='

function corpus(count, density) {
  const content = Array.from({ length: count }, (_, i) => {
    const attrs = { blockId: 'block-' + i }
    const text = i % 3 === 0 ? 'Проверить бюджет 📊' : 'Item ' + createHash('sha256').update(String(i)).digest('hex')
    const paragraph = { type: 'paragraph', attrs, content: [{ type: 'text', text }] }
    if (i % 20 === 2) paragraph.content.push({ type: 'image', attrs: { src: pixel } })
    if (i % 20 !== 1) return paragraph
    return { type: 'table', attrs: { blockId: 'table-' + i }, content: [
      { type: 'tableRow', content: [{ type: 'tableCell', content: [paragraph] }] },
    ] }
  })
  const before = { type: 'doc', content }
  const after = structuredClone(before)
  const indices = content.flatMap((item, i) => item.type === 'paragraph' ? [i] : [])
  const edits = Math.max(1, Math.round(indices.length * density / 100))
  const changed = []
  for (let j = 0; j < edits; j++) {
    const index = indices[Math.floor((j + 0.5) * indices.length / edits)]
    after.content[index].content[0].text += ' changed'
    changed.push(index)
  }
  return { before, after, changed, paragraphs: indices.length }
}

async function sample({ before, after, changed }) {
  const start = performance.now()
  const a = schema.nodeFromJSON(before)
  const b = schema.nodeFromJSON(after)
  let first = null
  const diff = computeStructuralDiff(a, b, () => { first = performance.now() })
  const compared = performance.now()
  assert.notEqual(first, null)
  const locations = new Set(diff.inlineSpans.map(span => b.resolve(span.fromB).index(0)))
  assert.deepEqual([...locations], changed, 'The edit locations changed')
  assert.ok(diff.alignments.every(item => item.kind === 'matched' && !item.moved))
  const render = performance.now()
  const output = await exportDocx(after, { profile: 'discussions', throwOnBlocked: true })
  const rendered = performance.now()
  const loaded = await importDocx(output.binary, { profile: 'discussions', throwOnBlocked: true })
  const roundtrip = fromIntermediate(loaded.model)
  const imported = performance.now()
  assert.equal(loaded.blocked, false)
  const indices = roundtrip.document.content.flatMap((item, i) =>
    item.type === 'paragraph' && item.content?.some(run => run.text?.includes(' changed')) ? [i] : [])
  assert.deepEqual(indices, changed, 'The DOCX round trip moved or lost an edit')
  return {
    compare_ms: compared - start,
    first_change_ms: first - start,
    render_ms: rendered - render,
    import_ms: imported - rendered,
  }
}

function p95(values) {
  const sorted = values.slice().sort((a, b) => a - b)
  return sorted.length ? sorted[Math.ceil(sorted.length * 0.95) - 1] : null
}

const iterations = Number(process.env.OFFICE_SAMPLES ?? 20)
assert.ok(Number.isInteger(iterations) && iterations > 0)
if (process.argv[2] === '--sample') {
  const blocks = Number(process.argv[3])
  const percent = Number(process.argv[4])
  const fixture = corpus(blocks, percent)
  await sample(fixture)
  const rows = []
  for (let i = 0; i < iterations; i++) rows.push(await sample(fixture))
  const summary = Object.fromEntries(Object.keys(rows[0]).map(key => [key, p95(rows.map(row => row[key]))]))
  console.log(JSON.stringify({
    node: process.version, blocks, percent, paragraphs: fixture.paragraphs, changed: fixture.changed.length,
    iterations, p95: summary, peak_rss_kib: process.resourceUsage().maxRSS,
  }))
} else {
  const queue = process.env.OFFICE_CLAIMS
    ? readFileSync(process.env.OFFICE_CLAIMS, 'utf8').trim().split('\n').filter(Boolean).map(row => JSON.parse(row))
    : []
  for (const blocks of [50, 500, 2000]) {
    for (const percent of [1, 30]) {
      const result = spawnSync(process.execPath, [
        '--max-old-space-size=512', fileURLToPath(import.meta.url), '--sample', String(blocks), String(percent),
      ], { encoding: 'utf8', timeout: 600_000 })
      if (result.error) throw result.error
      assert.equal(result.status, 0, result.stderr)
      const row = JSON.parse(result.stdout)
      const claims = queue.filter(item => item.blocks === blocks && item.percent === percent
        && Number.isFinite(item.age_at_claim_ms) && item.age_at_claim_ms >= 0)
      row.p95.queue_ms = p95(claims.map(item => item.age_at_claim_ms))
      row.queue_samples = claims.length
      console.log(JSON.stringify(row))
    }
  }
}
