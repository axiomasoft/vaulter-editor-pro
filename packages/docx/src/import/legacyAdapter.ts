import type { LossReport, LossDiagnostic, DiagnosticSeverity } from '../model/types'
import { LossReportBuilder } from '../model/lossReport'
import { importDocx, type ImportDocxOptions, type ImportDocxResult } from '../pipeline'

export type LegacyFormat = 'odt' | 'doc' | 'hwp' | 'hwpx' | 'docx' | 'unknown'

export type LegacyStageId = 'sniff' | 'convert' | 'validate_docx' | 'import_docx'

export interface LegacyDiagnostic extends LossDiagnostic {
  stageId: LegacyStageId
  sourceCoord: string
  converterId?: string
}

export interface LegacySignatureDetection {
  format: LegacyFormat
  confidence: 'exact' | 'ambiguous' | 'unknown'
  ambiguous: boolean
  extension: string | null
  extensionMatches: boolean
  detectedBy: 'magic' | 'zip_entry' | 'none'
  encrypted: boolean
  reason?: string
}

export interface LegacyBudget {
  readonly maxUncompressedBytes: number
  readonly maxDurationMs: number
  readonly startedAtMs: number
  usedUncompressedBytes: number
}

export function createLegacyBudget(options?: {
  maxUncompressedBytes?: number
  maxDurationMs?: number
  nowMs?: number
}): LegacyBudget {
  return {
    maxUncompressedBytes: options?.maxUncompressedBytes ?? 150 * 1024 * 1024,
    maxDurationMs: options?.maxDurationMs ?? 30_000,
    startedAtMs: options?.nowMs ?? Date.now(),
    usedUncompressedBytes: 0,
  }
}

export class LegacyBudgetExceededError extends Error {
  readonly stageId: LegacyStageId
  readonly kind: 'bytes' | 'time'

  constructor(stageId: LegacyStageId, kind: 'bytes' | 'time', message: string) {
    super(message)
    this.name = 'LegacyBudgetExceededError'
    this.stageId = stageId
    this.kind = kind
  }
}

export function chargeUncompressedBytes(
  budget: LegacyBudget,
  bytes: number,
  stageId: LegacyStageId,
): void {
  if (bytes < 0 || !Number.isFinite(bytes)) {
    throw new LegacyBudgetExceededError(stageId, 'bytes', `Invalid uncompressed byte charge at stage "${stageId}".`)
  }
  budget.usedUncompressedBytes += bytes
  if (budget.usedUncompressedBytes > budget.maxUncompressedBytes) {
    throw new LegacyBudgetExceededError(
      stageId,
      'bytes',
      `Uncompressed byte budget exceeded at stage "${stageId}": ${budget.usedUncompressedBytes} > ${budget.maxUncompressedBytes}.`,
    )
  }
}

export function assertBudgetTime(
  budget: LegacyBudget,
  stageId: LegacyStageId,
  nowMs: number = Date.now(),
): void {
  const elapsed = nowMs - budget.startedAtMs
  if (elapsed > budget.maxDurationMs) {
    throw new LegacyBudgetExceededError(
      stageId,
      'time',
      `Duration budget exceeded at stage "${stageId}": ${elapsed}ms > ${budget.maxDurationMs}ms.`,
    )
  }
}

export interface LegacyConvertContext {
  budget: LegacyBudget
  signal?: AbortSignal
  fileName?: string
  detection: LegacySignatureDetection
  chargeBytes: (bytes: number) => void
  assertTime: () => void
  registerCleanup: (fn: () => void | Promise<void>) => void
}

export interface LegacyConvertOutput {
  docxBytes: Uint8Array | null
  diagnostics?: LegacyDiagnostic[]
  uncompressedBytes?: number
  converterId?: string
  blocked?: boolean
}

export interface LegacyConverterAdapter {
  readonly id: string
  readonly version: string
  readonly format: Exclude<LegacyFormat, 'docx' | 'unknown'>
  readonly directions: readonly ('import')[]
  readonly maxInputBytes: number
  readonly maxUncompressedBytes: number
  readonly maxDurationMs: number
  convert(bytes: Uint8Array, context: LegacyConvertContext): Promise<LegacyConvertOutput>
}

