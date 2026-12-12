import {
  ref,
  shallowRef,
  toValue,
  watch,
  type MaybeRefOrGetter,
  type Ref,
  type ShallowRef,
} from 'vue'
import { ReviewApiError, useReviewClient, type ReviewClient } from '../api/reviewClient'
import type { CreateReleasePayload, DocumentRelease } from '../types/review'

export interface UseDocumentReleasesOptions {
  nodeId: MaybeRefOrGetter<string>
  client?: ReviewClient
  initialReleases?: DocumentRelease[]
}

export interface UseDocumentReleasesReturn {
  releases: ShallowRef<DocumentRelease[]>
  loading: Ref<boolean>
  creating: Ref<boolean>
  revoking: Ref<boolean>
  error: ShallowRef<ReviewApiError | Error | null>
  sourceAccessDenied: Ref<boolean>
  refresh: (options?: { include_revoked?: boolean; include_expired?: boolean }) => Promise<DocumentRelease[]>
  create: (input?: CreateReleasePayload, idempotencyKey?: string) => Promise<DocumentRelease>
  download: (releaseId: string) => Promise<Blob>
  revoke: (releaseId: string, reason?: string | null, idempotencyKey?: string) => Promise<DocumentRelease>
}

function makeReleaseKey(prefix: string): string {
  if (typeof globalThis.crypto?.randomUUID === 'function') {
    return `${prefix}-${globalThis.crypto.randomUUID()}`
  }
  return `${prefix}-${Date.now()}-${Math.random().toString(16).slice(2)}`
}

export function useDocumentReleases(options: UseDocumentReleasesOptions): UseDocumentReleasesReturn {
  const client = options.client ?? useReviewClient()
  const releases = shallowRef<DocumentRelease[]>(options.initialReleases ?? [])
  const loading = ref(false)
  const creating = ref(false)
  const revoking = ref(false)
  const error = shallowRef<ReviewApiError | Error | null>(null)
  const sourceAccessDenied = ref(false)
  let listVersion = 0
  function invalidateList() {
    ++listVersion
    loading.value = false
  }
  watch(() => toValue(options.nodeId), () => {
    invalidateList()
    releases.value = []
    error.value = null
    sourceAccessDenied.value = false
  })

  function api() {
    const rel = client.exchange.releases
    if (!rel) {
      throw new Error('ReviewClient.exchange.releases is not configured')
    }
    return rel
  }

  function recordError(caught: unknown, node: string): never {
    if (node !== toValue(options.nodeId)) throw caught
    const err = caught instanceof Error ? caught : new Error(String(caught))
    error.value = err
    sourceAccessDenied.value = err instanceof ReviewApiError && err.code === 'exchange_source_access_denied'
    if (err instanceof ReviewApiError && (sourceAccessDenied.value || [401, 403, 404, 410].includes(err.status)
      || err.code === 'exchange_release_revoked')) {
      invalidateList()
      releases.value = []
    }
    throw err
  }

  async function refresh(query?: { include_revoked?: boolean; include_expired?: boolean }): Promise<DocumentRelease[]> {
    const version = ++listVersion
    loading.value = true
    error.value = null
    sourceAccessDenied.value = false
    const node = toValue(options.nodeId)
    try {
      const items = await api().list(node, query)
      if (version !== listVersion || node !== toValue(options.nodeId)) return []
      releases.value = items
      return items
    } catch (caught) {
      if (version !== listVersion) return []
      return recordError(caught, node)
    } finally {
      if (version === listVersion) loading.value = false
    }
  }

  async function create(input: CreateReleasePayload = {}, idempotencyKey?: string): Promise<DocumentRelease> {
    creating.value = true
    error.value = null
    sourceAccessDenied.value = false
    const node = toValue(options.nodeId)
    try {
      const created = await api().create(
        node,
        input,
        idempotencyKey ?? makeReleaseKey('rel-create'),
      )
      if (node !== toValue(options.nodeId)) throw new Error('The active document changed. Refresh its releases.')
      invalidateList()
      // Only the recipient's list can confirm that a named delivery belongs here.
      if (!created.recipient_subject) releases.value = [created, ...releases.value.filter((r) => r.id !== created.id)]
      return created
    } catch (caught) {
      return recordError(caught, node)
    } finally {
      creating.value = false
    }
  }

  async function download(releaseId: string): Promise<Blob> {
    error.value = null
    sourceAccessDenied.value = false
    const node = toValue(options.nodeId)
    try {
      const blob = await api().download(node, releaseId)
      if (node !== toValue(options.nodeId)) throw new Error('The active document changed. Refresh its releases.')
      return blob
    } catch (caught) {
      return recordError(caught, node)
    }
  }

  async function revoke(releaseId: string, reason?: string | null, idempotencyKey?: string): Promise<DocumentRelease> {
    revoking.value = true
    error.value = null
    sourceAccessDenied.value = false
    const node = toValue(options.nodeId)
    try {
      const updated = await api().revoke(
        node,
        releaseId,
        reason ? { reason } : {},
        idempotencyKey ?? makeReleaseKey('rel-revoke'),
      )
      if (node !== toValue(options.nodeId)) throw new Error('The active document changed. Refresh its releases.')
      invalidateList()
      releases.value = releases.value.map((r) => (r.id === updated.id ? updated : r))
      return updated
    } catch (caught) {
      return recordError(caught, node)
    } finally {
      revoking.value = false
    }
  }

  return {
    releases,
    loading,
    creating,
    revoking,
    error,
    sourceAccessDenied,
    refresh,
    create,
    download,
    revoke,
  }
}
