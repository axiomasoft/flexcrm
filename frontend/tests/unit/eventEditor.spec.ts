import { QueryClient } from '@tanstack/vue-query'
import { createPinia, setActivePinia } from 'pinia'
import { flushPromises, mount } from '@vue/test-utils'
import { THEME_INJECTION_KEY } from '@themeply/vue'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { defineComponent, h, nextTick, ref, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('~/components/ui/controls', async () => {
  const actual = await vi.importActual<typeof import('~/components/ui/controls')>('~/components/ui/controls')
  const { defineComponent, h, watch } = await import('vue')
  const FakeSelect = defineComponent({
    name: 'FxSelect',
    inheritAttrs: true,
    props: {
      value: { type: [String, Number, Array], default: '' },
      options: { type: Array, default: () => [] },
      placeholder: { type: String, default: '' },
      clearable: Boolean,
      filterable: Boolean,
      loading: Boolean,
      disabled: Boolean,
    },
    emits: ['update:value'],
    setup(props, { emit, attrs }) {
      return () => h('select', {
        ...attrs,
        value: props.value ?? '',
        disabled: props.disabled,
        onChange: (event: Event) => {
          const val = (event.target as HTMLSelectElement).value
          emit('update:value', val)
        },
      }, (props.options as Array<{ label: string; value: string | number }>).map((opt) =>
        h('option', { value: String(opt.value) }, opt.label),
      ))
    },
  })
  const FakeTextField = defineComponent({
    name: 'FxTextField',
    inheritAttrs: true,
    props: {
      value: { type: String, default: '' },
      type: { type: String, default: 'text' },
      placeholder: { type: String, default: '' },
      autosize: { type: [Boolean, Object], default: false },
    },
    emits: ['update:value', 'keydown'],
    setup(props, { emit, attrs }) {
      const tag = props.type === 'textarea' ? 'textarea' : 'input'
      return () => h(tag, {
        ...attrs,
        value: props.value ?? '',
        placeholder: props.placeholder,
        onInput: (event: Event) => {
          emit('update:value', (event.target as HTMLInputElement).value)
        },
        onKeydown: (event: KeyboardEvent) => emit('keydown', event),
      })
    },
  })
  const FakeInputNumber = defineComponent({
    name: 'FxInputNumber',
    inheritAttrs: true,
    props: {
      value: { type: Number, default: 0 },
      min: { type: Number, default: undefined },
      max: { type: Number, default: undefined },
      step: { type: Number, default: 1 },
    },
    emits: ['update:value'],
    setup(props, { emit, attrs }) {
      return () => h('input', {
        ...attrs,
        type: 'number',
        value: props.value ?? 0,
        onInput: (event: Event) => {
          const num = Number((event.target as HTMLInputElement).value)
          emit('update:value', Number.isFinite(num) ? num : 0)
        },
      })
    },
  })
  const FakeSwitch = defineComponent({
    name: 'FxSwitch',
    inheritAttrs: true,
    props: {
      value: Boolean,
      disabled: Boolean,
    },
    emits: ['update:value'],
    setup(props, { emit, attrs }) {
      return () => h('button', {
        ...attrs,
        type: 'button',
        role: 'switch',
        'aria-checked': String(Boolean(props.value)),
        disabled: props.disabled,
        onClick: () => {
          if (!props.disabled) emit('update:value', !props.value)
        },
      })
    },
  })
  const FakeCheckbox = defineComponent({
    name: 'FxCheckbox',
    inheritAttrs: true,
    props: {
      checked: Boolean,
      disabled: Boolean,
    },
    emits: ['update:checked'],
    setup(props, { slots, emit, attrs }) {
      return () => h('label', [
        h('input', {
          ...attrs,
          type: 'checkbox',
          checked: Boolean(props.checked),
          disabled: props.disabled,
          onChange: (event: Event) => emit('update:checked', (event.target as HTMLInputElement).checked),
        }),
        slots.default?.(),
      ])
    },
  })
  const FakeDrawer = defineComponent({
    name: 'FxDrawer',
    props: { show: Boolean, placement: String, width: String },
    emits: ['update:show', 'after-leave'],
    setup(props, { slots, emit }) {
      watch(() => props.show, (show, prev) => {
        if (prev && !show) emit('after-leave')
      })
      return () => props.show ? h('div', { class: 'drawer-stub' }, slots.default?.()) : null
    },
  })
  const FakeDrawerContent = defineComponent({
    name: 'FxDrawerContent',
    props: { title: String, closable: Boolean, bodyContentStyle: Object },
    emits: ['close'],
    setup(_props, { slots, emit }) {
      return () => h('div', { class: 'drawer-content-stub' }, [
        h('button', { type: 'button', 'data-drawer-close': '', onClick: () => emit('close') }, 'Закрыть'),
        slots.default?.(),
      ])
    },
  })
  return {
    ...actual,
    FxSelect: FakeSelect,
    FxTextField: FakeTextField,
    FxInputNumber: FakeInputNumber,
    FxSwitch: FakeSwitch,
    FxCheckbox: FakeCheckbox,
    FxDrawer: FakeDrawer,
    FxDrawerContent: FakeDrawerContent,
  }
})

vi.mock('~/components/ui/FxSheet.vue', async () => {
  const { defineComponent, h, watch } = await import('vue')
  return {
    default: defineComponent({
      name: 'FxSheet',
      props: {
        show: Boolean,
        title: String,
        width: Number,
        busy: Boolean,
      },
      emits: ['close', 'after-leave'],
      setup(props, { slots, emit }) {
        watch(() => props.show, (show, prev) => {
          if (prev && !show) emit('after-leave')
        })
        return () => props.show
          ? h('div', { class: 'sheet-stub', 'data-sheet-width': String(props.width ?? '') }, [
              h('h2', { 'data-sheet-title': '' }, props.title ?? ''),
              slots.default?.(),
            ])
          : null
      },
    }),
  }
})

import EventEditor, { type EventEditorDraft } from '~/features/calendar/EventEditor.vue'
import { normalizeRecurrenceIdInstant } from '~/features/calendar/sourceAdapter'
import { setApiRuntime } from '~/core/api/clientSingleton'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import { useSessionStore } from '~/stores/session.store'

const COMPANY_A = '01950000-0000-7000-8000-00000000000a'
const COMPANY_B = '01950000-0000-7000-8000-00000000000b'
const ROLE_A = '01950000-0000-7000-8000-00000000001a'
const ROLE_B = '01950000-0000-7000-8000-00000000001b'
const CAL_1 = '01950000-0000-7000-8000-000000000101'
const RES_1 = '01950000-0000-7000-8000-000000000140'
const RES_CAL_1 = '01950000-0000-7000-8000-000000000141'
const EVENT_1 = '01950000-0000-7000-8000-000000000201'
const EVENT_2 = '01950000-0000-7000-8000-000000000202'
const USER_1 = '01950000-0000-7000-8000-000000000301'
const USER_2 = '01950000-0000-7000-8000-000000000302'
const TASK_1 = '01950000-0000-7000-8000-000000000401'
const REM_1 = '01950000-0000-7000-8000-000000000501'
const REM_2 = '01950000-0000-7000-8000-000000000502'

const DEFAULT_CALENDARS = [
  {
    id: CAL_1,
    name: 'Рабочий',
    kind: 'personal' as const,
    is_default: true,
    company_default_acl: 'view_busy' as const,
  },
]

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': status >= 400 ? 'application/problem+json' : 'application/json' },
  })
}

