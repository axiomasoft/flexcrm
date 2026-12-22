<script setup lang="ts">
import { computed, nextTick, onScopeDispose, ref, useTemplateRef, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { FxBadge, FxEmpty, FxSelect, FxSpin, FxTable, FxTag } from '~/components/ui/controls'
import { getApiClient } from '~/core/api/clientSingleton'
import { unavailable } from '~/core/api/cellTransport'
import { useSessionStore } from '~/stores/session.store'
import {
  buildChronologyRows,
  computeBarGeometry,
  computeDependencyLines,
  computePreviewDeltas,
  computeTimelineBounds,
  DAY_MS,
  DEFAULT_ESTIMATED_SECONDS,
  describeGanttError,
  findDependencyCycle,
  formatDurationHours,
  formatGanttDate,
  fromDatetimeLocalInput,
  GANTT_HEADER_HEIGHT,
  GANTT_ROW_HEIGHT,
  GANTT_SCALE_OPTIONS,
  getScaleConfig,
  getTaskRelations,
  getTaskSpan,
  HOUR_MS,
  pixelDeltaToShiftMs,
  shiftIsoByMs,
  toDatetimeLocalInput,
  type GanttBarGeometry,
  type GanttDependencyEdge,
  type GanttScale,
  type GanttTaskRow,
  type ScheduleImpact,
} from './taskGantt'

export type { GanttDependencyEdge, GanttTaskRow, ScheduleImpact } from './taskGantt'

const props = withDefaults(
  defineProps<{
    projectId?: string
    q?: string
    status?: string
    role?: string
    actorId?: string
    sortByDue?: boolean
    zone?: string
    bulkShiftEnabled?: boolean
    items?: GanttTaskRow[]
    dependencies?: GanttDependencyEdge[]
    autoLoad?: boolean
    todayIso?: string
  }>(),
  {
    projectId: '',
    zone: 'Europe/Moscow',
    bulkShiftEnabled: true,
    items: () => [],
    dependencies: () => [],
    autoLoad: false,
    todayIso: '',
  },
)

const emit = defineEmits<{
  applied: [updated: ScheduleImpact[]]
  close: []
  openTask: [taskId: string]
}>()

const session = useSessionStore()
const rootRef = useTemplateRef<HTMLElement>('rootRef')
const previewRef = useTemplateRef<HTMLElement>('previewRef')
const applying = ref(false)
const previewRequest = ref<AbortController | null>(null)
const loading = computed(() => applying.value || !!previewRequest.value)
const windowLoading = ref(false)
const windowNotice = ref<string | null>(null)
const error = ref<string | null>(null)
const errorRetryPreview = ref(false)
const selectedZone = ref(props.zone)
const selectedScale = ref<GanttScale>('week')
const mobileMode = ref<'chronology' | 'diagram'>('chronology')

const loadedItems = ref<GanttTaskRow[] | null>(null)
const loadedDependencies = ref<GanttDependencyEdge[] | null>(null)

const previewImpacts = ref<ScheduleImpact[]>([])
const planToken = ref<string | null>(null)
const previewVersions = ref<Record<string, number>>({})
const activeTaskId = ref<string | null>(null)
const lastPreviewRequest = ref<{
  taskId: string
  plannedStartAt: string
  estimatedSeconds: number
} | null>(null)
const applyIdempotencyKey = ref<string | null>(null)

// Non-mouse editor & keyboard draft state
const editorTaskId = ref<string | null>(null)
const editorStartLocal = ref('')
const editorDurationHours = ref(1)
const draftByTask = ref<Record<string, { startIso: string; estimatedSeconds: number }>>({})
let lastTriggerEl: HTMLElement | null = null

// Pointer drag state (mouse / touch)
interface ActiveDrag {
  taskId: string
  kind: 'move' | 'resize'
  startClientX: number
  baseStartIso: string
  baseEstimatedSeconds: number
  pointerId: number
}
const activeDrag = ref<ActiveDrag | null>(null)

const zoneOptions = [
  { label: 'Europe/Moscow (MSK)', value: 'Europe/Moscow' },
  { label: 'UTC', value: 'UTC' },
]

const scaleOptions = GANTT_SCALE_OPTIONS.map((item) => ({
  id: item.id,
  label: item.label,
}))

// The window API accepts a single literal stage. Workspace tabs group several stages.
const effectiveItems = computed<GanttTaskRow[]>(() => {
  if (!loadedItems.value) return props.items
  const rows = loadedItems.value.filter((row) => {
    if (props.role === 'self' && (!props.actorId || row.assignee_id !== props.actorId)) return false
    if (props.role === 'author' && (!props.actorId || row.author_id !== props.actorId)) return false
    const closed = row.status === 'done' || row.status === 'cancelled'
    if (props.status === 'open') return !closed
    if (props.status === 'done') return closed
    if (props.status === 'late') return !closed && !!row.due_at && Date.parse(row.due_at) < todayMs.value
    return true
  })
  if (props.sortByDue) {
    const due = (row: GanttTaskRow) => row.due_at ? Date.parse(row.due_at) : Infinity
    rows.sort((a, b) => due(a) - due(b))
  }
  return rows
})

const effectiveDependencies = computed<GanttDependencyEdge[]>(() => {
  if (!loadedDependencies.value) return props.dependencies
  const visible = new Set(effectiveItems.value.map((row) => row.id))
  return loadedDependencies.value.filter((edge) =>
    visible.has(edge.predecessor_task_id) && visible.has(edge.successor_task_id))
})

const todayMs = computed(() => {
  const parsed = props.todayIso ? Date.parse(props.todayIso) : Number.NaN
  return Number.isFinite(parsed) ? parsed : Date.now()
})

const cycleInfo = computed(() =>
  findDependencyCycle(effectiveDependencies.value, effectiveItems.value),
)

const cycleEdgeIds = computed(() => new Set(cycleInfo.value?.edgeIds ?? []))

const dependencyBySuccessor = computed(() => {
  const map = new Map<string, GanttDependencyEdge[]>()
  for (const dep of effectiveDependencies.value) {
    const list = map.get(dep.successor_task_id) ?? []
    list.push(dep)
    map.set(dep.successor_task_id, list)
  }
  return map
})

const previewByTaskId = computed(() => {
  const map = new Map<string, ScheduleImpact>()
  for (const impact of previewImpacts.value) {
    map.set(impact.task_id, impact)
  }
  return map
})

const previewDeltaRows = computed(() =>
  computePreviewDeltas(previewImpacts.value, effectiveItems.value),
)

const timelineBounds = computed(() =>
  computeTimelineBounds(effectiveItems.value, selectedScale.value, todayMs.value, selectedZone.value),
)

const rowIndexById = computed(() => {
  const map = new Map<string, number>()
  effectiveItems.value.forEach((row, index) => map.set(row.id, index))
  return map
})

const barGeometries = computed(() => {
  const map = new Map<string, GanttBarGeometry>()
  for (const row of effectiveItems.value) {
    const draft = draftByTask.value[row.id] ?? null
    map.set(
      row.id,
      computeBarGeometry(row, timelineBounds.value, selectedScale.value, todayMs.value, draft),
    )
  }
  return map
})

const previewGhostGeometries = computed(() => {
  const map = new Map<string, GanttBarGeometry>()
  for (const row of effectiveItems.value) {
    const impact = previewByTaskId.value.get(row.id)
    if (!impact) continue
    map.set(
      row.id,
      computeBarGeometry(row, timelineBounds.value, selectedScale.value, todayMs.value, {
        startIso: impact.planned_start_at,
        endIso: impact.planned_end_at,
        estimatedSeconds: impact.estimated_seconds,
      }),
    )
  }
  return map
})

const dependencyLines = computed(() =>
  computeDependencyLines(
    effectiveDependencies.value,
    barGeometries.value,
    rowIndexById.value,
    cycleEdgeIds.value,
  ),
)

const chronologyRows = computed(() =>
  buildChronologyRows(effectiveItems.value, effectiveDependencies.value, cycleEdgeIds.value),
)

const editorTask = computed(() =>
  editorTaskId.value ? effectiveItems.value.find((row) => row.id === editorTaskId.value) ?? null : null,
)

const activeTask = computed(() =>
  activeTaskId.value ? effectiveItems.value.find((row) => row.id === activeTaskId.value) ?? null : null,
)

const svgHeight = computed(() =>
  Math.max(GANTT_ROW_HEIGHT, effectiveItems.value.length * GANTT_ROW_HEIGHT),
)

const canEditRow = (row: GanttTaskRow): boolean =>
  props.bulkShiftEnabled && !windowLoading.value && !row.has_hidden_predecessor

function resolveBaseStartIso(row: GanttTaskRow): string {
  return draftByTask.value[row.id]?.startIso ?? originalStart(row)
}

function originalStart(row: GanttTaskRow): string {
  return new Date(getTaskSpan(row, todayMs.value).startMs).toISOString()
}

function displayedStart(row: GanttTaskRow) {
  if (!row.planned_start_at && !row.due_at && !draftByTask.value[row.id]) return null
  return resolveBaseStartIso(row)
}

function resolveBaseDuration(row: GanttTaskRow): number {
  return draftByTask.value[row.id]?.estimatedSeconds
    ?? row.estimated_seconds
    ?? DEFAULT_ESTIMATED_SECONDS
}

function rowRelations(taskId: string) {
  return getTaskRelations(taskId, effectiveItems.value, effectiveDependencies.value, cycleEdgeIds.value)
}

function overlapCursor(previous: GanttTaskRow[], next: GanttTaskRow[], cursor: string | undefined, limit: number) {
  if (!next.length || previous.length !== limit || previous.at(-1)?.id !== cursor) return
  const hidden = (row: GanttTaskRow) => row.has_hidden_predecessor
  // Include as much of the preceding page as possible for the first missing link.
  const incoming = next.findIndex(hidden)
  if (incoming >= 0) return previous[incoming]?.id
  const outgoing = previous.findLastIndex(hidden)
  if (outgoing > 0) return previous[Math.min(outgoing, next.length) - 1]?.id
}

function windowDate(offset: number) {
  return toDatetimeLocalInput(new Date(todayMs.value + offset * DAY_MS).toISOString(), selectedZone.value).slice(0, 10)
}
const fromDate = ref(windowDate(-14))
const untilDate = ref(windowDate(60))
let windowAbort: AbortController | undefined
async function loadScheduleWindow() {
  windowAbort?.abort()
  windowLoading.value = false
  windowNotice.value = null
  loadedItems.value = null
  loadedDependencies.value = null
  if (!props.autoLoad) return
  const from = fromDatetimeLocalInput(fromDate.value + 'T00:00', selectedZone.value)
  const lastMinute = fromDatetimeLocalInput(untilDate.value + 'T23:59', selectedZone.value)
  if (!from || !lastMinute || from > lastMinute) {
    loadedItems.value = []
    windowNotice.value = 'Проверьте начало и конец диапазона.'
    return
  }
  const call = getApiClient().call
  if (!call) {
    windowNotice.value = 'Показаны задачи текущего списка. Загрузка окна зависимостей недоступна.'
    return
  }
  windowAbort = new AbortController()
  const signal = windowAbort.signal
  const context = session.contextHeaders
  const params = {
    projectId: props.projectId || undefined,
    from, until: new Date(Date.parse(lastMinute) + 59999).toISOString(),
    q: props.q || undefined, limit: 50,
  }
  const readPage = async (cursor?: string) => {
    const { data } = await call('tasks.schedule.read_window', { ...params, cursor }, context, signal)
    signal.throwIfAborted()
    return data
  }
  windowLoading.value = true
  try {
    const rows = new Map<string, GanttTaskRow>()
    const edges = new Map<string, GanttDependencyEdge>()
    const seen = new Set<string>()
    let cursor: string | undefined
    let previous: GanttTaskRow[] = []
    do {
      const page = await readPage(cursor)
      for (const row of page.items) rows.set(row.id, row)
      for (const edge of page.dependencies) edges.set(edge.id, edge)

      // The CRM returns only edges whose endpoints share a page. For its ID cursor,
      // reread across the boundary when either page reports a missing predecessor.
      const split = overlapCursor(previous, page.items, cursor, params.limit)
      if (split) {
        const overlap = await readPage(split)
        for (const edge of overlap.dependencies) edges.set(edge.id, edge)
        for (const row of overlap.items) {
          const known = rows.get(row.id)
          if (known && known.version === row.version && !row.has_hidden_predecessor) {
            rows.set(row.id, row)
          }
        }
      }
      previous = page.items
      cursor = page.next_cursor || undefined
      if (cursor && seen.has(cursor)) throw new Error('Повтор курсора расписания.')
      if (cursor) seen.add(cursor)
    } while (cursor)
    if (signal.aborted) return
    loadedItems.value = [...rows.values()]
    loadedDependencies.value = [...edges.values()]
  } catch {
    if (signal.aborted) return
    windowNotice.value =
      'Окно зависимостей с сервера сейчас недоступно — показан план по текущим задачам списка.'
  } finally {
    if (!signal.aborted) windowLoading.value = false
  }
}

watch(
  () => [props.autoLoad, props.projectId, props.q, props.status, props.role, props.actorId,
    fromDate.value, untilDate.value, selectedZone.value, session.queryScope],
  () => {
    cancelPreview()
    void loadScheduleWindow()
  },
  { immediate: true },
)

watch(
  () => props.zone,
  (nextZone) => {
    selectedZone.value = nextZone
  },
)

onScopeDispose(() => {
  previewRequest.value?.abort()
  windowAbort?.abort()
  cleanupPointerListeners()
})

function invalidatePlan() {
  previewRequest.value?.abort()
  previewRequest.value = null
  previewImpacts.value = []
  planToken.value = null
  previewVersions.value = {}
  activeTaskId.value = null
  lastPreviewRequest.value = null
  applyIdempotencyKey.value = null
  error.value = null
  errorRetryPreview.value = false
}

function setDraft(taskId: string, startIso: string, estimatedSeconds: number) {
  // A plan covers a single root change. Never leave another draft under its token.
  invalidatePlan()
  draftByTask.value = {
    [taskId]: { startIso, estimatedSeconds: Math.max(0, Math.round(estimatedSeconds)) },
  }
}

function clearDraft() {
  draftByTask.value = {}
}

function focusBackToTrigger() {
  const trigger = lastTriggerEl
  lastTriggerEl = null
  void nextTick(() => {
    if (trigger && trigger.isConnected) {
      trigger.focus({ preventScroll: true })
    }
  })
}

function openEditor(row: GanttTaskRow, event?: Event) {
  if (!canEditRow(row) || loading.value || activeDrag.value) return
  if (event?.currentTarget instanceof HTMLElement) {
    lastTriggerEl = event.currentTarget
  }
  invalidatePlan()
  if (!draftByTask.value[row.id]) clearDraft()
  editorTaskId.value = row.id
  editorStartLocal.value = toDatetimeLocalInput(resolveBaseStartIso(row), selectedZone.value)
  editorDurationHours.value = Math.max(
    0,
    Math.round((resolveBaseDuration(row) / 3600) * 10) / 10,
  )
}

function shiftEditorStart(deltaDays: number) {
  const currentIso = fromDatetimeLocalInput(editorStartLocal.value, selectedZone.value)
    ?? (editorTask.value ? resolveBaseStartIso(editorTask.value) : new Date(todayMs.value).toISOString())
  const shifted = shiftIsoByMs(currentIso, deltaDays * DAY_MS)
  editorStartLocal.value = toDatetimeLocalInput(shifted, selectedZone.value)
  if (editorTask.value) {
    setDraft(editorTask.value.id, shifted, Math.max(0, editorDurationHours.value * 3600))
  }
}

function shiftEditorDuration(deltaHours: number) {
  const next = Math.max(0, Math.round((editorDurationHours.value + deltaHours) * 10) / 10)
  editorDurationHours.value = next
  const currentIso = fromDatetimeLocalInput(editorStartLocal.value, selectedZone.value)
  if (editorTask.value && currentIso) {
    setDraft(editorTask.value.id, currentIso, Math.round(next * 3600))
  }
}

async function submitEditorPreview() {
  const row = editorTask.value
  if (!row) return
  const iso = fromDatetimeLocalInput(editorStartLocal.value, selectedZone.value)
  if (!iso) {
    error.value = 'Укажите корректную дату и время начала.'
    errorRetryPreview.value = false
    return
  }
  const estimatedSeconds = Math.max(0, Math.round(editorDurationHours.value * 3600))
  await requestPreview(row, iso, estimatedSeconds)
}

async function requestPreview(task: GanttTaskRow, plannedStartAt: string, estimatedSeconds: number) {
  if (applying.value) return
  // The initiating form is removed while the request runs. Keep Escape reachable.
  rootRef.value?.focus({ preventScroll: true })
  editorTaskId.value = null
  let rejection: string | undefined
  if (!props.bulkShiftEnabled) {
    rejection = 'Режим только чтения зависимостей: массовый перенос отключён.'
  } else if (task.has_hidden_predecessor) {
    rejection = `Перенос задачи «${task.title}» заблокирован: обнаружен скрытый или недоступный предшественник. Даты не изменены.`
  } else if (cycleInfo.value) {
    rejection = `Перенос отклонён: обнаружен цикл зависимостей (${cycleInfo.value.description}). Даты не изменены.`
  }
  if (rejection) {
    invalidatePlan()
    clearDraft()
    error.value = rejection
    return
  }

  setDraft(task.id, plannedStartAt, estimatedSeconds)
  lastPreviewRequest.value = { taskId: task.id, plannedStartAt, estimatedSeconds }
  const controller = new AbortController()
  previewRequest.value = controller

  try {
    const call = getApiClient().call
    if (!call) throw unavailable()
    const res = await call(
      'tasks.schedule.preview',
      {
        taskId: task.id,
        change: { plannedStartAt, estimatedSeconds },
        zone: selectedZone.value,
      },
      {
        ...session.contextHeaders,
        idempotencyKey: crypto.randomUUID(),
      },
      controller.signal,
    )
    if (controller.signal.aborted) return
    activeTaskId.value = task.id
    previewImpacts.value = res.data.impacts ?? []
    planToken.value = res.data.planToken ?? null
    previewVersions.value = res.data.versions ?? {}
    applyIdempotencyKey.value = crypto.randomUUID()
    void nextTick(() => {
      if (!controller.signal.aborted && document.activeElement === rootRef.value) previewRef.value?.focus()
    })
  } catch (err) {
    if (controller.signal.aborted) return
    const info = describeGanttError(err, effectiveItems.value, effectiveDependencies.value)
    error.value = info.message
    errorRetryPreview.value = info.retryPreview
    clearDraft()
  } finally {
    if (!controller.signal.aborted) previewRequest.value = null
  }
}

async function retryLastPreview() {
  const req = lastPreviewRequest.value
  if (!req) return
  const task = effectiveItems.value.find((item) => item.id === req.taskId)
  if (!task) return
  await requestPreview(task, req.plannedStartAt, req.estimatedSeconds)
}

async function confirmApply() {
  if (loading.value || !props.bulkShiftEnabled || !activeTaskId.value || !planToken.value) return
  error.value = null
  errorRetryPreview.value = false
  applying.value = true
  const idemKey = applyIdempotencyKey.value ?? crypto.randomUUID()
  applyIdempotencyKey.value = idemKey

  try {
    const call = getApiClient().call
    if (!call) throw unavailable()
    const res = await call(
      'tasks.schedule.apply',
      {
        id: activeTaskId.value,
        planToken: planToken.value,
        expectedVersions: previewVersions.value,
      },
      {
        ...session.contextHeaders,
        idempotencyKey: idemKey,
      },
    )
    const updated: ScheduleImpact[] = res.data.updated ?? []
    invalidatePlan()
    clearDraft()
    emit('applied', updated)
    if (props.autoLoad) {
      void loadScheduleWindow()
    }
    focusBackToTrigger()
  } catch (err) {
    const info = describeGanttError(err, effectiveItems.value, effectiveDependencies.value)
    error.value = info.message
    errorRetryPreview.value = info.retryPreview
    if (info.conflict) {
      // Invalidate stale plan token so user cannot blindly re-submit conflicting versions.
      planToken.value = null
      applyIdempotencyKey.value = null
      clearDraft()
    }
  } finally {
    applying.value = false
  }
}

function cancelPreview() {
  if (applying.value) return
  cleanupPointerListeners()
  activeDrag.value = null
  invalidatePlan()
  editorTaskId.value = null
  clearDraft()
  focusBackToTrigger()
}

function handleEscape() {
  if (loading.value || activeDrag.value || previewImpacts.value.length ||
      editorTaskId.value || Object.keys(draftByTask.value).length) {
    cancelPreview()
    return
  }
  emit('close')
}

function handleBarKeydown(row: GanttTaskRow, event: KeyboardEvent) {
  if (!canEditRow(row) || loading.value || activeDrag.value) return
  if (editorTaskId.value) return
  if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
    event.preventDefault()
    if (event.currentTarget instanceof HTMLElement) lastTriggerEl = event.currentTarget
    const dir = event.key === 'ArrowRight' ? 1 : -1
    const baseStart = resolveBaseStartIso(row)
    const baseDuration = resolveBaseDuration(row)
    if (event.shiftKey) {
      const nextDuration = Math.max(HOUR_MS / 1000, baseDuration + dir * 3600)
      setDraft(row.id, baseStart, nextDuration)
    } else {
      const nextStart = shiftIsoByMs(baseStart, dir * DAY_MS)
      setDraft(row.id, nextStart, baseDuration)
    }
    return
  }
  if (event.key === 'Enter' || event.key === ' ') {
    event.preventDefault()
    if (event.currentTarget instanceof HTMLElement) lastTriggerEl = event.currentTarget
    const draft = draftByTask.value[row.id]
    if (draft) {
      void requestPreview(row, draft.startIso, draft.estimatedSeconds)
    } else {
      openEditor(row, event)
    }
  }
}

