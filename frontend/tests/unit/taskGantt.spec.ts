import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '~/core/contracts/problem.contracts'
import type { Task } from '~/core/contracts/workspace'
import { useSessionStore } from '~/stores/session.store'
import TaskBoard from '~/features/tasks/TaskBoard.vue'
import { FxSelect } from '~/components/ui/controls'
import TaskGantt from '~/features/tasks/TaskGantt.vue'
import {
  buildChronologyRows,
  computeBarGeometry,
  computeDependencyLines,
  computePreviewDeltas,
  computeTimelineBounds,
  DAY_MS,
  describeGanttError,
  findDependencyCycle,
  formatDeltaLabel,
  fromDatetimeLocalInput,
  getScaleConfig,
  toDatetimeLocalInput,
  pixelDeltaToShiftMs,
  type GanttDependencyEdge,
  type GanttTaskRow,
  type ScheduleImpact,
} from '~/features/tasks/taskGantt'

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
const ROLE_ID = '01941234-bbbb-7000-8000-000000000020'
const ACTOR_ID = '01941234-aaaa-7000-8000-000000000001'
const PROJECT_1 = '01941234-cccc-7000-8000-000000000001'
const TASK_A = '01941234-dddd-7000-8000-000000000001'
const TASK_B = '01941234-dddd-7000-8000-000000000002'
const DEP_AB = '01941234-eeee-7000-8000-000000000001'
const DEP_BA = '01941234-eeee-7000-8000-000000000002'

const FIXED_TODAY = '2026-12-21T09:00:00Z'

function makeGanttTasks(): GanttTaskRow[] {
  return [
    {
      id: TASK_A,
      title: 'Проектирование API',
      status: 'in_progress',
      planned_start_at: '2026-12-21T06:00:00Z',
      estimated_seconds: 14400, // 4h
      due_at: '2026-12-30T15:00:00Z',
      version: 1,
      has_hidden_predecessor: false,
    },
    {
      id: TASK_B,
      title: 'Разработка клиента',
      status: 'open',
      planned_start_at: '2026-12-22T06:00:00Z',
      estimated_seconds: 28800, // 8h
      due_at: '2027-01-05T15:00:00Z',
      version: 2,
      has_hidden_predecessor: false,
    },
  ]
}

function makeDeps(): GanttDependencyEdge[] {
  return [
    {
      id: DEP_AB,
      predecessor_task_id: TASK_A,
      successor_task_id: TASK_B,
      dependency_type: 'FS',
      lag_minutes: 60,
    },
  ]
}

function makeWorkspaceTask(overrides: Partial<Task> & { id: string; title: string }): Task {
  return {
    description: null,
    project_id: PROJECT_1,
    author_id: ACTOR_ID,
    assignee_id: ACTOR_ID,
    status: 'open',
    priority: 2,
    version: 1,
    requires_acceptance: false,
    due_at: '2026-12-30T15:00:00Z',
    created_at: '2026-12-20T09:00:00Z',
    updated_at: null,
    ...overrides,
  }
}

function makePreviewResponse(impacts?: ScheduleImpact[], versions?: Record<string, number>) {
  return {
    data: {
      impacts: impacts ?? [
        {
          task_id: TASK_A,
          previous_planned_start_at: '2026-12-21T06:00:00Z',
          planned_start_at: '2026-12-23T06:00:00Z',
          planned_end_at: '2026-12-23T10:00:00Z',
          previous_estimated_seconds: 14400,
          estimated_seconds: 14400,
          due_at: '2026-12-30T15:00:00Z',
          version: 1,
        },
        {
          task_id: TASK_B,
          previous_planned_start_at: '2026-12-22T06:00:00Z',
          planned_start_at: '2026-12-23T11:00:00Z',
          planned_end_at: '2026-12-24T10:00:00Z',
          previous_estimated_seconds: 28800,
          estimated_seconds: 28800,
          due_at: '2027-01-05T15:00:00Z',
          version: 2,
        },
      ],
      planToken: 'pt1.payload.signature',
      versions: versions ?? { [TASK_A]: 1, [TASK_B]: 2 },
      zone: 'Europe/Moscow',
    },
  }
}

function setupSession() {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.activeCompanyId = COMPANY_ID
  session.activeRoleId = ROLE_ID
  return pinia
}