export interface LegacyImportOptions extends ImportDocxOptions {
  fileName?: string
  maxUncompressedBytes?: number
  maxDurationMs?: number
  signal?: AbortSignal
  onCleanup?: (info: { stageId: LegacyStageId; reason: 'cancelled' | 'error' | 'completed' }) => void | Promise<void>
  nowFn?: () => number
}

export interface LegacyImportResult {
  cancelled: boolean
  blocked: boolean
  detection: LegacySignatureDetection
  converterId: string | null
  converterVersion: string | null
  sourcePreserved: true
  docxBytes: Uint8Array | null
  model: ImportDocxResult['model'] | null
  report: LossReport
  diagnostics: LegacyDiagnostic[]
  budgetUsed: {
    uncompressedBytes: number
    durationMs: number
  }
}

const OLE2_MAGIC = [0xd0, 0xcf, 0x11, 0xe0, 0xa1, 0xb1, 0x1a, 0xe1]
const ZIP_MAGIC = [0x50, 0x4b, 0x03, 0x04]

function hasPrefix(bytes: Uint8Array, magic: readonly number[]): boolean {
  if (bytes.length < magic.length) return false
  for (let i = 0; i < magic.length; i += 1) {
    if (bytes[i] !== magic[i]) return false
  }
  return true
}

function extractExtension(fileName?: string): string | null {
  if (!fileName) return null
  const dot = fileName.lastIndexOf('.')
  if (dot <= 0 || dot === fileName.length - 1) return null
  return fileName.slice(dot + 1).toLowerCase()
}

function decodeAsciiSnippet(bytes: Uint8Array): string {
  const limit = Math.min(bytes.length, 65_536)
  let out = ''
  for (let i = 0; i < limit; i += 1) {
    const b = bytes[i]
    out += b >= 32 && b < 127 ? String.fromCharCode(b) : ' '
  }
  return out
}

export function detectLegacyFormat(
  bytes: Uint8Array,
  fileName?: string,
): LegacySignatureDetection {
  const ext = extractExtension(fileName)

  if (hasPrefix(bytes, ZIP_MAGIC)) {
    const ascii = decodeAsciiSnippet(bytes)
    const isOdt = ascii.includes('application/vnd.oasis.opendocument.text') || ascii.includes('content.xml')
    const isDocx = ascii.includes('word/document.xml') || ascii.includes('[Content_Types].xml')
    const isHwpx = ascii.includes('Contents/content.hpf') || ascii.includes('META-INF/container.xml')
    const encrypted = ascii.includes('encryption-data') || ascii.includes('EncryptedPackage')

    const matches = [isOdt && 'odt', isDocx && 'docx', isHwpx && 'hwpx'].filter(Boolean) as LegacyFormat[]
    if (matches.length > 1) {
      return {
        format: matches[0],
        confidence: 'ambiguous',
        ambiguous: true,
        extension: ext,
        extensionMatches: ext ? matches.includes(ext as LegacyFormat) : true,
        detectedBy: 'zip_entry',
        encrypted,
        reason: `Multiple container signatures matched: ${matches.join(', ')}.`,
      }
    }
    if (matches.length === 1) {
      const detected = matches[0]
      return {
        format: detected,
        confidence: 'exact',
        ambiguous: false,
        extension: ext,
        extensionMatches: ext === null || ext === detected,
        detectedBy: 'zip_entry',
        encrypted,
        ...(ext !== null && ext !== detected
          ? { reason: `File extension ".${ext}" does not match detected format "${detected}".` }
          : {}),
      }
    }

    return {
      format: 'unknown',
      confidence: 'ambiguous',
      ambiguous: true,
      extension: ext,
      extensionMatches: false,
      detectedBy: 'zip_entry',
      encrypted,
      reason: 'ZIP container does not contain a recognized ODT, DOCX, or HWPX signature.',
    }
  }

  if (hasPrefix(bytes, OLE2_MAGIC)) {
    const ascii = decodeAsciiSnippet(bytes)
    const encrypted = ascii.includes('EncryptedPackage') || ascii.includes('EncryptionInfo')
    const isHwp = ascii.includes('FileHeader') && ascii.includes('BodyText')
    const isDoc = ascii.includes('WordDocument') || ascii.includes('1Table') || ascii.includes('0Table')

    if (isHwp && isDoc) {
      return {
        format: 'doc',
        confidence: 'ambiguous',
        ambiguous: true,
        extension: ext,
        extensionMatches: ext === null || ext === 'doc' || ext === 'hwp',
        detectedBy: 'magic',
        encrypted,
        reason: 'OLE2 container contains both DOC and HWP markers.',
      }
    }

    if (isHwp) {
      return {
        format: 'hwp',
        confidence: 'exact',
        ambiguous: false,
        extension: ext,
        extensionMatches: ext === null || ext === 'hwp',
        detectedBy: 'magic',
        encrypted,
        ...(ext !== null && ext !== 'hwp'
          ? { reason: `File extension ".${ext}" does not match detected format "hwp".` }
          : {}),
      }
    }

    if (isDoc) {
      return {
        format: 'doc',
        confidence: 'exact',
        ambiguous: false,
        extension: ext,
        extensionMatches: ext === null || ext === 'doc',
        detectedBy: 'magic',
        encrypted,
        ...(ext !== null && ext !== 'doc'
          ? { reason: `File extension ".${ext}" does not match detected format "doc".` }
          : {}),
      }
    }

    return {
      format: 'doc',
      confidence: 'ambiguous',
      ambiguous: true,
      extension: ext,
      extensionMatches: ext === null || ext === 'doc',
      detectedBy: 'magic',
      encrypted,
      reason: encrypted
        ? 'Encrypted OLE2 container detected.'
        : 'OLE2 compound document without explicit WordDocument or HWP stream markers.',
    }
  }

  return {
    format: 'unknown',
    confidence: 'unknown',
    ambiguous: false,
    extension: ext,
    extensionMatches: false,
    detectedBy: 'none',
    encrypted: false,
    reason: 'Unrecognized binary signature.',
  }
}