function onPointerMove(event: PointerEvent) {
  const drag = activeDrag.value
  if (!drag || event.pointerId !== drag.pointerId) return
  const deltaPx = event.clientX - drag.startClientX
  const scaleConfig = getScaleConfig(selectedScale.value)
  const shiftMs = pixelDeltaToShiftMs(deltaPx, scaleConfig.pxPerDay, scaleConfig.snapHours)
  if (drag.kind === 'move') {
    setDraft(drag.taskId, shiftIsoByMs(drag.baseStartIso, shiftMs), drag.baseEstimatedSeconds)
  } else {
    const nextSeconds = Math.max(3600, Math.round(drag.baseEstimatedSeconds + shiftMs / 1000))
    setDraft(drag.taskId, drag.baseStartIso, nextSeconds)
  }
}

function cleanupPointerListeners() {
  if (typeof window === 'undefined') return
  window.removeEventListener('keydown', onDragKeydown)
  window.removeEventListener('pointermove', onPointerMove)
  window.removeEventListener('pointerup', onPointerUp)
  window.removeEventListener('pointercancel', onPointerCancel)
}

function onPointerUp(event: PointerEvent) {
  const drag = activeDrag.value
  if (!drag || event.pointerId !== drag.pointerId) return
  cleanupPointerListeners()
  activeDrag.value = null
  const draft = draftByTask.value[drag.taskId]
  if (!draft) return
  const changed = draft.startIso !== drag.baseStartIso || draft.estimatedSeconds !== drag.baseEstimatedSeconds
  if (!changed) {
    clearDraft()
    return
  }
  const row = effectiveItems.value.find((item) => item.id === drag.taskId)
  if (row) {
    void requestPreview(row, draft.startIso, draft.estimatedSeconds)
  }
}

