import { createApp, nextTick } from 'vue'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import * as v from 'valibot'
import { DEFAULT_RUNTIME_CONFIG, RuntimeConfigSchema } from '~/core/config/runtimeConfig'
import { provideWorkspaceChanges } from '~/composables/useWorkspaceChanges'
import { useShellStore } from '~/stores/shell.store'
import { createApiClient } from './createApiClient'
import { useSessionStore } from '~/stores/session.store'
import { createHttpTransport } from './httpClient'
import { setApiRuntime } from './clientSingleton'

const identity = {
  id: 'user', email: '', fullName: '', avatarUrl: null, locale: 'ru-RU', timezone: 'UTC',
}
const config = v.parse(RuntimeConfigSchema, { apiMode: 'live' })
const scope = { companyId: 'company', activeRoleId: 'old', idempotencyKey: 'key-1' }
const input = { company_id: 'company', role_id: 'new' }
const result = {
  company_id: 'company', active_role_id: 'new', role_code: 'member', role_revision: 4,
  session_epoch: 7, ui_capabilities_hash: 'hash',
}
const fetch = vi.fn<typeof globalThis.fetch>()
const assertion = vi.fn(async (refresh = false): Promise<string> => refresh ? 'fresh' : 'proof')

beforeEach(() => {
  setActivePinia(createPinia())
  document.cookie = 'XSRF-TOKEN=test; Path=/'
  vi.stubGlobal('localStorage', { getItem: () => null })
  vi.stubGlobal('fetch', fetch)
})
afterEach(() => {
  document.cookie = 'XSRF-TOKEN=; Max-Age=0; Path=/'
  vi.unstubAllGlobals()
  vi.resetAllMocks()
})

function client() {
  const api = createHttpTransport({ config, getAccessAssertion: assertion })
  const queryClient = new QueryClient()
  setApiRuntime({ api, config, queryClient })
  const session = useSessionStore()
  session.activeCompanyId = scope.companyId
  session.activeRoleId = scope.activeRoleId
  return { api, queryClient, session }
}