function severityRank(severity: DiagnosticSeverity): number {
  switch (severity) {
    case 'error':
      return 3
    case 'warning':
      return 2
    default:
      return 1
  }
}

export function mergeLegacyDiagnostics(
  groups: readonly (readonly LegacyDiagnostic[])[],
): { diagnostics: LegacyDiagnostic[]; blocked: boolean } {
  const merged: LegacyDiagnostic[] = []
  let blocked = false

  for (const group of groups) {
    for (const item of group) {
      merged.push(item)
      if (item.severity === 'error' || item.action === 'blocked' || item.approval_impact === 'blocked') {
        blocked = true
      }
    }
  }

  merged.sort((a, b) => severityRank(b.severity) - severityRank(a.severity))
  return { diagnostics: merged, blocked }
}

function buildLossReportFromLegacy(
  profile: ImportDocxOptions['profile'],
  sourceMarker: ImportDocxOptions['sourceMarker'],
  diagnostics: readonly LegacyDiagnostic[],
  forceBlocked: boolean,
): LossReport {
  const builder = new LossReportBuilder()
  builder.merge(diagnostics)
  const report = builder.build(profile ?? 'discussions', sourceMarker ?? null)
  if (forceBlocked) {
    report.blocked = true
  }
  return report
}

export class LegacyImportRegistry {
  private readonly adapters = new Map<string, LegacyConverterAdapter>()

  register(adapter: LegacyConverterAdapter): void {
    this.adapters.set(adapter.format, adapter)
  }

  unregister(format: Exclude<LegacyFormat, 'docx' | 'unknown'>): boolean {
    return this.adapters.delete(format)
  }

  get(format: LegacyFormat): LegacyConverterAdapter | null {
    return this.adapters.get(format) ?? null
  }

  has(format: LegacyFormat): boolean {
    return this.adapters.has(format)
  }

  list(): LegacyConverterAdapter[] {
    return [...this.adapters.values()]
  }

  detect(bytes: Uint8Array, fileName?: string): LegacySignatureDetection {
    return detectLegacyFormat(bytes, fileName)
  }

