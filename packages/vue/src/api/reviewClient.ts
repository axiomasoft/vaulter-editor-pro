import type { RequestInitLike, Transport, VaulterApiError, VaulterClientOptions } from '@vaulter/vue'
import { inject, provide, type InjectionKey } from 'vue'
import type {
  AcquireHoldPayload,
  AnchoredComment,
  ApplyExchangeImportPayload,
  ApplyExchangeReceipt,
  BindApprovalPayload,
  BulkDecideSuggestionsPayload,
  CommentAnchorInput,
  CommentFilterStatus,
  CreateReleasePayload,
  CursorPage,
  DecideGroupSuggestionsPayload,
  DecideSuggestionPayload,
  DocumentRelease,
  DocumentRevisionSummary,
  DocumentSuggestion,
  ExchangeJob,
  PinReason,
  RecordApprovalOutcomePayload,
  RegisterExchangeJobPayload,
  ReviewProblem,
  RevisionApproval,
  RevisionCompare,
  RevisionHold,
  RevisionPin,
  RevisionPreview,
  RevokeReleasePayload,
  SaveSuggestionPayload,
  SuggestionCapabilities,
} from '../types/review'

export interface ReviewClientOptions extends VaulterClientOptions {
  /** Reuse a host transport instead of creating one from the other options. */
  transport?: Transport
}

const problems = new WeakMap<Response, ReviewProblem>()

/**
 * Retain the document read by VaulterApiError.fromResponse, which consumes the
 * body and only exposes known fields. Use this with a host's createTransport.
 */
export function withReviewProblems(fetchImpl: typeof fetch = globalThis.fetch.bind(globalThis)): typeof fetch {
  return async (input, init) => {
    const response = await fetchImpl(input, init)
    if (!response.ok) {
      const json = response.json.bind(response)
      response.json = async () => {
        const body = await json()
        if (body && typeof body === 'object' && !Array.isArray(body)) {
          problems.set(response, body)
        }
        return body
      }
    }
    return response
  }
}

export class ReviewApiError extends Error {
  readonly status: number
  readonly code: string
  readonly title: string
  readonly detail?: string
  readonly problem: ReviewProblem
  declare readonly cause?: VaulterApiError

  constructor(init: (ReviewProblem & { status: number; code: string; title: string }) | VaulterApiError) {
    const cause = init instanceof Error ? init : undefined
    super(init.detail || init.title || `HTTP ${init.status}`, { cause })
    this.name = 'ReviewApiError'
    this.status = init.status
    this.code = init.code
    this.title = init.title
    this.detail = init.detail ?? undefined
    if (init instanceof Error) {
      const { response, requestId, ...fields } = init
      this.problem = (response && problems.get(response)) ?? { ...fields, request_id: requestId ?? undefined }
    } else {
      this.problem = init
    }
  }
}

// A host may supply the CommonJS transport while the lazy import resolves to ESM.
// The two builds have distinct VaulterApiError constructors.
function isVaulterApiError(error: unknown): error is VaulterApiError {
  return error instanceof Error && error.name === 'VaulterApiError'
    && 'status' in error && typeof error.status === 'number'
    && 'code' in error && typeof error.code === 'string'
    && 'title' in error && typeof error.title === 'string'
}

export interface AddAnchoredCommentPayload {
  body: string
  parent_id?: string | null
  anchor?: CommentAnchorInput | null
}

