import type { Task } from '~/core/contracts/workspace'
import { closed, overdue, statusTone } from './taskList'

export type TaskBoardView = 'list' | 'deadlines' | 'kanban' | 'gantt'

export type DeadlineBucketId =
  | 'closed_past'
  | 'overdue'
  | 'today'
  | 'week'
  | 'next_week'
  | 'later'
  | 'no_date'

export type StageColumnId =
  | 'open'
  | 'in_progress'
  | 'waiting'
  | 'review'
  | 'done'
  | 'cancelled'

export type TaskColumnId = DeadlineBucketId | StageColumnId

export type TaskMoveMethod = 'mouse' | 'keyboard' | 'touch' | 'menu'

export type StageTransitionAction =
  | 'start'
  | 'pause'
  | 'resume'
  | 'complete'
  | 'accept'
  | 'cancel'

export type TaskViewOption = {
  id: TaskBoardView
  label: string
  icon: string
}

export const TASK_VIEW_OPTIONS: readonly TaskViewOption[] = [
  { id: 'list', label: 'Список', icon: 'list' },
  { id: 'deadlines', label: 'Сроки', icon: 'calendar' },
  { id: 'kanban', label: 'Канбан', icon: 'kanban' },
  { id: 'gantt', label: 'Гант', icon: 'bar-chart-3' },
] as const

export function isTaskBoardView(value: unknown): value is TaskBoardView {
  return value === 'list' || value === 'deadlines' || value === 'kanban' || value === 'gantt'
}

export interface TaskColumnDef<Id extends string = string> {
  id: Id
  title: string
  tone: 'error' | 'warning' | 'info' | 'success' | 'default'
  canDropTarget: boolean
  canQuickAdd: boolean
}

export const DEADLINE_COLUMN_DEFS: readonly TaskColumnDef<DeadlineBucketId>[] = [
  { id: 'overdue', title: 'Просрочено', tone: 'error', canDropTarget: false, canQuickAdd: false },
  { id: 'today', title: 'Сегодня', tone: 'warning', canDropTarget: true, canQuickAdd: true },
  { id: 'week', title: 'На этой неделе', tone: 'info', canDropTarget: true, canQuickAdd: true },
  { id: 'next_week', title: 'На следующей неделе', tone: 'info', canDropTarget: true, canQuickAdd: true },
  { id: 'later', title: 'Позже', tone: 'default', canDropTarget: true, canQuickAdd: true },
  { id: 'no_date', title: 'Без срока', tone: 'default', canDropTarget: true, canQuickAdd: true },
  { id: 'closed_past', title: 'Закрытые с прошедшим сроком', tone: 'default', canDropTarget: false, canQuickAdd: false },
] as const

export const STAGE_COLUMN_DEFS: readonly TaskColumnDef<StageColumnId>[] = [
  { id: 'open', title: 'Новая', tone: 'info', canDropTarget: true, canQuickAdd: true },
  { id: 'in_progress', title: 'В работе', tone: 'info', canDropTarget: true, canQuickAdd: false },
  { id: 'waiting', title: 'Пауза', tone: 'warning', canDropTarget: true, canQuickAdd: false },
  { id: 'review', title: 'На проверке', tone: 'warning', canDropTarget: true, canQuickAdd: false },
  { id: 'done', title: 'Завершена', tone: 'success', canDropTarget: true, canQuickAdd: false },
  { id: 'cancelled', title: 'Отменена', tone: 'default', canDropTarget: true, canQuickAdd: false },
] as const

export interface TaskColumn<Id extends string = string> extends TaskColumnDef<Id> {
  tasks: Task[]
  wipLimit: number | null
  wipExceeded: boolean
}

export interface TaskMoveSnapshot {
  taskId: string
  fromColumnId: string
  fromIndex: number
  originalStatus: string
  originalDueAt: string | null
  version: number
  scrollTop: number
  scrollLeft: number
  focusSelector: string
}

export interface TaskStageMovePayload {
  task: Task
  fromStatus: StageColumnId
  targetStatus: StageColumnId
  action: StageTransitionAction
  method: TaskMoveMethod
  snapshot: TaskMoveSnapshot
}

export interface TaskReschedulePayload {
  task: Task
  fromBucket: DeadlineBucketId
  targetBucket: DeadlineBucketId
  newDueAt: string | null
  method: TaskMoveMethod
  snapshot: TaskMoveSnapshot
}

export type StageTransitionResolution =
  | { kind: 'noop' }
  | { kind: 'action'; action: StageTransitionAction }
  | { kind: 'requires_panel'; reason: string }
  | { kind: 'unsupported'; reason: string }

function startOfLocalDay(timestamp: number): Date {
  const date = new Date(timestamp)
  return new Date(date.getFullYear(), date.getMonth(), date.getDate(), 0, 0, 0, 0)
}