function onPointerCancel(event: PointerEvent) {
  const drag = activeDrag.value
  if (!drag || event.pointerId !== drag.pointerId) return
  cleanupPointerListeners()
  activeDrag.value = null
  clearDraft()
}

function onDragKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape') cancelPreview()
}

function startBarDrag(row: GanttTaskRow, kind: 'move' | 'resize', event: PointerEvent) {
  if (!canEditRow(row) || loading.value || activeDrag.value || editorTaskId.value || event.button !== 0) return
  event.preventDefault()
  event.stopPropagation()
  if (event.currentTarget instanceof HTMLElement) {
    lastTriggerEl = event.currentTarget
  }
  invalidatePlan()
  activeDrag.value = {
    taskId: row.id,
    kind,
    startClientX: event.clientX,
    baseStartIso: resolveBaseStartIso(row),
    baseEstimatedSeconds: resolveBaseDuration(row),
    pointerId: event.pointerId,
  }
  if (typeof window !== 'undefined') {
    window.addEventListener('keydown', onDragKeydown)
    window.addEventListener('pointermove', onPointerMove)
    window.addEventListener('pointerup', onPointerUp)
    window.addEventListener('pointercancel', onPointerCancel)
  }
}

function barStyle(taskId: string) {
  const geom = barGeometries.value.get(taskId)
  if (!geom) return undefined
  return {
    left: `${geom.leftPx}px`,
    width: `${geom.widthPx}px`,
  }
}

