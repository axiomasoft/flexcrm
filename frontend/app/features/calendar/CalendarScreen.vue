<script setup lang="ts">
import { computed, nextTick, onMounted, onScopeDispose, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxEmptyState from '~/components/ui/FxEmptyState.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import FxPageHeader from '~/components/ui/FxPageHeader.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import FxStatusDot from '~/components/ui/FxStatusDot.vue'
import FxViewBar from '~/components/ui/FxViewBar.vue'
import { FxCheckbox, FxSelect, FxSpin, FxTag, FxText } from '~/components/ui/controls'
import { useWorkspace } from '~/composables/useWorkspace'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { useSessionStore } from '~/stores/session.store'
import {
  CALENDAR_TIMEZONES,
  SCHEDULE_SOURCES,
  createCalendarSourceAdapter,
  isBusyOnlyItem,
  isCalendarDenied,
  isSourceRefOpenableInPanel,
  isUuid,
  isValidIanaTimezone,
  mergeScheduleItems,
  parseScheduleSourceRef,
  reminderHasAccessibleSource,
  resolveDefaultTimezone,
  scheduleItemKey,
  type CalendarResource,
  type CalendarViewMode,
  type ParsedScheduleSourceRef,
  type PersonalReminder,
  type ScheduleLayerState,
  type ScheduleSourceKey,
  type ScheduleSourceSlice,
  type ScheduleWindowItem,
} from './sourceAdapter'
import EventEditor, { type EventEditorDraft } from './EventEditor.vue'

const VIEW_OPTIONS: readonly { id: CalendarViewMode; label: string; icon: string }[] = [
  { id: 'month', label: 'Месяц', icon: 'grid' },
  { id: 'week', label: 'Неделя', icon: 'calendar' },
  { id: 'day', label: 'День', icon: 'clock' },
  { id: 'agenda', label: 'Повестка', icon: 'list' },
]

const SOURCE_META: Record<ScheduleSourceKey, { label: string; shortLabel: string; description: string }> = {
  calendar: {
    label: 'Встречи и занятость',
    shortLabel: 'Календарь',
    description: 'Интервалы занятости вычисляет только Calendar',
  },
  tasks: {
    label: 'Сроки задач',
    shortLabel: 'Задачи',
    description: 'Точки дедлайнов и плановые интервалы (без занятости)',
  },
  projects: {
    label: 'Границы проектов',
    shortLabel: 'Проекты',
    description: 'Сроки старта и завершения проектов',
  },
}

const WEEKDAY_SHORT = ['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'] as const
const HOURS = Array.from({ length: 24 }, (_, i) => i)
const MONTH_CELL_MAX = 3

function pad2(n: number): string {
  return String(n).padStart(2, '0')
}

function parseYmd(ymd: string): [number, number, number] {
  const [y, m, d] = ymd.split('-').map(Number)
  return [y || 1970, m || 1, d || 1]
}

function formatYmd(year: number, month: number, day: number): string {
  return `${String(year).padStart(4, '0')}-${pad2(month)}-${pad2(day)}`
}

function addDaysYmd(ymd: string, delta: number): string {
  const [y, m, d] = parseYmd(ymd)
  const dt = new Date(Date.UTC(y, m - 1, d + delta))
  return formatYmd(dt.getUTCFullYear(), dt.getUTCMonth() + 1, dt.getUTCDate())
}

function addMonthsYmd(ymd: string, delta: number): string {
  const [y, m, d] = parseYmd(ymd)
  const target = new Date(Date.UTC(y, m - 1 + delta, 1))
  const maxDay = new Date(Date.UTC(target.getUTCFullYear(), target.getUTCMonth() + 1, 0)).getUTCDate()
  return formatYmd(target.getUTCFullYear(), target.getUTCMonth() + 1, Math.min(d, maxDay))
}

function startOfMonthYmd(ymd: string): string {
  const [y, m] = parseYmd(ymd)
  return formatYmd(y, m, 1)
}

function weekdayIndexMon0(ymd: string): number {
  const [y, m, d] = parseYmd(ymd)
  const dow = new Date(Date.UTC(y, m - 1, d)).getUTCDay()
  return (dow + 6) % 7
}

function mondayOfWeekYmd(ymd: string): string {
  return addDaysYmd(ymd, -weekdayIndexMon0(ymd))
}

function monthGridDays(ymd: string): string[] {
  const first = startOfMonthYmd(ymd)
  const start = mondayOfWeekYmd(first)
  const [y, m] = parseYmd(ymd)
  const lastDay = new Date(Date.UTC(y, m, 0)).getUTCDate()
  const last = formatYmd(y, m, lastDay)
  const lead = weekdayIndexMon0(first)
  const totalNeeded = lead + lastDay
  const cells = totalNeeded <= 35 ? 35 : 42
  void last
  return Array.from({ length: cells }, (_, i) => addDaysYmd(start, i))
}

function tzOffsetMinutesAt(utcMs: number, tzid: string): number {
  try {
    const dtf = new Intl.DateTimeFormat('en-US', {
      timeZone: tzid,
      hour12: false,
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      second: '2-digit',
    })
    const parts = Object.fromEntries(dtf.formatToParts(new Date(utcMs)).map((p) => [p.type, p.value]))
    const asUtc = Date.UTC(
      Number(parts.year),
      Number(parts.month) - 1,
      Number(parts.day),
      Number(parts.hour) % 24,
      Number(parts.minute),
      Number(parts.second),
    )
    return Math.round((asUtc - utcMs) / 60_000)
  } catch {
    return 0
  }
}

function localMidnightIso(ymd: string, tzid: string): string {
  const [y, m, d] = parseYmd(ymd)
  const naiveUtc = Date.UTC(y, m - 1, d, 0, 0, 0)
  const off1 = tzOffsetMinutesAt(naiveUtc, tzid)
  const candidate = naiveUtc - off1 * 60_000
  const off = tzOffsetMinutesAt(candidate, tzid)
  const sign = off >= 0 ? '+' : '-'
  const abs = Math.abs(off)
  const hh = pad2(Math.floor(abs / 60))
  const mm = pad2(abs % 60)
  return `${ymd}T00:00:00${sign}${hh}:${mm}`
}

function localMidnightUtcMs(ymd: string, tzid: string): number {
  return Date.parse(localMidnightIso(ymd, tzid))
}

function ymdInTz(value: string | Date, tzid: string): string {
  const dt = value instanceof Date ? value : new Date(value)
  if (!Number.isFinite(dt.getTime())) return ''
  try {
    const parts = new Intl.DateTimeFormat('en-CA', {
      timeZone: tzid,
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
    }).formatToParts(dt)
    const map = Object.fromEntries(parts.map((p) => [p.type, p.value]))
    return `${map.year}-${map.month}-${map.day}`
  } catch {
    return formatYmd(dt.getUTCFullYear(), dt.getUTCMonth() + 1, dt.getUTCDate())
  }
}

function hmInTz(iso: string, tzid: string): string {
  const dt = new Date(iso)
  if (!Number.isFinite(dt.getTime())) return ''
  try {
    const formatted = new Intl.DateTimeFormat('ru-RU', {
      timeZone: tzid,
      hour: '2-digit',
      minute: '2-digit',
      hour12: false,
    }).format(dt)
    return formatted.startsWith('24:') ? `00:${formatted.slice(3)}` : formatted
  } catch {
    return `${pad2(dt.getUTCHours())}:${pad2(dt.getUTCMinutes())}`
  }
}

function monthTitleRu(ymd: string, tzid: string): string {
  const [y, m, d] = parseYmd(ymd)
  const dt = new Date(Date.UTC(y, m - 1, d, 12, 0, 0))
  try {
    const label = new Intl.DateTimeFormat('ru-RU', {
      timeZone: tzid,
      month: 'long',
      year: 'numeric',
    }).format(dt)
    return label.charAt(0).toUpperCase() + label.slice(1)
  } catch {
    return `${pad2(m)}.${y}`
  }
}

function dayHeadingRu(ymd: string, tzid: string): string {
  const [y, m, d] = parseYmd(ymd)
  const dt = new Date(Date.UTC(y, m - 1, d, 12, 0, 0))
  try {
    const label = new Intl.DateTimeFormat('ru-RU', {
      timeZone: tzid,
      weekday: 'long',
      day: 'numeric',
      month: 'long',
      year: 'numeric',
    }).format(dt)
    return label.charAt(0).toUpperCase() + label.slice(1)
  } catch {
    return ymd
  }
}

function isValidYmd(value: unknown): value is string {
  return typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value)
}

function isValidView(value: unknown): value is CalendarViewMode {
  return value === 'month' || value === 'week' || value === 'day' || value === 'agenda'
}

function readValidProjectId(value: unknown): string {
  return isUuid(value) ? value.trim().toLowerCase() : ''
}

const route = useRoute()
const router = useRouter()
const session = useSessionStore()
const panels = usePanelStackStore()

const defaultTzid = resolveDefaultTimezone()
const tzid = ref<string>(
  typeof route.query.tzid === 'string' && isValidIanaTimezone(route.query.tzid)
    ? route.query.tzid
    : defaultTzid,
)
const selectedProjectId = ref<string>(readValidProjectId(route.query.project))
const todayYmd = computed(() => ymdInTz(new Date(), tzid.value))

const projectsWorkspace = useWorkspace(computed(() => (
  session.activeCompanyId && session.activeRoleId
    ? { view: 'projects' as const, page: 1, q: '' }
    : null
)))

function initialView(): CalendarViewMode {
  if (isValidView(route.query.view)) return route.query.view
  if (typeof window !== 'undefined' && window.innerWidth <= 768) return 'agenda'
  return 'month'
}

const view = ref<CalendarViewMode>(initialView())
const anchorDate = ref<string>(isValidYmd(route.query.date) ? route.query.date : ymdInTz(new Date(), tzid.value))
const miniPickerMonth = ref<string>(startOfMonthYmd(anchorDate.value))
const sidebarOpen = ref<boolean>(false)

const visibleSources = reactive<Record<ScheduleSourceKey, boolean>>({
  calendar: true,
  tasks: true,
  projects: true,
})
const showRemindersLayer = ref(true)
const remindersState = ref<ScheduleLayerState>('ready')
const remindersError = ref<string | null>(null)
const remindersItems = ref<PersonalReminder[]>([])
const retryingReminders = ref(false)
const hiddenCalendarIds = ref<Set<string>>(new Set())

const emptySlice = (): ScheduleSourceSlice => ({
  state: 'ready',
  items: [],
  nextCursor: null,
  retryable: false,
  error: null,
  errorCode: null,
})

const slices = reactive<Record<ScheduleSourceKey, ScheduleSourceSlice>>({
  calendar: emptySlice(),
  tasks: emptySlice(),
  projects: emptySlice(),
})
const lastCursors = reactive<Record<ScheduleSourceKey, string | null>>({
  calendar: null,
  tasks: null,
  projects: null,
})
const calendars = ref<CalendarResource[]>([])
const loading = ref(false)
const retryingSources = ref<Set<ScheduleSourceKey>>(new Set())
const loadingMoreSources = ref<Set<ScheduleSourceKey>>(new Set())
const globalError = ref<string | null>(null)
const globalDenied = ref(false)
const hasLoadedOnce = ref(false)
const fallbackAgenda = ref(false)
const lastWindowKey = ref('')
let previousScopeKey: string | null = null

// Detail / Overflow sheets with focus restoration
const selectedItem = ref<ScheduleWindowItem | null>(null)
const detailOpen = ref(false)
let detailTrigger: HTMLElement | null = null

const overflowDay = ref<string | null>(null)
const overflowOpen = ref(false)
let overflowTrigger: HTMLElement | null = null

// Unified EventEditor sheet state with focus restoration
const editorOpen = ref(false)
const editorMode = ref<'create' | 'edit'>('create')
const editorEventId = ref<string | null>(null)
const editorRecurrenceId = ref<string | null>(null)
const editorDefaultTab = ref<'event' | 'reminder'>('event')
const editorInitialDraft = ref<Partial<EventEditorDraft> | null>(null)
const editorSubjectRef = ref<string | null>(null)
let editorTrigger: HTMLElement | null = null

let activeController: AbortController | null = null
let remindersController: AbortController | null = null
const retryControllers = new Map<ScheduleSourceKey, AbortController>()

