import type { DocxWorkerRequest, DocxWorkerResponse } from '@vaulter/editor-pro-docx/browser'

export const IMPORT_FIRST_BATCH_SIZE = 64
export const IMPORT_NEXT_BATCH_SIZE = 128
export const IMPORT_PHASED_THRESHOLD = 192

export type ImportSessionState =
  | 'idle'
  | 'reading'
  | 'preview'
  | 'complete'
  | 'cancelled'
  | 'failed'

export interface ImportWorkerLike {
  addEventListener: (type: 'message' | 'error', listener: (event: any) => void) => void
  removeEventListener: (type: 'message' | 'error', listener: (event: any) => void) => void
  postMessage: (message: DocxWorkerRequest, transfer?: Transferable[]) => void
  terminate: () => void
}

export interface ImportProgressSnapshot {
  sessionId: string
  generation: number
  operationId: string | null
  state: ImportSessionState
  blocks: unknown[]
  loadedCount: number
  totalBlocks: number
  error: Error | null
}

export interface ImportSessionOptions {
  sessionId: string
  workerFactory: () => ImportWorkerLike
  onProgress?: (snapshot: ImportProgressSnapshot) => void
}

export interface ImportSession {
  readonly sessionId: string
  getSnapshot: () => ImportProgressSnapshot
  start: (sourceBuffer: ArrayBuffer, fileName?: string) => Promise<ImportProgressSnapshot>
  cancel: () => void
  isActive: () => boolean
  dispose: () => void
}

/**
 * Splits a block count into phased batch sizes using the G parameters:
 * first batch 64, subsequent batches 128, phased mode only when total >= 192.
 */
export function planImportBatches(totalBlocks: number): number[] {
  if (totalBlocks <= 0) return []
  if (totalBlocks < IMPORT_PHASED_THRESHOLD) return [totalBlocks]
  const batches: number[] = []
  let remaining = totalBlocks
  const first = Math.min(IMPORT_FIRST_BATCH_SIZE, remaining)
  batches.push(first)
  remaining -= first
  while (remaining > 0) {
    const next = Math.min(IMPORT_NEXT_BATCH_SIZE, remaining)
    batches.push(next)
    remaining -= next
  }
  return batches
}

let opSeq = 0
function nextOperationId(sessionId: string): string {
  return `${sessionId}-op-${++opSeq}`
}

export function createImportSession(options: ImportSessionOptions): ImportSession {
  let generation = 0
  let operationId: string | null = null
  let state: ImportSessionState = 'idle'
  let blocks: unknown[] = []
  let loadedCount = 0
  let totalBlocks = 0
  let error: Error | null = null
  let worker: ImportWorkerLike | null = null
  let active = false
  let disposed = false

  let resolveRun: ((snapshot: ImportProgressSnapshot) => void) | null = null
  let onMessage: ((event: MessageEvent<DocxWorkerResponse>) => void) | null = null
  let onError: ((event: ErrorEvent) => void) | null = null

  function getSnapshot(): ImportProgressSnapshot {
    return {
      sessionId: options.sessionId,
      generation,
      operationId,
      state,
      blocks: blocks.slice(),
      loadedCount,
      totalBlocks,
      error,
    }
  }

  function emit(): void {
    options.onProgress?.(getSnapshot())
  }

  function cleanupWorker(terminate: boolean): void {
    const w = worker
    worker = null
    if (w) {
      if (onMessage) w.removeEventListener('message', onMessage)
      if (onError) w.removeEventListener('error', onError)
      if (terminate) {
        w.terminate()
      }
    }
    onMessage = null
    onError = null
    active = false
  }

  function settleRun(): void {
    const done = resolveRun
    resolveRun = null
    if (done) {
      done(getSnapshot())
    }
  }

  function cancel(): void {
    if (!active && state !== 'reading' && state !== 'preview') {
      return
    }
    const currentGen = generation
    const currentOp = operationId
    if (worker && currentOp) {
      try {
        worker.postMessage({
          id: `cancel-${currentOp}`,
          kind: 'cancel',
          sessionId: options.sessionId,
          generation: currentGen,
          operationId: currentOp,
        })
      } catch {
        // Ignore postMessage failures when terminating a stuck worker.
      }
    }
    generation += 1
    state = 'cancelled'
    try {
      cleanupWorker(true)
    } finally {
      emit()
      settleRun()
    }
  }

  function start(sourceBuffer: ArrayBuffer, fileName?: string): Promise<ImportProgressSnapshot> {
    if (disposed) {
      state = 'cancelled'
      return Promise.resolve(getSnapshot())
    }
    if (active) {
      cancel()
    }
    const myGen = ++generation
    const myOp = nextOperationId(options.sessionId)
    operationId = myOp
    state = 'reading'
    blocks = []
    loadedCount = 0
    totalBlocks = 0
    error = null
    active = true

    // Clone the buffer so a reusable open-file buffer is never detached.
    const ownedBuffer = sourceBuffer.slice(0)

    const w = options.workerFactory()
    worker = w

    emit()

    return new Promise<ImportProgressSnapshot>((resolve) => {
      resolveRun = resolve

      onMessage = (event: MessageEvent<DocxWorkerResponse>) => {
        const msg = event.data
        if (!msg) return
        if ('sessionId' in msg) {
          // Ignore late messages from stale generations or other operations.
          if (
            msg.sessionId !== options.sessionId ||
            msg.generation !== myGen ||
            msg.operationId !== myOp ||
            myGen !== generation
          ) {
            return
          }
          if (msg.kind === 'cancelled') {
            state = 'cancelled'
            try {
              cleanupWorker(true)
            } finally {
              emit()
              settleRun()
            }
            return
          }
          if (msg.kind === 'progress') {
            blocks = blocks.concat(msg.blocks)
            loadedCount = msg.loadedCount
            totalBlocks = msg.totalBlocks
            if (msg.phase === 'complete') {
              state = 'complete'
              try {
                cleanupWorker(false)
              } finally {
                emit()
                settleRun()
              }
            } else {
              state = msg.phase
              emit()
            }
          }
          return
        }
        if ('ok' in msg && !msg.ok) {
          if (myGen !== generation) return
          state = 'failed'
          error = new Error(msg.error?.message || 'DOCX import failed')
          try {
            cleanupWorker(true)
          } finally {
            emit()
            settleRun()
          }
        }
      }

      onError = (event: ErrorEvent) => {
        if (myGen !== generation) return
        state = 'failed'
        error = new Error(event?.message || 'DOCX import worker crashed')
        try {
          cleanupWorker(true)
        } finally {
          emit()
          settleRun()
        }
      }

      w.addEventListener('message', onMessage)
      w.addEventListener('error', onError)

      try {
        w.postMessage(
          {
            id: myOp,
            kind: 'import',
            sessionId: options.sessionId,
            generation: myGen,
            operationId: myOp,
            buffer: ownedBuffer,
            fileName,
          },
          [ownedBuffer],
        )
      } catch (err) {
        if (myGen !== generation) return
        state = 'failed'
        error = err instanceof Error ? err : new Error(String(err))
        try {
          cleanupWorker(true)
        } finally {
          emit()
          settleRun()
        }
      }
    })
  }

  function dispose(): void {
    disposed = true
    if (active) {
      cancel()
    } else {
      cleanupWorker(true)
    }
  }

  return {
    sessionId: options.sessionId,
    getSnapshot,
    start,
    cancel,
    isActive: () => active,
    dispose,
  }
}
