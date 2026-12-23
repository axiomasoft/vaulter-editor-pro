import type {
  LegacyConvertContext,
  LegacyConvertOutput,
  LegacyConverterAdapter,
  LegacyDiagnostic,
} from './legacyAdapter'

export type DocConverterFn = (
  bytes: Uint8Array,
  context: LegacyConvertContext,
) => Promise<LegacyConvertOutput>

export interface DocAdapterOptions {
  id?: string
  version?: string
  maxInputBytes?: number
  maxUncompressedBytes?: number
  maxDurationMs?: number
  converter?: DocConverterFn
}

const DEFAULT_DOC_MAX_INPUT = 64 * 1024 * 1024
const DEFAULT_DOC_MAX_UNCOMPRESSED = 150 * 1024 * 1024
const DEFAULT_DOC_MAX_DURATION_MS = 30_000
const OLE2_MAGIC = [0xd0, 0xcf, 0x11, 0xe0, 0xa1, 0xb1, 0x1a, 0xe1]

function isOle2(bytes: Uint8Array): boolean {
  if (bytes.length < OLE2_MAGIC.length) return false
  for (let i = 0; i < OLE2_MAGIC.length; i += 1) {
    if (bytes[i] !== OLE2_MAGIC[i]) return false
  }
  return true
}

/**
 * Optional legacy binary DOC -> DOCX adapter without hard dependency on external converter packages.
 * Disallows macro execution and external link resolution.
 */
export function createDocLegacyAdapter(options: DocAdapterOptions = {}): LegacyConverterAdapter {
  const id = options.id ?? 'vaulter.legacy.doc'
  const version = options.version ?? '1.0.0'

  return {
    id,
    version,
    format: 'doc',
    directions: ['import'],
    maxInputBytes: options.maxInputBytes ?? DEFAULT_DOC_MAX_INPUT,
    maxUncompressedBytes: options.maxUncompressedBytes ?? DEFAULT_DOC_MAX_UNCOMPRESSED,
    maxDurationMs: options.maxDurationMs ?? DEFAULT_DOC_MAX_DURATION_MS,

    async convert(bytes: Uint8Array, context: LegacyConvertContext): Promise<LegacyConvertOutput> {
      const diagnostics: LegacyDiagnostic[] = []

      if (!isOle2(bytes)) {
        diagnostics.push({
          code: 'doc_invalid_signature',
          severity: 'error',
          feature: 'doc_format',
          location: 'document',
          action: 'blocked',
          approval_impact: 'blocked',
          message: 'Input does not match OLE2 compound binary DOC signature.',
          stageId: 'convert',
          sourceCoord: 'doc:header#0',
          converterId: id,
        })
        return {
          docxBytes: null,
          diagnostics,
          converterId: id,
          blocked: true,
        }
      }

      const previewText = new TextDecoder('latin1').decode(bytes.subarray(0, Math.min(bytes.byteLength, 131_072)))
      if (previewText.includes('Macros') || previewText.includes('VBA')) {
        diagnostics.push({
          code: 'doc_macros_disabled',
          severity: 'warning',
          feature: 'macros',
          location: 'document',
          action: 'dropped',
          message: 'DOC VBA macros are forbidden and will not be executed.',
          stageId: 'convert',
          sourceCoord: 'doc:Macros',
          converterId: id,
        })
      }

      if (!options.converter) {
        diagnostics.push({
          code: 'converter_unavailable',
          severity: 'warning',
          feature: 'doc_converter',
          location: 'document',
          action: 'dropped',
          message: 'Optional legacy DOC converter is not installed. Metadata and original file are preserved.',
          stageId: 'convert',
          sourceCoord: 'doc:container',
          converterId: id,
        })
        return {
          docxBytes: null,
          diagnostics,
          converterId: id,
          blocked: false,
        }
      }

      const result = await options.converter(bytes, context)
      return {
        ...result,
        converterId: result.converterId ?? id,
        diagnostics: [...diagnostics, ...(result.diagnostics ?? [])],
      }
    },
  }
}