function ghostStyle(taskId: string) {
  const geom = previewGhostGeometries.value.get(taskId)
  if (!geom) return undefined
  return {
    left: `${geom.leftPx}px`,
    width: `${geom.widthPx}px`,
  }
}

function dueMarkerStyle(taskId: string) {
  const geom = barGeometries.value.get(taskId)
  if (!geom || geom.dueLeftPx === null) return undefined
  return {
    left: `${geom.dueLeftPx}px`,
  }
}

function statusClass(status: string): string {
  if (status === 'done') return 'is-done'
  if (status === 'in_progress') return 'is-progress'
  if (status === 'review' || status === 'waiting') return 'is-warning'
  if (status === 'cancelled') return 'is-cancelled'
  return 'is-open'
}

defineExpose({ requestPreview, confirmApply, cancelPreview })
</script>

<template>
  <section
    ref="rootRef"
    tabindex="-1"
    class="task-gantt"
    data-testid="task-gantt"
    aria-label="Диаграмма Ганта"
    @keydown.escape="handleEscape"
  >
    <header class="task-gantt__toolbar">
      <div class="task-gantt__controls">
        <div class="task-gantt__scale" role="group" aria-label="Масштаб шкалы" data-testid="gantt-scale">
          <FxButton
            v-for="opt in scaleOptions"
            :key="opt.id"
            size="small"
            :type="selectedScale === opt.id ? 'primary' : 'default'"
            :aria-pressed="selectedScale === opt.id"
            :data-gantt-scale="opt.id"
            @click="selectedScale = opt.id"
          >
            {{ opt.label }}
          </FxButton>
        </div>
        <template v-if="autoLoad">
          <label class="task-gantt__field">
            С
            <input v-model="fromDate" type="date" :max="untilDate" :disabled="applying" data-gantt-from>
          </label>
          <label class="task-gantt__field">
            По
            <input v-model="untilDate" type="date" :min="fromDate" :disabled="applying" data-gantt-until>
          </label>
        </template>
        <FxSelect
          v-model:value="selectedZone"
          :disabled="applying"
          aria-label="Часовой пояс"
          :options="zoneOptions"
          size="small"
          class="task-gantt__zone"
        />
        <div class="task-gantt__mobile-switch" role="group" aria-label="Режим на телефоне">
          <FxButton
            size="small"
            :type="mobileMode === 'chronology' ? 'primary' : 'default'"
            data-testid="gantt-mobile-chronology"
            @click="mobileMode = 'chronology'"
          >
            Хронология
          </FxButton>
          <FxButton
            size="small"
            :type="mobileMode === 'diagram' ? 'primary' : 'default'"
            data-testid="gantt-mobile-mode"
            @click="mobileMode = 'diagram'"
          >
            Диаграмма
          </FxButton>
        </div>
      </div>

      <div class="task-gantt__badges">
        <FxTag v-if="!bulkShiftEnabled" type="warning" size="small" data-testid="gantt-readonly-tag">
          Только чтение зависимостей
        </FxTag>
        <FxTag v-else size="small" type="info">
          Перетащите полосу или используйте «Перенести»
        </FxTag>
      </div>
    </header>

    <FxAlert
      v-if="cycleInfo"
      type="error"
      :title="`Обнаружен цикл зависимостей: ${cycleInfo.description}`"
      data-testid="task-gantt-cycle-alert"
    >
      Автоматический перенос заблокирован, пока циклическая связь не будет устранена. Даты не изменены.
    </FxAlert>

    <FxAlert
      v-if="error"
      type="error"
      :title="error"
      data-testid="task-gantt-error"
    >
      <template v-if="errorRetryPreview && lastPreviewRequest">
        <FxButton size="tiny" type="primary" data-testid="gantt-retry-preview" @click="retryLastPreview">
          Повторить предпросмотр
        </FxButton>
      </template>
    </FxAlert>

    <FxAlert
      v-if="windowNotice"
      type="warning"
      :title="windowNotice"
      data-testid="task-gantt-window-notice"
    />

    <FxSpin :show="loading || windowLoading">
      <FxEmpty v-if="!effectiveItems.length" description="Нет задач в выбранном окне Ганта" />

      <template v-else>
        <!-- Mobile chronology view (shown by default on narrow viewports) -->
        <div
          class="task-gantt__chronology"
          :class="{ 'is-forced-visible': mobileMode === 'chronology', 'is-hidden-mobile': mobileMode === 'diagram' }"
          data-testid="task-gantt-chronology"
        >
          <article
            v-for="entry in chronologyRows"
            :key="entry.row.id"
            class="task-gantt__chrono-card"
            :data-gantt-chrono-task="entry.row.id"
          >
            <div class="task-gantt__chrono-head">
              <button
                type="button"
                class="task-gantt__task-link"
                @click="emit('openTask', entry.row.id)"
              >
                {{ entry.row.title }}
              </button>
              <FxBadge v-if="entry.row.recurrence_detached" value="отделена" />
            </div>

            <dl class="task-gantt__chrono-meta">
              <div>
                <dt>План</dt>
                <dd>{{ formatGanttDate(displayedStart(entry.row), selectedZone, true) }}</dd>
              </div>
              <div>
                <dt>Оценка</dt>
                <dd>{{ formatDurationHours(entry.row.estimated_seconds) }}</dd>
              </div>
              <div>
                <dt>Срок</dt>
                <dd>{{ formatGanttDate(entry.row.due_at, selectedZone, true) }}</dd>
              </div>
            </dl>

            <div class="task-gantt__chrono-relations">
              <FxTag v-if="entry.row.has_hidden_predecessor" type="warning" size="small">
                Скрытый предшественник
              </FxTag>
              <FxTag
                v-for="rel in entry.relations"
                :key="rel.id"
                :type="rel.isCycle ? 'error' : 'default'"
                size="small"
              >
                {{ rel.direction === 'in' ? '←' : '→' }} {{ rel.peerTitle }} ({{ rel.label }})
              </FxTag>
              <span v-if="!entry.relations.length && !entry.row.has_hidden_predecessor" class="muted">
                Без связей
              </span>
            </div>

            <div v-if="canEditRow(entry.row)" class="task-gantt__chrono-actions">
              <FxButton
                size="small"
                :data-gantt-chrono-edit="entry.row.id"
                @click="openEditor(entry.row, $event)"
              >
                Перенести
              </FxButton>
            </div>
          </article>
        </div>

        <!-- Desktop split view (pinned table left + synchronized scrollable timeline right) -->
        <div
          class="task-gantt__split"
          :class="{ 'is-forced-mobile-diagram': mobileMode === 'diagram' }"
        >
          <div class="task-gantt__left">
            <FxTable size="small" :bordered="false" data-testid="task-gantt-table" class="task-gantt__table">
              <thead>
                <tr :style="{ height: `${GANTT_HEADER_HEIGHT}px` }">
                  <th class="col-title">Задача</th>
                  <th class="col-start">План</th>
                  <th class="col-est">Оценка</th>
                  <th class="col-due">Срок</th>
                  <th class="col-deps">Связи</th>
                  <th class="col-actions">Действия</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="row in effectiveItems"
                  :key="row.id"
                  :data-gantt-task="row.id"
                  :class="{
                    'is-active': activeTaskId === row.id || editorTaskId === row.id,
                    'is-impacted': previewByTaskId.has(row.id) && activeTaskId !== row.id,
                  }"
                  :style="{ height: `${GANTT_ROW_HEIGHT}px` }"
                >
                  <td class="col-title">
                    <button
                      type="button"
                      class="task-gantt__task-link"
                      @click="emit('openTask', row.id)"
                    >
                      {{ row.title }}
                    </button>
                    <FxBadge v-if="row.recurrence_detached" value="отделена" />
                  </td>
                  <td class="col-start">
                    {{ formatGanttDate(displayedStart(row), selectedZone) }}
                  </td>
                  <td class="col-est">
                    {{ formatDurationHours(draftByTask[row.id]?.estimatedSeconds ?? row.estimated_seconds) }}
                  </td>
                  <td class="col-due">{{ formatGanttDate(row.due_at, selectedZone) }}</td>
                  <td class="col-deps">
                    <FxTag v-if="row.has_hidden_predecessor" type="warning" size="small">
                      Скрытый предшественник
                    </FxTag>
                    <FxTag
                      v-for="dep in dependencyBySuccessor.get(row.id) ?? []"
                      :key="dep.id"
                      :type="cycleEdgeIds.has(dep.id) ? 'error' : 'default'"
                      size="small"
                      :title="rowRelations(row.id).find((r) => r.edgeId === dep.id)?.peerTitle"
                    >
                      {{ dep.dependency_type }} {{ dep.lag_minutes ? `+${dep.lag_minutes}м` : '' }}
                    </FxTag>
                  </td>
                  <td class="col-actions">
                    <FxButton
                      v-if="canEditRow(row)"
                      size="tiny"
                      :data-gantt-edit="row.id"
                      @click="openEditor(row, $event)"
                    >
                      Перенести
                    </FxButton>
                    <span v-else class="muted">—</span>
                  </td>
                </tr>
              </tbody>
            </FxTable>
          </div>

          <div class="task-gantt__timeline-scroll" data-testid="task-gantt-timeline-scroll">
            <div
              class="task-gantt__timeline-canvas"
              :style="{ width: `${timelineBounds.totalWidthPx}px` }"
            >
              <!-- Timeline header ticks -->
              <div
                class="task-gantt__ticks"
                :style="{ height: `${GANTT_HEADER_HEIGHT}px` }"
              >
                <div
                  v-for="tick in timelineBounds.ticks"
                  :key="tick.key"
                  class="task-gantt__tick"
                  :class="{ 'is-weekend': tick.isWeekend }"
                  :style="{ left: `${tick.leftPx}px`, width: `${tick.widthPx}px` }"
                >
                  {{ tick.label }}
                </div>
              </div>

              <!-- Bars + Today marker + Dependency SVG overlay -->
              <div class="task-gantt__body" :style="{ height: `${svgHeight}px` }">
                <div
                  class="task-gantt__today-line"
                  data-testid="task-gantt-today"
                  :style="{ left: `${timelineBounds.todayLeftPx}px` }"
                  title="Сегодня"
                >
                  <span class="task-gantt__today-label">Сегодня</span>
                </div>

                <!-- Grid lines -->
                <div
                  v-for="tick in timelineBounds.ticks"
                  :key="`grid-${tick.key}`"
                  class="task-gantt__grid-col"
                  :class="{ 'is-weekend': tick.isWeekend }"
                  :style="{ left: `${tick.leftPx}px`, width: `${tick.widthPx}px` }"
                />

                <!-- SVG Dependency arrows -->
                <svg
                  class="task-gantt__deps-svg"
                  :width="timelineBounds.totalWidthPx"
                  :height="svgHeight"
                  aria-hidden="true"
                  data-testid="task-gantt-deps-svg"
                >
                  <defs>
                    <marker
                      id="gantt-arrow"
                      viewBox="0 0 8 8"
                      refX="7"
                      refY="4"
                      markerWidth="6"
                      markerHeight="6"
                      orient="auto"
                    >
                      <path d="M 0 1 L 7 4 L 0 7 z" fill="var(--color-text-muted)" />
                    </marker>
                    <marker
                      id="gantt-arrow-cycle"
                      viewBox="0 0 8 8"
                      refX="7"
                      refY="4"
                      markerWidth="6"
                      markerHeight="6"
                      orient="auto"
                    >
                      <path d="M 0 1 L 7 4 L 0 7 z" fill="var(--color-status-error)" />
                    </marker>
                  </defs>
                  <path
                    v-for="line in dependencyLines"
                    :key="line.id"
                    :d="line.path"
                    :class="['task-gantt__dep-path', { 'is-cycle': line.isCycle }]"
                    :data-gantt-dep-line="line.id"
                    :marker-end="line.isCycle ? 'url(#gantt-arrow-cycle)' : 'url(#gantt-arrow)'"
                  />
                </svg>

                <!-- Rows -->
                <div
                  v-for="row in effectiveItems"
                  :key="`lane-${row.id}`"
                  class="task-gantt__lane"
                  :style="{ height: `${GANTT_ROW_HEIGHT}px` }"
                >
                  <!-- Preview ghost bar when impact calculated -->
                  <div
                    v-if="previewGhostGeometries.has(row.id)"
                    class="task-gantt__bar-ghost"
                    :data-gantt-ghost="row.id"
                    :style="ghostStyle(row.id)"
                    :title="`Предпросмотр: ${formatGanttDate(previewByTaskId.get(row.id)?.planned_start_at, selectedZone, true)}`"
                  />

                  <!-- Main task bar -->
                  <div
                    class="task-gantt__bar"
                    :class="[
                      statusClass(row.status),
                      {
                        'is-editable': canEditRow(row),
                        'is-derived': barGeometries.get(row.id)?.isDerivedFromDue,
                        'is-unscheduled': barGeometries.get(row.id)?.isUnscheduled,
                        'is-draft': !!draftByTask[row.id],
                        'is-dragging': activeDrag?.taskId === row.id,
                        'is-has-ghost': previewGhostGeometries.has(row.id),
                      },
                    ]"
                    :style="barStyle(row.id)"
                    :data-gantt-bar="row.id"
                    :tabindex="canEditRow(row) ? 0 : -1"
                    role="slider"
                    :aria-label="`${row.title}: перенос стрелками ←/→, длительность Shift+←/→, Enter — предпросмотр`"
                    :aria-readonly="!canEditRow(row)"
                    :aria-valuenow="barGeometries.get(row.id)?.startMs"
                    :aria-valuetext="formatGanttDate(displayedStart(row), selectedZone, true)"
                    :title="row.has_hidden_predecessor
                      ? 'Скрытый предшественник: перенос заблокирован'
                      : `${row.title} · ${formatGanttDate(displayedStart(row), selectedZone, true)} (${formatDurationHours(draftByTask[row.id]?.estimatedSeconds ?? row.estimated_seconds)})`"
                    @pointerdown="startBarDrag(row, 'move', $event)"
                    @keydown="handleBarKeydown(row, $event)"
                  >
                    <span class="task-gantt__bar-label">{{ row.title }}</span>
                    <span
                      v-if="canEditRow(row)"
                      class="task-gantt__bar-resize"
                      :data-gantt-resize="row.id"
                      title="Потяните для изменения длительности"
                      @pointerdown="startBarDrag(row, 'resize', $event)"
                    />
                  </div>

                  <!-- Separate due_at deadline pin -->
                  <div
                    v-if="dueMarkerStyle(row.id)"
                    class="task-gantt__due-pin"
                    :style="dueMarkerStyle(row.id)"
                    :data-gantt-due-pin="row.id"
                    :title="`Крайний срок (due_at): ${formatGanttDate(row.due_at, selectedZone, true)}`"
                  />
                </div>
              </div>
            </div>
          </div>
        </div>
      </template>
    </FxSpin>

    <!-- Non-mouse date/duration editor panel -->
    <div
      v-if="editorTask"
      class="task-gantt__editor"
      role="region"
      aria-label="Перенос даты и длительности"
      data-testid="task-gantt-editor"
    >
      <div class="task-gantt__editor-head">
        <h4>Перенос: {{ editorTask.title }}</h4>
        <span class="muted">
          Исходно: {{ formatGanttDate(originalStart(editorTask), selectedZone, true) }}
          ({{ formatDurationHours(editorTask.estimated_seconds) }})
        </span>
      </div>

      <div class="task-gantt__editor-grid">
        <label class="task-gantt__field">
          <span>Начало ({{ selectedZone }})</span>
          <input
            v-model="editorStartLocal"
            type="datetime-local"
            data-testid="gantt-editor-start"
          >
        </label>

        <label class="task-gantt__field">
          <span>Оценка (ч)</span>
          <input
            v-model.number="editorDurationHours"
            type="number"
            min="0"
            step="0.5"
            data-testid="gantt-editor-duration"
          >
        </label>

        <div class="task-gantt__quick-steps" role="group" aria-label="Быстрый сдвиг">
          <FxButton size="tiny" data-testid="gantt-shift-minus-day" @click="shiftEditorStart(-1)">−1 дн.</FxButton>
          <FxButton size="tiny" data-testid="gantt-shift-plus-day" @click="shiftEditorStart(1)">+1 дн.</FxButton>
          <FxButton size="tiny" data-testid="gantt-dur-minus-hour" @click="shiftEditorDuration(-1)">−1 ч</FxButton>
          <FxButton size="tiny" data-testid="gantt-dur-plus-hour" @click="shiftEditorDuration(1)">+1 ч</FxButton>
        </div>
      </div>

      <div class="task-gantt__editor-actions">
        <FxButton type="primary" size="small" data-testid="gantt-editor-preview" @click="submitEditorPreview">
          Рассчитать последствия
        </FxButton>
        <FxButton size="small" data-testid="gantt-editor-cancel" @click="cancelPreview">
          Отмена
        </FxButton>
      </div>
    </div>

    <!-- Server preview of dependent impacts -->
    <div
      v-if="previewImpacts.length"
      ref="previewRef"
      tabindex="-1"
      class="task-gantt__preview"
      role="region"
      aria-live="polite"
      data-testid="task-gantt-preview"
    >
      <div class="task-gantt__preview-head">
        <h4>Предпросмотр влияния ({{ previewImpacts.length }})</h4>
        <span class="muted">
          {{ activeTask ? `Задача: ${activeTask.title} · ` : '' }}Зона: {{ selectedZone }}
        </span>
      </div>

      <ul class="task-gantt__preview-list">
        <li v-for="impact in previewDeltaRows" :key="impact.task_id" :data-gantt-impact="impact.task_id">
          <strong>{{ impact.title }}</strong>:
          {{ formatGanttDate(impact.previous_planned_start_at, selectedZone, true) }}
          →
          {{ formatGanttDate(impact.planned_start_at, selectedZone, true) }}
          –
          {{ formatGanttDate(impact.planned_end_at, selectedZone, true) }}
          <FxTag size="small" :type="impact.startDeltaLabel === 'без сдвига' ? 'default' : 'warning'">
            {{ impact.startDeltaLabel }}
          </FxTag>
          <span class="muted">
            (due_at: {{ impact.due_at ? formatGanttDate(impact.due_at, selectedZone, true) : '—' }}{{ impact.duePreserved ? ', без изменений' : '' }})
          </span>
        </li>
      </ul>

      <div class="task-gantt__preview-actions">
        <FxButton type="primary" size="small" :disabled="loading || !planToken" data-testid="gantt-apply-btn" @click="confirmApply">
          Применить план
        </FxButton>
        <FxButton size="small" :disabled="loading" data-testid="gantt-cancel-btn" @click="cancelPreview">
          Отмена
        </FxButton>
      </div>
    </div>
  </section>