const activeWindowRange = computed(() => {
  if (view.value === 'month') {
    const days = monthGridDays(anchorDate.value)
    const startYmd = days[0]!
    const endYmdExclusive = addDaysYmd(days.at(-1)!, 1)
    return {
      startYmd,
      endYmdExclusive,
      start: localMidnightIso(startYmd, tzid.value),
      end: localMidnightIso(endYmdExclusive, tzid.value),
      days,
    }
  }
  if (view.value === 'week') {
    const startYmd = mondayOfWeekYmd(anchorDate.value)
    const days = Array.from({ length: 7 }, (_, i) => addDaysYmd(startYmd, i))
    const endYmdExclusive = addDaysYmd(startYmd, 7)
    return {
      startYmd,
      endYmdExclusive,
      start: localMidnightIso(startYmd, tzid.value),
      end: localMidnightIso(endYmdExclusive, tzid.value),
      days,
    }
  }
  if (view.value === 'day') {
    const startYmd = anchorDate.value
    const endYmdExclusive = addDaysYmd(startYmd, 1)
    return {
      startYmd,
      endYmdExclusive,
      start: localMidnightIso(startYmd, tzid.value),
      end: localMidnightIso(endYmdExclusive, tzid.value),
      days: [startYmd],
    }
  }
  // agenda: 31-day rolling window starting from start of anchor month
  const startYmd = startOfMonthYmd(anchorDate.value)
  const endYmdExclusive = addDaysYmd(startYmd, 31)
  return {
    startYmd,
    endYmdExclusive,
    start: localMidnightIso(startYmd, tzid.value),
    end: localMidnightIso(endYmdExclusive, tzid.value),
    days: Array.from({ length: 31 }, (_, i) => addDaysYmd(startYmd, i)),
  }
})

const miniGridDays = computed(() => monthGridDays(miniPickerMonth.value))

const rangeLabel = computed(() => {
  if (view.value === 'day') return dayHeadingRu(anchorDate.value, tzid.value)
  if (view.value === 'week') {
    const first = activeWindowRange.value.days[0]!
    const last = activeWindowRange.value.days.at(-1)!
    return `${first.slice(8, 10)}.${first.slice(5, 7)} – ${last.slice(8, 10)}.${last.slice(5, 7)}.${last.slice(0, 4)}`
  }
  return monthTitleRu(anchorDate.value, tzid.value)
})

function isItemVisible(item: ScheduleWindowItem): boolean {
  if (!visibleSources[item.source]) return false
  if (item.source === 'calendar' && item.calendarId && hiddenCalendarIds.value.has(item.calendarId)) {
    return false
  }
  return true
}

const allVisibleItems = computed<ScheduleWindowItem[]>(() => {
  const collected: ScheduleWindowItem[] = []
  const seen = new Set<string>()
  for (const source of SCHEDULE_SOURCES) {
    if (!visibleSources[source]) continue
    for (const item of slices[source].items) {
      if (!isItemVisible(item)) continue
      const key = scheduleItemKey(item)
      if (seen.has(key)) continue
      seen.add(key)
      collected.push(item)
    }
  }
  return collected.sort((a, b) => {
    const diff = Date.parse(a.start) - Date.parse(b.start)
    if (diff !== 0 && Number.isFinite(diff)) return diff
    return a.id.localeCompare(b.id)
  })
})

const overdueItems = computed(() =>
  allVisibleItems.value.filter((item) => item.overdue && !isBusyOnlyItem(item)),
)

function itemPlacementOnDay(item: ScheduleWindowItem, dayYmd: string): {
  matches: boolean
  continuesFromPrev: boolean
  continuesToNext: boolean
} {
  const startMs = Date.parse(item.start)
  if (!Number.isFinite(startMs)) {
    return { matches: false, continuesFromPrev: false, continuesToNext: false }
  }
  const dayStartMs = localMidnightUtcMs(dayYmd, tzid.value)
  const dayEndMs = localMidnightUtcMs(addDaysYmd(dayYmd, 1), tzid.value)
  const endMs = item.end ? Date.parse(item.end) : NaN
  const isPoint = Boolean(item.isPoint) || item.kind === 'task_due' || !Number.isFinite(endMs) || endMs <= startMs

  if (isPoint) {
    return {
      matches: startMs >= dayStartMs && startMs < dayEndMs,
      continuesFromPrev: false,
      continuesToNext: false,
    }
  }

  // Half-open [startMs, endMs) intersected with [dayStartMs, dayEndMs):
  // Prevents midnight-end or month-boundary duplicates.
  const matches = startMs < dayEndMs && endMs > dayStartMs
  return {
    matches,
    continuesFromPrev: matches && startMs < dayStartMs,
    continuesToNext: matches && endMs > dayEndMs,
  }
}

interface PositionedItem {
  key: string
  item: ScheduleWindowItem
  continuesFromPrev: boolean
  continuesToNext: boolean
}

function itemsForDay(dayYmd: string): PositionedItem[] {
  const seen = new Set<string>()
  const result: PositionedItem[] = []
  for (const item of allVisibleItems.value) {
    const key = scheduleItemKey(item)
    if (seen.has(key)) continue
    const placement = itemPlacementOnDay(item, dayYmd)
    if (!placement.matches) continue
    seen.add(key)
    result.push({
      key,
      item,
      continuesFromPrev: placement.continuesFromPrev,
      continuesToNext: placement.continuesToNext,
    })
  }
  return result
}

function remindersForDay(dayYmd: string): PersonalReminder[] {
  if (!showRemindersLayer.value) return []
  const dayStartMs = localMidnightUtcMs(dayYmd, tzid.value)
  const dayEndMs = localMidnightUtcMs(addDaysYmd(dayYmd, 1), tzid.value)
  return remindersItems.value.filter((rem) => {
    const ms = Date.parse(rem.fireAt)
    return Number.isFinite(ms) && ms >= dayStartMs && ms < dayEndMs
  })
}

function reminderDisplayLabel(rem: PersonalReminder): string {
  if (!rem.source) return 'Личное напоминание'
  if (!reminderHasAccessibleSource(rem)) return 'Напоминание (источник недоступен)'
  return `Напоминание: ${rem.sourceTitle}`
}

const dayHasItemsSet = computed(() => {
  const days = new Set<string>()
  for (const day of miniGridDays.value) {
    if (itemsForDay(day).length > 0 || remindersForDay(day).length > 0) days.add(day)
  }
  return days
})

const agendaGroups = computed(() => {
  const map = new Map<string, { entries: PositionedItem[]; reminders: PersonalReminder[] }>()
  for (const day of activeWindowRange.value.days) {
    const entries = itemsForDay(day)
    const reminders = remindersForDay(day)
    if (entries.length || reminders.length) map.set(day, { entries, reminders })
  }
  return [...map.entries()].map(([day, group]) => ({
    day,
    label: dayHeadingRu(day, tzid.value),
    entries: group.entries,
    reminders: group.reminders,
  }))
})

const failedRetryableSources = computed(() =>
  SCHEDULE_SOURCES.filter((s) => {
    const st = slices[s].state
    return st === 'timeout' || st === 'error'
  }),
)

const timezoneOptions = computed(() => {
  const set = new Set<string>(CALENDAR_TIMEZONES)
  if (isValidIanaTimezone(defaultTzid)) set.add(defaultTzid)
  if (isValidIanaTimezone(tzid.value)) set.add(tzid.value)
  return [...set].map((tz) => ({ label: tz, value: tz }))
})

const projectOptions = computed(() => {
  const byId = new Map<string, string>()
  if (!globalDenied.value) {
    for (const proj of projectsWorkspace.state.value?.projects ?? []) {
      if (isUuid(proj.id)) byId.set(proj.id.toLowerCase(), proj.title?.trim() || proj.id)
    }
    for (const item of slices.projects.items) {
      const id = item.ownerId || item.entityId || item.id
      if (isUuid(id) && !byId.has(id.toLowerCase())) {
        byId.set(id.toLowerCase(), item.title?.trim() || id)
      }
    }
  }
  if (selectedProjectId.value && !byId.has(selectedProjectId.value)) {
    byId.set(selectedProjectId.value, `Проект ${selectedProjectId.value.slice(0, 8)}…`)
  }
  return [
    { label: 'Все проекты', value: '' },
    ...[...byId.entries()].map(([value, label]) => ({ label, value })),
  ]
})

const anyLayerVisible = computed(() =>
  SCHEDULE_SOURCES.some((s) => visibleSources[s]) || showRemindersLayer.value,
)

const hasActiveFilters = computed(() =>
  Boolean(selectedProjectId.value) ||
  tzid.value !== defaultTzid ||
  SCHEDULE_SOURCES.some((s) => !visibleSources[s]) ||
  !showRemindersLayer.value ||
  hiddenCalendarIds.value.size > 0,
)

const overlappingItemKeys = computed<Set<string>>(() => {
  const intervals = allVisibleItems.value
    .filter((item) => item.source === 'calendar' && (item.busy || isBusyOnlyItem(item)) && !item.allDay)
    .map((item) => ({
      key: scheduleItemKey(item),
      startMs: Date.parse(item.start),
      endMs: item.end ? Date.parse(item.end) : NaN,
    }))
    .filter((entry) => Number.isFinite(entry.startMs) && Number.isFinite(entry.endMs) && entry.endMs > entry.startMs)
    .sort((a, b) => a.startMs - b.startMs || a.endMs - b.endMs)

  const overlaps = new Set<string>()
  for (let i = 0; i < intervals.length; i++) {
    const a = intervals[i]!
    for (let j = i + 1; j < intervals.length; j++) {
      const b = intervals[j]!
      if (b.startMs >= a.endMs) break
      overlaps.add(a.key)
      overlaps.add(b.key)
    }
  }
  return overlaps
})

function isOverlapping(item: ScheduleWindowItem): boolean {
  return overlappingItemKeys.value.has(scheduleItemKey(item))
}

const forbiddenSources = computed(() =>
  SCHEDULE_SOURCES.filter((s) => slices[s].state === 'forbidden'),
)

const dayAllDayItems = computed(() =>
  itemsForDay(anchorDate.value).filter((entry) => entry.item.source === 'calendar' && entry.item.allDay),
)

const dayOccupancyItems = computed(() =>
  itemsForDay(anchorDate.value).filter((entry) => entry.item.source === 'calendar' && !entry.item.allDay),
)

const dayNonOccupancyItems = computed(() =>
  itemsForDay(anchorDate.value).filter((entry) => entry.item.source !== 'calendar'),
)

function itemLabel(item: ScheduleWindowItem): string {
  if (isBusyOnlyItem(item)) return 'Занято'
  return item.title?.trim() || SOURCE_META[item.source].shortLabel
}

function itemOriginalTz(item: ScheduleWindowItem): string | null {
  if (isBusyOnlyItem(item)) return null
  const candidate = item.eventTimezone || (item.source === 'calendar' ? item.tzid : null)
  if (!candidate || candidate === tzid.value || !isValidIanaTimezone(candidate)) return null
  return candidate
}

function itemTimeLabel(item: ScheduleWindowItem): string {
  if (item.allDay) return 'Весь день'
  const startHm = hmInTz(item.start, tzid.value)
  if (item.isPoint || item.kind === 'task_due' || !item.end) return startHm ? `до ${startHm}` : 'Срок'
  const endHm = hmInTz(item.end, tzid.value)
  return startHm && endHm ? `${startHm}–${endHm}` : startHm
}

function itemClasses(item: ScheduleWindowItem, extra?: { continuesFromPrev?: boolean; continuesToNext?: boolean }) {
  const busyOnly = isBusyOnlyItem(item)
  return [
    'fx-cal-item',
    `--source-${item.source}`,
    `--kind-${item.kind}`,
    {
      '--busy-only': busyOnly,
      '--overdue': Boolean(item.overdue && !busyOnly),
      '--overlap': isOverlapping(item),
      '--cont-prev': Boolean(extra?.continuesFromPrev),
      '--cont-next': Boolean(extra?.continuesToNext),
    },
  ]
}

function itemTriggerAttr(item: ScheduleWindowItem): string | undefined {
  if (isBusyOnlyItem(item)) return undefined
  if (item.ownerKind === 'task' && item.ownerId) return `task:${item.ownerId}`
  if (item.ownerKind === 'project' && item.ownerId) return `project:${item.ownerId}`
  return undefined
}

