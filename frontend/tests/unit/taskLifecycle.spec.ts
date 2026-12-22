import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { workspaceExtensions, type DriveChoice, type WorkspaceExtensions } from '~/core/contracts/extensions'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { useSessionStore } from '~/stores/session.store'
import TaskBoard from '~/features/tasks/TaskBoard.vue'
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
const ROLE_EXECUTOR = '01941234-0000-7000-8000-000000000002'
const ROLE_OWNER = '01941234-0000-7000-8000-000000000003'
const OWNER_ID = '01941234-aaaa-7000-8000-000000000001'
const EXECUTOR_ID = '01941234-aaaa-7000-8000-000000000002'
const PROJECT_1 = '01941234-cccc-7000-8000-000000000001'
const TASK_1 = '01941234-dddd-7000-8000-000000000001'
const DRIVE_ID = '01941234-9999-7000-8000-000000000001'
const NODE_ID = '01941234-ffff-7000-8000-000000000001'
const REV_1 = '01941234-ffff-7000-8000-000000000011'
const REV_2 = '01941234-ffff-7000-8000-000000000012'

type AttemptRecord = {
  attemptNo: number
  reviewState: 'pending' | 'accepted' | 'returned' | 'cancelled'
  version: number
  submittedAt?: string
  decidedAt?: string | null
  result?: {
    text?: string
    url?: string
    files?: { nodeId: string; revisionId: string; revisionKind?: 'file' | 'document' }[]
  }
  reason?: string | null
}

function makeExtensions(overrides: Partial<WorkspaceExtensions> = {}): WorkspaceExtensions {
  const picker = defineComponent({
    name: 'DrivePickerStub',
    props: { purpose: { type: String, required: true } },
    emits: ['select', 'close'],
    setup(_props, { emit }) {
      return () =>
        h('div', { 'data-testid': 'drive-picker-stub' }, [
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
            'Выбрать V1',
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
            'Выбрать V2',
          ),
          h('button', { type: 'button', onClick: () => emit('close') }, 'Закрыть'),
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
      setup: (props) => () =>
        h('div', { 'data-testid': 'conversation-stub' }, `${props.kind}:${props.id}`),
    }),
    discussions: { messageActions: [] },
    panels: {},
    ...overrides,
  }
}

async function mountApp(
  child: () => ReturnType<typeof h>,
  options: {
    path?: string
    actorId?: string
    roleId?: string
    extensions?: WorkspaceExtensions
  } = {},
) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  const actorId = options.actorId ?? EXECUTOR_ID
  session.$patch({
    activeAccountId: ACCOUNT_ID,
    activeCompanyId: COMPANY_ID,
    activeRoleId: options.roleId ?? ROLE_EXECUTOR,
    identity: {
      id: actorId,
      email: actorId === OWNER_ID ? 'owner@test.local' : 'executor@test.local',
      fullName: actorId === OWNER_ID ? 'Марина Соколова' : 'Иван Петров',
    },
  })
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  })
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/work/tasks', component: defineComponent({ render: () => h('div') }) },
      { path: '/drive/files', component: defineComponent({ render: () => h('div') }) },
      { path: '/doc/:id', component: defineComponent({ render: () => h('div') }) },
    ],
  })
  await router.push(options.path ?? '/work/tasks')
  await router.isReady()

  const extensions = options.extensions ?? makeExtensions()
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
      plugins: [pinia, router, [VueQueryPlugin, { queryClient }], vaporInteropPlugin],
      provide: { [workspaceExtensions as symbol]: extensions },
      stubs: {
        TaskForm: true,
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
  return { wrapper, router, session, queryClient, panels: usePanelStackStore(), extensions }
}

function findButton(root: ParentNode, text: string): HTMLButtonElement | undefined {
  return [...root.querySelectorAll('button')].find((b) => b.textContent?.trim() === text)
}

function findButtonContaining(root: ParentNode, text: string): HTMLButtonElement | undefined {
  return [...root.querySelectorAll('button')].find((b) => b.textContent?.includes(text))
}