export interface ReviewClient {
  pins: {
    page?(nodeId: string, query?: { per_page?: number; cursor?: string | null; include_expired?: boolean }): Promise<CursorPage<RevisionPin>>
    list(nodeId: string, includeExpired?: boolean): Promise<RevisionPin[]>
    pin(nodeId: string, revisionId: string, input?: { pin_reason?: PinReason; expires_at?: string | null }, idempotencyKey?: string): Promise<RevisionPin>
    unpin(nodeId: string, revisionId: string, releaseRetention?: boolean, idempotencyKey?: string): Promise<void>
    preview(nodeId: string, revisionId: string): Promise<RevisionPreview>
    compare(nodeId: string, fromRevisionId: string, toRevisionId?: string | null): Promise<RevisionCompare>
  }
  holds?: {
    page?(nodeId: string, query?: { per_page?: number; cursor?: string | null; include_released?: boolean; include_expired?: boolean }): Promise<CursorPage<RevisionHold>>
    list(nodeId: string, query?: { include_released?: boolean; include_expired?: boolean }): Promise<RevisionHold[]>
    acquire(nodeId: string, revisionId: string, input: AcquireHoldPayload, idempotencyKey?: string): Promise<RevisionHold>
    release(nodeId: string, holdId: string, releaseRetention?: boolean, idempotencyKey?: string): Promise<void>
  }
  approvals?: {
    page?(nodeId: string, query?: { per_page?: number; cursor?: string | null }): Promise<CursorPage<RevisionApproval>>
    list(nodeId: string): Promise<RevisionApproval[]>
    bind(nodeId: string, revisionId: string, input: BindApprovalPayload, idempotencyKey?: string): Promise<RevisionApproval>
    recordOutcome(nodeId: string, approvalId: string, input: RecordApprovalOutcomePayload, idempotencyKey?: string): Promise<RevisionApproval>
  }
  comments: {
    list(nodeId: string, query?: { status?: CommentFilterStatus; cursor?: string | null; per_page?: number }): Promise<CursorPage<AnchoredComment>>
    add(nodeId: string, input: AddAnchoredCommentPayload, idempotencyKey?: string): Promise<AnchoredComment>
    edit?(nodeId: string, commentId: string, body: string, etag: string, idempotencyKey?: string): Promise<AnchoredComment>
    archive?(nodeId: string, commentId: string, archived: boolean, etag: string, idempotencyKey?: string): Promise<AnchoredComment>
    resolve(nodeId: string, commentId: string, etag: string, idempotencyKey?: string): Promise<AnchoredComment>
    reopen(nodeId: string, commentId: string, etag: string, idempotencyKey?: string): Promise<AnchoredComment>
    reanchor(nodeId: string, commentId: string, anchor: CommentAnchorInput, anchorEtag: string, idempotencyKey?: string): Promise<AnchoredComment>
    remove(nodeId: string, commentId: string, etag: string): Promise<void>
  }
  revisions?: {
    list(nodeId: string): Promise<DocumentRevisionSummary[]>
    restore(nodeId: string, revisionId: string, etag?: string, idempotencyKey?: string): Promise<void>
  }
  exchange: {
    register(nodeId: string, input: RegisterExchangeJobPayload | FormData, idempotencyKey?: string): Promise<ExchangeJob>
    status(nodeId: string, jobId: string, includePreview?: boolean): Promise<ExchangeJob>
    fileUrl(nodeId: string, jobId: string): string
    download(nodeId: string, jobId: string): Promise<Blob>
    apply(nodeId: string, jobId: string, input: ApplyExchangeImportPayload, idempotencyKey?: string): Promise<ApplyExchangeReceipt>
    releases?: {
      page?(nodeId: string, query?: { per_page?: number; cursor?: string | null; include_revoked?: boolean; include_expired?: boolean }): Promise<CursorPage<DocumentRelease>>
      list(nodeId: string, query?: { include_revoked?: boolean; include_expired?: boolean }): Promise<DocumentRelease[]>
      create(nodeId: string, input?: CreateReleasePayload, idempotencyKey?: string): Promise<DocumentRelease>
      show(nodeId: string, releaseId: string): Promise<DocumentRelease>
      fileUrl(nodeId: string, releaseId: string): string
      download(nodeId: string, releaseId: string): Promise<Blob>
      revoke(nodeId: string, releaseId: string, input?: RevokeReleasePayload, idempotencyKey?: string): Promise<DocumentRelease>
    }
  }
  suggestions?: {
    page?(nodeId: string, query?: { per_page?: number; cursor?: string | null; proposal_id?: string | null; include_stale_generations?: boolean; open_only?: boolean }): Promise<CursorPage<DocumentSuggestion>>
    capabilities(nodeId: string): Promise<SuggestionCapabilities>
    list(nodeId: string, query?: { proposal_id?: string | null; include_stale_generations?: boolean }): Promise<DocumentSuggestion[]>
    save(nodeId: string, input: SaveSuggestionPayload, idempotencyKey?: string): Promise<DocumentSuggestion>
    accept(nodeId: string, suggestionId: string, payload: DecideSuggestionPayload, idempotencyKey?: string): Promise<DocumentSuggestion>
    reject(nodeId: string, suggestionId: string, payload: DecideSuggestionPayload, idempotencyKey?: string): Promise<DocumentSuggestion>
    acceptGroup(nodeId: string, groupId: string, payload: DecideGroupSuggestionsPayload, idempotencyKey?: string): Promise<DocumentSuggestion[]>
    rejectGroup(nodeId: string, groupId: string, payload: DecideGroupSuggestionsPayload, idempotencyKey?: string): Promise<DocumentSuggestion[]>
    bulkAccept?(nodeId: string, payload: BulkDecideSuggestionsPayload, idempotencyKey?: string): Promise<DocumentSuggestion[]>
    bulkReject?(nodeId: string, payload: BulkDecideSuggestionsPayload, idempotencyKey?: string): Promise<DocumentSuggestion[]>
  }
}