function layerStatusTone(state: ScheduleSourceSlice['state']): 'online' | 'busy' | 'offline' {
  if (state === 'ready') return 'online'
  if (state === 'timeout' || state === 'error') return 'busy'
  return 'offline'
}

function layerStatusText(source: ScheduleSourceKey): string {
  if (loading.value && !hasLoadedOnce.value) return 'Загрузка…'
  if (retryingSources.value.has(source)) return 'Повтор…'
  switch (slices[source].state) {
    case 'ready': return `${slices[source].items.length}`
    case 'timeout': return 'Таймаут'
    case 'error': return 'Ошибка'
    case 'forbidden': return 'Нет доступа'
    case 'unavailable': return 'Недоступно'
  }
}

function syncRouteQuery() {
  const nextQuery: Record<string, typeof route.query[string]> = {
    ...route.query,
    view: view.value,
    date: anchorDate.value,
    tzid: tzid.value,
  }
  if (selectedProjectId.value) nextQuery.project = selectedProjectId.value
  else delete nextQuery.project

  if (
    route.query.view !== nextQuery.view ||
    route.query.date !== nextQuery.date ||
    route.query.tzid !== nextQuery.tzid ||
    (route.query.project ?? undefined) !== nextQuery.project
  ) {
    void router.replace({ query: nextQuery })
  }
}

function selectTimezone(next: string | null) {
  if (!next || !isValidIanaTimezone(next) || next === tzid.value) return
  tzid.value = next
  for (const source of SCHEDULE_SOURCES) lastCursors[source] = null
  lastWindowKey.value = ''
  syncRouteQuery()
}

function selectProject(next: string | null) {
  const normalized = next ? readValidProjectId(next) : ''
  if (normalized === selectedProjectId.value) return
  selectedProjectId.value = normalized
  for (const source of SCHEDULE_SOURCES) lastCursors[source] = null
  lastWindowKey.value = ''
  syncRouteQuery()
}

function showAllLayers() {
  for (const source of SCHEDULE_SOURCES) visibleSources[source] = true
  showRemindersLayer.value = true
  hiddenCalendarIds.value = new Set()
}

function resetFilters() {
  showAllLayers()
  const changedWindow = selectedProjectId.value !== '' || tzid.value !== defaultTzid
  selectedProjectId.value = ''
  tzid.value = defaultTzid
  if (changedWindow) {
    for (const source of SCHEDULE_SOURCES) lastCursors[source] = null
    lastWindowKey.value = ''
  }
  syncRouteQuery()
}

function selectView(next: string) {
  if (!isValidView(next)) return
  view.value = next
  fallbackAgenda.value = false
  syncRouteQuery()
}

function navigateDate(delta: number) {
  if (view.value === 'month' || view.value === 'agenda') {
    anchorDate.value = addMonthsYmd(anchorDate.value, delta)
  } else if (view.value === 'week') {
    anchorDate.value = addDaysYmd(anchorDate.value, delta * 7)
  } else {
    anchorDate.value = addDaysYmd(anchorDate.value, delta)
  }
  miniPickerMonth.value = startOfMonthYmd(anchorDate.value)
  syncRouteQuery()
}

function goToday() {
  anchorDate.value = todayYmd.value
  miniPickerMonth.value = startOfMonthYmd(todayYmd.value)
  syncRouteQuery()
}

function pickDate(ymd: string) {
  anchorDate.value = ymd
  miniPickerMonth.value = startOfMonthYmd(ymd)
  syncRouteQuery()
}

function shiftMiniMonth(delta: number) {
  miniPickerMonth.value = addMonthsYmd(miniPickerMonth.value, delta)
}

function toggleCalendarVisibility(id: string, checked: boolean) {
  const next = new Set(hiddenCalendarIds.value)
  if (checked) next.delete(id)
  else next.add(id)
  hiddenCalendarIds.value = next
}

function abortAllRequests() {
  activeController?.abort()
  activeController = null
  remindersController?.abort()
  remindersController = null
  for (const ctrl of retryControllers.values()) ctrl.abort()
  retryControllers.clear()
}

function clearAllDataForDenied() {
  abortAllRequests()
  for (const source of SCHEDULE_SOURCES) {
    slices[source] = {
      state: 'forbidden',
      items: [],
      nextCursor: null,
      retryable: false,
      error: null,
      errorCode: null,
    }
    lastCursors[source] = null
  }
  calendars.value = []
  hiddenCalendarIds.value = new Set()
  remindersItems.value = []
  remindersState.value = 'forbidden'
  remindersError.value = null
  retryingReminders.value = false
  retryingSources.value = new Set()
  loadingMoreSources.value = new Set()
  detailOpen.value = false
  selectedItem.value = null
  overflowOpen.value = false
  overflowDay.value = null
  editorOpen.value = false
  editorEventId.value = null
  editorRecurrenceId.value = null
  editorSubjectRef.value = null
  editorInitialDraft.value = null
  fallbackAgenda.value = false
  lastWindowKey.value = ''
  globalDenied.value = true
  globalError.value = 'Доступ к календарю ограничен для текущей роли.'
}

function resetStateForContext(scopeChanged: boolean) {
  abortAllRequests()
  loading.value = false
  for (const source of SCHEDULE_SOURCES) {
    slices[source] = emptySlice()
    lastCursors[source] = null
  }
  remindersState.value = 'ready'
  remindersError.value = null
  remindersItems.value = []
  retryingReminders.value = false
  calendars.value = []
  hiddenCalendarIds.value = new Set()
  if (scopeChanged) {
    selectedProjectId.value = ''
  }
  retryingSources.value = new Set()
  loadingMoreSources.value = new Set()
  globalError.value = null
  globalDenied.value = false
  hasLoadedOnce.value = false
  fallbackAgenda.value = false
  lastWindowKey.value = ''
  detailOpen.value = false
  selectedItem.value = null
  detailTrigger = null
  overflowOpen.value = false
  overflowDay.value = null
  overflowTrigger = null
  editorOpen.value = false
  editorEventId.value = null
  editorRecurrenceId.value = null
  editorSubjectRef.value = null
  editorDefaultTab.value = 'event'
  editorInitialDraft.value = null
  editorTrigger = null
}

async function loadRemindersLayer(isRetry = false) {
  if (!session.activeCompanyId || !session.activeRoleId) return
  remindersController?.abort()
  const controller = new AbortController()
  remindersController = controller
  if (isRetry) retryingReminders.value = true
  const range = activeWindowRange.value
  try {
    const adapter = createCalendarSourceAdapter({ signal: controller.signal })
    const page = await adapter.listPersonalReminders(
      { start: range.start, end: range.end },
      controller.signal,
    )
    if (controller.signal.aborted) return
    remindersItems.value = page.items
    remindersState.value = 'ready'
    remindersError.value = null
  } catch (err) {
    if (controller.signal.aborted) return
    if (isCalendarDenied(err)) {
      remindersItems.value = []
      remindersState.value = 'forbidden'
      remindersError.value = null
    } else {
      remindersState.value = 'error'
      remindersError.value = err instanceof Error ? err.message : 'Не удалось загрузить напоминания.'
    }
  } finally {
    if (remindersController === controller) remindersController = null
    if (isRetry) retryingReminders.value = false
  }
}

async function loadCalendars(signal: AbortSignal) {
  if (!session.activeCompanyId || !session.activeRoleId) return
  try {
    const adapter = createCalendarSourceAdapter({ signal })
    const result = await adapter.listCalendars(signal)
    if (signal.aborted) return
    calendars.value = result
  } catch {
    if (!signal.aborted) {
      calendars.value = []
    }
  }
}

async function loadWindow(force = false) {
  if (!session.activeCompanyId || !session.activeRoleId) return
  const range = activeWindowRange.value
  const projectId = selectedProjectId.value || undefined
  const windowKey = `${range.start}|${range.end}|${tzid.value}|${projectId ?? ''}`
  if (!force && windowKey === lastWindowKey.value && hasLoadedOnce.value) return

  activeController?.abort()
  const controller = new AbortController()
  activeController = controller
  loading.value = true
  globalError.value = null
  globalDenied.value = false

  const adapter = createCalendarSourceAdapter({
    signal: controller.signal,
    onDenied: () => {
      if (!controller.signal.aborted) {
        clearAllDataForDenied()
      }
    },
  })

  try {
    const [response] = await Promise.all([
      adapter.readWorkspaceWindow(
        {
          start: range.start,
          end: range.end,
          tzid: tzid.value,
          sources: SCHEDULE_SOURCES,
          projectId,
        },
        controller.signal,
      ),
      calendars.value.length ? Promise.resolve() : loadCalendars(controller.signal),
      loadRemindersLayer(false),
    ])
    if (controller.signal.aborted) return
    lastWindowKey.value = windowKey
    for (const source of SCHEDULE_SOURCES) {
      const next = response.sources[source] ?? emptySlice()
      slices[source] = next
      lastCursors[source] = next.nextCursor ?? lastCursors[source]
    }
    hasLoadedOnce.value = true
    fallbackAgenda.value = false
  } catch (err) {
    if (controller.signal.aborted) return
    if (isCalendarDenied(err)) {
      clearAllDataForDenied()
    } else {
      globalDenied.value = false
      globalError.value = err instanceof Error
        ? err.message
        : 'Не удалось загрузить окно календаря.'
      // Fallback to agenda with any available data; disallow rescheduling for unavailable sources.
      view.value = 'agenda'
      fallbackAgenda.value = true
    }
  } finally {
    if (activeController === controller) {
      loading.value = false
      activeController = null
    }
  }
}

async function retryLayer(source: ScheduleSourceKey) {
  if (!session.activeCompanyId || !session.activeRoleId) return
  retryControllers.get(source)?.abort()
  const controller = new AbortController()
  retryControllers.set(source, controller)

  const nextRetrying = new Set(retryingSources.value)
  nextRetrying.add(source)
  retryingSources.value = nextRetrying

  const range = activeWindowRange.value
  const cursor = slices[source].nextCursor ?? lastCursors[source] ?? undefined

  try {
    const adapter = createCalendarSourceAdapter({ signal: controller.signal })
    const result = await adapter.retrySource(
      {
        start: range.start,
        end: range.end,
        tzid: tzid.value,
        projectId: selectedProjectId.value || undefined,
      },
      source,
      cursor,
      controller.signal,
    )
    if (controller.signal.aborted) return
    if (result.state === 'ready' && cursor) {
      slices[source] = {
        ...result,
        items: mergeScheduleItems(slices[source].items, result.items),
      }
    } else {
      slices[source] = result
    }
    lastCursors[source] = result.nextCursor ?? null
  } catch (err) {
    if (controller.signal.aborted) return
    if (isCalendarDenied(err)) {
      slices[source] = {
        state: 'forbidden',
        items: [],
        nextCursor: null,
        retryable: false,
        error: null,
        errorCode: null,
      }
      lastCursors[source] = null
    } else {
      slices[source] = {
        ...slices[source],
        state: 'error',
        retryable: true,
        error: err instanceof Error ? err.message : 'Не удалось повторить загрузку слоя.',
      }
    }
  } finally {
    if (retryControllers.get(source) === controller) {
      retryControllers.delete(source)
    }
    const doneRetrying = new Set(retryingSources.value)
    doneRetrying.delete(source)
    retryingSources.value = doneRetrying
  }
}

