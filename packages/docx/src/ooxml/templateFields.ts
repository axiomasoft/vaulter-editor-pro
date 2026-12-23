export type TemplateFieldType = 'text' | 'date' | 'money' | 'seq' | 'page'

export interface TemplateFieldDeclaration {
  name: string
  type: TemplateFieldType
  format?: string
  required?: boolean
  source?: string
  editable?: boolean
}

export interface TemplateManifest {
  version: string
  fields: TemplateFieldDeclaration[]
}

export type TemplateDiagnosticCode =
  | 'UNCLOSED_FIELD'
  | 'UNEXPECTED_FIELD_END'
  | 'DUPLICATE_SEPARATE'
  | 'FIELD_DEPTH_EXCEEDED'
  | 'FORBIDDEN_FIELD_COMMAND'
  | 'UNKNOWN_FIELD_PRESERVED'
  | 'UNKNOWN_REQUIRED_FIELD'
  | 'REQUIRED_FIELD_MISSING'
  | 'PAGE_NOT_STABILIZED'

export interface TemplateDiagnostic {
  code: TemplateDiagnosticCode
  severity: 'warning' | 'error'
  field?: string
  message: string
}

export interface RenderTemplateOptions {
  manifest?: TemplateManifest
  maxDepth?: number
  paginationStabilized?: boolean
  pageNumber?: number | string
  seqCounters?: Record<string, number>
  sourceRevisions?: Record<string, string>
}

export interface RenderTemplateResult {
  xml: string
  blocked: boolean
  diagnostics: TemplateDiagnostic[]
  replacedFields: string[]
  sourceRevisions: Record<string, string>
  seqCounters: Record<string, number>
}

const DEFAULT_MAX_DEPTH = 16

const FORBIDDEN_COMMANDS = new Set([
  'DDE',
  'DDEAUTO',
  'INCLUDEPICTURE',
  'INCLUDETEXT',
  'LINK',
  'RD',
  'IMPORT',
  'DATABASE',
  'AUTOTEXT',
  'AUTOTEXTLIST',
  'GOTOBUTTON',
  'MACROBUTTON',
])

const ALLOWED_COMMANDS = new Set(['MERGEFIELD', 'DOCVARIABLE', 'SEQ', 'PAGE'])

export function escapeXmlText(value: string): string {
  return value
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&apos;')
}

function unescapeXmlText(value: string): string {
  return value
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&quot;/g, '"')
    .replace(/&apos;/g, "'")
    .replace(/&amp;/g, '&')
}

function stringifyFieldValue(raw: unknown): string {
  if (raw === null || raw === undefined) {
    return ''
  }
  if (typeof raw === 'string') {
    // Preserve leading zeros (e.g. "007") and formatting verbatim.
    return raw
  }
  if (typeof raw === 'number' || typeof raw === 'boolean') {
    return String(raw)
  }
  return ''
}

function extractInstrText(instrChunk: string): string {
  const parts: string[] = []
  const re = /<w:instrText(?:\s[^>]*)?>([\s\S]*?)<\/w:instrText>/g
  let match: RegExpExecArray | null
  while ((match = re.exec(instrChunk)) !== null) {
    parts.push(unescapeXmlText(match[1]))
  }
  return parts.join('').replace(/\s+/g, ' ').trim()
}

function extractVisibleText(displayChunk: string): string {
  const parts: string[] = []
  const re = /<w:t(?:\s[^>]*)?>([\s\S]*?)<\/w:t>/g
  let match: RegExpExecArray | null
  while ((match = re.exec(displayChunk)) !== null) {
    parts.push(match[1])
  }
  return parts.join('')
}

function replaceFirstRunText(displayChunk: string, escapedValue: string): string {
  let replaced = false
  const out = displayChunk.replace(
    /<w:t(\s[^>]*)?>([\s\S]*?)<\/w:t>/g,
    (_full, attrs: string | undefined) => {
      if (!replaced) {
        replaced = true
        const attrStr = attrs ?? ' xml:space="preserve"'
        return `<w:t${attrStr}>${escapedValue}</w:t>`
      }
      return `<w:t${attrs ?? ''}></w:t>`
    },
  )
  if (replaced) {
    return out
  }
  return `${displayChunk}<w:r><w:t xml:space="preserve">${escapedValue}</w:t></w:r>`
}

