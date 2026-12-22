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
  isValidIanaTimezone,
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
const conflictBanner = ref<{
  message: string
  latestEvent: CalendarEventDetail | null
  kind: 'event' | 'resource' | 'rsvp' | 'reminder'
} | null>(null)

const availableCalendars = ref<CalendarResource[]>([])
const resources = ref<CalendarBookingResource[]>([])
const freeBusyState = ref<'idle' | 'loading' | 'ready' | 'unknown'>('idle')
const freeBusyData = ref<FreeBusyMap>({})
const loadedEvent = ref<CalendarEventDetail | null>(null)
const discussionStatus = ref<string | null>(null)
const discussionChannelId = ref<string | null>(null)
const myPartstat = ref<EventPartStat | null>(null)
const attendeeInput = ref('')

// Personal reminder form state
const reminders = ref<PersonalReminder[]>([])
const reminderError = ref<string | null>(null)
const reminderNotice = ref<string | null>(null)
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

const effectiveCalendars = computed(() =>
  availableCalendars.value.length ? availableCalendars.value : props.calendars,
)

const calendarOptions = computed(() =>
  effectiveCalendars.value.map((c) => ({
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
  Boolean(draft.rrule.trim() || draft.recurrence_id || loadedEvent.value?.recurrence_id || loadedEvent.value?.rrule),
)

const discussionMeta = computed(() => {
  if (!discussionStatus.value) return null
  return DISCUSSION_STATUS_META[discussionStatus.value] ?? {
    label: `Статус обсуждения: ${discussionStatus.value}`,
    tone: 'info' as const,
  }
})

const freeBusySummary = computed(() => {
  const out: Array<{ label: string; start: string; end: string; status: string; target: 'calendar' | 'resource' }> = []
  const calSlots = draft.calendar_id ? freeBusyData.value[draft.calendar_id] ?? [] : []
  for (const item of calSlots) {
    const parsed = parsePgRangeSlot(item.slot)
    out.push({
      label: 'Календарь',
      start: parsed?.start ?? item.slot,
      end: parsed?.end ?? '',
      status: item.status,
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
        target: 'resource',
      })
    }
  }
  return out
})

const reminderHasSource = computed(() => Boolean(reminderSourceType.value && reminderSourceId.value.trim()))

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
  const tz = ev.timezone && isValidIanaTimezone(ev.timezone) ? ev.timezone : (draft.timezone || resolveDefaultTimezone())
  draft.calendar_id = ev.calendar_id
  draft.title = ev.title ?? ''
  draft.description = ev.description ?? ''
  draft.timezone = tz
  if (ev.dtstart_local) {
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
  draft.utc_offset_minutes = ev.utc_offset_minutes ?? null
  draft.rrule = ev.rrule ?? ''
  draft.visibility = ev.visibility ?? 'default'
  draft.transparency = ev.transparency ?? 'opaque'
  draft.attendees = [...(ev.attendees ?? [])]
  draft.resource_id = ev.resource_id ?? null
  draft.subject_ref = ev.subject_ref ?? draft.subject_ref ?? null
  draft.recurrence_id = props.recurrenceId ?? ev.recurrence_id ?? ev.instance_key ?? null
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
  errorMsg.value = null
  successMsg.value = null
  conflictBanner.value = null
  reminderError.value = null
  reminderNotice.value = null
  loadedEvent.value = null
  discussionStatus.value = null
  discussionChannelId.value = null
  myPartstat.value = null
  editingReminder.value = null

  const tz = props.initialDraft?.timezone || props.tzid || resolveDefaultTimezone()
  draft.calendar_id = props.initialDraft?.calendar_id || effectiveCalendars.value[0]?.id || ''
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
  draft.recurrence_id = props.recurrenceId ?? props.initialDraft?.recurrence_id ?? null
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
  fbCtrl?.abort()
  fbCtrl = null
  remCtrl?.abort()
  remCtrl = null
  resCtrl?.abort()
  resCtrl = null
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
      props.calendars.length ? Promise.resolve(props.calendars) : adapter.listCalendars(ctrl.signal).catch(() => []),
      adapter.listResources(ctrl.signal).catch(() => []),
    ])
    if (ctrl.signal.aborted) return
    availableCalendars.value = cals
    if (!draft.calendar_id && cals.length) {
      draft.calendar_id = (cals.find((c) => c.is_default) ?? cals[0]!).id
    }
    resources.value = resList
  } finally {
    if (resCtrl === ctrl) loadingResources.value = false
  }
}