async function mountGantt(props: Record<string, unknown> = {}) {
  const pinia = setupSession()
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  const Host = defineComponent({
    setup() {
      return () =>
        h(NConfigProvider, null, () =>
          h(NMessageProvider, null, () =>
            h(TaskGantt, {
              projectId: PROJECT_1,
              zone: 'Europe/Moscow',
              todayIso: FIXED_TODAY,
              items: makeGanttTasks(),
              dependencies: makeDeps(),
              ...props,
            }),
          ),
        )
    },
  })
  const wrapper = mount(Host, {
    global: {
      plugins: [vaporInteropPlugin, pinia, [VueQueryPlugin, { queryClient }]],
    },
    attachTo: document.body,
  })
  await flushPromises()
  await nextTick()
  return wrapper
}

describe('taskGantt helpers', () => {
  it('round-trips the selected working zone independently of the browser zone', () => {
    const iso = '2026-12-21T06:00:00.000Z'
    for (const [zone, hour] of [['Europe/Moscow', '09'], ['Europe/Astrakhan', '10'], ['UTC', '06']] as const) {
      const wall = `2026-12-21T${hour}:00`
      expect(toDatetimeLocalInput(iso, zone)).toBe(wall)
      expect(fromDatetimeLocalInput(wall, zone)).toBe(iso)
    }
  })

  it('detects self-loops and multi-node cycles while allowing acyclic graphs', () => {
    const tasks = makeGanttTasks()
    expect(findDependencyCycle(makeDeps(), tasks)).toBeNull()

    const selfCycle: GanttDependencyEdge[] = [
      { id: 'self', predecessor_task_id: TASK_A, successor_task_id: TASK_A, dependency_type: 'FS', lag_minutes: 0 },
    ]
    const selfRes = findDependencyCycle(selfCycle, tasks)
    expect(selfRes).not.toBeNull()
    expect(selfRes?.edgeIds).toEqual(['self'])
    expect(selfRes?.description).toContain('Проектирование API')

    const twoNodeCycle: GanttDependencyEdge[] = [
      ...makeDeps(),
      { id: DEP_BA, predecessor_task_id: TASK_B, successor_task_id: TASK_A, dependency_type: 'FS', lag_minutes: 0 },
    ]
    const cycleRes = findDependencyCycle(twoNodeCycle, tasks)
    expect(cycleRes).not.toBeNull()
    expect(cycleRes?.edgeIds).toContain(DEP_AB)
    expect(cycleRes?.edgeIds).toContain(DEP_BA)
    expect(cycleRes?.description).toContain('Разработка клиента')
  })

  it('computes timeline bounds, bar geometry, due marker and dependency SVG lines', () => {
    const tasks = makeGanttTasks()
    const deps = makeDeps()
    const todayMs = Date.parse(FIXED_TODAY)
    const bounds = computeTimelineBounds(tasks, 'week', todayMs, 'Europe/Moscow')
    expect(bounds.totalWidthPx).toBeGreaterThan(0)
    expect(bounds.todayLeftPx).toBeGreaterThan(0)
    expect(bounds.ticks.length).toBeGreaterThan(1)

    const barMap = new Map(tasks.map((t) => [t.id, computeBarGeometry(t, bounds, 'week', todayMs)]))
    const barA = barMap.get(TASK_A)!
    expect(barA.hasPlannedStart).toBe(true)
    expect(barA.dueLeftPx).not.toBeNull()
    expect(barA.dueLeftPx!).toBeGreaterThan(barA.leftPx + barA.widthPx)

    const lines = computeDependencyLines(deps, barMap, new Map([[TASK_A, 0], [TASK_B, 1]]))
    expect(lines).toHaveLength(1)
    expect(lines[0]!.path).toContain('M ')
    expect(lines[0]!.label).toBe('FS +60м')
  })

  it('converts pointer drag deltas with snapping and formats shift labels', () => {
    const week = getScaleConfig('week')
    const oneDayShift = pixelDeltaToShiftMs(week.pxPerDay, week.pxPerDay, week.snapHours)
    expect(oneDayShift).toBe(DAY_MS)

    expect(formatDeltaLabel('2026-12-21T06:00:00Z', '2026-12-23T06:00:00Z')).toBe('+2 дн.')
    expect(formatDeltaLabel('2026-12-21T06:00:00Z', '2026-12-21T06:00:00Z')).toBe('без сдвига')
    expect(formatDeltaLabel('2026-12-21T10:00:00Z', '2026-12-21T06:00:00Z')).toBe('−4 ч')
  })

  it('enriches preview impacts and detects whether due_at is preserved', () => {
    const tasks = makeGanttTasks()
    const deltas = computePreviewDeltas(makePreviewResponse().data.impacts, tasks)
    expect(deltas).toHaveLength(2)
    expect(deltas[0]!.title).toBe('Проектирование API')
    expect(deltas[0]!.startDeltaLabel).toBe('+2 дн.')
    expect(deltas[0]!.duePreserved).toBe(true)
  })

  it('sorts chronology rows and formats dependency/cycle/conflict errors', () => {
    const tasks = makeGanttTasks()
    const deps: GanttDependencyEdge[] = [
      ...makeDeps(),
      { id: DEP_BA, predecessor_task_id: TASK_B, successor_task_id: TASK_A, dependency_type: 'FS', lag_minutes: 0 },
    ]
    const chrono = buildChronologyRows(tasks, deps, new Set([DEP_AB, DEP_BA]))
    expect(chrono[0]!.row.id).toBe(TASK_A)
    expect(chrono[0]!.relations.some((r) => r.isCycle)).toBe(true)

    const cycleErr = describeGanttError(
      new ApiError({ status: 422, type: 'about:blank', title: 'Cycle', error_code: 'tasks.dependency_cycle_detected' }),
      tasks,
      deps,
    )
    expect(cycleErr.message).toContain('Проектирование API')
    expect(cycleErr.message).toContain('Даты не изменены')

    const staleErr = describeGanttError(
      new ApiError({ status: 409, type: 'about:blank', title: 'Stale', error_code: 'tasks.stale_version' }),
    )
    expect(staleErr.conflict).toBe(true)
    expect(staleErr.retryPreview).toBe(true)

    const graphErr = describeGanttError(
      new ApiError({ status: 409, type: 'about:blank', title: 'Graph', error_code: 'tasks.schedule_graph_changed' }),
    )
    expect(graphErr.conflict).toBe(true)
    expect(graphErr.message).toContain('Граф зависимостей изменился')
  })
})