/**
 * Return the workflow receipt or reload the winning assignment after a conflicting delivery.
 * The original low-level recordOutcome method still throws on every conflict.
 */
export async function recordApprovalOutcome<Input extends Pick<RecordApprovalOutcomePayload, 'state'>>(
  approvals: {
    recordOutcome: (nodeId: string, approvalId: string, input: Input, key: string) => Promise<RevisionApproval>
    list: (nodeId: string) => Promise<RevisionApproval[]>
  },
  nodeId: string,
  approvalId: string,
  input: Input & { state: Exclude<RecordApprovalOutcomePayload['state'], 'expired'> },
  idempotencyKey: string,
): Promise<{ kind: 'recorded'; approval: RevisionApproval } | { kind: 'conflict'; approval: RevisionApproval | null }> {
  try {
    const approval = await approvals.recordOutcome(nodeId, approvalId, input, idempotencyKey)
    return { kind: 'recorded', approval }
  } catch (error) {
    if (!(error instanceof ReviewApiError) || error.status !== 409 || error.code !== 'revision_approval_conflict') {
      throw error
    }
    const current = await approvals.list(nodeId)
    return { kind: 'conflict', approval: current.find(item => item.id === approvalId) ?? null }
  }
}

export function createReviewClient(options: ReviewClientOptions | Transport = {}) {
  const config = 'json' in options ? { transport: options } : options
  let transport = config.transport

  async function send<T>(run: (transport: Transport) => Promise<T>): Promise<T> {
    // Keep the peer optional for standalone diff and local export consumers.
    if (!transport) {
      const { createTransport } = await import('@vaulter/vue')
      transport ??= createTransport({ ...config, fetch: withReviewProblems(config.fetch) })
    }
    try {
      return await run(transport)
    } catch (error) {
      if (isVaulterApiError(error)) {
        throw new ReviewApiError(error)
      }
      throw error
    }
  }

  function request<T>(method: string, path: string, init?: RequestInitLike): Promise<T> {
    return send(client => client.json<T>(method, path, init))
  }

  function files(resource: string) {
    const path = (nodeId: string, id: string) => `/documents/${nodeId}/${resource}/${id}/file`
    return {
      fileUrl(nodeId: string, id: string) {
        const file = path(nodeId, id)
        // fileUrl is synchronous, including before the optional peer has loaded.
        return transport?.url(file) ?? (config.baseUrl ?? '/api/vaulter/v1').replace(/\/+$/, '') + file
      },
      download: (nodeId: string, id: string) =>
        send(async client => (await client.raw('GET', path(nodeId, id), { accept: '*/*' })).blob()),
    }
  }

  return {
    pins: {
      page: (nodeId, query = {}) => request<CursorPage<RevisionPin>>('GET', `/review/documents/${nodeId}/pins`, { query: { ...query, per_page: query.per_page ?? 50 } }),
      list: async (nodeId, includeExpired) =>
        (await request<{ data: RevisionPin[] }>('GET', `/review/documents/${nodeId}/pins`, {
          query: includeExpired ? { include_expired: true } : undefined,
        })).data,
      pin: async (nodeId, revisionId, input, idempotencyKey) =>
        (await request<{ data: RevisionPin }>('POST', `/review/documents/${nodeId}/revisions/${revisionId}/pin`, {
          json: input ?? {},
          idempotencyKey,
        })).data,
      unpin: (nodeId, revisionId, releaseRetention, idempotencyKey) =>
        request<void>('DELETE', `/review/documents/${nodeId}/revisions/${revisionId}/pin`, {
          query: releaseRetention ? { release_retention: true } : undefined,
          idempotencyKey,
        }),
      preview: async (nodeId, revisionId) =>
        (await request<{ data: RevisionPreview }>('GET', `/review/documents/${nodeId}/revisions/${revisionId}/preview`)).data,
      compare: async (nodeId, fromRevisionId, toRevisionId) =>
        (await request<{ data: RevisionCompare }>('GET', `/review/documents/${nodeId}/compare`, {
          query: { from: fromRevisionId, ...(toRevisionId ? { to: toRevisionId } : {}) },
        })).data,
    },
    holds: {
      page: (nodeId, query = {}) => request<CursorPage<RevisionHold>>('GET', `/review/documents/${nodeId}/holds`, { query: { ...query, per_page: query.per_page ?? 50 } }),
      list: async (nodeId, query) =>
        (await request<{ data: RevisionHold[] }>('GET', `/review/documents/${nodeId}/holds`, {
          query: {
            ...(query?.include_released ? { include_released: true } : {}),
            ...(query?.include_expired ? { include_expired: true } : {}),
          },
        })).data,
      acquire: async (nodeId, revisionId, input, idempotencyKey) =>
        (await request<{ data: RevisionHold }>('POST', `/review/documents/${nodeId}/revisions/${revisionId}/holds`, {
          json: input,
          idempotencyKey,
        })).data,
      release: (nodeId, holdId, releaseRetention, idempotencyKey) =>
        request<void>('DELETE', `/review/documents/${nodeId}/holds/${holdId}`, {
          query: releaseRetention ? { release_retention: true } : undefined,
          idempotencyKey,
        }),
    },
    approvals: {
      page: (nodeId, query = {}) => request<CursorPage<RevisionApproval>>('GET', `/review/documents/${nodeId}/approvals`, { query: { ...query, per_page: query.per_page ?? 50 } }),
      list: async (nodeId) =>
        (await request<{ data: RevisionApproval[] }>('GET', `/review/documents/${nodeId}/approvals`)).data,
      bind: async (nodeId, revisionId, input, idempotencyKey) =>
        (await request<{ data: RevisionApproval }>('POST', `/review/documents/${nodeId}/revisions/${revisionId}/approvals`, {
          json: input,
          idempotencyKey,
        })).data,
      recordOutcome: async (nodeId, approvalId, input, idempotencyKey) =>
        (await request<{ data: RevisionApproval }>('POST', `/review/documents/${nodeId}/approvals/${approvalId}/outcome`, {
          json: input,
          idempotencyKey,
        })).data,
    },
    comments: {
      list: (nodeId, query) =>
        request<CursorPage<AnchoredComment>>('GET', `/review/nodes/${nodeId}/comments`, {
          query: query ? { status: query.status, cursor: query.cursor, per_page: query.per_page } : undefined,
        }),
      add: async (nodeId, input, idempotencyKey) =>
        (await request<{ data: AnchoredComment }>('POST', `/review/nodes/${nodeId}/comments`, {
          json: input,
          idempotencyKey,
        })).data,
      edit: async (nodeId, commentId, body, etag, idempotencyKey) =>
        (await request<{ data: AnchoredComment }>('PATCH', `/review/nodes/${nodeId}/comments/${commentId}`, {
          json: { body },
          etag,
          idempotencyKey,
        })).data,
      archive: async (nodeId, commentId, archived, etag, idempotencyKey) =>
        (await request<{ data: AnchoredComment }>('POST', `/review/nodes/${nodeId}/comments/${commentId}/archive`, {
          json: { archived },
          etag,
          idempotencyKey,
        })).data,
      resolve: async (nodeId, commentId, etag, idempotencyKey) =>
        (await request<{ data: AnchoredComment }>('POST', `/review/nodes/${nodeId}/comments/${commentId}/resolve`, {
          etag,
          idempotencyKey,
        })).data,
      reopen: async (nodeId, commentId, etag, idempotencyKey) =>
        (await request<{ data: AnchoredComment }>('POST', `/review/nodes/${nodeId}/comments/${commentId}/reopen`, {
          etag,
          idempotencyKey,
        })).data,
      reanchor: async (nodeId, commentId, anchor, anchorEtag, idempotencyKey) =>
        (await request<{ data: AnchoredComment }>('POST', `/review/nodes/${nodeId}/comments/${commentId}/reanchor`, {
          json: anchor,
          etag: anchorEtag,
          idempotencyKey,
        })).data,
      remove: (nodeId, commentId, etag) =>
        request<void>('DELETE', `/review/nodes/${nodeId}/comments/${commentId}`, { etag }),
    },
    revisions: {
      list: async (nodeId) =>
        (await request<{ data: DocumentRevisionSummary[] }>('GET', `/documents/${nodeId}/revisions`)).data,
      restore: (nodeId, revisionId, etag, idempotencyKey) =>
        request<void>('POST', `/documents/${nodeId}/revisions/${revisionId}/restore`, {
          etag,
          idempotencyKey,
        }),
    },
    exchange: {
      register: async (nodeId, input, idempotencyKey) => {
        const isForm = typeof FormData !== 'undefined' && input instanceof FormData
        return (
          await request<{ data: ExchangeJob }>('POST', `/documents/${nodeId}/exchange-jobs`, {
            ...(isForm ? { body: input } : { json: input }),
            idempotencyKey,
          })
        ).data
      },
      status: async (nodeId, jobId, includePreview = true) =>
        (
          await request<{ data: ExchangeJob }>('GET', `/documents/${nodeId}/exchange-jobs/${jobId}`, {
            query: includePreview ? { include_preview: 1 } : { include_preview: 0 },
          })
        ).data,
      ...files('exchange-jobs'),
      apply: async (nodeId, jobId, input, idempotencyKey) =>
        (
          await request<{ data: ApplyExchangeReceipt }>('POST', `/documents/${nodeId}/exchange-jobs/${jobId}/apply`, {
            json: input,
            idempotencyKey,
          })
        ).data,
      releases: {
        page: (nodeId, query = {}) => request<CursorPage<DocumentRelease>>('GET', `/documents/${nodeId}/releases`, { query: { ...query, per_page: query.per_page ?? 50 } }),
        list: async (nodeId, query) =>
          (await request<{ data: DocumentRelease[] }>('GET', `/documents/${nodeId}/releases`, {
            query: {
              ...(query?.include_revoked !== undefined ? { include_revoked: query.include_revoked } : {}),
              ...(query?.include_expired !== undefined ? { include_expired: query.include_expired } : {}),
            },
          })).data,
        create: async (nodeId, input, idempotencyKey) =>
          (await request<{ data: DocumentRelease }>('POST', `/documents/${nodeId}/releases`, {
            json: input ?? {},
            idempotencyKey,
          })).data,
        show: async (nodeId, releaseId) =>
          (await request<{ data: DocumentRelease }>('GET', `/documents/${nodeId}/releases/${releaseId}`)).data,
        ...files('releases'),
        revoke: async (nodeId, releaseId, input, idempotencyKey) =>
          (await request<{ data: DocumentRelease }>('POST', `/documents/${nodeId}/releases/${releaseId}/revoke`, {
            json: input ?? {},
            idempotencyKey,
          })).data,
      },
    },
    suggestions: {
      page: (nodeId, query = {}) => request<CursorPage<DocumentSuggestion>>('GET', `/review/documents/${nodeId}/suggestions`, { query: { ...query, per_page: query.per_page ?? 50 } }),
      capabilities: async (nodeId) =>
        (
          await request<{ data: SuggestionCapabilities }>(
            'GET',
            `/review/documents/${nodeId}/suggestions/capabilities`,
          )
        ).data,
      list: async (nodeId, query) =>
        (
          await request<{ data: DocumentSuggestion[] }>('GET', `/review/documents/${nodeId}/suggestions`, {
            query: {
              ...(query?.proposal_id ? { proposal_id: query.proposal_id } : {}),
              ...(query?.include_stale_generations ? { include_stale_generations: 1 } : {}),
            },
          })
        ).data,
      save: async (nodeId, input, idempotencyKey) =>
        (
          await request<{ data: DocumentSuggestion }>('POST', `/review/documents/${nodeId}/suggestions`, {
            json: input,
            idempotencyKey,
          })
        ).data,
      accept: async (nodeId, suggestionId, payload, idempotencyKey) =>
        (
          await request<{ data: DocumentSuggestion }>('POST', `/review/documents/${nodeId}/suggestions/${suggestionId}/accept`, {
            json: payload,
            idempotencyKey,
          })
        ).data,
      reject: async (nodeId, suggestionId, payload, idempotencyKey) =>
        (
          await request<{ data: DocumentSuggestion }>('POST', `/review/documents/${nodeId}/suggestions/${suggestionId}/reject`, {
            json: payload,
            idempotencyKey,
          })
        ).data,
      acceptGroup: async (nodeId, groupId, payload, idempotencyKey) =>
        (
          await request<{ data: DocumentSuggestion[] }>('POST', `/review/documents/${nodeId}/suggestions/groups/${groupId}/accept`, {
            json: payload,
            idempotencyKey,
          })
        ).data,
      rejectGroup: async (nodeId, groupId, payload, idempotencyKey) =>
        (
          await request<{ data: DocumentSuggestion[] }>('POST', `/review/documents/${nodeId}/suggestions/groups/${groupId}/reject`, {
            json: payload,
            idempotencyKey,
          })
        ).data,
      bulkAccept: async (nodeId, payload, idempotencyKey) =>
        (
          await request<{ data: DocumentSuggestion[] }>('POST', `/review/documents/${nodeId}/suggestions/bulk/accept`, {
            json: payload,
            idempotencyKey,
          })
        ).data,
      bulkReject: async (nodeId, payload, idempotencyKey) =>
        (
          await request<{ data: DocumentSuggestion[] }>('POST', `/review/documents/${nodeId}/suggestions/bulk/reject`, {
            json: payload,
            idempotencyKey,
          })
        ).data,
    },
  } satisfies ReviewClient
}

export const vaulterReviewClientKey: InjectionKey<ReviewClient> = Symbol('vaulter.review.client')

export function provideReviewClient(clientOrOptions?: ReviewClient | ReviewClientOptions | Transport): ReviewClient {
  const client = clientOrOptions && 'comments' in clientOrOptions
    ? clientOrOptions
    : createReviewClient(clientOrOptions)
  provide(vaulterReviewClientKey, client)
  return client
}

export function useReviewClient(): ReviewClient {
  const injected = inject(vaulterReviewClientKey, null)
  return injected ?? createReviewClient()
}