function endOfLocalDay(date: Date): Date {
  return new Date(date.getFullYear(), date.getMonth(), date.getDate(), 23, 59, 59, 999)
}

function daysUntilEndOfIsoWeek(day: Date): number {
  // JS getDay(): Sunday=0, Monday=1 .. Saturday=6 -> ISO offset: Monday=0 .. Sunday=6
  const isoDay = (day.getDay() + 6) % 7
  return 6 - isoDay
}

export function resolveDeadlineBucket(task: Task, now = Date.now()): DeadlineBucketId {
  if (!task.due_at) return 'no_date'
  const dueMs = Date.parse(task.due_at)
  if (!Number.isFinite(dueMs)) return 'no_date'
  if (overdue(task, now)) return 'overdue'
  if (dueMs < now) return 'closed_past'

  const todayStart = startOfLocalDay(now)
  const todayEnd = endOfLocalDay(todayStart)
  if (dueMs <= todayEnd.getTime()) return 'today'

  const weekEndDate = new Date(todayStart)
  weekEndDate.setDate(weekEndDate.getDate() + daysUntilEndOfIsoWeek(todayStart))
  const weekEnd = endOfLocalDay(weekEndDate)
  if (dueMs <= weekEnd.getTime()) return 'week'

  const nextWeekEndDate = new Date(weekEndDate)
  nextWeekEndDate.setDate(nextWeekEndDate.getDate() + 7)
  const nextWeekEnd = endOfLocalDay(nextWeekEndDate)
  if (dueMs <= nextWeekEnd.getTime()) return 'next_week'

  return 'later'
}

export function computeTargetDueDate(bucket: DeadlineBucketId, now = Date.now()): string | null | undefined {
  if (bucket === 'overdue' || bucket === 'closed_past') return undefined
  if (bucket === 'no_date') return null

  const todayStart = startOfLocalDay(now)
  const target = new Date(todayStart)

  if (bucket === 'today') {
    target.setHours(18, 0, 0, 0)
    if (target.getTime() <= now) {
      target.setHours(23, 59, 0, 0)
      if (target.getTime() <= now) return undefined
    }
    return target.toISOString()
  }

  if (bucket === 'week') {
    const remaining = daysUntilEndOfIsoWeek(todayStart)
    if (!remaining) return undefined
    const offset = Math.min(2, remaining)
    target.setDate(target.getDate() + offset)
    target.setHours(18, 0, 0, 0)
    return target.toISOString()
  }

  if (bucket === 'next_week') {
    const remaining = daysUntilEndOfIsoWeek(todayStart)
    target.setDate(target.getDate() + remaining + 1)
    target.setHours(18, 0, 0, 0)
    return target.toISOString()
  }

  // 'later'
  target.setDate(target.getDate() + 14)
  target.setHours(18, 0, 0, 0)
  return target.toISOString()
}

export function formatDuePreview(iso: string | null): string {
  if (!iso) return 'Без срока'
  const parsed = Date.parse(iso)
  if (!Number.isFinite(parsed)) return 'Без срока'
  return new Date(parsed).toLocaleString('ru-RU', {
    day: 'numeric',
    month: 'short',
    hour: '2-digit',
    minute: '2-digit',
  })
}