function parseFieldInstruction(instr: string): { command: string; fieldName: string } {
  const trimmed = instr.trim()
  if (trimmed === '') {
    return { command: '', fieldName: '' }
  }
  const tokens = trimmed.split(/\s+/)
  const command = (tokens[0] ?? '').toUpperCase()
  const rawName = (tokens[1] ?? '').replace(/^["']|["']$/g, '')
  return { command, fieldName: rawName }
}

interface FieldFrame {
  beginStart: number
  beginEnd: number
  separateStart: number | null
  separateEnd: number | null
}

function replacePlaceholdersInTextNodes(
  xml: string,
  data: Record<string, unknown>,
  declarationMap: Map<string, TemplateFieldDeclaration>,
  diagnostics: TemplateDiagnostic[],
  replacedFields: string[],
): string {
  return xml.replace(
    /<w:t(\s[^>]*)?>([\s\S]*?)<\/w:t>/g,
    (full, attrs: string | undefined, content: string) => {
      if (!content.includes('{')) {
        return full
      }
      const next = content.replace(/\{([a-zA-Z0-9_.-]+)\}/g, (placeholder, name: string) => {
        const decl = declarationMap.get(name)
        const hasKey = Object.prototype.hasOwnProperty.call(data, name)
        const value = hasKey ? stringifyFieldValue(data[name]) : ''

        if (!hasKey || value === '') {
          if (decl?.required) {
            diagnostics.push({
              code: 'REQUIRED_FIELD_MISSING',
              severity: 'error',
              field: name,
              message: `Required template field "${name}" is missing or empty.`,
            })
            return placeholder
          }
          diagnostics.push({
            code: 'UNKNOWN_FIELD_PRESERVED',
            severity: 'warning',
            field: name,
            message: `Template placeholder "${name}" has no value; cached placeholder preserved.`,
          })
          return placeholder
        }

        replacedFields.push(name)
        return escapeXmlText(value)
      })
      const attrStr = attrs ?? ''
      return `<w:t${attrStr}>${next}</w:t>`
    },
  )
}

/**
 * Safely evaluates OOXML complex fields (`begin`/`separate`/`end`) across multiple runs
 * and `{name}` text placeholders with strict XML escaping, bounded nesting depth,
 * and leading-zero string preservation.
 */
export function renderTemplateXml(
  xml: string,
  data: Record<string, unknown>,
  options: RenderTemplateOptions = {},
): RenderTemplateResult {
  const maxDepth = options.maxDepth ?? DEFAULT_MAX_DEPTH
  const diagnostics: TemplateDiagnostic[] = []
  const replacedFields: string[] = []
  const seqCounters: Record<string, number> = { ...(options.seqCounters ?? {}) }
  const sourceRevisions: Record<string, string> = { ...(options.sourceRevisions ?? {}) }

  const declarationMap = new Map<string, TemplateFieldDeclaration>()
  if (options.manifest) {
    for (const field of options.manifest.fields) {
      declarationMap.set(field.name, field)
    }
  }

  const fldCharRegex = /<w:fldChar\b[^>]*\bw:fldCharType="(begin|separate|end)"[^>]*\/?>/g
  const stack: FieldFrame[] = []
  const replacements: Array<{ start: number; end: number; replacement: string }> = []

  let match: RegExpExecArray | null
  while ((match = fldCharRegex.exec(xml)) !== null) {
    const type = match[1]
    const tokenStart = match.index
    const tokenEnd = match.index + match[0].length

    if (type === 'begin') {
      if (stack.length + 1 > maxDepth) {
        diagnostics.push({
          code: 'FIELD_DEPTH_EXCEEDED',
          severity: 'error',
          message: `Field nesting depth exceeded budget of ${maxDepth}.`,
        })
        return {
          xml,
          blocked: true,
          diagnostics,
          replacedFields,
          sourceRevisions,
          seqCounters,
        }
      }
      stack.push({
        beginStart: tokenStart,
        beginEnd: tokenEnd,
        separateStart: null,
        separateEnd: null,
      })
      continue
    }

    if (type === 'separate') {
      const top = stack[stack.length - 1]
      if (!top) {
        diagnostics.push({
          code: 'UNEXPECTED_FIELD_END',
          severity: 'error',
          message: 'Encountered fldChar "separate" outside of an open field.',
        })
        continue
      }
      if (top.separateStart !== null) {
        diagnostics.push({
          code: 'DUPLICATE_SEPARATE',
          severity: 'error',
          message: 'Encountered duplicate fldChar "separate" inside a single field.',
        })
        continue
      }
      top.separateStart = tokenStart
      top.separateEnd = tokenEnd
      continue
    }

    if (type === 'end') {
      const top = stack.pop()
      if (!top) {
        diagnostics.push({
          code: 'UNEXPECTED_FIELD_END',
          severity: 'error',
          message: 'Encountered fldChar "end" without a matching "begin".',
        })
        continue
      }

      // Only evaluate top-level completed fields directly into replacement list
      // to keep nested marker spans consistent.
      if (stack.length > 0) {
        continue
      }

      const instrChunk =
        top.separateStart !== null
          ? xml.slice(top.beginEnd, top.separateStart)
          : xml.slice(top.beginEnd, tokenStart)
      const displayChunk =
        top.separateEnd !== null ? xml.slice(top.separateEnd, tokenStart) : ''
      const instr = extractInstrText(instrChunk)
      const { command, fieldName } = parseFieldInstruction(instr)
      const decl = fieldName ? declarationMap.get(fieldName) : undefined

      if (FORBIDDEN_COMMANDS.has(command)) {
        diagnostics.push({
          code: 'FORBIDDEN_FIELD_COMMAND',
          severity: 'error',
          field: fieldName || command,
          message: `Forbidden field command "${command}" is rejected.`,
        })
        continue
      }

      if (!ALLOWED_COMMANDS.has(command)) {
        diagnostics.push({
          code: decl?.required ? 'UNKNOWN_REQUIRED_FIELD' : 'UNKNOWN_FIELD_PRESERVED',
          severity: decl?.required ? 'error' : 'warning',
          field: fieldName || command,
          message: `Unsupported field command "${command || 'UNKNOWN'}".`,
        })
        continue
      }

      let resolvedValue: string | null = null

      if (command === 'PAGE') {
        if (options.paginationStabilized && options.pageNumber !== undefined) {
          resolvedValue = stringifyFieldValue(options.pageNumber)
          replacedFields.push('PAGE')
        } else {
          diagnostics.push({
            code: 'PAGE_NOT_STABILIZED',
            severity: 'warning',
            field: 'PAGE',
            message: 'PAGE field preserved with cached value until pagination is stabilized.',
          })
          continue
        }
      } else if (command === 'SEQ') {
        const seqKey = fieldName || 'default'
        const nextNum = (seqCounters[seqKey] ?? 0) + 1
        seqCounters[seqKey] = nextNum
        resolvedValue = String(nextNum)
        replacedFields.push(`SEQ:${seqKey}`)
      } else {
        const hasKey = Object.prototype.hasOwnProperty.call(data, fieldName)
        const val = hasKey ? stringifyFieldValue(data[fieldName]) : ''
        if (!hasKey || val === '') {
          if (decl?.required) {
            diagnostics.push({
              code: 'REQUIRED_FIELD_MISSING',
              severity: 'error',
              field: fieldName,
              message: `Required template field "${fieldName}" is missing or empty.`,
            })
          } else {
            diagnostics.push({
              code: 'UNKNOWN_FIELD_PRESERVED',
              severity: 'warning',
              field: fieldName,
              message: `Field "${fieldName}" has no value; cached text "${unescapeXmlText(extractVisibleText(displayChunk))}" preserved.`,
            })
          }
          continue
        }
        resolvedValue = val
        replacedFields.push(fieldName)
      }

      if (resolvedValue !== null && top.separateEnd !== null) {
        const escaped = escapeXmlText(resolvedValue)
        const updatedDisplay = replaceFirstRunText(displayChunk, escaped)
        replacements.push({
          start: top.separateEnd,
          end: tokenStart,
          replacement: updatedDisplay,
        })
      }
    }
  }

  if (stack.length > 0) {
    diagnostics.push({
      code: 'UNCLOSED_FIELD',
      severity: 'error',
      message: `Template contains ${stack.length} unclosed field(s).`,
    })
  }

  // Apply replacements from end to start so offsets remain valid.
  let outXml = xml
  for (let i = replacements.length - 1; i >= 0; i--) {
    const r = replacements[i]
    outXml = outXml.slice(0, r.start) + r.replacement + outXml.slice(r.end)
  }

  // Also replace `{name}` placeholders in text nodes.
  outXml = replacePlaceholdersInTextNodes(
    outXml,
    data,
    declarationMap,
    diagnostics,
    replacedFields,
  )

  const blocked = diagnostics.some((d) => d.severity === 'error')
  return {
    xml: blocked ? xml : outXml,
    blocked,
    diagnostics,
    replacedFields,
    sourceRevisions,
    seqCounters,
  }
}
