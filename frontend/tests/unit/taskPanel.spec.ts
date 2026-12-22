import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, ref, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '~/core/contracts/problem.contracts'
import { workspaceExtensions, type DriveChoice, type WorkspaceExtensions } from '~/core/contracts/extensions'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { useSessionStore } from '~/stores/session.store'
import { describeTaskError } from '~/features/tasks/taskList'
import { taskFromMessage } from '~/features/tasks'
import TaskForm from '~/features/tasks/TaskForm.vue'
import TaskPanel from '~/features/tasks/TaskPanel.vue'
import TaskResult from '~/features/tasks/TaskResult.vue'

const mockWorkspace = vi.fn()
const mockCall = vi.fn()

vi.mock('~/core/api/clientSingleton', async (importOriginal) => {
  const actual = await importOriginal<typeof import('~/core/api/clientSingleton')>()
  return {
    ...actual,
    getApiClient: () => ({ workspace: mockWorkspace, call: mockCall }),
  }
})

const ACCOUNT_ID = '01941234-0000-7000-8000-000000000001'
const COMPANY_ID = '01941234-bbbb-7000-8000-000000000010'
const ROLE_ID = '01941234-0000-7000-8000-000000000002'
const ACTOR_ID = '01941234-aaaa-7000-8000-000000000001'
const ASSIGNEE_ID = '01941234-aaaa-7000-8000-000000000002'
const PROJECT_1 = '01941234-cccc-7000-8000-000000000001'
const TASK_1 = '01941234-dddd-7000-8000-000000000001'
const TASK_NEW = '01941234-dddd-7000-8000-000000000099'
const CHANNEL_ID = '01941234-eeee-7000-8000-000000000001'
const MESSAGE_ID = '01941234-eeee-7000-8000-000000000002'
const NODE_ID = '01941234-ffff-7000-8000-000000000001'
const REV_1 = '01941234-ffff-7000-8000-000000000011'
const REV_2 = '01941234-ffff-7000-8000-000000000012'
const DRIVE_ID = '01941234-9999-7000-8000-000000000001'

function makeTask(overrides: Record<string, unknown> = {}) {
  return {
    id: TASK_1,
    title: 'Подготовить спецификацию',
    description: 'Собрать требования по контракту задач.\nСогласовать с командой.',
    project_id: PROJECT_1,
    author_id: ACTOR_ID,
    assignee_id: ASSIGNEE_ID,
    status: 'in_progress',
    priority: 3,
    version: 2,
    requires_acceptance: true,
    due_at: '2020-01-01T10:00:00Z',
    created_at: '2020-01-01T08:00:00Z',
    updated_at: '2020-01-01T09:00:00Z',
    ...overrides,
  }
}

function makeWorkspaceResponse(overrides: Record<string, unknown> = {}) {
  return {
    actor: ACTOR_ID,
    company: COMPANY_ID,
    all_projects: true,
    chat_write: true,
    disk_write: true,
    task_submit: true,
    permissions: [
      'tasks.task.view',
      'tasks.task.create',
      'tasks.task.edit',
      'tasks.task.accept',
      'messenger.chats.read',
    ],
    users: [
      { id: ACTOR_ID, name: 'Марина Соколова' },
      { id: ASSIGNEE_ID, name: 'Иван Петров' },
    ],
    projects: [
      {
        id: PROJECT_1,
        title: 'Альфа CRM',
        drive_id: DRIVE_ID,
        owner_user_id: ACTOR_ID,
        members: [ACTOR_ID, ASSIGNEE_ID],
      },
    ],
    tasks: [makeTask()],
    departments: [],
    roles: [],
    assignments: [],
    ...overrides,
  }
}

function makeDetail(overrides: Record<string, unknown> = {}) {
  return {
    id: TASK_1,
    version: 2,
    actions: ['pause', 'submit', 'accept', 'reject', 'timer_start'],
    resultFormats: ['text', 'url', 'files'],
    attemptsSummary: { count: 1 },
    checklistCount: 3,
    coassigneeCount: 1,
    watcherCount: 2,
    dependencyCount: 1,
    activeTimer: null,
    ...overrides,
  }
}

function makeExtensions(overrides: Partial<WorkspaceExtensions> = {}): WorkspaceExtensions {
  const picker = defineComponent({
    name: 'DrivePickerStub',
    props: { purpose: { type: String, required: true } },
    emits: ['select', 'close'],
    setup(props, { emit }) {
      return () =>
        h('div', { 'data-testid': 'drive-picker-stub', 'data-purpose': props.purpose }, [
          h(
            'button',
            {
              type: 'button',
              'data-pick-rev': REV_1,
              onClick: () =>
                emit('select', {
                  nodeId: NODE_ID,
                  revisionId: REV_1,
                  revisionKind: 'file',
                  mode: 'pin',
                } satisfies DriveChoice),
            },
            'Выбрать файл 1',
          ),
          h(
            'button',
            {
              type: 'button',
              'data-pick-rev': REV_2,
              onClick: () =>
                emit('select', {
                  nodeId: NODE_ID,
                  revisionId: REV_2,
                  revisionKind: 'document',
                  mode: 'pin',
                } satisfies DriveChoice),
            },
            'Выбрать файл 2',
          ),
          h('button', { type: 'button', onClick: () => emit('close') }, 'Закрыть выбор'),
        ])
    },
  })
  return {
    locateDrive: vi.fn().mockResolvedValue(DRIVE_ID),
    DrivePicker: picker,
    taskExtensions: [],
    EmbeddedRail: defineComponent({ render: () => h('div') }),
    Conversation: defineComponent({
      name: 'ConversationStub',
      props: { kind: String, id: String },
      setup: (props) => () => h('div', { 'data-testid': 'conversation-stub' }, `${props.kind}:${props.id}`),
    }),
    discussions: { messageActions: [] },
    panels: {},
    ...overrides,
  }
}

