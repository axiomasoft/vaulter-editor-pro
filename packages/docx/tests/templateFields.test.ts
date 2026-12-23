import { describe, expect, it } from 'vitest'
import { escapeXmlText, renderTemplateXml } from '../src/ooxml/templateFields'

describe('templateFields', () => {
  it('escapes angle brackets and quotes so inserted text cannot create XML elements', () => {
    const xml =
      '<w:p><w:r><w:t>Акт №{number} для {client}</w:t></w:r></w:p>'
    const result = renderTemplateXml(xml, {
      number: '007',
      client: '<script>alert("x")</script> & Co',
    })

    expect(result.blocked).toBe(false)
    expect(result.xml).toContain('Акт №007')
    expect(result.xml).toContain('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt; &amp; Co')
    expect(result.xml).not.toContain('<script>')
    expect(escapeXmlText('<a>&"b"')).toBe('&lt;a&gt;&amp;&quot;b&quot;')
  })

  it('preserves leading zeros in string values like "007"', () => {
    const xml =
      '<w:p><w:r><w:t>Акт №{number} на {total}</w:t></w:r></w:p>'
    const result = renderTemplateXml(xml, {
      number: '007',
      total: '12 500,00 ₽',
    })

    expect(result.blocked).toBe(false)
    expect(result.xml).toContain('Акт №007 на 12 500,00 ₽')
    expect(result.replacedFields).toEqual(['number', 'total'])
  })

  it('assembles a complex field across multiple begin/separate/end runs', () => {
    const xml = [
      '<w:p>',
      '<w:r><w:fldChar w:fldCharType="begin"/></w:r>',
      '<w:r><w:instrText xml:space="preserve"> MERGE</w:instrText></w:r>',
      '<w:r><w:instrText xml:space="preserve">FIELD number </w:instrText></w:r>',
      '<w:r><w:fldChar w:fldCharType="separate"/></w:r>',
      '<w:r><w:t>OLD</w:t></w:r>',
      '<w:r><w:fldChar w:fldCharType="end"/></w:r>',
      '</w:p>',
    ].join('')

    const result = renderTemplateXml(xml, { number: '007' })

    expect(result.blocked).toBe(false)
    expect(result.xml).toContain('<w:t xml:space="preserve">007</w:t>')
    expect(result.xml).not.toContain('OLD')
  })

  it('blocks on unclosed field', () => {
    const xml =
      '<w:p><w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText> MERGEFIELD number </w:instrText></w:r></w:p>'
    const result = renderTemplateXml(xml, { number: '007' })

    expect(result.blocked).toBe(true)
    expect(result.diagnostics.some((d) => d.code === 'UNCLOSED_FIELD')).toBe(true)
  })

  it('blocks on duplicate separate inside a field', () => {
    const xml = [
      '<w:p>',
      '<w:r><w:fldChar w:fldCharType="begin"/></w:r>',
      '<w:r><w:instrText> MERGEFIELD number </w:instrText></w:r>',
      '<w:r><w:fldChar w:fldCharType="separate"/></w:r>',
      '<w:r><w:fldChar w:fldCharType="separate"/></w:r>',
      '<w:r><w:fldChar w:fldCharType="end"/></w:r>',
      '</w:p>',
    ].join('')

    const result = renderTemplateXml(xml, { number: '007' })

    expect(result.blocked).toBe(true)
    expect(result.diagnostics.some((d) => d.code === 'DUPLICATE_SEPARATE')).toBe(true)
  })

  it('blocks when nesting depth exceeds budget', () => {
    const xml = [
      '<w:p>',
      '<w:r><w:fldChar w:fldCharType="begin"/></w:r>',
      '<w:r><w:fldChar w:fldCharType="begin"/></w:r>',
      '<w:r><w:fldChar w:fldCharType="begin"/></w:r>',
      '<w:r><w:fldChar w:fldCharType="end"/></w:r>',
      '<w:r><w:fldChar w:fldCharType="end"/></w:r>',
      '<w:r><w:fldChar w:fldCharType="end"/></w:r>',
      '</w:p>',
    ].join('')

    const result = renderTemplateXml(xml, {}, { maxDepth: 2 })

    expect(result.blocked).toBe(true)
    expect(result.diagnostics.some((d) => d.code === 'FIELD_DEPTH_EXCEEDED')).toBe(true)
  })

  it('blocks forbidden external field commands like DDEAUTO', () => {
    const xml = [
      '<w:p>',
      '<w:r><w:fldChar w:fldCharType="begin"/></w:r>',
      '<w:r><w:instrText> DDEAUTO cmd "/c calc" </w:instrText></w:r>',
      '<w:r><w:fldChar w:fldCharType="separate"/></w:r>',
      '<w:r><w:t>cached</w:t></w:r>',
      '<w:r><w:fldChar w:fldCharType="end"/></w:r>',
      '</w:p>',
    ].join('')

    const result = renderTemplateXml(xml, {})

    expect(result.blocked).toBe(true)
    expect(result.diagnostics.some((d) => d.code === 'FORBIDDEN_FIELD_COMMAND')).toBe(true)
  })

  it('blocks when a required field is missing or empty', () => {
    const xml = '<w:p><w:r><w:t>Сумма: {total}</w:t></w:r></w:p>'
    const result = renderTemplateXml(
      xml,
      { total: '' },
      {
        manifest: {
          version: '1.0',
          fields: [{ name: 'total', type: 'money', required: true }],
        },
      },
    )

    expect(result.blocked).toBe(true)
    expect(result.diagnostics.some((d) => d.code === 'REQUIRED_FIELD_MISSING')).toBe(true)
  })
})
