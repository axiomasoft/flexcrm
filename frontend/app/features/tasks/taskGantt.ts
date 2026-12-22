import type { Task } from '~/core/contracts/workspace'
import { describeTaskError } from './taskList'

export interface GanttTaskRow {
  author_id?: string | null
  assignee_id?: string | null
  id: string
  title: string
  status: string
  planned_start_at: string | null
  estimated_seconds: number | null
  due_at: string | null
  version: number
  has_hidden_predecessor: boolean
  recurrence_rule_id?: string | null
  occurrence_key?: string | null
  recurrence_detached?: boolean
}

export interface GanttDependencyEdge {
  id: string
  predecessor_task_id: string
  successor_task_id: string
  dependency_type: 'FS' | 'SS' | 'FF' | 'SF'
  lag_minutes: number
}

export interface ScheduleImpact {
  task_id: string
  previous_planned_start_at?: string | null
  planned_start_at: string
  planned_end_at: string
  previous_estimated_seconds?: number | null
  estimated_seconds: number
  due_at: string | null
  version: number
}

export type GanttScale = 'day' | 'week' | 'month'

export interface GanttScaleConfig {
  id: GanttScale
  label: string
  pxPerDay: number
  tickDays: number
  snapHours: number
}

export const GANTT_SCALE_OPTIONS: readonly GanttScaleConfig[] = [
  { id: 'day', label: 'День', pxPerDay: 56, tickDays: 1, snapHours: 1 },
  { id: 'week', label: 'Неделя', pxPerDay: 24, tickDays: 7, snapHours: 6 },
  { id: 'month', label: 'Месяц', pxPerDay: 9, tickDays: 30, snapHours: 24 },
] as const

export const GANTT_ROW_HEIGHT = 48
export const GANTT_HEADER_HEIGHT = 44
export const DAY_MS = 24 * 60 * 60 * 1000
export const HOUR_MS = 60 * 60 * 1000
export const DEFAULT_ESTIMATED_SECONDS = 3600

export function getScaleConfig(scale: GanttScale): GanttScaleConfig {
  return GANTT_SCALE_OPTIONS.find((item) => item.id === scale) ?? GANTT_SCALE_OPTIONS[1]!
}

export function taskToGanttRow(task: Task): GanttTaskRow {
  return {
    id: task.id,
    author_id: task.author_id,
    assignee_id: task.assignee_id,
    title: task.title,
    status: task.status,
    planned_start_at: null,
    estimated_seconds: null,
    due_at: task.due_at,
    version: task.version,
    has_hidden_predecessor: false,
  }
}

export interface GanttDependencyCycle {
  edgeIds: string[]
  nodeIds: string[]
  description: string
}

export function findDependencyCycle(
  edges: readonly GanttDependencyEdge[],
  tasks: readonly GanttTaskRow[],
): GanttDependencyCycle | null {
  if (!edges.length) return null
  const titles = new Map(tasks.map((t) => [t.id, t.title]))
  const titleOf = (id: string) => titles.get(id) ?? id.slice(0, 8)

  const adj = new Map<string, GanttDependencyEdge[]>()
  for (const edge of edges) {
    if (edge.predecessor_task_id === edge.successor_task_id) {
      const name = titleOf(edge.predecessor_task_id)
      return {
        edgeIds: [edge.id],
        nodeIds: [edge.predecessor_task_id],
        description: `${name} → ${name} (${formatDependencyLabel(edge)})`,
      }
    }
    const list = adj.get(edge.predecessor_task_id) ?? []
    list.push(edge)
    adj.set(edge.predecessor_task_id, list)
  }

  const state = new Map<string, 0 | 1 | 2>()
  const stackNodes: string[] = []
  const stackEdges: GanttDependencyEdge[] = []

  const dfs = (nodeId: string): GanttDependencyCycle | null => {
    state.set(nodeId, 1)
    stackNodes.push(nodeId)
    for (const edge of adj.get(nodeId) ?? []) {
      const next = edge.successor_task_id
      const nextState = state.get(next) ?? 0
      if (nextState === 1) {
        const startIdx = stackNodes.indexOf(next)
        const cycleNodes = [...stackNodes.slice(startIdx), next]
        const cycleEdges = [...stackEdges.slice(startIdx), edge]
        const parts: string[] = []
        for (let i = 0; i < cycleEdges.length; i++) {
          const e = cycleEdges[i]!
          parts.push(`${titleOf(e.predecessor_task_id)} —[${formatDependencyLabel(e)}]→ ${titleOf(e.successor_task_id)}`)
        }
        return {
          edgeIds: cycleEdges.map((e) => e.id),
          nodeIds: cycleNodes,
          description: parts.join('; '),
        }
      }
      if (nextState === 0) {
        stackEdges.push(edge)
        const found = dfs(next)
        stackEdges.pop()
        if (found) return found
      }
    }
    stackNodes.pop()
    state.set(nodeId, 2)
    return null
  }

  for (const nodeId of adj.keys()) {
    if ((state.get(nodeId) ?? 0) === 0) {
      const found = dfs(nodeId)
      if (found) return found
    }
  }
  return null
}

