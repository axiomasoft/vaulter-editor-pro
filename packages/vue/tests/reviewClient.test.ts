import { createTransport, VaulterApiError } from '@vaulter/vue'
import { expect, it, vi } from 'vitest'
import { createReviewClient, ReviewApiError, withReviewProblems } from '../src/index'

it('requests the paged envelope from history endpoints and forwards filters and page sizes', async () => {
  const fetch = vi.fn<typeof globalThis.fetch>(async () => new Response(JSON.stringify({ data: [], meta: { next_cursor: null } })))
  const client = createReviewClient({ fetch })
  await client.pins.page('doc')
  expect(fetch.mock.calls[0][0]).toContain('/pins?per_page=50')
  await client.suggestions.page('doc', { cursor: 'cursor' })
  expect(fetch.mock.calls[1][0]).toContain('/suggestions?cursor=cursor&per_page=50')
  await client.approvals.page('doc')
  expect(fetch.mock.calls[2][0]).toContain('/approvals?per_page=50')
  await client.holds.page('doc', { include_released: true, per_page: 2 })
  expect(fetch.mock.calls[3][0]).toContain('/holds?include_released=true&per_page=2')
  await client.exchange.releases.page('doc', { include_revoked: false, cursor: 'cursor' })
  expect(fetch.mock.calls[4][0]).toContain('/releases?include_revoked=false&cursor=cursor&per_page=50')
})

it('uses the supplied transport for JSON, multipart bodies and both file endpoints', async () => {
  const fetch = vi.fn<typeof globalThis.fetch>(async url =>
    String(url).endsWith('/file') ? new Response('file contents') : Response.json({ data: { id: 'item' } }),
  )
  const transport = createTransport({ baseUrl: '/host/api/', fetch })
  const json = vi.spyOn(transport, 'json')
  const raw = vi.spyOn(transport, 'raw')
  const url = vi.spyOn(transport, 'url')
  const client = createReviewClient(transport)

  await expect(client.comments.edit('n', 'c', 'Updated', '"v2"', 'key')).resolves.toEqual({ id: 'item' })
  expect(json).toHaveBeenCalledWith('PATCH', '/review/nodes/n/comments/c', {
    json: { body: 'Updated' }, etag: '"v2"', idempotencyKey: 'key',
  })
  const body = new FormData()
  body.append('kind', 'import')
  await client.exchange.register('n', body, 'upload')
  expect(fetch.mock.calls[1][1]?.body).toBe(body)
  expect(fetch.mock.calls[1][1]?.headers).not.toHaveProperty('Content-Type')

  for (const [api, route] of [[client.exchange, 'exchange-jobs'], [client.exchange.releases, 'releases']] as const) {
    const path = `/documents/n/${route}/id/file`
    expect(api.fileUrl('n', 'id')).toBe(`/host/api${path}`)
    expect(url).toHaveBeenCalledWith(path)
    expect(await (await api.download('n', 'id')).text()).toBe('file contents')
    expect(raw).toHaveBeenCalledWith('GET', path, { accept: '*/*' })
  }
})

it('adapts legacy options, including rotating headers, to a single shared transport', async () => {
  const fetch = vi.fn<typeof globalThis.fetch>()
    .mockResolvedValueOnce(Response.json({ data: { id: 'c' } }))
    .mockResolvedValueOnce(new Response(null, { status: 204 }))
    .mockResolvedValueOnce(new Response('file'))
  let token = 'first'
  const client = createReviewClient({
    baseUrl: '/custom///', fetch, csrfToken: 'csrf', headers: () => ({ Authorization: token }),
  })
  const file = '/custom/documents/n/releases/r/file'
  expect(client.exchange.releases.fileUrl('n', 'r')).toBe(file)
  await client.comments.edit('n', 'c', 'New', '"etag"', 'key')
  expect(fetch).toHaveBeenCalledWith('/custom/review/nodes/n/comments/c', expect.objectContaining({
    method: 'PATCH', credentials: 'same-origin', body: JSON.stringify({ body: 'New' }),
    headers: expect.objectContaining({
      'If-Match': '"etag"', 'Idempotency-Key': 'key', 'Content-Type': 'application/json',
      Authorization: 'first', 'X-CSRF-TOKEN': 'csrf',
    }),
  }))
  await expect(client.comments.remove('n', 'c', '"v2"')).resolves.toBeUndefined()
  token = 'second'
  await client.exchange.releases.download('n', 'r')
  expect(fetch).toHaveBeenLastCalledWith(file, expect.objectContaining({
    headers: expect.objectContaining({ Authorization: 'second', 'X-CSRF-TOKEN': 'csrf' }),
  }))
})

it('keeps the transport version guard across JSON and download calls', async () => {
  const fetch = vi.fn<typeof globalThis.fetch>(async () =>
    Response.json({ data: [] }, { headers: { 'X-Vaulter-Api-Version': '2' } }),
  )
  const client = createReviewClient({ fetch })
  await expect(client.pins.list('n', false)).rejects.toMatchObject({ code: 'api_version_mismatch' })
  await expect(client.exchange.download('n', 'j')).rejects.toMatchObject({ code: 'api_version_mismatch' })
  expect(fetch).toHaveBeenCalledTimes(1)
})

it.each(['options', 'transport'])('retains the complete problem and shared cause with %s', async mode => {
  const problem = {
    type: 'urn:review:denied', code: 'permission_denied', title: 'Denied', detail: 'Access revoked',
    status: 403, request_id: 'request', retryable: 'after_refetch',
    errors: { source: ['revoked'] }, meta: { reason: 'policy' },
    future_field: { items: [1, null, false] }, message: 'untrusted', name: 'other',
  }
  const fetch = vi.fn<typeof globalThis.fetch>(async () => Response.json(problem, {
    status: 403, headers: { 'Content-Type': 'application/problem+json', 'Retry-After': '7' },
  }))
  const client = createReviewClient(mode === 'options'
    ? { fetch }
    : { transport: createTransport({ fetch: withReviewProblems(fetch) }) })
  for (const request of [
    () => client.pins.list('n', false),
    () => client.exchange.download('n', 'j'),
    () => client.exchange.releases.download('n', 'r'),
  ]) {
    const error = await request().catch(error => error)
    expect(error).toBeInstanceOf(ReviewApiError)
    expect(error).toMatchObject({
      name: 'ReviewApiError', message: 'Access revoked', status: 403, code: 'permission_denied',
      cause: { requestId: 'request', retryable: 'after_refetch', retryAfterSeconds: 7, errors: problem.errors },
    })
    expect(error.cause).toBeInstanceOf(VaulterApiError)
    expect(error.problem).toEqual(problem)
  }
})

it('preserves shared HTTP fallbacks and leaves non-API errors alone', async () => {
  const failure = new Error('offline')
  const fetch = vi.fn<typeof globalThis.fetch>()
    .mockResolvedValueOnce(new Response('denied', { status: 403 }))
    .mockRejectedValueOnce(failure)
  const client = createReviewClient(createTransport({ fetch }))
  await expect(client.exchange.download('n', 'j')).rejects.toMatchObject({
    name: 'ReviewApiError', code: 'http_403', status: 403, cause: expect.any(VaulterApiError),
  })
  await expect(client.pins.list('n', false)).rejects.toBe(failure)
})
