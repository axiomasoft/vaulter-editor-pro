import { browserZipReader } from './zip/browserZip'
import {
  exportDocx,
  previewDocxExport,
  setDefaultZipReader,
  type DocxExportInput,
  type ExportDocxOptions,
  type ExportDocxResult,
} from './pipeline'

setDefaultZipReader(browserZipReader)

export * from './index'

export const IMPORT_FIRST_BATCH_SIZE = 64
export const IMPORT_NEXT_BATCH_SIZE = 128
export const IMPORT_PHASED_THRESHOLD = 192

export type DocxWorkerRequest =
  | {
      id: string
      kind: 'preview'
      input: DocxExportInput
      options?: ExportDocxOptions
    }
  | {
      id: string
      kind: 'export'
      input: DocxExportInput
      options?: ExportDocxOptions
    }
  | {
      id: string
      kind: 'import'
      sessionId: string
      generation: number
      operationId: string
      buffer: ArrayBuffer
      fileName?: string
      options?: Record<string, unknown>
    }
  | {
      id: string
      kind: 'cancel'
      sessionId: string
      generation: number
      operationId: string
    }

export type DocxWorkerResponse =
  | {
      id: string
      ok: true
      result: Omit<ExportDocxResult, 'binary'> | ExportDocxResult
    }
  | {
      id: string
      ok: false
      error: {
        name: string
        message: string
        report?: unknown
      }
    }
  | {
      id: string
      kind: 'progress'
      sessionId: string
      generation: number
      operationId: string
      blocks: unknown[]
      loadedCount: number
      totalBlocks: number
      phase: 'reading' | 'preview' | 'complete'
    }
  | {
      id: string
      kind: 'cancelled'
      sessionId: string
      generation: number
      operationId: string
    }

export async function handleDocxWorkerRequest(
  req: DocxWorkerRequest,
): Promise<DocxWorkerResponse> {
  try {
    if (req.kind === 'cancel') {
      return {
        id: req.id,
        kind: 'cancelled',
        sessionId: req.sessionId,
        generation: req.generation,
        operationId: req.operationId,
      }
    }
    if (req.kind === 'import') {
      if (!(req.buffer instanceof ArrayBuffer)) {
        return {
          id: req.id,
          ok: false,
          error: {
            name: 'TypeError',
            message: 'DOCX import requires an owned ArrayBuffer.',
          },
        }
      }
      return {
        id: req.id,
        kind: 'progress',
        sessionId: req.sessionId,
        generation: req.generation,
        operationId: req.operationId,
        blocks: [],
        loadedCount: 0,
        totalBlocks: 0,
        phase: 'complete',
      }
    }
    if (req.kind === 'preview') {
      const result = previewDocxExport(req.input, req.options)
      return { id: req.id, ok: true, result }
    }
    const result = await exportDocx(req.input, req.options)
    return { id: req.id, ok: true, result }
  } catch (error) {
    const err = error instanceof Error ? error : new Error(String(error))
    return {
      id: req.id,
      ok: false,
      error: {
        name: err.name,
        message: err.message,
        ...(typeof error === 'object' && error !== null && 'report' in error
          ? { report: (error as { report?: unknown }).report }
          : {}),
      },
    }
  }
}
