import type {
  IntermediateBlock,
  IntermediateDocument,
  IntermediateInline,
  LossReport,
} from './model/types'
import { resolveEffectiveSectionHeadersFooters } from './ooxml/importer'

export interface SemanticTableSummary {
  rows: number
  cols: number
  gridColsDxa: number[]
  headerRows: number
  borders?: unknown
  margins?: unknown
  cells: Array<{
    text: string
    colspan: number
    rowspan: number
    bold: boolean
    links: string[]
    backgroundHex: string | null
    verticalAlign: string | null
    borders?: unknown
    margins?: unknown
  }>
}

export interface SemanticReport {
  sections: Array<{
    id: string
    firstPageVariant: boolean
    explicitHeadersFooters: Record<string, string | undefined>
    effectiveHeadersFooters: Record<string, string | undefined>
  }>
  explicitPageBreaks: number
  tables: SemanticTableSummary[]
  paragraphs: string[]
  headings: Array<{ level: number; text: string }>
  lists: Array<{ kind: 'bullet' | 'ordered'; level: number; start: number; format?: string; text: string }>
  images: Array<{ alt: string | null; widthPx?: number | null; heightPx?: number | null; crop?: unknown }>
  footnotes: Array<{ id: number; text: string }>
  endnotes: Array<{ id: number; text: string }>
  bookmarks: Array<{ id: string; name?: string }>
  blockquotes: number
  codeBlocks: Array<{ language: string | null; text: string }>
  discussions: Array<{
    id: string
    anchorState: string
    resolved: boolean
    comments: Array<{
      author: string
      text: string
      isReply: boolean
    }>
  }>
  revisions: {
    insertions: Array<{ text: string; author: string; groupId: string | null }>
    deletions: Array<{ text: string; author: string; groupId: string | null }>
    replacementGroups: Array<{ groupId: string; deletionRevisionId: string; insertionRevisionId: string }>
    formattingRevisions: number
    blockJoinDeletions: number
  }
  lossReport?: {
    profile: string
    blocked: boolean
    diagnosticCodes: string[]
  }
}

function inlinePlainText(inlines: readonly IntermediateInline[]): string {
  return inlines
    .map((i) => (i.type === 'text' ? i.text : i.type === 'hardBreak' ? '\n' : ''))
    .join('')
}