function createHarness() {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.$patch({
    activeAccountId: ACCOUNT_ID,
    activeCompanyId: COMPANY_ID,
    activeRoleId: ROLE_ID,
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
      { path: '/messenger', component: defineComponent({ render: () => h('div') }) },
      { path: '/messenger/tasks', component: defineComponent({ render: () => h('div') }) },
      { path: '/drive/files', component: defineComponent({ render: () => h('div') }) },
      { path: '/doc/:id', component: defineComponent({ render: () => h('div') }) },
    ],
  })
  return { pinia, session, queryClient, router }
}

async function mountInApp(
  child: () => ReturnType<typeof h>,
  extensions = makeExtensions(),
) {
  const harness = createHarness()
  await harness.router.push('/work/tasks')
  await harness.router.isReady()

  const Root = defineComponent({
    setup() {
      return () =>
        h(NConfigProvider, null, {
          default: () => h(NMessageProvider, null, { default: child }),
        })
    },
  })

  const wrapper = mount(Root, {
    attachTo: document.body,
    global: {
      plugins: [harness.pinia, harness.router, [VueQueryPlugin, { queryClient: harness.queryClient }], vaporInteropPlugin],
      provide: { [workspaceExtensions as symbol]: extensions },
      stubs: {
        NuxtLink: defineComponent({
          name: 'NuxtLinkStub',
          props: { to: { type: String, required: true } },
          setup(props, { slots }) {
            return () => h('a', { href: props.to }, slots.default?.())
          },
        }),
      },
    },
  })
  await flushPromises()
  await nextTick()
  return { ...harness, wrapper, extensions }
}

describe('UI-15 · describeTaskError', () => {
  it('classifies 401, 403, 404, 409, command_in_progress, 422 and network errors accurately', () => {
    expect(describeTaskError({ status: 401 })).toMatchObject({ retryable: false, refreshRecommended: true })
    expect(describeTaskError({ status: 403 })).toMatchObject({ retryable: false, refreshRecommended: true })
    expect(describeTaskError({ status: 404 })).toMatchObject({ retryable: false, refreshRecommended: true })
    expect(describeTaskError({ status: 409 })).toMatchObject({ retryable: false, refreshRecommended: true })
    expect(describeTaskError({ status: 409, errorCode: 'command_in_progress' })).toMatchObject({
      retryable: true,
      refreshRecommended: false,
    })
    expect(describeTaskError({ status: 422, detail: 'Неверная дата' })).toMatchObject({
      retryable: false,
      refreshRecommended: false,
      message: 'Неверная дата',
    })
    expect(describeTaskError(new TypeError('Failed to fetch'))).toMatchObject({
      retryable: true,
      refreshRecommended: false,
    })
    expect(describeTaskError({ status: 503 })).toMatchObject({ retryable: true })
  })
})

function createMemoryStorage(): Storage {
  const data = new Map<string, string>()
  return {
    get length() {
      return data.size
    },
    clear() {
      data.clear()
    },
    getItem(key: string) {
      return data.has(key) ? data.get(key)! : null
    },
    key(index: number) {
      return [...data.keys()][index] ?? null
    },
    removeItem(key: string) {
      data.delete(key)
    },
    setItem(key: string, value: string) {
      data.set(key, String(value))
    },
  }
}

let testLocalStorage: Storage
let testSessionStorage: Storage

