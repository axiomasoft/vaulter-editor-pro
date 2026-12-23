import type {
  LegacyConvertContext,
  LegacyConvertOutput,
  LegacyConverterAdapter,
  LegacyDiagnostic,
} from './legacyAdapter'

export type OdtConverterFn = (
  bytes: Uint8Array,
  context: LegacyConvertContext,
) => Promise<LegacyConvertOutput>

export interface OdtAdapterOptions {
  id?: string
  version?: string
  maxInputBytes?: number
  maxUncompressedBytes?: number
  maxDurationMs?: number
  converter?: OdtConverterFn
}

const DEFAULT_ODT_MAX_INPUT = 64 * 1024 * 1024
const DEFAULT_ODT_MAX_UNCOMPRESSED = 150 * 1024 * 1024
const DEFAULT_ODT_MAX_DURATION_MS = 30_000

/**
 * Optional ODT -> DOCX adapter without hard dependency on external converter packages.
 * Disallows macro execution and flags external links.
 */
export function createOdtLegacyAdapter(options: OdtAdapterOptions = {}): LegacyConverterAdapter {
  const id = options.id ?? 'vaulter.legacy.odt'
  const version = options.version ?? '1.0.0'

  return {
    id,
    version,
    format: 'odt',
    directions: ['import'],
    maxInputBytes: options.maxInputBytes ?? DEFAULT_ODT_MAX_INPUT,
    maxUncompressedBytes: options.maxUncompressedBytes ?? DEFAULT_ODT_MAX_UNCOMPRESSED,
    maxDurationMs: options.maxDurationMs ?? DEFAULT_ODT_MAX_DURATION_MS,

    async convert(bytes: Uint8Array, context: LegacyConvertContext): Promise<LegacyConvertOutput> {
      const diagnostics: LegacyDiagnostic[] = []
      const previewText = new TextDecoder('latin1').decode(bytes.subarray(0, Math.min(bytes.byteLength, 131_072)))

      if (previewText.includes('Basic/') || previewText.includes('Scripts/')) {
        diagnostics.push({
          code: 'odt_macros_disabled',
          severity: 'warning',
          feature: 'macros',
          location: 'META-INF/manifest.xml',
          action: 'dropped',
          message: 'ODT macro scripts are forbidden and will not be executed.',
          stageId: 'convert',
          sourceCoord: 'odt:Scripts/',
          converterId: id,
        })
      }

      if (/xlink:href="(?:https?|file):\/\//i.test(previewText)) {
        diagnostics.push({
          code: 'odt_external_link_blocked',
          severity: 'warning',
          feature: 'external_links',
          location: 'content.xml',
          action: 'dropped',
          message: 'External links inside ODT are not fetched during conversion.',
          stageId: 'convert',
          sourceCoord: 'odt:content.xml#xlink:href',
          converterId: id,
        })
      }

      if (!options.converter) {
        diagnostics.push({
          code: 'converter_unavailable',
          severity: 'warning',
          feature: 'odt_converter',
          location: 'document',
          action: 'dropped',
          message: 'Optional ODT converter is not installed. Metadata and original file are preserved.',
          stageId: 'convert',
          sourceCoord: 'odt:container',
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
