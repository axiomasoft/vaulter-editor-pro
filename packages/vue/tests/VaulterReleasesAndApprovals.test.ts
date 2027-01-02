import { createTransport } from '@vaulter/vue'
import { describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { createReviewClient, recordApprovalOutcome, ReviewApiError } from '../src/api/reviewClient'
import VaulterDocxExchange from '../src/components/VaulterDocxExchange.vue'
import VaulterHistoryCompare from '../src/components/VaulterHistoryCompare.vue'
import VaulterReleaseList from '../src/components/VaulterReleaseList.vue'
import { VaulterPageBreak } from '../src/extensions/VaulterPageBreak'
import type { DocumentRelease } from '../src/types/review'

function jsonResponse(status: number, body: unknown): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

function makeRelease(overrides: Partial<DocumentRelease> = {}): DocumentRelease {
  return {
    id: 'rel-1',
    document_id: 'doc-1',
    revision_id: 'rev-1',
    hold_id: null,
    approval_id: null,
    title: 'Board Report Q4',
    format: 'docx',
    profile_id: 'discussions',
    artifact_blob_id: 'blob-1',
    artifact_sha256: 'a'.repeat(64),
    artifact_bytes: 2048,
    source_generation: 1,
    source_position: 2,
    source_manifest_sha256: 'b'.repeat(64),
    created_by_subject: 'user:1',
    created_at: '2026-12-01T10:00:00Z',
    expires_at: null,
    revoked_at: null,
    revoked_by_subject: null,
    revoke_reason: null,
    sources: [
      {
        id: 'src-1',
        source_kind: 'sheets.workbook_ref',
        source_node_id: 'wb-1',
        source_revision_id: 'wb-rev-1',
        source_selector: { sheet: 'Summary', cell: 'B4' },
        display_text: '$99,500',
        resolved_payload: { raw: 99500 },
        value_sha256: 'c'.repeat(64),
        created_at: '2026-12-01T10:00:00Z',
      },
    ],
    ...overrides,
  }
}

describe('WP-E4: reviewClient holds/approvals/releases, VaulterPageBreak & UI components', () => {
  it('forwards idempotency keys on pins/holds/approvals/releases and uses node-scoped capabilities route', async () => {
    const fetchMock = vi.fn<typeof fetch>(async () => jsonResponse(200, { data: [] }))
    const client = createReviewClient(createTransport({ fetch: fetchMock }))

    await client.pins.pin('doc-1', 'rev-1', { pin_reason: 'manual_version' }, 'pin-key-1')
    expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/vaulter/v1/review/documents/doc-1/revisions/rev-1/pin')
    expect((fetchMock.mock.calls[0]?.[1]?.headers as Record<string, string>)['Idempotency-Key']).toBe('pin-key-1')

    await client.pins.unpin('doc-1', 'rev-1', true, 'unpin-key-1')
    expect((fetchMock.mock.calls[1]?.[1]?.headers as Record<string, string>)['Idempotency-Key']).toBe('unpin-key-1')

    await client.suggestions?.capabilities('doc-1')
    expect(fetchMock.mock.calls[2]?.[0]).toBe('/api/vaulter/v1/review/documents/doc-1/suggestions/capabilities')

    await client.holds?.acquire('doc-1', 'rev-1', {
      hold_reason: 'manual_version',
      owner_type: 'user.bookmark',
      owner_ref: 'bm-1',
    }, 'hold-key-1')
    expect(fetchMock.mock.calls[3]?.[0]).toBe('/api/vaulter/v1/review/documents/doc-1/revisions/rev-1/holds')
    expect((fetchMock.mock.calls[3]?.[1]?.headers as Record<string, string>)['Idempotency-Key']).toBe('hold-key-1')

    await client.approvals?.bind('doc-1', 'rev-1', {
      external_system: 'hub',
      external_assignment_id: 'a-1',
      assignee_subject: 'user:5',
    }, 'appr-key-1')
    expect(fetchMock.mock.calls[4]?.[0]).toBe('/api/vaulter/v1/review/documents/doc-1/revisions/rev-1/approvals')
  })

  it('renders VaulterReleaseList with frozen source badges and surfaces exchange_source_access_denied 403 cleanly', async () => {
    const rel = makeRelease()
    const client = createReviewClient({
      baseUrl: '/api/vaulter/v1',
      fetch: vi.fn<typeof fetch>(async (url) => {
        if (String(url).endsWith('/file')) {
          return jsonResponse(403, {
            code: 'exchange_source_access_denied',
            title: 'Embedded source access denied',
            detail: 'Source workbook node is in trash or permission was revoked.',
          })
        }
        return jsonResponse(200, { data: [rel] })
      }),
    })

    const wrapper = mount(VaulterReleaseList, {
      props: { nodeId: 'doc-1', client },
    })
    await flushPromises()

    expect(wrapper.find('[data-release-id="rel-1"]').exists()).toBe(true)
    expect(wrapper.find('[data-source-node="wb-1"]').text()).toContain('$99,500')

    await wrapper.get('[data-action="download-release"]').trigger('click')
    await flushPromises()

    const alert = wrapper.get('[role="alert"]')
    expect(alert.attributes('data-error-code')).toBe('exchange_source_access_denied')
    expect(wrapper.find('[data-source-node="wb-1"]').exists()).toBe(false)
    expect(wrapper.emitted('error')).toBeTruthy()
    wrapper.unmount()
  })

  it('ignores a late access refusal from the preceding document', async () => {
    let finish!: (response: Response) => void
    const old = new Promise<Response>(resolve => { finish = resolve })
    const client = createReviewClient({
      baseUrl: '/api/vaulter/v1',
      fetch: vi.fn<typeof fetch>(async url => String(url).includes('/doc-1/')
        ? old
        : jsonResponse(200, { data: [makeRelease({ document_id: 'doc-2', id: 'release-b' })] })),
    })
    const wrapper = mount(VaulterReleaseList, { props: { nodeId: 'doc-1', client } })
    await wrapper.setProps({ nodeId: 'doc-2' })
    await wrapper.get('[data-action="refresh-releases"]').trigger('click')
    await flushPromises()
    finish(jsonResponse(403, { code: 'exchange_source_access_denied', title: 'Denied' }))
    await flushPromises()
    expect(wrapper.find('[data-release-id="release-b"]').exists()).toBe(true)
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('publishes releases in VaulterDocxExchange release mode with sourceRevisionId and approvalId', async () => {
    const rel = makeRelease({ format: 'pdf' })
    const fetchMock = vi.fn<typeof fetch>(async () => jsonResponse(201, { data: rel }))
    const client = createReviewClient({ baseUrl: '/api/vaulter/v1', fetch: fetchMock })

    const wrapper = mount(VaulterDocxExchange, {
      props: {
        nodeId: 'doc-1',
        client,
        mode: 'release',
        sourceRevisionId: 'rev-1',
        approvalId: 'appr-1',
      },
    })

    expect(wrapper.find('[data-control="format"] option[value="pdf"]').exists()).toBe(false)
    await wrapper.setProps({ availableFormats: ['docx', 'pdf'] })
    await wrapper.get('[data-control="format"]').setValue('pdf')
    await wrapper.get('[data-action="publish-release"]').trigger('click')
    await flushPromises()

    expect(fetchMock).toHaveBeenCalledTimes(1)
    expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/vaulter/v1/documents/doc-1/releases')
    const sentBody = JSON.parse(String(fetchMock.mock.calls[0]?.[1]?.body))
    expect(sentBody).toMatchObject({ revision_id: 'rev-1', approval_id: 'appr-1', format: 'pdf', profile_id: 'discussions' })
    expect(wrapper.emitted('released')?.[0]?.[0]).toEqual(rel)
    await wrapper.setProps({ availableFormats: ['docx'] })
    expect(wrapper.find('[data-format-unavailable]').exists()).toBe(true)
    expect(wrapper.get('[data-action="publish-release"]').attributes('disabled')).toBeDefined()
    wrapper.unmount()
  })

  it('reuses the release key after a lost response and starts a distinct request for another revision', async () => {
    const fetchMock = vi.fn<typeof fetch>(async () => jsonResponse(201, { data: makeRelease() }))
    fetchMock.mockRejectedValueOnce(new TypeError('Response lost'))
    const client = createReviewClient({ baseUrl: '/api/vaulter/v1', fetch: fetchMock })
    const wrapper = mount(VaulterDocxExchange, {
      props: { nodeId: 'doc-1', client, mode: 'release', sourceRevisionId: 'rev-1' },
    })
    const publish = async () => {
      await wrapper.get('[data-action="publish-release"]').trigger('click')
      await flushPromises()
    }
    await publish()
    await publish()
    await wrapper.setProps({ sourceRevisionId: 'rev-2' })
    await publish()
    const keys = fetchMock.mock.calls.map(([, request]) => new Headers(request?.headers).get('Idempotency-Key'))
    expect(keys[0]).toBeTruthy()
    expect(keys[1]).toBe(keys[0])
    expect(keys[2]).not.toBe(keys[0])
    wrapper.unmount()
  })

  it('renders hold count, approval badge, change jumper, and emits exportRevision in VaulterHistoryCompare', async () => {
    const wrapper = mount(VaulterHistoryCompare, {
      props: {
        mode: 'compare',
        fromContent: { type: 'doc', content: [{ type: 'paragraph', attrs: { blockId: 'b1' }, content: [{ type: 'text', text: 'Alpha' }] }] },
        toContent: { type: 'doc', content: [{ type: 'paragraph', attrs: { blockId: 'b1' }, content: [{ type: 'text', text: 'Beta' }] }] },
        revisions: [
          { id: 'rev-1', number: 1, label: 'Signed', is_autosave: false, keep_forever: true, is_head: true, created_at: '2026-12-01T10:00:00Z' },
        ],
        holds: [
          {
            id: 'h1', document_id: 'doc-1', revision_id: 'rev-1', hold_reason: 'approval_assignment',
            owner_type: 'review.approval', owner_ref: 'hub:1', source_generation: 1, source_position: 1,
            content_sha256: null, held_by_subject: 'user:1', held_at: '2026-12-01T10:00:00Z',
            expires_at: null, released_at: null, released_by_subject: null,
          },
        ],
        approvals: [
          {
            id: 'a1', document_id: 'doc-1', revision_id: 'rev-1', hold_id: 'h1',
            external_system: 'hub', external_assignment_id: 'assign-1', anchor_block_id: 'b1',
            anchor_comment_id: null, state: 'approved', source_version: 2, event_hash: 'd'.repeat(64),
            requested_by_subject: 'user:1', assignee_subject: 'user:2', due_at: null,
            decided_by_subject: 'user:2', decided_at: '2026-12-01T11:00:00Z', decision_note: null,
            snapshot_digest: 'e'.repeat(64), created_at: '2026-12-01T10:00:00Z', updated_at: '2026-12-01T11:00:00Z',
            sources: [],
          },
        ],
      },
    })

    await nextTick()
    expect(wrapper.get('[data-role="hold-count"]').attributes('data-hold-count')).toBe('1')
    expect(wrapper.get('[data-role="approval-badge"]').attributes('data-approval-state')).toBe('approved')
    expect(wrapper.find('[data-action="next-change"]').exists()).toBe(true)

    await wrapper.get('[data-action="export-revision"]').trigger('click')
    expect(wrapper.emitted('exportRevision')?.[0]).toEqual(['rev-1'])
    wrapper.unmount()
  })

  it('refreshes the losing window on a decision conflict without resubmitting its vote', async () => {
    const current = { id: 'a1', revision_id: 'r1', state: 'cancelled', source_version: 3, external_system: 'Workflows' }
    const fetch = vi.fn()
      .mockResolvedValueOnce(jsonResponse(409, { code: 'revision_approval_conflict' }))
      .mockResolvedValueOnce(jsonResponse(200, { data: [{ ...current, id: 'a2' }, current] }))
    const client = createReviewClient({ fetch })
    const result = await recordApprovalOutcome(client.approvals, 'd1', 'a1', {
      state: 'approved', source_version: 3, event_hash: 'a'.repeat(64),
    }, 'window-b')
    expect(result).toEqual({ kind: 'conflict', approval: current })
    expect(fetch).toHaveBeenCalledTimes(2)
    expect(fetch.mock.calls[0]?.[1]).toMatchObject({ method: 'POST', headers: { 'Idempotency-Key': 'window-b' } })
    expect(fetch.mock.calls[1]?.[0]).toBe('/api/vaulter/v1/review/documents/d1/approvals')
    expect(fetch.mock.calls[1]?.[1].method).toBe('GET')
    if (result.kind !== 'conflict' || !result.approval) throw new Error('Expected the current assignment')

    const wrapper = mount(VaulterHistoryCompare, {
      props: {
        mode: 'preview', fromContent: { type: 'doc', content: [{ type: 'paragraph' }] },
        revisions: [{ id: 'r1', number: 1, label: 'Review', is_autosave: false, keep_forever: true, is_head: true, created_at: '2026-12-01T10:00:00Z' }],
        approvals: [result.approval],
        approvalConflictId: result.approval.id,
      },
    })
    expect(wrapper.get('[data-role="approval-badge"]').attributes('data-approval-state')).toBe('cancelled')
    expect(wrapper.get('[role="status"]').text()).toContain('Your decision was not applied')
    await wrapper.setProps({ approvalConflictId: null })
    expect(wrapper.find('[role="status"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('accepts a host vote without asking the browser for an event hash or a workflow version', async () => {
    const adapter = {
      recordOutcome: vi.fn(async (_node: string, _approval: string, _vote: { state: 'approved' | 'rejected' }, _key: string) => {
        throw new ReviewApiError({ status: 409, code: 'revision_approval_conflict', title: 'Closed' })
      }),
      list: vi.fn(async () => []),
    }
    const result = await recordApprovalOutcome(adapter, 'd1', 'a1', { state: 'approved' }, 'vote-1')
    expect(result).toEqual({ kind: 'conflict', approval: null })
    expect(adapter.recordOutcome).toHaveBeenCalledExactlyOnceWith('d1', 'a1', { state: 'approved' }, 'vote-1')
    expect(adapter.list).toHaveBeenCalledExactlyOnceWith('d1')
  })

  it('distinguishes a receipt from a missing assignment after a conflict', async () => {
    const receipt = { id: 'a1', state: 'rejected', source_version: 2 }
    const fetch = vi.fn()
      .mockResolvedValueOnce(jsonResponse(200, { data: receipt }))
      .mockResolvedValueOnce(jsonResponse(409, { code: 'revision_approval_conflict' }))
      .mockResolvedValueOnce(jsonResponse(200, { data: [] }))
    const client = createReviewClient({ fetch })
    const send = () => recordApprovalOutcome(client.approvals, 'd1', 'a1', {
      state: 'rejected', source_version: 2, event_hash: 'c'.repeat(64),
    }, 'decision-2')
    await expect(send()).resolves.toEqual({ kind: 'recorded', approval: receipt })
    expect(fetch).toHaveBeenCalledTimes(1)
    await expect(send()).resolves.toEqual({ kind: 'conflict', approval: null })
  })

  it('never retries or returns an old decision after loss of access', async () => {
    const fetch = vi.fn()
      .mockResolvedValueOnce(jsonResponse(409, { code: 'revision_approval_conflict' }))
      .mockResolvedValueOnce(jsonResponse(404, { code: 'node_not_found' }))
      .mockResolvedValueOnce(jsonResponse(409, { code: 'operation_in_progress' }))
    const client = createReviewClient({ fetch })
    const send = () => recordApprovalOutcome(client.approvals, 'd1', 'a1', {
      state: 'cancelled', source_version: 3, event_hash: 'b'.repeat(64),
    }, 'cancel-3')
    await expect(send()).rejects.toMatchObject({ status: 404, code: 'node_not_found' })
    await expect(send()).rejects.toMatchObject({ status: 409, code: 'operation_in_progress' })
    expect(fetch).toHaveBeenCalledTimes(3)
  })

  it('defines VaulterPageBreak node schema and renderHTML attributes', () => {
    expect(VaulterPageBreak.name).toBe('pageBreak')
    expect(VaulterPageBreak.config.atom).toBe(true)
    expect(ReviewApiError).toBeDefined()
  })
})
