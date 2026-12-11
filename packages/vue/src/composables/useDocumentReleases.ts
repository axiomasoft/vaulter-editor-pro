import {
  ref,
  shallowRef,
  toValue,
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

  function api() {
    const rel = client.exchange.releases
    if (!rel) {
      throw new Error('ReviewClient.exchange.releases is not configured')
    }
    return rel
  }

  function recordError(caught: unknown): never {
    const err = caught instanceof Error ? caught : new Error(String(caught))
    error.value = err
    sourceAccessDenied.value = err instanceof ReviewApiError && err.code === 'exchange_source_access_denied'
    throw err
  }

  async function refresh(query?: { include_revoked?: boolean; include_expired?: boolean }): Promise<DocumentRelease[]> {
    loading.value = true
    error.value = null
    sourceAccessDenied.value = false
    try {
      const items = await api().list(toValue(options.nodeId), query)
      releases.value = items
      return items
    } catch (caught) {
      return recordError(caught)
    } finally {
      loading.value = false
    }
  }

  async function create(input: CreateReleasePayload = {}, idempotencyKey?: string): Promise<DocumentRelease> {
    creating.value = true
    error.value = null
    sourceAccessDenied.value = false
    try {
      const created = await api().create(
        toValue(options.nodeId),
        input,
        idempotencyKey ?? makeReleaseKey('rel-create'),
      )
      releases.value = [created, ...releases.value.filter((r) => r.id !== created.id)]
      return created
    } catch (caught) {
      return recordError(caught)
    } finally {
      creating.value = false
    }
  }

  async function download(releaseId: string): Promise<Blob> {
    error.value = null
    sourceAccessDenied.value = false
    try {
      return await api().download(toValue(options.nodeId), releaseId)
    } catch (caught) {
      return recordError(caught)
    }
  }

  async function revoke(releaseId: string, reason?: string | null, idempotencyKey?: string): Promise<DocumentRelease> {
    revoking.value = true
    error.value = null
    sourceAccessDenied.value = false
    try {
      const updated = await api().revoke(
        toValue(options.nodeId),
        releaseId,
        reason ? { reason } : {},
        idempotencyKey ?? makeReleaseKey('rel-revoke'),
      )
      releases.value = releases.value.map((r) => (r.id === updated.id ? updated : r))
      return updated
    } catch (caught) {
      return recordError(caught)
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
