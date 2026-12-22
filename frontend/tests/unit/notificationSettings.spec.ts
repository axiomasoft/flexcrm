import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import ChannelMatrix from '~/features/notifications/ChannelMatrix.vue'
import { setApiRuntime } from '~/core/api/clientSingleton'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import { useSessionStore } from '~/stores/session.store'

const V1 = `"notification-policy-v3-${'1'.repeat(64)}"`
const V2 = `"notification-policy-v3-${'2'.repeat(64)}"`
const V3 = `"notification-policy-v3-${'3'.repeat(64)}"`
const COMPANY_A = '01950000-0000-7000-8000-0000000000a1'
const COMPANY_B = '01950000-0000-7000-8000-0000000000b2'
const ROLE_A = '01950000-0000-7000-8000-0000000000r1'
const ROLE_B = '01950000-0000-7000-8000-0000000000r2'
const OP_1 = '01950000-0000-7000-8000-000000000901'

type Quiet = { timezone: string; start_minute: number; end_minute: number }
type PrefItem = {
  category: string
  digest_mode: 'instant' | 'hourly' | 'daily' | 'off'
  channel_modes: Record<string, 'instant' | 'hourly' | 'daily' | 'off'>
  quiet_hours_json: Quiet | null
}

function jsonResponse(body: unknown, status = 200, headers: Record<string, string> = {}) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json', ...headers },
  })
}

function defaultItems(overrides: PrefItem[] = []): PrefItem[] {
  return overrides
}

function matrixResponse(items: PrefItem[], version = V1) {
  return jsonResponse({ items, matrixVersion: version }, 200, { ETag: `W/${version}` })
}

function previewBody(category: string, channel: string, preset?: Array<Record<string, unknown>>) {
  if (channel === 'sms' || channel === 'push') {
    return { mode: 'off', reason: 'channel_unavailable', nextAt: null, source: 'availability' }
  }
  if (category === 'security') {
    return { mode: 'instant', reason: 'mandatory', nextAt: '2026-12-22T20:00:00Z', source: 'mandatory' }
  }
  const match = preset?.find(change => change.category === category && change.channel === channel)
  const quietMatch = preset?.find(change => change.category === category && 'quiet_hours_json' in change)
  if (match?.mode === 'off') {
    return { mode: 'off', reason: 'channel_disabled', nextAt: null, source: 'channel' }
  }
  if (quietMatch?.quiet_hours_json) {
    return { mode: 'deferred', reason: 'quiet_hours', nextAt: '2026-12-23T04:00:00Z', source: match ? 'channel' : 'category' }
  }
  if (match?.mode === 'hourly' || match?.mode === 'daily') {
    return { mode: 'deferred', reason: 'digest', nextAt: '2026-12-22T21:00:00Z', source: 'channel' }
  }
  return { mode: 'instant', reason: 'enabled', nextAt: '2026-12-22T20:00:00Z', source: 'default' }
}

const FxButtonStub = defineComponent({
  name: 'FxButton',
  props: {
    text: Boolean,
    size: String,
    disabled: Boolean,
    loading: Boolean,
  },
  emits: ['click'],
  setup(props, { slots, attrs, emit }) {
    return () => h('button', {
      type: 'button',
      disabled: props.disabled,
      ...attrs,
      onClick: (event: MouseEvent) => {
        if (!props.disabled) emit('click', event)
      },
    }, slots.default?.())
  },
})

function setupSession(companyId = COMPANY_A, activeRoleId = ROLE_A) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.identity = {
    id: '01950000-0000-7000-8000-000000000001',
    fullName: 'Test User',
    email: 'user@test.local',
    avatarUrl: undefined,
  }
  session.activeAccountId = '01950000-0000-7000-8000-000000000010'
  session.activeCompanyId = companyId
  session.activeRoleId = activeRoleId
  session.sessionEpoch = 1
  session.contextEpoch = 1
  session.ensureAssertion = vi.fn(async () => 'test-assertion-token')
  return { pinia, session }
}

function mountMatrix(pinia: ReturnType<typeof createPinia>) {
  return mount(ChannelMatrix, {
    global: {
      plugins: [pinia],
      stubs: {
        FxButton: FxButtonStub,
      },
    },
  })
}

