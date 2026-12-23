import { describe, expect, it, vi } from 'vitest'
import type { DocxWorkerRequest, DocxWorkerResponse } from '@vaulter/editor-pro-docx/browser'
import {
  createImportSession,
  IMPORT_FIRST_BATCH_SIZE,
  IMPORT_NEXT_BATCH_SIZE,
  IMPORT_PHASED_THRESHOLD,
  planImportBatches,
  type ImportWorkerLike,
} from '../src/docx/importSession'

class FakeImportWorker implements ImportWorkerLike {
  readonly messages: Array<{ msg: DocxWorkerRequest; transfer?: Transferable[] }> = []
  terminated = false
  private listeners: Record<'message' | 'error', Set<(event: any) => void>> = {
    message: new Set(),
    error: new Set(),
  }

  addEventListener(type: 'message' | 'error', listener: (event: any) => void): void {
    this.listeners[type].add(listener)
  }

  removeEventListener(type: 'message' | 'error', listener: (event: any) => void): void {
    this.listeners[type].delete(listener)
  }

  postMessage(message: DocxWorkerRequest, transfer?: Transferable[]): void {
    this.messages.push({ msg: message, transfer })
  }

  terminate(): void {
    this.terminated = true
  }

  emitMessage(data: DocxWorkerResponse): void {
    for (const fn of [...this.listeners.message]) {
      fn({ data })
    }
  }

  emitError(message: string): void {
    for (const fn of [...this.listeners.error]) {
      fn({ message })
    }
  }

  listenerCount(): number {
    return this.listeners.message.size + this.listeners.error.size
  }
}