describe('registered cell transport', () => {
  const sourceScope = {
    companyId: '01973180-4600-7000-8000-000000000001',
    activeRoleId: '01973180-4600-7000-8000-000000000002',
    idempotencyKey: '01973180-4600-7000-8000-000000000003',
  }
  const taskId = '01973180-4600-7000-8000-000000000004'
  const message = {
    kind: 'message', space: 'messenger',
    channelId: '16a12e64-0b0c-47b6-9add-75708082438a', messageId: '01973180-4600-7000-8000-000000000005',
  } as const
  const fields = {
    title: 'Review', assigneeId: '01973180-4600-7000-8000-000000000006', requiresAcceptance: false,
    dueAt: '2027-01-02T10:00:00.000Z', projectId: null,
  }

  it('uses the owner task detail and opaque history cursor without inventing hidden fields', async () => {
    const { api } = client()
    const detail = { id: taskId, version: 4, actions: ['submit', 'timer_start'], activeTimer: null,
      attemptsSummary: { count: 2 }, checklistCount: 0 }
    const page = { items: [{ attemptNo: 1, version: 2, reviewState: 'returned' }], nextCursor: null }
    fetch.mockResolvedValueOnce(Response.json({ data: { ...detail, title: 'Title' } }))
      .mockResolvedValueOnce(Response.json(page))
    await expect(api.call('tasks.task.get', { id: taskId }, sourceScope)).resolves.toEqual({ data: detail })
    const history = { id: taskId, cursor: 'a+/=' }
    await expect(api.call('tasks.task.result_attempts', history, sourceScope)).resolves.toEqual(page)
    expect(fetch.mock.calls.map(([url]) => url)).toEqual([
      '/api/v1/tasks/tasks/' + taskId, '/api/v1/tasks/' + taskId + '/result-attempts?cursor=a%2B%2F%3D',
    ])
  })

  it.each([['files'], ['text'], ['url'], ['text', 'url'], [], undefined].map((formats) => ({ formats })))(
    'preserves the submit format projection %j without defaults', async ({ formats }) => {
      const { api } = client()
      const data = { id: taskId, version: 2, actions: ['submit'], resultFormats: formats }
      fetch.mockResolvedValueOnce(Response.json({ data }))
      const detail = await api.call('tasks.task.get', { id: taskId }, sourceScope)
      expect(detail.data.resultFormats).toEqual(formats)
    },
  )

  it('rejects unknown task result formats', async () => {
    const { api } = client()
    const data = { id: taskId, version: 2, actions: ['submit'], resultFormats: ['file'] }
    fetch.mockResolvedValueOnce(Response.json({ data }))
    await expect(api.call('tasks.task.get', { id: taskId }, sourceScope)).rejects.toThrow()
  })

  it.each(['start', 'pause', 'resume', 'complete'] as const)(
    'replays the original %s version and group row key when the reply is lost', async (action) => {
      const { api } = client()
      const receipt = { data: { id: taskId, version: 5,
        status: action === 'complete' ? 'done' : action === 'pause' ? 'waiting' : 'in_progress' } }
      const command = { id: taskId, version: 4 }
      const idempotencyKey = [crypto.randomUUID(), taskId, command.version].join('.')
      const headers = { ...sourceScope, idempotencyKey }
      fetch.mockRejectedValueOnce(new TypeError('reply lost')).mockResolvedValueOnce(Response.json(receipt))
      await expect(api.call(`tasks.task.${action}`, command, headers)).rejects.toThrow()
      await expect(api.call(`tasks.task.${action}`, command, headers)).resolves.toEqual(receipt)
      expect(fetch).toHaveBeenCalledTimes(2)
      for (const [url, init] of fetch.mock.calls) {
        expect(url).toBe('/api/v1/tasks/' + taskId + '/' + action)
        expect(init?.method).toBe('POST')
        expect(JSON.parse(String(init?.body))).toEqual({ version: 4 })
        expect(new Headers(init?.headers).get('Idempotency-Key')).toBe(idempotencyKey)
      }
    },
  )

  it('discards late history after a role switch', async () => {
    const { api, session } = client()
    session.activeCompanyId = sourceScope.companyId
    session.activeRoleId = sourceScope.activeRoleId
    const response = Promise.withResolvers<Response>()
    fetch.mockReturnValueOnce(response.promise)
    const pending = api.call('tasks.task.result_attempts', { id: taskId }, session.contextHeaders)
    await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(1))
    session.invalidateContext()
    response.resolve(Response.json({ items: [{ attemptNo: 1, version: 1, reviewState: 'pending',
      result: { text: 'private' } }], nextCursor: null }))
    await expect(pending).rejects.toMatchObject({ name: 'AbortError' })
  })

  it.each([{ text: 'Report' }, { url: 'https://example.test/totals' }])(
    'repeats submission with its unchanged task version, result and key for %j', async (result) => {
      const { api } = client()
      const command = { id: taskId, version: 4, result }
      const receipt = { data: { id: taskId, version: 5, status: 'review', attemptNo: 2, reviewState: 'pending' } }
      fetch.mockRejectedValueOnce(new TypeError('reply lost')).mockResolvedValueOnce(Response.json(receipt))
      await expect(api.call('tasks.task.submit', command, sourceScope)).rejects.toThrow()
      await expect(api.call('tasks.task.submit', command, sourceScope)).resolves.toEqual(receipt)
      expect(fetch).toHaveBeenCalledTimes(2)
      for (const [url, init] of fetch.mock.calls) {
        expect(url).toBe('/api/v1/tasks/' + taskId + '/submit')
        expect(init?.method).toBe('POST')
        expect(JSON.parse(String(init?.body))).toEqual({ version: 4, result })
        expect(new Headers(init?.headers).get('Idempotency-Key')).toBe(sourceScope.idempotencyKey)
      }
    },
  )

  it('rejects invalid results, unconfirmed cancellation and blank review reasons before transport', async () => {
    const { api } = client()
    const task = { id: taskId, version: 2 }
    for (const result of [{ files: [] }, { files: [{ nodeId: taskId, revisionId: 'bad' }] }, { text: '  ' }, { text: 'я'.repeat(8193) }, { url: 'http://example.test' },
      { url: 'https://user@example.test' }, { url: 'https://example.test', text: 'two' }]) {
      await expect(api.call('tasks.task.submit', { ...task, result }, sourceScope)).rejects.toThrow()
    }
    const review = { ...task, attemptNo: 1 }
    await expect(api.call('tasks.task.cancel', review, sourceScope)).rejects.toThrow()
    await expect(api.call('tasks.task.reject', { ...review, rejectReason: ' ' }, sourceScope)).rejects.toThrow()
    await expect(api.call('tasks.task.accept', review, { ...sourceScope, idempotencyKey: '' })).rejects.toThrow()
    expect(fetch).not.toHaveBeenCalled()
  })

  it('binds decisions to the correct task, version, attempt, status and review state', async () => {
    const { api } = client()
    const review = { id: taskId, version: 5, attemptNo: 2 }
    const accepted = { ...review, version: 6, status: 'done', reviewState: 'accepted' }
    for (const patch of [{ id: message.messageId }, { version: 5 }, { attemptNo: 1 }, { status: 'review' }, { reviewState: 'returned' }]) {
      fetch.mockResolvedValueOnce(Response.json({ data: { ...accepted, ...patch } }))
      await expect(api.call('tasks.task.accept', review, sourceScope)).rejects.toThrow()
    }
    fetch.mockResolvedValueOnce(Response.json({ data: { ...accepted, status: 'cancelled', reviewState: 'cancelled' } }))
    await api.call('tasks.task.cancel', { ...review, confirmCancelPending: true }, sourceScope)
    expect(JSON.parse(String(fetch.mock.calls.at(-1)?.[1]?.body))).toEqual({ version: 5, attemptNo: 2, confirmCancelPending: true })
  })

  it('never stops another task timer when starting a timer', async () => {
    const { api } = client()
    const id = message.messageId
    const time = '2027-01-02T10:00:00Z'
    fetch.mockResolvedValueOnce(Response.json({ data: { id, task_id: taskId, started_at: time } }, { status: 201 }))
      .mockResolvedValueOnce(Response.json({ data: { id, duration_seconds: 1, stopped_at: time } }, { status: 201 }))
    await api.call('tasks.timer.start', { id: taskId }, sourceScope)
    await api.call('tasks.timer.stop', { id: taskId }, { ...sourceScope, idempotencyKey: 'stop' })
    expect(fetch.mock.calls.map(([url, init]) => [url, JSON.parse(String(init?.body))])).toEqual([
      ['/api/v1/tasks/' + taskId + '/timers/start', { autoStopPrevious: false }],
      ['/api/v1/tasks/' + taskId + '/timers/stop', {}],
    ])
  })

  it.each(['messenger', 'entity_discussions'] as const)('creates a task and reads the authorized %s source', async (space) => {
    const { api } = client()
    const source = { ...message, space }
    const created = { id: taskId, version: 1, origin: { kind: 'message', space } }
    const available = { state: 'available', source: space === 'messenger' ? source :
      { ...source, subject: { type: 'task', id: taskId } } }
    fetch.mockResolvedValueOnce(Response.json(created, { status: 201 }))
      .mockResolvedValueOnce(Response.json(available))
      .mockResolvedValueOnce(Response.json({ state: 'unavailable' }))
    const command = { source, ...fields }
    await expect(api.call('tasks.task.create_from_source', command, sourceScope)).resolves.toEqual(created)
    const [url, init] = fetch.mock.calls[0]!
    expect(url).toBe('/api/v1/tasks/tasks/from-source')
    expect(init?.method).toBe('POST')
    expect(JSON.parse(String(init?.body))).toEqual(command)
    const headers = new Headers(init?.headers)
    expect(headers.get('Idempotency-Key')).toBe(sourceScope.idempotencyKey)
    expect(headers.get('FlexCrm-Active-Role')).toBe(sourceScope.activeRoleId)
    expect(headers.get('FlexCrm-Company-Id')).toBe(sourceScope.companyId)
    const { companyId, activeRoleId } = sourceScope
    await expect(api.call('tasks.task.read_source', { id: taskId }, { companyId, activeRoleId })).resolves.toEqual(available)
    expect(fetch.mock.calls[1]?.[0]).toBe('/api/v1/tasks/tasks/' + taskId + '/source')
    expect(fetch.mock.calls[1]?.[1]?.method).toBe('GET')
    await expect(api.call('tasks.task.read_source', { id: taskId }, { companyId, activeRoleId })).resolves.toEqual({ state: 'unavailable' })
  })

  it.each([
    'task', 'tenant_company', 'deal', 'request', 'lead', 'company', 'contact', 'document', 'post', 'ticket', 'vertical_record',
  ])('accepts an authorized %s discussion as a message source', async (type) => {
    const { api } = client()
    const source = { ...message, space: 'entity_discussions', subject: { type, id: taskId } }
    const result = { state: 'available', source }
    fetch.mockResolvedValueOnce(Response.json(result))
    await expect(api.call('tasks.task.read_source', { id: taskId }, sourceScope)).resolves.toEqual(result)
  })

  it.each([
    { type: 'unknown', id: taskId },
    { type: 'deal', id: 'invalid' },
    { type: 'deal', id: taskId, title: 'private' },
  ])('rejects an untrusted discussion subject %j', async (subject) => {
    const { api } = client()
    const source = { ...message, space: 'entity_discussions', subject }
    fetch.mockResolvedValueOnce(Response.json({ state: 'available', source }))
    await expect(api.call('tasks.task.read_source', { id: taskId }, sourceScope)).rejects.toThrow()
  })

  it('rejects copied message contents, unknown keys and untrusted task sources', async () => {
    const { api } = client()
    const command = { ...fields, source: { ...message, body: 'private' } }
    const probe = { id: taskId, companyId: sourceScope.companyId }
    await expect(api.call('tasks.task.create_from_source', command, sourceScope)).rejects.toThrow()
    await expect(api.call('tasks.task.read_source', probe, sourceScope)).rejects.toThrow()
    await expect(api.call('tasks.task.create_from_source', { ...fields, source: message }, { ...sourceScope, idempotencyKey: '' })).rejects.toThrow()
    expect(fetch).not.toHaveBeenCalled()
    fetch.mockResolvedValueOnce(Response.json({ state: 'unavailable', source: message }))
      .mockResolvedValueOnce(Response.json({ state: 'available', source: { ...message, space: 'entity_discussions' } }))
      .mockResolvedValueOnce(Response.json({ id: taskId, version: 1, origin: { kind: 'message', space: 'entity_discussions' } }))
    await expect(api.call('tasks.task.read_source', { id: taskId }, sourceScope)).rejects.toThrow()
    await expect(api.call('tasks.task.read_source', { id: taskId }, sourceScope)).rejects.toThrow()
    await expect(api.call('tasks.task.create_from_source', { ...fields, source: message }, sourceScope)).rejects.toThrow()
  })

  it('drops the original task source when the active context changes during the read', async () => {
    const { api, session } = client()
    session.activeCompanyId = sourceScope.companyId
    session.activeRoleId = sourceScope.activeRoleId
    const response = Promise.withResolvers<Response>()
    fetch.mockReturnValueOnce(response.promise)
    const pending = api.call('tasks.task.read_source', { id: taskId }, session.contextHeaders)
    await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(1))
    session.invalidateContext()
    response.resolve(Response.json({ state: 'available', source: message }))
    await expect(pending).rejects.toMatchObject({ name: 'AbortError' })
  })

  it.each([DEFAULT_RUNTIME_CONFIG, config, { ...DEFAULT_RUNTIME_CONFIG, localWorkspace: true }])(
    'does not install a local adapter for %j', async (runtime) => {
      const api = createHttpTransport({ config: runtime, getAccessAssertion: assertion })
      expect(api.workspace).toBeUndefined()
      fetch.mockResolvedValueOnce(new Response('<html>missing</html>', { status: 404 }))
      await expect(api.fetchShellBootstrap(scope)).rejects.toMatchObject({ status: 404 })
      expect(fetch).toHaveBeenCalledExactlyOnceWith('/api/v1/ui/bootstrap', expect.objectContaining({
        method: 'GET', cache: 'no-store', redirect: 'error',
      }))
    },
  )

  it('never retries a missing route on Workspace, including when locally available', async () => {
    const api = createHttpTransport({ config: { ...config, localWorkspace: true }, getAccessAssertion: assertion })
    expect(api.workspace).toBeTypeOf('function')
    await expect(api.workspace!(scope, '../other')).rejects.toMatchObject({ status: 404 })
    fetch.mockResolvedValueOnce(Response.json({}, { status: 404 }))
    await expect(api.call('access.switch_role', input, scope)).rejects.toMatchObject({ status: 404 })
    expect(fetch).toHaveBeenCalledExactlyOnceWith('/api/v1/auth/switch-role', expect.objectContaining({ method: 'POST' }))
  })

  it('rejects unknown operations, injected destinations, missing keys and other companies before I/O', async () => {
    const { api } = client()
    for (const name of ['constructor', '__proto__', '//host/path', '/internal/v1']) {
      // @ts-expect-error unknown operations can still arrive from untyped JavaScript
      await expect(api.call(name, undefined, scope)).rejects.toMatchObject({ status: 404 })
    }
    const injected = { ...input, origin: 'https://other.invalid' }
    await expect(api.call('access.switch_role', injected, scope)).rejects.toThrow()
    await expect(api.call('access.switch_role', input, { ...scope, idempotencyKey: '' })).rejects.toThrow()
    await expect(api.call('access.switch_role', input, { ...scope, companyId: 'other' })).rejects.toMatchObject({ status: 409 })
    expect(fetch).not.toHaveBeenCalled()
  })

  it('fails closed without an assertion and honors abort before sending', async () => {
    const api = createHttpTransport({ config })
    await expect(api.fetchShellBootstrap(scope)).rejects.toMatchObject({ status: 401 })
    const controller = new AbortController()
    controller.abort()
    await expect(client().api.call('org.ui.bootstrap', undefined, scope, controller.signal))
      .rejects.toMatchObject({ name: 'AbortError' })
    expect(fetch).not.toHaveBeenCalled()
  })

  it('pins the host and original context on the single assertion refresh and projects the receipt', async () => {
    const api = createHttpTransport({
      config: { ...config, apiBaseUrl: 'https://edge.example.test/' }, getAccessAssertion: assertion,
    })
    fetch.mockResolvedValueOnce(new Response('', { status: 401 }))
      .mockResolvedValueOnce(Response.json({ ...result, internal: true }))
    await expect(api.call('access.switch_role', input, scope)).resolves.toEqual({ ...result, company_mode: 'single' })
    expect(assertion.mock.calls).toEqual([[false], [true]])
    expect(fetch).toHaveBeenCalledTimes(2)
    for (const [index, [url, init]] of fetch.mock.calls.entries()) {
      expect(url).toBe('https://edge.example.test/api/v1/auth/switch-role')
      expect(init?.body).toBe(JSON.stringify(input))
      const headers = new Headers(init?.headers)
      expect(headers.get('Authorization')).toBe(index ? 'Bearer fresh' : 'Bearer proof')
      expect(headers.get('FlexCrm-Active-Role')).toBe(scope.activeRoleId)
      expect(headers.get('FlexCrm-Company-Id')).toBe(scope.companyId)
      expect(headers.get('Idempotency-Key')).toBe(scope.idempotencyKey)
    }
  })

  it('rejects bad responses and reports conflicts without a second transport', async () => {
    const { api } = client()
    fetch.mockResolvedValueOnce(Response.json({}))
      .mockResolvedValueOnce(Response.json({ ...result, active_role_id: 'wrong' }))
      .mockResolvedValueOnce(Response.json({ error_code: 'active_role_mismatch' }, { status: 409 }))
    await expect(api.call('org.ui.bootstrap', undefined, scope)).rejects.toBeInstanceOf(v.ValiError)
    await expect(api.call('access.switch_role', input, scope)).rejects.toMatchObject({ status: 409 })
    await expect(api.call('access.switch_role', input, scope)).rejects.toMatchObject({
      status: 409, errorCode: 'active_role_mismatch',
    })
    expect(fetch).toHaveBeenCalledTimes(3)
  })

  it('deduplicates role commands, reuses the uncertain key and rejects a retired response', async () => {
    const { session, queryClient } = client()
    queryClient.setQueryData(session.queryScope, 'old')
    const late = Promise.withResolvers<Response>()
    fetch.mockReturnValueOnce(late.promise)
      .mockRejectedValueOnce(new Error('offline'))
      .mockResolvedValueOnce(Response.json(result))
    const old = session.switchRole('company', 'earlier')
    await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(1))
    const first = session.switchRole('company', 'new')
    const same = session.switchRole('company', 'new')
    await Promise.all([first, same].map(p => expect(p).rejects.toThrow('offline')))
    expect(fetch).toHaveBeenCalledTimes(2)
    await session.switchRole('company', 'new')
    expect(fetch.mock.calls[0]?.[1]?.signal?.aborted).toBe(true)
    const keys = fetch.mock.calls.map(([, init]) => new Headers(init?.headers).get('Idempotency-Key'))
    expect(keys[1]).toBeTruthy()
    expect(keys[1]).toBe(keys[2])
    expect(keys[0]).not.toBe(keys[1])
    late.resolve(Response.json({ ...result, active_role_id: 'earlier', session_epoch: 6 }))
    await expect(old).rejects.toMatchObject({ name: 'AbortError' })
    expect(session.activeRoleId).toBe('new')
    expect(session.contextEpoch).toBe(1)
    expect(session.sessionEpoch).toBe(7)
    expect(queryClient.getQueryCache().getAll()).toHaveLength(0)
  })

  it.each([true, false])('opens one channel only after a matching bootstrap (local=%s)', async local => {
    class Channel {
      close = vi.fn()
      onmessage: ((message: { data: unknown }) => void) | null = null
      constructor() { channels.push(this) }
    }
    const channels: Channel[] = []
    vi.stubGlobal('BroadcastChannel', Channel)
    const runtime = { ...config, localWorkspace: local }
    const api = createHttpTransport({ config: runtime, getAccessAssertion: assertion })
    const queryClient = new QueryClient()
    const invalidation = vi.spyOn(queryClient, 'invalidateQueries')
    setApiRuntime({ api, config: runtime, queryClient })
    const pinia = createPinia()
    const session = useSessionStore(pinia)
    const shell = useShellStore(pinia)
    session.identity = identity
    session.activeAccountId = 'account'
    session.activeCompanyId = scope.companyId
    session.activeRoleId = scope.activeRoleId
    const bootstrap = () => ({
      schema_version: 'ui-bootstrap/v1',
      tenant: { account_id: 'account', slug: 'test', display_name: '', subdomain_host: '' },
      context: {
        company_id: scope.companyId, company_name: '', companies: [],
        active_role_id: session.activeRoleId!, active_role_name: '', switchable_roles: [],
        role_epoch: session.sessionEpoch, ui_capabilities_hash: '',
      },
      navigation: { default_route: '/', sidebar: [] },
      topbar_actions: {},
    })
    shell.bootstrap = bootstrap()
    const app = createApp({
      setup() {
        provideWorkspaceChanges()
        return () => null
      },
    })
    app.use(pinia).use(VueQueryPlugin, { queryClient })
    app.mount(document.createElement('div'))
    try {
      expect(channels).toHaveLength(local ? 1 : 0)
      const late = channels[0]?.onmessage
      fetch.mockResolvedValueOnce(Response.json(result))
      await session.switchRole(scope.companyId, input.role_id)
      if (local) {
        expect(channels[0]?.close).toHaveBeenCalledOnce()
        expect(channels[0]?.onmessage).toBeNull()
      }
      expect(channels).toHaveLength(local ? 1 : 0)
      shell.bootstrap = bootstrap()
      await nextTick()
      expect(channels).toHaveLength(local ? 2 : 0)
      const event = { data: { company: scope.companyId, change: 'task' } }
      late?.(event)
      expect(invalidation).not.toHaveBeenCalled()
      channels[1]?.onmessage?.(event)
      expect(invalidation).toHaveBeenCalledTimes(local ? 1 : 0)
    } finally {
      app.unmount()
    }
    for (const channel of channels) expect(channel.close).toHaveBeenCalledOnce()
  })

  it.each([true, false])('revokes exactly once across an old role response (csrf=%s)', async csrf => {
    const api = createApiClient(config, { tenantSlugHint: null, getAccessAssertion: assertion })
    const queryClient = new QueryClient()
    setApiRuntime({ api, config, queryClient })
    const session = useSessionStore()
    session.identity = identity
    session.activeCompanyId = scope.companyId
    session.activeRoleId = scope.activeRoleId
    queryClient.setQueryData(session.queryScope, 'old')
    const old = Promise.withResolvers<Response>()
    const cookie = Promise.withResolvers<Response>()
    const revoke = Promise.withResolvers<Response>()
    fetch.mockReturnValueOnce(old.promise)
    const switchRole = session.switchRole('company', 'new')
    await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(1))
    if (!csrf) {
      document.cookie = 'XSRF-TOKEN=; Max-Age=0; Path=/'
      fetch.mockReturnValueOnce(cookie.promise)
    }
    fetch.mockReturnValueOnce(revoke.promise)
    const logout = Promise.all([session.logout(), session.logout()])
    expect(session.identity).toBeNull()
    expect(fetch.mock.calls[0]?.[1]?.signal?.aborted).toBe(true)
    expect(queryClient.getQueryCache().getAll()).toHaveLength(0)
    await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(2))
    await expect(session.switchRole('company', 'new')).rejects.toThrow()
    await expect(session.switchAccount('other')).rejects.toThrow()
    await expect(session.hydrateSession(true)).resolves.toBe(false)
    await expect(session.ensureAssertion(true)).resolves.toBeNull()
    session.invalidateContext()
    old.resolve(Response.json(result))
    await expect(switchRole).rejects.toMatchObject({ name: 'AbortError' })
    if (!csrf) {
      expect(fetch.mock.calls[1]?.[0]).toBe('/sanctum/csrf-cookie')
      document.cookie = 'XSRF-TOKEN=renewed; Path=/'
      cookie.resolve(new Response(null, { status: 204 }))
    }
    revoke.resolve(new Response(null, { status: 204 }))
    await logout
    const posts = fetch.mock.calls.filter(([url]) => url === '/api/v1/auth/logout')
    expect(posts).toHaveLength(1)
    expect(posts[0]?.[1]).toMatchObject({ method: 'POST', credentials: 'include' })
    const headers = new Headers(posts[0]?.[1]?.headers)
    expect(headers.get('X-XSRF-TOKEN')).toBe(csrf ? 'test' : 'renewed')
    expect(headers.has('Authorization')).toBe(false)
    expect(headers.has('FlexCrm-Active-Role')).toBe(false)
    expect(session.activeRoleId).toBeNull()
    fetch.mockResolvedValueOnce(Response.json({}, { status: 401 }))
    await expect(useSessionStore(createPinia()).hydrateSession()).resolves.toBe(false)
    expect(fetch.mock.calls.at(-1)?.[0]).toBe('/api/v1/auth/me')
  })

  it('propagates logout failures without restoring local identity', async () => {
    const { session } = client()
    session.identity = identity
    fetch.mockResolvedValueOnce(Response.json({}, { status: 503 }))
    await expect(session.logout()).rejects.toMatchObject({ status: 503 })
    expect(session.isAuthenticated).toBe(false)
  })

  function accounts() {
    const session = useSessionStore()
    const shell = useShellStore()
    session.identity = identity
    session.activeAccountId = 'A'
    session.activeCompanyId = 'company-A'
    session.assertion = 'A-token'
    session.accounts = ['A', 'B', 'C'].map(account_id => ({
      account_id, slug: account_id, display_name: account_id, status: 'active', last_company_id: null,
    }))
    const api = createApiClient(config, {
      tenantSlugHint: null, getAccessAssertion: force => session.ensureAssertion(force),
    })
    setApiRuntime({ api, config, queryClient: new QueryClient() })
    return { session, shell }
  }

  const receipt = (id: string) => Response.json({
    account_id: id, company_id: 'company-' + id, expires_in: 60, assertion: id + '-token',
  })
  const me = (id: string | null, actor = identity.id) => Response.json({
    account_id: id, company_id: 'company-' + id, identity_id: actor, active_role_id: null,
  })

  it.each([
    ['B', 'A', identity.id],
    ['B', null, identity.id],
    ['A', 'B', identity.id],
    ['B', 'B', 'other-user'],
  ] as const)('rejects B with receipt %s, /me %s, actor %s', async (account, actual, actor) => {
    const { session, shell } = accounts()
    fetch.mockResolvedValueOnce(receipt(account)).mockResolvedValueOnce(me(actual, actor))
    await expect(shell.selectWorkspace('B')).rejects.toThrow()
    expect(fetch).toHaveBeenCalledTimes(account === 'A' ? 1 : 2)
    expect(fetch.mock.calls.some(([, init]) => new Headers(init?.headers).has('Authorization'))).toBe(false)
    expect(session.assertion).toBeNull()
    expect(session.identity).toBeNull()
    expect(shell.bootstrap).toBeNull()
  })

  it('only uses a confirmed account assertion and ignores late hydration after another switch', async () => {
    const { session, shell } = accounts()
    const delayed = Promise.withResolvers<Response>()
    fetch.mockResolvedValueOnce(receipt('B')).mockReturnValueOnce(delayed.promise)
    const previous = shell.selectWorkspace('B')
    await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(2))
    expect(session.assertion).toBeNull()
    fetch.mockResolvedValueOnce(receipt('C')).mockResolvedValueOnce(me('C'))
      .mockResolvedValueOnce(Response.json({ accounts: session.accounts }))
    await session.switchAccount('C')
    delayed.resolve(me('A'))
    await expect(previous).rejects.toThrow()
    expect(session.activeAccountId).toBe('C')
    expect(session.assertion).toBe('C-token')
    fetch.mockResolvedValueOnce(receipt('B')).mockResolvedValueOnce(me('B'))
      .mockResolvedValueOnce(Response.json({ accounts: session.accounts }))
      .mockResolvedValueOnce(Response.json({
        schema_version: 'ui-bootstrap/v1',
        tenant: { account_id: 'B', slug: 'test', display_name: '', subdomain_host: '' },
        context: {
          company_id: 'company-B', company_name: '', companies: [],
          active_role_id: 'role-B', active_role_name: '', switchable_roles: [],
          role_epoch: 2, ui_capabilities_hash: '',
        },
        navigation: { default_route: '/', sidebar: [] }, topbar_actions: {},
      }))
    await expect(shell.selectWorkspace('B')).resolves.toBe(true)
    const calls = fetch.mock.calls.filter(([url]) => url === '/api/v1/ui/bootstrap')
    expect(calls).toHaveLength(1)
    expect(new Headers(calls[0]?.[1]?.headers).get('Authorization')).toBe('Bearer B-token')
    expect(session.activeAccountId).toBe('B')
  })

  it('cancels a read during refresh and never sends its old role with the new proof', async () => {
    const { api, session } = client()
    const refresh = Promise.withResolvers<string>()
    assertion.mockResolvedValueOnce('proof').mockReturnValueOnce(refresh.promise)
    fetch.mockResolvedValueOnce(new Response('', { status: 401 }))
    const pending = api.call('org.ui.bootstrap', undefined, session.contextHeaders)
    await vi.waitFor(() => expect(assertion).toHaveBeenCalledWith(true))
    session.invalidateContext()
    refresh.resolve('new-proof')
    await expect(pending).rejects.toMatchObject({ name: 'AbortError' })
    expect(fetch).toHaveBeenCalledTimes(1)
  })
})