describe('UI-15 · TaskForm', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    testLocalStorage = createMemoryStorage()
    testSessionStorage = createMemoryStorage()
    vi.stubGlobal('localStorage', testLocalStorage)
    vi.stubGlobal('sessionStorage', testSessionStorage)
    Object.defineProperty(window, 'localStorage', { value: testLocalStorage, configurable: true })
    Object.defineProperty(window, 'sessionStorage', { value: testSessionStorage, configurable: true })
    mockWorkspace.mockImplementation(async (_ctx, action: string) => {
      if (action === 'view') return makeWorkspaceResponse()
      if (action === 'task') return { id: TASK_NEW }
      throw new Error(`Unexpected workspace action: ${action}`)
    })
    mockCall.mockReset()
  })

  afterEach(() => {
    document.body.innerHTML = ''
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
  })

  it('keeps extra fields collapsed initially with honest attachments note and validates blank title', async () => {
    const onCreated = vi.fn()
    const { wrapper } = await mountInApp(() => h(TaskForm, { projectId: PROJECT_1, onCreated }))

    const more = wrapper.find('details.task-form__more')
    expect(more.exists()).toBe(true)
    expect((more.element as HTMLDetailsElement).open).toBe(false)
    expect(more.find('[data-task-attachments-note]').text()).toContain('не передаются')

    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(wrapper.text()).toContain('Укажите название задачи.')
    expect(mockWorkspace.mock.calls.filter((c) => c[1] === 'task')).toHaveLength(0)
    expect(onCreated).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('preserves draft across remount and auto-expands extra section when description is restored', async () => {
    const first = await mountInApp(() => h(TaskForm, { projectId: PROJECT_1 }))
    const titleInput = first.wrapper.find('input[aria-label="Название"]')
    await titleInput.setValue('Черновик задачи')
    await first.wrapper.find('textarea[aria-label="Описание"]').setValue('Подробности в черновике')
    await flushPromises()
    first.wrapper.unmount()

    const second = await mountInApp(() => h(TaskForm, { projectId: PROJECT_1 }))
    expect((second.wrapper.find('input[aria-label="Название"]').element as HTMLInputElement).value).toBe('Черновик задачи')
    expect((second.wrapper.find('textarea[aria-label="Описание"]').element as HTMLTextAreaElement).value).toBe('Подробности в черновике')
    expect((second.wrapper.find('details.task-form__more').element as HTMLDetailsElement).open).toBe(true)
    second.wrapper.unmount()
  })

  it('prevents double-submit while creation request is in flight', async () => {
    let resolveCreate!: (value: { id: string }) => void
    mockWorkspace.mockImplementation(async (_ctx, action: string) => {
      if (action === 'view') return makeWorkspaceResponse()
      if (action === 'task') {
        return await new Promise((resolve) => { resolveCreate = resolve })
      }
      return makeWorkspaceResponse()
    })

    const onCreated = vi.fn()
    const { wrapper } = await mountInApp(() => h(TaskForm, { projectId: '', onCreated }))
    await wrapper.find('input[aria-label="Название"]').setValue('Двойной клик')
    await wrapper.find('form').trigger('submit')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    const taskCalls = mockWorkspace.mock.calls.filter((c) => c[1] === 'task')
    expect(taskCalls).toHaveLength(1)

    resolveCreate({ id: TASK_NEW })
    await flushPromises()
    expect(onCreated).toHaveBeenCalledWith(TASK_NEW)
    wrapper.unmount()
  })

  it.each([
    [403, 'Недостаточно прав'],
    [404, 'Задача не найдена'],
    [409, 'изменилась'],
    [422, 'Неверные данные'],
  ])('preserves input on %i error during creation', async (status, expectedSnippet) => {
    mockWorkspace.mockImplementation(async (_ctx, action: string) => {
      if (action === 'view') return makeWorkspaceResponse()
      if (action === 'task') {
        throw new ApiError({
          status,
          type: 'about:blank',
          title: 'Ошибка',
          detail: status === 422 ? 'Неверные данные' : undefined,
        })
      }
      return makeWorkspaceResponse()
    })

    const { wrapper } = await mountInApp(() => h(TaskForm, { projectId: PROJECT_1 }))
    await wrapper.find('input[aria-label="Название"]').setValue('Не терять ввод')
    await wrapper.find('textarea[aria-label="Описание"]').setValue('Текст описания')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    const alert = wrapper.find('[role="alert"]')
    expect(alert.exists()).toBe(true)
    expect(alert.text()).toContain(expectedSnippet)
    expect((wrapper.find('input[aria-label="Название"]').element as HTMLInputElement).value).toBe('Не терять ввод')
    expect((wrapper.find('textarea[aria-label="Описание"]').element as HTMLTextAreaElement).value).toBe('Текст описания')
    wrapper.unmount()
  })

  it('requires a list check before resubmitting an ordinary task after a lost response', async () => {
    const created: string[] = []
    mockWorkspace.mockImplementation(async (_ctx, action: string) => {
      if (action === 'view') return makeWorkspaceResponse()
      created.push(crypto.randomUUID())
      throw new TypeError('Response lost after insert')
    })

    const { wrapper } = await mountInApp(() => h(TaskForm, { projectId: '' }))
    await wrapper.get('input[aria-label="Название"]').setValue('Сетевой повтор')
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    expect(wrapper.get('[role="alert"]').text()).toContain('Проверьте список задач')
    expect(wrapper.text()).not.toContain('Повторить')
    expect((wrapper.get('input[aria-label="Название"]').element as HTMLInputElement).value).toBe('Сетевой повтор')
    expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeDefined()
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(created).toHaveLength(1)
    await wrapper.findAll('button').find((b) => b.text() === 'Список проверен, задачи нет')!.trigger('click')
    expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeUndefined()
    expect(created).toHaveLength(1)
    wrapper.unmount()
  })

  it('replays same idempotencyKey in fromMessage mode after network error and unlocks on non-busy 409', async () => {
    const fromMessage = taskFromMessage(
      {
        space: 'messenger',
        channelId: CHANNEL_ID,
        messageId: MESSAGE_ID,
        subject: { type: 'channel', id: CHANNEL_ID },
      },
      { companyId: COMPANY_ID, activeRoleId: ROLE_ID },
    )
    const keys: string[] = []
    let loseResponse!: (error: Error) => void
    mockCall.mockImplementation(async (op: string, _body: unknown, ctx: { idempotencyKey: string }) => {
      if (op === 'tasks.task.create_from_source') {
        keys.push(ctx.idempotencyKey)
        if (keys.length === 1) return new Promise((_resolve, reject) => { loseResponse = reject })
        return { id: TASK_NEW, version: 1, origin: { kind: 'message', space: 'messenger' } }
      }
      throw new Error(`Unexpected call: ${op}`)
    })

    const onCreated = vi.fn()
    const { wrapper } = await mountInApp(() => h(TaskForm, { projectId: '', fromMessage, onCreated }))
    await wrapper.find('input[aria-label="Название"]').setValue('Из сообщения')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    const title = wrapper.get('input[aria-label="Название"]')
    expect((title.element as HTMLInputElement).disabled).toBe(true)
    // A late input event must not change the body used for replay.
    await title.setValue('Позднее изменение')
    loseResponse(new TypeError('offline'))
    await flushPromises()
    expect(wrapper.find('[role="alert"]').text()).toContain('не подтверждено')
    expect((wrapper.find('input[aria-label="Название"]').element as HTMLInputElement).disabled).toBe(true)

    await wrapper.findAll('button').find((b) => b.text() === 'Повторить')!.trigger('click')
    await flushPromises()

    expect(mockCall.mock.calls[0]?.[1].title).toBe('Из сообщения')
    expect(mockCall.mock.calls[1]?.[1]).toEqual(mockCall.mock.calls[0]?.[1])
    expect(keys).toHaveLength(2)
    expect(keys[1]).toBe(keys[0])
    expect(onCreated).toHaveBeenCalledWith(TASK_NEW)
    wrapper.unmount()

    // Non-command_in_progress 409 must settle and unlock editing.
    const fromMessage2 = taskFromMessage(
      {
        space: 'messenger',
        channelId: CHANNEL_ID,
        messageId: MESSAGE_ID,
        subject: { type: 'channel', id: CHANNEL_ID },
      },
      { companyId: COMPANY_ID, activeRoleId: ROLE_ID },
    )
    mockCall.mockRejectedValueOnce(new ApiError({ status: 409, type: 'about:blank', title: 'Conflict' }))
    const second = await mountInApp(() => h(TaskForm, { projectId: '', fromMessage: fromMessage2 }))
    await second.wrapper.find('input[aria-label="Название"]').setValue('Конфликт 409')
    await second.wrapper.find('form').trigger('submit')
    await flushPromises()

    expect((second.wrapper.find('input[aria-label="Название"]').element as HTMLInputElement).disabled).toBe(false)
    expect(second.wrapper.find('[role="alert"]').text()).toContain('изменилась')
    second.wrapper.unmount()
  })

  it('shows options load warning with retry when directory fails to load', async () => {
    let calls = 0
    mockWorkspace.mockImplementation(async (_ctx, action: string) => {
      if (action === 'view') {
        calls++
        if (calls === 1) throw new TypeError('Offline options')
        return makeWorkspaceResponse()
      }
      return { id: TASK_NEW }
    })

    const { wrapper } = await mountInApp(() => h(TaskForm, { projectId: '' }))
    expect(wrapper.text()).toContain('связаться с сервером')
    const retryBtn = wrapper.findAll('button').find((b) => b.text().includes('Повторить'))
    await retryBtn!.trigger('click')
    await flushPromises()
    expect(calls).toBeGreaterThanOrEqual(2)
    wrapper.unmount()
  })
})