describe('UI-16 · Task execution, result, rework and acceptance lifecycle', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  afterEach(() => {
    document.body.innerHTML = ''
    vi.restoreAllMocks()
  })

  it('completes full cycle: start → submit (lost response + same idempotencyKey replay) → reject with required reason → resubmit → accept across executor personal list and owner project view', async () => {
    let task = {
      id: TASK_1,
      title: 'Подготовить расчёт сметы',
      description: 'Вложить актуальную редакцию сметы и согласовать.',
      project_id: PROJECT_1,
      author_id: OWNER_ID,
      assignee_id: EXECUTOR_ID,
      status: 'open' as 'open' | 'in_progress' | 'waiting' | 'review' | 'done' | 'cancelled',
      priority: 3,
      version: 1,
      requires_acceptance: true,
      due_at: '2026-12-30T10:00:00Z',
      created_at: '2026-12-20T08:00:00Z',
      updated_at: '2026-12-20T09:00:00Z',
    }
    const attempts: AttemptRecord[] = []
    const seenKeys = new Map<string, string>() // idempotencyKey -> action:result
    let dropNextSubmit = true
    let activeRole: 'executor' | 'owner' = 'executor'
    const submitKeys: string[] = []
    const rejectPayloads: Array<{ version: number; attemptNo?: number; rejectReason: string; key: string }> = []
    const acceptPayloads: Array<{ version: number; attemptNo?: number; key: string }> = []

    const actionsFor = () => {
      if (task.status === 'open' && activeRole === 'executor') return ['start']
      if (task.status === 'in_progress' && activeRole === 'executor') return ['pause', 'submit', 'timer_start']
      if (task.status === 'review' && activeRole === 'owner') return ['accept', 'reject', 'cancel']
      return []
    }

    mockWorkspace.mockImplementation(async () => ({
      actor: activeRole === 'owner' ? OWNER_ID : EXECUTOR_ID,
      company: COMPANY_ID,
      all_projects: true,
      chat_write: true,
      disk_write: true,
      task_submit: activeRole === 'executor',
      permissions:
        activeRole === 'owner'
          ? ['tasks.task.view', 'tasks.task.edit', 'tasks.task.accept', 'messenger.chats.read']
          : ['tasks.task.view', 'tasks.task.edit', 'messenger.chats.read'],
      users: [
        { id: OWNER_ID, name: 'Марина Соколова' },
        { id: EXECUTOR_ID, name: 'Иван Петров' },
      ],
      projects: [
        {
          id: PROJECT_1,
          title: 'Альфа CRM',
          drive_id: DRIVE_ID,
          owner_user_id: OWNER_ID,
          members: [OWNER_ID, EXECUTOR_ID],
        },
      ],
      tasks: [{ ...task }],
      counts: {
        open: task.status === 'done' ? 0 : 1,
        late: 0,
        done: task.status === 'done' ? 1 : 0,
        all: 1,
      },
      total: 1,
      size: 50,
      departments: [],
      roles: [],
      assignments: [],
    }))

    mockCall.mockImplementation(async (op: string, body: Record<string, unknown>, ctx?: { idempotencyKey?: string }) => {
      if (op === 'tasks.task.read_source') return { state: 'unavailable' }
      if (op === 'tasks.task.get') {
        return {
          data: {
            id: task.id,
            version: task.version,
            actions: actionsFor(),
            resultFormats: ['text', 'url', 'files'],
            attemptsSummary: { count: attempts.length },
            activeTimer: null,
          },
        }
      }
      if (op === 'tasks.task.result_attempts') {
        return {
          items: attempts.slice().reverse().map((a) => ({ ...a })),
          nextCursor: null,
        }
      }
      if (op === 'tasks.task.start') {
        task = { ...task, status: 'in_progress', version: task.version + 1 }
        return { data: { id: task.id, version: task.version, status: task.status } }
      }
      if (op === 'tasks.task.submit') {
        const key = ctx?.idempotencyKey ?? ''
        submitKeys.push(key)
        if (!seenKeys.has(key)) {
          const result = body.result as AttemptRecord['result']
          const normalized = result?.files
            ? {
                files: result.files.map((f) => ({
                  ...f,
                  revisionKind: f.revisionId === REV_2 ? ('document' as const) : ('file' as const),
                })),
              }
            : result
          attempts.push({
            attemptNo: attempts.length + 1,
            reviewState: 'pending',
            version: task.version + 1,
            submittedAt: '2026-12-22T12:00:00Z',
            result: normalized,
          })
          task = { ...task, status: 'review', version: task.version + 1 }
          seenKeys.set(key, `submit:${attempts.length}`)
        }
        if (dropNextSubmit) {
          dropNextSubmit = false
          throw new TypeError('Connection reset after commit')
        }
        const latest = attempts[attempts.length - 1]!
        return {
          data: {
            id: task.id,
            version: task.version,
            status: 'review',
            attemptNo: latest.attemptNo,
            reviewState: 'pending',
          },
        }
      }
      if (op === 'tasks.task.reject') {
        const key = ctx?.idempotencyKey ?? ''
        rejectPayloads.push({
          version: Number(body.version),
          attemptNo: body.attemptNo as number | undefined,
          rejectReason: String(body.rejectReason),
          key,
        })
        const target = attempts.find((a) => a.attemptNo === body.attemptNo)
        if (target) {
          target.reviewState = 'returned'
          target.reason = String(body.rejectReason)
          target.decidedAt = '2026-12-22T12:15:00Z'
        }
        task = { ...task, status: 'in_progress', version: task.version + 1 }
        return {
          data: {
            id: task.id,
            version: task.version,
            status: 'in_progress',
            attemptNo: Number(body.attemptNo),
            reviewState: 'returned',
          },
        }
      }
      if (op === 'tasks.task.accept') {
        const key = ctx?.idempotencyKey ?? ''
        acceptPayloads.push({
          version: Number(body.version),
          attemptNo: body.attemptNo as number | undefined,
          key,
        })
        const target = attempts.find((a) => a.attemptNo === body.attemptNo)
        if (target) {
          target.reviewState = 'accepted'
          target.decidedAt = '2026-12-22T12:30:00Z'
        }
        task = { ...task, status: 'done', version: task.version + 1 }
        return {
          data: {
            id: task.id,
            version: task.version,
            status: 'done',
            attemptNo: Number(body.attemptNo),
            reviewState: 'accepted',
          },
        }
      }
      throw new Error(`Unexpected op: ${op}`)
    })

    // 1. Executor opens personal task list and task panel.
    const execApp = await mountApp(
      () => h('div', [h(TaskBoard), h(TaskPanel, { id: TASK_1, show: true })]),
      { path: '/work/tasks?role=self', actorId: EXECUTOR_ID, roleId: ROLE_EXECUTOR },
    )

    const listRow = execApp.wrapper.find(`[data-task-id="${TASK_1}"]`)
    expect(listRow.exists()).toBe(true)
    expect(listRow.text()).toContain('Новая')
    expect(listRow.text()).toContain('Иван Петров')
    expect(listRow.text()).toContain('Альфа CRM')

    const panelRoot = document.body.querySelector(`.details[data-task-id="${TASK_1}"]`)
    expect(panelRoot).not.toBeNull()
    expect(panelRoot?.textContent).toContain('Требуется приёмка')

    // Start task: open -> in_progress (v1 -> v2)
    findButton(document.body, 'Начать работу')!.click()
    await flushPromises()
    await nextTick()
    expect(task.status).toBe('in_progress')
    expect(document.body.textContent).toContain('В работе')

    // 2. Executor attaches revision V1 and submits; server commits, response is lost.
    findButton(document.body, 'Файлы')!.click()
    await nextTick()
    findButton(document.body, 'Выбрать редакцию')!.click()
    await nextTick()
    const pickV1 = document.body.querySelector(`[data-pick-rev="${REV_1}"]`) as HTMLButtonElement
    pickV1.click()
    await nextTick()
    expect(document.body.textContent).toContain('Выбрано: 1 / 10')

    findButton(document.body, 'Сдать результат')!.click()
    await flushPromises()
    await nextTick()

    expect(submitKeys).toHaveLength(1)
    expect(attempts).toHaveLength(1)
    expect(document.body.textContent).toContain('Ответ не получен. Повторите исходную команду.')
    // Original submit button is locked while retry is pending
    expect(findButton(document.body, 'Сдать результат')?.disabled).toBe(true)

    // The background refresh now sees the committed version without a submit action.
    await execApp.queryClient.invalidateQueries()
    await flushPromises()
    expect(findButton(document.body, 'Сдать результат')).toBeUndefined()
    expect(findButton(document.body, 'Повторить команду')?.disabled).toBe(false)

    // Replay with the exact same idempotencyKey -> still only 1 attempt!
    findButton(document.body, 'Повторить команду')!.click()
    await flushPromises()
    await nextTick()

    expect(submitKeys).toHaveLength(2)
    expect(submitKeys[1]).toBe(submitKeys[0])
    const submissions = mockCall.mock.calls.filter(([op]) => op === 'tasks.task.submit')
    expect(submissions[1]?.[1]).toEqual(submissions[0]?.[1])
    expect(attempts).toHaveLength(1)
    expect(task.status).toBe('review')
    expect(document.body.querySelector('[data-attempt="1"][data-review-state="pending"]')).not.toBeNull()
    expect(document.body.textContent).toContain('На проверке')

    // Discussion is separated from TaskResult block
    expect(document.body.querySelector('[aria-label="Обсуждение задачи"]')).not.toBeNull()
    expect(document.body.querySelector('[data-testid="task-result"]')).not.toBeNull()
    execApp.wrapper.unmount()
    document.body.innerHTML = ''

    // 3. Owner opens the same task from project-filtered list (/work/tasks?project=PROJECT_1).
    activeRole = 'owner'
    const ownerApp = await mountApp(
      () => h('div', [h(TaskBoard), h(TaskPanel, { id: TASK_1, show: true })]),
      { path: `/work/tasks?project=${PROJECT_1}`, actorId: OWNER_ID, roleId: ROLE_OWNER },
    )

    const projectRow = ownerApp.wrapper.find(`[data-task-id="${TASK_1}"]`)
    expect(projectRow.exists()).toBe(true)
    expect(projectRow.text()).toContain('На проверке')
    expect(projectRow.text()).toContain('Иван Петров')
    expect(projectRow.text()).toContain('Альфа CRM')

    expect(document.body.querySelector(`.details[data-task-id="${TASK_1}"]`)).not.toBeNull()
    expect(document.body.querySelector('[aria-label="Приёмка результата"]')).not.toBeNull()
    expect(document.body.querySelector('[data-attempt="1"][data-review-state="pending"]')).not.toBeNull()
    expect(findButton(document.body, 'Редакция 1')).toBeDefined()

    // Reject requires non-empty reason
    const rejectBtn = findButton(document.body, 'Вернуть на доработку')!
    expect(rejectBtn.disabled).toBe(true)

    const reasonInput = document.body.querySelector('textarea[placeholder="Что доработать?"]') as HTMLTextAreaElement
    reasonInput.value = '   '
    reasonInput.dispatchEvent(new Event('input', { bubbles: true }))
    await nextTick()
    expect(rejectBtn.disabled).toBe(true)
    expect(document.body.textContent).toContain('Укажите причину возврата на доработку.')

    reasonInput.value = 'Уточнить срок поставки'
    reasonInput.dispatchEvent(new Event('input', { bubbles: true }))
    await nextTick()
    expect(rejectBtn.disabled).toBe(false)

    rejectBtn.click()
    await flushPromises()
    await nextTick()

    expect(rejectPayloads).toHaveLength(1)
    expect(rejectPayloads[0]).toMatchObject({
      version: 3,
      attemptNo: 1,
      rejectReason: 'Уточнить срок поставки',
    })
    expect(task.status).toBe('in_progress')
    expect(document.body.querySelector('[data-attempt="1"][data-review-state="returned"]')).not.toBeNull()
    expect(document.body.textContent).toContain('Причина возврата — Уточнить срок поставки')
    ownerApp.wrapper.unmount()
    document.body.innerHTML = ''

    // 4. Executor sees return reason, resubmits attempt #2 with revision V2.
    activeRole = 'executor'
    const execResubmitApp = await mountApp(
      () => h('div', [h(TaskBoard), h(TaskPanel, { id: TASK_1, show: true })]),
      { path: '/work/tasks?role=self', actorId: EXECUTOR_ID, roleId: ROLE_EXECUTOR },
    )
    expect(document.body.textContent).toContain('Причина возврата — Уточнить срок поставки')
    expect(document.body.querySelector('[data-attempt="1"][data-review-state="returned"]')).not.toBeNull()

    findButton(document.body, 'Файлы')!.click()
    await nextTick()
    findButton(document.body, 'Выбрать редакцию')!.click()
    await nextTick()
    const pickV2 = document.body.querySelector(`[data-pick-rev="${REV_2}"]`) as HTMLButtonElement
    pickV2.click()
    await nextTick()
    findButton(document.body, 'Сдать результат')!.click()
    await flushPromises()
    await nextTick()

    expect(attempts).toHaveLength(2)
    expect(task.status).toBe('review')
    expect(document.body.querySelector('[data-attempt="2"][data-review-state="pending"]')).not.toBeNull()
    expect(document.body.querySelector('[data-attempt="1"][data-review-state="returned"]')).not.toBeNull()
    execResubmitApp.wrapper.unmount()
    document.body.innerHTML = ''

    // 5. Owner accepts attempt #2 in project view; status becomes done in both list and panel.
    activeRole = 'owner'
    const ownerAcceptApp = await mountApp(
      () => h('div', [h(TaskBoard), h(TaskPanel, { id: TASK_1, show: true })]),
      { path: `/work/tasks?project=${PROJECT_1}&status=all`, actorId: OWNER_ID, roleId: ROLE_OWNER },
    )
    findButton(document.body, 'Принять')!.click()
    await flushPromises()
    await nextTick()

    expect(acceptPayloads).toHaveLength(1)
    expect(acceptPayloads[0]).toMatchObject({ version: 5, attemptNo: 2 })
    expect(task.status).toBe('done')

    const doneRow = ownerAcceptApp.wrapper.find(`[data-task-id="${TASK_1}"]`)
    expect(doneRow.text()).toContain('Завершена')
    expect(doneRow.text()).toContain('Иван Петров')
    expect(doneRow.text()).toContain('Альфа CRM')

    const finalAttempts = document.body.querySelectorAll('[data-attempt]')
    expect(finalAttempts).toHaveLength(2)
    expect(document.body.querySelector('[data-attempt="2"][data-review-state="accepted"]')).not.toBeNull()
    expect(document.body.querySelector('[data-attempt="1"][data-review-state="returned"]')).not.toBeNull()
    expect(document.body.textContent).toContain('Причина возврата — Уточнить срок поставки')
    ownerAcceptApp.wrapper.unmount()
  })

  it('does not leave TaskPanel busy if workspace refresh fails right after a successful result submission', async () => {
    let failRefresh = false
    mockWorkspace.mockImplementation(async () => {
      if (failRefresh) throw new TypeError('Refresh failed')
      return {
        actor: EXECUTOR_ID,
        company: COMPANY_ID,
        all_projects: true,
        chat_write: true,
        disk_write: true,
        task_submit: true,
        permissions: ['tasks.task.view', 'tasks.task.edit'],
        users: [
          { id: OWNER_ID, name: 'Марина Соколова' },
          { id: EXECUTOR_ID, name: 'Иван Петров' },
        ],
        projects: [],
        tasks: [
          {
            id: TASK_1,
            title: 'Задача с ошибкой обновления',
            description: null,
            project_id: null,
            author_id: OWNER_ID,
            assignee_id: EXECUTOR_ID,
            status: 'in_progress',
            priority: 2,
            version: 2,
            requires_acceptance: true,
            due_at: null,
            created_at: '2026-12-20T08:00:00Z',
            updated_at: null,
          },
        ],
        departments: [],
        roles: [],
        assignments: [],
      }
    })
    mockCall.mockImplementation(async (op: string) => {
      if (op === 'tasks.task.read_source') return { state: 'unavailable' }
      if (op === 'tasks.task.get') {
        return {
          data: {
            id: TASK_1,
            version: 2,
            actions: ['submit'],
            resultFormats: ['text'],
            activeTimer: { task_id: TASK_1, started_at: '2026-12-22T11:00:00Z' },
          },
        }
      }
      if (op === 'tasks.task.result_attempts') return { items: [], nextCursor: null }
      if (op === 'tasks.task.submit') {
        failRefresh = true
        return { data: { id: TASK_1, version: 3, status: 'review', attemptNo: 1, reviewState: 'pending' } }
      }
      throw new Error(`Unexpected op: ${op}`)
    })

    const app = await mountApp(() => h(TaskPanel, { id: TASK_1, show: true }), {
      actorId: EXECUTOR_ID,
      roleId: ROLE_EXECUTOR,
    })

    // Active timer badge is shown right next to status
    expect(document.body.querySelector('[data-active-timer]')).not.toBeNull()

    const textarea = document.body.querySelector('textarea[placeholder="Что выполнено?"]') as HTMLTextAreaElement
    textarea.value = 'Готовый отчёт'
    textarea.dispatchEvent(new Event('input', { bubbles: true }))
    await nextTick()

    findButton(document.body, 'Сдать результат')!.click()
    await flushPromises()
    await nextTick()

    // Panel must remain recoverable (retry button is NOT disabled by stuck resultBusy)
    const retryBtn = findButtonContaining(document.body, 'Проверить снова') ?? findButtonContaining(document.body, 'Повторить')
    expect(retryBtn).toBeDefined()
    expect(retryBtn!.disabled).toBe(false)
    app.wrapper.unmount()
  })

  it('shows inline validation hints for non-HTTPS URL, oversized return reason, confirms cancel of pending attempt, and routes file/document revisions', async () => {
    const confirmSpy = vi.fn(() => true)
    Object.defineProperty(window, 'confirm', { value: confirmSpy, configurable: true, writable: true })
    const transition = vi.fn().mockResolvedValue(undefined)
    const history = vi
      .fn()
      .mockResolvedValueOnce({
        items: [
          {
            attemptNo: 2,
            reviewState: 'pending',
            version: 4,
            result: { files: [{ nodeId: NODE_ID, revisionId: REV_2, revisionKind: 'document' }] },
          },
          {
            attemptNo: 1,
            reviewState: 'returned',
            version: 2,
            result: { files: [{ nodeId: NODE_ID, revisionId: REV_1, revisionKind: 'file' }] },
            reason: 'Нужен финал',
          },
        ],
        nextCursor: 'page-2',
      })
      .mockResolvedValueOnce({
        items: [
          // Duplicate attemptNo 1 must be deduplicated when appending page 2
          { attemptNo: 1, reviewState: 'returned', version: 2, reason: 'Нужен финал' },
        ],
        nextCursor: null,
      })

    const app = await mountApp(() =>
      h(TaskResult, {
        task: {
          id: TASK_1,
          title: 'Проверка',
          description: null,
          project_id: PROJECT_1,
          author_id: OWNER_ID,
          assignee_id: EXECUTOR_ID,
          status: 'review',
          priority: 2,
          version: 4,
          requires_acceptance: true,
          due_at: null,
          created_at: '2026-12-20T08:00:00Z',
          updated_at: null,
        },
        accessScope: 'scope-1',
        disabled: false,
        actions: ['submit', 'reject', 'complete', 'cancel'],
        resultFormats: ['url'],
        history,
        transition,
      }),
    )

    // complete is hidden when requires_acceptance is true
    expect(findButton(app.wrapper.element, 'Завершить')).toBeUndefined()

    // Non-HTTPS URL hint
    const urlInput = app.wrapper.find('input[placeholder="https://"]')
    await urlInput.setValue('http://example.com')
    await nextTick()
    expect(app.wrapper.text()).toContain('начинающуюся с https://')
    expect(findButton(app.wrapper.element, 'Сдать результат')?.disabled).toBe(true)

    // Oversized UTF-8 reason hint (1500 emojis = 6000 bytes > 4096)
    const reasonInput = app.wrapper.find('textarea[placeholder="Что доработать?"]')
    await reasonInput.setValue('🔥'.repeat(1500))
    await nextTick()
    expect(app.wrapper.text()).toContain('4096 байт')
    expect(findButton(app.wrapper.element, 'Вернуть на доработку')?.disabled).toBe(true)

    // Pagination deduplicates duplicate attemptNo
    findButton(app.wrapper.element, 'Предыдущие попытки')!.click()
    await flushPromises()
    expect(app.wrapper.findAll('[data-attempt]')).toHaveLength(2)

    // Clicking document revision routes to /doc/:id?revisionId=...
    const revButtons = app.wrapper.findAll('button').filter((b) => b.text() === 'Редакция 1')
    expect(revButtons).toHaveLength(2)
    await revButtons[0]!.trigger('click')
    await flushPromises()
    expect(app.router.currentRoute.value.path).toBe(`/doc/${NODE_ID}`)
    expect(app.router.currentRoute.value.query.revisionId).toBe(REV_2)

    // Clicking file revision routes to /drive/files?drive=...&node=...&revision=...
    await revButtons[1]!.trigger('click')
    await flushPromises()
    expect(app.router.currentRoute.value.path).toBe('/drive/files')
    expect(app.router.currentRoute.value.query).toEqual({ drive: DRIVE_ID, node: NODE_ID, revision: REV_1 })

    // Cancel with pending attempt prompts confirmation and sends confirmCancelPending: true
    findButton(app.wrapper.element, 'Отменить задачу')!.click()
    await flushPromises()
    expect(confirmSpy).toHaveBeenCalledWith('Отменить задачу и закрыть попытку №2?')
    expect(transition).toHaveBeenCalledWith(
      expect.objectContaining({
        id: TASK_1,
        action: 'cancel',
        body: expect.objectContaining({ version: 4, attemptNo: 2, confirmCancelPending: true }),
      }),
      false,
    )
    app.wrapper.unmount()
  })
})