async function loadExistingEvent() {
  if (!isEdit.value || !props.eventId) return
  loadCtrl?.abort()
  const ctrl = new AbortController()
  loadCtrl = ctrl
  loadingEvent.value = true
  errorMsg.value = null
  try {
    const adapter = createCalendarSourceAdapter({ signal: ctrl.signal })
    const detail = await adapter.getEvent(props.eventId, ctrl.signal)
    if (ctrl.signal.aborted) return
    applyEventToDraft(detail)
  } catch (err) {
    if (ctrl.signal.aborted) return
    errorMsg.value = err instanceof Error ? err.message : 'Не удалось загрузить событие'
  } finally {
    if (loadCtrl === ctrl) loadingEvent.value = false
  }
}

async function loadFreeBusyPreview() {
  if (!props.show || activeTab.value !== 'event') return
  const calIds = new Set<string>()
  if (draft.calendar_id) calIds.add(draft.calendar_id)
  if (selectedResource.value?.calendar_id) calIds.add(selectedResource.value.calendar_id)
  if (!calIds.size || !draft.startDate || !isValidIanaTimezone(draft.timezone)) {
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
    const offset = dstInspection.value?.kind === 'ambiguous'
      ? formatOffsetMinutes(draft.utc_offset_minutes ?? dstInspection.value.offsets[0]!.minutes)
      : dstInspection.value?.kind === 'normal'
        ? formatOffsetMinutes(dstInspection.value.offsetMinutes)
        : dstInspection.value?.kind === 'gap'
          ? formatOffsetMinutes(dstInspection.value.offsetMinutes)
          : '+00:00'
    const from = `${draft.startDate}T00:00:00${offset}`
    const [y, m, d] = draft.startDate.split('-').map(Number)
    const nextDay = new Date(Date.UTC(y || 1970, (m || 1) - 1, (d || 1) + Math.max(1, draft.allDay ? draft.all_day_days : 1)))
    const untilDate = `${nextDay.getUTCFullYear()}-${pad2(nextDay.getUTCMonth() + 1)}-${pad2(nextDay.getUTCDate())}`
    const until = `${untilDate}T00:00:00${offset}`

    const adapter = createCalendarSourceAdapter({ signal: ctrl.signal })
    const result = await adapter.getFreeBusy({ from, until, calendar_ids: [...calIds] }, ctrl.signal)
    if (ctrl.signal.aborted) return
    freeBusyData.value = result
    freeBusyState.value = 'ready'
  } catch {
    if (ctrl.signal.aborted) return
    freeBusyData.value = {}
    freeBusyState.value = 'unknown'
  } finally {
    if (fbCtrl === ctrl) loadingFreeBusy.value = false
  }
}

function scheduleFreeBusy() {
  if (fbTimer) clearTimeout(fbTimer)
  fbTimer = setTimeout(() => { void loadFreeBusyPreview() }, 180)
}

async function loadReminders() {
  if (!props.show || !session.activeCompanyId || !session.activeRoleId) return
  remCtrl?.abort()
  const ctrl = new AbortController()
  remCtrl = ctrl
  loadingReminders.value = true
  reminderError.value = null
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
    reminders.value = page.items
  } catch (err) {
    if (ctrl.signal.aborted) return
    reminderError.value = isCalendarDenied(err)
      ? 'Нет доступа к личным напоминаниям.'
      : err instanceof Error
        ? err.message
        : 'Не удалось загрузить напоминания.'
  } finally {
    if (remCtrl === ctrl) loadingReminders.value = false
  }
}