function createFetchMock(options: {
  items?: PrefItem[]
  version?: string
  onRequest?: (url: string, init: RequestInit) => Response | Promise<Response> | undefined
} = {}) {
  let items = options.items ?? defaultItems()
  let version = options.version ?? V1
  const calls: Array<{ method: string; path: string; headers: Headers; body: unknown }> = []

  const fetchMock = vi.fn(async (input: RequestInfo | URL, init: RequestInit = {}) => {
    const rawUrl = typeof input === 'string' ? input : input instanceof URL ? input.toString() : input.url
    const parsed = new URL(rawUrl, 'http://localhost')
    const method = (init.method ?? 'GET').toUpperCase()
    const headers = new Headers(init.headers)
    const body = typeof init.body === 'string' ? JSON.parse(init.body) : undefined
    calls.push({ method, path: parsed.pathname, headers, body })

    const custom = await options.onRequest?.(parsed.pathname, init)
    if (custom) return custom

    if (parsed.pathname === '/api/v1/notifications/preferences' && method === 'GET') {
      return matrixResponse(items, version)
    }
    if (parsed.pathname === '/api/v1/notifications/preferences/preview' && method === 'POST') {
      const payload = body as { category: string; channel: string; preset?: Array<Record<string, unknown>> }
      return jsonResponse(previewBody(payload.category, payload.channel, payload.preset))
    }
    if (parsed.pathname === '/api/v1/notifications/preferences' && method === 'PUT') {
      const payload = body as { changes: Array<{ category: string; channel: string; mode: PrefItem['digest_mode']; quiet_hours_json?: Quiet | null }> }
      const nextMap = new Map(items.map(item => [item.category, { ...item, channel_modes: { ...item.channel_modes } }]))
      for (const change of payload.changes) {
        const current = nextMap.get(change.category) ?? {
          category: change.category,
          digest_mode: 'instant' as const,
          channel_modes: {},
          quiet_hours_json: null,
        }
        current.channel_modes[change.channel] = change.mode
        if ('quiet_hours_json' in change) current.quiet_hours_json = change.quiet_hours_json ?? null
        nextMap.set(change.category, current)
      }
      items = [...nextMap.values()]
      version = version === V1 ? V2 : V3
      return matrixResponse(items, version)
    }
    if (parsed.pathname === '/api/v1/notifications/preferences/test' && method === 'POST') {
      return jsonResponse({ operationId: OP_1, state: 'queued' }, 202)
    }
    if (parsed.pathname.startsWith('/api/v1/notifications/preferences/tests/') && method === 'GET') {
      return jsonResponse({ state: 'delivered' })
    }
    return jsonResponse({ code: 'not_found' }, 404)
  })

  return { fetchMock, calls, setMatrix: (nextItems: PrefItem[], nextVersion: string) => { items = nextItems; version = nextVersion } }
}

function findButton(wrapper: ReturnType<typeof mountMatrix>, text: string) {
  return wrapper.findAll('button').find(button => button.text().trim() === text)
}

async function click(wrapper: ReturnType<typeof mountMatrix>, label: string) {
  await findButton(wrapper, label)!.trigger('click')
  await flushPromises()
}

