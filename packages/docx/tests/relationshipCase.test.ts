import { unzipSync, zipSync } from 'fflate'
import { expect, it } from 'vitest'
import { CORPUS_D1 } from '../../../tests/corpus/docx/corpus'
import { exportDocx, importDocx } from '../src/node'

it('resolves document hyperlinks when the relationships extension is uppercase', async () => {
  const exported = await exportDocx(CORPUS_D1.document)
  const entries = unzipSync(exported.binary!)
  const canonical = await importDocx(exported.binary!)
  entries['word/_rels/document.xml.RELS'] = entries['word/_rels/document.xml.rels']
  delete entries['word/_rels/document.xml.rels']

  const imported = await importDocx(zipSync(entries))
  expect(imported.model).toEqual(canonical.model)
})
