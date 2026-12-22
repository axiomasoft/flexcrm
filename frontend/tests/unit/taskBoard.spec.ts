import { compileStyle, parse } from '@vue/compiler-sfc'
import type { Window as HappyWindow } from 'happy-dom'
import boardSource from '~/features/tasks/TaskBoard.vue?raw'
import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import * as v from 'valibot'
import { ApiError } from '~/core/contracts/problem.contracts'
import { WorkspaceSchema } from '~/core/contracts/workspace'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { useSessionStore } from '~/stores/session.store'
import TaskBoard from '~/features/tasks/TaskBoard.vue'

const mockWorkspace = vi.fn()
const mockCall = vi.fn()

vi.mock('~/core/api/clientSingleton', async (importOriginal) => {
  const actual = await importOriginal<typeof import('~/core/api/clientSingleton')>()
  return {
    ...actual,
    getApiClient: () => ({ workspace: mockWorkspace, call: mockCall }),
  }
})

const COMPANY_ID = '01941234-bbbb-7000-8000-000000000010'
const ACTOR_ID = '01941234-aaaa-7000-8000-000000000001'
const ASSIGNEE_ID = '01941234-aaaa-7000-8000-000000000002'
const PROJECT_1 = '01941234-cccc-7000-8000-000000000001'
const PROJECT_2 = '01941234-cccc-7000-8000-000000000002'
const TASK_1 = '01941234-dddd-7000-8000-000000000001'
const TASK_2 = '01941234-dddd-7000-8000-000000000002'

function makeWorkspaceResponse(overrides: Record<string, unknown> = {}) {
  return {
    actor: ACTOR_ID,
    company: COMPANY_ID,
    all_projects: true,
    chat_write: true,
    disk_write: true,
    task_submit: true,
    permissions: ['tasks.task.view', 'tasks.task.create', 'tasks.task.edit'],
    users: [
      { id: ACTOR_ID, name: 'Марина Соколова' },
      { id: ASSIGNEE_ID, name: 'Иван Петров' },
    ],
    projects: [
      {
        id: PROJECT_1,
        title: 'Альфа CRM',
        drive_id: null,
        owner_user_id: ACTOR_ID,
        members: [ACTOR_ID, ASSIGNEE_ID],
      },
      {
        id: PROJECT_2,
        title: 'Бета Диск',
        drive_id: '01941234-eeee-7000-8000-000000000002',
        owner_user_id: ASSIGNEE_ID,
        members: [ACTOR_ID, ASSIGNEE_ID],
      },
    ],
    tasks: [
      {
        id: TASK_1,
        title: 'Проверить контракт задач',
        description: null,
        project_id: PROJECT_1,
        author_id: ACTOR_ID,
        assignee_id: ASSIGNEE_ID,
        status: 'in_progress',
        priority: 3,
        version: 1,
        requires_acceptance: true,
        due_at: '2020-01-01T10:00:00Z',
        created_at: '2020-01-01T08:00:00Z',
        updated_at: null,
      },
      {
        id: TASK_2,
        title: 'Задача без срока и проекта',
        project_id: null,
        author_id: ASSIGNEE_ID,
        assignee_id: ACTOR_ID,
        status: 'open',
        priority: 1,
        version: 1,
        requires_acceptance: false,
        due_at: null,
        created_at: '2026-01-02T08:00:00Z',
        updated_at: null,
      },
    ],
    counts: { open: 2, late: 1, done: 3, all: 5 },
    total: 2,
    size: 50,
    departments: [],
    roles: [],
    assignments: [],
    ...overrides,
  }
}

