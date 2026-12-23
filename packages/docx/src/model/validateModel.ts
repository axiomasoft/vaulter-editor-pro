import type {
  DocxProfileId,
  HeaderFooterContent,
  IntermediateBlock,
  IntermediateDocument,
  IntermediateInline,
} from './types'
import { LossReportBuilder } from './lossReport'
import { isSafeHyperlinkUrl, parseInternalAnchorHref } from '../ooxml/units'

function validateInlines(
  inlines: readonly IntermediateInline[],
  parentLoc: string,
  profile: DocxProfileId,
  diagnostics: LossReportBuilder,
): void {
  for (let i = 0; i < inlines.length; i += 1) {
    const inline = inlines[i]
    const inlineLoc = `${parentLoc}.inline[${i}]`

    if (inline.type === 'text') {
      for (const mark of inline.marks) {
        if (mark.type === 'link') {
          const internalAnchor = mark.anchor ?? parseInternalAnchorHref(mark.href)
          if (!internalAnchor && !isSafeHyperlinkUrl(mark.href)) {
            diagnostics.block(
              'UNSAFE_HYPERLINK_TARGET',
              'link.href',
              inlineLoc,
              'Blocked unsafe hyperlink URL during DOCX export.',
            )
          }
        }
      }
    } else if (inline.type === 'unsupportedInline') {
      if (inline.mandatory || profile === 'strict-ooxml') {
        diagnostics.block(
          'UNSUPPORTED_MANDATORY_ELEMENT',
          inline.elementName,
          inlineLoc,
          `Mandatory inline element "${inline.elementName}" is unsupported/blocked in profile "${profile}".`,
        )
      } else {
        diagnostics.warn(
          'UNSUPPORTED_INLINE_ELEMENT',
          inline.elementName,
          inlineLoc,
          'dropped',
          `Unsupported inline element "${inline.elementName}" was dropped.`,
        )
      }
    }
  }
}

function validateBlocks(
  blocks: readonly IntermediateBlock[],
  parentLoc: string,
  profile: DocxProfileId,
  diagnostics: LossReportBuilder,
): void {
  for (let i = 0; i < blocks.length; i += 1) {
    const block = blocks[i]
    const blockLoc = `${parentLoc}.block[${i}]`

    if (block.type === 'paragraph' || block.type === 'heading') {
      validateInlines(block.inlines, blockLoc, profile, diagnostics)
    } else if (block.type === 'blockquote') {
      validateBlocks(block.blocks, blockLoc, profile, diagnostics)
    } else if (block.type === 'table') {
      for (let r = 0; r < block.rows.length; r += 1) {
        const row = block.rows[r]
        for (let c = 0; c < row.cells.length; c += 1) {
          const cell = row.cells[c]
          validateBlocks(cell.blocks, `${blockLoc}.row[${r}].cell[${c}]`, profile, diagnostics)
        }
      }
    } else if (block.type === 'unsupportedBlock') {
      if (block.mandatory || profile === 'strict-ooxml') {
        diagnostics.block(
          'UNSUPPORTED_MANDATORY_ELEMENT',
          block.elementName,
          blockLoc,
          `Mandatory block element "${block.elementName}" is unsupported/blocked in profile "${profile}".`,
        )
      } else {
        diagnostics.warn(
          'UNSUPPORTED_BLOCK_ELEMENT',
          block.elementName,
          blockLoc,
          'dropped',
          `Unsupported block element "${block.elementName}" was dropped.`,
        )
      }
    }
  }
}

function validateHeaderFooter(
  content: HeaderFooterContent | null | undefined,
  loc: string,
  profile: DocxProfileId,
  diagnostics: LossReportBuilder,
): void {
  if (!content || !Array.isArray(content.blocks)) {
    return
  }
  validateBlocks(content.blocks, loc, profile, diagnostics)
}

/**
 * Shared validation of IntermediateDocument used by both previewDocxExport and exportDocx.
 * Deduplicates diagnostics by (code, location, feature) via LossReportBuilder.
 */
export function validateModel(
  model: IntermediateDocument,
  profile: DocxProfileId,
  diagnostics: LossReportBuilder,
): void {
  for (let s = 0; s < model.sections.length; s += 1) {
    const section = model.sections[s]
    const secLoc = `section[${s}]`
    validateBlocks(section.blocks, secLoc, profile, diagnostics)

    for (const [slot, hf] of Object.entries(section.headers ?? {})) {
      validateHeaderFooter(hf, `${secLoc}.header.${slot}`, profile, diagnostics)
    }
    for (const [slot, hf] of Object.entries(section.footers ?? {})) {
      validateHeaderFooter(hf, `${secLoc}.footer.${slot}`, profile, diagnostics)
    }
  }

  for (let n = 0; n < (model.footnotes ?? []).length; n += 1) {
    validateBlocks(model.footnotes[n].blocks, `footnote[${n}]`, profile, diagnostics)
  }
  for (let n = 0; n < (model.endnotes ?? []).length; n += 1) {
    validateBlocks(model.endnotes[n].blocks, `endnote[${n}]`, profile, diagnostics)
  }
}
