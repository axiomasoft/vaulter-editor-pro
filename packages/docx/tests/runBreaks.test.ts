import { describe, expect, it } from 'vitest'
import { strToU8, unzipSync, zipSync } from 'fflate'
import { exportDocx, importDocx } from '../src/node'

describe('run tab and carriage return', () => {
  it('keeps a tab and a carriage return inside a run', async () => {
    const ns = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main'
    const blank = await exportDocx({ type: 'doc', content: [{ type: 'paragraph' }] })
    const entries = unzipSync(blank.binary!)
    entries['word/document.xml'] = strToU8(
      `<w:document xmlns:w="${ns}"><w:body><w:p><w:r>` +
        '<w:t>A</w:t><w:tab/><w:t>B</w:t><w:cr/><w:t>C</w:t>' +
        '</w:r></w:p></w:body></w:document>',
    )

    const imported = await importDocx(zipSync(entries), { profile: 'standard' })
    const paragraph = imported.model.sections[0]?.blocks.find((block) => block.type === 'paragraph')
    expect(paragraph?.type).toBe('paragraph')
    if (paragraph?.type !== 'paragraph') return
    expect(paragraph.inlines.map((inline) => (
      inline.type === 'text' ? inline.text : inline.type
    ))).toEqual(['A', '\t', 'B', 'hardBreak', 'C'])
  })
})