async function loadMoreLayer(source: ScheduleSourceKey) {
  const cursor = slices[source].nextCursor
  if (!cursor || loadingMoreSources.value.has(source)) return
  const controller = new AbortController()
  retryControllers.get(source)?.abort()
  retryControllers.set(source, controller)

  const nextBusy = new Set(loadingMoreSources.value)
  nextBusy.add(source)
  loadingMoreSources.value = nextBusy

  const range = activeWindowRange.value
  try {
    const adapter = createCalendarSourceAdapter({ signal: controller.signal })
    const result = await adapter.retrySource(
      {
        start: range.start,
        end: range.end,
        tzid: tzid.value,
        projectId: selectedProjectId.value || undefined,
      },
      source,
      cursor,
      controller.signal,
    )
    if (controller.signal.aborted) return
    if (result.state === 'ready') {
      slices[source] = {
        ...result,
        items: mergeScheduleItems(slices[source].items, result.items),
      }
    } else {
      slices[source] = {
        ...result,
        items: result.state === 'forbidden' ? [] : slices[source].items,
        nextCursor: result.state === 'forbidden' ? null : (result.nextCursor ?? cursor),
      }
    }
    lastCursors[source] = slices[source].nextCursor ?? null
  } catch (err) {
    if (controller.signal.aborted) return
    if (isCalendarDenied(err)) {
      slices[source] = {
        state: 'forbidden',
        items: [],
        nextCursor: null,
        retryable: false,
        error: null,
        errorCode: null,
      }
      lastCursors[source] = null
    } else {
      slices[source] = {
        ...slices[source],
        state: 'error',
        retryable: true,
        nextCursor: cursor,
        error: err instanceof Error ? err.message : 'Не удалось догрузить записи слоя.',
      }
    }
  } finally {
    if (retryControllers.get(source) === controller) {
      retryControllers.delete(source)
    }
    const doneBusy = new Set(loadingMoreSources.value)
    doneBusy.delete(source)
    loadingMoreSources.value = doneBusy
  }
}

const RECURRENCE_UUID_PREFIX_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}:(.+)$/i

function extractRecurrenceId(instanceKey: string | null | undefined): string | null {
  if (!instanceKey) return null
  const trimmed = instanceKey.trim()
  if (!trimmed) return null
  const match = RECURRENCE_UUID_PREFIX_RE.exec(trimmed)
  return match?.[1]?.trim() || trimmed
}

function openItem(item: ScheduleWindowItem, event: Event) {
  const trigger = event.currentTarget instanceof HTMLElement ? event.currentTarget : undefined
  if (!isBusyOnlyItem(item)) {
    if (item.ownerKind === 'task' && item.ownerId) {
      void panels.open({ kind: 'task', id: item.ownerId }, trigger)
      return
    }
    if (item.ownerKind === 'project' && item.ownerId) {
      void panels.open({ kind: 'project', id: item.ownerId }, trigger)
      return
    }
    if (item.source === 'calendar') {
      const recurrenceId = extractRecurrenceId(item.instanceKey)
      editorTrigger = trigger ?? null
      editorMode.value = 'edit'
      editorEventId.value = item.entityId || item.id
      editorRecurrenceId.value = recurrenceId
      editorDefaultTab.value = 'event'
      editorSubjectRef.value = item.subjectRef ?? null
      editorInitialDraft.value = {
        calendar_id: item.calendarId ?? calendars.value[0]?.id ?? '',
        title: item.title ?? '',
        startDate: ymdInTz(item.start, item.eventTimezone || item.tzid || tzid.value),
        startTime: hmInTz(item.start, item.eventTimezone || item.tzid || tzid.value) || '10:00',
        allDay: Boolean(item.allDay),
        durationMinutes: !item.allDay && item.end
          ? Math.max(1, Math.round((Date.parse(item.end) - Date.parse(item.start)) / 60_000) || 60)
          : 60,
        timezone: item.eventTimezone || item.tzid || tzid.value,
        subject_ref: item.subjectRef ?? null,
        scope: recurrenceId ? 'this_only' : 'all',
        recurrence_id: recurrenceId,
        version: item.version ?? null,
      }
      editorOpen.value = true
      return
    }
  }
  detailTrigger = trigger ?? null
  selectedItem.value = item
  detailOpen.value = true
}

const selectedItemSourceRef = computed<ParsedScheduleSourceRef | null>(() => {
  const item = selectedItem.value
  if (!item || isBusyOnlyItem(item)) return null
  if (item.ownerKind === 'task' && item.ownerId && isUuid(item.ownerId)) {
    return { kind: 'task', id: item.ownerId, raw: `tasks.task:${item.ownerId}` }
  }
  if (item.ownerKind === 'project' && item.ownerId && isUuid(item.ownerId)) {
    return { kind: 'project', id: item.ownerId, raw: `projects.project:${item.ownerId}` }
  }
  return parseScheduleSourceRef(item.subjectRef)
})

function openSelectedSource(event?: Event) {
  const ref = selectedItemSourceRef.value
  if (!isSourceRefOpenableInPanel(ref)) return
  const trigger = detailTrigger ?? (event?.currentTarget instanceof HTMLElement ? event.currentTarget : undefined)
  closeDetail()
  void panels.open({ kind: ref.kind, id: ref.id }, trigger)
}

function openCreateEditor(dateYmd?: string, timeHm?: string, event?: Event) {
  if (globalDenied.value) return
  editorTrigger = event?.currentTarget instanceof HTMLElement
    ? event.currentTarget
    : (document.activeElement instanceof HTMLElement ? document.activeElement : null)
  editorMode.value = 'create'
  editorEventId.value = null
  editorRecurrenceId.value = null
  editorDefaultTab.value = 'event'
  editorSubjectRef.value = null
  editorInitialDraft.value = {
    calendar_id: (calendars.value.find((c) => c.is_default) ?? calendars.value[0])?.id ?? '',
    startDate: dateYmd || anchorDate.value,
    startTime: timeHm || '10:00',
    timezone: tzid.value,
    allDay: false,
    all_day_days: 1,
    durationMinutes: 60,
  }
  editorOpen.value = true
}

function openReminderEditor(rem?: PersonalReminder, event?: Event) {
  editorTrigger = event?.currentTarget instanceof HTMLElement
    ? event.currentTarget
    : (document.activeElement instanceof HTMLElement ? document.activeElement : null)
  editorMode.value = 'create'
  editorEventId.value = null
  editorRecurrenceId.value = null
  editorDefaultTab.value = 'reminder'
  editorSubjectRef.value = rem?.source ? `${rem.source.type}:${rem.source.id}` : null
  editorInitialDraft.value = {
    calendar_id: (calendars.value.find((c) => c.is_default) ?? calendars.value[0])?.id ?? '',
    startDate: rem ? ymdInTz(rem.fireAt, rem.tzid || tzid.value) : anchorDate.value,
    startTime: rem ? hmInTz(rem.fireAt, rem.tzid || tzid.value) : '10:00',
    timezone: rem?.tzid || tzid.value,
  }
  editorOpen.value = true
}

function closeEditor() {
  editorOpen.value = false
}

async function onEditorAfterLeave() {
  editorEventId.value = null
  editorRecurrenceId.value = null
  editorInitialDraft.value = null
  editorSubjectRef.value = null
  await nextTick()
  if (editorTrigger?.isConnected) {
    editorTrigger.focus({ preventScroll: true })
  }
  editorTrigger = null
}

function onEditorMutated() {
  void loadWindow(true)
}

function remindersStatusText(): string {
  if (retryingReminders.value) return 'Повтор…'
  switch (remindersState.value) {
    case 'ready': return `${remindersItems.value.length}`
    case 'timeout': return 'Таймаут'
    case 'error': return 'Ошибка'
    case 'forbidden': return 'Нет доступа'
    case 'unavailable': return 'Недоступно'
  }
}

function closeDetail() {
  detailOpen.value = false
}

async function onDetailAfterLeave() {
  selectedItem.value = null
  await nextTick()
  if (detailTrigger?.isConnected) {
    detailTrigger.focus({ preventScroll: true })
  }
  detailTrigger = null
}

function openDayOverflow(dayYmd: string, event: Event) {
  overflowTrigger = event.currentTarget instanceof HTMLElement ? event.currentTarget : null
  overflowDay.value = dayYmd
  overflowOpen.value = true
}

function closeOverflow() {
  overflowOpen.value = false
}

async function onOverflowAfterLeave() {
  overflowDay.value = null
  await nextTick()
  if (overflowTrigger?.isConnected) {
    overflowTrigger.focus({ preventScroll: true })
  }
  overflowTrigger = null
}

watch(
  () => session.queryScope,
  (nextScope) => {
    const scopeKey = JSON.stringify(nextScope)
    const scopeChanged = previousScopeKey !== null && previousScopeKey !== scopeKey
    previousScopeKey = scopeKey
    resetStateForContext(scopeChanged)
    void loadWindow(true)
  },
  { immediate: true },
)

watch(
  () => `${activeWindowRange.value.start}|${activeWindowRange.value.end}|${tzid.value}|${selectedProjectId.value}`,
  () => {
    if (hasLoadedOnce.value || !loading.value) {
      void loadWindow(false)
    }
  },
)

watch(
  () => [route.query.tzid, route.query.project, route.query.view, route.query.date] as const,
  ([nextTz, nextProject, nextView, nextDate]) => {
    if (typeof nextTz === 'string' && isValidIanaTimezone(nextTz) && nextTz !== tzid.value) {
      tzid.value = nextTz
      for (const source of SCHEDULE_SOURCES) lastCursors[source] = null
      lastWindowKey.value = ''
    }
    const normalizedProject = readValidProjectId(nextProject)
    if (normalizedProject !== selectedProjectId.value) {
      selectedProjectId.value = normalizedProject
      for (const source of SCHEDULE_SOURCES) lastCursors[source] = null
      lastWindowKey.value = ''
    }
    if (isValidView(nextView) && nextView !== view.value) {
      view.value = nextView
    }
    if (isValidYmd(nextDate) && nextDate !== anchorDate.value) {
      anchorDate.value = nextDate
      miniPickerMonth.value = startOfMonthYmd(nextDate)
    }
  },
)

onMounted(() => {
  if (!isValidView(route.query.view) && window.innerWidth <= 768 && view.value !== 'agenda') {
    view.value = 'agenda'
  }
  if (route.query.mode === 'create') {
    const src = typeof route.query.source === 'string' && typeof route.query.sourceId === 'string'
      ? `${route.query.source}:${route.query.sourceId}`
      : null
    editorMode.value = 'create'
    editorEventId.value = null
    editorDefaultTab.value = 'event'
    editorSubjectRef.value = src
    editorInitialDraft.value = {
      startDate: isValidYmd(route.query.date) ? route.query.date : anchorDate.value,
      startTime: '10:00',
      timezone: tzid.value,
      subject_ref: src,
    }
    editorOpen.value = true
  }
})

onScopeDispose(() => {
  abortAllRequests()
})
</script>