function provideTheme() {
  const preference = ref('light')
  return {
    [THEME_INJECTION_KEY]: {
      preference,
      set: (value: string) => {
        preference.value = value
      },
    },
  }
}

async function mountEditor(
  props: {
    show?: boolean
    loadCalendars?: boolean
    mode?: 'create' | 'edit'
    eventId?: string | null
    recurrenceId?: string | null
    initialDraft?: Partial<EventEditorDraft> | null
    defaultTab?: 'event' | 'reminder'
    initialExpanded?: boolean
    tzid?: string
    subjectRef?: string | null
  },
  fetchImpl: typeof fetch,
) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.identity = {
    id: '01950000-0000-7000-8000-000000000999',
    fullName: 'Тестер',
    email: 'test@example.com',
    avatarUrl: undefined,
  }
  session.activeAccountId = 'acc-1'
  session.activeCompanyId = COMPANY_A
  session.activeRoleId = ROLE_A
  session.sessionEpoch = 1
  session.ensureAssertion = vi.fn().mockResolvedValue('test-assertion')

  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  })
  setApiRuntime({
    config: {
      ...DEFAULT_RUNTIME_CONFIG,
      apiMode: 'live',
      apiBaseUrl: 'http://localhost',
      uiVersion: 'test-1',
    },
    api: {} as never,
    queryClient,
  })

  vi.stubGlobal('fetch', fetchImpl)

  const show = ref(props.show ?? true)
  const Wrapper = defineComponent({
    setup() {
      return () => h(NConfigProvider, null, () =>
        h(NMessageProvider, null, () =>
          h(EventEditor, {
            show: show.value,
            mode: props.mode ?? 'create',
            eventId: props.eventId ?? null,
            recurrenceId: props.recurrenceId ?? null,
            initialDraft: props.initialDraft ?? null,
            defaultTab: props.defaultTab ?? 'event',
            initialExpanded: props.initialExpanded ?? false,
            tzid: props.tzid ?? 'Europe/Astrakhan',
            subjectRef: props.subjectRef ?? null,
            calendars: props.loadCalendars ? [] : DEFAULT_CALENDARS,
          }),
        ),
      )
    },
  })

  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/work/calendar', component: { template: '<div />' } }],
  })
  await router.push('/work/calendar')
  await router.isReady()

  const wrapper = mount(Wrapper, {
    global: {
      plugins: [pinia, router, vaporInteropPlugin],
      provide: provideTheme(),
    },
  })

  await flushPromises()
  await nextTick()
  return { wrapper, session, show }
}

function defaultMockHandlers(overrides?: (url: URL, init?: RequestInit) => Promise<Response | null> | Response | null): typeof fetch {
  return vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
    const rawUrl = typeof input === 'string' ? input : input instanceof URL ? input.toString() : input.url
    const url = new URL(rawUrl, 'http://localhost')
    if (overrides) {
      const custom = await overrides(url, init)
      if (custom) return custom
    }
    if (url.pathname === '/api/v1/calendars') {
      return jsonResponse(DEFAULT_CALENDARS)
    }
    if (url.pathname === '/api/v1/calendar/resources') {
      return jsonResponse([
        {
          id: RES_1,
          calendar_id: RES_CAL_1,
          kind: 'meeting_room',
          code: 'ROOM-A',
          name: 'Переговорная А',
          capacity: 8,
        },
      ])
    }
    if (url.pathname === '/api/v1/calendar/free-busy') {
      return jsonResponse({})
    }
    if (url.pathname === '/api/v1/calendar/personal-reminders' && (!init?.method || init.method === 'GET')) {
      return jsonResponse({ items: [], nextCursor: null })
    }
    return jsonResponse({ detail: 'Unhandled route in mock' }, 404)
  })
}