</template>

<style scoped lang="scss">
.task-gantt {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
  min-width: 0;
}

.task-gantt__toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-xs) var(--spacing-sm);
}

.task-gantt__controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);
}

.task-gantt__scale {
  display: inline-flex;
  gap: 4px;
}

.task-gantt__zone {
  width: 200px;
}

.task-gantt__mobile-switch {
  display: none;
  gap: 4px;
}

.task-gantt__badges {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);
}

.task-gantt__split {
  display: grid;
  grid-template-columns: minmax(320px, 460px) minmax(0, 1fr);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-surface);
  overflow: hidden;
  min-width: 0;
}

.task-gantt__left {
  border-right: 1px solid var(--color-border);
  overflow-x: auto;
  min-width: 0;
}

.task-gantt__table {
  width: 100%;
  border-collapse: collapse;
}

.task-gantt__table :deep(th),
.task-gantt__table :deep(td) {
  padding: 6px 8px;
  vertical-align: middle;
  font-size: var(--text-xs);
  white-space: nowrap;
}

.task-gantt__table :deep(tr.is-active td) {
  background: color-mix(in srgb, var(--color-primary) 10%, transparent);
}

.task-gantt__table :deep(tr.is-impacted td) {
  background: color-mix(in srgb, var(--color-status-warning) 10%, transparent);
}