<template>
  <div class="fx-work fx-cal-screen">
    <FxPageHeader
      title="Календарь"
      eyebrow="Расписание и сроки"
      :description="`${rangeLabel} · ${tzid}`"
    >
      <template #actions>
        <div class="fx-cal-nav-group" role="group" aria-label="Навигация по датам">
          <FxButton size="small" secondary aria-label="Предыдущий период" @click="navigateDate(-1)">
            <template #icon><FxIcon name="chevron-left" :size="16" /></template>
          </FxButton>
          <FxButton size="small" secondary @click="goToday">Сегодня</FxButton>
          <FxButton size="small" secondary aria-label="Следующий период" @click="navigateDate(1)">
            <template #icon><FxIcon name="chevron-right" :size="16" /></template>
          </FxButton>
        </div>
        <FxButton
          size="small"
          secondary
          class="fx-cal-layers-toggle"
          :aria-expanded="sidebarOpen"
          aria-controls="calendar-sidebar"
          @click="sidebarOpen = !sidebarOpen"
        >
          <template #icon><FxIcon name="layers" :size="16" /></template>
          Слои
        </FxButton>
        <FxButton size="small" secondary :loading="loading" @click="loadWindow(true)">
          Обновить
        </FxButton>
        <FxButton
          size="small"
          type="primary"
          :disabled="globalDenied"
          data-create-event
          @click="openCreateEditor(anchorDate, '10:00', $event)"
        >
          <template #icon><FxIcon name="plus" :size="16" /></template>
          Создать
        </FxButton>
      </template>

      <template #tabs>
        <FxViewBar
          :model-value="view"
          :options="VIEW_OPTIONS"
          label="Режим отображения календаря"
          @update:model-value="selectView"
        />
      </template>
    </FxPageHeader>

    <div v-if="globalError && !globalDenied" class="fx-cal-banner">
      <FxAlert type="error">
        <div class="fx-cal-banner__row">
          <span>
            {{ globalError }}
            <template v-if="fallbackAgenda">
              Открыта повестка с доступными данными. Перенос для неподключённых источников отключён.
            </template>
          </span>
          <FxButton size="small" secondary type="error" data-retry-window @click="loadWindow(true)">
            Повторить
          </FxButton>
        </div>
      </FxAlert>
    </div>

    <div v-if="!globalDenied && failedRetryableSources.length" class="fx-cal-banner">
      <FxAlert
        v-for="source in failedRetryableSources"
        :key="source"
        type="warning"
        class="fx-cal-banner__item"
        :data-layer-error="source"
      >
        <div class="fx-cal-banner__row">
          <span>
            Слой «{{ SOURCE_META[source].label }}» временно недоступен
            ({{ slices[source].state === 'timeout' ? 'таймаут' : 'ошибка загрузки' }}).
            Остальные доступные слои показаны.
          </span>
          <FxButton
            size="small"
            secondary
            type="warning"
            :loading="retryingSources.has(source)"
            :data-retry-source="source"
            @click="retryLayer(source)"
          >
            Повторить
          </FxButton>
        </div>
      </FxAlert>
    </div>

    <div v-if="!globalDenied && forbiddenSources.length" class="fx-cal-banner">
      <FxAlert type="info">
        <div class="fx-cal-banner__row">
          <span>
            Нет доступа к слоям:
            {{ forbiddenSources.map((s) => SOURCE_META[s].label).join(', ') }}.
            Детали скрыты.
          </span>
        </div>
      </FxAlert>
    </div>

    <div class="fx-cal-layout" data-workspace-list tabindex="-1">
      <aside
        id="calendar-sidebar"
        class="fx-cal-sidebar"
        :class="{ '--open': sidebarOpen }"
        aria-label="Мини-календарь и слои"
      >
        <div class="fx-cal-sidebar__mobile-head">
          <strong>Фильтры и слои</strong>
          <FxButton size="tiny" quaternary aria-label="Скрыть фильтры и слои" @click="sidebarOpen = false">
            Готово
          </FxButton>
        </div>
        <section class="fx-cal-panel" aria-label="Фильтры расписания">
          <div class="fx-cal-panel__head">
            <h2 class="fx-cal-panel__title">Фильтры</h2>
            <FxButton
              v-if="hasActiveFilters"
              size="tiny"
              quaternary
              data-reset-filters
              @click="resetFilters"
            >
              Сбросить
            </FxButton>
          </div>
          <label class="fx-cal-filter">
            <span class="fx-cal-filter__label">Проект</span>
            <FxSelect
              :value="selectedProjectId"
              :options="projectOptions"
              filterable
              clearable
              placeholder="Все проекты"
              aria-label="Фильтр по проекту"
              data-filter-project
              @update:value="(val: string | null) => selectProject(val)"
            />
          </label>
          <p class="fx-cal-panel__note">
            Фильтр проекта применяется к задачам и проектам.
          </p>
          <label class="fx-cal-filter">
            <span class="fx-cal-filter__label">Часовой пояс</span>
            <FxSelect
              :value="tzid"
              :options="timezoneOptions"
              filterable
              aria-label="Часовой пояс календаря"
              data-filter-tzid
              @update:value="(val: string | null) => selectTimezone(val)"
            />
          </label>
        </section>
        <section class="fx-cal-panel fx-cal-mini" aria-label="Выбор даты">
          <div class="fx-cal-mini__head">
            <strong class="fx-cal-mini__title">{{ monthTitleRu(miniPickerMonth, tzid) }}</strong>
            <div class="fx-cal-mini__arrows">
              <FxButton size="tiny" quaternary aria-label="Предыдущий месяц" @click="shiftMiniMonth(-1)">
                <template #icon><FxIcon name="chevron-left" :size="14" /></template>
              </FxButton>
              <FxButton size="tiny" quaternary aria-label="Следующий месяц" @click="shiftMiniMonth(1)">
                <template #icon><FxIcon name="chevron-right" :size="14" /></template>
              </FxButton>
            </div>
          </div>
          <div class="fx-cal-mini__weekdays" aria-hidden="true">
            <span v-for="wd in WEEKDAY_SHORT" :key="wd">{{ wd }}</span>
          </div>
          <div class="fx-cal-mini__grid">
            <button
              v-for="day in miniGridDays"
              :key="day"
              type="button"
              class="fx-cal-mini__day"
              :class="{
                '--outside': day.slice(0, 7) !== miniPickerMonth.slice(0, 7),
                '--today': day === todayYmd,
                '--selected': day === anchorDate,
                '--has-items': dayHasItemsSet.has(day),
              }"
              :aria-current="day === todayYmd ? 'date' : undefined"
              :aria-pressed="day === anchorDate"
              :aria-label="dayHeadingRu(day, tzid)"
              @click="pickDate(day)"
            >
              <span>{{ Number(day.slice(8, 10)) }}</span>
            </button>
          </div>
        </section>

        <section class="fx-cal-panel" aria-label="Слои расписания">
          <h2 class="fx-cal-panel__title">Слои</h2>
          <ul class="fx-cal-layers">
            <li v-for="source in SCHEDULE_SOURCES" :key="source" class="fx-cal-layer">
              <div class="fx-cal-layer__row">
                <FxCheckbox
                  :checked="visibleSources[source]"
                  :disabled="slices[source].state === 'forbidden'"
                  :aria-label="`Показать слой ${SOURCE_META[source].label}`"
                  @update:checked="(val: boolean) => { visibleSources[source] = val }"
                >
                  <span class="fx-cal-layer__name">{{ SOURCE_META[source].label }}</span>
                </FxCheckbox>
                <div class="fx-cal-layer__meta">
                  <FxStatusDot
                    :status="layerStatusTone(slices[source].state)"
                    :label="layerStatusText(source)"
                  />
                  <span class="fx-cal-layer__count">{{ layerStatusText(source) }}</span>
                </div>
              </div>
              <p class="fx-cal-layer__hint">{{ SOURCE_META[source].description }}</p>
              <div
                v-if="slices[source].state === 'timeout' || slices[source].state === 'error'"
                class="fx-cal-layer__retry"
              >
                <FxButton
                  size="tiny"
                  secondary
                  type="warning"
                  :loading="retryingSources.has(source)"
                  @click="retryLayer(source)"
                >
                  Повторить слой
                </FxButton>
              </div>
            </li>
            <li class="fx-cal-layer" data-layer-reminders>
              <div class="fx-cal-layer__row">
                <FxCheckbox
                  :checked="showRemindersLayer"
                  :disabled="remindersState === 'forbidden'"
                  aria-label="Показать слой Напоминания"
                  @update:checked="(val: boolean) => { showRemindersLayer = val }"
                >
                  <span class="fx-cal-layer__name">Напоминания</span>
                </FxCheckbox>
                <div class="fx-cal-layer__meta">
                  <FxStatusDot
                    :status="layerStatusTone(remindersState)"
                    :label="remindersStatusText()"
                  />
                  <span class="fx-cal-layer__count">{{ remindersStatusText() }}</span>
                </div>
              </div>
              <p class="fx-cal-layer__hint">Личные абсолютные и относительные напоминания (не занятость)</p>
              <div v-if="remindersState === 'error' || remindersState === 'timeout'" class="fx-cal-layer__retry">
                <FxButton
                  size="tiny"
                  secondary
                  type="warning"
                  :loading="retryingReminders"
                  data-retry-source="reminders"
                  @click="loadRemindersLayer(true)"
                >
                  Повторить слой
                </FxButton>
              </div>
              <div class="fx-cal-layer__retry">
                <FxButton size="tiny" quaternary data-open-reminders @click="openReminderEditor(undefined, $event)">
                  + Личное напоминание
                </FxButton>
              </div>
            </li>
          </ul>
          <p class="fx-cal-panel__note">
            Скрытие слоя меняет только отображение и не удаляет записи и права доступа.
          </p>
        </section>

        <section v-if="calendars.length" class="fx-cal-panel" aria-label="Доступные календари">
          <h2 class="fx-cal-panel__title">Календари</h2>
          <ul class="fx-cal-layers">
            <li v-for="cal in calendars" :key="cal.id" class="fx-cal-layer__row">
              <FxCheckbox
                :checked="!hiddenCalendarIds.has(cal.id)"
                @update:checked="(val: boolean) => toggleCalendarVisibility(cal.id, val)"
              >
                <span class="fx-cal-layer__name">{{ cal.name }}</span>
              </FxCheckbox>
              <FxTag size="tiny" round>{{ cal.kind }}</FxTag>
            </li>
          </ul>
        </section>

        <section class="fx-cal-panel" aria-label="Обозначения">
          <h2 class="fx-cal-panel__title">Обозначения</h2>
          <ul class="fx-cal-legend">
            <li><span class="fx-cal-swatch --event" aria-hidden="true" />Занятость (Calendar)</li>
            <li><span class="fx-cal-swatch --busy" aria-hidden="true" />Занято (без деталей)</li>
            <li><span class="fx-cal-swatch --due" aria-hidden="true" />Срок задачи (не занятость)</li>
            <li><span class="fx-cal-swatch --overdue" aria-hidden="true" />Просрочено</li>
            <li><span class="fx-cal-swatch --project" aria-hidden="true" />Границы проекта</li>
            <li><span class="fx-cal-swatch --overlap" aria-hidden="true" />Пересечение встреч</li>
            <li><span class="fx-cal-swatch --reminders" aria-hidden="true" />Личные напоминания</li>
          </ul>
        </section>
      </aside>

      <main class="fx-cal-main" :aria-busy="loading">
        <div v-if="loading && !hasLoadedOnce" class="fx-cal-loading" role="status">
          <FxSpin size="medium" />
          <span>Загрузка расписания…</span>
        </div>

        <FxEmptyState
          v-else-if="globalDenied"
          variant="forbidden"
          title="Доступ к календарю ограничен"
          description="У текущей роли нет доступа к расписанию в выбранной компании."
          data-calendar-forbidden
        />

        <FxEmptyState
          v-else-if="globalError && !allVisibleItems.length && !remindersItems.length"
          icon="alert-circle"
          title="Не удалось загрузить календарь"
          :description="globalError"
          action-label="Повторить"
          data-calendar-error
          @action="loadWindow(true)"
        />

        <!-- MONTH VIEW -->
        <section
          v-else-if="view === 'month'"
          class="fx-cal-month"
          aria-label="Сетка месяца"
          data-calendar-view="month"
        >
          <div class="fx-cal-month__weekdays" aria-hidden="true">
            <div v-for="wd in WEEKDAY_SHORT" :key="wd" class="fx-cal-month__weekday">{{ wd }}</div>
          </div>
          <div class="fx-cal-month__grid" role="grid">
            <div
              v-for="day in activeWindowRange.days"
              :key="day"
              class="fx-cal-cell"
              :class="{
                '--outside': day.slice(0, 7) !== anchorDate.slice(0, 7),
                '--today': day === todayYmd,
                '--selected': day === anchorDate,
              }"
              :data-date="day"
              role="gridcell"
            >
              <div class="fx-cal-cell__head">
                <button
                  type="button"
                  class="fx-cal-cell__date"
                  :aria-current="day === todayYmd ? 'date' : undefined"
                  @click="pickDate(day)"
                >
                  {{ Number(day.slice(8, 10)) }}
                </button>
                <button
                  type="button"
                  class="fx-cal-cell__add"
                  :aria-label="`Создать встречу на ${dayHeadingRu(day, tzid)}`"
                  :data-slot-create="day"
                  @click="openCreateEditor(day, '10:00', $event)"
                >
                  +
                </button>
              </div>

              <div class="fx-cal-cell__items">
                <button
                  v-for="entry in itemsForDay(day).slice(0, MONTH_CELL_MAX)"
                  :key="`${day}:${entry.key}`"
                  type="button"
                  :class="itemClasses(entry.item, entry)"
                  :data-item-id="entry.item.id"
                  :data-item-source="entry.item.source"
                  :data-item-kind="entry.item.kind"
                  :data-item-overdue="entry.item.overdue ? 'true' : undefined"
                  :data-item-busy-only="isBusyOnlyItem(entry.item) ? 'true' : undefined"
                  :data-item-overlap="isOverlapping(entry.item) ? 'true' : undefined"
                  :data-panel-trigger="itemTriggerAttr(entry.item)"
                  @click="openItem(entry.item, $event)"
                >
                  <span v-if="entry.continuesFromPrev" class="fx-cal-item__cont" aria-label="продолжение">←</span>
                  <span class="fx-cal-item__time">{{ itemTimeLabel(entry.item) }}</span>
                  <span class="fx-cal-item__title">{{ itemLabel(entry.item) }}</span>
                  <span v-if="isOverlapping(entry.item)" class="fx-cal-item__overlap" aria-label="пересечение">×</span>
                  <span v-if="entry.item.overdue && !isBusyOnlyItem(entry.item)" class="fx-cal-item__badge">
                    Просрочено
                  </span>
                  <span v-if="entry.continuesToNext" class="fx-cal-item__cont" aria-label="продолжается на следующий день">→</span>
                </button>

                <button
                  v-for="rem in remindersForDay(day).slice(0, Math.max(0, MONTH_CELL_MAX - Math.min(itemsForDay(day).length, MONTH_CELL_MAX)))"
                  :key="`${day}:rem:${rem.id}`"
                  type="button"
                  class="fx-cal-item --source-reminders"
                  :data-reminder-item-id="rem.id"
                  :data-reminder-source-lost="rem.source && !reminderHasAccessibleSource(rem) ? 'true' : undefined"
                  @click="openReminderEditor(rem, $event)"
                >
                  <FxIcon name="bell" :size="12" />
                  <span class="fx-cal-item__time">{{ hmInTz(rem.fireAt, rem.tzid || tzid) }}</span>
                  <span class="fx-cal-item__title">{{ reminderDisplayLabel(rem) }}</span>
                </button>

                <button
                  v-if="itemsForDay(day).length + remindersForDay(day).length > MONTH_CELL_MAX"
                  type="button"
                  class="fx-cal-cell__more"
                  @click="openDayOverflow(day, $event)"
                >
                  +{{ itemsForDay(day).length + remindersForDay(day).length - MONTH_CELL_MAX }} ещё
                </button>
              </div>
            </div>
          </div>
        </section>

        <!-- WEEK VIEW -->
        <section
          v-else-if="view === 'week'"
          class="fx-cal-week-wrap"
          aria-label="Сетка недели"
          data-calendar-view="week"
        >
          <div class="fx-cal-week">
            <div
              v-for="day in activeWindowRange.days"
              :key="day"
              class="fx-cal-week__col"
              :class="{ '--today': day === todayYmd, '--selected': day === anchorDate }"
              :data-date="day"
            >
              <button type="button" class="fx-cal-week__head" @click="pickDate(day)">
                <span class="fx-cal-week__wd">{{ WEEKDAY_SHORT[weekdayIndexMon0(day)] }}</span>
                <span class="fx-cal-week__num">{{ Number(day.slice(8, 10)) }}</span>
              </button>
              <div class="fx-cal-week__list">
                <button
                  v-for="entry in itemsForDay(day)"
                  :key="`${day}:${entry.key}`"
                  type="button"
                  :class="itemClasses(entry.item, entry)"
                  :data-item-id="entry.item.id"
                  :data-item-overdue="entry.item.overdue ? 'true' : undefined"
                  :data-item-busy-only="isBusyOnlyItem(entry.item) ? 'true' : undefined"
                  :data-item-overlap="isOverlapping(entry.item) ? 'true' : undefined"
                  :data-panel-trigger="itemTriggerAttr(entry.item)"
                  @click="openItem(entry.item, $event)"
                >
                  <span v-if="entry.continuesFromPrev" class="fx-cal-item__cont">←</span>
                  <span class="fx-cal-item__time">{{ itemTimeLabel(entry.item) }}</span>
                  <span class="fx-cal-item__title">{{ itemLabel(entry.item) }}</span>
                  <span v-if="isOverlapping(entry.item)" class="fx-cal-item__overlap">Пересечение</span>
                  <span v-if="entry.item.overdue && !isBusyOnlyItem(entry.item)" class="fx-cal-item__badge">
                    Просрочено
                  </span>
                  <span v-if="entry.continuesToNext" class="fx-cal-item__cont">→</span>
                </button>
                <button
                  v-for="rem in remindersForDay(day)"
                  :key="`${day}:wrem:${rem.id}`"
                  type="button"
                  class="fx-cal-item --source-reminders"
                  :data-reminder-item-id="rem.id"
                  @click="openReminderEditor(rem, $event)"
                >
                  <FxIcon name="bell" :size="12" />
                  <span class="fx-cal-item__time">{{ hmInTz(rem.fireAt, rem.tzid || tzid) }}</span>
                  <span class="fx-cal-item__title">{{ reminderDisplayLabel(rem) }}</span>
                </button>
                <p v-if="!itemsForDay(day).length && !remindersForDay(day).length" class="fx-cal-week__empty">Нет записей</p>
              </div>
            </div>
          </div>
        </section>

        <!-- DAY VIEW -->
        <section
          v-else-if="view === 'day'"
          class="fx-cal-day"
          aria-label="Расписание на день"
          data-calendar-view="day"
        >
          <div class="fx-cal-day__head">
            <h2 class="fx-cal-day__title">{{ dayHeadingRu(anchorDate, tzid) }}</h2>
            <FxButton
              v-if="itemsForDay(anchorDate).length + remindersForDay(anchorDate).length > 0"
              size="tiny"
              secondary
              data-open-day-list
              @click="openDayOverflow(anchorDate, $event)"
            >
              Список дня ({{ itemsForDay(anchorDate).length + remindersForDay(anchorDate).length }})
            </FxButton>
          </div>

          <div v-if="dayAllDayItems.length" class="fx-cal-day__section">
            <h3>Весь день</h3>
            <div class="fx-cal-day__list">
              <button
                v-for="entry in dayAllDayItems"
                :key="entry.key"
                type="button"
                :class="itemClasses(entry.item, entry)"
                :data-item-id="entry.item.id"
                :data-item-busy-only="isBusyOnlyItem(entry.item) ? 'true' : undefined"
                @click="openItem(entry.item, $event)"
              >
                <span class="fx-cal-item__time">Весь день</span>
                <span class="fx-cal-item__title">{{ itemLabel(entry.item) }}</span>
                <FxTag v-if="itemOriginalTz(entry.item)" size="tiny">{{ itemOriginalTz(entry.item) }}</FxTag>
              </button>
            </div>
          </div>

          <div class="fx-cal-day__section">
            <h3>Сроки и границы (без занятости)</h3>
            <div v-if="dayNonOccupancyItems.length" class="fx-cal-day__list">
              <button
                v-for="entry in dayNonOccupancyItems"
                :key="entry.key"
                type="button"
                :class="itemClasses(entry.item, entry)"
                :data-item-id="entry.item.id"
                :data-item-overdue="entry.item.overdue ? 'true' : undefined"
                :data-panel-trigger="itemTriggerAttr(entry.item)"
                @click="openItem(entry.item, $event)"
              >
                <FxIcon :name="entry.item.source === 'projects' ? 'briefcase' : 'check-square'" :size="15" />
                <span class="fx-cal-item__time">{{ itemTimeLabel(entry.item) }}</span>
                <span class="fx-cal-item__title">{{ itemLabel(entry.item) }}</span>
                <FxTag v-if="entry.item.overdue" size="tiny" type="error">Просрочено</FxTag>
                <FxTag size="tiny">{{ SOURCE_META[entry.item.source].shortLabel }}</FxTag>
              </button>
            </div>
            <p v-else class="muted">На этот день сроков и границ проектов нет.</p>
          </div>

          <div v-if="remindersForDay(anchorDate).length" class="fx-cal-day__section">
            <h3>Напоминания</h3>
            <div class="fx-cal-day__list">
              <button
                v-for="rem in remindersForDay(anchorDate)"
                :key="`day:rem:${rem.id}`"
                type="button"
                class="fx-cal-item --source-reminders"
                :data-reminder-item-id="rem.id"
                :data-reminder-source-lost="rem.source && !reminderHasAccessibleSource(rem) ? 'true' : undefined"
                @click="openReminderEditor(rem, $event)"
              >
                <FxIcon name="bell" :size="12" />
                <span class="fx-cal-item__time">{{ hmInTz(rem.fireAt, tzid) }}</span>
                <span class="fx-cal-item__title">{{ reminderDisplayLabel(rem) }}</span>
                <FxTag size="tiny" type="info">Напоминание</FxTag>
              </button>
            </div>
          </div>

          <div class="fx-cal-day__section">
            <h3>Встречи и занятость</h3>
            <div class="fx-cal-day__timeline">
              <div v-for="hour in HOURS" :key="hour" class="fx-cal-hour">
                <span class="fx-cal-hour__label">{{ pad2(hour) }}:00</span>
              <div class="fx-cal-hour__slot">
                <template v-for="entry in dayOccupancyItems" :key="`${hour}:${entry.key}`">
                  <button
                    v-if="Number(hmInTz(entry.item.start, tzid).slice(0, 2)) === hour || (hour === 0 && entry.continuesFromPrev)"
                    type="button"
                    :class="itemClasses(entry.item, entry)"
                    :data-item-id="entry.item.id"
                    :data-item-busy-only="isBusyOnlyItem(entry.item) ? 'true' : undefined"
                    :data-item-overlap="isOverlapping(entry.item) ? 'true' : undefined"
                    @click="openItem(entry.item, $event)"
                  >
                    <span v-if="entry.continuesFromPrev" class="fx-cal-item__cont">←</span>
                    <span class="fx-cal-item__time">{{ itemTimeLabel(entry.item) }}</span>
                    <span class="fx-cal-item__title">{{ itemLabel(entry.item) }}</span>
                    <FxTag v-if="isOverlapping(entry.item)" size="tiny" type="warning">Пересечение</FxTag>
                    <FxTag v-if="itemOriginalTz(entry.item)" size="tiny">{{ itemOriginalTz(entry.item) }}</FxTag>
                    <span v-if="entry.continuesToNext" class="fx-cal-item__cont">→</span>
                  </button>
                </template>
                <button
                  type="button"
                  class="fx-cal-hour__add"
                  :aria-label="`Создать встречу на ${anchorDate} в ${pad2(hour)}:00`"
                  :data-slot-create="`${anchorDate}T${pad2(hour)}:00`"
                  @click="openCreateEditor(anchorDate, `${pad2(hour)}:00`, $event)"
                >
                  +
                </button>
              </div>
              </div>
            </div>
          </div>
        </section>

        <!-- AGENDA VIEW -->
        <section
          v-else
          class="fx-cal-agenda"
          aria-label="Повестка"
          data-calendar-view="agenda"
        >
          <section v-if="overdueItems.length" class="fx-cal-overdue-box" aria-label="Просроченные сроки">
            <h2 class="fx-cal-overdue-box__title">
              <FxIcon name="flag" :size="16" />
              Просрочено ({{ overdueItems.length }})
            </h2>
            <div class="fx-cal-agenda__items">
              <button
                v-for="item in overdueItems"
                :key="`overdue:${scheduleItemKey(item)}`"
                type="button"
                :class="itemClasses(item)"
                :data-item-id="item.id"
                data-item-overdue="true"
                :data-panel-trigger="itemTriggerAttr(item)"
                @click="openItem(item, $event)"
              >
                <span class="fx-cal-item__time">{{ ymdInTz(item.start, tzid) }} · {{ itemTimeLabel(item) }}</span>
                <span class="fx-cal-item__title">{{ itemLabel(item) }}</span>
                <FxTag size="tiny" type="error">Просрочено</FxTag>
                <FxTag size="tiny">{{ SOURCE_META[item.source].shortLabel }}</FxTag>
              </button>
            </div>
          </section>

          <div v-if="agendaGroups.length" class="fx-cal-agenda__groups">
            <div v-for="group in agendaGroups" :key="group.day" class="fx-cal-agenda__group" :data-date="group.day">
              <h3 class="fx-cal-agenda__date" :class="{ '--today': group.day === todayYmd }">
                {{ group.label }}
              </h3>
              <div class="fx-cal-agenda__items">
                <button
                  v-for="entry in group.entries"
                  :key="`${group.day}:${entry.key}`"
                  type="button"
                  :class="itemClasses(entry.item, entry)"
                  :data-item-id="entry.item.id"
                  :data-item-source="entry.item.source"
                  :data-item-overdue="entry.item.overdue ? 'true' : undefined"
                  :data-item-busy-only="isBusyOnlyItem(entry.item) ? 'true' : undefined"
                  :data-item-overlap="isOverlapping(entry.item) ? 'true' : undefined"
                  :data-panel-trigger="itemTriggerAttr(entry.item)"
                  @click="openItem(entry.item, $event)"
                >
                  <span v-if="entry.continuesFromPrev" class="fx-cal-item__cont">←</span>
                  <span class="fx-cal-item__time">{{ itemTimeLabel(entry.item) }}</span>
                  <span class="fx-cal-item__title">{{ itemLabel(entry.item) }}</span>
                  <FxTag v-if="isOverlapping(entry.item)" size="tiny" type="warning">Пересечение</FxTag>
                  <FxTag v-if="entry.item.overdue && !isBusyOnlyItem(entry.item)" size="tiny" type="error">
                    Просрочено
                  </FxTag>
                  <FxTag v-if="isBusyOnlyItem(entry.item)" size="tiny">Занятость</FxTag>
                  <FxTag v-else size="tiny">{{ SOURCE_META[entry.item.source].shortLabel }}</FxTag>
                  <span v-if="entry.continuesToNext" class="fx-cal-item__cont">→</span>
                </button>
                <button
                  v-for="rem in group.reminders"
                  :key="`${group.day}:arem:${rem.id}`"
                  type="button"
                  class="fx-cal-item --source-reminders"
                  :data-reminder-item-id="rem.id"
                  :data-reminder-source-lost="rem.source && !reminderHasAccessibleSource(rem) ? 'true' : undefined"
                  @click="openReminderEditor(rem, $event)"
                >
                  <FxIcon name="bell" :size="12" />
                  <span class="fx-cal-item__time">{{ hmInTz(rem.fireAt, rem.tzid || tzid) }}</span>
                  <span class="fx-cal-item__title">{{ reminderDisplayLabel(rem) }}</span>
                  <FxTag size="tiny" type="info">Напоминание</FxTag>
                </button>
              </div>
            </div>
          </div>

          <FxEmptyState
            v-else-if="!overdueItems.length && !anyLayerVisible"
            icon="layers"
            title="Все слои скрыты"
            description="Включите хотя бы один слой расписания, чтобы увидеть события и сроки."
            action-label="Показать все слои"
            @action="showAllLayers"
          />

          <FxEmptyState
            v-else-if="!overdueItems.length && selectedProjectId"
            icon="calendar"
            title="В выбранном проекте нет записей"
            description="Попробуйте переключить период или сбросить фильтр проекта."
            reset-label="Сбросить фильтр проекта"
            @reset="selectProject(null)"
          />

          <FxEmptyState
            v-else-if="!overdueItems.length"
            icon="calendar"
            title="В выбранном диапазоне нет записей"
            description="Попробуйте переключить месяц или проверить фильтры слоёв."
          />

          <div class="fx-cal-agenda__more">
            <template v-for="source in SCHEDULE_SOURCES" :key="source">
              <FxButton
                v-if="visibleSources[source] && slices[source].state === 'ready' && slices[source].nextCursor"
                size="small"
                secondary
                :loading="loadingMoreSources.has(source)"
                @click="loadMoreLayer(source)"
              >
                Загрузить ещё: {{ SOURCE_META[source].shortLabel }}
              </FxButton>
            </template>
          </div>
        </section>
      </main>
    </div>

    <!-- Event / Busy-only detail drawer -->
    <FxSheet
      :show="detailOpen"
      :title="selectedItem ? (isBusyOnlyItem(selectedItem) ? 'Занято' : (selectedItem.title || 'Событие')) : 'Событие'"
      :width="440"
      @close="closeDetail"
      @after-leave="onDetailAfterLeave"
    >
      <div v-if="selectedItem" class="fx-cal-detail">
        <template v-if="isBusyOnlyItem(selectedItem)">
          <FxAlert type="info">
            Закрытое событие. Доступна только информация о занятости без деталей.
          </FxAlert>
          <dl class="fx-cal-detail__list">
            <dt>Статус</dt>
            <dd>Занято</dd>
            <dt>Интервал</dt>
            <dd class="fx-tabular">{{ itemTimeLabel(selectedItem) }}</dd>
            <dt>Дата</dt>
            <dd>{{ dayHeadingRu(ymdInTz(selectedItem.start, tzid), tzid) }}</dd>
            <dt>Часовой пояс</dt>
            <dd>{{ tzid }}</dd>
          </dl>
        </template>
        <template v-else>
          <div class="fx-cal-detail__tags">
            <FxTag size="small">{{ SOURCE_META[selectedItem.source].shortLabel }}</FxTag>
            <FxTag v-if="isOverlapping(selectedItem)" size="small" type="warning">Пересечение</FxTag>
            <FxTag v-if="selectedItem.overdue" size="small" type="error">Просрочено</FxTag>
            <FxTag v-if="selectedItem.busy" size="small" type="info">Занятость</FxTag>
          </div>
          <dl class="fx-cal-detail__list">
            <dt>Время</dt>
            <dd class="fx-tabular">{{ itemTimeLabel(selectedItem) }}</dd>
            <dt>Дата</dt>
            <dd>{{ dayHeadingRu(ymdInTz(selectedItem.start, tzid), tzid) }}</dd>
            <dt>Начало</dt>
            <dd class="fx-tabular">{{ selectedItem.start }}</dd>
            <template v-if="selectedItem.end">
              <dt>Окончание</dt>
              <dd class="fx-tabular">{{ selectedItem.end }}</dd>
            </template>
            <dt>Часовой пояс</dt>
            <dd>{{ tzid }}</dd>
            <template v-if="itemOriginalTz(selectedItem)">
              <dt>Пояс события</dt>
              <dd>{{ itemOriginalTz(selectedItem) }}</dd>
            </template>
            <template v-if="selectedItem.version !== null">
              <dt>Версия</dt>
              <dd class="fx-tabular">{{ selectedItem.version }}</dd>
            </template>
            <template v-if="selectedItem.status">
              <dt>Статус</dt>
              <dd>{{ selectedItem.status }}</dd>
            </template>
          </dl>
          <div v-if="selectedItemSourceRef" class="fx-cal-detail__source" data-detail-source>
            <FxButton
              v-if="isSourceRefOpenableInPanel(selectedItemSourceRef)"
              size="small"
              secondary
              data-open-source
              @click="openSelectedSource"
            >
              {{ selectedItemSourceRef.kind === 'task' ? 'Открыть задачу' : 'Открыть проект' }}
            </FxButton>
            <FxAlert v-else-if="selectedItemSourceRef.kind === 'deal'" type="info" data-source-unavailable="deal">
              Карточка сделки пока не подключена в боковой панели.
            </FxAlert>
          </div>
          <FxText depth="3" class="fx-cal-detail__note">
            Изменение времени и состава участников выполняется в карточке предметного владельца.
          </FxText>
        </template>
      </div>
    </FxSheet>

    <!-- Day overflow drawer -->
    <FxSheet
      :show="overflowOpen"
      :title="overflowDay ? dayHeadingRu(overflowDay, tzid) : 'Записи дня'"
      :width="440"
      @close="closeOverflow"
      @after-leave="onOverflowAfterLeave"
    >
      <div v-if="overflowDay" class="fx-cal-agenda__items">
        <button
          v-for="entry in itemsForDay(overflowDay)"
          :key="`overflow:${entry.key}`"
          type="button"
          :class="itemClasses(entry.item, entry)"
          :data-item-id="entry.item.id"
          :data-item-overdue="entry.item.overdue ? 'true' : undefined"
          :data-item-busy-only="isBusyOnlyItem(entry.item) ? 'true' : undefined"
          :data-panel-trigger="itemTriggerAttr(entry.item)"
          @click="closeOverflow(); openItem(entry.item, $event)"
        >
          <span class="fx-cal-item__time">{{ itemTimeLabel(entry.item) }}</span>
          <span class="fx-cal-item__title">{{ itemLabel(entry.item) }}</span>
          <FxTag v-if="entry.item.overdue && !isBusyOnlyItem(entry.item)" size="tiny" type="error">
            Просрочено
          </FxTag>
        </button>
        <button
          v-for="rem in remindersForDay(overflowDay)"
          :key="`overflow:rem:${rem.id}`"
          type="button"
          class="fx-cal-item --source-reminders"
          :data-reminder-item-id="rem.id"
          @click="closeOverflow(); openReminderEditor(rem, $event)"
        >
          <FxIcon name="bell" :size="12" />
          <span class="fx-cal-item__time">{{ hmInTz(rem.fireAt, rem.tzid || tzid) }}</span>
          <span class="fx-cal-item__title">{{ reminderDisplayLabel(rem) }}</span>
        </button>
      </div>
    </FxSheet>

    <!-- Unified Event & Personal Reminder Editor -->
    <EventEditor
      :show="editorOpen"
      :mode="editorMode"
      :event-id="editorEventId"
      :recurrence-id="editorRecurrenceId"
      :initial-draft="editorInitialDraft"
      :subject-ref="editorSubjectRef"
      :default-tab="editorDefaultTab"
      :tzid="tzid"
      :calendars="calendars"
      @close="closeEditor"
      @after-leave="onEditorAfterLeave"
      @saved="onEditorMutated"
      @deleted="onEditorMutated"
      @rsvp-changed="onEditorMutated"
      @reminder-changed="loadRemindersLayer(false)"
    />
  </div>
