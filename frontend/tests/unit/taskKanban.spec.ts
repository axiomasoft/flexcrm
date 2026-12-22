import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import * as v from 'valibot'
import { createCellCall } from '~/core/api/cellTransport'
import { ApiError } from '~/core/contracts/problem.contracts'
import type { Task } from '~/core/contracts/workspace'
import { useSessionStore } from '~/stores/session.store'
import TaskBoard from '~/features/tasks/TaskBoard.vue'
import TaskKanbanBoard from '~/features/tasks/TaskKanbanBoard.vue'
import {
  computeTargetDueDate,
  formatDuePreview,
  fromDatetimeLocalValue,
  groupTasksByDeadline,
  groupTasksByStage,
  resolveDeadlineBucket,
  resolveStageTransition,
  toDatetimeLocalValue,
} from '~/features/tasks/taskKanban'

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
const TASK_OVERDUE = '01941234-dddd-7000-8000-000000000001'
const TASK_TODAY = '01941234-dddd-7000-8000-000000000002'
const TASK_WEEK = '01941234-dddd-7000-8000-000000000003'
const TASK_NEXT_WEEK = '01941234-dddd-7000-8000-000000000004'
const TASK_LATER = '01941234-dddd-7000-8000-000000000005'
const TASK_NO_DATE = '01941234-dddd-7000-8000-000000000006'

// Fixed local Wednesday 2026-12-16 10:00:00 so ISO week buckets are deterministic.
const FIXED_NOW = new Date(2026, 11, 16, 10, 0, 0, 0).getTime()

function localIso(year: number, monthIndex: number, day: number, hour = 15, minute = 0) {
  return new Date(year, monthIndex, day, hour, minute, 0, 0).toISOString()
}

function makeTask(overrides: Partial<Task> & { id: string; title: string }): Task {
  return {
    description: null,
    project_id: PROJECT_1,
    author_id: ACTOR_ID,
    assignee_id: ASSIGNEE_ID,
    status: 'open',
    priority: 2,
    version: 1,
    requires_acceptance: false,
    due_at: null,
    created_at: localIso(2026, 11, 1, 9, 0),
    updated_at: null,
    ...overrides,
  }
}

function makeFixtureTasks(): Task[] {
  return [
    makeTask({
      id: TASK_OVERDUE,
      title: 'Просроченная задача',
      status: 'in_progress',
      priority: 3,
      due_at: localIso(2026, 11, 14, 12, 0),
    }),
    makeTask({
      id: TASK_TODAY,
      title: 'Задача на сегодня',
      status: 'open',
      due_at: localIso(2026, 11, 16, 18, 0),
    }),
    makeTask({
      id: TASK_WEEK,
      title: 'Задача на этой неделе',
      status: 'waiting',
      due_at: localIso(2026, 11, 19, 14, 0),
    }),
    makeTask({
      id: TASK_NEXT_WEEK,
      title: 'Задача на следующей неделе',
      status: 'review',
      requires_acceptance: true,
      due_at: localIso(2026, 11, 22, 16, 0),
    }),
    makeTask({
      id: TASK_LATER,
      title: 'Дальняя задача',
      status: 'open',
      due_at: localIso(2027, 0, 10, 12, 0),
    }),
    makeTask({
      id: TASK_NO_DATE,
      title: 'Задача без срока',
      status: 'open',
      project_id: null,
      due_at: null,
    }),
  ]
}

function makeWorkspaceResponse(tasks = makeFixtureTasks(), overrides: Record<string, unknown> = {}) {
  return {
    actor: ACTOR_ID,
    company: COMPANY_ID,
    all_projects: true,
    chat_write: true,
    disk_write: true,
    task_submit: true,
    permissions: ['tasks.task.view', 'tasks.task.create', 'tasks.task.edit', 'tasks.task.transition'],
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
    ],
    tasks,
    counts: { open: tasks.length, late: 1, done: 0, all: tasks.length },
    total: tasks.length,
    size: 50,
    departments: [],
    roles: [],
    assignments: [],
    ...overrides,
  }
}

function wrapInProviders(renderFn: () => ReturnType<typeof h>) {
  return defineComponent({
    setup() {
      return () =>
        h(NConfigProvider, null, {
          default: () =>
            h(NMessageProvider, null, {
              default: () => h('div', { class: 'fx-shell__workspace' }, [renderFn()]),
            }),
        })
    },
  })
}