.task-gantt__task-link {
  padding: 0;
  border: 0;
  background: transparent;
  color: var(--color-text);
  font: inherit;
  font-weight: 550;
  text-align: left;
  cursor: pointer;
  overflow: hidden;
  text-overflow: ellipsis;
  max-width: 180px;
  white-space: nowrap;
}

.task-gantt__task-link:hover,
.task-gantt__task-link:focus-visible {
  color: var(--color-primary);
  text-decoration: underline;
}

.task-gantt__timeline-scroll {
  overflow-x: auto;
  overflow-y: hidden;
  overscroll-behavior-x: contain;
  min-width: 0;
  max-width: 100%;
}

.task-gantt__timeline-canvas {
  position: relative;
  min-width: 100%;
}

.task-gantt__ticks {
  position: relative;
  border-bottom: 1px solid var(--color-border);
  background: var(--color-bg-subtle);
}

.task-gantt__tick {
  position: absolute;
  top: 0;
  bottom: 0;
  display: flex;
  align-items: center;
  padding: 0 6px;
  font-size: 11px;
  color: var(--color-text-muted);
  border-left: 1px solid var(--color-border);
  box-sizing: border-box;
  overflow: hidden;
  white-space: nowrap;
}

.task-gantt__tick.is-weekend {
  background: color-mix(in srgb, var(--color-text-muted) 8%, transparent);
}