async function flushUi(ms = 0) {
  if (ms > 0) {
    vi.advanceTimersByTime(ms)
  }
  await flushPromises()
  await nextTick()
}

describe('EventEditor (UI-32)', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-12-17T06:00:00Z'))
  })

  afterEach(() => {
    vi.useRealTimers()
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
  })

  it('normalizes recurrence_id instants while preserving timezone offset', () => {
    expect(normalizeRecurrenceIdInstant('2026-12-17T23:30:00+04:00')).toBe('2026-12-17T23:30:00+04:00')
    expect(normalizeRecurrenceIdInstant('2026-12-17T19:30:00.000Z')).toBe('2026-12-17T19:30:00Z')
    expect(normalizeRecurrenceIdInstant('2026-12-17T23:30:00.123456+04:00')).toBe('2026-12-17T23:30:00+04:00')
    expect(normalizeRecurrenceIdInstant('not-an-instant')).toBeNull()
    expect(normalizeRecurrenceIdInstant('')).toBeNull()
  })

  it('expands quick form to full form without losing draft and creates event with Idempotency-Key', async () => {
    const createBodies: Array<{ key: string | null; body: Record<string, unknown> }> = []
    const fetchMock = defaultMockHandlers((url, init) => {
      if (url.pathname === '/api/v1/calendar/events' && init?.method === 'POST') {
        const headers = new Headers(init.headers)
        createBodies.push({
          key: headers.get('Idempotency-Key'),
          body: JSON.parse(String(init.body || '{}')),
        })
        return jsonResponse({
          id: EVENT_2,
          calendar_id: CAL_1,
          title: 'Синхронизация',
          dtstart_local: '2026-12-17T10:00:00',
          timezone: 'Europe/Astrakhan',
          duration_seconds: 3600,
          version: 1,
          discussion_status: 'failed',
        }, 201)
      }
      return null
    })

    const { wrapper } = await mountEditor({
      mode: 'create',
      initialDraft: {
        calendar_id: CAL_1,
        startDate: '2026-12-17',
        startTime: '10:00',
        timezone: 'Europe/Astrakhan',
      },
    }, fetchMock)

    expect(wrapper.find('[data-editor-mode="quick"]').exists()).toBe(true)
    await wrapper.find('[data-field="title"]').setValue('Синхронизация')
    await wrapper.find('[data-field="start_date"]').setValue('2026-12-18')
    await wrapper.find('[data-field="start_time"]').setValue('14:30')

    await wrapper.find('[data-expand-full]').trigger('click')
    await flushUi()

    expect(wrapper.find('[data-editor-mode="full"]').exists()).toBe(true)
    expect((wrapper.find('[data-field="title"]').element as HTMLInputElement).value).toBe('Синхронизация')
    expect((wrapper.find('[data-field="start_date"]').element as HTMLInputElement).value).toBe('2026-12-18')
    expect((wrapper.find('[data-field="start_time"]').element as HTMLInputElement).value).toBe('14:30')

    await wrapper.find('form').trigger('submit.prevent')
    await flushUi()

    expect(createBodies).toHaveLength(1)
    expect(createBodies[0]!.key).toMatch(/^[!-~]{1,128}$/)
    expect(createBodies[0]!.body.title).toBe('Синхронизация')
    expect(createBodies[0]!.body.dtstart_local).toBe('2026-12-18T14:30:00')
    expect(createBodies[0]!.body.timezone).toBe('Europe/Astrakhan')
    expect(wrapper.find('[data-discussion-status][data-discussion-state="failed"]').exists()).toBe(true)
    expect(wrapper.find('[data-editor-success]').exists()).toBe(true)
  })

  it('validates fields and attendee UUIDs while preserving user input', async () => {
    const fetchMock = defaultMockHandlers()
    const { wrapper } = await mountEditor({
      mode: 'create',
      initialExpanded: true,
      initialDraft: {
        calendar_id: CAL_1,
        startDate: '2026-12-17',
        startTime: '10:00',
        timezone: 'Europe/Astrakhan',
      },
    }, fetchMock)

    // Empty title rejected
    await wrapper.find('form').trigger('submit.prevent')
    await flushUi()
    expect(wrapper.find('[data-editor-error]').text()).toContain('название')

    // Invalid attendee UUID rejected and input preserved
    const attendeeInput = wrapper.find('[data-field="attendee_input"]')
    await attendeeInput.setValue('not-a-uuid')
    await wrapper.findAll('button').find((b) => b.text().trim() === 'Добавить')!.trigger('click')
    await flushUi()
    expect(wrapper.find('[data-attendee-error]').exists()).toBe(true)
    expect((attendeeInput.element as HTMLInputElement).value).toBe('not-a-uuid')

    // Valid UUIDs added and deduplicated case-insensitively
    await attendeeInput.setValue(`${USER_1.toUpperCase()}, ${USER_1}, ${USER_2}`)
    await wrapper.findAll('button').find((b) => b.text().trim() === 'Добавить')!.trigger('click')
    await flushUi()
    expect(wrapper.find('[data-attendee-error]').exists()).toBe(false)
    expect(wrapper.find('[data-freebusy-attendees-note]').text()).toContain('2')

    // Title > 255 rejected
    await wrapper.find('[data-field="title"]').setValue('А'.repeat(256))
    await wrapper.find('form').trigger('submit.prevent')
    await flushUi()
    expect(wrapper.find('[data-editor-error]').text()).toContain('255')
    expect((wrapper.find('[data-field="title"]').element as HTMLInputElement).value).toHaveLength(256)
  })

  it('shows free vs busy overlap accurately, ignores transparent slots, covers overnight window and handles 403', async () => {
    const fbUrls: string[] = []
    let mode: 'free' | 'busy' | 'transparent' | 'forbidden' = 'free'
    const fetchMock = defaultMockHandlers((url) => {
      if (url.pathname === '/api/v1/calendar/free-busy') {
        fbUrls.push(url.toString())
        if (mode === 'forbidden') return jsonResponse({ detail: 'Forbidden' }, 403)
        if (mode === 'free') {
          return jsonResponse({
            [CAL_1]: [
              { slot: '[2026-12-17 09:00:00+04,2026-12-17 10:00:00+04)', transparency: 'opaque', status: 'confirmed' },
            ],
          })
        }
        if (mode === 'transparent') {
          return jsonResponse({
            [CAL_1]: [
              { slot: '[2026-12-17 23:00:00+04,2026-12-18 01:00:00+04)', transparency: 'transparent', status: 'confirmed' },
            ],
          })
        }
        return jsonResponse({
          [CAL_1]: [
            { slot: '[2026-12-18 00:00:00+04,2026-12-18 01:00:00+04)', transparency: 'opaque', status: 'confirmed' },
          ],
        })
      }
      return null
    })

    const { wrapper } = await mountEditor({
      mode: 'create',
      initialExpanded: true,
      initialDraft: {
        calendar_id: CAL_1,
        startDate: '2026-12-17',
        startTime: '23:30',
        durationMinutes: 60,
        timezone: 'Europe/Astrakhan',
      },
    }, fetchMock)

    await flushUi(250)
    // Overnight meeting 23:30 + 60m crosses midnight into 2026-12-18 -> until must cover 2026-12-19
    expect(fbUrls.at(-1)).toContain('until=2026-12-19')
    expect(wrapper.find('[data-midnight-tag]').exists()).toBe(true)
    expect(wrapper.find('[data-freebusy-free]').exists()).toBe(true)

    const refreshBtn = () => wrapper.find('[data-freebusy-section] button')

    mode = 'transparent'
    await refreshBtn().trigger('click')
    await flushUi()
    expect(wrapper.find('[data-freebusy-free]').exists()).toBe(true)

    mode = 'busy'
    await refreshBtn().trigger('click')
    await flushUi()
    expect(wrapper.find('[data-freebusy-busy]').exists()).toBe(true)

    mode = 'forbidden'
    await refreshBtn().trigger('click')
    await flushUi()
    expect(wrapper.find('[data-freebusy-forbidden]').exists()).toBe(true)
  })

  it('moves a single recurring occurrence across midnight without clobbering start date or sending rrule', async () => {
    const patchBodies: Array<Record<string, unknown>> = []
    const fetchMock = defaultMockHandlers((url, init) => {
      if (url.pathname === `/api/v1/calendar/events/${EVENT_1}` && (!init?.method || init.method === 'GET')) {
        return jsonResponse({
          id: EVENT_1,
          calendar_id: CAL_1,
          title: 'Ночное дежурство',
          dtstart_local: '2026-12-03T23:30:00',
          timezone: 'Europe/Astrakhan',
          duration_seconds: 3600,
          rrule: 'FREQ=WEEKLY;BYDAY=TH',
          resource_id: null,
          version: 4,
          status: 'confirmed',
        })
      }
      if (url.pathname === `/api/v1/calendar/events/${EVENT_1}` && init?.method === 'PATCH') {
        const body = JSON.parse(String(init.body || '{}'))
        patchBodies.push(body)
        return jsonResponse({
          id: EVENT_1,
          calendar_id: CAL_1,
          title: body.title,
          dtstart_local: '2026-12-03T23:30:00',
          timezone: body.timezone,
          duration_seconds: body.duration_seconds,
          rrule: 'FREQ=WEEKLY;BYDAY=TH',
          version: 5,
          status: 'confirmed',
        })
      }
      return null
    })

    const { wrapper } = await mountEditor({
      mode: 'edit',
      eventId: EVENT_1,
      recurrenceId: '2026-12-17T23:30:00.000+04:00',
      initialDraft: {
        calendar_id: CAL_1,
        title: 'Ночное дежурство',
        startDate: '2026-12-17',
        startTime: '23:30',
        durationMinutes: 60,
        timezone: 'Europe/Astrakhan',
        scope: 'this_only',
        recurrence_id: '2026-12-17T23:30:00.000+04:00',
        version: 4,
      },
    }, fetchMock)

    await flushUi()

    // Must preserve the clicked occurrence's date (2026-12-17), NOT overwrite with series root (2026-12-03)
    expect((wrapper.find('[data-field="start_date"]').element as HTMLInputElement).value).toBe('2026-12-17')
    expect((wrapper.find('[data-field="start_time"]').element as HTMLInputElement).value).toBe('23:30')
    expect(wrapper.find('[data-midnight-tag]').exists()).toBe(true)
    expect(wrapper.find('[data-scope-this-only-hint]').exists()).toBe(true)

    // Move ONLY this occurrence across midnight to 2026-12-18 00:30
    await wrapper.find('[data-field="start_date"]').setValue('2026-12-18')
    await wrapper.find('[data-field="start_time"]').setValue('00:30')
    await wrapper.find('form').trigger('submit.prevent')
    await flushUi()

    expect(patchBodies).toHaveLength(1)
    expect(patchBodies[0]!.scope).toBe('this_only')
    expect(patchBodies[0]!.recurrence_id).toBe('2026-12-17T23:30:00+04:00')
    expect(patchBodies[0]!.dtstart_local).toBe('2026-12-18T00:30:00')
    expect(patchBodies[0]!.version).toBe(4)
    expect('rrule' in patchBodies[0]!).toBe(false)
    expect(patchBodies[0]).not.toHaveProperty('attendees')
    expect(wrapper.find('[data-field="attendee_input"]').exists()).toBe(false)
    expect('resource_id' in patchBodies[0]!).toBe(false)
  })

  it('prevents double-click duplicate submissions on create', async () => {
    let resolveCreate: ((res: Response) => void) | null = null
    let postCount = 0
    const fetchMock = defaultMockHandlers((url, init) => {
      if (url.pathname === '/api/v1/calendar/events' && init?.method === 'POST') {
        postCount += 1
        return new Promise<Response>((resolve) => {
          resolveCreate = resolve
        })
      }
      return null
    })

    const { wrapper } = await mountEditor({
      mode: 'create',
      initialDraft: {
        calendar_id: CAL_1,
        title: 'Двойной клик тест',
        startDate: '2026-12-17',
        startTime: '11:00',
        timezone: 'Europe/Astrakhan',
      },
    }, fetchMock)

    const form = wrapper.find('form')
    await form.trigger('submit.prevent')
    await form.trigger('submit.prevent')
    await flushUi()

    expect(postCount).toBe(1)

    resolveCreate!(jsonResponse({
      id: EVENT_2,
      calendar_id: CAL_1,
      title: 'Двойной клик тест',
      dtstart_local: '2026-12-17T11:00:00',
      timezone: 'Europe/Astrakhan',
      duration_seconds: 3600,
      version: 1,
    }, 201))
    await flushUi()
  })

  it('handles network retry with same Idempotency-Key, 422 preserving draft, and 409 conflict recovery', async () => {
    const attempts: Array<{ key: string | null; title: string }> = []
    let nextResult: 'network' | '422' | '409' | 'ok' = 'network'

    const fetchMock = defaultMockHandlers((url, init) => {
      if (url.pathname === '/api/v1/calendar/events' && init?.method === 'POST') {
        const headers = new Headers(init.headers)
        const body = JSON.parse(String(init.body || '{}'))
        attempts.push({ key: headers.get('Idempotency-Key'), title: body.title })
        if (nextResult === 'network') {
          return Promise.reject(new TypeError('Failed to fetch'))
        }
        if (nextResult === '422') {
          return jsonResponse({
            title: 'Unprocessable Content',
            detail: 'Recurring resource bookings are unavailable.',
            errors: { resource_id: ['Нельзя бронировать переговорную для серии'] },
            status: 422,
          }, 422)
        }
        if (nextResult === '409') {
          return jsonResponse({
            title: 'Переговорная занята в выбранное время',
            error_code: 'resource_booking_conflict',
            status: 409,
          }, 409)
        }
        return jsonResponse({
          id: EVENT_2,
          calendar_id: CAL_1,
          title: body.title,
          dtstart_local: body.dtstart_local,
          timezone: body.timezone,
          duration_seconds: body.duration_seconds,
          version: 1,
          discussion_status: 'failed',
        }, 201)
      }
      return null
    })

    const { wrapper } = await mountEditor({
      mode: 'create',
      initialDraft: {
        calendar_id: CAL_1,
        title: 'Сетевой тест',
        startDate: '2026-12-17',
        startTime: '15:00',
        timezone: 'Europe/Astrakhan',
        resource_id: RES_1,
      },
    }, fetchMock)

    // 1. Network failure -> draft kept, retry button visible
    await wrapper.find('form').trigger('submit.prevent')
    await flushUi()
    expect(wrapper.find('[data-editor-error]').text()).toContain('Failed to fetch')
    expect((wrapper.find('[data-field="title"]').element as HTMLInputElement).value).toBe('Сетевой тест')
    expect(wrapper.find('[data-retry-event]').exists()).toBe(true)

    // 2. Local retry succeeds using the EXACT same Idempotency-Key
    nextResult = 'ok'
    await wrapper.find('[data-retry-event]').trigger('click')
    await flushUi()
    expect(attempts).toHaveLength(2)
    expect(attempts[1]!.key).toBe(attempts[0]!.key)
    expect(wrapper.find('[data-editor-success]').exists()).toBe(true)

    // 3. 422 validation error preserves input and surfaces detail + field errors without retry button
    nextResult = '422'
    await wrapper.find('[data-field="title"]').setValue('Встреча 422')
    await wrapper.find('form').trigger('submit.prevent')
    await flushUi()
    expect(wrapper.find('[data-editor-error]').text()).toContain('Recurring resource bookings are unavailable.')
    expect(wrapper.find('[data-editor-error]').text()).toContain('resource_id')
    expect(wrapper.find('[data-retry-event]').exists()).toBe(false)
    expect((wrapper.find('[data-field="title"]').element as HTMLInputElement).value).toBe('Встреча 422')

    // 4. 409 conflict banner preserves input
    nextResult = '409'
    await wrapper.find('form').trigger('submit.prevent')
    await flushUi()
    expect(wrapper.find('[data-conflict-banner][data-conflict-kind="resource"]').exists()).toBe(true)
    expect((wrapper.find('[data-field="title"]').element as HTMLInputElement).value).toBe('Встреча 422')
  })

  it('fails closed on 403 during event load and clears sensitive fields', async () => {
    const fetchMock = defaultMockHandlers((url) => {
      if (url.pathname === `/api/v1/calendar/events/${EVENT_1}`) {
        return jsonResponse({ detail: 'Forbidden' }, 403)
      }
      if (url.pathname === '/api/v1/calendar/personal-reminders') {
        return jsonResponse({
          items: [
            {
              id: REM_1,
              source: { type: 'event', id: EVENT_1 },
              sourceTitle: 'СЕКРЕТНАЯ ВСТРЕЧА',
              sourceAccessible: true,
              tzid: 'Europe/Astrakhan',
              fireAt: '2026-12-17T12:00:00+04:00',
              state: 'scheduled',
              version: 1,
            },
          ],
          nextCursor: null,
        })
      }
      return null
    })

    const { wrapper } = await mountEditor({
      mode: 'edit',
      eventId: EVENT_1,
      initialDraft: {
        calendar_id: CAL_1,
        title: 'КЭШИРОВАННОЕ НАЗВАНИЕ',
        startDate: '2026-12-17',
        startTime: '12:00',
        timezone: 'Europe/Astrakhan',
      },
    }, fetchMock)

    await flushUi()

    expect(wrapper.find('[data-access-denied]').exists()).toBe(true)
    expect(wrapper.find('form').exists()).toBe(false)
    expect(wrapper.find('[data-submit-event]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('КЭШИРОВАННОЕ НАЗВАНИЕ')
    expect(wrapper.text()).not.toContain('СЕКРЕТНАЯ ВСТРЕЧА')

    // Reminders tab also remains fail-closed
    await wrapper.find('[data-tab="reminder"]').trigger('click')
    await flushUi()
    expect(wrapper.find('[data-reminders-section]').exists()).toBe(true)
    expect(wrapper.find('[data-reminders-denied]').exists()).toBe(true)
    expect(wrapper.find('.fx-ev-rem-form').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('СЕКРЕТНАЯ ВСТРЕЧА')
  })

  it.each([true, false])('never reuses a calendar after a scope change and a denied list (fetched %s)', async (loadCalendars) => {
    let denied = false
    const requests: string[] = []
    const fetchMock = defaultMockHandlers((url, init) => {
      if (!denied) return null
      requests.push(url.pathname)
      if (url.pathname === '/api/v1/calendars' || url.pathname.endsWith('/resources')) return jsonResponse({}, 403)
      if (init?.method === 'POST') return jsonResponse({}, 500)
      return null
    })
    const { wrapper, session, show } = await mountEditor({
      loadCalendars, initialDraft: { title: 'Проверка', calendar_id: CAL_1, resource_id: RES_1 },
    }, fetchMock)
    await flushUi(500)
    expect((wrapper.get('[data-field="calendar_id"]').element as HTMLSelectElement).value).toBe(CAL_1)
    show.value = false
    await flushUi()
    denied = true
    if (loadCalendars) session.activeCompanyId = COMPANY_B
    else session.activeRoleId = ROLE_B
    await flushUi()
    show.value = true
    await flushUi()
    await flushUi(500)
    await wrapper.get('form').trigger('submit')
    await flushUi()
    expect(wrapper.get('[data-submit-event]').attributes('disabled')).toBeDefined()
    expect(requests).toContain('/api/v1/calendars')
    expect(requests).not.toContain('/api/v1/calendar/free-busy')
    expect(requests).not.toContain('/api/v1/calendar/events')
    expect(wrapper.text()).toContain('Выберите календарь')
    wrapper.unmount()
  })

  it('blocks mutations until successful retry and ignores the grid key for a one-off event', async () => {
    const event = {
      id: EVENT_1, calendar_id: CAL_1, title: 'Разовая встреча', description: 'Не потерять',
      dtstart_local: '2026-12-17T10:00:00', timezone: 'UTC', version: 3, rrule: null,
      attendees: [COMPANY_A],
    }
    let attempts = 0
    const changes: Record<string, unknown>[] = []
    const fetchMock = defaultMockHandlers((url, init) => {
      if (!url.pathname.endsWith('/events/' + EVENT_1)) return null
      if (init?.method === 'PATCH') changes.push(JSON.parse(String(init.body)))
      else if (init?.method === 'DELETE') {
        changes.push(Object.fromEntries(url.searchParams))
        return new Response(null, { status: 204 })
      } else if (++attempts === 1) return jsonResponse({}, 503)
      return jsonResponse(event)
    })
    const { wrapper } = await mountEditor({
      mode: 'edit', eventId: EVENT_1, recurrenceId: '2026-12-17T10:00:00Z',
      initialDraft: { title: 'Из окна', scope: 'this_only', version: 3 },
    }, fetchMock)
    expect(wrapper.find('form').exists()).toBe(false)
    expect(wrapper.find('[data-delete-event]').exists()).toBe(false)
    expect(wrapper.find('[data-rsvp-section]').exists()).toBe(false)
    await wrapper.get('[data-retry-event]').trigger('click')
    await flushUi()
    await wrapper.get('form').trigger('submit')
    await flushUi()
    await wrapper.get('[data-delete-event]').trigger('click')
    await flushUi()
    expect(changes).toHaveLength(2)
    expect(changes[0]).toMatchObject({ description: event.description, attendees: event.attendees })
    for (const change of changes) {
      expect(change).not.toHaveProperty('scope')
      expect(change).not.toHaveProperty('recurrence_id')
    }
    wrapper.unmount()
  })

  it('fails closed when session queryScope changes while editor is open', async () => {
    const fetchMock = defaultMockHandlers()
    const { wrapper, session } = await mountEditor({
      mode: 'create',
      initialDraft: {
        calendar_id: CAL_1,
        title: 'Встреча компании A',
        startDate: '2026-12-17',
        startTime: '10:00',
        timezone: 'Europe/Astrakhan',
      },
    }, fetchMock)

    session.activeCompanyId = COMPANY_B
    session.activeRoleId = ROLE_B
    await flushUi()

    expect(wrapper.find('[data-access-denied]').exists()).toBe(true)
    expect(wrapper.find('form').exists()).toBe(false)
  })

  it('manages personal reminders: validates relative source, creates, cancels, hides revoked title, and handles 403 fail-closed', async () => {
    const remindersList = [
      {
        id: REM_1,
        source: { type: 'task', id: TASK_1 },
        sourceTitle: 'СЕКРЕТНАЯ ЗАДАЧА',
        sourceAccessible: false,
        tzid: 'Europe/Astrakhan',
        fireAt: '2026-12-17T15:00:00+04:00',
        offsetMinutes: 30,
        state: 'scheduled',
        version: 2,
      },
    ]
    let currentReminders = [...remindersList]
    let denyReminders = false
    const createdPayloads: Array<Record<string, unknown>> = []
    const cancelCalls: string[] = []

    const fetchMock = defaultMockHandlers((url, init) => {
      if (url.pathname === '/api/v1/calendar/personal-reminders') {
        if (denyReminders) return jsonResponse({ detail: 'Forbidden' }, 403)
        if (!init?.method || init.method === 'GET') {
          return jsonResponse({ items: currentReminders, nextCursor: null })
        }
        if (init.method === 'POST') {
          const body = JSON.parse(String(init.body || '{}'))
          createdPayloads.push(body)
          const item = {
            id: REM_2,
            source: body.source ?? null,
            sourceTitle: 'Подготовить отчёт',
            sourceAccessible: true,
            tzid: body.tzid,
            fireAt: body.remindAt ?? '2026-12-17T16:45:00+04:00',
            offsetMinutes: body.offsetMinutes ?? null,
            state: 'scheduled',
            version: 1,
          }
          currentReminders = [...currentReminders, item]
          return jsonResponse(item, 201)
        }
      }
      if (url.pathname === `/api/v1/calendar/personal-reminders/${REM_1}` && init?.method === 'DELETE') {
        cancelCalls.push(url.searchParams.get('expectedVersion') || '')
        currentReminders = currentReminders.filter((r) => r.id !== REM_1)
        return new Response(null, { status: 204 })
      }
      return null
    })

    const { wrapper } = await mountEditor({
      mode: 'create',
      defaultTab: 'reminder',
      initialDraft: {
        calendar_id: CAL_1,
        startDate: '2026-12-17',
        startTime: '10:00',
        timezone: 'Europe/Astrakhan',
      },
    }, fetchMock)

    await flushUi()

    // Revoked reminder title is hidden
    expect(wrapper.find(`[data-reminder-id="${REM_1}"] [data-source-revoked]`).exists()).toBe(true)
    expect(wrapper.text()).not.toContain('СЕКРЕТНАЯ ЗАДАЧА')

    // Invalid source UUID rejected
    await wrapper.find('[data-rem-source-type]').setValue('task')
    await wrapper.find('[data-rem-source-id]').setValue('bad-uuid')
    await wrapper.find('form').trigger('submit.prevent')
    await flushUi()
    expect(wrapper.find('[data-reminder-error]').text()).toContain('UUID')

    // Valid relative task reminder created
    await wrapper.find('[data-rem-source-id]').setValue(TASK_1)
    await wrapper.find('[data-rem-mode-switch]').trigger('click')
    await wrapper.find('[data-rem-offset]').setValue('15')
    await wrapper.find('form').trigger('submit.prevent')
    await flushUi()

    expect(createdPayloads).toHaveLength(1)
    expect(createdPayloads[0]!.source).toEqual({ type: 'task', id: TASK_1, occurrenceKey: null })
    expect(createdPayloads[0]!.offsetMinutes).toBe(15)
    expect(wrapper.find(`[data-reminder-id="${REM_2}"]`).exists()).toBe(true)

    // Cancel revoked reminder passes expectedVersion=2
    await wrapper.find(`[data-cancel-reminder="${REM_1}"]`).trigger('click')
    await flushUi()
    expect(cancelCalls).toEqual(['2'])
    expect(wrapper.find(`[data-reminder-id="${REM_1}"]`).exists()).toBe(false)

    // Refresh returning 403 fails closed and clears list
    denyReminders = true
    await wrapper.find('[data-tab="reminder"]').trigger('click')
    await flushUi()
    expect(wrapper.find('[data-reminders-denied]').exists()).toBe(true)
    expect(wrapper.find(`[data-reminder-id="${REM_2}"]`).exists()).toBe(false)
  })

  it('detects DST ambiguous repeated hour and spring-forward gap', async () => {
    const fetchMock = defaultMockHandlers()
    const { wrapper } = await mountEditor({
      mode: 'create',
      initialExpanded: true,
      initialDraft: {
        calendar_id: CAL_1,
        startDate: '2026-10-25',
        startTime: '02:30',
        timezone: 'Europe/Berlin',
      },
    }, fetchMock)

    // Europe/Berlin 2026-10-25 02:30 occurs twice (UTC+02:00 and UTC+01:00)
    expect(wrapper.find('[data-dst-ambiguous]').exists()).toBe(true)
    expect(wrapper.find('[data-dst-offset-select]').exists()).toBe(true)

    // Europe/Berlin 2026-03-29 02:30 is a spring-forward gap
    await wrapper.find('[data-field="start_date"]').setValue('2026-03-29')
    await flushUi()
    expect(wrapper.find('[data-dst-gap-warning]').exists()).toBe(true)
  })

  it('prevents double-click on RSVP and removes local reminders bound to a cancelled event', async () => {
    let rsvpCalls = 0
    let resolveRsvp: ((res: Response) => void) | null = null
    let deleteCalls = 0
    let eventDeleted = false

    const fetchMock = defaultMockHandlers((url, init) => {
      if (url.pathname === `/api/v1/calendar/events/${EVENT_1}` && (!init?.method || init.method === 'GET')) {
        return jsonResponse({
          id: EVENT_1,
          calendar_id: CAL_1,
          title: 'Встреча с напоминанием',
          dtstart_local: '2026-12-17T10:00:00',
          timezone: 'Europe/Astrakhan',
          duration_seconds: 3600,
          version: 3,
          status: 'confirmed',
          my_partstat: 'tentative',
        })
      }
      if (url.pathname === `/api/v1/calendar/events/${EVENT_1}/rsvp` && init?.method === 'POST') {
        rsvpCalls += 1
        return new Promise<Response>((resolve) => {
          resolveRsvp = resolve
        })
      }
      if (url.pathname === `/api/v1/calendar/events/${EVENT_1}` && init?.method === 'DELETE') {
        deleteCalls += 1
        eventDeleted = true
        return new Response(null, { status: 204 })
      }
      if (url.pathname === '/api/v1/calendar/personal-reminders' && (!init?.method || init.method === 'GET')) {
        return jsonResponse({
          items: eventDeleted ? [] : [
            {
              id: REM_1,
              source: { type: 'event', id: EVENT_1 },
              sourceTitle: 'Встреча с напоминанием',
              sourceAccessible: true,
              tzid: 'Europe/Astrakhan',
              fireAt: '2026-12-17T09:45:00+04:00',
              offsetMinutes: 15,
              state: 'scheduled',
              version: 1,
            },
          ],
          nextCursor: null,
        })
      }
      return null
    })

    const { wrapper } = await mountEditor({
      mode: 'edit',
      eventId: EVENT_1,
      initialDraft: {
        calendar_id: CAL_1,
        title: 'Встреча с напоминанием',
        startDate: '2026-12-17',
        startTime: '10:00',
        timezone: 'Europe/Astrakhan',
      },
    }, fetchMock)

    await flushUi()

    const acceptBtn = wrapper.find('[data-rsvp="accepted"]')
    await acceptBtn.trigger('click')
    await acceptBtn.trigger('click')
    await flushUi()
    expect(rsvpCalls).toBe(1)

    resolveRsvp!(new Response(null, { status: 204 }))
    await flushUi()
    expect(wrapper.find('[data-rsvp-section]').text()).toContain('accepted')

    const deleteBtn = wrapper.find('[data-delete-event]')
    await deleteBtn.trigger('click')
    await deleteBtn.trigger('click')
    await flushUi()
    expect(deleteCalls).toBe(1)

    await wrapper.find('[data-tab="reminder"]').trigger('click')
    await flushUi()
    expect(wrapper.find(`[data-reminder-id="${REM_1}"]`).exists()).toBe(false)
  })

  it('fails closed when saving an event returns 403', async () => {
    const fetchMock = defaultMockHandlers((url, init) => {
      if (url.pathname === '/api/v1/calendar/events' && init?.method === 'POST') {
        return jsonResponse({ detail: 'Forbidden' }, 403)
      }
      return null
    })

    const { wrapper } = await mountEditor({
      mode: 'create',
      initialDraft: {
        calendar_id: CAL_1,
        title: 'Запрещённая встреча',
        startDate: '2026-12-17',
        startTime: '10:00',
        timezone: 'Europe/Astrakhan',
      },
    }, fetchMock)

    await wrapper.find('form').trigger('submit.prevent')
    await flushUi()

    expect(wrapper.find('[data-access-denied]').exists()).toBe(true)
    expect(wrapper.find('form').exists()).toBe(false)
    expect(wrapper.find('[data-retry-event]').exists()).toBe(false)
  })
})