async function mountKanban(props: Partial<InstanceType<typeof TaskKanbanBoard>['$props']> = {}) {
  const wrapper = mount(
    wrapInProviders(() =>
      h(TaskKanbanBoard, {
        mode: 'kanban',
        tasks: makeFixtureTasks(),
        now: FIXED_NOW,
        canCreate: true,
        canMove: true,
        name: (id: string) => (id === ACTOR_ID ? 'Марина Соколова' : 'Иван Петров'),
        projectTitle: (id: string | null) => (id === PROJECT_1 ? 'Альфа CRM' : 'Без проекта'),
        ...props,
      }),
    ),
    {
      attachTo: document.body,
      global: { plugins: [vaporInteropPlugin] },
    },
  )
  await flushPromises()
  await nextTick()
  return wrapper
}

async function mountTaskBoard(
  initialPath = '/work/tasks',
  extraProps: Record<string, unknown> = {},
) {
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
    routes: [{ path: '/work/tasks', component: defineComponent({ render: () => h('div') }) }],
  })
  await router.push(initialPath)
  await router.isReady()

  const wrapper = mount(
    wrapInProviders(() => h(TaskBoard, extraProps)),
    {
      attachTo: document.body,
      global: {
        plugins: [pinia, router, [VueQueryPlugin, { queryClient }], vaporInteropPlugin],
        stubs: { TaskForm: true },
      },
    },
  )
  await flushPromises()
  await nextTick()
  return { wrapper, router, session, queryClient }
}

function createFakeDragEvent(taskId?: string) {
  const store = new Map<string, string>()
  if (taskId) store.set('text/plain', taskId)
  return {
    preventDefault: vi.fn(),
    dataTransfer: {
      effectAllowed: 'move',
      dropEffect: 'move',
      setData: (k: string, val: string) => store.set(k, val),
      getData: (k: string) => store.get(k) ?? '',
    },
  }
}