describe('TaskGantt component', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  afterEach(() => {
    document.body.innerHTML = ''
  })

  it('renders pinned table, timeline ticks, today line, SVG deps, scale switcher and chronology', async () => {
    const wrapper = await mountGantt()

    expect(wrapper.find('[data-testid="task-gantt-table"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="task-gantt-timeline-scroll"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="task-gantt-today"]').exists()).toBe(true)
    expect(wrapper.find(`[data-gantt-dep-line="${DEP_AB}"]`).exists()).toBe(true)
    expect(wrapper.find(`[data-gantt-bar="${TASK_A}"]`).exists()).toBe(true)
    expect(wrapper.find(`[data-gantt-due-pin="${TASK_A}"]`).exists()).toBe(true)
    expect(wrapper.find('[data-testid="task-gantt-chronology"]').exists()).toBe(true)

    // Switch scale day -> month
    await wrapper.find('[data-gantt-scale="day"]').trigger('click')
    expect(wrapper.find('[data-gantt-scale="day"]').attributes('aria-pressed')).toBe('true')
    const dayWidth = Number.parseInt(
      (wrapper.find('.task-gantt__timeline-canvas').attributes('style') ?? '').match(/width:\s*(\d+)px/)?.[1] ?? '0',
      10,
    )
    await wrapper.find('[data-gantt-scale="month"]').trigger('click')
    const monthWidth = Number.parseInt(
      (wrapper.find('.task-gantt__timeline-canvas').attributes('style') ?? '').match(/width:\s*(\d+)px/)?.[1] ?? '0',
      10,
    )
    expect(dayWidth).toBeGreaterThan(monthWidth)

    // Mobile mode toggle switches between chronology and diagram
    await wrapper.find('[data-testid="gantt-mobile-mode"]').trigger('click')
    expect(wrapper.find('.task-gantt__split').classes()).toContain('is-forced-mobile-diagram')
  })

  it('supports non-mouse reschedule via editor form, previews impacts, and restores dates on cancel', async () => {
    mockCall.mockResolvedValueOnce(makePreviewResponse())
    const wrapper = await mountGantt()

    await wrapper.find(`[data-gantt-edit="${TASK_A}"]`).trigger('click')
    expect(wrapper.find('[data-testid="task-gantt-editor"]').exists()).toBe(true)

    // Shift +2 days and +2 hours using accessible buttons
    await wrapper.find('[data-testid="gantt-shift-plus-day"]').trigger('click')
    await wrapper.find('[data-testid="gantt-shift-plus-day"]').trigger('click')
    await wrapper.find('[data-testid="gantt-dur-plus-hour"]').trigger('click')
    await wrapper.find('[data-testid="gantt-editor-preview"]').trigger('click')
    await flushPromises()

    expect(mockCall).toHaveBeenCalledTimes(1)
    expect(mockCall.mock.calls[0]![0]).toBe('tasks.schedule.preview')
    expect(mockCall.mock.calls[0]![1].taskId).toBe(TASK_A)
    expect(mockCall.mock.calls[0]![1].change.estimatedSeconds).toBe(18000)

    // Preview panel lists both affected tasks with delta and preserved due_at
    const preview = wrapper.find('[data-testid="task-gantt-preview"]')
    expect(preview.exists()).toBe(true)
    expect(document.activeElement).toBe(preview.element)
    expect(preview.find(`[data-gantt-impact="${TASK_A}"]`).text()).toContain('+2 дн.')
    expect(preview.find(`[data-gantt-impact="${TASK_B}"]`).text()).toContain('Разработка клиента')
    expect(preview.text()).toContain('без изменений')
    expect(wrapper.find(`[data-gantt-ghost="${TASK_B}"]`).exists()).toBe(true)

    // Cancel restores original state without calling apply
    await wrapper.find('[data-testid="gantt-cancel-btn"]').trigger('click')
    await flushPromises()
    expect(mockCall).toHaveBeenCalledTimes(1)
    expect(wrapper.find('[data-testid="task-gantt-preview"]').exists()).toBe(false)
    expect(wrapper.find(`[data-gantt-ghost="${TASK_B}"]`).exists()).toBe(false)
  })

  it('supports keyboard shift on focused bar and Enter to preview, Escape to cancel', async () => {
    mockCall.mockResolvedValueOnce(makePreviewResponse())
    const wrapper = await mountGantt()
    const bar = wrapper.find(`[data-gantt-bar="${TASK_A}"]`)

    await bar.trigger('keydown', { key: 'ArrowRight' })
    await bar.trigger('keydown', { key: 'ArrowRight', shiftKey: true })
    await bar.trigger('keydown', { key: 'Enter' })
    await flushPromises()

    expect(mockCall).toHaveBeenCalledTimes(1)
    expect(mockCall.mock.calls[0]![0]).toBe('tasks.schedule.preview')
    expect(mockCall.mock.calls[0]![1].change.plannedStartAt).toBe('2026-12-22T06:00:00.000Z')
    expect(mockCall.mock.calls[0]![1].change.estimatedSeconds).toBe(18000)

    // Escape closes active preview before emitting close
    await wrapper.find('[data-testid="task-gantt"]').trigger('keydown.escape')
    expect(wrapper.find('[data-testid="task-gantt-preview"]').exists()).toBe(false)
    expect(wrapper.findComponent(TaskGantt).emitted('close')).toBeUndefined()

    // Second Escape emits close
    await wrapper.find('[data-testid="task-gantt"]').trigger('keydown.escape')
    expect(wrapper.findComponent(TaskGantt).emitted('close')).toHaveLength(1)
  })

  it('ignores a late preview response and pointer events after Escape', async () => {
    let finish!: (value: ReturnType<typeof makePreviewResponse>) => void
    mockCall.mockReturnValueOnce(new Promise(resolve => { finish = resolve }))
    const wrapper = await mountGantt()
    const bar = wrapper.get(`[data-gantt-bar="${TASK_A}"]`)
    const start = bar.attributes('aria-valuenow')
    await bar.trigger('keydown', { key: 'ArrowRight' })
    await bar.trigger('keydown', { key: 'Enter' })
    await bar.trigger('keydown.escape')
    expect(mockCall.mock.calls[0]![3].aborted).toBe(true)
    finish(makePreviewResponse())
    await flushPromises()
    expect(wrapper.find('[data-testid="gantt-apply-btn"]').exists()).toBe(false)
    expect(bar.attributes('aria-valuenow')).toBe(start)

    bar.element.dispatchEvent(new PointerEvent('pointerdown', { button: 0, pointerId: 5, clientX: 0 }))
    window.dispatchEvent(new PointerEvent('pointermove', { pointerId: 5, clientX: 24 }))
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    window.dispatchEvent(new PointerEvent('pointermove', { pointerId: 5, clientX: 48 }))
    window.dispatchEvent(new PointerEvent('pointerup', { pointerId: 5, clientX: 48 }))
    await wrapper.getComponent(TaskGantt).vm.confirmApply()
    await flushPromises()
    expect(mockCall).toHaveBeenCalledTimes(1)
    expect(bar.attributes('aria-valuenow')).toBe(start)
    wrapper.unmount()
  })

  it('keeps Escape reachable while the submitted editor is no longer mounted', async () => {
    let reject!: (error: Error) => void
    mockCall.mockReturnValueOnce(new Promise((_, fail) => { reject = fail }))
    const wrapper = await mountGantt()
    await wrapper.get(`[data-gantt-edit="${TASK_A}"]`).trigger('click')
    await wrapper.get('[data-testid="gantt-shift-plus-day"]').trigger('click')
    const submit = wrapper.get<HTMLButtonElement>('[data-testid="gantt-editor-preview"]')
    submit.element.focus()
    await submit.trigger('click')
    expect(document.activeElement).toBe(wrapper.get('[data-testid="task-gantt"]').element)
    document.activeElement?.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    reject(new Error('late failure'))
    await flushPromises()
    expect(wrapper.find('[data-testid="task-gantt-error"]').exists()).toBe(false)
    expect(wrapper.find('.is-draft').exists()).toBe(false)
    wrapper.unmount()
  })

  it('discards the plan token after changing start, duration or zone', async () => {
    mockCall.mockResolvedValue(makePreviewResponse())
    const wrapper = await mountGantt()
    const gantt = wrapper.getComponent(TaskGantt)
    const bar = wrapper.get(`[data-gantt-bar="${TASK_A}"]`)
    for (const edit of ['date', 'duration', 'zone']) {
      await gantt.vm.requestPreview(makeGanttTasks()[0]!, '2026-12-23T06:00:00Z', 14400)
      expect(wrapper.find('[data-testid="gantt-apply-btn"]').exists()).toBe(true)
      if (edit === 'zone') {
        wrapper.getComponent(FxSelect).vm.$emit('update:value', 'UTC')
        await nextTick()
      } else {
        await bar.trigger('keydown', { key: 'ArrowRight', shiftKey: edit === 'duration' })
      }
      expect(wrapper.find('[data-testid="gantt-apply-btn"]').exists()).toBe(false)
      await gantt.vm.confirmApply()
    }
    expect(mockCall.mock.calls.map(([op]) => op)).toEqual(Array(3).fill('tasks.schedule.preview'))
    wrapper.unmount()
  })

  it('shifts from the drawn due-derived start and uses server end times across non-working hours', async () => {
    const tasks = makeGanttTasks()
    tasks[0]!.planned_start_at = null
    const response = makePreviewResponse()
    mockCall.mockResolvedValue(response)
    const wrapper = await mountGantt({ items: tasks })
    const bar = wrapper.get(`[data-gantt-bar="${TASK_A}"]`)
    const before = Number(bar.attributes('aria-valuenow'))
    await bar.trigger('keydown', { key: 'ArrowRight' })
    expect(Number(bar.attributes('aria-valuenow')) - before).toBe(DAY_MS)
    await bar.trigger('keydown.escape')
    await wrapper.get(`[data-gantt-edit="${TASK_B}"]`).trigger('click')
    expect(wrapper.get<HTMLInputElement>('[data-testid="gantt-editor-start"]').element.value).toBe('2026-12-22T09:00')
    await wrapper.get('[data-testid="gantt-editor-preview"]').trigger('click')
    await flushPromises()
    expect(mockCall.mock.calls[0]![1].change.plannedStartAt).toBe('2026-12-22T06:00:00.000Z')
    expect(wrapper.get(`[data-gantt-ghost="${TASK_B}"]`).attributes('style')).toContain('width: 23px')
    const weekend = computeBarGeometry(tasks[1]!, computeTimelineBounds(tasks, 'week', before, 'UTC'), 'week', before, {
      startIso: '2026-12-25T13:00:00Z', endIso: '2026-12-28T10:00:00Z', estimatedSeconds: 14400,
    })
    expect(weekend.widthPx).toBe(69)
    wrapper.unmount()
  })

  it('merges 51 rows and recovers a dependency split across CRM window pages', async () => {
    const [a, b] = makeGanttTasks()
    const first = [...Array.from({ length: 49 }, (_, i) => ({ ...a!, id: 'item-' + i })), a!]
    mockCall.mockResolvedValueOnce({ data: { items: first, dependencies: [], next_cursor: TASK_A } })
      .mockResolvedValueOnce({ data: {
        items: [{ ...b!, has_hidden_predecessor: true }], dependencies: [], next_cursor: null,
      } })
      .mockResolvedValueOnce({ data: {
        items: [...first.slice(1), b!], dependencies: makeDeps(), next_cursor: null,
      } })
    const wrapper = await mountGantt({ autoLoad: true })
    expect(mockCall.mock.calls[1]![1].cursor).toBe(TASK_A)
    expect(mockCall.mock.calls[2]![1].cursor).toBe(first[0]!.id)
    expect(wrapper.findAll('[data-gantt-task]')).toHaveLength(51)
    expect(wrapper.findAll(`[data-gantt-dep-line="${DEP_AB}"]`)).toHaveLength(1)
    expect(wrapper.find(`[data-gantt-edit="${TASK_B}"]`).exists()).toBe(true)
    wrapper.unmount()
  })

  it('keeps opaque cursors, deduplicates edges and reloads a changed range', async () => {
    const [a, b] = makeGanttTasks()
    mockCall.mockResolvedValueOnce({ data: { items: [a], dependencies: makeDeps(), next_cursor: 'more' } })
      .mockResolvedValueOnce({ data: { items: [b], dependencies: makeDeps(), next_cursor: null } })
      .mockResolvedValueOnce({ data: { items: [b], dependencies: [], next_cursor: null } })
    const wrapper = await mountGantt({ autoLoad: true, q: 'API' })
    expect(mockCall.mock.calls[1]![1]).toMatchObject({ q: 'API', cursor: 'more', projectId: PROJECT_1 })
    expect(wrapper.findAll('[data-gantt-dep-line]')).toHaveLength(1)
    await wrapper.get('[data-gantt-from]').setValue('2026-11-01')
    await flushPromises()
    expect(mockCall.mock.calls[2]![1]).toMatchObject({ from: '2026-10-31T21:00:00.000Z', cursor: undefined })
    expect(wrapper.findAll('[data-gantt-task]')).toHaveLength(1)
    wrapper.unmount()
  })

  it('supports mouse pointer drag to shift bar and triggers preview without mutating saved dates', async () => {
    mockCall.mockResolvedValueOnce(makePreviewResponse())
    const wrapper = await mountGantt()
    const bar = wrapper.find(`[data-gantt-bar="${TASK_A}"]`)

    // Move right by 2 days at week scale (24px/day -> 48px)
    bar.element.dispatchEvent(new PointerEvent('pointerdown', { button: 0, clientX: 100, pointerId: 1, bubbles: true }))
    window.dispatchEvent(new PointerEvent('pointermove', { clientX: 148, pointerId: 1 }))
    window.dispatchEvent(new PointerEvent('pointerup', { clientX: 148, pointerId: 1 }))
    await flushPromises()

    expect(mockCall).toHaveBeenCalledTimes(1)
    expect(mockCall.mock.calls[0]![0]).toBe('tasks.schedule.preview')
    expect(mockCall.mock.calls[0]![1].change.plannedStartAt).toBe('2026-12-23T06:00:00.000Z')
    expect(wrapper.find('[data-testid="task-gantt-preview"]').exists()).toBe(true)
  })

  it.each([
    new Error('network timeout'),
    new ApiError({ status: 409, type: 'about:blank', title: 'In progress', error_code: 'command_in_progress' }),
  ])('retries apply with the same body and key after %s', async (failure) => {
    const previewRes = makePreviewResponse()
    mockCall
      .mockResolvedValueOnce(previewRes)
      .mockRejectedValueOnce(failure)
      .mockResolvedValueOnce({ data: { updated: previewRes.data.impacts.map((i) => ({ ...i, version: i.version + 1 })) } })

    const wrapper = await mountGantt()
    const gantt = wrapper.findComponent(TaskGantt)

    await gantt.vm.requestPreview(makeGanttTasks()[0]!, '2026-12-23T06:00:00Z', 14400)
    await flushPromises()

    // First apply fails transiently
    await wrapper.find('[data-testid="gantt-apply-btn"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="task-gantt-error"]').exists()).toBe(true)
    expect(gantt.emitted('applied')).toBeUndefined()
    const firstKey = mockCall.mock.calls[1]![2].idempotencyKey

    // Retry reuses the same idempotencyKey
    await wrapper.find('[data-testid="gantt-apply-btn"]').trigger('click')
    await flushPromises()
    const secondKey = mockCall.mock.calls[2]![2].idempotencyKey
    expect(secondKey).toBe(firstKey)
    expect(mockCall.mock.calls[2]![1]).toEqual(mockCall.mock.calls[1]![1])
    expect(mockCall.mock.calls[2]![0]).toBe('tasks.schedule.apply')
    expect(gantt.emitted('applied')).toHaveLength(1)
    expect(wrapper.find('[data-testid="task-gantt-preview"]').exists()).toBe(false)
  })

  it('handles 409 stale version conflict without fake save and offers retry preview', async () => {
    mockCall
      .mockResolvedValueOnce(makePreviewResponse())
      .mockRejectedValueOnce(
        new ApiError({
          status: 409,
          type: 'about:blank',
          title: 'Conflict',
          error_code: 'tasks.stale_version',
        }),
      )
      .mockResolvedValueOnce(makePreviewResponse(undefined, { [TASK_A]: 2, [TASK_B]: 3 }))

    const wrapper = await mountGantt()
    const gantt = wrapper.findComponent(TaskGantt)

    await gantt.vm.requestPreview(makeGanttTasks()[0]!, '2026-12-23T06:00:00Z', 14400)
    await flushPromises()
    await wrapper.find('[data-testid="gantt-apply-btn"]').trigger('click')
    await flushPromises()

    expect(gantt.emitted('applied')).toBeUndefined()
    expect(wrapper.find('[data-testid="task-gantt-error"]').text()).toContain('изменилась после предпросмотра')
    expect(wrapper.find('[data-testid="gantt-apply-btn"]').attributes('disabled')).toBeDefined()

    // Re-preview works and produces a fresh plan token
    await wrapper.find('[data-testid="gantt-retry-preview"]').trigger('click')
    await flushPromises()
    expect(mockCall).toHaveBeenCalledTimes(3)
    expect(mockCall.mock.calls[2]![0]).toBe('tasks.schedule.preview')
  })

  it('blocks cycle graphs and hidden predecessors without calling apply', async () => {
    const cyclicDeps: GanttDependencyEdge[] = [
      ...makeDeps(),
      { id: DEP_BA, predecessor_task_id: TASK_B, successor_task_id: TASK_A, dependency_type: 'FS', lag_minutes: 0 },
    ]
    const wrapper = await mountGantt({ dependencies: cyclicDeps })
    expect(wrapper.find('[data-testid="task-gantt-cycle-alert"]').text()).toContain('Проектирование API')

    const bar = wrapper.get(`[data-gantt-bar="${TASK_A}"]`)
    const start = bar.attributes('aria-valuenow')
    const table = wrapper.get('[data-testid="task-gantt-table"]')
    const dates = table.text()
    await bar.trigger('keydown', { key: 'ArrowRight' })
    expect(bar.attributes('aria-valuenow')).not.toBe(start)
    await bar.trigger('keydown', { key: 'Enter' })
    expect(bar.attributes('aria-valuenow')).toBe(start)
    expect(table.text()).toBe(dates)
    await flushPromises()
    expect(mockCall).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="task-gantt-error"]').text()).toContain('цикл зависимостей')

    // Hidden predecessor blocks editing and preview
    const hiddenTasks: GanttTaskRow[] = [
      { ...makeGanttTasks()[0]!, has_hidden_predecessor: true },
      makeGanttTasks()[1]!,
    ]
    const hiddenWrapper = await mountGantt({ items: hiddenTasks })
    expect(hiddenWrapper.find(`[data-gantt-edit="${TASK_A}"]`).exists()).toBe(false)
    await hiddenWrapper.findComponent(TaskGantt).vm.requestPreview(hiddenTasks[0]!, '2026-12-23T06:00:00Z', 14400)
    await flushPromises()
    expect(mockCall).not.toHaveBeenCalled()
    expect(hiddenWrapper.find('[data-testid="task-gantt-error"]').text()).toContain('скрытый или недоступный предшественник')
  })

  it('enforces read-only rollback mode when bulkShiftEnabled is false', async () => {
    const wrapper = await mountGantt({ bulkShiftEnabled: false })
    expect(wrapper.find('[data-testid="gantt-readonly-tag"]').exists()).toBe(true)
    expect(wrapper.find(`[data-gantt-edit="${TASK_A}"]`).exists()).toBe(false)
    expect(wrapper.find(`[data-gantt-resize="${TASK_A}"]`).exists()).toBe(false)

    await wrapper.findComponent(TaskGantt).vm.requestPreview(makeGanttTasks()[0]!, '2026-12-23T06:00:00Z', 14400)
    await flushPromises()
    expect(mockCall).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="task-gantt-table"]').exists()).toBe(true)
  })
})