export function formatDependencyLabel(edge: Pick<GanttDependencyEdge, 'dependency_type' | 'lag_minutes'>): string {
  if (!edge.lag_minutes) return edge.dependency_type
  const sign = edge.lag_minutes > 0 ? '+' : ''
  return `${edge.dependency_type} ${sign}${edge.lag_minutes}м`
}

export interface GanttRelationBadge {
  id: string
  edgeId: string
  direction: 'in' | 'out'
  peerId: string
  peerTitle: string
  type: GanttDependencyEdge['dependency_type']
  lagMinutes: number
  label: string
  isCycle: boolean
}

export function getTaskRelations(
  taskId: string,
  tasks: readonly GanttTaskRow[],
  edges: readonly GanttDependencyEdge[],
  cycleEdgeIds: ReadonlySet<string> = new Set(),
): GanttRelationBadge[] {
  const titles = new Map(tasks.map((t) => [t.id, t.title]))
  const badges: GanttRelationBadge[] = []
  for (const edge of edges) {
    if (edge.successor_task_id === taskId) {
      badges.push({
        id: `in-${edge.id}`,
        edgeId: edge.id,
        direction: 'in',
        peerId: edge.predecessor_task_id,
        peerTitle: titles.get(edge.predecessor_task_id) ?? edge.predecessor_task_id.slice(0, 8),
        type: edge.dependency_type,
        lagMinutes: edge.lag_minutes,
        label: formatDependencyLabel(edge),
        isCycle: cycleEdgeIds.has(edge.id),
      })
    } else if (edge.predecessor_task_id === taskId) {
      badges.push({
        id: `out-${edge.id}`,
        edgeId: edge.id,
        direction: 'out',
        peerId: edge.successor_task_id,
        peerTitle: titles.get(edge.successor_task_id) ?? edge.successor_task_id.slice(0, 8),
        type: edge.dependency_type,
        lagMinutes: edge.lag_minutes,
        label: formatDependencyLabel(edge),
        isCycle: cycleEdgeIds.has(edge.id),
      })
    }
  }
  return badges
}

function startOfUtcDay(ms: number): number {
  const d = new Date(ms)
  return Date.UTC(d.getUTCFullYear(), d.getUTCMonth(), d.getUTCDate(), 0, 0, 0, 0)
}

function parseMs(iso: string | null | undefined): number | null {
  if (!iso) return null
  const ms = Date.parse(iso)
  return Number.isFinite(ms) ? ms : null
}

export interface GanttBarGeometry {
  taskId: string
  hasPlannedStart: boolean
  isDerivedFromDue: boolean
  isUnscheduled: boolean
  startMs: number
  endMs: number
  leftPx: number
  widthPx: number
  dueMs: number | null
  dueLeftPx: number | null
}

export interface GanttTimelineBounds {
  startMs: number
  endMs: number
  totalDays: number
  totalWidthPx: number
  todayLeftPx: number
  ticks: GanttTimelineTick[]
}

export interface GanttTimelineTick {
  key: string
  ms: number
  leftPx: number
  widthPx: number
  label: string
  isWeekend: boolean
}