async function mountBoard(initialPath = '/work/tasks') {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.$patch({
    activeAccountId: '01941234-0000-7000-8000-000000000001',
    activeCompanyId: COMPANY_ID,
    activeRoleId: '01941234-0000-7000-8000-000000000002',
    identity: {
      id: ACTOR_ID,
      email: 'marina@test.local',
      fullName: 'Марина Соколова',
    },
  })
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  })
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/work/tasks', component: defineComponent({ render: () => h('div') }) },
    ],
  })
  await router.push(initialPath)
  await router.isReady()

  const Root = defineComponent({
    setup() {
      return () =>
        h(NConfigProvider, null, {
          default: () =>
            h(NMessageProvider, null, {
              default: () =>
                h('div', { class: 'fx-shell__workspace' }, [
                  h('div', { 'data-workspace-list': '', tabindex: '-1' }, [
                    h(TaskBoard),
                  ]),
                ]),
            }),
        })
    },
  })

  const wrapper = mount(Root, {
    attachTo: document.body,
    global: {
      plugins: [pinia, router, [VueQueryPlugin, { queryClient }], vaporInteropPlugin],
      stubs: { TaskForm: true },
    },
  })
  await flushPromises()
  await nextTick()
  const panels = usePanelStackStore()
  return { wrapper, router, panels, queryClient, session }
}