.task-gantt__body {
  position: relative;
}

.task-gantt__grid-col {
  position: absolute;
  top: 0;
  bottom: 0;
  border-left: 1px solid color-mix(in srgb, var(--color-border) 55%, transparent);
  pointer-events: none;
  box-sizing: border-box;
}

.task-gantt__grid-col.is-weekend {
  background: color-mix(in srgb, var(--color-text-muted) 5%, transparent);
}

.task-gantt__today-line {
  position: absolute;
  top: 0;
  bottom: 0;
  width: 2px;
  background: var(--color-status-error);
  z-index: 3;
  pointer-events: none;
}

.task-gantt__today-label {
  position: sticky;
  top: 0;
  display: inline-block;
  transform: translateX(-50%);
  padding: 1px 5px;
  border-radius: 999px;
  background: var(--color-status-error);
  color: #fff;
  font-size: 10px;
  font-weight: 600;
  white-space: nowrap;
}

.task-gantt__deps-svg {
  position: absolute;
  inset: 0;
  pointer-events: none;
  z-index: 1;
}

.task-gantt__dep-path {
  fill: none;
  stroke: var(--color-text-muted);
  stroke-width: 1.5;
}

.task-gantt__dep-path.is-cycle {
  stroke: var(--color-status-error);
  stroke-width: 2;
  stroke-dasharray: 4 2;
}