export function getTaskSpan(row: GanttTaskRow, fallbackNowMs: number): {
  startMs: number
  endMs: number
  hasPlannedStart: boolean
  isDerivedFromDue: boolean
  isUnscheduled: boolean
  dueMs: number | null
} {
  const plannedMs = parseMs(row.planned_start_at)
  const dueMs = parseMs(row.due_at)
  const estMs = Math.max(HOUR_MS, (row.estimated_seconds ?? DEFAULT_ESTIMATED_SECONDS) * 1000)

  if (plannedMs !== null) {
    return {
      startMs: plannedMs,
      endMs: plannedMs + estMs,
      hasPlannedStart: true,
      isDerivedFromDue: false,
      isUnscheduled: false,
      dueMs,
    }
  }
  if (dueMs !== null) {
    return {
      startMs: dueMs - estMs,
      endMs: dueMs,
      hasPlannedStart: false,
      isDerivedFromDue: true,
      isUnscheduled: false,
      dueMs,
    }
  }
  const anchor = startOfUtcDay(fallbackNowMs)
  return {
    startMs: anchor,
    endMs: anchor + estMs,
    hasPlannedStart: false,
    isDerivedFromDue: false,
    isUnscheduled: true,
    dueMs: null,
  }
}

export function computeTimelineBounds(
  tasks: readonly GanttTaskRow[],
  scale: GanttScale,
  todayMs: number,
  zone: string,
): GanttTimelineBounds {
  const config = getScaleConfig(scale)
  let minMs = startOfUtcDay(todayMs) - 3 * DAY_MS
  let maxMs = startOfUtcDay(todayMs) + 14 * DAY_MS

  for (const row of tasks) {
    const span = getTaskSpan(row, todayMs)
    if (!span.isUnscheduled) {
      if (span.startMs < minMs) minMs = span.startMs
      if (span.endMs > maxMs) maxMs = span.endMs
    }
    if (span.dueMs !== null && span.dueMs > maxMs) {
      maxMs = span.dueMs
    }
  }

  const padBeforeDays = scale === 'day' ? 2 : scale === 'week' ? 4 : 7
  const padAfterDays = scale === 'day' ? 4 : scale === 'week' ? 7 : 14
  const startMs = startOfUtcDay(minMs) - padBeforeDays * DAY_MS
  const endMs = startOfUtcDay(maxMs) + padAfterDays * DAY_MS
  const totalDays = Math.max(14, Math.ceil((endMs - startMs) / DAY_MS))
  const totalWidthPx = Math.round(totalDays * config.pxPerDay)
  const todayLeftPx = Math.round(((todayMs - startMs) / DAY_MS) * config.pxPerDay)

  const ticks: GanttTimelineTick[] = []
  const formatter = createDateFormatter(zone, scale)
  for (let dayOffset = 0; dayOffset < totalDays; dayOffset += config.tickDays) {
    const tickMs = startMs + dayOffset * DAY_MS
    const spanDays = Math.min(config.tickDays, totalDays - dayOffset)
    const dow = new Date(tickMs).getUTCDay()
    ticks.push({
      key: `${scale}-${tickMs}`,
      ms: tickMs,
      leftPx: Math.round(dayOffset * config.pxPerDay),
      widthPx: Math.round(spanDays * config.pxPerDay),
      label: formatter(tickMs),
      isWeekend: scale === 'day' && (dow === 0 || dow === 6),
    })
  }

  return {
    startMs,
    endMs: startMs + totalDays * DAY_MS,
    totalDays,
    totalWidthPx,
    todayLeftPx,
    ticks,
  }
}

function createDateFormatter(zone: string, scale: GanttScale): (ms: number) => string {
  try {
    const options: Intl.DateTimeFormatOptions =
      scale === 'month'
        ? { month: 'short', year: '2-digit', timeZone: zone }
        : { day: 'numeric', month: 'short', timeZone: zone }
    const fmt = new Intl.DateTimeFormat('ru-RU', options)
    return (ms: number) => fmt.format(new Date(ms))
  } catch {
    const fmt = new Intl.DateTimeFormat('ru-RU', { day: 'numeric', month: 'short' })
    return (ms: number) => fmt.format(new Date(ms))
  }
}

