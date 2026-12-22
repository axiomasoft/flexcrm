import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { THEME_INJECTION_KEY } from '@themeply/vue'
import { createPinia, setActivePinia } from 'pinia'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { defineComponent, h, nextTick, ref, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('~/components/ui/controls', async () => {
  const actual = await vi.importActual<typeof import('~/components/ui/controls')>('~/components/ui/controls')
  const { defineComponent, h, watch } = await import('vue')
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
          emit('update:value', val || null)
        },
      }, (props.options as Array<{ label: string; value: string }>).map((opt) =>
        h('option', { value: opt.value }, opt.label),
      ))
    },
  })
  return { ...actual, FxDrawer: FakeDrawer, FxDrawerContent: FakeDrawerContent, FxSelect: FakeSelect }
})

import CalendarScreen from '~/features/calendar/CalendarScreen.vue'
import {
  isSourceRefOpenableInPanel,
  parseScheduleSourceRef,
} from '~/features/calendar/sourceAdapter'
import { setApiRuntime } from '~/core/api/clientSingleton'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { useSessionStore } from '~/stores/session.store'

const COMPANY_A = '01950000-0000-7000-8000-00000000000a'
const COMPANY_B = '01950000-0000-7000-8000-00000000000b'
const ROLE_A = '01950000-0000-7000-8000-00000000001a'
const ROLE_B = '01950000-0000-7000-8000-00000000001b'
const CAL_1 = '01950000-0000-7000-8000-000000000101'
const EVENT_1 = '01950000-0000-7000-8000-000000000201'
const EVENT_2 = '01950000-0000-7000-8000-000000000202'
const EVENT_BUSY = '01950000-0000-7000-8000-000000000203'
const EVENT_DEAL = '01950000-0000-7000-8000-000000000204'
const EVENT_ALL_DAY = '01950000-0000-7000-8000-000000000205'
const TASK_1 = '01950000-0000-7000-8000-000000000301'
const PROJECT_1 = '01950000-0000-7000-8000-000000000401'
const PROJECT_2 = '01950000-0000-7000-8000-000000000402'
const DEAL_1 = '01950000-0000-7000-8000-000000000501'
const REM_1 = '01950000-0000-7000-8000-000000000601'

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

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

function emptyWindowBody(overrides: {
  calendar?: Record<string, unknown>
  tasks?: Record<string, unknown>
  projects?: Record<string, unknown>
  partial?: boolean
} = {}) {
  return {
    sources: {
      calendar: overrides.calendar ?? { state: 'ready', items: [], nextCursor: null, retryable: false },
      tasks: overrides.tasks ?? { state: 'ready', items: [], nextCursor: null, retryable: false },
      projects: overrides.projects ?? { state: 'ready', items: [], nextCursor: null, retryable: false },
    },
    partial: overrides.partial ?? false,
  }
}

async function mountCalendar(
  initialUrl: string,
  fetchImpl: typeof fetch,
  options?: {
    withWorkspaceProjects?: Array<{ id: string; title: string }>
    companyId?: string
    roleId?: string
  },
) {
  const companyId = options?.companyId ?? COMPANY_A
  const roleId = options?.roleId ?? ROLE_A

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
  session.activeCompanyId = companyId
  session.activeRoleId = roleId
  session.sessionEpoch = 1
  session.ensureAssertion = vi.fn().mockResolvedValue('test-assertion')

  const workspaceMock = options?.withWorkspaceProjects
    ? vi.fn().mockResolvedValue({
        actor: '01950000-0000-7000-8000-000000000999',
        company: companyId,
        all_projects: true,
        chat_write: true,
        disk_write: true,
        task_submit: true,
        permissions: ['projects.project.read'],
        users: [],
        tasks: [],
        departments: [],
        roles: [],
        assignments: [],
        projects: options.withWorkspaceProjects.map((p) => ({
          id: p.id,
          title: p.title,
          owner_user_id: '01950000-0000-7000-8000-000000000999',
          members: [],
          drive_id: null,
        })),
        total: options.withWorkspaceProjects.length,
        size: 20,
      })
    : undefined

  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  })

  setApiRuntime({
    config: {
      ...DEFAULT_RUNTIME_CONFIG,
      apiMode: 'live',
      apiBaseUrl: 'http://flexcrm.test',
      uiVersion: 'test-1',
    },
    api: {
      workspace: workspaceMock,
    } as never,
    queryClient,
  })

  vi.stubGlobal('fetch', vi.fn(fetchImpl))

  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/work/calendar', component: { template: '<div />' } },
      { path: '/', component: { template: '<div />' } },
    ],
  })
  await router.push(initialUrl)
  await router.isReady()

  const Host = defineComponent({
    setup() {
      return () => h(NConfigProvider, null, () =>
        h(NMessageProvider, null, () =>
          h(CalendarScreen),
        ),
      )
    },
  })

  const FakeSheet = defineComponent({
    name: 'FxSheet',
    props: {
      show: Boolean,
      title: String,
      width: Number,
      busy: Boolean,
    },
    emits: ['close', 'after-leave'],
    setup(props, { slots }) {
      return () => props.show
        ? h('div', { class: 'sheet-stub', 'data-sheet-title': props.title }, slots.default?.())
        : null
    },
  })

  const wrapper = mount(Host, {
    global: {
      plugins: [pinia, router, vaporInteropPlugin, [VueQueryPlugin, { queryClient }]],
      provide: provideTheme(),
      stubs: {
        FxSheet: FakeSheet,
      },
    },
  })

  await flushPromises()
  await nextTick()
  await flushPromises()

  return { wrapper, router, session, panels: usePanelStackStore() }
}