describe('UI-17 · taskKanban helpers', () => {
  it('groups tasks strictly by deadline and keeps undated tasks in no_date', () => {
    const tasks = makeFixtureTasks()
    const groups = groupTasksByDeadline(tasks, FIXED_NOW)
    const byId = Object.fromEntries(groups.map((g) => [g.id, g.tasks.map((t) => t.id)]))

    expect(byId.overdue).toEqual([TASK_OVERDUE])
    expect(byId.today).toEqual([TASK_TODAY])
    expect(byId.week).toEqual([TASK_WEEK])
    expect(byId.next_week).toEqual([TASK_NEXT_WEEK])
    expect(byId.later).toEqual([TASK_LATER])
    expect(byId.no_date).toEqual([TASK_NO_DATE])
    expect(groups.find((g) => g.id === 'overdue')?.canDropTarget).toBe(false)
    expect(groups.find((g) => g.id === 'no_date')?.canDropTarget).toBe(true)

    // Closed task with past due date is NOT overdue
    const closedPast = makeTask({
      id: 'closed-past',
      title: 'Закрыта',
      status: 'done',
      due_at: localIso(2026, 11, 10, 12, 0),
    })
    expect(resolveDeadlineBucket(closedPast, FIXED_NOW)).toBe('closed_past')
    expect(groupTasksByDeadline([closedPast], FIXED_NOW).find(col => col.id === 'closed_past'))
      .toMatchObject({ canDropTarget: false, tasks: [closedPast] })
  })

  it('only offers targets whose dates round-trip, including Sunday and the last minute of a day', () => {
    const sunday = new Date(2026, 11, 20, 10).getTime()
    expect(computeTargetDueDate('week', sunday)).toBeUndefined()
    for (const now of [FIXED_NOW, sunday, new Date(2026, 11, 20, 23, 59, 30).getTime()]) {
      for (const column of groupTasksByDeadline([], now)) {
        const due_at = computeTargetDueDate(column.id, now)
        expect(column.canDropTarget).toBe(due_at !== undefined)
        expect(column.canQuickAdd).toBe(column.canDropTarget)
        if (due_at !== undefined) {
          expect(resolveDeadlineBucket(makeTask({ id: 't', title: 'Тест', due_at }), now)).toBe(column.id)
        }
      }
    }
  })

  it('groups tasks strictly by stage with optional WIP limits', () => {
    const tasks = makeFixtureTasks()
    const groups = groupTasksByStage(tasks, { open: 3, in_progress: 1 })
    const byId = Object.fromEntries(groups.map((g) => [g.id, g]))

    expect(byId.open?.tasks.map((t) => t.id)).toEqual([TASK_TODAY, TASK_LATER, TASK_NO_DATE])
    expect(byId.open?.wipLimit).toBe(3)
    expect(byId.open?.wipExceeded).toBe(true)
    expect(byId.in_progress?.wipLimit).toBe(1)
    expect(byId.in_progress?.wipExceeded).toBe(true)
    expect(byId.waiting?.wipLimit).toBeNull()
    expect(byId.waiting?.wipExceeded).toBe(false)
    expect(byId.cancelled).toBeUndefined()

    const withCancelled = [...tasks, makeTask({ id: 'c1', title: 'Отменённая', status: 'cancelled' })]
    expect(groupTasksByStage(withCancelled).some((g) => g.id === 'cancelled')).toBe(true)
  })

  it('resolves valid stage transitions and rejects transitions requiring panel input', () => {
    const open = makeTask({ id: '1', title: 'Open', status: 'open' })
    const active = makeTask({ id: '2', title: 'Active', status: 'in_progress' })
    const waiting = makeTask({ id: '3', title: 'Wait', status: 'waiting' })
    const review = makeTask({ id: '4', title: 'Review', status: 'review', requires_acceptance: true })
    const done = makeTask({ id: '5', title: 'Done', status: 'done' })

    expect(resolveStageTransition(open, 'in_progress')).toEqual({ kind: 'action', action: 'start' })
    expect(resolveStageTransition(active, 'waiting')).toEqual({ kind: 'action', action: 'pause' })
    expect(resolveStageTransition(waiting, 'in_progress')).toEqual({ kind: 'action', action: 'resume' })
    expect(resolveStageTransition(active, 'done')).toEqual({ kind: 'action', action: 'complete' })
    expect(resolveStageTransition({ ...active, requires_acceptance: true }, 'done').kind).toBe('requires_panel')
    expect(resolveStageTransition(active, 'review').kind).toBe('requires_panel')
    expect(resolveStageTransition(review, 'done')).toEqual({ kind: 'action', action: 'accept' })
    expect(resolveStageTransition(review, 'in_progress').kind).toBe('requires_panel')
    expect(resolveStageTransition(review, 'cancelled').kind).toBe('requires_panel')
    expect(resolveStageTransition(open, 'done').kind).toBe('unsupported')
    expect(resolveStageTransition(done, 'open').kind).toBe('unsupported')
    expect(resolveStageTransition(open, 'open')).toEqual({ kind: 'noop' })
  })

  it('computes and formats target due dates cleanly', () => {
    expect(computeTargetDueDate('overdue', FIXED_NOW)).toBeUndefined()
    expect(computeTargetDueDate('no_date', FIXED_NOW)).toBeNull()
    const todayTarget = computeTargetDueDate('today', FIXED_NOW)
    expect(typeof todayTarget).toBe('string')
    expect(formatDuePreview(null)).toBe('Без срока')
    expect(formatDuePreview(todayTarget!)).not.toBe('Без срока')

    const local = toDatetimeLocalValue(todayTarget!)
    expect(local).toMatch(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/)
    expect(typeof fromDatetimeLocalValue(local)).toBe('string')
    expect(fromDatetimeLocalValue('')).toBeNull()
    expect(fromDatetimeLocalValue('not-a-date')).toBeUndefined()
  })
})