export function computeBarGeometry(
  row: GanttTaskRow,
  bounds: GanttTimelineBounds,
  scale: GanttScale,
  todayMs: number,
  override?: { startIso: string; endIso?: string; estimatedSeconds: number } | null,
): GanttBarGeometry {
  const config = getScaleConfig(scale)
  const base = getTaskSpan(row, todayMs)
  const overrideStartMs = override ? parseMs(override.startIso) : null
  const overrideEstMs = override ? Math.max(HOUR_MS, override.estimatedSeconds * 1000) : null

  const startMs = overrideStartMs ?? base.startMs
  const endMs = overrideStartMs !== null && overrideEstMs !== null
    ? parseMs(override?.endIso) ?? (overrideStartMs + overrideEstMs)
    : base.endMs
  const leftPx = Math.round(((startMs - bounds.startMs) / DAY_MS) * config.pxPerDay)
  const rawWidth = Math.round(((endMs - startMs) / DAY_MS) * config.pxPerDay)
  // Ghost bars are passive. Only interactive bars need a minimum hit area.
  const widthPx = Math.max(override?.endIso ? 1 : 16, rawWidth)
  const dueLeftPx = base.dueMs !== null
    ? Math.round(((base.dueMs - bounds.startMs) / DAY_MS) * config.pxPerDay)
    : null

  return {
    taskId: row.id,
    hasPlannedStart: overrideStartMs !== null ? true : base.hasPlannedStart,
    isDerivedFromDue: overrideStartMs !== null ? false : base.isDerivedFromDue,
    isUnscheduled: overrideStartMs !== null ? false : base.isUnscheduled,
    startMs,
    endMs,
    leftPx,
    widthPx,
    dueMs: base.dueMs,
    dueLeftPx,
  }
}

export interface GanttDependencyLine {
  id: string
  predecessorId: string
  successorId: string
  type: GanttDependencyEdge['dependency_type']
  lagMinutes: number
  label: string
  path: string
  isCycle: boolean
}

export function computeDependencyLines(
  edges: readonly GanttDependencyEdge[],
  bars: ReadonlyMap<string, GanttBarGeometry>,
  rowIndexById: ReadonlyMap<string, number>,
  cycleEdgeIds: ReadonlySet<string> = new Set(),
): GanttDependencyLine[] {
  const lines: GanttDependencyLine[] = []
  for (const edge of edges) {
    const fromBar = bars.get(edge.predecessor_task_id)
    const toBar = bars.get(edge.successor_task_id)
    const fromRow = rowIndexById.get(edge.predecessor_task_id)
    const toRow = rowIndexById.get(edge.successor_task_id)
    if (!fromBar || !toBar || fromRow === undefined || toRow === undefined) continue

    const y1 = fromRow * GANTT_ROW_HEIGHT + GANTT_ROW_HEIGHT / 2
    const y2 = toRow * GANTT_ROW_HEIGHT + GANTT_ROW_HEIGHT / 2

    const fromStart = edge.dependency_type === 'SS' || edge.dependency_type === 'SF'
    const toFinish = edge.dependency_type === 'FF' || edge.dependency_type === 'SF'

    const x1 = fromStart ? fromBar.leftPx : fromBar.leftPx + fromBar.widthPx
    const x2 = toFinish ? toBar.leftPx + toBar.widthPx : toBar.leftPx

    const dirOut = fromStart ? -10 : 10
    const dirIn = toFinish ? 10 : -10
    const midY = y1 + (y2 - y1) / 2
    const path = x1 + dirOut * 2 <= x2 && !fromStart && !toFinish
      ? `M ${x1} ${y1} H ${x1 + (x2 - x1) / 2} V ${y2} H ${x2}`
      : `M ${x1} ${y1} H ${x1 + dirOut} V ${midY} H ${x2 + dirIn} V ${y2} H ${x2}`

    lines.push({
      id: edge.id,
      predecessorId: edge.predecessor_task_id,
      successorId: edge.successor_task_id,
      type: edge.dependency_type,
      lagMinutes: edge.lag_minutes,
      label: formatDependencyLabel(edge),
      path,
      isCycle: cycleEdgeIds.has(edge.id),
    })
  }
  return lines
}