const originalInnerWidth = window.innerWidth

describe('UI-31 CalendarScreen', () => {
  beforeEach(() => {
    Object.defineProperty(window, 'innerWidth', { value: 1440, writable: true, configurable: true })
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
    Object.defineProperty(window, 'innerWidth', { value: originalInnerWidth, writable: true, configurable: true })
  })

  it('parseScheduleSourceRef & isSourceRefOpenableInPanel treat deal as non-openable', () => {
    expect(parseScheduleSourceRef(`tasks.task:${TASK_1}`)).toEqual({
      kind: 'task',
      id: TASK_1,
      raw: `tasks.task:${TASK_1}`,
    })
    expect(parseScheduleSourceRef(`projects.project:${PROJECT_1}`)).toEqual({
      kind: 'project',
      id: PROJECT_1,
      raw: `projects.project:${PROJECT_1}`,
    })
    expect(parseScheduleSourceRef(`crm.deal:${DEAL_1}`)).toEqual({
      kind: 'deal',
      id: DEAL_1,
      raw: `crm.deal:${DEAL_1}`,
    })
    expect(parseScheduleSourceRef('invalid:ref')).toBeNull()

    expect(isSourceRefOpenableInPanel(parseScheduleSourceRef(`tasks.task:${TASK_1}`))).toBe(true)
    expect(isSourceRefOpenableInPanel(parseScheduleSourceRef(`projects.project:${PROJECT_1}`))).toBe(true)
    expect(isSourceRefOpenableInPanel(parseScheduleSourceRef(`crm.deal:${DEAL_1}`))).toBe(false)
    expect(isSourceRefOpenableInPanel(parseScheduleSourceRef(`calendar.event:${EVENT_1}`))).toBe(false)
  })

  it('switches across month/week/day/agenda and defaults to agenda on mobile', async () => {
    const fetchFn: typeof fetch = async (input) => {
      const url = new URL(String(input))
      if (url.pathname === '/api/v1/calendar/workspace-window') {
        return jsonResponse(emptyWindowBody())
      }
      if (url.pathname === '/api/v1/calendars') {
        return jsonResponse([])
      }
      if (url.pathname === '/api/v1/calendar/personal-reminders') {
        return jsonResponse({ items: [], nextCursor: null })
      }
      return jsonResponse({}, 404)
    }

    const desktop = await mountCalendar('/work/calendar?date=2026-12-22&tzid=Europe%2FMoscow', fetchFn)
    expect(desktop.wrapper.find('[data-calendar-view="month"]').exists()).toBe(true)

    await desktop.wrapper.find('[data-view-id="week"] input').setValue(true)
    await flushPromises()
    expect(desktop.wrapper.find('[data-calendar-view="week"]').exists()).toBe(true)

    await desktop.wrapper.find('[data-view-id="day"] input').setValue(true)
    await flushPromises()
    expect(desktop.wrapper.find('[data-calendar-view="day"]').exists()).toBe(true)

    await desktop.wrapper.find('[data-view-id="agenda"] input').setValue(true)
    await flushPromises()
    expect(desktop.wrapper.find('[data-calendar-view="agenda"]').exists()).toBe(true)
    expect(desktop.wrapper.text()).toContain('В выбранном диапазоне нет записей')
    desktop.wrapper.unmount()

    Object.defineProperty(window, 'innerWidth', { value: 390, writable: true, configurable: true })
    const mobile = await mountCalendar('/work/calendar?date=2026-12-22&tzid=Europe%2FMoscow', fetchFn)
    expect(mobile.wrapper.find('[data-calendar-view="agenda"]').exists()).toBe(true)
    mobile.wrapper.unmount()
  })

  it('filters by source layers and offers show-all empty state when all layers are hidden', async () => {
    const fetchFn: typeof fetch = async (input) => {
      const url = new URL(String(input))
      if (url.pathname === '/api/v1/calendar/workspace-window') {
        return jsonResponse(emptyWindowBody({
          calendar: {
            state: 'ready',
            items: [{
              id: EVENT_1,
              source: 'calendar',
              kind: 'event',
              title: 'Синк команды',
              start: '2026-12-22T07:00:00Z',
              end: '2026-12-22T08:00:00Z',
              busy: true,
              calendarId: CAL_1,
            }],
          },
          tasks: {
            state: 'ready',
            items: [{
              id: TASK_1,
              source: 'tasks',
              kind: 'task_due',
              ownerKind: 'task',
              ownerId: TASK_1,
              title: 'Сдать отчёт',
              start: '2026-12-22T12:00:00Z',
              isPoint: true,
            }],
          },
          projects: {
            state: 'ready',
            items: [{
              id: PROJECT_1,
              source: 'projects',
              kind: 'project_bounds',
              ownerKind: 'project',
              ownerId: PROJECT_1,
              title: 'Проект Север',
              start: '2026-12-22T00:00:00Z',
              end: '2026-12-23T00:00:00Z',
            }],
          },
        }))
      }
      if (url.pathname === '/api/v1/calendars') return jsonResponse([])
      if (url.pathname === '/api/v1/calendar/personal-reminders') return jsonResponse({ items: [], nextCursor: null })
      return jsonResponse({}, 404)
    }

    const { wrapper } = await mountCalendar('/work/calendar?view=agenda&date=2026-12-22&tzid=UTC', fetchFn)
    expect(wrapper.find(`[data-item-id="${EVENT_1}"]`).exists()).toBe(true)
    expect(wrapper.find(`[data-item-id="${TASK_1}"]`).exists()).toBe(true)
    expect(wrapper.find(`[data-item-id="${PROJECT_1}"]`).exists()).toBe(true)

    const toggleTasks = wrapper.find('[aria-label="Показать слой Сроки задач"]')
    await toggleTasks.trigger('click')
    await nextTick()
    expect(wrapper.find(`[data-item-id="${TASK_1}"]`).exists()).toBe(false)
    expect(wrapper.find(`[data-item-id="${EVENT_1}"]`).exists()).toBe(true)
    expect(wrapper.find(`[data-item-id="${PROJECT_1}"]`).exists()).toBe(true)

    await wrapper.find('[aria-label="Показать слой Встречи и занятость"]').trigger('click')
    await wrapper.find('[aria-label="Показать слой Границы проектов"]').trigger('click')
    await wrapper.find('[aria-label="Показать слой Напоминания"]').trigger('click')
    await nextTick()
    expect(wrapper.text()).toContain('Все слои скрыты')

    await wrapper.find('.fx-empty-state button').trigger('click')
    await nextTick()
    expect(wrapper.find(`[data-item-id="${TASK_1}"]`).exists()).toBe(true)
    wrapper.unmount()
  })

  it('passes valid projectId filter to workspace-window, ignores invalid UUID, and resets empty project filter', async () => {
    const windowUrls: URL[] = []
    const fetchFn: typeof fetch = async (input) => {
      const url = new URL(String(input))
      if (url.pathname === '/api/v1/calendar/workspace-window') {
        windowUrls.push(url)
        return jsonResponse(emptyWindowBody())
      }
      if (url.pathname === '/api/v1/calendars') return jsonResponse([])
      if (url.pathname === '/api/v1/calendar/personal-reminders') return jsonResponse({ items: [], nextCursor: null })
      return jsonResponse({}, 404)
    }

    const { wrapper } = await mountCalendar(
      `/work/calendar?view=agenda&date=2026-12-22&tzid=UTC&project=${PROJECT_1}`,
      fetchFn,
      {
        withWorkspaceProjects: [
          { id: PROJECT_1, title: 'Альфа' },
          { id: PROJECT_2, title: 'Бета' },
        ],
      },
    )

    expect(windowUrls.length).toBeGreaterThanOrEqual(1)
    expect(windowUrls[0]!.searchParams.get('projectId')).toBe(PROJECT_1)
    expect(wrapper.text()).toContain('В выбранном проекте нет записей')

    await wrapper.find('[data-filter-project]').setValue(PROJECT_2)
    await flushPromises()
    expect(windowUrls.at(-1)!.searchParams.get('projectId')).toBe(PROJECT_2)

    await wrapper.find('.fx-empty-state button').trigger('click')
    await flushPromises()
    expect(windowUrls.at(-1)!.searchParams.get('projectId')).toBeNull()
    wrapper.unmount()

    windowUrls.length = 0
    const bad = await mountCalendar('/work/calendar?view=agenda&date=2026-12-22&tzid=UTC&project=not-a-uuid', fetchFn)
    expect(windowUrls[0]!.searchParams.get('projectId')).toBeNull()
    bad.wrapper.unmount()
  })

  it('places and formats midnight-boundary events in the selected tzid', async () => {
    const windowUrls: URL[] = []
    const fetchFn: typeof fetch = async (input) => {
      const url = new URL(String(input))
      if (url.pathname === '/api/v1/calendar/workspace-window') {
        windowUrls.push(url)
        return jsonResponse(emptyWindowBody({
          calendar: {
            state: 'ready',
            items: [
              {
                id: EVENT_1,
                source: 'calendar',
                kind: 'event',
                title: 'Ночной релиз',
                start: '2026-12-22T22:30:00Z',
                end: '2026-12-22T23:30:00Z',
                tzid: 'UTC',
                eventTimezone: 'UTC',
                busy: true,
                calendarId: CAL_1,
              },
              {
                id: EVENT_2,
                source: 'calendar',
                kind: 'event',
                title: 'Граница месяца',
                start: '2026-11-30T20:00:00Z',
                end: '2026-11-30T21:00:00Z',
                tzid: 'Europe/Moscow',
                eventTimezone: 'Europe/Moscow',
                busy: true,
                calendarId: CAL_1,
              },
            ],
          },
        }))
      }
      if (url.pathname === '/api/v1/calendars') return jsonResponse([])
      if (url.pathname === '/api/v1/calendar/personal-reminders') return jsonResponse({ items: [], nextCursor: null })
      return jsonResponse({}, 404)
    }

    const { wrapper } = await mountCalendar('/work/calendar?view=month&date=2026-12-22&tzid=Europe%2FMoscow', fetchFn)

    // 22:30Z in Europe/Moscow (+03:00) is 2026-12-23 01:30–02:30
    expect(wrapper.find(`[data-date="2026-12-22"] [data-item-id="${EVENT_1}"]`).exists()).toBe(false)
    const moscowItem = wrapper.find(`[data-date="2026-12-23"] [data-item-id="${EVENT_1}"]`)
    expect(moscowItem.exists()).toBe(true)
    expect(moscowItem.text()).toContain('01:30–02:30')

    // 2026-11-30T21:00:00Z == 2026-12-01T00:00:00+03:00 (half-open end stays on Nov 30)
    expect(wrapper.find(`[data-date="2026-11-30"] [data-item-id="${EVENT_2}"]`).exists()).toBe(true)
    expect(wrapper.find(`[data-date="2026-12-01"] [data-item-id="${EVENT_2}"]`).exists()).toBe(false)

    // Switch tzid to UTC -> event moves back to 2026-12-22 with time 22:30–23:30
    await wrapper.find('[data-filter-tzid]').setValue('UTC')
    await flushPromises()
    expect(windowUrls.at(-1)!.searchParams.get('tzid')).toBe('UTC')
    const utcItem = wrapper.find(`[data-date="2026-12-22"] [data-item-id="${EVENT_1}"]`)
    expect(utcItem.exists()).toBe(true)
    expect(utcItem.text()).toContain('22:30–23:30')
    expect(wrapper.find(`[data-date="2026-12-23"] [data-item-id="${EVENT_1}"]`).exists()).toBe(false)
    wrapper.unmount()
  })

  it('marks overlapping busy calendar items without leaking private busy-only titles', async () => {
    const fetchFn: typeof fetch = async (input) => {
      const url = new URL(String(input))
      if (url.pathname === '/api/v1/calendar/workspace-window') {
        return jsonResponse(emptyWindowBody({
          calendar: {
            state: 'ready',
            items: [
              {
                id: EVENT_1,
                source: 'calendar',
                kind: 'event',
                title: 'Встреча с клиентом',
                start: '2026-12-22T10:00:00Z',
                end: '2026-12-22T11:30:00Z',
                busy: true,
                calendarId: CAL_1,
              },
              {
                id: EVENT_BUSY,
                source: 'calendar',
                kind: 'busy',
                title: 'СЕКРЕТНЫЙ ТИТУЛ',
                start: '2026-12-22T11:00:00Z',
                end: '2026-12-22T12:00:00Z',
                visibility: 'private',
                busy: true,
                busyOnly: true,
                calendarId: CAL_1,
              },
              {
                id: EVENT_ALL_DAY,
                source: 'calendar',
                kind: 'event',
                title: 'Конференция',
                start: '2026-12-22T00:00:00Z',
                end: '2026-12-23T00:00:00Z',
                allDay: true,
                busy: true,
                calendarId: CAL_1,
              },
            ],
          },
        }))
      }
      if (url.pathname === '/api/v1/calendars') return jsonResponse([])
      if (url.pathname === '/api/v1/calendar/personal-reminders') {
        return jsonResponse({
          items: [{
            id: REM_1,
            fireAt: '2026-12-22T14:00:00Z',
            tzid: 'UTC',
            version: 1,
          }],
          nextCursor: null,
        })
      }
      return jsonResponse({}, 404)
    }

    const { wrapper } = await mountCalendar('/work/calendar?view=day&date=2026-12-22&tzid=UTC', fetchFn)
    expect(wrapper.find(`[data-item-id="${EVENT_1}"]`).attributes('data-item-overlap')).toBe('true')
    const busyEl = wrapper.find(`[data-item-id="${EVENT_BUSY}"]`)
    expect(busyEl.attributes('data-item-overlap')).toBe('true')
    expect(busyEl.attributes('data-item-busy-only')).toBe('true')
    expect(wrapper.text()).not.toContain('СЕКРЕТНЫЙ ТИТУЛ')
    expect(busyEl.text()).toContain('Занято')

    // All-day event & reminders & dense day list button appear in day view
    expect(wrapper.text()).toContain('Весь день')
    expect(wrapper.text()).toContain('Конференция')
    expect(wrapper.find(`[data-reminder-item-id="${REM_1}"]`).exists()).toBe(true)
    expect(wrapper.find('[data-open-day-list]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('opens task/project panels directly and handles unregistered deal source safely', async () => {
    const fetchFn: typeof fetch = async (input) => {
      const url = new URL(String(input))
      if (url.pathname === '/api/v1/calendar/workspace-window') {
        return jsonResponse(emptyWindowBody({
          tasks: {
            state: 'ready',
            items: [{
              id: TASK_1,
              source: 'tasks',
              kind: 'task_due',
              ownerKind: 'task',
              ownerId: TASK_1,
              title: 'Задача к проверке',
              start: '2026-12-22T10:00:00Z',
              isPoint: true,
            }],
          },
          projects: {
            state: 'ready',
            items: [{
              id: PROJECT_1,
              source: 'projects',
              kind: 'project_bounds',
              ownerKind: 'project',
              ownerId: PROJECT_1,
              title: 'Проект Альфа',
              start: '2026-12-22T00:00:00Z',
              end: '2026-12-23T00:00:00Z',
            }],
          },
          calendar: {
            state: 'ready',
            items: [{
              id: EVENT_DEAL,
              source: 'calendar',
              kind: 'event',
              title: 'Звонок по сделке',
              start: '2026-12-22T09:00:00Z',
              end: '2026-12-22T09:30:00Z',
              subjectRef: `crm.deal:${DEAL_1}`,
              calendarId: CAL_1,
              busy: true,
            }],
          },
        }))
      }
      if (url.pathname === '/api/v1/calendars') {
        return jsonResponse([{ id: CAL_1, name: 'Основной', kind: 'personal', is_default: true }])
      }
      if (url.pathname === `/api/v1/calendar/events/${EVENT_DEAL}`) {
        return jsonResponse({
          id: EVENT_DEAL,
          calendar_id: CAL_1,
          title: 'Звонок по сделке',
          dtstart_local: '2026-12-22T09:00:00',
          timezone: 'UTC',
          duration_seconds: 1800,
          subject_ref: `crm.deal:${DEAL_1}`,
          version: 1,
        })
      }
      if (url.pathname === '/api/v1/calendar/personal-reminders') return jsonResponse({ items: [], nextCursor: null })
      return jsonResponse({}, 404)
    }

    const { wrapper, panels } = await mountCalendar('/work/calendar?view=agenda&date=2026-12-22&tzid=UTC', fetchFn)
    const openSpy = vi.spyOn(panels, 'open').mockResolvedValue(undefined as never)

    await wrapper.find(`[data-item-id="${TASK_1}"]`).trigger('click')
    expect(openSpy).toHaveBeenCalledWith({ kind: 'task', id: TASK_1 }, expect.any(HTMLElement))

    await wrapper.find(`[data-item-id="${PROJECT_1}"]`).trigger('click')
    expect(openSpy).toHaveBeenCalledWith({ kind: 'project', id: PROJECT_1 }, expect.any(HTMLElement))

    openSpy.mockClear()
    await wrapper.find(`[data-item-id="${EVENT_DEAL}"]`).trigger('click')
    await flushPromises()
    await nextTick()
    await flushPromises()
    expect(openSpy).not.toHaveBeenCalled()
    expect(wrapper.find('[data-source-unavailable="deal"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Карточка сделки пока не подключена в боковой панели')
    wrapper.unmount()
  })

  it('retries only the failed layer with its cursor and keeps other layers visible', async () => {
    const windowUrls: URL[] = []
    let failTasks = true
    const fetchFn: typeof fetch = async (input) => {
      const url = new URL(String(input))
      if (url.pathname === '/api/v1/calendar/workspace-window') {
        windowUrls.push(url)
        const requestedSources = url.searchParams.getAll('sources[]')
        if (requestedSources.length === 1 && requestedSources[0] === 'tasks') {
          return jsonResponse({
            sources: {
              tasks: {
                state: 'ready',
                items: [{
                  id: TASK_1,
                  source: 'tasks',
                  kind: 'task_due',
                  ownerKind: 'task',
                  ownerId: TASK_1,
                  title: 'Загруженная задача',
                  start: '2026-12-22T12:00:00Z',
                  isPoint: true,
                }],
                nextCursor: null,
              },
            },
          })
        }
        return jsonResponse(emptyWindowBody({
          calendar: {
            state: 'ready',
            items: [{
              id: EVENT_1,
              source: 'calendar',
              kind: 'event',
              title: 'Видимая встреча',
              start: '2026-12-22T10:00:00Z',
              end: '2026-12-22T11:00:00Z',
              busy: true,
              calendarId: CAL_1,
            }],
          },
          tasks: failTasks
            ? { state: 'timeout', items: [], nextCursor: 'cursor-tasks-1', retryable: true }
            : { state: 'ready', items: [], nextCursor: null },
          partial: failTasks,
        }))
      }
      if (url.pathname === '/api/v1/calendars') return jsonResponse([])
      if (url.pathname === '/api/v1/calendar/personal-reminders') return jsonResponse({ items: [], nextCursor: null })
      return jsonResponse({}, 404)
    }

    const { wrapper } = await mountCalendar('/work/calendar?view=agenda&date=2026-12-22&tzid=UTC', fetchFn)
    expect(wrapper.find('[data-layer-error="tasks"]').exists()).toBe(true)
    expect(wrapper.find(`[data-item-id="${EVENT_1}"]`).exists()).toBe(true)

    failTasks = false
    await wrapper.find('[data-retry-source="tasks"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-layer-error="tasks"]').exists()).toBe(false)
    expect(wrapper.find(`[data-item-id="${TASK_1}"]`).exists()).toBe(true)
    const retryUrl = windowUrls.find((u) => u.searchParams.getAll('sources[]').join(',') === 'tasks')
    expect(retryUrl?.searchParams.get('cursors[tasks]')).toBe('cursor-tasks-1')
    wrapper.unmount()
  })

  it('shows transient global error with local retry without misleading empty state', async () => {
    let shouldFail = true
    const fetchFn: typeof fetch = async (input) => {
      const url = new URL(String(input))
      if (url.pathname === '/api/v1/calendar/workspace-window') {
        if (shouldFail) return jsonResponse({ title: 'Временная ошибка сервера' }, 503)
        return jsonResponse(emptyWindowBody({
          calendar: {
            state: 'ready',
            items: [{
              id: EVENT_1,
              source: 'calendar',
              kind: 'event',
              title: 'После повтора',
              start: '2026-12-22T10:00:00Z',
              end: '2026-12-22T11:00:00Z',
              busy: true,
            }],
          },
        }))
      }
      if (url.pathname === '/api/v1/calendars') return jsonResponse([])
      if (url.pathname === '/api/v1/calendar/personal-reminders') return jsonResponse({ items: [], nextCursor: null })
      return jsonResponse({}, 404)
    }

    const { wrapper } = await mountCalendar('/work/calendar?view=month&date=2026-12-22&tzid=UTC', fetchFn)
    expect(wrapper.find('[data-calendar-error]').exists()).toBe(true)
    expect(wrapper.text()).not.toContain('В выбранном диапазоне нет записей')

    shouldFail = false
    await wrapper.find('[data-retry-window]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-calendar-error]').exists()).toBe(false)
    expect(wrapper.find(`[data-item-id="${EVENT_1}"]`).exists()).toBe(true)
    wrapper.unmount()
  })

  it('finishes loading on the very first 403 and disables creation', async () => {
    const { wrapper } = await mountCalendar('/work/calendar', async (input) => {
      if (String(input).includes('workspace-window')) return jsonResponse({}, 403)
      return jsonResponse([])
    })
    expect(wrapper.find('[aria-busy="true"]').exists()).toBe(false)
    expect(wrapper.get('[data-calendar-forbidden]').exists()).toBe(true)
    expect(wrapper.get('[data-create-event]').attributes('disabled')).toBeDefined()
    wrapper.unmount()
  })

  it('opens the event from a feed link even outside the loaded window', async () => {
    const reads: string[] = []
    const { wrapper } = await mountCalendar(`/work/calendar?mode=view&eventId=${EVENT_1}`, async (input) => {
      const path = new URL(String(input)).pathname
      if (path.includes('/events/')) {
        reads.push(path)
        return jsonResponse({ id: EVENT_1, title: 'Из ленты', calendar_id: CAL_1, version: 2 })
      }
      if (path.endsWith('workspace-window')) return jsonResponse(emptyWindowBody())
      return jsonResponse([])
    })
    expect(reads).toEqual(['/api/v1/calendar/events/' + EVENT_1])
    expect(wrapper.find('[data-editor-mode="full"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('renders the continuation only at hour zero and excludes a midnight end', async () => {
    const { wrapper } = await mountCalendar('/work/calendar?view=day&date=2026-12-18&tzid=UTC', async (input) => {
      if (!String(input).includes('workspace-window')) return jsonResponse([])
      return jsonResponse(emptyWindowBody({ calendar: {
        state: 'ready',
        items: [EVENT_1, EVENT_2].map((id) => ({
          id, source: 'calendar', kind: 'event', busy: true, title: 'Встреча', calendarId: CAL_1,
          start: '2026-12-17T23:30:00Z', end: id === EVENT_1 ? '2026-12-18T00:30:00Z' : '2026-12-18T00:00:00Z',
        })),
      } }))
    })
    expect(wrapper.findAll(`[data-item-id="${EVENT_1}"]`)).toHaveLength(1)
    expect(wrapper.get('.fx-cal-hour').find(`[data-item-id="${EVENT_1}"]`).exists()).toBe(true)
    expect(wrapper.find(`[data-item-id="${EVENT_2}"]`).exists()).toBe(false)
    wrapper.unmount()
  })

  it.each([
    ['project', PROJECT_2, false],
    ['tzid', 'Europe/Moscow', true],
    ['date', '2027-01-01', false],
  ] as const)('rejects late layer responses after changing %s', async (filter, value, retry) => {
    let resolve!: (response: Response) => void
    const late = new Promise<Response>((done) => { resolve = done })
    let signal: AbortSignal | null | undefined
    let windows = 0
    const { wrapper, router } = await mountCalendar(
      `/work/calendar?view=agenda&date=2026-12-22&tzid=UTC&project=${PROJECT_1}`,
      async (input, init) => {
        const url = new URL(String(input))
        if (!url.pathname.endsWith('workspace-window')) return jsonResponse([])
        if (url.searchParams.get('cursors[tasks]')) {
          signal = init?.signal
          return late
        }
        windows++
        return jsonResponse(emptyWindowBody({ tasks: {
          state: retry && windows === 1 ? 'error' : 'ready', items: [], retryable: retry,
          nextCursor: windows === 1 ? 'first' : null,
        } }))
      },
    )
    await wrapper.get(retry ? '[data-retry-source="tasks"]' : '.fx-cal-agenda__more button').trigger('click')
    await flushPromises()
    expect(signal?.aborted).toBe(false)
    await router.replace({ query: { ...router.currentRoute.value.query, [filter]: value } })
    await flushPromises()
    expect(windows).toBeGreaterThan(1)
    expect(signal?.aborted).toBe(true)
    resolve(jsonResponse(emptyWindowBody({ tasks: { state: 'ready', items: [{
      id: TASK_1, source: 'tasks', kind: 'task_due', title: 'Старая задача', start: '2026-12-23T12:00:00Z',
    }] } })))
    await flushPromises()
    expect(wrapper.text()).not.toContain('Старая задача')
    wrapper.unmount()
  })

  it('fails closed on 403 for refresh after prior load, and layer retry', async () => {
    let status = 200
    let retryForbidden = false
    const fetchFn: typeof fetch = async (input) => {
      const url = new URL(String(input))
      if (url.pathname === '/api/v1/calendar/workspace-window') {
        const requested = url.searchParams.getAll('sources[]')
        if (retryForbidden && requested.length === 1 && requested[0] === 'tasks') {
          return jsonResponse({ title: 'Forbidden' }, 403)
        }
        if (status === 403) return jsonResponse({ title: 'Forbidden' }, 403)
        return jsonResponse(emptyWindowBody({
          calendar: {
            state: 'ready',
            items: [{
              id: EVENT_1,
              source: 'calendar',
              kind: 'event',
              title: 'Секретная встреча',
              start: '2026-12-22T10:00:00Z',
              end: '2026-12-22T11:00:00Z',
              busy: true,
              calendarId: CAL_1,
            }],
          },
          tasks: {
            state: 'error',
            items: [{
              id: TASK_1,
              source: 'tasks',
              kind: 'task_due',
              ownerKind: 'task',
              ownerId: TASK_1,
              title: 'Старая задача',
              start: '2026-12-22T12:00:00Z',
              isPoint: true,
            }],
            retryable: true,
          },
        }))
      }
      if (url.pathname === '/api/v1/calendars') {
        return jsonResponse([{ id: CAL_1, name: 'Личный', kind: 'personal', is_default: true }])
      }
      if (url.pathname === '/api/v1/calendar/personal-reminders') {
        return jsonResponse({
          items: [{ id: REM_1, fireAt: '2026-12-22T14:00:00Z', tzid: 'UTC', version: 1 }],
          nextCursor: null,
        })
      }
      return jsonResponse({}, 404)
    }

    const { wrapper } = await mountCalendar('/work/calendar?view=agenda&date=2026-12-22&tzid=UTC', fetchFn)
    expect(wrapper.find(`[data-item-id="${EVENT_1}"]`).exists()).toBe(true)
    expect(wrapper.find(`[data-item-id="${TASK_1}"]`).exists()).toBe(true)

    // Layer retry returning 403 clears stale task item and removes retryable error banner
    retryForbidden = true
    await wrapper.find('[data-retry-source="tasks"]').trigger('click')
    await flushPromises()
    expect(wrapper.find(`[data-item-id="${TASK_1}"]`).exists()).toBe(false)
    expect(wrapper.find('[data-layer-error="tasks"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Старая задача')

    // Global 403 on refresh wipes previously loaded events, reminders, calendars, and disables create
    status = 403
    const refreshBtn = wrapper.findAll('button').find((b) => b.text().trim() === 'Обновить')!
    await refreshBtn.trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-calendar-forbidden]').exists()).toBe(true)
    expect(wrapper.find(`[data-item-id="${EVENT_1}"]`).exists()).toBe(false)
    expect(wrapper.find(`[data-reminder-item-id="${REM_1}"]`).exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Секретная встреча')
    expect(wrapper.find('[data-create-event]').attributes('disabled')).toBeDefined()
    wrapper.unmount()
  })

  it('isolates data and resets project filter across queryScope switches', async () => {
    const seenHeaders: Array<{ company: string | null; role: string | null; project: string | null }> = []
    let resolveCompanyA: ((resp: Response) => void) | null = null

    const fetchFn: typeof fetch = async (input, init) => {
      const url = new URL(String(input))
      const headers = new Headers(init?.headers)
      const company = headers.get('FlexCrm-Company-Id')
      const role = headers.get('FlexCrm-Active-Role')

      if (url.pathname === '/api/v1/calendar/workspace-window') {
        seenHeaders.push({ company, role, project: url.searchParams.get('projectId') })
        if (company === COMPANY_A && seenHeaders.length > 1) {
          return new Promise<Response>((resolve) => {
            resolveCompanyA = resolve
          })
        }
        if (company === COMPANY_A) {
          return jsonResponse(emptyWindowBody({
            calendar: {
              state: 'ready',
              items: [{
                id: EVENT_1,
                source: 'calendar',
                kind: 'event',
                title: 'Встреча Компании А',
                start: '2026-12-22T10:00:00Z',
                end: '2026-12-22T11:00:00Z',
                busy: true,
              }],
            },
          }))
        }
        return jsonResponse(emptyWindowBody({
          calendar: {
            state: 'ready',
            items: [{
              id: EVENT_2,
              source: 'calendar',
              kind: 'event',
              title: 'Встреча Компании Б',
              start: '2026-12-22T12:00:00Z',
              end: '2026-12-22T13:00:00Z',
              busy: true,
            }],
          },
        }))
      }
      if (url.pathname === '/api/v1/calendars') return jsonResponse([])
      if (url.pathname === '/api/v1/calendar/personal-reminders') return jsonResponse({ items: [], nextCursor: null })
      return jsonResponse({}, 404)
    }

    const { wrapper, session } = await mountCalendar(
      `/work/calendar?view=agenda&date=2026-12-22&tzid=UTC&project=${PROJECT_1}`,
      fetchFn,
    )
    expect(wrapper.text()).toContain('Встреча Компании А')
    expect(seenHeaders[0]!.project).toBe(PROJECT_1)

    // Switch to Company B -> Company A data & project filter must be cleared immediately
    session.activeCompanyId = COMPANY_B
    session.activeRoleId = ROLE_B
    session.sessionEpoch += 1
    await flushPromises()
    await nextTick()
    await flushPromises()

    expect(wrapper.text()).not.toContain('Встреча Компании А')
    expect(wrapper.text()).toContain('Встреча Компании Б')
    const companyBReq = seenHeaders.find((r) => r.company === COMPANY_B)
    expect(companyBReq?.role).toBe(ROLE_B)
    expect(companyBReq?.project).toBeNull()

    // Even if a stale promise resolved late, Company B remains isolated
    resolveCompanyA?.(jsonResponse(emptyWindowBody({
      calendar: {
        state: 'ready',
        items: [{
          id: EVENT_1,
          source: 'calendar',
          kind: 'event',
          title: 'УТЁКШЕЕ СОБЫТИЕ А',
          start: '2026-12-22T10:00:00Z',
          end: '2026-12-22T11:00:00Z',
          busy: true,
        }],
      },
    })))
    await flushPromises()
    expect(wrapper.text()).not.toContain('УТЁКШЕЕ СОБЫТИЕ А')
    expect(wrapper.text()).toContain('Встреча Компании Б')
    wrapper.unmount()
  })
})