describe('ChannelMatrix (UI-28)', () => {
  beforeEach(() => {
    vi.useRealTimers()
    setApiRuntime({
      config: { ...DEFAULT_RUNTIME_CONFIG, apiMode: 'live', apiBaseUrl: 'http://localhost', uiVersion: 'test-ui' },
      api: { call: vi.fn() } as never,
      queryClient: { clear: vi.fn() } as never,
    })
    Object.defineProperty(window, 'matchMedia', {
      configurable: true,
      writable: true,
      value: vi.fn().mockImplementation((query: string) => ({
        matches: false,
        media: query,
        addEventListener: vi.fn(),
        removeEventListener: vi.fn(),
      })),
    })
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
  })

  it('loads preferences matrix, filters sub_* categories, switches simple/advanced modes, and enforces mandatory/unavailable states', async () => {
    const { pinia } = setupSession()
    const { fetchMock, calls } = createFetchMock({
      items: [
        { category: 'tasks', digest_mode: 'instant', channel_modes: { in_app: 'instant' }, quiet_hours_json: null },
        { category: 'sub_internal_123', digest_mode: 'off', channel_modes: {}, quiet_hours_json: null },
      ],
    })
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mountMatrix(pinia)
    await flushPromises()

    expect(calls[0]?.path).toBe('/api/v1/notifications/preferences')
    expect(calls[0]?.headers.get('FlexCrm-Company-Id')).toBe(COMPANY_A)
    expect(calls[0]?.headers.get('FlexCrm-Active-Role')).toBe(ROLE_A)
    expect(wrapper.text()).not.toContain('sub_internal_123')
    expect(wrapper.text()).not.toContain('общее правило')
    expect(wrapper.text()).toContain('Канал недоступен')
    expect(wrapper.text()).toContain('По умолчанию')

    // Simple mode renders only selected category
    expect(wrapper.find('select[aria-label="security: В системе"]').exists()).toBe(false)
    expect(wrapper.get('select[aria-label="tasks: SMS"]').attributes('disabled')).toBeDefined()

    // Switch to advanced mode
    await findButton(wrapper, 'Расширенный')!.trigger('click')
    expect(wrapper.get('select[aria-label="security: В системе"]').attributes('disabled')).toBeDefined()
    expect(wrapper.get('select[aria-label="task.assigned: В системе"]').attributes('disabled')).toBeUndefined()
  })

  it('edits one cell, configures overnight quiet hours, previews and saves with If-Match and Idempotency-Key', async () => {
    const { pinia } = setupSession()
    const { fetchMock, calls } = createFetchMock()
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mountMatrix(pinia)
    await flushPromises()

    await findButton(wrapper, 'Расширенный')!.trigger('click')
    const assignedSelect = wrapper.get('select[aria-label="task.assigned: В системе"]')
    await assignedSelect.setValue('hourly')
    expect(wrapper.text()).toContain('Несохранённых изменений: 1')
    expect(wrapper.find('tr[data-dirty="true"]').exists()).toBe(true)

    // Enable overnight quiet hours for tasks
    const quietCheckbox = wrapper.get('input[type="checkbox"]')
    await quietCheckbox.setValue(true)
    const timeInputs = wrapper.findAll('input[type="time"]')
    await timeInputs[0]!.setValue('22:00')
    await timeInputs[1]!.setValue('07:00')
    const zoneInput = wrapper.get('input[type="text"]')
    await zoneInput.setValue('Europe/Moscow')
    expect(wrapper.text()).toContain('Переход через полночь: с 22:00 до 07:00 следующего дня (Europe/Moscow).')
    expect(wrapper.text()).toContain('Исключения:')

    await findButton(wrapper, 'Предпросмотр и сохранить')!.trigger('click')
    await flushPromises()

    const confirmRegion = wrapper.get('[role="region"][aria-label="Подтвердить изменения"]')
    const listItems = confirmRegion.findAll('li').map(item => item.text().trim())
    expect(listItems).toContain('task.assigned · in_app · Раз в час')
    expect(listItems.some(text => text.includes('tasks · in_app · Сразу') && text.includes('Тихие часы 22:00–07:00 (Europe/Moscow)'))).toBe(true)

    await findButton(wrapper, 'Подтвердить')!.trigger('click')
    await flushPromises()

    const putCall = calls.find(call => call.method === 'PUT' && call.path === '/api/v1/notifications/preferences')
    expect(putCall).toBeTruthy()
    expect(putCall!.headers.get('If-Match')).toBe(V1)
    expect(putCall!.headers.get('Idempotency-Key')).toBeTruthy()
    expect(putCall!.body).toMatchObject({
      expectedVersion: V1,
      changes: [
        { category: 'task.assigned', channel: 'in_app', mode: 'hourly' },
        {
          category: 'tasks',
          channel: 'in_app',
          mode: 'instant',
          quiet_hours_json: { timezone: 'Europe/Moscow', start_minute: 1320, end_minute: 420 },
        },
      ],
    })
    expect(wrapper.text()).toContain('Настройки сохранены.')
    expect(wrapper.find('[role="region"][aria-label="Подтвердить изменения"]').exists()).toBe(false)
  })

  it('validates quiet hours (equal times, invalid time, invalid IANA timezone) without crashing rendering', async () => {
    const { pinia } = setupSession()
    const { fetchMock, calls } = createFetchMock({
      items: [
        { category: 'tasks', digest_mode: 'instant', channel_modes: {}, quiet_hours_json: { timezone: 'UTC', start_minute: 1320, end_minute: 420 } },
      ],
    })
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mountMatrix(pinia)
    await flushPromises()

    const timeInputs = wrapper.findAll('input[type="time"]')
    await timeInputs[0]!.setValue('22:00')
    await timeInputs[1]!.setValue('22:00')
    expect(wrapper.text()).toContain('Время начала и окончания тихих часов не должно совпадать.')
    expect(findButton(wrapper, 'Предпросмотр и сохранить')!.attributes('disabled')).toBeDefined()

    // Try switching category while invalid -> blocked with alert
    const categorySelect = wrapper.get('select')
    await categorySelect.setValue('task.assigned')
    expect(wrapper.get('[role="alert"]').text()).toContain('Время начала и окончания тихих часов не должно совпадать.')

    // Fix time, enter invalid timezone -> must not throw RangeError
    await timeInputs[1]!.setValue('07:00')
    const zoneInput = wrapper.get('input[type="text"]')
    await zoneInput.setValue('Mars/Olympus')
    expect(wrapper.text()).toContain('Укажите корректный часовой пояс IANA')
    expect(findButton(wrapper, 'Предпросмотр и сохранить')!.attributes('disabled')).toBeDefined()

    // No PUT sent
    expect(calls.some(call => call.method === 'PUT')).toBe(false)
  })

  it('supports reset preview with affected items and cancel reverts back to saved values', async () => {
    const { pinia } = setupSession()
    const { fetchMock, calls } = createFetchMock({
      items: [
        { category: 'tasks', digest_mode: 'hourly', channel_modes: { in_app: 'hourly' }, quiet_hours_json: { timezone: 'UTC', start_minute: 1320, end_minute: 420 } },
      ],
    })
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mountMatrix(pinia)
    await flushPromises()

    await findButton(wrapper, 'Сбросить настройки')!.trigger('click')
    await flushPromises()
    expect(calls).toContainEqual(expect.objectContaining({
      path: '/api/v1/notifications/preferences/preview',
      body: expect.objectContaining({ channel: 'email', preset: expect.arrayContaining([
        expect.objectContaining({ category: 'tasks', quiet_hours_json: null }),
      ]) }),
    }))
    const confirmRegion = wrapper.get('[role="region"][aria-label="Подтвердить изменения"]')
    expect(confirmRegion.text()).toContain('Сброс к значениям по умолчанию')
    expect(confirmRegion.text()).toContain('Сбросить тихие часы')
    expect(confirmRegion.text()).toContain('tasks · in_app · Сразу')

    await findButton(wrapper, 'Отмена')!.trigger('click')
    await flushPromises()

    expect(wrapper.find('[role="region"][aria-label="Подтвердить изменения"]').exists()).toBe(false)
    expect((wrapper.get('select[aria-label="tasks: В системе"]').element as HTMLSelectElement).value).toBe('hourly')
    expect((wrapper.get('input[type="checkbox"]').element as HTMLInputElement).checked).toBe(true)
    expect(calls.some(call => call.method === 'PUT')).toBe(false)
  })

  it('C13-04 previews quiet hours for every channel in the category timezone, even after switching categories', async () => {
    const { pinia } = setupSession()
    const { fetchMock, calls } = createFetchMock()
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mountMatrix(pinia)
    await flushPromises()
    await click(wrapper, 'Расширенный')
    await wrapper.get('input[type="checkbox"]').setValue(true)
    await wrapper.get('input[type="text"]').setValue(' Europe/Moscow ')
    await wrapper.get('select').setValue('task.review')
    await click(wrapper, 'Предпросмотр и сохранить')

    const rows = wrapper.findAll('tbody tr')
    for (const row of rows.slice(0, 2)) {
      expect(row.text()).toContain('Тихие часы')
      expect(row.text()).toContain('07:00')
    }
    expect(rows[4]!.text()).toContain('Канал включён')
    const forecasts = calls.filter(call => call.path.endsWith('/preview'))
      .map(call => call.body as { preset?: unknown; tzid: string; channel: string; at: string })
      .filter(body => body.preset)
    expect(forecasts.map(body => body.channel)).toEqual(expect.arrayContaining(['in_app', 'email']))
    expect(new Set(forecasts.map(body => body.at)).size).toBe(1)
    expect(forecasts.every(body => body.tzid === 'Europe/Moscow')).toBe(true)
    expect(calls.some(call => call.method === 'PUT')).toBe(false)
    await click(wrapper, 'Отмена')
    expect(wrapper.get('tbody tr').text()).toContain('Канал включён')
  })

  it('C13-04 retries an unknown channel and blocks confirmation until its forecast succeeds', async () => {
    const { pinia } = setupSession()
    let fail = true
    const { fetchMock, calls } = createFetchMock({
      onRequest: (path, init) => {
        if (!fail || !path.endsWith('/preview')) return
        const body = JSON.parse(String(init.body))
        if (body.category === 'tasks' && body.channel === 'email') return jsonResponse({}, 503)
      },
    })
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mountMatrix(pinia)
    await flushPromises()
    await wrapper.get('input[type="checkbox"]').setValue(true)
    await click(wrapper, 'Предпросмотр и сохранить')
    expect(findButton(wrapper, 'Подтвердить')).toBeUndefined()
    expect(wrapper.get('[role="alert"]').attributes('data-error-kind')).toBe('preview')
    fail = false
    await click(wrapper, 'Повторить')
    expect(findButton(wrapper, 'Подтвердить')).toBeDefined()
    expect(wrapper.findAll('tbody tr')[1]!.text()).toContain('Тихие часы')
    expect(calls.some(call => call.method === 'PUT')).toBe(false)
  })

  it('C13-05 rebases local modes and quiet hours onto the new matrix version after 409', async () => {
    const { pinia } = setupSession()
    let conflict = true
    const { fetchMock, calls, setMatrix } = createFetchMock({
      onRequest: (_, init) => {
        if (init.method === 'PUT' && conflict) return jsonResponse({}, 409)
      },
    })
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mountMatrix(pinia)
    await flushPromises()
    await wrapper.get('select[aria-label="tasks: В системе"]').setValue('hourly')
    await wrapper.get('input[type="checkbox"]').setValue(true)
    await wrapper.get('input[type="text"]').setValue('UTC')
    await click(wrapper, 'Предпросмотр и сохранить')
    await click(wrapper, 'Подтвердить')
    conflict = false
    setMatrix([{ category: 'tasks', digest_mode: 'instant', channel_modes: { email: 'daily' }, quiet_hours_json: null }], V2)
    await click(wrapper, 'Обновить')
    expect((wrapper.get('select[aria-label="tasks: В системе"]').element as HTMLSelectElement).value).toBe('hourly')
    expect((wrapper.get('select[aria-label="tasks: Электронная почта"]').element as HTMLSelectElement).value).toBe('daily')
    expect((wrapper.get('input[type="checkbox"]').element as HTMLInputElement).checked).toBe(true)
    await click(wrapper, 'Предпросмотр и сохранить')
    await click(wrapper, 'Подтвердить')
    const [first, retry] = calls.filter(call => call.method === 'PUT')
    expect(retry!.headers.get('If-Match')).toBe(V2)
    expect(retry!.headers.get('Idempotency-Key')).not.toBe(first!.headers.get('Idempotency-Key'))
    expect(retry!.body).toEqual({ expectedVersion: V2, changes: [{
      category: 'tasks', channel: 'in_app', mode: 'hourly',
      quiet_hours_json: { timezone: 'UTC', start_minute: 1320, end_minute: 420 },
    }] })
  })

  it.each(['disable', 'change', 'cancel'])('C13-06 builds a fresh draft after 422 (%s)', async action => {
    const { pinia } = setupSession()
    let reject = true
    const { fetchMock, calls } = createFetchMock({
      onRequest: (_, init) => {
        if (init.method === 'PUT' && reject) return jsonResponse({}, 422)
      },
    })
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mountMatrix(pinia)
    await flushPromises()
    await wrapper.get('select[aria-label="tasks: В системе"]').setValue('hourly')
    await wrapper.get('input[type="checkbox"]').setValue(true)
    await wrapper.get('input[type="text"]').setValue('UTC')
    await click(wrapper, 'Предпросмотр и сохранить')
    await click(wrapper, 'Подтвердить')
    expect(wrapper.get('[role="alert"]').attributes('data-error-status')).toBe('422')
    reject = false
    if (action === 'cancel') {
      await click(wrapper, 'Отмена')
      expect((wrapper.get('input[type="checkbox"]').element as HTMLInputElement).checked).toBe(false)
      expect(wrapper.find('.channel-matrix__draft-badge').exists()).toBe(false)
      expect(calls.filter(call => call.method === 'PUT')).toHaveLength(1)
      return
    }
    await click(wrapper, 'Изменить')
    if (action === 'disable') await wrapper.get('input[type="checkbox"]').setValue(false)
    else await wrapper.get('input[type="time"]').setValue('23:30')
    await click(wrapper, 'Предпросмотр и сохранить')
    await click(wrapper, 'Подтвердить')
    const puts = calls.filter(call => call.method === 'PUT')
    expect(puts).toHaveLength(2)
    expect(puts[1]!.body).toEqual({ expectedVersion: V1, changes: [{
      category: 'tasks', channel: 'in_app', mode: 'hourly',
      ...(action === 'change' ? { quiet_hours_json: { timezone: 'UTC', start_minute: 1410, end_minute: 420 } } : {}),
    }] })
  })

  it('C13-07 retries only forecasts after successful save followed by 403', async () => {
    const { pinia } = setupSession()
    let fail = false
    const { fetchMock, calls } = createFetchMock({
      onRequest: (path, init) => {
        if (init.method === 'PUT') fail = true
        if (fail && path.endsWith('/preview')) return jsonResponse({}, 403)
      },
    })
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mountMatrix(pinia)
    await flushPromises()
    await wrapper.get('select[aria-label="tasks: В системе"]').setValue('daily')
    await click(wrapper, 'Предпросмотр и сохранить')
    await click(wrapper, 'Подтвердить')
    expect(wrapper.text()).toContain('Настройки сохранены.')
    expect(wrapper.text()).not.toContain('Нет прав для сохранения')
    expect(wrapper.get('[role="alert"]').text()).toContain('прогноз')
    expect(wrapper.text()).not.toContain('Ожидает дайджеста')
    const count = calls.length
    fail = false
    await click(wrapper, 'Повторить')
    expect(calls.length).toBeGreaterThan(count)
    expect(calls.slice(count).every(call => call.path.endsWith('/preview'))).toBe(true)
    expect(calls.filter(call => call.method === 'PUT')).toHaveLength(1)
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
  })

  it('C13-08 rejects offsets and incorrect casing before preview, trims valid IANA names', async () => {
    const { pinia } = setupSession()
    const { fetchMock, calls } = createFetchMock()
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mountMatrix(pinia)
    await flushPromises()
    await wrapper.get('input[type="checkbox"]').setValue(true)
    const zone = wrapper.get('input[type="text"]')
    const initial = calls.length
    for (const value of ['+03:00', 'europe/moscow', 'utc']) {
      await zone.setValue(value)
      expect(wrapper.text()).toContain('корректный часовой пояс IANA')
      expect(findButton(wrapper, 'Предпросмотр и сохранить')!.attributes('disabled')).toBeDefined()
    }
    expect(calls).toHaveLength(initial)
    await zone.setValue(' Europe/Moscow ')
    await click(wrapper, 'Предпросмотр и сохранить')
    expect(calls.at(-1)?.body).toMatchObject({
      tzid: 'Europe/Moscow', preset: [{ quiet_hours_json: { timezone: 'Europe/Moscow' } }],
    })
  })

  it('C13-09 keeps uncertain test keys per category and sends the selected category', async () => {
    const { pinia } = setupSession()
    const { fetchMock, calls } = createFetchMock({
      onRequest: path => {
        if (path.endsWith('/test')) throw new TypeError('network down')
      },
    })
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mountMatrix(pinia)
    await flushPromises()
    for (const category of ['tasks', 'task.review', 'tasks']) {
      await wrapper.get('select').setValue(category)
      await click(wrapper, 'Тестовая доставка')
    }
    const posts = calls.filter(call => call.path.endsWith('/test'))
    expect(posts.map(call => (call.body as { category: string }).category)).toEqual(['tasks', 'task.review', 'tasks'])
    const keys = posts.map(call => call.headers.get('Idempotency-Key'))
    expect(keys[1]).not.toBe(keys[0])
    expect(keys[2]).toBe(keys[0])
  })

  it('prevents double-click duplicate saves', async () => {
    const { pinia } = setupSession()
    let releasePut: (() => void) | undefined
    const putStarted = new Promise<void>(resolve => {
      releasePut = resolve
    })
    const { fetchMock, calls } = createFetchMock({
      onRequest: async (path, init) => {
        if (path === '/api/v1/notifications/preferences' && init.method === 'PUT') {
          await putStarted
          return matrixResponse([{ category: 'tasks', digest_mode: 'instant', channel_modes: { in_app: 'daily' }, quiet_hours_json: null }], V2)
        }
        return undefined
      },
    })
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mountMatrix(pinia)
    await flushPromises()

    await wrapper.get('select[aria-label="tasks: В системе"]').setValue('daily')
    await findButton(wrapper, 'Предпросмотр и сохранить')!.trigger('click')
    await flushPromises()

    const confirmBtn = findButton(wrapper, 'Подтвердить')!
    await confirmBtn.trigger('click')
    await confirmBtn.trigger('click')

    releasePut?.()
    await flushPromises()

    const putCalls = calls.filter(call => call.method === 'PUT' && call.path === '/api/v1/notifications/preferences')
    expect(putCalls).toHaveLength(1)
  })

  it('fails closed on 403 initial load and hides stale settings controls', async () => {
    const { pinia } = setupSession()
    const { fetchMock } = createFetchMock({
      onRequest: (path, init) => {
        if (path === '/api/v1/notifications/preferences' && (!init.method || init.method === 'GET')) {
          return jsonResponse({ code: 'forbidden' }, 403)
        }
        return undefined
      },
    })
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mountMatrix(pinia)
    await flushPromises()

    const alert = wrapper.get('[role="alert"]')
    expect(alert.text()).toContain('Настройки недоступны для вашей роли.')
    expect(alert.attributes('data-error-status')).toBe('403')
    expect(wrapper.find('table').exists()).toBe(false)
    expect(findButton(wrapper, 'Обновить')).toBeTruthy()
  })

  it('handles 403, 409, 422 and network errors on save while preserving draft and supporting local retry', async () => {
    const { pinia } = setupSession()
    let mode: '403' | '409' | '422' | 'network' | 'ok' = 'network'
    const { fetchMock, calls } = createFetchMock({
      onRequest: (path, init) => {
        if (path === '/api/v1/notifications/preferences' && init.method === 'PUT') {
          if (mode === 'network') throw new TypeError('Failed to fetch')
          if (mode === '403') return jsonResponse({ code: 'forbidden' }, 403)
          if (mode === '409') return jsonResponse({ code: 'notifications.preference_conflict' }, 409)
          if (mode === '422') return jsonResponse({ code: 'invalid_notification_input' }, 422)
        }
        return undefined
      },
    })
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mountMatrix(pinia)
    await flushPromises()

    await wrapper.get('select[aria-label="tasks: В системе"]').setValue('hourly')
    await findButton(wrapper, 'Предпросмотр и сохранить')!.trigger('click')
    await flushPromises()

    // 1. Network error -> preserves draft AND reuses exact Idempotency-Key on retry
    await findButton(wrapper, 'Подтвердить')!.trigger('click')
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toContain('Проверьте соединение')
    expect(wrapper.get('[role="region"][aria-label="Подтвердить изменения"]').text()).toContain('tasks · in_app · Раз в час')
    const firstKey = calls.filter(call => call.method === 'PUT')[0]!.headers.get('Idempotency-Key')

    // Retry while returning 422
    mode = '422'
    await findButton(wrapper, 'Повторить')!.trigger('click')
    await flushPromises()
    const secondKey = calls.filter(call => call.method === 'PUT')[1]!.headers.get('Idempotency-Key')
    expect(secondKey).toBe(firstKey)
    expect(wrapper.get('[role="alert"]').attributes('data-error-status')).toBe('422')
    expect(wrapper.get('[role="region"][aria-label="Подтвердить изменения"]').text()).toContain('tasks · in_app · Раз в час')

    // 3. 403 on save -> preserves draft and allows edit/retry
    mode = '403'
    await findButton(wrapper, 'Повторить')!.trigger('click')
    await flushPromises()
    const thirdKey = calls.filter(call => call.method === 'PUT')[2]!.headers.get('Idempotency-Key')
    expect(thirdKey).not.toBe(secondKey)
    expect(wrapper.get('[role="alert"]').attributes('data-error-status')).toBe('403')
    expect(wrapper.get('[role="alert"]').text()).toContain('сохранены локально')

    // 4. 409 conflict -> preserves draft, prompts refresh (no blind Повторить)
    mode = '409'
    await findButton(wrapper, 'Повторить')!.trigger('click')
    await flushPromises()
    expect(wrapper.get('[role="alert"]').attributes('data-error-status')).toBe('409')
    expect(wrapper.get('[role="alert"]').text()).toContain('Настройки изменились в другой вкладке.')
    expect(findButton(wrapper, 'Повторить')).toBeUndefined()
    expect(findButton(wrapper, 'Обновить')).toBeTruthy()
    expect(wrapper.get('[role="region"][aria-label="Подтвердить изменения"]').text()).toContain('tasks · in_app · Раз в час')

    // Can return to edit without losing draft
    await findButton(wrapper, 'Изменить')!.trigger('click')
    expect((wrapper.get('select[aria-label="tasks: В системе"]').element as HTMLSelectElement).value).toBe('hourly')
  })

  it('retries test delivery with the same idempotency key and supports manual status poll', async () => {
    const { pinia } = setupSession()
    let failTest = true
    let failPoll = true
    const { fetchMock, calls } = createFetchMock({
      onRequest: (path, init) => {
        if (path === '/api/v1/notifications/preferences/test' && init.method === 'POST' && failTest) {
          failTest = false
          throw new TypeError('network down')
        }
        if (path.startsWith('/api/v1/notifications/preferences/tests/') && failPoll) {
          failPoll = false
          throw new TypeError('poll failed')
        }
        return undefined
      },
    })
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mountMatrix(pinia)
    await flushPromises()

    await findButton(wrapper, 'Тестовая доставка')!.trigger('click')
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toContain('Не удалось начать тестовую доставку.')

    await findButton(wrapper, 'Тестовая доставка')!.trigger('click')
    await flushPromises()

    const testPosts = calls.filter(call => call.path === '/api/v1/notifications/preferences/test' && call.method === 'POST')
    expect(testPosts).toHaveLength(2)
    expect(testPosts[0]!.headers.get('Idempotency-Key')).toBe(testPosts[1]!.headers.get('Idempotency-Key'))

    expect(findButton(wrapper, 'Тестовая доставка')!.attributes('disabled')).toBeDefined()
    await findButton(wrapper, 'Проверить статус')!.trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('Доставлено (тест)')
    expect(findButton(wrapper, 'Тестовая доставка')!.attributes('disabled')).toBeUndefined()
  })

  it('isolates state by queryScope and drops stale responses on company switch', async () => {
    const { pinia, session } = setupSession(COMPANY_A, ROLE_A)
    let resolveCompanyB: ((response: Response) => void) | undefined
    const companyBPending = new Promise<Response>(resolve => {
      resolveCompanyB = resolve
    })
    const { fetchMock, calls } = createFetchMock({
      onRequest: (path, init) => {
        const company = new Headers(init.headers).get('FlexCrm-Company-Id')
        if (path === '/api/v1/notifications/preferences' && (!init.method || init.method === 'GET')) {
          if (company === COMPANY_A) {
            return matrixResponse([{ category: 'tasks', digest_mode: 'daily', channel_modes: { in_app: 'daily' }, quiet_hours_json: { timezone: 'UTC', start_minute: 1320, end_minute: 420 } }], V1)
          }
          if (company === COMPANY_B) return companyBPending
        }
        return undefined
      },
    })
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mountMatrix(pinia)
    await flushPromises()
    expect((wrapper.get('select[aria-label="tasks: В системе"]').element as HTMLSelectElement).value).toBe('daily')
    expect((wrapper.get('input[type="checkbox"]').element as HTMLInputElement).checked).toBe(true)

    // Switch company -> local state resets immediately, fetches for COMPANY_B
    session.activeCompanyId = COMPANY_B
    session.activeRoleId = ROLE_B
    session.contextEpoch = 2
    session.ensureAssertion = vi.fn(async () => 'test-assertion-token-b')
    await flushPromises()
    expect(wrapper.find('table').exists()).toBe(false)

    resolveCompanyB?.(matrixResponse([{ category: 'tasks', digest_mode: 'instant', channel_modes: { in_app: 'instant' }, quiet_hours_json: null }], V2))
    await flushPromises()

    expect((wrapper.get('select[aria-label="tasks: В системе"]').element as HTMLSelectElement).value).toBe('instant')
    expect((wrapper.get('input[type="checkbox"]').element as HTMLInputElement).checked).toBe(false)
    expect(calls.some(call => call.headers.get('FlexCrm-Company-Id') === COMPANY_B && call.headers.get('FlexCrm-Active-Role') === ROLE_B)).toBe(true)
  })

  it('renders mobile accordion with active channel summary and inline save without duplicating table selects', async () => {
    Object.defineProperty(window, 'matchMedia', {
      configurable: true,
      writable: true,
      value: vi.fn().mockImplementation((query: string) => ({
        matches: true,
        media: query,
        addEventListener: vi.fn(),
        removeEventListener: vi.fn(),
      })),
    })

    const { pinia } = setupSession()
    const { fetchMock } = createFetchMock()
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mountMatrix(pinia)
    await flushPromises()

    expect(wrapper.find('table').exists()).toBe(false)
    expect(wrapper.find('[aria-label="Группы событий"]').exists()).toBe(true)
    expect(wrapper.findAll('select[aria-label="tasks: В системе"]')).toHaveLength(1)
    expect(wrapper.text()).toContain('В системе: Сразу')

    // Expand another group
    const assignedHeader = wrapper.get('[data-category="task.assigned"] button.channel-matrix__group-header')
    await assignedHeader.trigger('click')
    expect(assignedHeader.attributes('aria-expanded')).toBe('true')
    expect(wrapper.findAll('select[aria-label="task.assigned: В системе"]')).toHaveLength(1)

    await wrapper.get('select[aria-label="task.assigned: В системе"]').setValue('hourly')
    const saveInGroup = wrapper.find('[data-category="task.assigned"]').findAll('button').find(button => button.text().includes('Предпросмотр и сохранить'))
    expect(saveInGroup).toBeTruthy()
    await saveInGroup!.trigger('click')
    await flushPromises()
    expect(wrapper.get('[role="region"][aria-label="Подтвердить изменения"]').text()).toContain('task.assigned · in_app · Раз в час')
  })

  it('keeps other cells usable when a single preview request fails and emits close', async () => {
    const { pinia } = setupSession()
    const { fetchMock } = createFetchMock({
      onRequest: (path, init) => {
        if (path === '/api/v1/notifications/preferences/preview' && typeof init.body === 'string') {
          const payload = JSON.parse(init.body) as { category: string; channel: string }
          if (payload.category === 'tasks' && payload.channel === 'email') {
            return jsonResponse({ code: 'temporary_error' }, 500)
          }
        }
        return undefined
      },
    })
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mountMatrix(pinia)
    await flushPromises()

    expect(wrapper.get('select[aria-label="tasks: В системе"]').attributes('disabled')).toBeUndefined()
    expect(wrapper.text()).toContain('Не удалось получить прогноз.')

    await findButton(wrapper, 'Назад к уведомлениям')!.trigger('click')
    expect(wrapper.emitted('close')).toHaveLength(1)
  })
})