export function snapMs(ms: number, snapHours: number): number {
  const stepMs = Math.max(1, snapHours) * HOUR_MS
  return Math.round(ms / stepMs) * stepMs
}

export function pixelDeltaToShiftMs(deltaPx: number, pxPerDay: number, snapHours: number): number {
  if (!Number.isFinite(deltaPx) || !Number.isFinite(pxPerDay) || pxPerDay <= 0) return 0
  const rawMs = (deltaPx / pxPerDay) * DAY_MS
  return snapMs(rawMs, snapHours)
}

export function shiftIsoByMs(iso: string, deltaMs: number): string {
  const base = parseMs(iso) ?? Date.now()
  return new Date(base + deltaMs).toISOString()
}

export function formatDurationHours(seconds: number | null | undefined): string {
  if (seconds == null || !Number.isFinite(seconds)) return '—'
  const hours = seconds / 3600
  return Number.isInteger(hours) ? `${hours} ч` : `${hours.toFixed(1)} ч`
}

export function formatDeltaLabel(previousIso: string | null | undefined, nextIso: string | null | undefined): string {
  const prev = parseMs(previousIso)
  const next = parseMs(nextIso)
  if (prev === null || next === null) return 'новая дата'
  const diffMs = next - prev
  if (Math.abs(diffMs) < 60_000) return 'без сдвига'
  const sign = diffMs > 0 ? '+' : '−'
  const absHours = Math.round(Math.abs(diffMs) / HOUR_MS)
  if (absHours >= 24 && absHours % 24 === 0) {
    return `${sign}${absHours / 24} дн.`
  }
  if (absHours >= 24) {
    const days = Math.floor(absHours / 24)
    const hours = absHours % 24
    return `${sign}${days} дн. ${hours} ч`
  }
  if (absHours >= 1) return `${sign}${absHours} ч`
  const mins = Math.round(Math.abs(diffMs) / 60_000)
  return `${sign}${mins} мин.`
}