function addAttendee() {
  const raw = attendeeInput.value.trim()
  if (!raw) return
  const parts = raw.split(/[\s,;]+/).map((s) => s.trim()).filter(Boolean)
  for (const id of parts) {
    if (!draft.attendees.includes(id)) draft.attendees.push(id)
  }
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

function buildEventPayload(options: { omitRrule?: boolean } = {}): CreateCalendarEventInput {
  const base: CreateCalendarEventInput = {
    calendar_id: draft.calendar_id,
    title: draft.title.trim(),
    description: draft.description.trim() || null,
    dtstart_local: dtstartLocal.value,
    timezone: draft.timezone,
    visibility: draft.visibility,
    transparency: draft.transparency,
    attendees: draft.attendees,
    resource_id: draft.resource_id || null,
    subject_ref: draft.subject_ref || null,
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
    } catch {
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
  successMsg.value = `Загружена актуальная версия ${latest.version ?? ''}.`
}

async function submitEvent() {
  errorMsg.value = null
  successMsg.value = null
  conflictBanner.value = null

  if (!draft.calendar_id) {
    errorMsg.value = 'Выберите календарь.'
    return
  }
  if (!draft.title.trim()) {
    errorMsg.value = 'Введите название встречи.'
    return
  }
  if (!draft.startDate) {
    errorMsg.value = 'Укажите дату начала.'
    return
  }
  if (isEdit.value && isRecurring.value && draft.scope === 'this_only' && !draft.recurrence_id) {
    errorMsg.value = 'Для изменения одного вхождения нужен ключ исходного вхождения (recurrence_id).'
    return
  }

  saving.value = true
  try {
    const adapter = createCalendarSourceAdapter()
    const isThisOnlyOverride = isEdit.value && isRecurring.value && draft.scope === 'this_only'
    const basePayload = buildEventPayload({ omitRrule: isThisOnlyOverride })
    let saved: CalendarEventDetail
    if (isEdit.value && props.eventId) {
      const updatePayload = {
        ...basePayload,
        scope: isRecurring.value ? draft.scope : undefined,
        recurrence_id: isRecurring.value && draft.recurrence_id ? draft.recurrence_id : undefined,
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
    errorMsg.value = apiErr.message || 'Не удалось сохранить встречу.'
  } finally {
    saving.value = false
  }
}

async function handleDeleteEvent() {
  if (!isEdit.value || !props.eventId || deleting.value) return
  deleting.value = true
  errorMsg.value = null
  conflictBanner.value = null
  try {
    const adapter = createCalendarSourceAdapter()
    const payload = {
      scope: isRecurring.value ? draft.scope : undefined,
      recurrence_id: isRecurring.value && draft.recurrence_id ? draft.recurrence_id : undefined,
      version: draft.version ?? undefined,
    }
    const key = eventDeleteGuard.keyFor({ id: props.eventId, ...payload })
    await adapter.deleteEvent(props.eventId, payload, key)
    eventDeleteGuard.settled()
    emit('deleted', props.eventId)
    emit('close')
  } catch (err) {
    const apiErr = err as CalendarApiError
    if (apiErr.status === 409) {
      eventDeleteGuard.settled()
      await handleConflict409(apiErr, 'event')
      return
    }
    if (typeof apiErr.status === 'number' && apiErr.status >= 400 && apiErr.status < 500) {
      eventDeleteGuard.settled()
    }
    errorMsg.value = apiErr.message || 'Не удалось отменить встречу.'
  } finally {
    deleting.value = false
  }
}

async function handleRsvp(partstat: EventPartStat) {
  if (!isEdit.value || !props.eventId || rsvpBusy.value) return
  rsvpBusy.value = true
  errorMsg.value = null
  conflictBanner.value = null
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
    if (apiErr.status === 409) {
      rsvpGuard.settled()
      await handleConflict409(apiErr, 'rsvp')
      return
    }
    if (typeof apiErr.status === 'number' && apiErr.status >= 400 && apiErr.status < 500) {
      rsvpGuard.settled()
    }
    errorMsg.value = apiErr.message || 'Не удалось отправить RSVP.'
  } finally {
    rsvpBusy.value = false
  }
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
  reminderError.value = null
  reminderNotice.value = null
  conflictBanner.value = null

  if (reminderMode.value === 'relative' && !reminderHasSource.value) {
    reminderError.value = 'Для относительного напоминания выберите источник (задача, событие или сделка).'
    return
  }

  const source = reminderHasSource.value
    ? {
        type: reminderSourceType.value as ReminderSourceType,
        id: reminderSourceId.value.trim(),
        occurrenceKey: reminderOccurrenceKey.value.trim() || null,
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
    if (typeof apiErr.status === 'number' && apiErr.status >= 400 && apiErr.status < 500) {
      reminderSaveGuard.settled()
    }
    reminderError.value = apiErr.message || 'Не удалось создать напоминание.'
  } finally {
    reminderBusy.value = false
  }
}

function startEditReminder(rem: PersonalReminder) {
  editingReminder.value = rem
  reminderError.value = null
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
  if (!target) return
  reminderError.value = null
  reminderNotice.value = null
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
    if (typeof apiErr.status === 'number' && apiErr.status >= 400 && apiErr.status < 500) {
      reminderSaveGuard.settled()
    }
    reminderError.value = apiErr.message || 'Не удалось перенести напоминание.'
    if (apiErr.status === 409) {
      await loadReminders()
    }
  } finally {
    reminderBusy.value = false
  }
}

async function handleCancelReminder(rem: PersonalReminder) {
  reminderError.value = null
  reminderNotice.value = null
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
    if (typeof apiErr.status === 'number' && apiErr.status >= 400 && apiErr.status < 500) {
      reminderCancelGuard.settled()
    }
    reminderError.value = apiErr.message || 'Не удалось отменить напоминание.'
  } finally {
    reminderBusy.value = false
  }
}

watch(
  () => props.show,
  (isOpen) => {
    abortBackground()
    if (!isOpen) return
    resetDraftFromProps()
    void ensureCalendarsAndResources().then(() => {
      if (props.show && activeTab.value === 'event') {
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
  () => [draft.calendar_id, draft.resource_id, draft.startDate, draft.timezone, draft.allDay, draft.all_day_days, expanded.value, activeTab.value],
  () => {
    if (props.show && activeTab.value === 'event') {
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

      <FxAlert v-if="errorMsg && activeTab === 'event'" type="error" data-editor-error>
        {{ errorMsg }}
      </FxAlert>
      <FxAlert v-if="successMsg && activeTab === 'event'" type="success" data-editor-success>
        {{ successMsg }}
      </FxAlert>

      <div v-if="loadingEvent" class="fx-ev-loading">
        <FxSpin size="small" />
        <span>Загрузка события…</span>
      </div>

      <!-- EVENT TAB (Quick <=560px -> Full 780px sharing one reactive draft) -->
      <form
        v-else-if="activeTab === 'event'"
        class="fx-ev-form"
        @submit.prevent="submitEvent"
      >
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
            <div class="fx-ev-attendee-add">
              <FxTextField
                v-model:value="attendeeInput"
                placeholder="Вставьте UUID и нажмите Добавить"
                data-field="attendee_input"
                @keydown.enter.prevent="addAttendee"
              />
              <FxButton size="small" secondary @click="addAttendee">Добавить</FxButton>
            </div>
            <div v-if="draft.attendees.length" class="fx-ev-chips">
              <FxTag
                v-for="id in draft.attendees"
                :key="id"
                closable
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
            <p v-else-if="freeBusyState === 'unknown'" class="fx-ev-hint" data-freebusy-unknown>
              Занятость недоступна (unknown). Сохранение проверит пересечение на сервере.
            </p>
            <p v-else-if="freeBusyState === 'ready' && !freeBusySummary.length" class="fx-ev-hint fx-ev-ok" data-freebusy-free>
              Выбранный день свободен.
            </p>
            <ul v-else-if="freeBusySummary.length" class="fx-ev-fb-list">
              <li v-for="(slot, idx) in freeBusySummary" :key="idx" class="fx-ev-fb-item">
                <FxTag size="tiny" :type="slot.target === 'resource' ? 'warning' : 'info'">
                  {{ slot.label }}
                </FxTag>
                <span class="fx-tabular">
                  {{ formatIsoShort(slot.start, draft.timezone) }}
                  <template v-if="slot.end"> — {{ formatIsoShort(slot.end, draft.timezone) }}</template>
                </span>
                <FxText depth="3">{{ slot.status }}</FxText>
              </li>
            </ul>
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
              data-submit-event
            >
              {{ isEdit ? 'Сохранить' : 'Создать встречу' }}
            </FxButton>
          </div>
        </div>
      </form>

      <!-- PERSONAL REMINDERS TAB -->
      <section v-else class="fx-ev-reminders" aria-label="Личные напоминания" data-reminders-section>
        <FxAlert v-if="reminderError" type="error" data-reminder-error>{{ reminderError }}</FxAlert>
        <FxAlert v-if="reminderNotice" type="success" data-reminder-notice>{{ reminderNotice }}</FxAlert>

        <form class="fx-ev-rem-form" @submit.prevent="submitReminder">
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
            <FxButton size="small" type="primary" attr-type="submit" :loading="reminderBusy" data-submit-reminder>
              Добавить напоминание
            </FxButton>
          </div>
        </form>

        <FxDivider />

        <div class="fx-ev-rem-list-wrap">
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