describe('UI-15 · TaskPanel', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mockWorkspace.mockResolvedValue(makeWorkspaceResponse())
    mockCall.mockImplementation(async (op: string) => {
      if (op === 'tasks.task.read_source') {
        return {
          state: 'available',
          source: { kind: 'message', space: 'messenger', channelId: CHANNEL_ID, messageId: MESSAGE_ID },
        }
      }
      if (op === 'tasks.task.get') return { data: makeDetail() }
      if (op === 'tasks.task.result_attempts') return { items: [], nextCursor: null }
      return {
        data: { id: TASK_1, version: 3, status: 'waiting' },
      }
    })
  })

  afterEach(() => {
    document.body.innerHTML = ''
    vi.restoreAllMocks()
  })

  it('renders task parameters, overdue label, project fallback, origin link and separate discussion', async () => {
    mockWorkspace.mockResolvedValueOnce(makeWorkspaceResponse({ projects: [] }))
    const { wrapper } = await mountInApp(() =>
      h(TaskPanel, { id: TASK_1, show: true }),
    )
    const dialogText = document.body.textContent ?? ''
    expect(dialogText).toContain('Подготовить спецификацию')
    expect(dialogText).toContain('Собрать требования по контракту задач.')
    expect(dialogText).toContain('Марина Соколова')
    expect(dialogText).toContain('Иван Петров')
    expect(dialogText).toContain('Просрочено')
    expect(dialogText).toContain('Открыть проект')
    expect(dialogText).toContain('Исходное сообщение')
    expect(document.body.querySelector('[data-testid="conversation-stub"]')?.textContent).toBe(`task:${TASK_1}`)
    expect(document.body.querySelector('[aria-label="Параметры задачи"]')).not.toBeNull()
    expect(document.body.querySelector('[aria-label="Обсуждение задачи"]')).not.toBeNull()
    wrapper.unmount()
  })

  it('shows safe unavailable label when origin message is denied and hides discussion without permission', async () => {
    mockWorkspace.mockResolvedValue(
      makeWorkspaceResponse({
        permissions: ['tasks.task.view'],
        tasks: [makeTask({ project_id: null, due_at: null })],
      }),
    )
    mockCall.mockImplementation(async (op: string) => {
      if (op === 'tasks.task.read_source') return { state: 'unavailable' }
      if (op === 'tasks.task.get') return { data: makeDetail({ actions: [] }) }
      if (op === 'tasks.task.result_attempts') return { items: [], nextCursor: null }
      throw new Error(`Unexpected: ${op}`)
    })

    const { wrapper } = await mountInApp(() => h(TaskPanel, { id: TASK_1, show: true }))
    const text = document.body.textContent ?? ''
    expect(text).toContain('Исходное сообщение недоступно')
    expect(text).toContain('Без срока')
    expect(text).toContain('Без проекта')
    expect(document.body.querySelector('[data-testid="conversation-stub"]')).toBeNull()
    wrapper.unmount()
  })

  it.each([
    [403, 'Нет доступа к задаче'],
    [404, 'Задача не найдена'],
  ])('renders status-aware empty state on %i workspace load error with retry', async (status, expectedTitle) => {
    mockWorkspace
      .mockRejectedValueOnce(new ApiError({ status, type: 'about:blank', title: 'Error' }))
      .mockResolvedValue(makeWorkspaceResponse())

    const { wrapper } = await mountInApp(() => h(TaskPanel, { id: TASK_1, show: true }))
    expect(document.body.textContent).toContain(expectedTitle)

    const retryBtn = [...document.body.querySelectorAll('button')].find((b) =>
      b.textContent?.includes('Проверить снова'),
    )
    expect(retryBtn).toBeDefined()
    retryBtn!.click()
    await flushPromises()
    expect(document.body.textContent).toContain('Подготовить спецификацию')
    wrapper.unmount()
  })

  it('shows status-aware detail error and retries tasks.task.get locally', async () => {
    let getCalls = 0
    mockCall.mockImplementation(async (op: string) => {
      if (op === 'tasks.task.read_source') return { state: 'unavailable' }
      if (op === 'tasks.task.get') {
        getCalls++
        if (getCalls === 1) throw new ApiError({ status: 403, type: 'about:blank', title: 'Forbidden' })
        return { data: makeDetail() }
      }
      if (op === 'tasks.task.result_attempts') return { items: [], nextCursor: null }
      return { data: {} }
    })

    const { wrapper } = await mountInApp(() => h(TaskPanel, { id: TASK_1, show: true }))
    expect(document.body.textContent).toContain('Недостаточно прав')

    const retryBtn = [...document.body.querySelectorAll('button')].find((b) =>
      b.textContent?.includes('Обновить'),
    )
    expect(retryBtn).toBeDefined()
    retryBtn!.click()
    await flushPromises()
    expect(getCalls).toBe(2)
    expect(document.body.textContent).toContain('Отложить')
    wrapper.unmount()
  })

  function panelButton(label: string) {
    return [...document.body.querySelectorAll('button')].find((b) => b.textContent?.trim() === label)!
  }

  function panelInput(placeholder: string, value?: string) {
    const field = document.body.querySelector<HTMLTextAreaElement>(`textarea[placeholder="${placeholder}"]`)!
    if (value !== undefined) {
      field.value = value
      field.dispatchEvent(new Event('input', { bubbles: true }))
    }
    return field
  }

  it.each([
    ['Отложить', 'tasks.task.pause', { id: TASK_1, version: 2 }],
    ['Запустить таймер', 'tasks.timer.start', { id: TASK_1 }],
    ['Остановить таймер', 'tasks.timer.stop', { id: TASK_1 }],
  ] as const)('locks %s until the original command is replayed', async (label, operation, body) => {
    const stopping = operation === 'tasks.timer.stop'
    const original = mockCall.getMockImplementation()!
    mockCall.mockImplementation(async (op: string, ...args: unknown[]) => {
      if (op === 'tasks.task.get' && stopping) {
        return { data: makeDetail({
          actions: ['timer_stop'],
          activeTimer: { task_id: TASK_1, started_at: '2026-12-22T11:00:00Z' },
        }) }
      }
      return original(op, ...args)
    })
    const { wrapper } = await mountInApp(() => h(TaskPanel, { id: TASK_1, show: true }))
    const calls = () => mockCall.mock.calls.filter(([op]) => op === operation)
    mockCall.mockRejectedValueOnce(new TypeError('network down'))
    panelButton(label).click()
    panelButton(label).click()
    await flushPromises()
    expect(panelButton(label).disabled).toBe(true)
    panelButton(label).click()
    await flushPromises()
    expect(calls()).toHaveLength(1)

    panelButton('Повторить команду').click()
    await flushPromises()
    expect(calls()).toHaveLength(2)
    expect(calls()[0]?.[1]).toEqual(body)
    expect(calls()[1]?.[1]).toEqual(body)
    expect(calls()[0]?.[2].idempotencyKey).toBeTruthy()
    expect(calls()[1]?.[2].idempotencyKey).toBe(calls()[0]?.[2].idempotencyKey)
    wrapper.unmount()
  })

  it('keeps text, reason and pinned revisions across manual and background refresh after 409', async () => {
    const { wrapper, queryClient } = await mountInApp(() => h(TaskPanel, { id: TASK_1, show: true }))
    panelInput('Что выполнено?', 'Текст отчёта')
    panelInput('Что доработать?', 'Нужны ссылки')
    await nextTick()
    panelButton('Файлы').click()
    await nextTick()
    panelButton('Выбрать редакцию').click()
    await nextTick()
    panelButton('Выбрать файл 1').click()
    await nextTick()
    mockCall.mockRejectedValueOnce(new ApiError({ status: 409, type: 'about:blank', title: 'Conflict' }))
    panelButton('Сдать результат').click()
    await flushPromises()
    panelButton('Обновить карточку').click()
    await flushPromises()
    expect(panelButton('Сдать результат').disabled).toBe(false)
    expect(document.body.textContent).toContain(REV_1)

    mockWorkspace.mockResolvedValue(makeWorkspaceResponse({ tasks: [makeTask({ version: 3 })] }))
    mockCall.mockResolvedValueOnce({ data: makeDetail({ version: 3 }) })
    await queryClient.invalidateQueries()
    await flushPromises()
    expect(document.body.textContent).toContain(REV_1)
    expect(panelInput('Что доработать?').value).toBe('Нужны ссылки')
    panelButton('Текст').click()
    await nextTick()
    expect(panelInput('Что выполнено?').value).toBe('Текст отчёта')
    panelButton('Сдать результат').click()
    await flushPromises()
    expect(mockCall.mock.calls.filter(([op]) => op === 'tasks.task.submit').at(-1)?.[1])
      .toEqual({ id: TASK_1, version: 3, result: { text: 'Текст отчёта' } })
    wrapper.unmount()
  })

  it.each([
    new TypeError('lost response'),
    new ApiError({ status: 409, type: 'about:blank', title: 'Busy', error_code: 'command_in_progress' }),
  ])('retains the original result command through a failed workspace refetch after %s', async (failure) => {
    const { wrapper, queryClient } = await mountInApp(() => h(TaskPanel, { id: TASK_1, show: true }))
    panelInput('Что выполнено?', 'Отчёт')
    await nextTick()
    mockCall.mockRejectedValueOnce(failure)
    panelButton('Сдать результат').click()
    await flushPromises()
    mockWorkspace.mockRejectedValueOnce(new TypeError('offline'))
    await queryClient.invalidateQueries()
    await flushPromises()
    expect(panelInput('Что выполнено?').value).toBe('Отчёт')
    expect(document.body.textContent).toContain('offline')
    panelButton('Повторить').click()
    await flushPromises()
    expect(panelInput('Что выполнено?').value).toBe('Отчёт')
    panelButton('Повторить команду').click()
    await flushPromises()
    const calls = mockCall.mock.calls.filter(([op]) => op === 'tasks.task.submit')
    expect(calls).toHaveLength(2)
    expect(calls[0]?.[2].idempotencyKey).toBeTruthy()
    expect(calls[1]?.[2].idempotencyKey).toBe(calls[0]?.[2].idempotencyKey)
    expect(calls[1]?.[1]).toEqual(calls[0]?.[1])
    wrapper.unmount()
  })

  it.each(['403', 'actor', 'company', 'permissions'])('drops result input and pending command on %s change', async (change) => {
    const { wrapper, session, queryClient } = await mountInApp(() => h(TaskPanel, { id: TASK_1, show: true }))
    panelInput('Что выполнено?', 'Конфиденциально')
    panelInput('Что доработать?', 'Причина')
    await nextTick()
    mockCall.mockRejectedValueOnce(new TypeError('lost response'))
    panelButton('Сдать результат').click()
    await flushPromises()
    expect(panelButton('Повторить команду')).toBeDefined()

    if (change === '403') {
      mockWorkspace.mockRejectedValueOnce(new ApiError({ status: 403, type: 'about:blank', title: 'Forbidden' }))
      await queryClient.invalidateQueries()
      await flushPromises()
      expect(document.body.querySelector('[data-testid="task-result"]')).toBeNull()
      mockWorkspace.mockRejectedValueOnce(new TypeError('offline'))
      await queryClient.invalidateQueries()
      await flushPromises()
      expect(document.body.querySelector('[data-testid="task-result"]')).toBeNull()
      await queryClient.invalidateQueries()
    } else if (change === 'actor') {
      session.identity!.id = ASSIGNEE_ID
    } else if (change === 'company') {
      mockWorkspace.mockResolvedValue(makeWorkspaceResponse({ company: PROJECT_1 }))
      session.activeCompanyId = PROJECT_1
    } else {
      mockWorkspace.mockResolvedValue(makeWorkspaceResponse({ task_submit: false }))
      await queryClient.invalidateQueries()
    }
    await flushPromises()
    expect(panelButton('Повторить команду')).toBeUndefined()
    expect(panelInput('Что выполнено?').value).toBe('')
    expect(panelInput('Что доработать?').value).toBe('')
    wrapper.unmount()
  })

  it('navigates to source message when clicking Исходное сообщение', async () => {
    const { wrapper, router } = await mountInApp(() => h(TaskPanel, { id: TASK_1, show: true }))
    const originBtn = [...document.body.querySelectorAll('button')].find((b) =>
      b.textContent?.includes('Исходное сообщение'),
    )
    expect(originBtn).toBeDefined()
    originBtn!.click()
    await flushPromises()

    expect(router.currentRoute.value.path).toBe('/messenger')
    expect(router.currentRoute.value.query.chat).toBe(CHANNEL_ID)
    expect(router.currentRoute.value.query.message).toBe(MESSAGE_ID)
    wrapper.unmount()
  })

  it('handles 409 conflict on action by offering manual card refresh', async () => {
    mockCall.mockImplementation(async (op: string) => {
      if (op === 'tasks.task.read_source') return { state: 'unavailable' }
      if (op === 'tasks.task.get') return { data: makeDetail() }
      if (op === 'tasks.task.result_attempts') return { items: [], nextCursor: null }
      if (op === 'tasks.task.pause') {
        throw new ApiError({ status: 409, type: 'about:blank', title: 'Conflict' })
      }
      return { data: {} }
    })

    const { wrapper } = await mountInApp(() => h(TaskPanel, { id: TASK_1, show: true }))
    const pauseBtn = [...document.body.querySelectorAll('button')].find((b) =>
      b.textContent?.includes('Отложить'),
    )
    pauseBtn!.click()
    await flushPromises()

    expect(document.body.textContent).toContain('изменилась')
    const refreshBtn = [...document.body.querySelectorAll('button')].find((b) =>
      b.textContent?.includes('Обновить карточку'),
    )
    expect(refreshBtn).toBeDefined()
    wrapper.unmount()
  })

  it('protects unsaved result input via beforeClose guard', async () => {
    const confirmSpy = vi.fn(() => false)
    Object.defineProperty(window, 'confirm', { value: confirmSpy, configurable: true, writable: true })
    const { wrapper, router } = await mountInApp(() => h(TaskPanel, { id: TASK_1, show: true }))
    const panels = usePanelStackStore()
    await panels.open({ kind: 'task', id: TASK_1 })
    panels.allow({ kind: 'task', id: TASK_1 })
    await flushPromises()

    const textarea = document.body.querySelector('textarea[placeholder="Что выполнено?"]') as HTMLTextAreaElement
    expect(textarea).not.toBeNull()
    textarea.value = 'Несохранённый текст'
    textarea.dispatchEvent(new Event('input', { bubbles: true }))
    await flushPromises()

    await panels.requestClose()
    await flushPromises()
    expect(confirmSpy).toHaveBeenCalled()
    expect(router.currentRoute.value.query.task).toBe(TASK_1)
    wrapper.unmount()
  })
})