export function formatGanttDate(iso: string | null | undefined, zone = 'Europe/Moscow', withTime = false): string {
  const ms = parseMs(iso)
  if (ms === null) return '—'
  try {
    const options: Intl.DateTimeFormatOptions = withTime
      ? { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', timeZone: zone }
      : { day: 'numeric', month: 'short', timeZone: zone }
    return new Intl.DateTimeFormat('ru-RU', options).format(new Date(ms))
  } catch {
    return new Date(ms).toLocaleDateString('ru-RU', { day: 'numeric', month: 'short' })
  }
}

export function toDatetimeLocalInput(iso: string | null | undefined, zone = 'Europe/Moscow'): string {
  const ms = parseMs(iso)
  if (ms === null) return ''
  const formatter = new Intl.DateTimeFormat('en-CA', {
    timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
  })
  const parts = Object.fromEntries(formatter.formatToParts(ms).map(({ type, value }) => [type, value]))
  return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`
}

export function fromDatetimeLocalInput(value: string, zone = 'Europe/Moscow'): string | null {
  const wallTime = Date.parse(value + ':00Z')
  if (!Number.isFinite(wallTime)) return null
  // Resolve the offset at the target instant and reject skipped local times.
  let instant = wallTime
  for (let i = 0; i < 3; i++) {
    const iso = new Date(instant).toISOString()
    const local = toDatetimeLocalInput(iso, zone)
    if (local === value) return iso
    instant += wallTime - Date.parse(local + ':00Z')
  }
  return null
}

export interface GanttPreviewDeltaRow extends ScheduleImpact {
  title: string
  startDeltaLabel: string
  durationHoursLabel: string
  duePreserved: boolean
}

export function computePreviewDeltas(
  impacts: readonly ScheduleImpact[],
  tasks: readonly GanttTaskRow[],
): GanttPreviewDeltaRow[] {
  const byId = new Map(tasks.map((t) => [t.id, t]))
  return impacts.map((impact) => {
    const original = byId.get(impact.task_id)
    const previousStart = impact.previous_planned_start_at ?? original?.planned_start_at ?? null
    return {
      ...impact,
      title: original?.title ?? impact.task_id,
      startDeltaLabel: formatDeltaLabel(previousStart, impact.planned_start_at),
      durationHoursLabel: formatDurationHours(impact.estimated_seconds),
      duePreserved: original ? (original.due_at ?? null) === (impact.due_at ?? null) : true,
    }
  })
}

export interface GanttChronologyItem {
  row: GanttTaskRow
  sortMs: number
  relations: GanttRelationBadge[]
}

export function buildChronologyRows(
  tasks: readonly GanttTaskRow[],
  edges: readonly GanttDependencyEdge[],
  cycleEdgeIds: ReadonlySet<string> = new Set(),
): GanttChronologyItem[] {
  return [...tasks]
    .map((row) => ({
      row,
      sortMs: parseMs(row.planned_start_at) ?? parseMs(row.due_at) ?? Number.MAX_SAFE_INTEGER,
      relations: getTaskRelations(row.id, tasks, edges, cycleEdgeIds),
    }))
    .sort((a, b) => a.sortMs - b.sortMs || a.row.title.localeCompare(b.row.title, 'ru'))
}

export interface GanttErrorInfo {
  code: string | null
  message: string
  conflict: boolean
  retryPreview: boolean
}

export function describeGanttError(
  error: unknown,
  tasks: readonly GanttTaskRow[] = [],
  edges: readonly GanttDependencyEdge[] = [],
): GanttErrorInfo {
  const raw = (error && typeof error === 'object' ? error : {}) as {
    status?: unknown
    errorCode?: unknown
    error_code?: unknown
  }
  const code =
    typeof raw.errorCode === 'string' && raw.errorCode
      ? raw.errorCode
      : typeof raw.error_code === 'string' && raw.error_code
        ? raw.error_code
        : null

  if (code === 'tasks.dependency_cycle_detected') {
    const cycle = findDependencyCycle(edges, tasks)
    return {
      code,
      message: cycle
        ? `Перенос отклонён: обнаружен цикл зависимостей (${cycle.description}). Даты не изменены.`
        : 'Перенос отклонён: в графе зависимостей обнаружен цикл. Даты не изменены.',
      conflict: false,
      retryPreview: false,
    }
  }
  if (code === 'tasks.schedule_hidden_dependency') {
    return {
      code,
      message: 'Перенос заблокирован: в цепочке есть скрытый или недоступный предшественник. Даты не изменены.',
      conflict: false,
      retryPreview: false,
    }
  }
  if (code === 'tasks.stale_version') {
    return {
      code,
      message: 'Одна из затронутых задач изменилась после предпросмотра. Повторите расчёт перед применением.',
      conflict: true,
      retryPreview: true,
    }
  }
  if (code === 'tasks.schedule_graph_changed') {
    return {
      code,
      message: 'Граф зависимостей изменился после предпросмотра. Повторите расчёт — даты не сохранены.',
      conflict: true,
      retryPreview: true,
    }
  }
  if (code === 'tasks.schedule_calendar_changed') {
    return {
      code,
      message: 'Рабочий календарь изменился после предпросмотра. Повторите расчёт — даты не сохранены.',
      conflict: true,
      retryPreview: true,
    }
  }
  if (code === 'tasks.schedule_graph_too_large') {
    return {
      code,
      message: 'Граф зависимостей превышает допустимый размер для массового переноса.',
      conflict: false,
      retryPreview: false,
    }
  }
  if (code === 'tasks.schedule_invalid_token' || code === 'tasks.schedule_token_mismatch') {
    return {
      code,
      message: 'План переноса устарел или не относится к этой задаче. Выполните предпросмотр заново.',
      conflict: true,
      retryPreview: true,
    }
  }

  const base = describeTaskError(error, 'Не удалось рассчитать перенос расписания.')
  const conflict = base.status === 409 && base.code !== 'command_in_progress'
  return {
    code: base.code,
    message: base.message,
    conflict,
    retryPreview: conflict,
  }
}