describe('importSession (DO03)', () => {
  it('plans phased batches for 191, 192, 193 and 10,000 blocks', () => {
    expect(IMPORT_FIRST_BATCH_SIZE).toBe(64)
    expect(IMPORT_NEXT_BATCH_SIZE).toBe(128)
    expect(IMPORT_PHASED_THRESHOLD).toBe(192)

    expect(planImportBatches(191)).toEqual([191])
    expect(planImportBatches(192)).toEqual([64, 128])
    expect(planImportBatches(193)).toEqual([64, 128, 1])

    const large = planImportBatches(10_000)
    expect(large[0]).toBe(64)
    expect(large[1]).toBe(128)
    expect(large.reduce((sum, n) => sum + n, 0)).toBe(10_000)
  })

  it('clones the source ArrayBuffer so the reusable buffer is never detached', async () => {
    const worker = new FakeImportWorker()
    const session = createImportSession({
      sessionId: 'tab-buf',
      workerFactory: () => worker,
    })

    const source = new Uint8Array([1, 2, 3, 4]).buffer
    const run = session.start(source, 'test.docx')
    const sent = worker.messages[0]
    expect(sent.msg.kind).toBe('import')
    if (sent.msg.kind === 'import') {
      expect(sent.msg.buffer).not.toBe(source)
      expect(sent.transfer).toEqual([sent.msg.buffer])
    }
    expect(source.byteLength).toBe(4)

    session.cancel()
    await run
    expect(worker.terminated).toBe(true)
    expect(worker.listenerCount()).toBe(0)
  })

  it('with two parallel tabs, cancelling one leaves exactly one active task', async () => {
    const workerA = new FakeImportWorker()
    const workerB = new FakeImportWorker()
    const tabA = createImportSession({ sessionId: 'tab-a', workerFactory: () => workerA })
    const tabB = createImportSession({ sessionId: 'tab-b', workerFactory: () => workerB })

    const bufA = new Uint8Array([10]).buffer
    const bufB = new Uint8Array([20]).buffer
    const runA = tabA.start(bufA, 'a.docx')
    const runB = tabB.start(bufB, 'b.docx')

    expect([tabA, tabB].filter((t) => t.isActive())).toHaveLength(2)

    tabA.cancel()
    await runA

    expect([tabA, tabB].filter((t) => t.isActive())).toHaveLength(1)
    expect(tabA.getSnapshot().state).toBe('cancelled')
    expect(tabB.getSnapshot().state).toBe('reading')
    expect(workerA.terminated).toBe(true)
    expect(workerB.terminated).toBe(false)

    const bMsg = workerB.messages[0].msg
    if (bMsg.kind === 'import') {
      workerB.emitMessage({
        id: bMsg.id,
        kind: 'progress',
        sessionId: bMsg.sessionId,
        generation: bMsg.generation,
        operationId: bMsg.operationId,
        blocks: ['block-1', 'block-last'],
        loadedCount: 2,
        totalBlocks: 2,
        phase: 'complete',
      })
    }

    const doneB = await runB
    expect(doneB.state).toBe('complete')
    expect(doneB.loadedCount).toBe(2)
    expect(doneB.blocks[doneB.blocks.length - 1]).toBe('block-last')
    expect(tabB.isActive()).toBe(false)
  })

  it('ignores late progress messages from a stale generation or operationId', async () => {
    const worker1 = new FakeImportWorker()
    const worker2 = new FakeImportWorker()
    let calls = 0
    const onProgress = vi.fn()
    const session = createImportSession({
      sessionId: 'tab-stale',
      workerFactory: () => (++calls === 1 ? worker1 : worker2),
      onProgress,
    })

    const run1 = session.start(new Uint8Array([1]).buffer, 'first.docx')
    const firstMsg = worker1.messages[0].msg
    session.cancel()
    await run1

    const run2 = session.start(new Uint8Array([2]).buffer, 'second.docx')
    const secondMsg = worker2.messages[0].msg

    // Late message from first generation must be ignored.
    if (firstMsg.kind === 'import') {
      worker2.emitMessage({
        id: firstMsg.id,
        kind: 'progress',
        sessionId: firstMsg.sessionId,
        generation: firstMsg.generation,
        operationId: firstMsg.operationId,
        blocks: ['stale-block'],
        loadedCount: 1,
        totalBlocks: 1,
        phase: 'complete',
      })
    }

    expect(session.getSnapshot().state).toBe('reading')
    expect(session.getSnapshot().blocks).toEqual([])

    if (secondMsg.kind === 'import') {
      worker2.emitMessage({
        id: secondMsg.id,
        kind: 'progress',
        sessionId: secondMsg.sessionId,
        generation: secondMsg.generation,
        operationId: secondMsg.operationId,
        blocks: ['fresh-block'],
        loadedCount: 1,
        totalBlocks: 1,
        phase: 'complete',
      })
    }

    const final = await run2
    expect(final.state).toBe('complete')
    expect(final.blocks).toEqual(['fresh-block'])
  })

  it('handles worker crash cleanly and allows retrying', async () => {
    const worker1 = new FakeImportWorker()
    const worker2 = new FakeImportWorker()
    let calls = 0
    const session = createImportSession({
      sessionId: 'tab-crash',
      workerFactory: () => (++calls === 1 ? worker1 : worker2),
    })

    const run1 = session.start(new Uint8Array([1]).buffer, 'big.docx')
    worker1.emitError('Out of memory')
    const failed = await run1

    expect(failed.state).toBe('failed')
    expect(failed.error?.message).toBe('Out of memory')
    expect(worker1.terminated).toBe(true)
    expect(worker1.listenerCount()).toBe(0)

    const run2 = session.start(new Uint8Array([1]).buffer, 'big.docx')
    const msg = worker2.messages[0].msg
    if (msg.kind === 'import') {
      worker2.emitMessage({
        id: msg.id,
        kind: 'progress',
        sessionId: msg.sessionId,
        generation: msg.generation,
        operationId: msg.operationId,
        blocks: ['ok'],
        loadedCount: 1,
        totalBlocks: 1,
        phase: 'complete',
      })
    }
    const retried = await run2
    expect(retried.state).toBe('complete')
  })
})