.task-gantt__lane {
  position: relative;
  border-bottom: 1px solid color-mix(in srgb, var(--color-border) 50%, transparent);
  box-sizing: border-box;
}

.task-gantt__bar {
  position: absolute;
  top: 10px;
  height: 28px;
  border-radius: var(--radius-sm);
  background: var(--color-primary);
  color: #fff;
  display: flex;
  align-items: center;
  padding: 0 10px 0 8px;
  font-size: 11px;
  font-weight: 500;
  z-index: 2;
  user-select: none;
  overflow: hidden;
  box-sizing: border-box;
}

.task-gantt__bar.is-done {
  background: var(--color-status-success);
}

.task-gantt__bar.is-warning {
  background: var(--color-status-warning);
  color: var(--color-text);
}

.task-gantt__bar.is-cancelled {
  background: var(--color-text-muted);
}

.task-gantt__bar.is-derived,
.task-gantt__bar.is-unscheduled {
  opacity: 0.72;
  border: 1px dashed rgba(255, 255, 255, 0.75);
}

.task-gantt__bar.is-editable {
  cursor: grab;
}

.task-gantt__bar.is-dragging {
  cursor: grabbing;
  box-shadow: 0 2px 8px rgba(0, 0, 0, 0.25);
}

.task-gantt__bar.is-draft {
  outline: 2px solid var(--color-status-warning);
}

.task-gantt__bar.is-has-ghost {
  opacity: 0.45;
}

.task-gantt__bar:focus-visible {
  outline: 2px solid var(--color-focus-ring);
  outline-offset: 2px;
}

.task-gantt__bar-label {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.task-gantt__bar-resize {
  position: absolute;
  top: 0;
  right: 0;
  width: 8px;
  height: 100%;
  cursor: ew-resize;
  background: rgba(255, 255, 255, 0.25);
}

.task-gantt__bar-ghost {
  position: absolute;
  top: 8px;
  height: 32px;
  border-radius: var(--radius-sm);
  border: 2px dashed var(--color-status-warning);
  background: color-mix(in srgb, var(--color-status-warning) 20%, transparent);
  z-index: 1;
  pointer-events: none;
  box-sizing: border-box;
}

.task-gantt__due-pin {
  position: absolute;
  top: 19px;
  width: 10px;
  height: 10px;
  transform: translateX(-50%) rotate(45deg);
  background: var(--color-status-error);
  border: 1.5px solid var(--color-bg-surface);
  z-index: 4;
  pointer-events: none;
}

.task-gantt__editor,
.task-gantt__preview {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
  padding: var(--spacing-sm);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-subtle);
}

.task-gantt__editor-head,
.task-gantt__preview-head {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  justify-content: space-between;
  gap: var(--spacing-xs);
}

.task-gantt__editor-head h4,
.task-gantt__preview-head h4 {
  margin: 0;
  font-size: var(--text-sm);
}

.task-gantt__editor-grid {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  gap: var(--spacing-sm);
}

.task-gantt__field {
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: var(--text-xs);
}

.task-gantt__field input {
  padding: 5px 8px;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm);
  background: var(--color-bg-surface);
  color: var(--color-text);
  font: inherit;
}

.task-gantt__quick-steps,
.task-gantt__editor-actions,
.task-gantt__preview-actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-xs);
}

.task-gantt__preview-list {
  margin: 0;
  padding-left: 18px;
  display: flex;
  flex-direction: column;
  gap: 6px;
  font-size: var(--text-xs);
}

.task-gantt__chronology {
  display: none;
  flex-direction: column;
  gap: var(--spacing-xs);
}

.task-gantt__chrono-card {
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: var(--spacing-sm);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-surface);
}

.task-gantt__chrono-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-xs);
}

.task-gantt__chrono-meta {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 4px 8px;
  margin: 0;
  font-size: var(--text-xs);
}

.task-gantt__chrono-meta dt {
  color: var(--color-text-muted);
}

.task-gantt__chrono-meta dd {
  margin: 0;
}

.task-gantt__chrono-relations {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  font-size: var(--text-xs);
}

.muted {
  color: var(--color-text-muted);
}

@media (max-width: 767px) {
  .task-gantt__mobile-switch {
    display: inline-flex;
  }

  .task-gantt__zone {
    width: 100%;
  }

  .task-gantt__chronology.is-forced-visible {
    display: flex;
  }

  .task-gantt__chronology.is-hidden-mobile {
    display: none;
  }

  .task-gantt__split {
    display: none;
  }

  .task-gantt__split.is-forced-mobile-diagram {
    display: grid;
    grid-template-columns: 1fr;
  }

  .task-gantt__split.is-forced-mobile-diagram .task-gantt__left {
    display: none;
  }
}
</style>