describe('UI-17 · TaskKanbanBoard interactions', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  afterEach(() => {
    document.body.innerHTML = ''
  })

  it('starts an overdue move with the target date and refuses past custom dates', async () => {
    const onReschedule = vi.fn()
    const wrapper = await mountKanban({ mode: 'deadlines', onReschedule })
    await wrapper.get(`[data-move-trigger="${TASK_OVERDUE}"]`).trigger('click')
    const due = computeTargetDueDate('today', FIXED_NOW)!
    const input = wrapper.get<HTMLInputElement>('[data-move-date-input]')
    expect(wrapper.get<HTMLSelectElement>('[data-move-select]').element.value).toBe('today')
    expect(input.element.value).toBe(toDatetimeLocalValue(due))
    expect(wrapper.get('[data-move-date-preview] strong').text()).toBe(formatDuePreview(due))
    await input.setValue('2026-12-01T10:00')
    expect(wrapper.get('[data-confirm-move]').attributes('disabled')).toBeDefined()
    await input.setValue(toDatetimeLocalValue(due))
    await wrapper.get('[data-confirm-move]').trigger('click')
    expect(onReschedule).toHaveBeenCalledWith(expect.objectContaining({ targetBucket: 'today', newDueAt: due }))
    wrapper.unmount()
  })

  it('only offers stage creation in the supported initial column', async () => {
    const wrapper = await mountKanban()
    expect(wrapper.findAll('[data-quick-add]').map(button => button.attributes('data-quick-add'))).toEqual(['open'])
    await wrapper.get('[data-quick-add="open"]').trigger('click')
    expect(wrapper.getComponent(TaskKanbanBoard).emitted('quickCreate')).toEqual([[{ status: 'open' }]])
    wrapper.unmount()
  })

  it('supports drag-and-drop and Alt+Arrow keyboard move between stages in kanban mode', async () => {
    const onMoveStage = vi.fn().mockResolvedValue(undefined)
    const wrapper = await mountKanban({
      mode: 'kanban',
      wipLimits: { open: 3, in_progress: 2 },
      onMoveStage,
    })

    // Column counters and WIP limit
    expect(wrapper.get('[data-column-count="open"]').text()).toBe('3 / 3')
    expect(wrapper.get('[data-column-count="open"]').attributes('data-wip-exceeded')).toBe('true')
    expect(wrapper.get('[data-column-count="in_progress"]').text()).toBe('1 / 2')
    expect(wrapper.get('[data-column-count="waiting"]').text()).toBe('1')

    // Drag TASK_TODAY from open -> in_progress
    const card = wrapper.get(`[data-task-card="${TASK_TODAY}"]`)
    const targetCol = wrapper.get('[data-task-column="in_progress"]')
    const dragEvent = createFakeDragEvent(TASK_TODAY)
    await card.trigger('dragstart', dragEvent)
    await targetCol.trigger('dragover', dragEvent)
    expect(targetCol.attributes('data-drop-active')).toBe('true')
    await targetCol.trigger('drop', dragEvent)
    await flushPromises()

    expect(onMoveStage).toHaveBeenCalledTimes(1)
    expect(onMoveStage.mock.calls[0]?.[0]).toMatchObject({
      action: 'start',
      fromStatus: 'open',
      targetStatus: 'in_progress',
      method: 'mouse',
    })

    // Keyboard Alt+ArrowRight moves waiting TASK_WEEK -> review (requires_panel -> notice, no fake save)
    const waitCard = wrapper.get(`[data-task-card="${TASK_WEEK}"]`)
    await waitCard.trigger('keydown', { key: 'ArrowLeft', altKey: true })
    await flushPromises()

    expect(onMoveStage).toHaveBeenCalledTimes(2)
    expect(onMoveStage.mock.calls[1]?.[0]).toMatchObject({
      action: 'resume',
      fromStatus: 'waiting',
      targetStatus: 'in_progress',
      method: 'keyboard',
    })

    // Alt+ArrowRight on TASK_WEEK (waiting -> review) fails closed as unsupported
    onMoveStage.mockClear()
    await waitCard.trigger('keydown', { key: 'ArrowRight', altKey: true })
    await flushPromises()
    expect(onMoveStage).not.toHaveBeenCalled()
    expect(wrapper.get('[data-move-notice]').text()).toContain('недоступен')

    // Alt+ArrowRight on TASK_OVERDUE (in_progress -> waiting) works via pause
    const activeCard = wrapper.get(`[data-task-card="${TASK_OVERDUE}"]`)
    await activeCard.trigger('keydown', { key: 'ArrowRight', altKey: true })
    await flushPromises()
    expect(onMoveStage).toHaveBeenCalledTimes(1)
    expect(onMoveStage.mock.calls[0]?.[0]).toMatchObject({
      action: 'pause',
      fromStatus: 'in_progress',
      targetStatus: 'waiting',
      method: 'keyboard',
    })

    // Menu move from in_progress -> review requires task card panel (result submission)
    onMoveStage.mockClear()
    await wrapper.get(`[data-move-trigger="${TASK_OVERDUE}"]`).trigger('click')
    await nextTick()
    await wrapper.get('[data-move-select]').setValue('review')
    await wrapper.get('[data-confirm-move]').trigger('click')
    await flushPromises()
    expect(onMoveStage).not.toHaveBeenCalled()
    expect(wrapper.get('[data-move-notice]').text()).toContain('карточку задачи')

    wrapper.unmount()
  })

  it('previews new deadline on drop, allows cancel without mutation, and commits on confirm', async () => {
    const onReschedule = vi.fn().mockResolvedValue(undefined)
    const wrapper = await mountKanban({ mode: 'deadlines', onReschedule })

    const card = wrapper.get(`[data-task-card="${TASK_NO_DATE}"]`)
    const todayCol = wrapper.get('[data-task-column="today"]')
    const dragEvent = createFakeDragEvent(TASK_NO_DATE)

    // Drop opens preview dialog instead of immediately mutating
    await card.trigger('dragstart', dragEvent)
    await todayCol.trigger('drop', dragEvent)
    await flushPromises()

    expect(onReschedule).not.toHaveBeenCalled()
    const preview = wrapper.get('[data-deadline-preview]')
    expect(preview.text()).toContain('Без срока')
    expect(preview.text()).toContain('→')

    // Cancel restores focus to the card and sends zero requests
    await wrapper.get('[data-cancel-deadline-move]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-deadline-preview]').exists()).toBe(false)
    expect(onReschedule).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(card.element)

    // Drop again and confirm -> commits reschedule
    await card.trigger('dragstart', dragEvent)
    await todayCol.trigger('drop', dragEvent)
    await flushPromises()
    await wrapper.get('[data-confirm-deadline-move]').trigger('click')
    await flushPromises()

    expect(onReschedule).toHaveBeenCalledTimes(1)
    expect(onReschedule.mock.calls[0]?.[0]).toMatchObject({
      fromBucket: 'no_date',
      targetBucket: 'today',
      method: 'mouse',
    })
    expect(onReschedule.mock.calls[0]?.[0].newDueAt).toBeTruthy()

    // Dropping into overdue is blocked with notice
    onReschedule.mockClear()
    const overdueCol = wrapper.get('[data-task-column="overdue"]')
    await card.trigger('dragstart', dragEvent)
    await overdueCol.trigger('drop', dragEvent)
    await flushPromises()
    expect(onReschedule).not.toHaveBeenCalled()
    expect(wrapper.get('[data-move-notice]').text()).toContain('Просрочено')

    wrapper.unmount()
  })

  it('supports non-mouse move menu for stage and deadline changes and Escape cancel', async () => {
    const onMoveStage = vi.fn().mockResolvedValue(undefined)
    const kanban = await mountKanban({ mode: 'kanban', onMoveStage })

    const trigger = kanban.get(`[data-move-trigger="${TASK_TODAY}"]`)
    await trigger.trigger('click')
    await nextTick()
    expect(kanban.find('[data-move-menu]').exists()).toBe(true)

    // Escape closes menu and restores focus to trigger
    await kanban.get('[data-move-menu]').trigger('keydown', { key: 'Escape' })
    await nextTick()
    expect(kanban.find('[data-move-menu]').exists()).toBe(false)
    expect(document.activeElement).toBe(trigger.element)

    // Open menu again, pick in_progress and apply
    await trigger.trigger('click')
    await nextTick()
    await kanban.get('[data-move-select]').setValue('in_progress')
    await kanban.get('[data-confirm-move]').trigger('click')
    await flushPromises()

    expect(onMoveStage).toHaveBeenCalledTimes(1)
    expect(onMoveStage.mock.calls[0]?.[0]).toMatchObject({
      action: 'start',
      targetStatus: 'in_progress',
      method: 'menu',
    })
    kanban.unmount()

    // Deadlines menu: change to no_date with live preview
    const onReschedule = vi.fn().mockResolvedValue(undefined)
    const deadlines = await mountKanban({ mode: 'deadlines', onReschedule })
    await deadlines.get(`[data-move-trigger="${TASK_TODAY}"]`).trigger('click')
    await nextTick()

    await deadlines.get('[data-move-select]').setValue('no_date')
    await nextTick()
    expect(deadlines.get('[data-move-date-preview]').text()).toContain('Без срока')

    await deadlines.get('[data-confirm-move]').trigger('click')
    await flushPromises()
    expect(onReschedule).toHaveBeenCalledTimes(1)
    expect(onReschedule.mock.calls[0]?.[0]).toMatchObject({
      fromBucket: 'today',
      targetBucket: 'no_date',
      newDueAt: null,
      method: 'menu',
    })
    deadlines.unmount()
  })

  it('rolls back stage, date, order and restores focus on 409 conflict', async () => {
    const conflictError = new ApiError({
      status: 409,
      type: 'about:blank',
      title: 'Conflict',
      error_code: 'version_conflict',
    })
    let rejectMove!: (err: unknown) => void
    const onMoveStage = vi.fn(
      () => new Promise<void>((_resolve, reject) => { rejectMove = reject }),
    )
    const onReload = vi.fn().mockResolvedValue(undefined)

    const wrapper = await mountKanban({ mode: 'kanban', onMoveStage, onReload })

    // Trigger optimistic move TASK_TODAY: open -> in_progress
    const card = wrapper.get(`[data-task-card="${TASK_TODAY}"]`)
    await card.trigger('keydown', { key: 'ArrowRight', altKey: true })
    await nextTick()

    // Optimistically moved to in_progress
    expect(wrapper.get('[data-task-column="in_progress"]').find(`[data-task-card="${TASK_TODAY}"]`).exists()).toBe(true)

    // Server responds with 409 conflict
    rejectMove(conflictError)
    await flushPromises()
    await nextTick()

    // Rolled back to open in original position, alert shown, reload called, focus restored
    expect(wrapper.get('[data-task-column="open"]').find(`[data-task-card="${TASK_TODAY}"]`).exists()).toBe(true)
    expect(wrapper.get('[data-move-error]').text()).toContain('изменилась')
    expect(onReload).toHaveBeenCalledTimes(1)
    expect(document.activeElement).toBe(wrapper.get(`[data-task-card="${TASK_TODAY}"]`).element)

    wrapper.unmount()

    // Reschedule 409 conflict rollback
    const onReschedule = vi.fn().mockRejectedValue(conflictError)
    const onReload2 = vi.fn().mockResolvedValue(undefined)
    const deadlines = await mountKanban({ mode: 'deadlines', onReschedule, onReload: onReload2 })
    const noDateCard = deadlines.get(`[data-task-card="${TASK_NO_DATE}"]`)
    await noDateCard.trigger('keydown', { key: 'ArrowLeft', altKey: true })
    await flushPromises()
    await deadlines.get('[data-confirm-deadline-move]').trigger('click')
    await flushPromises()
    await nextTick()

    expect(deadlines.get('[data-task-column="no_date"]').find(`[data-task-card="${TASK_NO_DATE}"]`).exists()).toBe(true)
    expect(deadlines.get('[data-move-error]').text()).toContain('изменилась')
    expect(onReload2).toHaveBeenCalledTimes(1)
    expect(document.activeElement).toBe(deadlines.get(`[data-task-card="${TASK_NO_DATE}"]`).element)

    deadlines.unmount()
  })

  it('switches mobile columns by header tap and horizontal swipe', async () => {
    const wrapper = await mountKanban({ mode: 'deadlines' })

    // Tap "Без срока" header tab
    await wrapper.get('[data-mobile-col="no_date"]').trigger('click')
    expect(wrapper.get('[data-task-column="no_date"]').classes()).toContain('is-mobile-active')

    // Swipe right -> moves to previous column ("later")
    const scroller = wrapper.get('.kanban-columns')
    await scroller.trigger('touchstart', { changedTouches: [{ clientX: 40, clientY: 100 }] })
    await scroller.trigger('touchend', { changedTouches: [{ clientX: 180, clientY: 100 }] })
    expect(wrapper.get('[data-task-column="later"]').classes()).toContain('is-mobile-active')

    // Swipe left -> returns to "no_date"
    await scroller.trigger('touchstart', { changedTouches: [{ clientX: 200, clientY: 100 }] })
    await scroller.trigger('touchend', { changedTouches: [{ clientX: 60, clientY: 100 }] })
    expect(wrapper.get('[data-task-column="no_date"]').classes()).toContain('is-mobile-active')

    // Quick-add inside "today" column emits dueAt timestamp
    const onQuickCreate = vi.fn()
    const wrapper2 = await mountKanban({ mode: 'deadlines', onQuickCreate })
    await wrapper2.get('[data-quick-add="today"]').trigger('click')
    expect(onQuickCreate).toHaveBeenCalledTimes(1)
    expect(typeof onQuickCreate.mock.calls[0]?.[0].dueAt).toBe('number')

    wrapper.unmount()
    wrapper2.unmount()
  })
})