</template>

<style scoped lang="scss">
.fx-cal-screen {
  display: flex;
  flex-direction: column;
  gap: 14px;
  min-width: 0;
}

.fx-cal-nav-group {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.fx-cal-layers-toggle {
  display: none;
}

.fx-cal-banner {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.fx-cal-banner__row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
}

.fx-cal-layout {
  display: grid;
  grid-template-columns: 268px minmax(0, 1fr);
  gap: 16px;
  align-items: start;
  min-width: 0;

  &:focus {
    outline: none;
  }
}

.fx-cal-sidebar {
  display: flex;
  flex-direction: column;
  gap: 12px;
  min-width: 0;
}

.fx-cal-sidebar__mobile-head {
  display: none;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.fx-cal-panel__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.fx-cal-filter {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.fx-cal-filter__label {
  font-size: 12px;
  color: var(--color-text-muted);
}

.fx-cal-panel {
  background: var(--color-bg-elevated);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg, 12px);
  padding: 12px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.fx-cal-panel__title {
  font-size: 13px;
  font-weight: 600;
  color: var(--color-text);
  margin: 0;
}

.fx-cal-panel__note {
  font-size: 11px;
  line-height: 1.4;
  color: var(--color-text-muted);
}

.fx-cal-mini__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.fx-cal-mini__title {
  font-size: 13px;
  color: var(--color-text);
}

.fx-cal-mini__arrows {
  display: inline-flex;
  gap: 2px;
}

.fx-cal-mini__weekdays,
.fx-cal-mini__grid {
  display: grid;
  grid-template-columns: repeat(7, minmax(0, 1fr));
  gap: 2px;
  text-align: center;
}

.fx-cal-mini__weekdays {
  font-size: 11px;
  color: var(--color-text-muted);
}

.fx-cal-mini__day {
  position: relative;
  border: 0;
  background: transparent;
  color: var(--color-text);
  font-size: 12px;
  height: 30px;
  border-radius: 8px;
  cursor: pointer;
  font-variant-numeric: tabular-nums;

  &:hover {
    background: var(--color-bg-subtle);
  }

  &:focus-visible {
    outline: 2px solid var(--color-focus-ring);
    outline-offset: 1px;
  }

  &.--outside {
    color: var(--color-text-muted);
    opacity: 0.65;
  }

  &.--today {
    font-weight: 700;
    box-shadow: inset 0 0 0 1px var(--color-action-primary);
  }

  &.--selected {
    background: var(--color-action-primary);
    color: var(--color-on-primary, var(--color-text-on-accent, #fff));
  }

  &.--has-items::after {
    content: '';
    position: absolute;
    bottom: 3px;
    left: 50%;
    transform: translateX(-50%);
    width: 4px;
    height: 4px;
    border-radius: 999px;
    background: var(--color-action-primary);
  }

  &.--selected.--has-items::after {
    background: currentColor;
  }
}

.fx-cal-layers {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.fx-cal-layer {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.fx-cal-layer__row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.fx-cal-layer__name {
  font-size: 13px;
  color: var(--color-text);
}

.fx-cal-layer__meta {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 11px;
  color: var(--color-text-muted);
  white-space: nowrap;
}

.fx-cal-layer__hint {
  font-size: 11px;
  color: var(--color-text-muted);
  padding-left: 24px;
}

.fx-cal-layer__retry {
  padding-left: 24px;
}

.fx-cal-legend {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 6px;
  font-size: 12px;
  color: var(--color-text-muted);

  li {
    display: flex;
    align-items: center;
    gap: 8px;
  }
}

.fx-cal-swatch {
  width: 14px;
  height: 10px;
  border-radius: 3px;
  flex-shrink: 0;

  &.--event {
    background: color-mix(in srgb, var(--color-action-primary) 26%, var(--color-bg-elevated));
    border-left: 3px solid var(--color-action-primary);
  }

  &.--busy {
    background: repeating-linear-gradient(
      -45deg,
      var(--color-bg-subtle),
      var(--color-bg-subtle) 4px,
      var(--color-border-strong) 4px,
      var(--color-border-strong) 6px
    );
    border: 1px solid var(--color-border-strong);
  }

  &.--due {
    background: transparent;
    border: 1.5px solid var(--color-status-warning);
    border-radius: 999px;
    width: 10px;
    height: 10px;
    margin: 0 2px;
  }

  &.--overdue {
    background: color-mix(in srgb, var(--color-status-error) 18%, var(--color-bg-elevated));
    border-left: 3px solid var(--color-status-error);
  }

  &.--project {
    background: color-mix(in srgb, var(--color-status-success) 14%, var(--color-bg-elevated));
    border: 1px dashed var(--color-status-success);
  }

  &.--overlap {
    background: color-mix(in srgb, var(--color-status-warning) 20%, var(--color-bg-elevated));
    border: 1px solid var(--color-status-warning);
    border-left: 3px solid var(--color-status-warning);
  }

  &.--reminders {
    background: color-mix(in srgb, var(--color-action-primary) 8%, var(--color-bg-elevated));
    border: 1px dotted var(--color-action-primary);
  }
}

.fx-cal-main {
  min-width: 0;
  background: var(--color-bg-elevated);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg, 12px);
  overflow: hidden;
}

.fx-cal-loading {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
  padding: 56px 20px;
  color: var(--color-text-muted);
}

.fx-cal-month__weekdays {
  display: grid;
  grid-template-columns: repeat(7, minmax(0, 1fr));
  border-bottom: 1px solid var(--color-border);
  background: var(--color-bg-subtle);
}

.fx-cal-month__weekday {
  padding: 8px 10px;
  font-size: 12px;
  font-weight: 600;
  color: var(--color-text-muted);
  text-align: left;
}

.fx-cal-month__grid {
  display: grid;
  grid-template-columns: repeat(7, minmax(0, 1fr));
}

.fx-cal-cell {
  min-height: 118px;
  padding: 6px;
  border-right: 1px solid var(--color-border);
  border-bottom: 1px solid var(--color-border);
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;

  &:nth-child(7n) {
    border-right: none;
  }

  &.--outside {
    background: var(--color-bg-subtle);
    opacity: 0.72;
  }

  &.--today {
    box-shadow: inset 0 2px 0 var(--color-action-primary);
  }

  &.--selected {
    background: color-mix(in srgb, var(--color-action-primary) 6%, var(--color-bg-elevated));
  }
}

.fx-cal-cell__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 4px;
}

.fx-cal-cell__date {
  align-self: flex-start;
  border: 0;
  background: transparent;
  color: var(--color-text);
  font-size: 12px;
  font-weight: 600;
  padding: 2px 6px;
  border-radius: 6px;
  cursor: pointer;
  font-variant-numeric: tabular-nums;

  &:hover {
    background: var(--color-bg-subtle);
  }

  &:focus-visible {
    outline: 2px solid var(--color-focus-ring);
    outline-offset: 1px;
  }
}

.fx-cal-cell__add,
.fx-cal-hour__add {
  border: 0;
  background: transparent;
  color: var(--color-text-muted);
  font-size: 13px;
  line-height: 1;
  padding: 2px 5px;
  border-radius: 4px;
  cursor: pointer;
  opacity: 0.45;
  transition: opacity 0.12s ease, background-color 0.12s ease;

  &:hover,
  &:focus-visible {
    opacity: 1;
    background: var(--color-bg-subtle);
    color: var(--color-action-primary);
  }

  &:focus-visible {
    outline: 2px solid var(--color-focus-ring);
    outline-offset: 1px;
  }
}

.fx-cal-cell:hover .fx-cal-cell__add {
  opacity: 1;
}

.fx-cal-cell__items {
  display: flex;
  flex-direction: column;
  gap: 3px;
  min-width: 0;
}

.fx-cal-cell__more {
  border: 0;
  background: transparent;
  color: var(--color-action-primary);
  font-size: 11px;
  font-weight: 600;
  text-align: left;
  padding: 2px 4px;
  border-radius: 4px;
  cursor: pointer;

  &:hover {
    background: var(--color-bg-subtle);
  }

  &:focus-visible {
    outline: 2px solid var(--color-focus-ring);
  }
}

.fx-cal-item {
  display: flex;
  align-items: center;
  gap: 5px;
  width: 100%;
  min-width: 0;
  padding: 4px 6px;
  border-radius: 6px;
  border: 1px solid var(--color-border);
  background: var(--color-bg-subtle);
  color: var(--color-text);
  font-size: 12px;
  line-height: 1.25;
  text-align: left;
  cursor: pointer;
  transition: border-color 0.12s ease, background-color 0.12s ease;

  &:hover {
    border-color: var(--color-border-strong);
  }

  &:focus-visible {
    outline: 2px solid var(--color-focus-ring);
    outline-offset: 1px;
  }

  &.--source-calendar {
    background: color-mix(in srgb, var(--color-action-primary) 16%, var(--color-bg-elevated));
    border-color: color-mix(in srgb, var(--color-action-primary) 40%, var(--color-border));
    border-left: 3px solid var(--color-action-primary);
  }

  &.--busy-only {
    background: repeating-linear-gradient(
      -45deg,
      var(--color-bg-subtle),
      var(--color-bg-subtle) 5px,
      color-mix(in srgb, var(--color-border-strong) 45%, transparent) 5px,
      color-mix(in srgb, var(--color-border-strong) 45%, transparent) 7px
    );
    border: 1px solid var(--color-border-strong);
    border-left: 3px solid var(--color-text-muted);
    color: var(--color-text);
  }

  &.--kind-task_due,
  &.--kind-task_interval,
  &.--kind-task_planned {
    background: var(--color-bg-elevated);
    border: 1px solid color-mix(in srgb, var(--color-status-warning) 55%, var(--color-border));
    border-left: 3px solid var(--color-status-warning);
  }

  &.--source-projects {
    background: color-mix(in srgb, var(--color-status-success) 10%, var(--color-bg-elevated));
    border: 1px dashed var(--color-status-success);
  }

  &.--overdue {
    background: color-mix(in srgb, var(--color-status-error) 14%, var(--color-bg-elevated));
    border-color: var(--color-status-error);
    border-left: 3px solid var(--color-status-error);
  }

  &.--overlap {
    box-shadow: inset 0 0 0 1px var(--color-status-warning);
  }

  &.--source-reminders {
    background: var(--color-bg-elevated);
    border: 1px dotted var(--color-action-primary);
    border-left: 3px solid var(--color-action-primary);
  }
}

.fx-cal-item__time {
  font-size: 11px;
  color: var(--color-text-muted);
  white-space: nowrap;
  font-variant-numeric: tabular-nums;
  flex-shrink: 0;
}

.fx-cal-item__title {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  min-width: 0;
  flex: 1;
}

.fx-cal-item__badge {
  font-size: 10px;
  font-weight: 600;
  color: var(--color-status-error);
  white-space: nowrap;
  flex-shrink: 0;
}

.fx-cal-item__overlap {
  font-size: 10px;
  font-weight: 700;
  color: var(--color-status-warning);
  white-space: nowrap;
  flex-shrink: 0;
}

.fx-cal-item__cont {
  font-size: 11px;
  color: var(--color-text-muted);
  flex-shrink: 0;
}

.fx-cal-week-wrap {
  overflow-x: auto;
}

.fx-cal-week {
  display: grid;
  grid-template-columns: repeat(7, minmax(140px, 1fr));
  min-height: 420px;
}

.fx-cal-week__col {
  border-right: 1px solid var(--color-border);
  display: flex;
  flex-direction: column;
  min-width: 0;

  &:last-child {
    border-right: none;
  }

  &.--today {
    box-shadow: inset 0 2px 0 var(--color-action-primary);
  }
}

.fx-cal-week__head {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  padding: 10px;
  border: 0;
  border-bottom: 1px solid var(--color-border);
  background: var(--color-bg-subtle);
  color: var(--color-text);
  cursor: pointer;

  &:focus-visible {
    outline: 2px solid var(--color-focus-ring);
    outline-offset: -2px;
  }
}

.fx-cal-week__wd {
  font-size: 12px;
  color: var(--color-text-muted);
}

.fx-cal-week__num {
  font-size: 16px;
  font-weight: 650;
  font-variant-numeric: tabular-nums;
}

.fx-cal-week__list {
  padding: 8px;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.fx-cal-week__empty {
  font-size: 12px;
  color: var(--color-text-muted);
}

.fx-cal-day {
  padding: 16px;
  display: flex;
  flex-direction: column;
  gap: 18px;
}

.fx-cal-day__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
}

.fx-cal-day__title {
  font-size: 18px;
  margin: 0;
}

.fx-cal-day__section {
  display: flex;
  flex-direction: column;
  gap: 8px;

  h3 {
    font-size: 13px;
    color: var(--color-text-muted);
    margin: 0;
  }
}

.fx-cal-day__list {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.fx-cal-day__timeline {
  border-top: 1px solid var(--color-border);
}

.fx-cal-hour {
  display: grid;
  grid-template-columns: 60px minmax(0, 1fr);
  min-height: 40px;
  border-bottom: 1px solid var(--color-border);
}

.fx-cal-hour__label {
  font-size: 11px;
  color: var(--color-text-muted);
  padding: 6px 8px 6px 0;
  font-variant-numeric: tabular-nums;
}

.fx-cal-hour__slot {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 4px 0;
}

.fx-cal-agenda {
  padding: 16px;
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.fx-cal-overdue-box {
  background: color-mix(in srgb, var(--color-status-error) 8%, var(--color-bg-elevated));
  border: 1px solid color-mix(in srgb, var(--color-status-error) 45%, var(--color-border));
  border-radius: var(--radius-lg, 10px);
  padding: 12px;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.fx-cal-overdue-box__title {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 13px;
  font-weight: 650;
  color: var(--color-status-error);
  margin: 0;
}

.fx-cal-agenda__groups {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.fx-cal-agenda__group {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.fx-cal-agenda__date {
  font-size: 13px;
  font-weight: 600;
  color: var(--color-text-muted);
  padding-bottom: 4px;
  border-bottom: 1px solid var(--color-border);
  margin: 0;

  &.--today {
    color: var(--color-action-primary);
  }
}

.fx-cal-agenda__items {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.fx-cal-agenda__more {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.fx-cal-detail {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.fx-cal-detail__tags {
  display: flex;
  gap: 6px;
  flex-wrap: wrap;
}

.fx-cal-detail__list {
  display: grid;
  grid-template-columns: 120px minmax(0, 1fr);
  gap: 8px 12px;
  margin: 0;
  font-size: 13px;

  dt {
    color: var(--color-text-muted);
  }

  dd {
    margin: 0;
    color: var(--color-text);
    word-break: break-word;
  }
}

.fx-cal-detail__source {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.fx-cal-detail__note {
  font-size: 12px;
}

@media (max-width: 768px) {
  .fx-cal-layers-toggle {
    display: inline-flex;
  }

  .fx-cal-layout {
    grid-template-columns: minmax(0, 1fr);
  }

  .fx-cal-sidebar {
    display: none;

    &.--open {
      display: flex;
    }
  }

  .fx-cal-sidebar__mobile-head {
    display: flex;
  }

  .fx-cal-cell {
    min-height: 76px;
    padding: 4px;
  }

  .fx-cal-item {
    font-size: 11px;
    padding: 3px 4px;
  }

  .fx-cal-item__time {
    display: none;
  }
}
</style>
