<script setup lang="ts">
import { computed, onScopeDispose, reactive, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import {
  FxCheckbox,
  FxDivider,
  FxInputNumber,
  FxSelect,
  FxSpin,
  FxSwitch,
  FxTag,
  FxText,
  FxTextField,
} from '~/components/ui/controls'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { useSessionStore } from '~/stores/session.store'
import {
  CALENDAR_TIMEZONES,
  createCalendarSourceAdapter,
  createIdempotencyGuard,
  formatOffsetMinutes,
  inspectLocalDateTimeDst,
  isCalendarDenied,
  isSourceRefOpenableInPanel,
  isUuid,
  isValidIanaTimezone,
  normalizeRecurrenceIdInstant,
  parsePgRangeSlot,
  parseScheduleSourceRef,
  reminderHasAccessibleSource,
  resolveDefaultTimezone,
  type CalendarApiError,
  type CalendarBookingResource,
  type CalendarEventDetail,
  type CalendarResource,
  type CreateCalendarEventInput,
  type CreatePersonalReminderInput,
  type EventPartStat,
  type EventScope,
  type EventTransparency,
  type EventVisibility,
  type FreeBusyMap,
  type PersonalReminder,
  type ReminderSourceType,
} from './sourceAdapter'

export interface EventEditorDraft {
  calendar_id: string
  title: string
  description: string
  startDate: string
  startTime: string
  allDay: boolean
  all_day_days: number
  durationMinutes: number
  timezone: string
  utc_offset_minutes: number | null
  rrule: string
  visibility: EventVisibility
  transparency: EventTransparency
  attendees: string[]
  resource_id: string | null
  subject_ref: string | null
  scope: EventScope
  recurrence_id: string | null
  version: number | null
}

const props = withDefaults(defineProps<{
  show: boolean
  mode?: 'create' | 'edit'
  eventId?: string | null
  initialDraft?: Partial<EventEditorDraft> | null
  subjectRef?: string | null
  defaultTab?: 'event' | 'reminder'
  initialExpanded?: boolean
  tzid?: string
  calendars?: CalendarResource[]
  recurrenceId?: string | null
}>(), {
  mode: 'create',
  eventId: null,
  initialDraft: null,
  subjectRef: null,
  defaultTab: 'event',
  initialExpanded: false,
  tzid: '',
  calendars: () => [],
  recurrenceId: null,
})

const emit = defineEmits<{
  close: []
  afterLeave: []
  saved: [event: CalendarEventDetail]
  deleted: [id: string]
  rsvpChanged: [id: string, partstat: EventPartStat]
  reminderChanged: []
}>()

const session = useSessionStore()
const panels = usePanelStackStore()

const VISIBILITY_OPTIONS = [
  { label: 'По умолчанию', value: 'default' },
  { label: 'Публичное', value: 'public' },
  { label: 'Приватное (только занятость)', value: 'private' },
  { label: 'Конфиденциальное', value: 'confidential' },
]

const TRANSPARENCY_OPTIONS = [
  { label: 'Занято (блокирует время)', value: 'opaque' },
  { label: 'Свободно', value: 'transparent' },
]

const SCOPE_OPTIONS: readonly { label: string; value: EventScope }[] = [
  { label: 'Только это событие', value: 'this_only' },
  { label: 'Это и последующие', value: 'this_and_following' },
  { label: 'Вся серия', value: 'all' },
]

const REMINDER_SOURCE_OPTIONS = [
  { label: 'Без источника (только абсолютное)', value: '' },
  { label: 'Задача', value: 'task' },
  { label: 'Событие', value: 'event' },
  { label: 'Сделка', value: 'deal' },
]

const REMINDER_STATE_LABELS: Record<string, string> = {
  scheduled: 'Запланировано',
  sent: 'Отправлено',
  fired: 'Сработало',
  cancelled: 'Отменено',
  failed: 'Ошибка доставки',
  expired: 'Просрочено',
}

const DISCUSSION_STATUS_META: Record<string, { label: string; tone: 'success' | 'warning' | 'error' | 'info' | 'default' }> = {
  ready: { label: 'Обсуждение Chatom готово', tone: 'success' },
  pending: { label: 'Обсуждение Chatom создаётся…', tone: 'info' },
  creating: { label: 'Обсуждение Chatom создаётся…', tone: 'info' },
  failed: { label: 'Не удалось создать обсуждение Chatom (встреча сохранена)', tone: 'warning' },
  unavailable: { label: 'Chatom недоступен (встреча сохранена)', tone: 'warning' },
  skipped: { label: 'Обсуждение не требуется', tone: 'default' },
}

const expanded = ref(false)
const activeTab = ref<'event' | 'reminder'>('event')
const loadingEvent = ref(false)
const saving = ref(false)
const deleting = ref(false)
const rsvpBusy = ref(false)
const reminderBusy = ref(false)
const loadingResources = ref(false)
const loadingFreeBusy = ref(false)
const loadingReminders = ref(false)

const errorMsg = ref<string | null>(null)
const successMsg = ref<string | null>(null)
const attendeeError = ref<string | null>(null)
const accessDenied = ref(false)
const accessDeniedMsg = ref<string | null>(null)
const lastFailedAction = ref<'load' | 'save' | 'delete' | 'rsvp' | null>(null)
const lastRsvpPartstat = ref<EventPartStat | null>(null)
const conflictBanner = ref<{
  message: string
  latestEvent: CalendarEventDetail | null
  kind: 'event' | 'resource' | 'rsvp' | 'reminder'
} | null>(null)

const availableCalendars = ref<CalendarResource[]>([])
const resources = ref<CalendarBookingResource[]>([])
const freeBusyState = ref<'idle' | 'loading' | 'ready' | 'unknown' | 'forbidden'>('idle')
const freeBusyData = ref<FreeBusyMap>({})
const loadedEvent = ref<CalendarEventDetail | null>(null)
const discussionStatus = ref<string | null>(null)
const discussionChannelId = ref<string | null>(null)
const myPartstat = ref<EventPartStat | null>(null)
const attendeeInput = ref('')

// Personal reminder form state
const reminders = ref<PersonalReminder[]>([])
const remindersDenied = ref(false)
const reminderError = ref<string | null>(null)
const reminderNotice = ref<string | null>(null)
const lastFailedReminderAction = ref<'load' | 'create' | 'update' | 'cancel' | null>(null)
const lastFailedReminderTarget = ref<PersonalReminder | null>(null)
const reminderSourceType = ref<'' | ReminderSourceType>('')
const reminderSourceId = ref('')
const reminderOccurrenceKey = ref('')
const reminderMode = ref<'absolute' | 'relative'>('absolute')
const reminderDate = ref('')
const reminderTime = ref('10:00')
const reminderOffsetMinutes = ref<number>(15)
const editingReminder = ref<PersonalReminder | null>(null)
const editReminderMode = ref<'absolute' | 'relative'>('absolute')
const editReminderDate = ref('')
const editReminderTime = ref('10:00')
const editReminderOffsetMinutes = ref<number>(15)

const eventSaveGuard = createIdempotencyGuard()
const eventDeleteGuard = createIdempotencyGuard()
const rsvpGuard = createIdempotencyGuard()
const reminderSaveGuard = createIdempotencyGuard()
const reminderCancelGuard = createIdempotencyGuard()

let loadCtrl: AbortController | null = null
let fbCtrl: AbortController | null = null
let remCtrl: AbortController | null = null
let resCtrl: AbortController | null = null
let fbTimer: ReturnType<typeof setTimeout> | null = null

const busy = computed(() => saving.value || deleting.value || rsvpBusy.value || reminderBusy.value)
const isEdit = computed(() => props.mode === 'edit' && Boolean(props.eventId))

const sheetWidth = computed(() => (expanded.value || activeTab.value === 'reminder' ? 780 : 520))

const sheetTitle = computed(() => {
  if (activeTab.value === 'reminder') return 'Личные напоминания'
  if (isEdit.value) return expanded.value ? 'Редактирование встречи' : 'Встреча'
  return expanded.value ? 'Новая встреча' : 'Быстрое создание встречи'
})

function pad2(n: number): string {
  return String(n).padStart(2, '0')
}

function defaultStartDate(): string {
  const d = new Date()
  return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`
}

function defaultStartTime(): string {
  const d = new Date()
  const h = (d.getHours() + 1) % 24
  return `${pad2(h)}:00`
}

const draft = reactive<EventEditorDraft>({
  calendar_id: '',
  title: '',
  description: '',
  startDate: defaultStartDate(),
  startTime: defaultStartTime(),
  allDay: false,
  all_day_days: 1,
  durationMinutes: 60,
  timezone: props.tzid || resolveDefaultTimezone(),
  utc_offset_minutes: null,
  rrule: '',
  visibility: 'default',
  transparency: 'opaque',
  attendees: [],
  resource_id: null,
  subject_ref: null,
  scope: 'all',
  recurrence_id: null,
  version: null,
})

const calendarAvailable = computed(() => Boolean(draft.calendar_id) &&
  (isEdit.value || availableCalendars.value.some((cal) => cal.id === draft.calendar_id)),
)

const calendarOptions = computed(() =>
  availableCalendars.value.map((c) => ({
    label: `${c.name}${c.is_default ? ' (основной)' : ''}`,
    value: c.id,
  })),
)

const timezoneOptions = computed(() => {
  const set = new Set<string>(CALENDAR_TIMEZONES)
  if (draft.timezone && isValidIanaTimezone(draft.timezone)) set.add(draft.timezone)
  if (props.tzid && isValidIanaTimezone(props.tzid)) set.add(props.tzid)
  return [...set].map((tz) => ({ label: tz, value: tz }))
})

const parsedDraftSubjectRef = computed(() => parseScheduleSourceRef(draft.subject_ref))

function openDraftSubjectSource() {
  const ref = parsedDraftSubjectRef.value
  if (!isSourceRefOpenableInPanel(ref)) return
  emit('close')
  void panels.open({ kind: ref.kind, id: ref.id })
}

const resourceOptions = computed(() => [
  { label: 'Без переговорной', value: '' },
  ...resources.value.map((r) => ({
    label: `${r.name || r.code || r.id}${r.capacity ? ` (${r.capacity} чел.)` : ''} · ${r.kind}`,
    value: r.id,
  })),
])

const selectedResource = computed(() =>
  draft.resource_id ? resources.value.find((r) => r.id === draft.resource_id) ?? null : null,
)

const dtstartLocal = computed(() => {
  const time = draft.allDay ? '00:00:00' : `${(draft.startTime || '09:00').slice(0, 5)}:00`
  return `${draft.startDate}T${time}`
})

const dstInspection = computed(() => {
  if (draft.allDay || !draft.startDate || !draft.startTime || !isValidIanaTimezone(draft.timezone)) {
    return null
  }
  return inspectLocalDateTimeDst(dtstartLocal.value, draft.timezone)
})

const dstOffsetOptions = computed(() => {
  if (dstInspection.value?.kind !== 'ambiguous') return []
  return dstInspection.value.offsets.map((o, idx) => ({
    label: `${idx === 0 ? 'Первое' : 'Повторное'} вхождение (${o.label})`,
    value: o.minutes,
  }))
})

watch(dstInspection, (info) => {
  if (info?.kind === 'ambiguous') {
    const allowed = info.offsets.map((o) => o.minutes)
    if (draft.utc_offset_minutes === null || !allowed.includes(draft.utc_offset_minutes)) {
      draft.utc_offset_minutes = info.offsets[0]!.minutes
    }
  } else if (info?.kind === 'normal') {
    draft.utc_offset_minutes = info.offsetMinutes
  } else if (info?.kind === 'gap') {
    draft.utc_offset_minutes = info.offsetMinutes
  } else {
    draft.utc_offset_minutes = null
  }
})

const isRecurring = computed(() =>
  isEdit.value ? Boolean(loadedEvent.value?.rrule) : Boolean(draft.rrule.trim()),
)
const singleOccurrence = computed(() => isEdit.value && isRecurring.value && draft.scope === 'this_only')
const detailMissing = computed(() => isEdit.value && (loadingEvent.value || loadedEvent.value?.id !== props.eventId))

const discussionMeta = computed(() => {
  if (!discussionStatus.value) return null
  return DISCUSSION_STATUS_META[discussionStatus.value] ?? {
    label: `Статус обсуждения: ${discussionStatus.value}`,
    tone: 'info' as const,
  }
})

const freeBusySummary = computed(() => {
  const out: Array<{ label: string; start: string; end: string; status: string; transparency: string; target: 'calendar' | 'resource' }> = []
  const calSlots = draft.calendar_id ? freeBusyData.value[draft.calendar_id] ?? [] : []
  for (const item of calSlots) {
    const parsed = parsePgRangeSlot(item.slot)
    out.push({
      label: 'Календарь',
      start: parsed?.start ?? item.slot,
      end: parsed?.end ?? '',
      status: item.status,
      transparency: item.transparency,
      target: 'calendar',
    })
  }
  const resCalId = selectedResource.value?.calendar_id
  if (resCalId && resCalId !== draft.calendar_id) {
    for (const item of freeBusyData.value[resCalId] ?? []) {
      const parsed = parsePgRangeSlot(item.slot)
      out.push({
        label: `Переговорная: ${selectedResource.value?.name || selectedResource.value?.code || 'ресурс'}`,
        start: parsed?.start ?? item.slot,
        end: parsed?.end ?? '',
        status: item.status,
        transparency: item.transparency,
        target: 'resource',
      })
    }
  }
  return out
})

const proposedIntervalUtc = computed<{ startMs: number; endMs: number } | null>(() => {
  if (!isValidLocalDate(draft.startDate) || !isValidIanaTimezone(draft.timezone)) return null
  if (draft.allDay) {
    const days = Math.max(1, Math.round(draft.all_day_days || 1))
    const startInfo = inspectLocalDateTimeDst(`${draft.startDate}T00:00:00`, draft.timezone)
    const [y, m, d] = draft.startDate.split('-').map(Number)
    const nextDt = new Date(Date.UTC(y!, m! - 1, d! + days))
    const endDate = `${nextDt.getUTCFullYear()}-${pad2(nextDt.getUTCMonth() + 1)}-${pad2(nextDt.getUTCDate())}`
    const endInfo = inspectLocalDateTimeDst(`${endDate}T00:00:00`, draft.timezone)
    const startIso = startInfo?.kind === 'normal'
      ? startInfo.iso
      : startInfo?.kind === 'ambiguous'
        ? startInfo.offsets[0]!.iso
        : startInfo?.normalizedIso
    const endIso = endInfo?.kind === 'normal'
      ? endInfo.iso
      : endInfo?.kind === 'ambiguous'
        ? endInfo.offsets[0]!.iso
        : endInfo?.normalizedIso
    if (!startIso || !endIso) return null
    const startMs = Date.parse(startIso)
    const endMs = Date.parse(endIso)
    return Number.isFinite(startMs) && Number.isFinite(endMs) && endMs > startMs ? { startMs, endMs } : null
  }
  if (!isValidLocalTime(draft.startTime)) return null
  const info = dstInspection.value
  let startIso: string | null = null
  if (info?.kind === 'normal') {
    startIso = info.iso
  } else if (info?.kind === 'ambiguous') {
    const match = info.offsets.find((o) => o.minutes === draft.utc_offset_minutes) ?? info.offsets[0]!
    startIso = match.iso
  } else if (info?.kind === 'gap') {
    startIso = info.normalizedIso
  }
  if (!startIso) return null
  const startMs = Date.parse(startIso)
  const durationMs = Math.max(1, Math.round(draft.durationMinutes || 60)) * 60_000
  return Number.isFinite(startMs) ? { startMs, endMs: startMs + durationMs } : null
})

const endDateTimePreview = computed<{ date: string; time: string; crossesMidnight: boolean } | null>(() => {
  if (draft.allDay || !proposedIntervalUtc.value || !isValidIanaTimezone(draft.timezone)) return null
  const parts = localDateTimePartsInTz(new Date(proposedIntervalUtc.value.endMs).toISOString(), draft.timezone)
  return {
    date: parts.date,
    time: parts.time,
    crossesMidnight: parts.date !== draft.startDate,
  }
})

const freeBusyHasOverlap = computed(() => {
  const interval = proposedIntervalUtc.value
  if (!interval) return false
  return freeBusySummary.value.some((slot) => {
    if (slot.transparency === 'transparent' || slot.status === 'cancelled') return false
    const s = Date.parse(slot.start)
    const e = Date.parse(slot.end)
    if (!Number.isFinite(s) || !Number.isFinite(e) || e <= s) return false
    return s < interval.endMs && e > interval.startMs
  })
})

const reminderHasSource = computed(() => Boolean(reminderSourceType.value && reminderSourceId.value.trim()))

function isValidLocalDate(ymd: string): boolean {
  const m = ymd.trim().match(/^(\d{4})-(\d{2})-(\d{2})$/)
  if (!m) return false
  const y = Number(m[1])
  const mo = Number(m[2])
  const d = Number(m[3])
  if (mo < 1 || mo > 12 || d < 1 || d > 31) return false
  const dt = new Date(Date.UTC(y, mo - 1, d))
  return dt.getUTCFullYear() === y && dt.getUTCMonth() === mo - 1 && dt.getUTCDate() === d
}

function isValidLocalTime(hm: string): boolean {
  const m = hm.trim().match(/^(\d{2}):(\d{2})$/)
  if (!m) return false
  const hh = Number(m[1])
  const mm = Number(m[2])
  return hh >= 0 && hh <= 23 && mm >= 0 && mm <= 59
}

function formatCalendarProblemMessage(err: CalendarApiError, fallback: string): string {
  const baseMsg = err.message?.trim() || fallback
  const errorsObj = err.problem && typeof err.problem.errors === 'object' && err.problem.errors !== null
    ? err.problem.errors as Record<string, unknown>
    : null
  if (!errorsObj) return baseMsg
  const details: string[] = []
  for (const [field, val] of Object.entries(errorsObj)) {
    if (Array.isArray(val) && val.length && typeof val[0] === 'string') {
      details.push(`${field}: ${val[0]}`)
    } else if (typeof val === 'string' && val.trim()) {
      details.push(`${field}: ${val}`)
    }
  }
  return details.length ? `${baseMsg} (${details.slice(0, 3).join('; ')})` : baseMsg
}

function isRetryableError(err: CalendarApiError): boolean {
  if (isCalendarDenied(err)) return false
  if (typeof err.status !== 'number') return true
  return err.status >= 500 || err.status === 408 || err.status === 429
}

function failClosedEvent(message?: string) {
  abortBackground()
  eventSaveGuard.settled()
  eventDeleteGuard.settled()
  rsvpGuard.settled()
  reminderSaveGuard.settled()
  reminderCancelGuard.settled()
  accessDenied.value = true
  accessDeniedMsg.value = message || 'Нет доступа к встрече (403).'
  errorMsg.value = null
  successMsg.value = null
  attendeeError.value = null
  conflictBanner.value = null
  lastFailedAction.value = null
  lastRsvpPartstat.value = null
  loadedEvent.value = null
  discussionStatus.value = null
  discussionChannelId.value = null
  myPartstat.value = null
  freeBusyData.value = {}
  freeBusyState.value = 'forbidden'
  reminders.value = []
  remindersDenied.value = true
  editingReminder.value = null
  lastFailedReminderAction.value = null
  lastFailedReminderTarget.value = null
  draft.calendar_id = ''
  attendeeInput.value = ''
  reminderSourceId.value = ''
  reminderOccurrenceKey.value = ''
  draft.title = ''
  draft.description = ''
  draft.attendees = []
  draft.resource_id = null
  draft.subject_ref = null
  draft.rrule = ''
  draft.version = null
  draft.recurrence_id = null
}

function failClosedReminders(message?: string) {
  remCtrl?.abort()
  remCtrl = null
  reminderSaveGuard.settled()
  reminderCancelGuard.settled()
  remindersDenied.value = true
  reminders.value = []
  editingReminder.value = null
  reminderNotice.value = null
  lastFailedReminderAction.value = null
  lastFailedReminderTarget.value = null
  reminderError.value = message || 'Нет доступа к личным напоминаниям.'
}

function formatIsoShort(iso: string, tz: string): string {
  const dt = new Date(iso)
  if (!Number.isFinite(dt.getTime())) return iso
  try {
    return new Intl.DateTimeFormat('ru-RU', {
      timeZone: isValidIanaTimezone(tz) ? tz : 'UTC',
      day: '2-digit',
      month: '2-digit',
      year: 'numeric',
      hour: '2-digit',
      minute: '2-digit',
      hour12: false,
    }).format(dt)
  } catch {
    return iso
  }
}

function localDateTimePartsInTz(iso: string, tz: string): { date: string; time: string } {
  const dt = new Date(iso)
  if (!Number.isFinite(dt.getTime())) {
    return { date: defaultStartDate(), time: defaultStartTime() }
  }
  const safeTz = isValidIanaTimezone(tz) ? tz : 'UTC'
  const parts = Object.fromEntries(
    new Intl.DateTimeFormat('en-CA', {
      timeZone: safeTz,
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      hour12: false,
    }).formatToParts(dt).map((p) => [p.type, p.value]),
  )
  const hh = parts.hour === '24' ? '00' : (parts.hour ?? '09')
  return {
    date: `${parts.year}-${parts.month}-${parts.day}`,
    time: `${hh}:${parts.minute ?? '00'}`,
  }
}

function parseSubjectRef(raw: string | null | undefined): { type: ReminderSourceType; id: string } | null {
  if (!raw) return null
  const m = raw.match(/^(?:tasks\.task|task|calendar\.event|event|crm\.deal|deal):([0-9a-f-]{36})$/i)
  if (!m) return null
  const prefix = raw.split(':')[0]!.toLowerCase()
  const type: ReminderSourceType = prefix.includes('task')
    ? 'task'
    : prefix.includes('deal')
      ? 'deal'
      : 'event'
  return { type, id: m[1]! }
}

function applyEventToDraft(ev: CalendarEventDetail) {
  loadedEvent.value = ev
  const requestedRecurrence = ev.rrule ? props.recurrenceId ?? ev.recurrence_id ?? ev.instance_key ?? null : null
  if (!ev.rrule) draft.scope = 'all'
  reminderOccurrenceKey.value = requestedRecurrence ?? ''
  const normalizedRecurrence = normalizeRecurrenceIdInstant(requestedRecurrence) ?? requestedRecurrence
  const preserveOccurrenceStart = Boolean(
    requestedRecurrence && props.recurrenceId &&
    props.initialDraft?.startDate &&
    isValidLocalDate(props.initialDraft.startDate),
  )
  const initialTz = props.initialDraft?.timezone && isValidIanaTimezone(props.initialDraft.timezone)
    ? props.initialDraft.timezone
    : null
  const tz = preserveOccurrenceStart && initialTz
    ? initialTz
    : ev.timezone && isValidIanaTimezone(ev.timezone)
      ? ev.timezone
      : (draft.timezone || resolveDefaultTimezone())

  draft.calendar_id = ev.calendar_id
  draft.title = ev.title ?? ''
  draft.description = ev.description ?? ''
  draft.timezone = tz
  if (preserveOccurrenceStart) {
    draft.startDate = props.initialDraft!.startDate!
    if (props.initialDraft?.startTime && isValidLocalTime(props.initialDraft.startTime)) {
      draft.startTime = props.initialDraft.startTime
    }
  } else if (ev.dtstart_local) {
    const m = ev.dtstart_local.match(/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})/)
    if (m) {
      draft.startDate = m[1]!
      draft.startTime = m[2]!
    }
  } else if (ev.starts_at) {
    const parts = localDateTimePartsInTz(ev.starts_at, tz)
    draft.startDate = parts.date
    draft.startTime = parts.time
  }
  if (typeof ev.all_day_days === 'number' && ev.all_day_days > 0) {
    draft.allDay = true
    draft.all_day_days = ev.all_day_days
  } else {
    draft.allDay = false
    draft.all_day_days = 1
    if (typeof ev.duration_seconds === 'number' && ev.duration_seconds > 0) {
      draft.durationMinutes = Math.max(1, Math.round(ev.duration_seconds / 60))
    } else if (ev.starts_at && ev.ends_at) {
      const diff = (Date.parse(ev.ends_at) - Date.parse(ev.starts_at)) / 60_000
      if (Number.isFinite(diff) && diff > 0) draft.durationMinutes = Math.max(1, Math.round(diff))
    }
  }
  draft.utc_offset_minutes = preserveOccurrenceStart ? draft.utc_offset_minutes : (ev.utc_offset_minutes ?? null)
  draft.rrule = ev.rrule ?? ''
  draft.visibility = ev.visibility ?? 'default'
  draft.transparency = ev.transparency ?? 'opaque'
  draft.attendees = [...(ev.attendees ?? [])]
  draft.resource_id = ev.resource_id ?? null
  draft.subject_ref = ev.subject_ref ?? draft.subject_ref ?? null
  draft.recurrence_id = normalizedRecurrence
  draft.version = typeof ev.version === 'number' ? ev.version : null
  discussionStatus.value = ev.discussion_status ?? null
  discussionChannelId.value = ev.discussion_channel_id ?? null
  myPartstat.value = ev.my_partstat ?? null
}

function resetDraftFromProps() {
  eventSaveGuard.settled()
  eventDeleteGuard.settled()
  rsvpGuard.settled()
  reminderSaveGuard.settled()
  reminderCancelGuard.settled()
  accessDenied.value = false
  accessDeniedMsg.value = null
  remindersDenied.value = false
  errorMsg.value = null
  successMsg.value = null
  attendeeError.value = null
  attendeeInput.value = ''
  conflictBanner.value = null
  lastFailedAction.value = null
  lastRsvpPartstat.value = null
  reminderError.value = null
  reminderNotice.value = null
  lastFailedReminderAction.value = null
  lastFailedReminderTarget.value = null
  loadedEvent.value = null
  discussionStatus.value = null
  discussionChannelId.value = null
  myPartstat.value = null
  editingReminder.value = null
  freeBusyState.value = 'idle'
  freeBusyData.value = {}
  reminders.value = []

  const tz = props.initialDraft?.timezone || props.tzid || resolveDefaultTimezone()
  draft.calendar_id = props.initialDraft?.calendar_id || availableCalendars.value[0]?.id || ''
  draft.title = props.initialDraft?.title ?? ''
  draft.description = props.initialDraft?.description ?? ''
  draft.startDate = props.initialDraft?.startDate || defaultStartDate()
  draft.startTime = props.initialDraft?.startTime || defaultStartTime()
  draft.allDay = Boolean(props.initialDraft?.allDay)
  draft.all_day_days = props.initialDraft?.all_day_days ?? 1
  draft.durationMinutes = props.initialDraft?.durationMinutes ?? 60
  draft.timezone = isValidIanaTimezone(tz) ? tz : resolveDefaultTimezone()
  draft.utc_offset_minutes = props.initialDraft?.utc_offset_minutes ?? null
  draft.rrule = props.initialDraft?.rrule ?? ''
  draft.visibility = props.initialDraft?.visibility ?? 'default'
  draft.transparency = props.initialDraft?.transparency ?? 'opaque'
  draft.attendees = [...(props.initialDraft?.attendees ?? [])]
  draft.resource_id = props.initialDraft?.resource_id ?? null
  draft.subject_ref = props.initialDraft?.subject_ref ?? props.subjectRef ?? null
  draft.scope = props.initialDraft?.scope ?? (props.recurrenceId ? 'this_only' : 'all')
  const rawRecurrence = props.recurrenceId ?? props.initialDraft?.recurrence_id ?? null
  draft.recurrence_id = normalizeRecurrenceIdInstant(rawRecurrence) ?? rawRecurrence
  draft.version = props.initialDraft?.version ?? null

  expanded.value = Boolean(props.initialExpanded || isEdit.value)
  activeTab.value = props.defaultTab

  // Prefill reminder source
  reminderDate.value = draft.startDate
  reminderTime.value = draft.startTime
  reminderOccurrenceKey.value = draft.recurrence_id ?? ''
  const parsedSubject = parseSubjectRef(draft.subject_ref)
  if (isEdit.value && props.eventId) {
    reminderSourceType.value = 'event'
    reminderSourceId.value = props.eventId
    reminderMode.value = 'relative'
  } else if (parsedSubject) {
    reminderSourceType.value = parsedSubject.type
    reminderSourceId.value = parsedSubject.id
    reminderMode.value = 'relative'
  } else {
    reminderSourceType.value = ''
    reminderSourceId.value = ''
    reminderMode.value = 'absolute'
  }
}

function abortBackground() {
  loadCtrl?.abort()
  loadCtrl = null
  loadingEvent.value = false
  fbCtrl?.abort()
  fbCtrl = null
  loadingFreeBusy.value = false
  remCtrl?.abort()
  remCtrl = null
  loadingReminders.value = false
  resCtrl?.abort()
  resCtrl = null
  loadingResources.value = false
  if (fbTimer) {
    clearTimeout(fbTimer)
    fbTimer = null
  }
}

async function ensureCalendarsAndResources() {
  if (!session.activeCompanyId || !session.activeRoleId) return
  resCtrl?.abort()
  const ctrl = new AbortController()
  resCtrl = ctrl
  loadingResources.value = true
  try {
    const adapter = createCalendarSourceAdapter({ signal: ctrl.signal })
    const [cals, resList] = await Promise.all([
      availableCalendars.value.length
        ? Promise.resolve(availableCalendars.value)
        : adapter.listCalendars(ctrl.signal).catch(() => []),
      adapter.listResources(ctrl.signal).catch(() => []),
    ])
    if (ctrl.signal.aborted) return
    availableCalendars.value = cals
    if (!isEdit.value && !cals.some((cal) => cal.id === draft.calendar_id)) {
      draft.calendar_id = ''
    }
    if (!isEdit.value && !resList.some((resource) => resource.id === draft.resource_id)) {
      draft.resource_id = null
    }
    if (!draft.calendar_id && cals.length) {
      draft.calendar_id = (cals.find((c) => c.is_default) ?? cals[0]!).id
    }
    resources.value = resList
  } finally {
    if (resCtrl === ctrl) loadingResources.value = false
  }
}

async function loadExistingEvent() {
  if (!isEdit.value || !props.eventId || accessDenied.value) return
  loadCtrl?.abort()
  const ctrl = new AbortController()
  loadCtrl = ctrl
  loadingEvent.value = true
  errorMsg.value = null
  lastFailedAction.value = null
  try {
    const adapter = createCalendarSourceAdapter({ signal: ctrl.signal })
    const detail = await adapter.getEvent(props.eventId, ctrl.signal)
    if (ctrl.signal.aborted) return
    if (detail.id !== props.eventId) {
      failClosedEvent('Не удалось подтвердить идентификатор встречи.')
      return
    }
    applyEventToDraft(detail)
  } catch (err) {
    if (ctrl.signal.aborted) return
    if (isCalendarDenied(err)) {
      failClosedEvent(err instanceof Error ? err.message : undefined)
      return
    }
    const apiErr = err as CalendarApiError
    errorMsg.value = formatCalendarProblemMessage(apiErr, 'Не удалось загрузить событие')
    lastFailedAction.value = 'load'
  } finally {
    if (loadCtrl === ctrl) {
      loadingEvent.value = false
      if (!detailMissing.value) scheduleFreeBusy()
    }
  }
}

async function loadFreeBusyPreview() {
  if (!props.show || activeTab.value !== 'event' || accessDenied.value) return
  if (detailMissing.value || !calendarAvailable.value) return
  const calIds = new Set<string>()
  if (draft.calendar_id) calIds.add(draft.calendar_id)
  if (selectedResource.value?.calendar_id) calIds.add(selectedResource.value.calendar_id)
  if (!calIds.size || !isValidLocalDate(draft.startDate) || !isValidIanaTimezone(draft.timezone)) {
    freeBusyState.value = 'idle'
    freeBusyData.value = {}
    return
  }

  fbCtrl?.abort()
  const ctrl = new AbortController()
  fbCtrl = ctrl
  loadingFreeBusy.value = true
  freeBusyState.value = 'loading'
  try {
    const startDayInfo = inspectLocalDateTimeDst(`${draft.startDate}T00:00:00`, draft.timezone)
    const startOffset = startDayInfo?.kind === 'ambiguous'
      ? formatOffsetMinutes(draft.utc_offset_minutes ?? startDayInfo.offsets[0]!.minutes)
      : startDayInfo?.kind === 'normal'
        ? formatOffsetMinutes(startDayInfo.offsetMinutes)
        : startDayInfo?.kind === 'gap'
          ? formatOffsetMinutes(startDayInfo.offsetMinutes)
          : '+00:00'
    const from = `${draft.startDate}T00:00:00${startOffset}`
    const [y, m, d] = draft.startDate.split('-').map(Number)
    let daysSpan = Math.max(1, draft.allDay ? Math.round(draft.all_day_days || 1) : 1)
    if (!draft.allDay && proposedIntervalUtc.value) {
      const endDateParts = localDateTimePartsInTz(new Date(proposedIntervalUtc.value.endMs).toISOString(), draft.timezone)
      const [ey, em, ed] = endDateParts.date.split('-').map(Number)
      const diffDays = Math.round((Date.UTC(ey!, em! - 1, ed!) - Date.UTC(y!, m! - 1, d!)) / 86_400_000)
      daysSpan = Math.max(1, diffDays + 1)
    }
    const nextDay = new Date(Date.UTC(y || 1970, (m || 1) - 1, (d || 1) + daysSpan))
    const untilDate = `${nextDay.getUTCFullYear()}-${pad2(nextDay.getUTCMonth() + 1)}-${pad2(nextDay.getUTCDate())}`
    const untilDayInfo = inspectLocalDateTimeDst(`${untilDate}T00:00:00`, draft.timezone)
    const untilOffset = untilDayInfo?.kind === 'ambiguous'
      ? formatOffsetMinutes(untilDayInfo.offsets[0]!.minutes)
      : untilDayInfo?.kind === 'normal'
        ? formatOffsetMinutes(untilDayInfo.offsetMinutes)
        : untilDayInfo?.kind === 'gap'
          ? formatOffsetMinutes(untilDayInfo.offsetMinutes)
          : startOffset
    const until = `${untilDate}T00:00:00${untilOffset}`

    const adapter = createCalendarSourceAdapter({ signal: ctrl.signal })
    const result = await adapter.getFreeBusy({ from, until, calendar_ids: [...calIds] }, ctrl.signal)
    if (ctrl.signal.aborted) return
    freeBusyData.value = result
    freeBusyState.value = 'ready'
  } catch (err) {
    if (ctrl.signal.aborted) return
    freeBusyData.value = {}
    freeBusyState.value = isCalendarDenied(err) ? 'forbidden' : 'unknown'
  } finally {
    if (fbCtrl === ctrl) loadingFreeBusy.value = false
  }
}

function scheduleFreeBusy() {
  if (fbTimer) clearTimeout(fbTimer)
  fbTimer = setTimeout(() => { void loadFreeBusyPreview() }, 180)
}

async function loadReminders() {
  if (!props.show || !session.activeCompanyId || !session.activeRoleId || accessDenied.value) return
  remCtrl?.abort()
  const ctrl = new AbortController()
  remCtrl = ctrl
  loadingReminders.value = true
  reminderError.value = null
  lastFailedReminderAction.value = null
  lastFailedReminderTarget.value = null
  try {
    const adapter = createCalendarSourceAdapter({ signal: ctrl.signal })
    const [y, m, d] = (draft.startDate || defaultStartDate()).split('-').map(Number)
    const startDt = new Date(Date.UTC(y || 2026, (m || 1) - 1, (d || 1) - 7))
    const endDt = new Date(Date.UTC(y || 2026, (m || 1) - 1, (d || 1) + 60))
    const page = await adapter.listPersonalReminders(
      { start: startDt.toISOString(), end: endDt.toISOString() },
      ctrl.signal,
    )
    if (ctrl.signal.aborted) return
    remindersDenied.value = false
    reminders.value = page.items
  } catch (err) {
    if (ctrl.signal.aborted) return
    if (isCalendarDenied(err)) {
      failClosedReminders('Нет доступа к личным напоминаниям.')
      return
    }
    const apiErr = err as CalendarApiError
    reminderError.value = formatCalendarProblemMessage(apiErr, 'Не удалось загрузить напоминания.')
    if (isRetryableError(apiErr)) lastFailedReminderAction.value = 'load'
  } finally {
    if (remCtrl === ctrl) loadingReminders.value = false
  }
}

function addAttendee() {
  attendeeError.value = null
  const raw = attendeeInput.value.trim()
  if (!raw) return
  const parts = raw.split(/[\s,;]+/).map((s) => s.trim()).filter(Boolean)
  const invalid = parts.filter((id) => !isUuid(id))
  if (invalid.length) {
    attendeeError.value = `Некорректный UUID участника: ${invalid.slice(0, 2).join(', ')}. Ввод сохранён.`
    return
  }
  const existingLower = new Set(draft.attendees.map((id) => id.toLowerCase()))
  const toAdd: string[] = []
  for (const id of parts) {
    const lower = id.toLowerCase()
    if (!existingLower.has(lower)) {
      existingLower.add(lower)
      toAdd.push(lower)
    }
  }
  if (draft.attendees.length + toAdd.length > 100) {
    attendeeError.value = 'Можно указать не более 100 участников.'
    return
  }
  draft.attendees.push(...toAdd)
  attendeeInput.value = ''
}

function removeAttendee(id: string) {
  draft.attendees = draft.attendees.filter((item) => item !== id)
}

function expandToFull() {
  // Single reactive draft — zero loss when switching from quick to full form.
  expanded.value = true
  void loadFreeBusyPreview()
}

function buildEventPayload(options: { omitRrule?: boolean; omitNullResource?: boolean } = {}): CreateCalendarEventInput {
  const base: CreateCalendarEventInput = {
    calendar_id: draft.calendar_id,
    title: draft.title.trim(),
    description: draft.description.trim() || null,
    dtstart_local: dtstartLocal.value,
    timezone: draft.timezone,
    visibility: draft.visibility,
    transparency: draft.transparency,
    ...(!singleOccurrence.value && { attendees: draft.attendees }),
    subject_ref: draft.subject_ref || null,
  }
  if (!options.omitNullResource || draft.resource_id) {
    base.resource_id = draft.resource_id || null
  }
  if (!options.omitRrule) {
    base.rrule = draft.rrule.trim() || null
  }
  if (draft.allDay) {
    base.all_day_days = Math.max(1, Math.round(draft.all_day_days || 1))
  } else {
    base.duration_seconds = Math.max(60, Math.round((draft.durationMinutes || 60) * 60))
    if (draft.utc_offset_minutes !== null) {
      base.utc_offset_minutes = draft.utc_offset_minutes
    }
  }
  return base
}

async function handleConflict409(err: CalendarApiError, kind: 'event' | 'resource' | 'rsvp' | 'reminder') {
  let latest: CalendarEventDetail | null = null
  if (isEdit.value && props.eventId && kind !== 'reminder') {
    try {
      const adapter = createCalendarSourceAdapter()
      latest = await adapter.getEvent(props.eventId)
    } catch (fetchErr) {
      if (isCalendarDenied(fetchErr)) {
        failClosedEvent(fetchErr instanceof Error ? fetchErr.message : undefined)
        return
      }
      latest = null
    }
  }
  const hasResourceHint = Boolean(
    draft.resource_id &&
    (err.errorCode?.includes('resource') ||
      err.errorCode?.includes('booking') ||
      err.errorCode?.includes('overlap') ||
      /ресурс|брон|пересеч|переговор/i.test(err.message)),
  )
  conflictBanner.value = {
    kind: hasResourceHint ? 'resource' : kind,
    message: err.message || 'Конфликт версии или занятости ресурса (409). Ваш черновик сохранён.',
    latestEvent: latest,
  }
}

function applyLatestConflictVersion() {
  const latest = conflictBanner.value?.latestEvent
  if (!latest) return
  applyEventToDraft(latest)
  eventSaveGuard.settled()
  rsvpGuard.settled()
  conflictBanner.value = null
  lastFailedAction.value = null
  successMsg.value = `Загружена актуальная версия ${latest.version ?? ''}.`
}

function validateEventDraft(): string | null {
  if (!calendarAvailable.value) return 'Выберите календарь.'
  const title = draft.title.trim()
  if (!title) return 'Введите название встречи.'
  if (title.length > 255) return 'Название встречи не может превышать 255 символов.'
  if (draft.description.length > 12000) return 'Описание встречи не может превышать 12 000 символов.'
  if (!isValidLocalDate(draft.startDate)) return 'Укажите корректную дату начала (ГГГГ-ММ-ДД).'
  if (!isValidIanaTimezone(draft.timezone)) return 'Выберите корректный часовой пояс (IANA).'
  if (draft.allDay) {
    if (!Number.isFinite(draft.all_day_days) || !Number.isInteger(draft.all_day_days) || draft.all_day_days < 1 || draft.all_day_days > 366) {
      return 'Количество дней должно быть целым числом от 1 до 366.'
    }
  } else {
    if (!isValidLocalTime(draft.startTime)) return 'Укажите корректное время начала (ЧЧ:ММ).'
    if (!Number.isFinite(draft.durationMinutes) || draft.durationMinutes < 1 || draft.durationMinutes > 527040) {
      return 'Длительность встречи должна быть от 1 до 527 040 минут.'
    }
  }
  if (draft.rrule.length > 4096) return 'Правило повторения (RRULE) не может превышать 4096 символов.'
  if (draft.attendees.length > 100) return 'Можно указать не более 100 участников.'
  if (draft.attendees.some((id) => !isUuid(id))) return 'Список участников содержит некорректный UUID.'
  if (isEdit.value && isRecurring.value && draft.scope === 'this_only') {
    if (!draft.recurrence_id) {
      return 'Для изменения одного вхождения нужен ключ исходного вхождения (recurrence_id).'
    }
    if (!normalizeRecurrenceIdInstant(draft.recurrence_id)) {
      return 'Ключ вхождения (recurrence_id) должен быть корректным ISO-8601 моментом времени.'
    }
  }
  return null
}

async function submitEvent() {
  if (detailMissing.value) return
  if (saving.value || deleting.value || rsvpBusy.value || accessDenied.value) return
  errorMsg.value = null
  successMsg.value = null
  conflictBanner.value = null
  lastFailedAction.value = null

  const validationError = validateEventDraft()
  if (validationError) {
    errorMsg.value = validationError
    return
  }

  saving.value = true
  try {
    const adapter = createCalendarSourceAdapter()
    const basePayload = buildEventPayload({
      omitRrule: singleOccurrence.value,
      omitNullResource: singleOccurrence.value,
    })
    let saved: CalendarEventDetail
    if (isEdit.value && props.eventId) {
      const normalizedRecurrence = isRecurring.value
        ? (normalizeRecurrenceIdInstant(draft.recurrence_id) ?? draft.recurrence_id ?? undefined)
        : undefined
      const updatePayload = {
        ...basePayload,
        scope: isRecurring.value ? draft.scope : undefined,
        recurrence_id: normalizedRecurrence,
        version: draft.version ?? 1,
      }
      const key = eventSaveGuard.keyFor({ op: 'update', id: props.eventId, payload: updatePayload })
      saved = await adapter.updateEvent(props.eventId, updatePayload, key)
      eventSaveGuard.settled()
    } else {
      const key = eventSaveGuard.keyFor({ op: 'create', payload: basePayload })
      saved = await adapter.createEvent(basePayload, key)
      eventSaveGuard.settled()
    }

    discussionStatus.value = saved.discussion_status ?? discussionStatus.value
    discussionChannelId.value = saved.discussion_channel_id ?? discussionChannelId.value
    if (typeof saved.version === 'number') draft.version = saved.version
    loadedEvent.value = saved
    successMsg.value = isEdit.value ? 'Изменения сохранены.' : 'Встреча создана.'
    emit('saved', saved)
    void loadFreeBusyPreview()
    // Keep open if Chatom discussion failed or returned a warning so the user sees the separate status.
    if (saved.discussion_status !== 'failed' && saved.discussion_status !== 'unavailable' && !isEdit.value) {
      emit('close')
    }
  } catch (err) {
    const apiErr = err as CalendarApiError
    if (isCalendarDenied(apiErr)) {
      failClosedEvent(apiErr.message || undefined)
      return
    }
    if (apiErr.status === 409) {
      // Definitive server response — user must review conflict; next modified submit gets a fresh key.
      eventSaveGuard.settled()
      await handleConflict409(apiErr, draft.resource_id ? 'resource' : 'event')
      return
    }
    if (typeof apiErr.status === 'number' && apiErr.status >= 400 && apiErr.status < 500) {
      eventSaveGuard.settled()
    }
    // Note: on network/5xx errors we intentionally DO NOT call eventSaveGuard.settled()
    // so retrying the exact same draft reuses the stable Idempotency-Key!
    errorMsg.value = formatCalendarProblemMessage(apiErr, 'Не удалось сохранить встречу.')
    if (isRetryableError(apiErr)) lastFailedAction.value = 'save'
  } finally {
    saving.value = false
  }
}

async function handleDeleteEvent() {
  if (detailMissing.value) return
  if (!isEdit.value || !props.eventId || deleting.value || saving.value || rsvpBusy.value || accessDenied.value) return
  deleting.value = true
  errorMsg.value = null
  conflictBanner.value = null
  lastFailedAction.value = null
  try {
    const adapter = createCalendarSourceAdapter()
    const normalizedRecurrence = isRecurring.value
      ? (normalizeRecurrenceIdInstant(draft.recurrence_id) ?? draft.recurrence_id ?? undefined)
      : undefined
    const payload = {
      scope: isRecurring.value ? draft.scope : undefined,
      recurrence_id: normalizedRecurrence,
      version: draft.version ?? undefined,
    }
    const key = eventDeleteGuard.keyFor({ id: props.eventId, ...payload })
    await adapter.deleteEvent(props.eventId, payload, key)
    eventDeleteGuard.settled()
    // Drop local active reminders bound to the deleted event / cancelled occurrence.
    const prevCount = reminders.value.length
    reminders.value = reminders.value.filter((rem) => {
      if (rem.source?.type !== 'event' || rem.source.id !== props.eventId) return true
      if (isRecurring.value && draft.scope === 'this_only' && normalizedRecurrence) {
        return rem.source.occurrenceKey !== normalizedRecurrence
      }
      return false
    })
    if (reminders.value.length !== prevCount) emit('reminderChanged')
    emit('deleted', props.eventId)
    emit('close')
  } catch (err) {
    const apiErr = err as CalendarApiError
    if (isCalendarDenied(apiErr)) {
      failClosedEvent(apiErr.message || undefined)
      return
    }
    if (apiErr.status === 409) {
      eventDeleteGuard.settled()
      await handleConflict409(apiErr, 'event')
      return
    }
    if (typeof apiErr.status === 'number' && apiErr.status >= 400 && apiErr.status < 500) {
      eventDeleteGuard.settled()
    }
    errorMsg.value = formatCalendarProblemMessage(apiErr, 'Не удалось отменить встречу.')
    if (isRetryableError(apiErr)) lastFailedAction.value = 'delete'
  } finally {
    deleting.value = false
  }
}

async function handleRsvp(partstat: EventPartStat) {
  if (detailMissing.value) return
  if (!isEdit.value || !props.eventId || rsvpBusy.value || saving.value || deleting.value || accessDenied.value) return
  rsvpBusy.value = true
  errorMsg.value = null
  conflictBanner.value = null
  lastFailedAction.value = null
  lastRsvpPartstat.value = partstat
  try {
    const adapter = createCalendarSourceAdapter()
    const payload = { partstat, version: draft.version ?? 1 }
    const key = rsvpGuard.keyFor({ id: props.eventId, ...payload })
    await adapter.respondRsvp(props.eventId, payload, key)
    rsvpGuard.settled()
    myPartstat.value = partstat
    successMsg.value = 'Ответ на приглашение обновлён.'
    emit('rsvpChanged', props.eventId, partstat)
  } catch (err) {
    const apiErr = err as CalendarApiError
    if (isCalendarDenied(apiErr)) {
      failClosedEvent(apiErr.message || undefined)
      return
    }
    if (apiErr.status === 409) {
      rsvpGuard.settled()
      await handleConflict409(apiErr, 'rsvp')
      return
    }
    if (typeof apiErr.status === 'number' && apiErr.status >= 400 && apiErr.status < 500) {
      rsvpGuard.settled()
    }
    errorMsg.value = formatCalendarProblemMessage(apiErr, 'Не удалось отправить RSVP.')
    if (isRetryableError(apiErr)) lastFailedAction.value = 'rsvp'
  } finally {
    rsvpBusy.value = false
  }
}

function retryLastEventAction() {
  const action = lastFailedAction.value
  if (action === 'load') return void loadExistingEvent()
  if (action === 'save') return void submitEvent()
  if (action === 'delete') return void handleDeleteEvent()
  if (action === 'rsvp' && lastRsvpPartstat.value) return void handleRsvp(lastRsvpPartstat.value)
}

function buildRemindAtIso(dateStr: string, timeStr: string, tzid: string): string {
  const local = `${dateStr}T${(timeStr || '10:00').slice(0, 5)}:00`
  const info = inspectLocalDateTimeDst(local, tzid)
  if (info?.kind === 'normal') return info.iso
  if (info?.kind === 'ambiguous') return info.offsets[0]!.iso
  if (info?.kind === 'gap') return info.normalizedIso
  return `${local}+00:00`
}

async function submitReminder() {
  if (reminderBusy.value || remindersDenied.value) return
  reminderError.value = null
  reminderNotice.value = null
  conflictBanner.value = null
  lastFailedReminderAction.value = null
  lastFailedReminderTarget.value = null

  if (reminderMode.value === 'relative' && !reminderHasSource.value) {
    reminderError.value = 'Для относительного напоминания выберите источник (задача, событие или сделка).'
    return
  }
  if (reminderSourceType.value && !isUuid(reminderSourceId.value)) {
    reminderError.value = 'Укажите корректный UUID источника напоминания.'
    return
  }
  if (reminderSourceType.value === 'event' && reminderOccurrenceKey.value.trim() && !normalizeRecurrenceIdInstant(reminderOccurrenceKey.value)) {
    reminderError.value = 'Ключ вхождения должен быть корректным ISO-8601 моментом времени.'
    return
  }
  if (reminderMode.value === 'absolute') {
    if (!isValidLocalDate(reminderDate.value) || !isValidLocalTime(reminderTime.value)) {
      reminderError.value = 'Укажите корректные дату и время напоминания.'
      return
    }
  } else if (!Number.isFinite(reminderOffsetMinutes.value) || reminderOffsetMinutes.value < 0 || reminderOffsetMinutes.value > 43200) {
    reminderError.value = 'Смещение должно быть от 0 до 43 200 минут.'
    return
  }

  const normalizedOccKey = reminderSourceType.value === 'event' && reminderOccurrenceKey.value.trim()
    ? (normalizeRecurrenceIdInstant(reminderOccurrenceKey.value) ?? reminderOccurrenceKey.value.trim())
    : null
  const source = reminderHasSource.value
    ? {
        type: reminderSourceType.value as ReminderSourceType,
        id: reminderSourceId.value.trim(),
        occurrenceKey: normalizedOccKey,
      }
    : undefined

  const payload: CreatePersonalReminderInput = reminderMode.value === 'absolute'
    ? {
        ...(source ? { source } : {}),
        tzid: draft.timezone,
        remindAt: buildRemindAtIso(reminderDate.value, reminderTime.value, draft.timezone),
      }
    : {
        source: source!,
        tzid: draft.timezone,
        offsetMinutes: Math.max(0, Math.round(reminderOffsetMinutes.value || 0)),
      }

  reminderBusy.value = true
  try {
    const adapter = createCalendarSourceAdapter()
    const key = reminderSaveGuard.keyFor({ op: 'create', payload })
    const created = await adapter.createPersonalReminder(payload, key)
    reminderSaveGuard.settled()
    reminders.value = [...reminders.value, created].sort((a, b) => Date.parse(a.fireAt) - Date.parse(b.fireAt))
    reminderNotice.value = 'Личное напоминание сохранено.'
    emit('reminderChanged')
  } catch (err) {
    const apiErr = err as CalendarApiError
    if (isCalendarDenied(apiErr)) {
      failClosedReminders(apiErr.message || 'Нет доступа к личным напоминаниям.')
      return
    }
    if (typeof apiErr.status === 'number' && apiErr.status >= 400 && apiErr.status < 500) {
      reminderSaveGuard.settled()
    }
    reminderError.value = formatCalendarProblemMessage(apiErr, 'Не удалось создать напоминание.')
    if (isRetryableError(apiErr)) lastFailedReminderAction.value = 'create'
  } finally {
    reminderBusy.value = false
  }
}

function startEditReminder(rem: PersonalReminder) {
  editingReminder.value = rem
  reminderError.value = null
  lastFailedReminderAction.value = null
  lastFailedReminderTarget.value = null
  if (typeof rem.offsetMinutes === 'number' && reminderHasAccessibleSource(rem)) {
    editReminderMode.value = 'relative'
    editReminderOffsetMinutes.value = rem.offsetMinutes
  } else {
    editReminderMode.value = 'absolute'
    const parts = localDateTimePartsInTz(rem.fireAt, rem.tzid || draft.timezone)
    editReminderDate.value = parts.date
    editReminderTime.value = parts.time
  }
}

async function saveEditReminder() {
  const target = editingReminder.value
  if (!target || reminderBusy.value || remindersDenied.value) return
  reminderError.value = null
  reminderNotice.value = null
  lastFailedReminderAction.value = null
  lastFailedReminderTarget.value = null

  if (editReminderMode.value === 'absolute') {
    if (!isValidLocalDate(editReminderDate.value) || !isValidLocalTime(editReminderTime.value)) {
      reminderError.value = 'Укажите корректные дату и время переноса напоминания.'
      return
    }
  } else if (!Number.isFinite(editReminderOffsetMinutes.value) || editReminderOffsetMinutes.value < 0 || editReminderOffsetMinutes.value > 43200) {
    reminderError.value = 'Смещение должно быть от 0 до 43 200 минут.'
    return
  }

  reminderBusy.value = true
  try {
    const adapter = createCalendarSourceAdapter()
    const payload = editReminderMode.value === 'absolute'
      ? {
          expectedVersion: target.version,
          tzid: draft.timezone,
          remindAt: buildRemindAtIso(editReminderDate.value, editReminderTime.value, draft.timezone),
        }
      : {
          expectedVersion: target.version,
          tzid: draft.timezone,
          offsetMinutes: Math.max(0, Math.round(editReminderOffsetMinutes.value || 0)),
        }
    const key = reminderSaveGuard.keyFor({ op: 'update', id: target.id, payload })
    const updated = await adapter.updatePersonalReminder(target.id, payload, key)
    reminderSaveGuard.settled()
    reminders.value = reminders.value.map((r) => (r.id === updated.id ? updated : r))
    editingReminder.value = null
    reminderNotice.value = 'Напоминание перенесено.'
    emit('reminderChanged')
  } catch (err) {
    const apiErr = err as CalendarApiError
    if (isCalendarDenied(apiErr)) {
      failClosedReminders(apiErr.message || 'Нет доступа к личным напоминаниям.')
      return
    }
    if (typeof apiErr.status === 'number' && apiErr.status >= 400 && apiErr.status < 500) {
      reminderSaveGuard.settled()
    }
    reminderError.value = formatCalendarProblemMessage(apiErr, 'Не удалось перенести напоминание.')
    if (apiErr.status === 409) {
      await loadReminders()
    } else if (isRetryableError(apiErr)) {
      lastFailedReminderAction.value = 'update'
      lastFailedReminderTarget.value = target
    }
  } finally {
    reminderBusy.value = false
  }
}

async function handleCancelReminder(rem: PersonalReminder) {
  if (reminderBusy.value || remindersDenied.value) return
  reminderError.value = null
  reminderNotice.value = null
  lastFailedReminderAction.value = null
  lastFailedReminderTarget.value = null
  reminderBusy.value = true
  try {
    const adapter = createCalendarSourceAdapter()
    const key = reminderCancelGuard.keyFor({ id: rem.id, version: rem.version })
    await adapter.cancelPersonalReminder(rem.id, rem.version, key)
    reminderCancelGuard.settled()
    reminders.value = reminders.value.filter((item) => item.id !== rem.id)
    if (editingReminder.value?.id === rem.id) editingReminder.value = null
    reminderNotice.value = 'Напоминание отменено.'
    emit('reminderChanged')
  } catch (err) {
    const apiErr = err as CalendarApiError
    if (isCalendarDenied(apiErr)) {
      failClosedReminders(apiErr.message || 'Нет доступа к личным напоминаниям.')
      return
    }
    if (typeof apiErr.status === 'number' && apiErr.status >= 400 && apiErr.status < 500) {
      reminderCancelGuard.settled()
    }
    reminderError.value = formatCalendarProblemMessage(apiErr, 'Не удалось отменить напоминание.')
    if (isRetryableError(apiErr)) {
      lastFailedReminderAction.value = 'cancel'
      lastFailedReminderTarget.value = rem
    }
  } finally {
    reminderBusy.value = false
  }
}

function retryLastReminderAction() {
  const action = lastFailedReminderAction.value
  if (action === 'load') return void loadReminders()
  if (action === 'create') return void submitReminder()
  if (action === 'update') return void saveEditReminder()
  if (action === 'cancel' && lastFailedReminderTarget.value) return void handleCancelReminder(lastFailedReminderTarget.value)
}

const initialScopeKey = JSON.stringify(session.queryScope)
watch(
  () => JSON.stringify(session.queryScope),
  () => {
    availableCalendars.value = []
    resources.value = []
    failClosedEvent('Рабочая область изменилась. Закройте и откройте встречу заново.')
  },
  { flush: 'sync' },
)

watch(
  [() => props.show, () => props.eventId],
  ([isOpen]) => {
    abortBackground()
    if (!isOpen) return
    // A parent may still hold the list from the workspace in which this editor mounted.
    availableCalendars.value = initialScopeKey === JSON.stringify(session.queryScope)
      ? props.calendars.filter((cal) => !cal.company_id || cal.company_id === session.activeCompanyId)
      : []
    resources.value = []
    resetDraftFromProps()
    void ensureCalendarsAndResources().then(() => {
      if (props.show && activeTab.value === 'event' && !accessDenied.value) {
        void loadFreeBusyPreview()
      }
    })
    if (isEdit.value) {
      void loadExistingEvent()
    }
    void loadReminders()
  },
  { immediate: true },
)

watch(reminderHasSource, (has) => {
  if (!has && reminderMode.value === 'relative') {
    reminderMode.value = 'absolute'
  }
})

watch(
  () => [
    draft.calendar_id,
    draft.resource_id,
    draft.startDate,
    draft.startTime,
    draft.durationMinutes,
    draft.timezone,
    draft.allDay,
    draft.all_day_days,
    expanded.value,
    activeTab.value,
  ],
  () => {
    if (props.show && activeTab.value === 'event' && !accessDenied.value) {
      scheduleFreeBusy()
    }
  },
)

onScopeDispose(() => {
  abortBackground()
})
</script>

<template>
  <FxSheet
    :show="show"
    :title="sheetTitle"
    :width="sheetWidth"
    :busy="busy"
    @close="emit('close')"
    @after-leave="emit('afterLeave')"
  >
    <div class="fx-ev-editor" :data-editor-mode="expanded ? 'full' : 'quick'" :data-editor-tab="activeTab">
      <!-- Top Mode / Tab Switch -->
      <div class="fx-ev-tabs" role="tablist" aria-label="Разделы редактора">
        <button
          type="button"
          role="tab"
          class="fx-ev-tab"
          :class="{ '--active': activeTab === 'event' }"
          :aria-selected="activeTab === 'event'"
          data-tab="event"
          @click="activeTab = 'event'"
        >
          <FxIcon name="calendar" :size="15" />
          Встреча
        </button>
        <button
          type="button"
          role="tab"
          class="fx-ev-tab"
          :class="{ '--active': activeTab === 'reminder' }"
          :aria-selected="activeTab === 'reminder'"
          :disabled="detailMissing && !accessDenied"
          data-tab="reminder"
          @click="activeTab = 'reminder'; loadReminders()"
        >
          <FxIcon name="bell" :size="15" />
          Напоминания
          <FxTag v-if="reminders.length" size="tiny" round>{{ reminders.length }}</FxTag>
        </button>
        <FxTag v-if="draft.version !== null && activeTab === 'event'" size="tiny" class="fx-ev-version">
          v{{ draft.version }}
        </FxTag>
      </div>

      <!-- Separate Chatom discussion status -->
      <FxAlert
        v-if="discussionMeta && activeTab === 'event'"
        :type="discussionMeta.tone === 'error' ? 'error' : discussionMeta.tone === 'warning' ? 'warning' : discussionMeta.tone === 'success' ? 'success' : 'info'"
        data-discussion-status
        :data-discussion-state="discussionStatus"
      >
        <div class="fx-ev-inline-row">
          <span>{{ discussionMeta.label }}</span>
          <FxTag v-if="discussionChannelId" size="tiny">Канал: {{ discussionChannelId.slice(0, 8) }}…</FxTag>
        </div>
      </FxAlert>

      <!-- Conflict 409 banner preserving user draft -->
      <FxAlert
        v-if="conflictBanner"
        type="error"
        data-conflict-banner
        :data-conflict-kind="conflictBanner.kind"
      >
        <div class="fx-ev-conflict">
          <strong>
            {{
              conflictBanner.kind === 'resource'
                ? 'Конфликт бронирования ресурса (409)'
                : conflictBanner.kind === 'rsvp'
                  ? 'Приглашение изменилось (409)'
                  : 'Конфликт версии (409)'
            }}
          </strong>
          <p>{{ conflictBanner.message }}</p>
          <p class="fx-ev-conflict__kept">Ваш черновик сохранён без потери данных.</p>
          <div v-if="conflictBanner.latestEvent" class="fx-ev-conflict__latest">
            <span>
              Актуальная версия на сервере:
              <strong>v{{ conflictBanner.latestEvent.version ?? '?' }}</strong>
              — «{{ conflictBanner.latestEvent.title }}»
              <template v-if="conflictBanner.latestEvent.starts_at">
                ({{ formatIsoShort(conflictBanner.latestEvent.starts_at, conflictBanner.latestEvent.timezone || draft.timezone) }})
              </template>
            </span>
            <FxButton size="tiny" secondary @click="applyLatestConflictVersion">
              Применить актуальную версию
            </FxButton>
          </div>
        </div>
      </FxAlert>

      <FxAlert v-if="accessDenied && activeTab === 'event'" type="error" data-access-denied>
        <div class="fx-ev-inline-row">
          <span>{{ accessDeniedMsg || 'Нет доступа к встрече (403).' }}</span>
          <FxButton size="tiny" secondary data-close-denied @click="emit('close')">
            Закрыть
          </FxButton>
        </div>
      </FxAlert>

      <FxAlert v-else-if="errorMsg && activeTab === 'event'" type="error" data-editor-error>
        <div class="fx-ev-inline-row">
          <span>{{ errorMsg }}</span>
          <FxButton
            v-if="lastFailedAction"
            size="tiny"
            secondary
            :loading="saving || deleting || rsvpBusy || loadingEvent"
            data-retry-event
            @click="retryLastEventAction"
          >
            Повторить
          </FxButton>
        </div>
      </FxAlert>
      <FxAlert v-if="successMsg && activeTab === 'event' && !accessDenied" type="success" data-editor-success>
        {{ successMsg }}
      </FxAlert>

      <div v-if="accessDenied && activeTab === 'event'" class="fx-ev-denied-placeholder" />

      <div v-else-if="loadingEvent" class="fx-ev-loading">
        <FxSpin size="small" />
        <span>Загрузка события…</span>
      </div>

      <div v-else-if="detailMissing && !accessDenied" />

      <!-- EVENT TAB (Quick <=560px -> Full 780px sharing one reactive draft) -->
      <form
        v-else-if="activeTab === 'event'"
        class="fx-ev-form"
        @submit.prevent="submitEvent"
      >
        <FxAlert v-if="!isEdit && !loadingResources && !availableCalendars.length" type="warning">
          Нет доступных календарей. Проверьте доступ и откройте редактор заново.
        </FxAlert>
        <label class="fx-ev-field">
          <span class="fx-ev-label">Название</span>
          <FxTextField
            v-model:value="draft.title"
            placeholder="Например: Планирование спринта"
            data-field="title"
          />
        </label>

        <div class="fx-ev-row-2">
          <label class="fx-ev-field">
            <span class="fx-ev-label">Календарь</span>
            <FxSelect
              v-model:value="draft.calendar_id"
              :options="calendarOptions"
              placeholder="Выберите календарь"
              data-field="calendar_id"
            />
          </label>
          <div class="fx-ev-field fx-ev-switch-field">
            <span class="fx-ev-label">Формат времени</span>
            <FxCheckbox
              :checked="draft.allDay"
              data-field="all_day"
              @update:checked="(val: boolean) => { draft.allDay = val }"
            >
              Весь день
            </FxCheckbox>
          </div>
        </div>

        <div class="fx-ev-row-3">
          <label class="fx-ev-field">
            <span class="fx-ev-label">Дата начала</span>
            <input
              v-model="draft.startDate"
              type="date"
              class="fx-ev-native-input"
              data-field="start_date"
              required
            >
          </label>

          <label v-if="!draft.allDay" class="fx-ev-field">
            <span class="fx-ev-label">Время начала</span>
            <input
              v-model="draft.startTime"
              type="time"
              class="fx-ev-native-input"
              data-field="start_time"
              required
            >
          </label>

          <label v-if="draft.allDay" class="fx-ev-field">
            <span class="fx-ev-label">Дней (all_day_days)</span>
            <FxInputNumber
              v-model:value="draft.all_day_days"
              :min="1"
              :max="366"
              data-field="all_day_days"
            />
          </label>
          <label v-else class="fx-ev-field">
            <span class="fx-ev-label">Длительность (мин)</span>
            <FxInputNumber
              v-model:value="draft.durationMinutes"
              :min="5"
              :max="10080"
              :step="15"
              data-field="duration_minutes"
            />
          </label>
        </div>

        <p v-if="draft.allDay" class="fx-ev-hint">
          Интервал считается между локальными полуночами ({{ draft.timezone }}), а не кратно 86 400 сек.
        </p>
        <p v-else-if="endDateTimePreview" class="fx-ev-hint" data-end-preview :data-crosses-midnight="endDateTimePreview.crossesMidnight ? 'true' : undefined">
          Окончание:
          <strong class="fx-tabular">{{ endDateTimePreview.date }} {{ endDateTimePreview.time }}</strong>
          ({{ draft.timezone }})
          <FxTag v-if="endDateTimePreview.crossesMidnight" size="tiny" type="info" data-midnight-tag>
            Переход через полночь
          </FxTag>
        </p>

        <!-- DST repeated hour selector / gap normalization warning -->
        <div
          v-if="!draft.allDay && dstInspection?.kind === 'ambiguous'"
          class="fx-ev-dst-box"
          data-dst-ambiguous
        >
          <FxAlert type="warning">
            <div class="fx-ev-dst-content">
              <strong>Повторяющийся DST-час</strong>
              <span>Локальное время {{ dtstartLocal }} в зоне {{ draft.timezone }} встречается дважды. Выберите смещение:</span>
              <FxSelect
                v-model:value="draft.utc_offset_minutes"
                :options="dstOffsetOptions"
                data-dst-offset-select
              />
            </div>
          </FxAlert>
        </div>

        <FxAlert
          v-else-if="!draft.allDay && dstInspection?.kind === 'gap'"
          type="warning"
          data-dst-gap-warning
        >
          <strong>DST-разрыв: время не существует в зоне {{ draft.timezone }}.</strong>
          <span>
            Указанное время будет нормализовано до
            <strong class="fx-tabular">{{ dstInspection.normalizedLocal }}</strong>
            (UTC{{ formatOffsetMinutes(dstInspection.offsetMinutes) }}).
          </span>
        </FxAlert>

        <!-- Subject ref badge when launched from task / chat / deal -->
        <div v-if="draft.subject_ref" class="fx-ev-subject" data-subject-ref>
          <FxIcon name="attachment" :size="14" />
          <FxText depth="3">Привязка:</FxText>
          <FxTag size="tiny">{{ draft.subject_ref }}</FxTag>
          <FxButton
            v-if="isSourceRefOpenableInPanel(parsedDraftSubjectRef)"
            size="tiny"
            secondary
            data-open-subject-source
            @click="openDraftSubjectSource"
          >
            {{ parsedDraftSubjectRef.kind === 'task' ? 'Открыть задачу' : 'Открыть проект' }}
          </FxButton>
          <FxText
            v-else-if="parsedDraftSubjectRef?.kind === 'deal'"
            depth="3"
            class="fx-ev-subject__note"
            data-source-unavailable="deal"
          >
            Карточка сделки пока не подключена в боковой панели.
          </FxText>
        </div>

        <!-- Room selector visible even in quick mode -->
        <label class="fx-ev-field">
          <span class="fx-ev-label">Переговорная / ресурс</span>
          <FxSelect
            :value="draft.resource_id ?? ''"
            :options="resourceOptions"
            :loading="loadingResources"
            placeholder="Без переговорной"
            data-field="resource_id"
            @update:value="(val: string) => { draft.resource_id = val || null }"
          />
        </label>

        <!-- FULL FORM FIELDS -->
        <template v-if="expanded">
          <FxDivider />

          <div class="fx-ev-row-2">
            <label class="fx-ev-field">
              <span class="fx-ev-label">Часовой пояс (IANA)</span>
              <FxSelect
                v-model:value="draft.timezone"
                :options="timezoneOptions"
                filterable
                data-field="timezone"
              />
            </label>
            <label class="fx-ev-field">
              <span class="fx-ev-label">Повторение (RRULE)</span>
              <FxTextField
                v-model:value="draft.rrule"
                placeholder="FREQ=WEEKLY;BYDAY=MO,WE"
                data-field="rrule"
              />
            </label>
          </div>

          <div v-if="isRecurring" class="fx-ev-field" data-scope-section>
            <span class="fx-ev-label">Область изменения серии</span>
            <div class="fx-ev-scope-group" role="radiogroup" aria-label="Область изменения серии">
              <button
                v-for="opt in SCOPE_OPTIONS"
                :key="opt.value"
                type="button"
                role="radio"
                class="fx-ev-scope-btn"
                :class="{ '--active': draft.scope === opt.value }"
                :aria-checked="draft.scope === opt.value"
                :data-scope="opt.value"
                @click="draft.scope = opt.value"
              >
                {{ opt.label }}
              </button>
            </div>
            <FxText v-if="draft.recurrence_id" depth="3" class="fx-ev-hint">
              Ключ вхождения: <span class="fx-tabular">{{ draft.recurrence_id }}</span>
            </FxText>
            <FxText v-if="draft.scope === 'this_only'" depth="3" class="fx-ev-hint" data-scope-this-only-hint>
              Изменится только это вхождение; время остальных повторений серии сохранится.
            </FxText>
          </div>

          <label class="fx-ev-field">
            <span class="fx-ev-label">Описание</span>
            <FxTextField
              v-model:value="draft.description"
              type="textarea"
              :autosize="{ minRows: 2, maxRows: 5 }"
              placeholder="Повестка и детали встречи"
              data-field="description"
            />
          </label>

          <div class="fx-ev-row-2">
            <label class="fx-ev-field">
              <span class="fx-ev-label">Видимость</span>
              <FxSelect v-model:value="draft.visibility" :options="VISIBILITY_OPTIONS" data-field="visibility" />
            </label>
            <label class="fx-ev-field">
              <span class="fx-ev-label">Занятость</span>
              <FxSelect v-model:value="draft.transparency" :options="TRANSPARENCY_OPTIONS" data-field="transparency" />
            </label>
          </div>

          <!-- Participants -->
          <div class="fx-ev-field">
            <span class="fx-ev-label">Участники (UUID пользователей)</span>
            <FxText v-if="singleOccurrence" depth="3">Состав участников можно изменить для всей серии.</FxText>
            <div v-else class="fx-ev-attendee-add">
              <FxTextField
                v-model:value="attendeeInput"
                placeholder="Вставьте UUID и нажмите Добавить"
                data-field="attendee_input"
                @keydown.enter.prevent="addAttendee"
              />
              <FxButton size="small" secondary @click="addAttendee">Добавить</FxButton>
            </div>
            <FxText v-if="attendeeError" depth="3" class="fx-ev-field-error" data-attendee-error>
              {{ attendeeError }}
            </FxText>
            <div v-if="draft.attendees.length" class="fx-ev-chips">
              <FxTag
                v-for="id in draft.attendees"
                :key="id"
                :closable="!singleOccurrence"
                size="small"
                @close="removeAttendee(id)"
              >
                {{ id }}
              </FxTag>
            </div>
          </div>

          <!-- Free-busy preview BEFORE save -->
          <section class="fx-ev-freebusy" aria-label="Занятость до сохранения" data-freebusy-section>
            <div class="fx-ev-freebusy__head">
              <strong>Занятость на выбранную дату</strong>
              <FxButton size="tiny" quaternary :loading="loadingFreeBusy" @click="loadFreeBusyPreview">
                Обновить
              </FxButton>
            </div>
            <p v-if="freeBusyState === 'loading'" class="fx-ev-hint">Проверка свободных слотов…</p>
            <p v-else-if="freeBusyState === 'forbidden'" class="fx-ev-hint" data-freebusy-forbidden>
              Нет доступа к информации о занятости (403).
            </p>
            <p v-else-if="freeBusyState === 'unknown'" class="fx-ev-hint" data-freebusy-unknown>
              Занятость недоступна (unknown). Сохранение проверит пересечение на сервере.
            </p>
            <template v-else-if="freeBusyState === 'ready'">
              <p v-if="freeBusyHasOverlap" class="fx-ev-hint fx-ev-busy" data-freebusy-busy>
                Занято: обнаружено пересечение с выбранным временем.
              </p>
              <p v-else class="fx-ev-hint fx-ev-ok" data-freebusy-free>
                Свободно: выбранное время не пересекается с занятыми слотами.
              </p>
              <ul v-if="freeBusySummary.length" class="fx-ev-fb-list">
                <li v-for="(slot, idx) in freeBusySummary" :key="idx" class="fx-ev-fb-item">
                  <FxTag size="tiny" :type="slot.target === 'resource' ? 'warning' : 'info'">
                    {{ slot.label }}
                  </FxTag>
                  <span class="fx-tabular">
                    {{ formatIsoShort(slot.start, draft.timezone) }}
                    <template v-if="slot.end"> — {{ formatIsoShort(slot.end, draft.timezone) }}</template>
                  </span>
                  <FxText depth="3">{{ slot.transparency === 'transparent' ? 'свободно' : slot.status }}</FxText>
                </li>
              </ul>
            </template>
            <p v-if="draft.attendees.length" class="fx-ev-hint" data-freebusy-attendees-note>
              Занятость приглашённых участников ({{ draft.attendees.length }}) здесь не проверяется.
            </p>
          </section>

          <!-- RSVP controls in edit mode -->
          <section v-if="isEdit" class="fx-ev-rsvp" aria-label="Ответ на приглашение" data-rsvp-section>
            <div class="fx-ev-rsvp__head">
              <strong>Ваш ответ (RSVP)</strong>
              <FxTag v-if="myPartstat" size="tiny" type="info">{{ myPartstat }}</FxTag>
            </div>
            <div class="fx-ev-rsvp__actions">
              <FxButton
                size="small"
                :type="myPartstat === 'accepted' ? 'primary' : 'default'"
                :secondary="myPartstat !== 'accepted'"
                :loading="rsvpBusy"
                :disabled="busy || accessDenied"
                data-rsvp="accepted"
                @click="handleRsvp('accepted')"
              >
                Принять
              </FxButton>
              <FxButton
                size="small"
                :type="myPartstat === 'tentative' ? 'warning' : 'default'"
                :secondary="myPartstat !== 'tentative'"
                :loading="rsvpBusy"
                :disabled="busy || accessDenied"
                data-rsvp="tentative"
                @click="handleRsvp('tentative')"
              >
                Возможно
              </FxButton>
              <FxButton
                size="small"
                :type="myPartstat === 'declined' ? 'error' : 'default'"
                :secondary="myPartstat !== 'declined'"
                :loading="rsvpBusy"
                :disabled="busy || accessDenied"
                data-rsvp="declined"
                @click="handleRsvp('declined')"
              >
                Отклонить
              </FxButton>
            </div>
          </section>
        </template>

        <!-- Footer Actions -->
        <div class="fx-ev-footer">
          <div class="fx-ev-footer__left">
            <FxButton
              v-if="!expanded"
              size="small"
              secondary
              data-expand-full
              @click="expandToFull"
            >
              Подробнее
            </FxButton>
            <FxButton
              v-if="isEdit"
              size="small"
              secondary
              type="error"
              :loading="deleting"
              :disabled="busy || accessDenied"
              data-delete-event
              @click="handleDeleteEvent"
            >
              Отменить встречу
            </FxButton>
          </div>
          <div class="fx-ev-footer__right">
            <FxButton size="small" secondary :disabled="busy" @click="emit('close')">
              Закрыть
            </FxButton>
            <FxButton
              size="small"
              type="primary"
              attr-type="submit"
              :loading="saving"
              :disabled="busy || accessDenied || !calendarAvailable"
              data-submit-event
            >
              {{ isEdit ? 'Сохранить' : 'Создать встречу' }}
            </FxButton>
          </div>
        </div>
      </form>

      <!-- PERSONAL REMINDERS TAB -->
      <section v-else class="fx-ev-reminders" aria-label="Личные напоминания" data-reminders-section>
        <FxAlert v-if="remindersDenied" type="error" data-reminders-denied>
          {{ reminderError || 'Нет доступа к личным напоминаниям.' }}
        </FxAlert>
        <FxAlert v-else-if="reminderError" type="error" data-reminder-error>
          <div class="fx-ev-inline-row">
            <span>{{ reminderError }}</span>
            <FxButton
              v-if="lastFailedReminderAction"
              size="tiny"
              secondary
              :loading="reminderBusy || loadingReminders"
              data-retry-reminder
              @click="retryLastReminderAction"
            >
              Повторить
            </FxButton>
          </div>
        </FxAlert>
        <FxAlert v-if="reminderNotice && !remindersDenied" type="success" data-reminder-notice>{{ reminderNotice }}</FxAlert>

        <form v-if="!remindersDenied" class="fx-ev-rem-form" @submit.prevent="submitReminder">
          <h3 class="fx-ev-rem-title">Новое личное напоминание</h3>

          <div class="fx-ev-row-2">
            <label class="fx-ev-field">
              <span class="fx-ev-label">Источник (необязательно)</span>
              <FxSelect
                v-model:value="reminderSourceType"
                :options="REMINDER_SOURCE_OPTIONS"
                data-rem-source-type
              />
            </label>
            <label v-if="reminderSourceType" class="fx-ev-field">
              <span class="fx-ev-label">ID источника</span>
              <FxTextField
                v-model:value="reminderSourceId"
                placeholder="UUID задачи / события / сделки"
                data-rem-source-id
              />
            </label>
          </div>

          <label v-if="reminderSourceType === 'event'" class="fx-ev-field">
            <span class="fx-ev-label">Ключ вхождения (для серии, необязательно)</span>
            <FxTextField
              v-model:value="reminderOccurrenceKey"
              placeholder="2026-12-17T11:00:00+04:00"
              data-rem-occurrence-key
            />
          </label>

          <div class="fx-ev-inline-row">
            <FxSwitch
              :value="reminderMode === 'relative'"
              :disabled="!reminderHasSource"
              data-rem-mode-switch
              @update:value="(val: boolean) => { reminderMode = val && reminderHasSource ? 'relative' : 'absolute' }"
            />
            <span class="fx-ev-label">
              {{ reminderMode === 'relative' ? 'Относительно срока цели' : 'Абсолютное время' }}
            </span>
            <FxText v-if="!reminderHasSource" depth="3" class="fx-ev-hint">
              (для относительного правила укажите источник)
            </FxText>
          </div>

          <div v-if="reminderMode === 'absolute'" class="fx-ev-row-2">
            <label class="fx-ev-field">
              <span class="fx-ev-label">Дата</span>
              <input v-model="reminderDate" type="date" class="fx-ev-native-input" data-rem-date required>
            </label>
            <label class="fx-ev-field">
              <span class="fx-ev-label">Время ({{ draft.timezone }})</span>
              <input v-model="reminderTime" type="time" class="fx-ev-native-input" data-rem-time required>
            </label>
          </div>

          <label v-else class="fx-ev-field">
            <span class="fx-ev-label">Напомнить за (минут)</span>
            <FxInputNumber
              v-model:value="reminderOffsetMinutes"
              :min="0"
              :max="43200"
              data-rem-offset
            />
          </label>

          <div class="fx-ev-footer__right">
            <FxButton size="small" type="primary" attr-type="submit" :loading="reminderBusy" :disabled="reminderBusy || remindersDenied" data-submit-reminder>
              Добавить напоминание
            </FxButton>
          </div>
        </form>

        <FxDivider v-if="!remindersDenied" />

        <div v-if="!remindersDenied" class="fx-ev-rem-list-wrap">
          <div class="fx-ev-freebusy__head">
            <strong>Активные напоминания</strong>
            <FxButton size="tiny" quaternary :loading="loadingReminders" @click="loadReminders">
              Обновить
            </FxButton>
          </div>

          <div v-if="loadingReminders" class="fx-ev-loading">
            <FxSpin size="small" />
            <span>Загрузка напоминаний…</span>
          </div>
          <p v-else-if="!reminders.length" class="fx-ev-hint">Личных напоминаний в этом диапазоне нет.</p>
          <ul v-else class="fx-ev-rem-list">
            <li
              v-for="rem in reminders"
              :key="rem.id"
              class="fx-ev-rem-item"
              :data-reminder-id="rem.id"
              :data-reminder-source-lost="rem.source && !reminderHasAccessibleSource(rem) ? 'true' : undefined"
            >
              <div class="fx-ev-rem-item__top">
                <span class="fx-tabular fx-ev-rem-time">{{ formatIsoShort(rem.fireAt, rem.tzid || draft.timezone) }}</span>
                <FxTag size="tiny">{{ REMINDER_STATE_LABELS[rem.state] ?? rem.state }}</FxTag>
                <FxTag size="tiny" round>v{{ rem.version }}</FxTag>
                <FxTag v-if="typeof rem.offsetMinutes === 'number'" size="tiny" type="info">
                  за {{ rem.offsetMinutes }} мин
                </FxTag>
              </div>

              <div v-if="rem.source" class="fx-ev-rem-source">
                <template v-if="reminderHasAccessibleSource(rem)">
                  <span>Источник: {{ rem.source.type }} · {{ rem.sourceTitle }}</span>
                </template>
                <FxTag v-else size="tiny" type="warning" data-source-revoked>
                  Источник недоступен (доступ отозван)
                </FxTag>
              </div>
              <div v-else class="fx-ev-hint">Без привязки к событию или задаче</div>

              <div v-if="editingReminder?.id === rem.id" class="fx-ev-rem-edit">
                <div class="fx-ev-row-2">
                  <label v-if="editReminderMode === 'absolute'" class="fx-ev-field">
                    <span class="fx-ev-label">Новая дата</span>
                    <input v-model="editReminderDate" type="date" class="fx-ev-native-input">
                  </label>
                  <label v-if="editReminderMode === 'absolute'" class="fx-ev-field">
                    <span class="fx-ev-label">Новое время</span>
                    <input v-model="editReminderTime" type="time" class="fx-ev-native-input">
                  </label>
                  <label v-else class="fx-ev-field">
                    <span class="fx-ev-label">Смещение (мин)</span>
                    <FxInputNumber v-model:value="editReminderOffsetMinutes" :min="0" :max="43200" />
                  </label>
                </div>
                <div class="fx-ev-inline-row">
                  <FxButton size="tiny" type="primary" :loading="reminderBusy" @click="saveEditReminder">
                    Сохранить перенос
                  </FxButton>
                  <FxButton size="tiny" secondary @click="editingReminder = null">Отмена</FxButton>
                </div>
              </div>

              <div v-else class="fx-ev-inline-row">
                <FxButton
                  size="tiny"
                  secondary
                  :disabled="reminderBusy"
                  :data-reschedule-reminder="rem.id"
                  @click="startEditReminder(rem)"
                >
                  Перенести
                </FxButton>
                <FxButton
                  size="tiny"
                  secondary
                  type="error"
                  :disabled="reminderBusy"
                  :data-cancel-reminder="rem.id"
                  @click="handleCancelReminder(rem)"
                >
                  Отменить напоминание
                </FxButton>
              </div>
            </li>
          </ul>
        </div>
      </section>
    </div>
  </FxSheet>
</template>

<style scoped lang="scss">
.fx-ev-editor {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.fx-ev-tabs {
  display: flex;
  align-items: center;
  gap: 6px;
  border-bottom: 1px solid var(--color-border);
  padding-bottom: 8px;
}

.fx-ev-tab {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  border: 1px solid transparent;
  background: transparent;
  color: var(--color-text-muted);
  font-size: 13px;
  font-weight: 500;
  padding: 5px 10px;
  border-radius: 8px;
  cursor: pointer;

  &:hover {
    background: var(--color-bg-subtle);
    color: var(--color-text);
  }

  &.--active {
    background: color-mix(in srgb, var(--color-action-primary) 12%, transparent);
    border-color: color-mix(in srgb, var(--color-action-primary) 35%, transparent);
    color: var(--color-action-primary);
  }

  &:focus-visible {
    outline: 2px solid var(--color-focus-ring);
  }
}

.fx-ev-version {
  margin-left: auto;
}

.fx-ev-form,
.fx-ev-reminders,
.fx-ev-rem-form {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.fx-ev-field {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
}

.fx-ev-switch-field {
  justify-content: flex-end;
  padding-bottom: 6px;
}

.fx-ev-label {
  font-size: 12px;
  font-weight: 600;
  color: var(--color-text-muted);
}

.fx-ev-row-2 {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px;
}

.fx-ev-row-3 {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 10px;
}

.fx-ev-native-input {
  height: 34px;
  padding: 0 10px;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md, 6px);
  background: var(--color-bg-elevated);
  color: var(--color-text);
  font-size: 13px;
  font-family: inherit;
  min-width: 0;

  &:focus-visible {
    outline: 2px solid var(--color-focus-ring);
    border-color: var(--color-action-primary);
  }
}

.fx-ev-hint {
  margin: 0;
  font-size: 12px;
  color: var(--color-text-muted);
}

.fx-ev-ok {
  color: var(--color-status-success);
}

.fx-ev-busy {
  color: var(--color-status-warning);
  font-weight: 600;
}

.fx-ev-field-error {
  color: var(--color-status-error);
  font-size: 12px;
}

.fx-ev-denied-placeholder {
  min-height: 24px;
}

.fx-ev-subject {
  display: inline-flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  font-size: 12px;
}

.fx-ev-subject__note {
  font-size: 11px;
}

.fx-ev-dst-content,
.fx-ev-conflict,
.fx-ev-conflict__latest {
  display: flex;
  flex-direction: column;
  gap: 6px;
  font-size: 13px;

  p {
    margin: 0;
  }
}

.fx-ev-conflict__kept {
  font-size: 12px;
  font-weight: 600;
}

.fx-ev-scope-group {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.fx-ev-scope-btn {
  border: 1px solid var(--color-border);
  background: var(--color-bg-elevated);
  color: var(--color-text);
  font-size: 12px;
  padding: 5px 10px;
  border-radius: 6px;
  cursor: pointer;

  &.--active {
    background: color-mix(in srgb, var(--color-action-primary) 14%, var(--color-bg-elevated));
    border-color: var(--color-action-primary);
    color: var(--color-action-primary);
    font-weight: 600;
  }

  &:focus-visible {
    outline: 2px solid var(--color-focus-ring);
  }
}

.fx-ev-attendee-add {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  gap: 8px;
}

.fx-ev-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 4px;
}

.fx-ev-freebusy,
.fx-ev-rsvp {
  border: 1px solid var(--color-border);
  border-radius: 8px;
  padding: 10px;
  background: var(--color-bg-subtle);
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.fx-ev-freebusy__head,
.fx-ev-rsvp__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  font-size: 13px;
}

.fx-ev-fb-list,
.fx-ev-rem-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.fx-ev-fb-item {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  font-size: 12px;
}

.fx-ev-rsvp__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.fx-ev-footer {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  flex-wrap: wrap;
  padding-top: 8px;
  border-top: 1px solid var(--color-border);
}

.fx-ev-footer__left,
.fx-ev-footer__right,
.fx-ev-inline-row {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.fx-ev-rem-title {
  margin: 0;
  font-size: 14px;
}

.fx-ev-rem-item {
  border: 1px solid var(--color-border);
  border-radius: 8px;
  padding: 10px;
  display: flex;
  flex-direction: column;
  gap: 6px;
  background: var(--color-bg-elevated);
}

.fx-ev-rem-item__top {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.fx-ev-rem-time {
  font-size: 13px;
  font-weight: 600;
}

.fx-ev-rem-source {
  font-size: 12px;
  color: var(--color-text-muted);
}

.fx-ev-rem-edit {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding-top: 4px;
}

.fx-ev-loading {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 16px 0;
  color: var(--color-text-muted);
  font-size: 13px;
}

@media (max-width: 600px) {
  .fx-ev-row-2,
  .fx-ev-row-3 {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