describe('UI-17 · TaskBoard view switcher integration', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    mockWorkspace.mockResolvedValue(makeWorkspaceResponse())
  })

  afterEach(() => {
    document.body.innerHTML = ''
  })

  it('switches between list, deadlines and kanban views while preserving status and due_at', async () => {
    const { wrapper, router } = await mountTaskBoard('/work/tasks')
    expect(wrapper.find('.tasks-table').exists()).toBe(true)

    // Switch to Deadlines
    await wrapper.get('[data-view-id="deadlines"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query.view).toBe('deadlines')
    expect(wrapper.find('[data-grouping-mode="deadlines"]').exists()).toBe(true)
    expect(wrapper.get('[data-task-column="no_date"]').text()).toContain('Задача без срока')

    // Switch to Kanban
    await wrapper.get('[data-view-id="kanban"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query.view).toBe('kanban')
    expect(wrapper.find('[data-grouping-mode="kanban"]').exists()).toBe(true)
    expect(wrapper.get('[data-task-column="open"]').text()).toContain('Задача на сегодня')
    expect(wrapper.get('[data-task-column="in_progress"]').text()).toContain('Просроченная задача')

    // Switch back to List -> verify table rows intact
    await wrapper.get('[data-view-id="list"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query.view).toBeUndefined()
    expect(wrapper.find('.tasks-table').exists()).toBe(true)
    expect(wrapper.findAll('.task-row')).toHaveLength(6)

    wrapper.unmount()
  })

  it('executes real stage move via cell API and rolls back on 409 conflict', async () => {
    mockCall
      .mockResolvedValueOnce({ data: { id: TASK_TODAY, version: 3, actions: ['start'] } })
      .mockRejectedValueOnce(new ApiError({ status: 409, type: 'about:blank', title: 'Conflict' }))

    const { wrapper } = await mountTaskBoard('/work/tasks?view=kanban')
    const card = wrapper.get(`[data-task-card="${TASK_TODAY}"]`)
    await card.trigger('keydown', { key: 'ArrowRight', altKey: true })
    await flushPromises()
    await nextTick()

    expect(mockCall).toHaveBeenNthCalledWith(
      1,
      'tasks.task.get',
      { id: TASK_TODAY },
      expect.anything(),
    )
    expect(mockCall).toHaveBeenNthCalledWith(
      2,
      'tasks.task.start',
      { id: TASK_TODAY, version: 3 },
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    )
    expect(wrapper.get('[data-move-error]').text()).toContain('изменилась')
    expect(wrapper.get('[data-task-column="open"]').find(`[data-task-card="${TASK_TODAY}"]`).exists()).toBe(true)

    wrapper.unmount()
  })

  it('PATCHes and clears due_at on /work/tasks with the visible version and refreshes the list', async () => {
    const task = makeFixtureTasks().find(row => row.id === TASK_NO_DATE)!
    mockWorkspace.mockImplementation(async () => makeWorkspaceResponse([{ ...task }]))
    const requests: unknown[] = []
    mockCall.mockImplementation(createCellCall(async (path, init) => {
      if (init.method === 'GET') {
        return v.parse(init.schema, { data: {
          items: [{ ...task, planned_start_at: null, estimated_seconds: null }],
          dependencies: [], next_cursor: null,
        } })
      }
      requests.push({ path, method: init.method, key: init.idempotent, body: init.body })
      const body = v.parse(v.object({ due_at: v.nullable(v.string()) }), init.body)
      task.due_at = body.due_at
      task.version++
      return v.parse(init.schema, { data: { id: task.id, version: task.version } })
    }))
    const { wrapper, session, queryClient } = await mountTaskBoard('/work/tasks?view=deadlines')
    const panelKey = [...session.queryScope, 'workspace', 'task', { view: 'task', id: task.id }]
    for (const [index, bucket] of ['later', 'no_date'].entries()) {
      queryClient.setQueryData(panelKey, makeWorkspaceResponse([{ ...task }]))
      await wrapper.get(`[data-move-trigger="${task.id}"]`).trigger('click')
      await wrapper.get('[data-move-select]').setValue(bucket)
      await wrapper.get('[data-confirm-move]').trigger('click')
      await flushPromises()
      expect(requests[index]).toEqual({
        path: `/api/v1/tasks/tasks/${task.id}`, method: 'PATCH', key: expect.any(String),
        body: { version: index + 1, due_at: index ? null : expect.any(String) },
      })
      expect(wrapper.find(`[data-task-column="${bucket}"] [data-task-card="${task.id}"]`).exists()).toBe(true)
      await wrapper.get('[data-view-id="list"]').trigger('click')
      await flushPromises()
      expect(wrapper.get('.task-row .col-due').text().includes('Без срока')).toBe(!!index)
      expect(queryClient.getQueryState(panelKey)?.isInvalidated).toBe(true)
      await wrapper.get('[data-view-id="gantt"]').trigger('click')
      await flushPromises()
      expect(wrapper.find('[data-testid="task-gantt-window-notice"]').exists()).toBe(false)
      expect(wrapper.find(`[data-gantt-due-pin="${task.id}"]`).exists()).toBe(!index)
      await wrapper.get('[data-view-id="deadlines"]').trigger('click')
      await flushPromises()
    }
    wrapper.unmount()
  })

  it('accepts a pending attempt through the registered cell transport without a false 409', async () => {
    const task = makeFixtureTasks().find(row => row.id === TASK_NEXT_WEEK)!
    mockWorkspace.mockImplementation(async () => makeWorkspaceResponse([{ ...task }]))
    const bodies: unknown[] = []
    mockCall.mockImplementation(createCellCall(async (path, init) => {
      if (path.endsWith('/result-attempts')) {
        return v.parse(init.schema, {
          items: [{ attemptNo: 3, version: 1, reviewState: 'pending' }], nextCursor: null,
        })
      }
      if (path.endsWith('/accept')) {
        bodies.push(init.body)
        task.status = 'done'
        return v.parse(init.schema, {
          data: { id: task.id, version: 2, status: 'done', attemptNo: 3, reviewState: 'accepted' },
        })
      }
      return v.parse(init.schema, { data: { id: task.id, version: 1, actions: ['accept'] } })
    }))
    const { wrapper } = await mountTaskBoard('/work/tasks?view=kanban&status=all')
    await wrapper.get(`[data-task-card="${task.id}"]`).trigger('keydown', { key: 'ArrowRight', altKey: true })
    await flushPromises()
    expect(bodies).toEqual([{ version: 1, attemptNo: 3 }])
    expect(wrapper.find('[data-move-error]').exists()).toBe(false)
    expect(wrapper.find(`[data-task-column="done"] [data-task-card="${task.id}"]`).exists()).toBe(true)
    wrapper.unmount()
  })

  it('fails closed honestly when rescheduling without server handler and restores card', async () => {
    mockCall.mockRejectedValueOnce(new ApiError({
      status: 501, type: 'about:blank', title: 'Перенос срока не подключён к серверу.',
    }))
    const { wrapper } = await mountTaskBoard('/work/tasks?view=deadlines')
    const card = wrapper.get(`[data-task-card="${TASK_NO_DATE}"]`)
    await card.trigger('keydown', { key: 'ArrowLeft', altKey: true })
    await flushPromises()
    await wrapper.get('[data-confirm-deadline-move]').trigger('click')
    await flushPromises()
    await nextTick()

    expect(wrapper.get('[data-move-error]').text()).toContain('не подключён')
    expect(wrapper.get('[data-task-column="no_date"]').find(`[data-task-card="${TASK_NO_DATE}"]`).exists()).toBe(true)
    expect(document.activeElement).toBe(wrapper.get(`[data-task-card="${TASK_NO_DATE}"]`).element)

    wrapper.unmount()
  })
})