describe('TaskBoard gantt view integration', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    mockWorkspace.mockResolvedValue({
      actor: ACTOR_ID,
      company: COMPANY_ID,
      all_projects: true,
      chat_write: true,
      disk_write: true,
      task_submit: true,
      permissions: ['tasks.task.view', 'tasks.task.create', 'tasks.task.edit'],
      users: [{ id: ACTOR_ID, name: 'Анна Смирнова' }],
      projects: [{ id: PROJECT_1, title: 'Запуск', drive_id: null, owner_user_id: ACTOR_ID, members: [ACTOR_ID] }],
      tasks: [
        makeWorkspaceTask({ id: TASK_A, title: 'Проектирование API' }),
        makeWorkspaceTask({ id: TASK_B, title: 'Разработка клиента', due_at: '2027-01-05T15:00:00Z' }),
      ],
      departments: [],
      roles: [],
      assignments: [],
      counts: { open: 2, late: 0, done: 0, all: 2 },
      total: 2,
      size: 20,
    })
    mockCall.mockImplementation(async (op: string) => {
      if (op === 'tasks.schedule.read_window') {
        return {
          data: {
            items: makeGanttTasks(),
            dependencies: makeDeps(),
            next_cursor: null,
          },
        }
      }
      return makePreviewResponse()
    })
  })

  afterEach(() => {
    document.body.innerHTML = ''
  })

  it('switches to view=gantt from view bar and loads schedule window with dependencies', async () => {
    const pinia = setupSession()
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/work/tasks', component: TaskBoard }],
    })
    await router.push('/work/tasks')
    await router.isReady()

    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    const Host = defineComponent({
      setup() {
        return () => h(NConfigProvider, null, () => h(NMessageProvider, null, () => h(TaskBoard)))
      },
    })
    const wrapper = mount(Host, {
      global: {
        plugins: [vaporInteropPlugin, pinia, router, [VueQueryPlugin, { queryClient }]],
      },
      attachTo: document.body,
    })
    await flushPromises()
    await nextTick()

    const ganttToggle = wrapper.find('[data-view-id="gantt"]')
    expect(ganttToggle.exists()).toBe(true)
    await ganttToggle.trigger('click')
    await flushPromises()
    await nextTick()

    expect(router.currentRoute.value.query.view).toBe('gantt')
    expect(wrapper.find('[data-testid="task-gantt"]').exists()).toBe(true)
    expect(mockCall).toHaveBeenCalledWith(
      'tasks.schedule.read_window',
      expect.objectContaining({ limit: 50 }),
      expect.anything(),
      expect.any(AbortSignal),
    )
    expect(wrapper.find(`[data-gantt-dep-line="${DEP_AB}"]`).exists()).toBe(true)

    const [a, b] = makeGanttTasks()
    mockCall.mockResolvedValue({ data: {
      items: [{ ...a, assignee_id: ACTOR_ID }, { ...b, status: 'cancelled', author_id: ACTOR_ID }],
      dependencies: makeDeps(), next_cursor: null,
    } })
    await router.replace('/work/tasks?view=gantt&role=self&status=open&q=API&page=3')
    await new Promise(resolve => setTimeout(resolve, 300))
    await flushPromises()
    expect(mockCall.mock.calls.at(-1)![1].q).toBe('API')
    expect(mockWorkspace.mock.calls.at(-1)![2].page).toBe(1)
    expect(wrapper.find(`[data-gantt-task="${TASK_A}"]`).exists()).toBe(true)
    expect(wrapper.find(`[data-gantt-task="${TASK_B}"]`).exists()).toBe(false)
    await router.replace('/work/tasks?view=gantt&role=author&status=done&q=API')
    await flushPromises()
    expect(wrapper.find(`[data-gantt-task="${TASK_A}"]`).exists()).toBe(false)
    expect(wrapper.find(`[data-gantt-task="${TASK_B}"]`).exists()).toBe(true)
    expect(wrapper.find('[data-gantt-dep-line]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('renders gantt directly on /work/tasks?view=gantt with fallback when window fetch fails', async () => {
    mockCall.mockRejectedValueOnce(new ApiError({ status: 501, type: 'about:blank', title: 'Not Implemented' }))
    const pinia = setupSession()
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/work/tasks', component: TaskBoard }],
    })
    await router.push(`/work/tasks?view=gantt&project=${PROJECT_1}`)
    await router.isReady()

    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    const Host = defineComponent({
      setup() {
        return () => h(NConfigProvider, null, () => h(NMessageProvider, null, () => h(TaskBoard)))
      },
    })
    const wrapper = mount(Host, {
      global: {
        plugins: [vaporInteropPlugin, pinia, router, [VueQueryPlugin, { queryClient }]],
      },
      attachTo: document.body,
    })
    await flushPromises()
    await nextTick()

    expect(wrapper.find('[data-testid="task-gantt"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="task-gantt-window-notice"]').exists()).toBe(true)
    expect(wrapper.find(`[data-gantt-task="${TASK_A}"]`).exists()).toBe(true)
  })
})