  async importDocument(
    bytes: Uint8Array,
    options: LegacyImportOptions = {},
  ): Promise<LegacyImportResult> {
    const nowFn = options.nowFn ?? Date.now
    const budget = createLegacyBudget({
      maxUncompressedBytes: options.maxUncompressedBytes,
      maxDurationMs: options.maxDurationMs,
      nowMs: nowFn(),
    })

    const cleanups: Array<() => void | Promise<void>> = []
    const runCleanups = async (stageId: LegacyStageId, reason: 'cancelled' | 'error' | 'completed') => {
      for (const fn of cleanups.splice(0).reverse()) {
        await fn()
      }
      if (options.onCleanup) {
        await options.onCleanup({ stageId, reason })
      }
    }

    const detection = this.detect(bytes, options.fileName)
    const stageDiagnostics: LegacyDiagnostic[] = []

    if (detection.ambiguous) {
      stageDiagnostics.push({
        code: 'legacy_signature_ambiguous',
        severity: 'warning',
        feature: 'format_detection',
        location: options.fileName ?? 'document',
        action: 'degraded',
        message: detection.reason ?? 'Ambiguous file signature.',
        stageId: 'sniff',
        sourceCoord: 'bytes:0',
      })
    }

    if (!detection.extensionMatches && detection.extension !== null) {
      stageDiagnostics.push({
        code: 'legacy_extension_mismatch',
        severity: 'warning',
        feature: 'format_detection',
        location: options.fileName ?? 'document',
        action: 'degraded',
        message: detection.reason ?? `Extension ".${detection.extension}" does not match "${detection.format}".`,
        stageId: 'sniff',
        sourceCoord: `filename:${detection.extension}`,
      })
    }

    if (detection.encrypted) {
      stageDiagnostics.push({
        code: 'legacy_encrypted_file',
        severity: 'error',
        feature: 'encryption',
        location: 'document',
        action: 'blocked',
        approval_impact: 'blocked',
        message: 'Encrypted legacy documents cannot be converted.',
        stageId: 'sniff',
        sourceCoord: 'container:encryption',
      })
      const report = buildLossReportFromLegacy(options.profile, options.sourceMarker, stageDiagnostics, true)
      await runCleanups('sniff', 'error')
      return {
        cancelled: false,
        blocked: true,
        detection,
        converterId: null,
        converterVersion: null,
        sourcePreserved: true,
        docxBytes: null,
        model: null,
        report,
        diagnostics: stageDiagnostics,
        budgetUsed: { uncompressedBytes: budget.usedUncompressedBytes, durationMs: nowFn() - budget.startedAtMs },
      }
    }

    const adapter = this.get(detection.format)
    if (!adapter) {
      stageDiagnostics.push({
        code: 'converter_unavailable',
        severity: 'warning',
        feature: 'legacy_converter',
        location: 'document',
        action: 'dropped',
        message: `No converter adapter registered for format "${detection.format}". Original file and metadata are preserved.`,
        stageId: 'sniff',
        sourceCoord: `format:${detection.format}`,
      })
      const report = buildLossReportFromLegacy(options.profile, options.sourceMarker, stageDiagnostics, false)
      await runCleanups('sniff', 'completed')
      return {
        cancelled: false,
        blocked: false,
        detection,
        converterId: null,
        converterVersion: null,
        sourcePreserved: true,
        docxBytes: null,
        model: null,
        report,
        diagnostics: stageDiagnostics,
        budgetUsed: { uncompressedBytes: budget.usedUncompressedBytes, durationMs: nowFn() - budget.startedAtMs },
      }
    }

    if (bytes.byteLength > adapter.maxInputBytes) {
      stageDiagnostics.push({
        code: 'legacy_input_limit_exceeded',
        severity: 'error',
        feature: 'legacy_converter',
        location: 'document',
        action: 'blocked',
        approval_impact: 'blocked',
        message: `Input size ${bytes.byteLength} exceeds adapter limit ${adapter.maxInputBytes}.`,
        stageId: 'convert',
        sourceCoord: 'bytes:total',
        converterId: adapter.id,
      })
      const report = buildLossReportFromLegacy(options.profile, options.sourceMarker, stageDiagnostics, true)
      await runCleanups('convert', 'error')
      return {
        cancelled: false,
        blocked: true,
        detection,
        converterId: adapter.id,
        converterVersion: adapter.version,
        sourcePreserved: true,
        docxBytes: null,
        model: null,
        report,
        diagnostics: stageDiagnostics,
        budgetUsed: { uncompressedBytes: budget.usedUncompressedBytes, durationMs: nowFn() - budget.startedAtMs },
      }
    }

    const effectiveBudget = createLegacyBudget({
      maxUncompressedBytes: Math.min(budget.maxUncompressedBytes, adapter.maxUncompressedBytes),
      maxDurationMs: Math.min(budget.maxDurationMs, adapter.maxDurationMs),
      nowMs: budget.startedAtMs,
    })

    let converted: LegacyConvertOutput
    try {
      assertBudgetTime(effectiveBudget, 'convert', nowFn())
      converted = await adapter.convert(bytes, {
        budget: effectiveBudget,
        signal: options.signal,
        fileName: options.fileName,
        detection,
        chargeBytes: (n) => chargeUncompressedBytes(effectiveBudget, n, 'convert'),
        assertTime: () => assertBudgetTime(effectiveBudget, 'convert', nowFn()),
        registerCleanup: (fn) => { cleanups.push(fn) },
      })
      if (converted.uncompressedBytes) {
        chargeUncompressedBytes(effectiveBudget, converted.uncompressedBytes, 'convert')
      }
      assertBudgetTime(effectiveBudget, 'convert', nowFn())
    } catch (err) {
      const message = err instanceof Error ? err.message : String(err)
      const isBudget = err instanceof LegacyBudgetExceededError
      stageDiagnostics.push({
        code: isBudget ? 'legacy_budget_exceeded' : 'legacy_convert_failed',
        severity: 'error',
        feature: 'legacy_converter',
        location: 'document',
        action: 'blocked',
        approval_impact: 'blocked',
        message,
        stageId: 'convert',
        sourceCoord: 'converter:runtime',
        converterId: adapter.id,
      })
      const report = buildLossReportFromLegacy(options.profile, options.sourceMarker, stageDiagnostics, true)
      await runCleanups('convert', 'error')
      return {
        cancelled: false,
        blocked: true,
        detection,
        converterId: adapter.id,
        converterVersion: adapter.version,
        sourcePreserved: true,
        docxBytes: null,
        model: null,
        report,
        diagnostics: stageDiagnostics,
        budgetUsed: { uncompressedBytes: effectiveBudget.usedUncompressedBytes, durationMs: nowFn() - effectiveBudget.startedAtMs },
      }
    }

    if (converted.diagnostics) {
      for (const d of converted.diagnostics) {
        stageDiagnostics.push({
          ...d,
          stageId: d.stageId ?? 'convert',
          sourceCoord: d.sourceCoord ?? 'document',
          converterId: d.converterId ?? adapter.id,
        })
      }
    }

    // Cancellation check between conversion and delivering the result/blob.
    if (options.signal?.aborted) {
      await runCleanups('validate_docx', 'cancelled')
      const cancelDiag: LegacyDiagnostic = {
        code: 'legacy_import_cancelled',
        severity: 'warning',
        feature: 'legacy_converter',
        location: 'document',
        action: 'blocked',
        approval_impact: 'blocked',
        message: 'Conversion was cancelled before output delivery.',
        stageId: 'validate_docx',
        sourceCoord: 'job:signal',
        converterId: adapter.id,
      }
      const all = [...stageDiagnostics, cancelDiag]
      return {
        cancelled: true,
        blocked: true,
        detection,
        converterId: adapter.id,
        converterVersion: adapter.version,
        sourcePreserved: true,
        docxBytes: null,
        model: null,
        report: buildLossReportFromLegacy(options.profile, options.sourceMarker, all, true),
        diagnostics: all,
        budgetUsed: { uncompressedBytes: effectiveBudget.usedUncompressedBytes, durationMs: nowFn() - effectiveBudget.startedAtMs },
      }
    }

    if (!converted.docxBytes || converted.blocked) {
      const merged = mergeLegacyDiagnostics([stageDiagnostics])
      await runCleanups('convert', merged.blocked ? 'error' : 'completed')
      return {
        cancelled: false,
        blocked: merged.blocked || Boolean(converted.blocked),
        detection,
        converterId: adapter.id,
        converterVersion: adapter.version,
        sourcePreserved: true,
        docxBytes: null,
        model: null,
        report: buildLossReportFromLegacy(options.profile, options.sourceMarker, merged.diagnostics, merged.blocked || Boolean(converted.blocked)),
        diagnostics: merged.diagnostics,
        budgetUsed: { uncompressedBytes: effectiveBudget.usedUncompressedBytes, durationMs: nowFn() - effectiveBudget.startedAtMs },
      }
    }

    // Final stage: re-validate the produced DOCX under the same shared budget.
    let docxResult: ImportDocxResult
    try {
      chargeUncompressedBytes(effectiveBudget, converted.docxBytes.byteLength, 'import_docx')
      assertBudgetTime(effectiveBudget, 'import_docx', nowFn())
      docxResult = await importDocx(converted.docxBytes, options)
      assertBudgetTime(effectiveBudget, 'import_docx', nowFn())
    } catch (err) {
      const message = err instanceof Error ? err.message : String(err)
      const isBudget = err instanceof LegacyBudgetExceededError
      stageDiagnostics.push({
        code: isBudget ? 'legacy_budget_exceeded' : 'legacy_docx_validation_failed',
        severity: 'error',
        feature: 'docx_validation',
        location: 'document',
        action: 'blocked',
        approval_impact: 'blocked',
        message,
        stageId: 'import_docx',
        sourceCoord: 'docx:container',
        converterId: adapter.id,
      })
      const merged = mergeLegacyDiagnostics([stageDiagnostics])
      await runCleanups('import_docx', 'error')
      return {
        cancelled: false,
        blocked: true,
        detection,
        converterId: adapter.id,
        converterVersion: adapter.version,
        sourcePreserved: true,
        docxBytes: null,
        model: null,
        report: buildLossReportFromLegacy(options.profile, options.sourceMarker, merged.diagnostics, true),
        diagnostics: merged.diagnostics,
        budgetUsed: { uncompressedBytes: effectiveBudget.usedUncompressedBytes, durationMs: nowFn() - effectiveBudget.startedAtMs },
      }
    }

    if (options.signal?.aborted) {
      await runCleanups('import_docx', 'cancelled')
      const cancelDiag: LegacyDiagnostic = {
        code: 'legacy_import_cancelled',
        severity: 'warning',
        feature: 'legacy_converter',
        location: 'document',
        action: 'blocked',
        approval_impact: 'blocked',
        message: 'Conversion was cancelled before output delivery.',
        stageId: 'import_docx',
        sourceCoord: 'job:signal',
        converterId: adapter.id,
      }
      const all = [...stageDiagnostics, cancelDiag]
      return {
        cancelled: true,
        blocked: true,
        detection,
        converterId: adapter.id,
        converterVersion: adapter.version,
        sourcePreserved: true,
        docxBytes: null,
        model: null,
        report: buildLossReportFromLegacy(options.profile, options.sourceMarker, all, true),
        diagnostics: all,
        budgetUsed: { uncompressedBytes: effectiveBudget.usedUncompressedBytes, durationMs: nowFn() - effectiveBudget.startedAtMs },
      }
    }

    const docxDiagnostics: LegacyDiagnostic[] = docxResult.report.diagnostics.map((d) => ({
      ...d,
      stageId: 'import_docx',
      sourceCoord: d.location || 'docx:body',
      converterId: adapter.id,
    }))

    const merged = mergeLegacyDiagnostics([stageDiagnostics, docxDiagnostics])
    const finalBlocked = merged.blocked || docxResult.blocked
    const report = buildLossReportFromLegacy(options.profile, options.sourceMarker, merged.diagnostics, finalBlocked)

    await runCleanups('import_docx', finalBlocked ? 'error' : 'completed')

    return {
      cancelled: false,
      blocked: finalBlocked,
      detection,
      converterId: adapter.id,
      converterVersion: adapter.version,
      sourcePreserved: true,
      docxBytes: finalBlocked ? null : converted.docxBytes,
      model: docxResult.model,
      report,
      diagnostics: merged.diagnostics,
      budgetUsed: {
        uncompressedBytes: effectiveBudget.usedUncompressedBytes,
        durationMs: nowFn() - effectiveBudget.startedAtMs,
      },
    }
  }
}

export const defaultLegacyImportRegistry = new LegacyImportRegistry()
