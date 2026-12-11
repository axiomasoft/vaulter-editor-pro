import { describe, expect, it } from 'vitest'
import { exportDocx, importDocx, nodeZipReader } from '../src/node'
import type { TipTapDoc } from '../src/model/types'
import { toIntermediate } from '../src/tiptap/adapter'

describe('frozen embedded workbook references', () => {
  it('replaces workbook link marks and workbookReference inline nodes with frozen snapshot text and emits diagnostics', async () => {
    const doc: TipTapDoc = {
      type: 'doc',
      content: [
        {
          type: 'paragraph',
          attrs: { blockId: 'blk_ref_1' },
          content: [
            { type: 'text', text: 'Revenue: ' },
            {
              type: 'text',
              text: 'Loading sheet...',
              marks: [
                { type: 'bold' },
                { type: 'link', attrs: { href: 'vaulter://sheets/wb_1?cell=Summary!B4' } },
              ],
            },
            { type: 'text', text: ' | Margin: ' },
            {
              type: 'workbookReference',
              attrs: { sourceKey: 'sheets:wb_1:Summary!C4', label: '[Margin]' },
            },
          ],
        },
      ],
    }

    const resolvedSources = {
      'vaulter://sheets/wb_1?cell=Summary!B4': {
        displayText: '$42,000',
        sourceNodeId: 'wb_1',
        sourceRevisionId: 'rev_9',
        valueSha256: 'a'.repeat(64),
      },
      'sheets:wb_1:Summary!C4': {
        displayText: '18.5%',
        sourceNodeId: 'wb_1',
        sourceRevisionId: 'rev_9',
        valueSha256: 'b'.repeat(64),
      },
    }

    const intermediate = toIntermediate(doc, { resolvedSources })
    const frozenDiagnostics = intermediate.diagnostics.filter((d) => d.code === 'WORKBOOK_REF_FROZEN_SNAPSHOT')
    expect(frozenDiagnostics).toHaveLength(2)
    expect(frozenDiagnostics[0].severity).toBe('info')
    expect(frozenDiagnostics[0].action).toBe('projected')

    const exported = await exportDocx(doc, {
      profile: 'discussions',
      resolvedSources,
    })
    expect(exported.blocked).toBe(false)
    expect(exported.binary).not.toBeNull()

    const imported = await importDocx(exported.binary!, { profile: 'discussions', zipReader: nodeZipReader })
    const textRuns = imported.model.sections.flatMap((s) =>
      s.blocks.flatMap((b) => (b.type === 'paragraph' ? b.inlines : [])),
    )
    const text = textRuns
      .filter((n): n is Extract<typeof n, { type: 'text' }> => n.type === 'text')
      .map((n) => n.text)
      .join('')
    expect(text).toContain('$42,000')
    expect(text).toContain('18.5%')
    expect(text).not.toContain('Loading sheet...')
  })
})