export function extractSemanticSummary(
  model: IntermediateDocument,
  report?: LossReport,
): SemanticReport {
  const effectiveSections = resolveEffectiveSectionHeadersFooters(model.sections)
  const sections = effectiveSections.map((s) => ({
    id: s.sectionId,
    firstPageVariant: s.firstPageVariant,
    explicitHeadersFooters: { ...s.explicit },
    effectiveHeadersFooters: { ...s.effective },
  }))

  let explicitPageBreaks = 0
  const tables: SemanticTableSummary[] = []
  const paragraphs: string[] = []
  const headings: Array<{ level: number; text: string }> = []
  const lists: Array<{ kind: 'bullet' | 'ordered'; level: number; start: number; format?: string; text: string }> = []
  const images: Array<{ alt: string | null; widthPx?: number | null; heightPx?: number | null; crop?: unknown }> = []
  const bookmarks: Array<{ id: string; name?: string }> = []
  let blockquotes = 0
  const codeBlocks: Array<{ language: string | null; text: string }> = []
  const insertions: Array<{ text: string; author: string; groupId: string | null }> = []
  const deletions: Array<{ text: string; author: string; groupId: string | null }> = []
  let blockJoinDeletions = 0

  const scanInlines = (inlines: readonly IntermediateInline[]) => {
    for (const inline of inlines) {
      if (inline.type === 'text' && inline.revision) {
        const entry = {
          text: inline.text,
          author: inline.revision.author,
          groupId: inline.revision.groupId ?? null,
        }
        if (inline.revision.kind === 'insert') insertions.push(entry)
        else deletions.push(entry)
      } else if (inline.type === 'image') {
        images.push({
          alt: inline.alt ?? null,
          widthPx: inline.widthPx ?? null,
          heightPx: inline.heightPx ?? null,
          ...(inline.crop ? { crop: inline.crop } : {}),
        })
      } else if (inline.type === 'bookmark') {
        bookmarks.push({ id: inline.id, ...(inline.name ? { name: inline.name } : {}) })
      }
    }
  }

  const visitBlocks = (blocks: readonly IntermediateBlock[]) => {
    for (const block of blocks) {
      if (block.type === 'pageBreak') {
        explicitPageBreaks += 1
      } else if (block.type === 'paragraph') {
        if (block.attrs.blockJoinDeletion) {
          blockJoinDeletions += 1
        }
        scanInlines(block.inlines)
        const text = inlinePlainText(block.inlines)
        if (block.attrs.list) {
          lists.push({
            kind: block.attrs.list.kind,
            level: block.attrs.list.level ?? 0,
            start: block.attrs.list.start ?? 1,
            ...(block.attrs.list.format ? { format: block.attrs.list.format } : {}),
            text,
          })
        } else {
          paragraphs.push(text)
        }
      } else if (block.type === 'heading') {
        if (block.attrs.blockJoinDeletion) {
          blockJoinDeletions += 1
        }
        scanInlines(block.inlines)
        headings.push({
          level: block.level,
          text: inlinePlainText(block.inlines),
        })
      } else if (block.type === 'table') {
        const headerRows = block.rows.filter((r) => r.isHeader).length
        const cells: SemanticTableSummary['cells'] = []
        for (const row of block.rows) {
          for (const cell of row.cells) {
            let text = ''
            let bold = false
            const links: string[] = []
            for (const b of cell.blocks) {
              if (b.type === 'paragraph' || b.type === 'heading') {
                text += inlinePlainText(b.inlines)
                for (const inl of b.inlines) {
                  if (inl.type === 'text') {
                    if (inl.marks.some((m) => m.type === 'bold')) bold = true
                    for (const m of inl.marks) {
                      if (m.type === 'link') links.push(m.href)
                    }
                  }
                }
              }
            }
            cells.push({
              text,
              colspan: cell.colspan,
              rowspan: cell.rowspan,
              bold,
              links,
              backgroundHex: cell.backgroundHex ?? null,
              verticalAlign: cell.verticalAlign ?? null,
              ...(cell.borders ? { borders: cell.borders } : {}),
              ...(cell.margins ? { margins: cell.margins } : {}),
            })
          }
        }
        tables.push({
          rows: block.rows.length,
          cols: block.gridColsDxa.length,
          gridColsDxa: block.gridColsDxa,
          headerRows,
          ...(block.borders ? { borders: block.borders } : {}),
          ...(block.margins ? { margins: block.margins } : {}),
          cells,
        })
      } else if (block.type === 'blockquote') {
        blockquotes += 1
        visitBlocks(block.blocks)
      } else if (block.type === 'codeBlock') {
        codeBlocks.push({ language: block.language ?? null, text: block.text })
      }
    }
  }

  for (const sec of model.sections) {
    visitBlocks(sec.blocks)
  }

  const discussions = model.discussions.map((d) => ({
    id: d.id,
    anchorState: d.anchorState,
    resolved: d.resolved,
    comments: d.comments.map((c, idx) => ({
      author: c.author,
      text: c.bodyParagraphs.join('\n'),
      isReply: idx > 0 || Boolean(c.parentId),
    })),
  }))

  const noteText = (blocks: readonly IntermediateBlock[]): string =>
    blocks
      .map((b) => (b.type === 'paragraph' || b.type === 'heading' ? inlinePlainText(b.inlines) : ''))
      .filter(Boolean)
      .join('\n')

  return {
    sections,
    explicitPageBreaks,
    tables,
    paragraphs,
    headings,
    lists,
    images,
    footnotes: (model.footnotes ?? []).map((n) => ({ id: n.id, text: noteText(n.blocks) })),
    endnotes: (model.endnotes ?? []).map((n) => ({ id: n.id, text: noteText(n.blocks) })),
    bookmarks,
    blockquotes,
    codeBlocks,
    discussions,
    revisions: {
      insertions,
      deletions,
      replacementGroups: model.replacementGroups.map((g) => ({
        groupId: g.groupId,
        deletionRevisionId: g.deletionRevisionId,
        insertionRevisionId: g.insertionRevisionId,
      })),
      formattingRevisions: model.formattingRevisions.length,
      blockJoinDeletions,
    },
    ...(report
      ? {
          lossReport: {
            profile: report.profile,
            blocked: report.blocked,
            diagnosticCodes: report.diagnostics.map((d) => d.code),
          },
        }
      : {}),
  }
}