export function toDatetimeLocalValue(iso: string | null): string {
  if (!iso) return ''
  const date = new Date(iso)
  if (!Number.isFinite(date.getTime())) return ''
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`
}

export function fromDatetimeLocalValue(value: string): string | null | undefined {
  const trimmed = value.trim()
  if (!trimmed) return null
  const date = new Date(trimmed)
  if (!Number.isFinite(date.getTime())) return undefined
  return date.toISOString()
}

export function groupTasksByDeadline(
  tasks: readonly Task[],
  now = Date.now(),
): TaskColumn<DeadlineBucketId>[] {
  const buckets = new Map<DeadlineBucketId, Task[]>()
  for (const def of DEADLINE_COLUMN_DEFS) {
    buckets.set(def.id, [])
  }
  for (const task of tasks) {
    const bucket = resolveDeadlineBucket(task, now)
    buckets.get(bucket)?.push(task)
  }
  // Keep predictable chronological order inside deadline groups, tasks without dates keep list order.
  for (const [id, items] of buckets.entries()) {
    if (id !== 'no_date') {
      items.sort((a, b) => Date.parse(a.due_at ?? '') - Date.parse(b.due_at ?? ''))
    }
  }
  return DEADLINE_COLUMN_DEFS.filter((def) => def.id !== 'closed_past' || buckets.get(def.id)?.length).map((def) => {
    const items = buckets.get(def.id) ?? []
    const available = computeTargetDueDate(def.id, now) !== undefined
    return {
      ...def,
      canDropTarget: available && def.canDropTarget,
      canQuickAdd: available && def.canQuickAdd,
      tasks: items,
      wipLimit: null,
      wipExceeded: false,
    }
  })
}

export function groupTasksByStage(
  tasks: readonly Task[],
  wipLimits?: Partial<Record<StageColumnId, number | null>>,
): TaskColumn<StageColumnId>[] {
  const buckets = new Map<StageColumnId, Task[]>()
  for (const def of STAGE_COLUMN_DEFS) {
    buckets.set(def.id, [])
  }
  for (const task of tasks) {
    const key = (buckets.has(task.status as StageColumnId) ? task.status : 'open') as StageColumnId
    buckets.get(key)?.push(task)
  }
  const hasCancelled = (buckets.get('cancelled')?.length ?? 0) > 0
  const defs = hasCancelled
    ? STAGE_COLUMN_DEFS
    : STAGE_COLUMN_DEFS.filter((def) => def.id !== 'cancelled')

  return defs.map((def) => {
    const items = buckets.get(def.id) ?? []
    const rawLimit = wipLimits?.[def.id]
    const wipLimit = typeof rawLimit === 'number' && Number.isFinite(rawLimit) && rawLimit > 0
      ? rawLimit
      : null
    return {
      ...def,
      tone: def.id === 'cancelled' ? 'default' : statusTone(def.id),
      tasks: items,
      wipLimit,
      wipExceeded: wipLimit !== null && items.length >= wipLimit,
    }
  })
}

export function resolveStageTransition(
  task: Task,
  targetStatus: StageColumnId,
): StageTransitionResolution {
  const from = task.status as StageColumnId
  if (from === targetStatus) return { kind: 'noop' }

  if (closed(task)) {
    return {
      kind: 'unsupported',
      reason: 'Завершённые и отменённые задачи нельзя вернуть в работу перетаскиванием.',
    }
  }

  if (targetStatus === 'cancelled') {
    if (from === 'review') {
      return {
        kind: 'requires_panel',
        reason: 'Отмена задачи на проверке требует подтверждения в карточке задачи.',
      }
    }
    return { kind: 'action', action: 'cancel' }
  }

  if (from === 'open' && targetStatus === 'in_progress') {
    return { kind: 'action', action: 'start' }
  }
  if (from === 'in_progress' && targetStatus === 'waiting') {
    return { kind: 'action', action: 'pause' }
  }
  if (from === 'waiting' && targetStatus === 'in_progress') {
    return { kind: 'action', action: 'resume' }
  }
  if (from === 'in_progress' && targetStatus === 'done') {
    if (task.requires_acceptance) {
      return {
        kind: 'requires_panel',
        reason: 'Задача требует приёмки. Отправьте её на проверку из карточки задачи.',
      }
    }
    return { kind: 'action', action: 'complete' }
  }
  if (from === 'in_progress' && targetStatus === 'review') {
    return {
      kind: 'requires_panel',
      reason: 'Для отправки на проверку откройте карточку задачи и приложите результат.',
    }
  }
  if (from === 'review' && targetStatus === 'done') {
    return { kind: 'action', action: 'accept' }
  }
  if (from === 'review' && targetStatus === 'in_progress') {
    return {
      kind: 'requires_panel',
      reason: 'Для возврата на доработку откройте карточку задачи и укажите причину.',
    }
  }

  return {
    kind: 'unsupported',
    reason: 'Прямой переход между выбранными стадиями недоступен.',
  }
}

export function captureTaskMoveSnapshot(
  task: Task,
  fromColumnId: string,
  fromIndex: number,
  scrollContainer?: HTMLElement | null,
): TaskMoveSnapshot {
  return {
    taskId: task.id,
    fromColumnId,
    fromIndex,
    originalStatus: task.status,
    originalDueAt: task.due_at,
    version: task.version,
    scrollTop: scrollContainer?.scrollTop ?? 0,
    scrollLeft: scrollContainer?.scrollLeft ?? 0,
    focusSelector: `[data-task-card="${task.id}"]`,
  }
}

export function restoreTaskMoveSnapshot(
  snapshot: TaskMoveSnapshot,
  scrollContainer?: HTMLElement | null,
  root?: ParentNode | null,
): void {
  if (scrollContainer) {
    scrollContainer.scrollTop = snapshot.scrollTop
    scrollContainer.scrollLeft = snapshot.scrollLeft
  }
  if (!root) return
  const target = root.querySelector<HTMLElement>(snapshot.focusSelector)
    ?? root.querySelector<HTMLElement>(`[data-move-trigger="${snapshot.taskId}"]`)
  if (target && target.isConnected) {
    target.focus({ preventScroll: true })
  }
}