describe('UI-15 · TaskResult files, history & conflict preservation', () => {
  afterEach(() => {
    document.body.innerHTML = ''
    vi.restoreAllMocks()
  })

  it('attaches pinned Drive revisions without duplicates and submits files result', async () => {
    const transition = vi.fn().mockResolvedValue(undefined)
    const history = vi.fn().mockResolvedValue({ items: [], nextCursor: null })
    const { wrapper } = await mountInApp(() =>
      h(TaskResult, {
        task: makeTask() as never,
        accessScope: 'scope-1',
        disabled: false,
        actions: ['submit'],
        resultFormats: ['text', 'url', 'files'],
        history,
        transition,
      }),
    )

    const filesTab = wrapper.findAll('button').find((b) => b.text() === 'Файлы')
    await filesTab!.trigger('click')
    await wrapper.findAll('button').find((b) => b.text() === 'Выбрать редакцию')!.trigger('click')
    await wrapper.find(`[data-pick-rev="${REV_1}"]`).trigger('click')
    await wrapper.findAll('button').find((b) => b.text() === 'Выбрать редакцию')!.trigger('click')
    await wrapper.find(`[data-pick-rev="${REV_1}"]`).trigger('click')
    await wrapper.findAll('button').find((b) => b.text() === 'Выбрать редакцию')!.trigger('click')
    await wrapper.find(`[data-pick-rev="${REV_2}"]`).trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('Выбрано: 2 / 10')

    await wrapper.findAll('button').find((b) => b.text() === 'Сдать результат')!.trigger('click')
    await flushPromises()

    expect(transition).toHaveBeenCalledTimes(1)
    expect(transition.mock.calls[0]?.[0].body.result).toEqual({
      files: [
        { nodeId: NODE_ID, revisionId: REV_1 },
        { nodeId: NODE_ID, revisionId: REV_2 },
      ],
    })
    wrapper.unmount()
  })

  it('preserves typed text and return reason on 409 conflict and 422 error instead of wiping them', async () => {
    const refresh = vi.fn()
    const transition = vi
      .fn()
      .mockRejectedValueOnce(new ApiError({ status: 422, type: 'about:blank', title: 'Bad', detail: 'Слишком короткий текст' }))
      .mockRejectedValueOnce(new ApiError({ status: 409, type: 'about:blank', title: 'Conflict' }))
    const history = vi.fn().mockResolvedValue({
      items: [{ attemptNo: 1, reviewState: 'pending', version: 2, result: { text: 'Первый вариант' } }],
      nextCursor: 'cursor-1',
    })

    const { wrapper } = await mountInApp(() =>
      h(TaskResult, {
        task: makeTask() as never,
        accessScope: 'scope-1',
        disabled: false,
        actions: ['submit', 'reject'],
        resultFormats: ['text'],
        history,
        transition,
        onRefresh: refresh,
      }),
    )

    const resultArea = wrapper.find('textarea[placeholder="Что выполнено?"]')
    await resultArea.setValue('Мой важный отчёт')
    await wrapper.findAll('button').find((b) => b.text() === 'Сдать результат')!.trigger('click')
    await flushPromises()

    expect(wrapper.find('[role="alert"]').text()).toContain('Слишком короткий текст')
    expect((resultArea.element as HTMLTextAreaElement).value).toBe('Мой важный отчёт')
    expect(refresh).not.toHaveBeenCalled()

    await wrapper.findAll('button').find((b) => b.text() === 'Сдать результат')!.trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('Обновите карточку и проверьте введённые данные')
    expect((resultArea.element as HTMLTextAreaElement).value).toBe('Мой важный отчёт')
    expect(refresh).not.toHaveBeenCalled()

    await wrapper.findAll('button').find((b) => b.text() === 'Обновить карточку')!.trigger('click')
    expect(refresh).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('loads paginated history and distinguishes 403 and 404 history errors', async () => {
    const history = vi
      .fn()
      .mockResolvedValueOnce({
        items: [{ attemptNo: 2, reviewState: 'returned', version: 2, result: { text: 'v2' }, reason: 'Уточнить срок' }],
        nextCursor: 'page-2',
      })
      .mockResolvedValueOnce({
        items: [{ attemptNo: 1, reviewState: 'returned', version: 1, result: { text: 'v1' } }],
        nextCursor: null,
      })

    const { wrapper } = await mountInApp(() =>
      h(TaskResult, {
        task: makeTask() as never,
        accessScope: 'scope-1',
        disabled: false,
        actions: [],
        history,
        transition: vi.fn(),
      }),
    )
    expect(wrapper.text()).toContain('Попытка №2')
    expect(wrapper.text()).toContain('Уточнить срок')

    await wrapper.findAll('button').find((b) => b.text() === 'Предыдущие попытки')!.trigger('click')
    await flushPromises()
    expect(history).toHaveBeenCalledWith(TASK_1, 'page-2')
    expect(wrapper.text()).toContain('Попытка №1')
    wrapper.unmount()

    const scopeRef = ref('scope-a')
    const deniedHistory = vi
      .fn()
      .mockRejectedValueOnce(new ApiError({ status: 403, type: 'about:blank', title: 'Forbidden' }))
      .mockRejectedValueOnce(new ApiError({ status: 404, type: 'about:blank', title: 'Missing' }))
    const errMount = await mountInApp(() =>
      h(TaskResult, {
        task: makeTask() as never,
        accessScope: scopeRef.value,
        disabled: false,
        actions: [],
        history: deniedHistory,
        transition: vi.fn(),
      }),
    )
    expect(errMount.wrapper.text()).toContain('Нет доступа к истории результата.')
    scopeRef.value = 'scope-b'
    await flushPromises()
    expect(errMount.wrapper.text()).toContain('История результата не найдена.')
    errMount.wrapper.unmount()
  })

  it('keeps typed result intact if opening a revision file fails', async () => {
    const ext = makeExtensions({ locateDrive: vi.fn().mockRejectedValue(new Error('not found')) })
    const history = vi.fn().mockResolvedValue({
      items: [
        {
          attemptNo: 1,
          reviewState: 'returned',
          version: 1,
          result: { files: [{ nodeId: NODE_ID, revisionId: REV_1, revisionKind: 'file' }] },
        },
      ],
      nextCursor: null,
    })

    const { wrapper } = await mountInApp(
      () =>
        h(TaskResult, {
          task: makeTask() as never,
          accessScope: 'scope-1',
          disabled: false,
          actions: ['submit'],
          resultFormats: ['text'],
          history,
          transition: vi.fn(),
        }),
      ext,
    )
    const textarea = wrapper.find('textarea[placeholder="Что выполнено?"]')
    await textarea.setValue('Черновик ответа')
    await wrapper.findAll('button').find((b) => b.text() === 'Редакция 1')!.trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('Редакция недоступна.')
    expect((textarea.element as HTMLTextAreaElement).value).toBe('Черновик ответа')
    wrapper.unmount()
  })
})