describe('UI-14 · TaskBoard & nullable WorkspaceSchema', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mockWorkspace.mockResolvedValue(makeWorkspaceResponse())
  })

  afterEach(() => {
    document.body.innerHTML = ''
    vi.useRealTimers()
  })

  it('parses WorkspaceSchema when projects[].drive_id and optional task fields are null', async () => {
    const raw = makeWorkspaceResponse()
    const parsed = v.parse(WorkspaceSchema, raw)
    expect(parsed.projects[0]?.drive_id).toBeNull()
    expect(parsed.tasks[0]?.description).toBeNull()
    expect(parsed.tasks[0]?.updated_at).toBeNull()
    expect(parsed.tasks[1]?.project_id).toBeNull()
    expect(parsed.tasks[1]?.due_at).toBeNull()

    const { wrapper } = await mountBoard()
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('Проверить контракт задач')
    expect(wrapper.text()).toContain('Задача без срока и проекта')
    expect(wrapper.text()).toContain('Без проекта')
    expect(wrapper.text()).toContain('Без срока')
    expect(wrapper.text()).toContain('Просрочено')
    expect(wrapper.text()).toContain('Требуется')
    wrapper.unmount()
  })

  it('hides desktop cells at 390px while keeping the summary and mobile details visible', async () => {
    const { wrapper } = await mountBoard()
    const row = wrapper.get('.task-row')
    const id = row.element.getAttributeNames().find((name) => name.startsWith('data-v-'))!
    const style = document.createElement('style')
    const source = parse(boardSource).descriptor.styles[0]!.content
    const compiled = compileStyle({ source, id, scoped: true, filename: 'TaskBoard.vue' })
    expect(compiled.errors).toEqual([])
    style.textContent = compiled.code
    const { happyDOM } = window as unknown as HappyWindow
    const width = window.innerWidth
    try {
      happyDOM.setViewport({ width: 390 })
      document.head.append(style)
      expect(row.findAll('td.col-desktop')).toHaveLength(4)
      for (const cell of row.findAll('td.col-desktop')) {
        expect(getComputedStyle(cell.element).display).toBe('none')
      }
      for (const selector of ['.col-title', '.col-assignee', '.col-due', '.mobile-meta']) {
        expect(getComputedStyle(row.get(selector).element).display).toBe('block')
      }
      expect(row.get('.mobile-meta').text()).toContain('Альфа CRM')
      style.remove()
      happyDOM.setViewport({ width: 1280 })
      document.head.append(style)
      expect(getComputedStyle(row.get('td.col-desktop').element).display).not.toBe('none')
    } finally {
      happyDOM.setViewport({ width })
      style.remove()
      wrapper.unmount()
    }
  })

  it('opens completed tasks instead of resetting an already empty default filter', async () => {
    const counts = { open: 0, late: 0, done: 2, all: 2 }
    const completed = makeWorkspaceResponse().tasks.map((task) => ({ ...task, status: 'done' }))
    mockWorkspace.mockImplementation(async (_ctx, _action, { status }) => {
      const tasks = status === 'done' ? completed : []
      return makeWorkspaceResponse({ counts, tasks, total: tasks.length })
    })
    const { wrapper, router } = await mountBoard()
    expect(wrapper.text()).not.toContain('Сбросить фильтры')
    await wrapper.findAll('button').find((b) => b.text() === 'Показать завершённые')!.trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query.status).toBe('done')
    expect(wrapper.findAll('.task-row')).toHaveLength(2)
    wrapper.unmount()
  })

  it('renders status tabs with counters and updates query and API params on switch', async () => {
    const { wrapper, router } = await mountBoard()
    expect(wrapper.text()).toContain('Активные')
    expect(wrapper.text()).toContain('Просроченные')
    expect(wrapper.text()).toContain('Завершённые')
    expect(wrapper.text()).toContain('Все')

    const tabEls = wrapper.findAll('.n-tabs-tab')
    expect(tabEls.length).toBeGreaterThanOrEqual(4)
    expect(tabEls[0]?.text()).toContain('2')
    expect(tabEls[1]?.text()).toContain('1')
    expect(tabEls[2]?.text()).toContain('3')
    expect(tabEls[3]?.text()).toContain('5')

    await tabEls[1]!.trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query.status).toBe('late')
    expect(mockWorkspace).toHaveBeenLastCalledWith(
      expect.anything(),
      'view',
      expect.objectContaining({ view: 'tasks', status: 'late' }),
      expect.anything(),
    )
    wrapper.unmount()
  })

  it('shows active project chip from URL, removes it, sorts by due date, and resets filters', async () => {
    const { wrapper, router } = await mountBoard(
      `/work/tasks?project=${PROJECT_1}&role=self&status=late&q=контракт`,
    )
    expect(mockWorkspace).toHaveBeenCalledWith(
      expect.anything(),
      'view',
      expect.objectContaining({
        view: 'tasks',
        project: PROJECT_1,
        role: 'self',
        status: 'late',
        q: 'контракт',
      }),
      expect.anything(),
    )

    const chip = wrapper.find('[data-active-project-filter]')
    expect(chip.exists()).toBe(true)
    expect(chip.text()).toContain('Альфа CRM')

    await chip.find('button').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query.project).toBeUndefined()

    await wrapper.find('[data-sort-due]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query.sort).toBe('due')
    expect(mockWorkspace).toHaveBeenLastCalledWith(
      expect.anything(),
      'view',
      expect.objectContaining({ sort: 'due' }),
      expect.anything(),
    )

    await wrapper.find('[data-reset-filters]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query.role).toBeUndefined()
    expect(router.currentRoute.value.query.status).toBeUndefined()
    expect(router.currentRoute.value.query.q).toBeUndefined()
    expect(router.currentRoute.value.query.sort).toBeUndefined()
    wrapper.unmount()
  })

  it('handles pagination and empty out-of-range page recovery', async () => {
    mockWorkspace.mockResolvedValue(
      makeWorkspaceResponse({ total: 120, size: 50 }),
    )
    const { wrapper, router } = await mountBoard('/work/tasks?page=1')
    expect(wrapper.find('.fx-pager').exists()).toBe(true)
    expect(wrapper.text()).toContain('1 из 3')

    const nextBtn = wrapper.findAll('.fx-pager button').find((b) => b.text().includes('Далее'))
    expect(nextBtn).toBeTruthy()
    await nextBtn!.trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query.page).toBe('2')
    expect(mockWorkspace).toHaveBeenLastCalledWith(
      expect.anything(),
      'view',
      expect.objectContaining({ page: 2 }),
      expect.anything(),
    )

    mockWorkspace.mockResolvedValue(
      makeWorkspaceResponse({ tasks: [], counts: { open: 0, late: 0, done: 0, all: 0 }, total: 0, size: 50 }),
    )
    await router.push('/work/tasks?page=5')
    await flushPromises()
    expect(wrapper.text()).toContain('На этой странице нет задач')
    const backToFirst = wrapper.findAll('button').find((b) => b.text().includes('На первую страницу'))
    await backToFirst!.trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query.page).toBeUndefined()
    wrapper.unmount()
  })

  it('renders empty states for both no tasks and filtered empty results', async () => {
    mockWorkspace.mockResolvedValue(
      makeWorkspaceResponse({ tasks: [], counts: { open: 0, late: 0, done: 0, all: 0 }, total: 0 }),
    )
    const { wrapper, router } = await mountBoard('/work/tasks')
    expect(wrapper.text()).toContain('Задач пока нет')
    expect(wrapper.text()).toContain('Новая задача')

    await router.push('/work/tasks?status=late')
    await flushPromises()
    expect(wrapper.text()).toContain('Нет подходящих задач')
    expect(wrapper.find('[data-variant="search"]').exists()).toBe(true)
    const reset = wrapper.findAll('button').find((b) => b.text().includes('Сбросить фильтры'))
    await reset!.trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query.status).toBeUndefined()
    wrapper.unmount()
  })

  it('shows error with local retry and reloads rows on retry', async () => {
    mockWorkspace.mockRejectedValueOnce(new Error('Сеть недоступна'))
    const { wrapper } = await mountBoard()
    expect(wrapper.find('[role="alert"]').text()).toContain('Сеть недоступна')
    expect(wrapper.text()).not.toContain('Проверить контракт задач')

    mockWorkspace.mockResolvedValueOnce(makeWorkspaceResponse())
    const retryBtn = wrapper.findAll('button').find((b) => b.text().includes('Повторить'))
    expect(retryBtn).toBeTruthy()
    await retryBtn!.trigger('click')
    await flushPromises()
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('Проверить контракт задач')
    wrapper.unmount()
  })

  it('clears old rows and hides create button on 403 restricted access', async () => {
    const { wrapper, router } = await mountBoard('/work/tasks')
    expect(wrapper.text()).toContain('Проверить контракт задач')
    expect(wrapper.text()).toContain('Создать')

    mockWorkspace.mockRejectedValueOnce(
      new ApiError({ status: 403, type: 'about:blank', title: 'Нет прав на раздел' }),
    )
    await router.push('/work/tasks?status=done')
    await flushPromises()

    expect(wrapper.find('[data-variant="forbidden"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Нет доступа к задачам')
    expect(wrapper.text()).not.toContain('Проверить контракт задач')
    expect(wrapper.text()).not.toContain('Создать')
    wrapper.unmount()
  })

  it('preserves filters, scroll position and focus when opening and closing TaskPanel', async () => {
    const { wrapper, router, panels } = await mountBoard(
      `/work/tasks?status=late&role=self&project=${PROJECT_1}&sort=due&q=контракт`,
    )
    const scroller = wrapper.find('.fx-shell__workspace').element as HTMLElement
    scroller.scrollTop = 320
    scroller.scrollLeft = 12

    const trigger = wrapper.find(`[data-panel-trigger="task:${TASK_1}"]`).element as HTMLElement
    trigger.focus()
    await wrapper.find(`[data-panel-trigger="task:${TASK_1}"]`).trigger('click')
    await flushPromises()

    const query = router.currentRoute.value.query
    expect(query.status).toBe('late')
    expect(query.role).toBe('self')
    expect(query.project).toBe(PROJECT_1)
    expect(query.sort).toBe('due')
    expect(query.q).toBe('контракт')
    expect(panels.stack).toEqual([{ kind: 'task', id: TASK_1 }])

    // Simulate panel scroll change before returning
    scroller.scrollTop = 0
    await panels.requestClose()
    await flushPromises()
    panels.restoreFocus({ kind: 'task', id: TASK_1 }, 0)
    await nextTick()

    expect(panels.stack).toEqual([])
    expect(router.currentRoute.value.query.status).toBe('late')
    expect(router.currentRoute.value.query.project).toBe(PROJECT_1)
    expect(scroller.scrollTop).toBe(320)
    expect(scroller.scrollLeft).toBe(12)
    expect(document.activeElement).toBe(trigger)
    wrapper.unmount()
  })
})