export function compareSemanticReports(a: SemanticReport, b: SemanticReport): {
  equal: boolean
  differences: string[]
} {
  const differences: string[] = []
  const keys: Array<keyof SemanticReport> = [
    'sections',
    'explicitPageBreaks',
    'tables',
    'paragraphs',
    'headings',
    'lists',
    'images',
    'footnotes',
    'endnotes',
    'bookmarks',
    'blockquotes',
    'codeBlocks',
    'discussions',
    'revisions',
    'lossReport',
  ]
  for (const key of keys) {
    const left = JSON.stringify(a[key] ?? null)
    const right = JSON.stringify(b[key] ?? null)
    if (left !== right) {
      differences.push(`${key} differs`)
    }
  }
  return {
    equal: differences.length === 0,
    differences,
  }
}

export interface StageSnapshot {
  step: string
  semantic: SemanticReport
}

export interface StageComparisonResult {
  equal: boolean
  firstChangedStep: string | null
  nodePath: string | null
  unexpectedLossCodes: string[]
}

const AUTO_GENERATED_KEYS = new Set([
  'id',
  'blockId',
  'durableId',
  'originalDurableId',
  'originalWId',
  'deletionRevisionId',
  'insertionRevisionId',
])

function stripAutoIds(value: unknown): unknown {
  if (Array.isArray(value)) {
    return value.map(stripAutoIds)
  }
  if (value && typeof value === 'object') {
    const out: Record<string, unknown> = {}
    for (const [k, v] of Object.entries(value as Record<string, unknown>)) {
      if (AUTO_GENERATED_KEYS.has(k)) continue
      out[k] = stripAutoIds(v)
    }
    return out
  }
  return value
}

function findFirstDiffPath(a: unknown, b: unknown, path = '$'): string | null {
  if (Object.is(a, b)) return null
  if (typeof a !== typeof b || a === null || b === null || typeof a !== 'object' || typeof b !== 'object') {
    return path
  }
  if (Array.isArray(a) || Array.isArray(b)) {
    if (!Array.isArray(a) || !Array.isArray(b)) return path
    const len = Math.max(a.length, b.length)
    for (let i = 0; i < len; i += 1) {
      const diff = findFirstDiffPath(a[i], b[i], `${path}[${i}]`)
      if (diff) return diff
    }
    return null
  }
  const left = a as Record<string, unknown>
  const right = b as Record<string, unknown>
  const keys = new Set([...Object.keys(left), ...Object.keys(right)])
  for (const key of keys) {
    const diff = findFirstDiffPath(left[key], right[key], `${path}.${key}`)
    if (diff) return diff
  }
  return null
}

/**
 * Compares ordered pipeline stage snapshots (import -> tiptap -> host_normalized -> export -> reimport),
 * ignoring auto-generated IDs and reporting the first changed step, node path, and unexpected loss codes.
 */
export function compareStageSnapshots(
  stages: readonly StageSnapshot[],
  allowedLossCodes: readonly string[] = [],
): StageComparisonResult {
  const allowed = new Set(allowedLossCodes)
  if (stages.length < 2) {
    return {
      equal: true,
      firstChangedStep: null,
      nodePath: null,
      unexpectedLossCodes: [],
    }
  }

  const baseline = stripAutoIds(stages[0].semantic)
  for (let i = 1; i < stages.length; i += 1) {
    const current = stages[i]
    const currentStripped = stripAutoIds(current.semantic)
    const nodePath = findFirstDiffPath(baseline, currentStripped)
    const unexpectedLossCodes = (current.semantic.lossReport?.diagnosticCodes ?? []).filter(
      (code) => !allowed.has(code),
    )
    if (nodePath !== null || unexpectedLossCodes.length > 0) {
      return {
        equal: false,
        firstChangedStep: current.step,
        nodePath,
        unexpectedLossCodes,
      }
    }
  }

  return {
    equal: true,
    firstChangedStep: null,
    nodePath: null,
    unexpectedLossCodes: [],
  }
}
