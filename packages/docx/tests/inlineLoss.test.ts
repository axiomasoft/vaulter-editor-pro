import { expect, it } from 'vitest'
import { strToU8, unzipSync, zipSync } from 'fflate'
import { exportDocx, importDocx } from '../src/node'

it('P1 DOCX-01 preserves inline content and reports flattened and dropped elements', async () => {
  const blank = await exportDocx({ type: 'doc', content: [{ type: 'paragraph' }] })
  const entries = unzipSync(blank.binary!)
  entries['word/document.xml'] = strToU8(`
    <w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"
      xmlns:m="http://schemas.openxmlformats.org/officeDocument/2006/math"
      xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006">
      <w:body><w:p>
        <w:fldSimple w:instr="PAGE"><w:r><w:t>42</w:t></w:r></w:fldSimple>
        <w:moveFromRangeStart w:id="1"/>
        <w:moveFrom w:id="2"><w:r><w:delText>old</w:delText></w:r></w:moveFrom>
        <w:moveFromRangeEnd w:id="1"/>
        <w:moveTo w:id="3" w:author="Jo" w:date="2025-01-01T00:00:00Z">
          <w:hyperlink w:anchor="dest"><w:r><w:t>moved</w:t></w:r><w:unknownLink/></w:hyperlink>
          <w:unknownRevision/>
        </w:moveTo>
        <m:oMath><m:r><m:t>x</m:t></m:r><m:r><m:t>+1</m:t></m:r></m:oMath>
        <mc:AlternateContent>
          <mc:Choice Requires="w"><w:r><w:t>skip</w:t></w:r></mc:Choice>
          <mc:Fallback><w:r><w:t>host</w:t><w:pict><w:txbxContent>
            <w:p><w:r><w:t>box</w:t></w:r></w:p>
          </w:txbxContent></w:pict></w:r></mc:Fallback>
        </mc:AlternateContent>
        <w:r><w:instrText>PAGE</w:instrText><w:noBreakHyphen/><w:softHyphen/>
          <mc:AlternateContent><mc:Choice Requires="w"><w:sym w:char="2605"/></mc:Choice></mc:AlternateContent>
          <w:sym w:char="12xy"/><w:unknownRun/>
        </w:r>
        <w:unknownCustomInline/>
      </w:p></w:body>
    </w:document>`)
  const binary = zipSync(entries)
  for (const profile of ['revisions', 'standard'] as const) {
    const { model, report } = await importDocx(binary, { profile })
    const paragraphs = model.sections[0]!.blocks.filter((block) => block.type === 'paragraph')
    const texts = paragraphs.map((p) => p.inlines.filter((inline) => inline.type === 'text'))
    expect(texts.map((runs) => runs.map((run) => run.text).join(''))).toEqual([
      profile === 'revisions' ? '42oldmovedx+1host\u2011\u00AD★' : '42oldx+1host\u2011\u00AD★', 'box',
    ])
    if (profile === 'revisions') {
      expect(texts[0]![1]?.revision?.kind).toBe('delete')
      expect(texts[0]![2]?.revision).toMatchObject({ kind: 'insert', author: 'Jo', date: '2025-01-01T00:00:00Z' })
    } else {
      expect(texts[0]![1]?.revision).toBeFalsy()
    }
    for (const [feature, code] of [
      ['w:fldSimple', 'FIELD_FLATTENED'], ['w:instrText', 'FIELD_FLATTENED'],
      ['m:oMath', 'MATH_FLATTENED'], ['w:txbxContent', 'TEXTBOX_EXTRACTED'],
    ]) {
      expect(report.diagnostics).toContainEqual(expect.objectContaining({ feature, code, action: 'degraded' }))
    }
    expect(report.diagnostics.filter((d) => d.code === 'UNSUPPORTED_INLINE_ELEMENT')
      .map((d) => [d.feature, d.action])).toEqual([
      ...(profile === 'revisions' ? [['w:unknownLink', 'dropped'], ['w:unknownRevision', 'dropped']] : []),
      ['w:sym', 'dropped'], ['w:unknownRun', 'dropped'], ['w:unknownCustomInline', 'dropped'],
    ])
  }
})
