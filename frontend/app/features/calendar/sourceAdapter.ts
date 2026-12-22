import * as v from 'valibot'
import { contextSignal, getRuntimeConfigSnapshot } from '~/core/api/clientSingleton'
import { useSessionStore } from '~/stores/session.store'

export type CalendarViewMode = 'month' | 'week' | 'day' | 'agenda'
export type ScheduleSourceKey = 'calendar' | 'tasks' | 'projects'
export type CalendarLayerKey = ScheduleSourceKey | 'reminders'
export type ScheduleLayerState = 'ready' | 'timeout' | 'error' | 'forbidden' | 'unavailable'
export type EventScope = 'this_only' | 'this_and_following' | 'all'
export type EventPartStat = 'accepted' | 'declined' | 'tentative'
export type EventVisibility = 'default' | 'public' | 'private' | 'confidential'
export type EventTransparency = 'opaque' | 'transparent'
export type EventStatus = 'tentative' | 'confirmed' | 'cancelled'
export type DiscussionStatus = 'ready' | 'pending' | 'creating' | 'failed' | 'unavailable' | 'skipped'
export type ReminderSourceType = 'task' | 'event' | 'deal'
export type ReminderState = 'scheduled' | 'sent' | 'fired' | 'cancelled' | 'failed' | 'expired'
export type ScheduleItemKind =
  | 'event'
  | 'busy'
  | 'busy_block'
  | 'task_due'
  | 'task_interval'
  | 'task_planned'
  | 'project_bounds'
  | 'project_span'

export const SCHEDULE_SOURCES: readonly ScheduleSourceKey[] = ['calendar', 'tasks', 'projects']
export const CALENDAR_TIMEZONES = [
  'Europe/Moscow',
  'Europe/Astrakhan',
  'Europe/Samara',
  'Asia/Yekaterinburg',
  'Asia/Novosibirsk',
  'Asia/Vladivostok',
  'Europe/Berlin',
  'Europe/London',
  'America/New_York',
  'UTC',
] as const
export const MAX_WINDOW_DAYS = 62
const MAX_WINDOW_MS = MAX_WINDOW_DAYS * 86_400_000
const UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i

export type ScheduleSourceRefKind = 'task' | 'project' | 'deal' | 'event'

export interface ParsedScheduleSourceRef {
  kind: ScheduleSourceRefKind
  id: string
  raw: string
}

export function isUuid(value: unknown): value is string {
  return typeof value === 'string' && UUID_RE.test(value.trim())
}

const ISO_INSTANT_RE = /^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.\d+)?(Z|[+-]\d{2}:\d{2})$/i

/**
 * Normalizes an ISO-8601 instant to PHP's strict `Y-m-d\TH:i:sP` / `Y-m-d\TH:i:s\Z` format
 * by stripping optional fractional seconds while preserving the original offset.
 */
export function normalizeRecurrenceIdInstant(value: string | null | undefined): string | null {
  if (!value) return null
  const trimmed = value.trim()
  const match = trimmed.match(ISO_INSTANT_RE)
  if (!match || !match[1] || !match[2]) return null
  const tz = match[2].toUpperCase() === 'Z' ? 'Z' : match[2]
  const normalized = `${match[1]}${tz}`
  return Number.isFinite(Date.parse(normalized)) ? normalized : null
}

export function parseScheduleSourceRef(raw: string | null | undefined): ParsedScheduleSourceRef | null {
  if (!raw) return null
  const trimmed = raw.trim()
  const m = trimmed.match(/^(tasks\.task|task|projects\.project|project|crm\.deal|deal|calendar\.event|event):([0-9a-f-]{36})$/i)
  if (!m || !m[1] || !m[2] || !UUID_RE.test(m[2])) return null
  const prefix = m[1].toLowerCase()
  const kind: ScheduleSourceRefKind = prefix.includes('task')
    ? 'task'
    : prefix.includes('project')
      ? 'project'
      : prefix.includes('deal')
        ? 'deal'
        : 'event'
  return { kind, id: m[2].toLowerCase(), raw: trimmed }
}

/**
 * Only `task` and `project` are currently registered in the workspace panel stack.
 * `deal` must fail safely without calling `panels.open({ kind: 'deal', ... })`.
 */
export function isSourceRefOpenableInPanel(
  ref: ParsedScheduleSourceRef | null | undefined,
): ref is ParsedScheduleSourceRef & { kind: 'task' | 'project' } {
  return ref?.kind === 'task' || ref?.kind === 'project'
}

export const CalendarViewModeSchema = v.picklist(['month', 'week', 'day', 'agenda'])
export const ScheduleSourceKeySchema = v.picklist(['calendar', 'tasks', 'projects'])
export const ScheduleLayerStateSchema = v.picklist(['ready', 'timeout', 'error', 'forbidden', 'unavailable'])
export const ScheduleItemKindSchema = v.picklist([
  'event',
  'busy',
  'busy_block',
  'task_due',
  'task_interval',
  'task_planned',
  'project_bounds',
  'project_span',
])

export const ScheduleWindowItemSchema = v.object({
  id: v.pipe(v.string(), v.minLength(1)),
  source: ScheduleSourceKeySchema,
  owner: v.optional(v.nullable(ScheduleSourceKeySchema), null),
  kind: ScheduleItemKindSchema,
  entityId: v.optional(v.nullable(v.string()), null),
  instanceKey: v.optional(v.nullable(v.string()), null),
  ownerId: v.optional(v.nullable(v.string()), null),
  ownerKind: v.optional(v.nullable(v.picklist(['calendar_event', 'task', 'project'])), null),
  title: v.optional(v.nullable(v.string()), null),
  start: v.pipe(v.string(), v.minLength(1)),
  end: v.optional(v.nullable(v.string()), null),
  startsOn: v.optional(v.nullable(v.string()), null),
  endsOn: v.optional(v.nullable(v.string()), null),
  tzid: v.optional(v.string(), 'UTC'),
  eventTimezone: v.optional(v.nullable(v.string()), null),
  allDay: v.optional(v.boolean(), false),
  isPoint: v.optional(v.boolean(), false),
  busy: v.optional(v.boolean(), false),
  busyOnly: v.optional(v.boolean(), false),
  overdue: v.optional(v.boolean(), false),
  status: v.optional(v.nullable(v.string()), null),
  visibility: v.optional(v.nullable(v.picklist(['default', 'public', 'private', 'confidential'])), null),
  transparency: v.optional(v.nullable(v.string()), null),
  subjectRef: v.optional(v.nullable(v.string()), null),
  estimatedSeconds: v.optional(v.nullable(v.number()), null),
  version: v.optional(v.nullable(v.number()), null),
  calendarId: v.optional(v.nullable(v.string()), null),
  projectId: v.optional(v.nullable(v.string()), null),
  allowedActions: v.optional(v.array(v.string()), []),
})

export type ScheduleWindowItem = v.InferOutput<typeof ScheduleWindowItemSchema>

export const ScheduleSourceSliceSchema = v.object({
  state: ScheduleLayerStateSchema,
  items: v.optional(v.array(ScheduleWindowItemSchema), []),
  nextCursor: v.optional(v.nullable(v.string()), null),
  retryable: v.optional(v.boolean(), false),
  error: v.optional(v.nullable(v.string()), null),
  errorCode: v.optional(v.nullable(v.string()), null),
})

export type ScheduleSourceSlice = v.InferOutput<typeof ScheduleSourceSliceSchema>

export const ScheduleWindowResponseSchema = v.object({
  window: v.optional(v.object({
    start: v.string(),
    end: v.string(),
    tzid: v.string(),
  })),
  sources: v.object({
    calendar: v.optional(ScheduleSourceSliceSchema),
    tasks: v.optional(ScheduleSourceSliceSchema),
    projects: v.optional(ScheduleSourceSliceSchema),
  }),
  partial: v.optional(v.boolean(), false),
  tzid: v.optional(v.string()),
  start: v.optional(v.string()),
  end: v.optional(v.string()),
})

export type ScheduleWindowResponse = v.InferOutput<typeof ScheduleWindowResponseSchema>

export const CalendarResourceSchema = v.object({
  id: v.pipe(v.string(), v.minLength(1)),
  name: v.pipe(v.string(), v.minLength(1)),
  kind: v.picklist(['personal', 'group', 'company', 'resource']),
  group_id: v.optional(v.nullable(v.string()), null),
  is_default: v.optional(v.boolean(), false),
  company_default_acl: v.optional(v.picklist(['none', 'view_busy', 'view', 'edit']), 'none'),
  company_id: v.optional(v.string()),
  owner_user_id: v.optional(v.nullable(v.string()), null),
})

export type CalendarResource = v.InferOutput<typeof CalendarResourceSchema>

const CalendarListEnvelopeSchema = v.union([
  v.array(CalendarResourceSchema),
  v.object({ data: v.array(CalendarResourceSchema) }),
])

export const CalendarEventOccurrenceSchema = v.object({
  id: v.pipe(v.string(), v.minLength(1)),
  calendar_id: v.pipe(v.string(), v.minLength(1)),
  title: v.optional(v.nullable(v.string()), null),
  description: v.optional(v.nullable(v.string()), null),
  starts_at: v.pipe(v.string(), v.minLength(1)),
  ends_at: v.pipe(v.string(), v.minLength(1)),
  status: v.optional(v.picklist(['tentative', 'confirmed', 'cancelled']), 'confirmed'),
  visibility: v.optional(v.picklist(['default', 'public', 'private', 'confidential']), 'default'),
  instance_key: v.optional(v.nullable(v.string()), null),
  version: v.optional(v.nullable(v.number()), null),
  timezone: v.optional(v.nullable(v.string()), null),
})

export type CalendarEventOccurrence = v.InferOutput<typeof CalendarEventOccurrenceSchema>

const CalendarEventsEnvelopeSchema = v.union([
  v.array(CalendarEventOccurrenceSchema),
  v.object({ data: v.array(CalendarEventOccurrenceSchema) }),
])

export const CalendarEventDetailSchema = v.object({
  id: v.pipe(v.string(), v.minLength(1)),
  calendar_id: v.pipe(v.string(), v.minLength(1)),
  title: v.optional(v.nullable(v.string()), null),
  description: v.optional(v.nullable(v.string()), null),
  starts_at: v.optional(v.nullable(v.string()), null),
  ends_at: v.optional(v.nullable(v.string()), null),
  dtstart_local: v.optional(v.nullable(v.string()), null),
  timezone: v.optional(v.nullable(v.string()), null),
  utc_offset_minutes: v.optional(v.nullable(v.number()), null),
  duration_seconds: v.optional(v.nullable(v.number()), null),
  all_day_days: v.optional(v.nullable(v.number()), null),
  rrule: v.optional(v.nullable(v.string()), null),
  status: v.optional(v.picklist(['tentative', 'confirmed', 'cancelled']), 'confirmed'),
  visibility: v.optional(v.picklist(['default', 'public', 'private', 'confidential']), 'default'),
  transparency: v.optional(v.picklist(['opaque', 'transparent']), 'opaque'),
  buffer_before_minutes: v.optional(v.nullable(v.number()), null),
  buffer_after_minutes: v.optional(v.nullable(v.number()), null),
  reminders: v.optional(v.nullable(v.array(v.number())), null),
  crm_entity: v.optional(v.nullable(v.object({ id: v.string(), type: v.string() })), null),
  attendees: v.optional(v.nullable(v.array(v.string())), null),
  resource_id: v.optional(v.nullable(v.string()), null),
  booking_id: v.optional(v.nullable(v.string()), null),
  subject_ref: v.optional(v.nullable(v.string()), null),
  version: v.optional(v.nullable(v.number()), null),
  recurrence_id: v.optional(v.nullable(v.string()), null),
  instance_key: v.optional(v.nullable(v.string()), null),
  discussion_status: v.optional(v.nullable(v.string()), null),
  discussion_channel_id: v.optional(v.nullable(v.string()), null),
  my_partstat: v.optional(v.nullable(v.picklist(['accepted', 'declined', 'tentative'])), null),
  normalized_dst: v.optional(v.nullable(v.boolean()), null),
  normalized_from: v.optional(v.nullable(v.string()), null),
  dst_warning: v.optional(v.nullable(v.string()), null),
})

export type CalendarEventDetail = v.InferOutput<typeof CalendarEventDetailSchema>

const CalendarEventDetailEnvelopeSchema = v.union([
  CalendarEventDetailSchema,
  v.object({ data: CalendarEventDetailSchema }),
])

export const FreeBusySlotSchema = v.object({
  slot: v.pipe(v.string(), v.minLength(1)),
  transparency: v.optional(v.string(), 'opaque'),
  status: v.optional(v.string(), 'confirmed'),
})

export type FreeBusySlot = v.InferOutput<typeof FreeBusySlotSchema>

export const FreeBusyResponseSchema = v.union([
  v.record(v.string(), v.array(FreeBusySlotSchema)),
  v.array(v.never()),
])

export type FreeBusyMap = Record<string, FreeBusySlot[]>

export const CalendarBookingResourceSchema = v.object({
  id: v.pipe(v.string(), v.minLength(1)),
  calendar_id: v.pipe(v.string(), v.minLength(1)),
  kind: v.optional(v.string(), 'meeting_room'),
  code: v.optional(v.nullable(v.string()), null),
  name: v.optional(v.nullable(v.string()), null),
  capacity: v.optional(v.nullable(v.number()), null),
  booking_window_days: v.optional(v.nullable(v.number()), null),
})

export type CalendarBookingResource = v.InferOutput<typeof CalendarBookingResourceSchema>

const CalendarBookingResourcesEnvelopeSchema = v.union([
  v.array(CalendarBookingResourceSchema),
  v.object({ data: v.array(CalendarBookingResourceSchema) }),
])

export const PersonalReminderSourceSchema = v.object({
  type: v.pipe(v.string(), v.minLength(1)),
  id: v.pipe(v.string(), v.minLength(1)),
  occurrenceKey: v.optional(v.nullable(v.string()), null),
})

export type PersonalReminderSource = v.InferOutput<typeof PersonalReminderSourceSchema>

export const PersonalReminderSchema = v.object({
  id: v.pipe(v.string(), v.minLength(1)),
  source: v.optional(v.nullable(PersonalReminderSourceSchema), null),
  sourceTitle: v.optional(v.nullable(v.string()), null),
  sourceAccessible: v.optional(v.nullable(v.boolean()), null),
  tzid: v.optional(v.string(), 'UTC'),
  fireAt: v.pipe(v.string(), v.minLength(1)),
  remindAt: v.optional(v.nullable(v.string()), null),
  offsetMinutes: v.optional(v.nullable(v.number()), null),
  state: v.optional(v.string(), 'scheduled'),
  version: v.pipe(v.number(), v.integer(), v.minValue(1)),
})

export type PersonalReminder = v.InferOutput<typeof PersonalReminderSchema>

const PersonalReminderEnvelopeSchema = v.union([
  PersonalReminderSchema,
  v.object({ data: PersonalReminderSchema }),
])

export const PersonalReminderPageSchema = v.object({
  items: v.optional(v.array(PersonalReminderSchema), []),
  nextCursor: v.optional(v.nullable(v.string()), null),
})

export type PersonalReminderPage = v.InferOutput<typeof PersonalReminderPageSchema>

export interface CreateCalendarEventInput {
  calendar_id: string
  title: string
  description?: string | null
  dtstart_local: string
  timezone: string
  utc_offset_minutes?: number | null
  duration_seconds?: number | null
  all_day_days?: number | null
  rrule?: string | null
  visibility?: EventVisibility
  transparency?: EventTransparency
  buffer_before_minutes?: number
  buffer_after_minutes?: number
  attendees?: string[]
  resource_id?: string | null
  subject_ref?: string | null
  reminders?: number[]
  crm_entity?: { id: string; type: 'deal' } | null
  status?: EventStatus
}

export interface UpdateCalendarEventInput {
  calendar_id?: string
  title?: string
  description?: string | null
  dtstart_local?: string
  timezone?: string
  utc_offset_minutes?: number | null
  duration_seconds?: number | null
  all_day_days?: number | null
  rrule?: string | null
  visibility?: EventVisibility
  transparency?: EventTransparency
  buffer_before_minutes?: number
  buffer_after_minutes?: number
  attendees?: string[]
  resource_id?: string | null
  subject_ref?: string | null
  reminders?: number[]
  status?: EventStatus
  scope?: EventScope
  recurrence_id?: string | null
  version: number
}

export interface DeleteCalendarEventInput {
  scope?: EventScope
  recurrence_id?: string | null
  version?: number | null
}

export interface RespondRsvpInput {
  partstat: EventPartStat
  version: number
}

export interface FreeBusyRequest {
  from: string
  until: string
  calendar_ids: string[]
}

export interface ListPersonalRemindersRequest {
  start: string
  end: string
  cursor?: string | null
  limit?: number
}

export interface CreatePersonalReminderInput {
  source?: PersonalReminderSource | null
  tzid: string
  remindAt?: string | null
  offsetMinutes?: number | null
}

export interface UpdatePersonalReminderInput {
  expectedVersion: number
  tzid: string
  remindAt?: string | null
  offsetMinutes?: number | null
}

export interface CalendarApiError extends Error {
  status?: number
  errorCode?: string | null
  problem?: Record<string, unknown> | null
}

export interface ScheduleWindowRequest {
  start: string
  end: string
  tzid: string
  sources: readonly ScheduleSourceKey[]
  projectId?: string | null
  limit?: number
  cursors?: Partial<Record<ScheduleSourceKey, string | null>>
}

export interface CalendarEventsRequest {
  calendar_id: string
  from: string
  until: string
}

export function isCalendarDenied(error: unknown): boolean {
  return typeof error === 'object' && error !== null && 'status' in error &&
    typeof error.status === 'number' && [401, 403, 404, 410].includes(error.status)
}

export function resolveDefaultTimezone(): string {
  try {
    const tz = Intl.DateTimeFormat().resolvedOptions().timeZone
    if (tz && isValidIanaTimezone(tz)) return tz
  } catch {
    // Fallback below
  }
  return 'UTC'
}

export function isValidIanaTimezone(tzid: string): boolean {
  try {
    Intl.DateTimeFormat(undefined, { timeZone: tzid })
    return true
  } catch {
    return false
  }
}

export function formatOffsetMinutes(offsetMinutes: number): string {
  const sign = offsetMinutes >= 0 ? '+' : '-'
  const abs = Math.abs(Math.round(offsetMinutes))
  const hh = String(Math.floor(abs / 60)).padStart(2, '0')
  const mm = String(abs % 60).padStart(2, '0')
  return `${sign}${hh}:${mm}`
}

function localPartsInTz(utcMs: number, tzid: string): {
  year: number
  month: number
  day: number
  hour: number
  minute: number
  second: number
} {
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
  return {
    year: Number(parts.year),
    month: Number(parts.month),
    day: Number(parts.day),
    hour: Number(parts.hour) % 24,
    minute: Number(parts.minute),
    second: Number(parts.second),
  }
}

export function tzOffsetMinutesAt(utcMs: number, tzid: string): number {
  try {
    const p = localPartsInTz(utcMs, tzid)
    const asUtc = Date.UTC(p.year, p.month - 1, p.day, p.hour, p.minute, p.second)
    return Math.round((asUtc - utcMs) / 60_000)
  } catch {
    return 0
  }
}

export interface DstOffsetOption {
  minutes: number
  label: string
  iso: string
}

export type DstInspection =
  | { kind: 'normal'; offsetMinutes: number; iso: string }
  | { kind: 'ambiguous'; offsets: DstOffsetOption[] }
  | { kind: 'gap'; offsetMinutes: number; normalizedLocal: string; normalizedIso: string }

/**
 * Inspects a naive local wall-clock timestamp `YYYY-MM-DDTHH:mm[:ss]` in an IANA timezone
 * to detect DST repeated hours (ambiguous) and spring-forward gaps (normalized).
 */
export function inspectLocalDateTimeDst(dtstartLocal: string, tzid: string): DstInspection | null {
  const m = dtstartLocal.trim().match(/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/)
  if (!m || !isValidIanaTimezone(tzid)) return null
  const year = Number(m[1])
  const month = Number(m[2])
  const day = Number(m[3])
  const hour = Number(m[4])
  const minute = Number(m[5])
  const second = Number(m[6] ?? '0')
  const naiveMs = Date.UTC(year, month - 1, day, hour, minute, second)
  const localText = `${m[1]}-${m[2]}-${m[3]}T${m[4]}:${m[5]}:${String(second).padStart(2, '0')}`

  const probeOffsets = new Set<number>()
  for (const deltaHours of [-18, -6, -2, 0, 2, 6, 18]) {
    probeOffsets.add(tzOffsetMinutesAt(naiveMs + deltaHours * 3_600_000, tzid))
  }

  const valid: Array<{ minutes: number; utcMs: number }> = []
  for (const off of probeOffsets) {
    const candidateUtc = naiveMs - off * 60_000
    const p = localPartsInTz(candidateUtc, tzid)
    if (
      p.year === year &&
      p.month === month &&
      p.day === day &&
      p.hour === hour &&
      p.minute === minute &&
      p.second === second &&
      tzOffsetMinutesAt(candidateUtc, tzid) === off
    ) {
      valid.push({ minutes: off, utcMs: candidateUtc })
    }
  }

  if (valid.length >= 2) {
    valid.sort((a, b) => a.utcMs - b.utcMs)
    return {
      kind: 'ambiguous',
      offsets: valid.map((item) => ({
        minutes: item.minutes,
        label: `UTC${formatOffsetMinutes(item.minutes)}`,
        iso: `${localText}${formatOffsetMinutes(item.minutes)}`,
      })),
    }
  }

  if (valid.length === 1) {
    const only = valid[0]!
    return {
      kind: 'normal',
      offsetMinutes: only.minutes,
      iso: `${localText}${formatOffsetMinutes(only.minutes)}`,
    }
  }

  // Spring-forward gap: normalize forward using pre-transition offset.
  const preOffset = tzOffsetMinutesAt(naiveMs - 6 * 3_600_000, tzid)
  const normalizedUtc = naiveMs - preOffset * 60_000
  const postOffset = tzOffsetMinutesAt(normalizedUtc, tzid)
  const p = localPartsInTz(normalizedUtc, tzid)
  const pad = (n: number) => String(n).padStart(2, '0')
  const normalizedLocal = `${String(p.year).padStart(4, '0')}-${pad(p.month)}-${pad(p.day)}T${pad(p.hour)}:${pad(p.minute)}:${pad(p.second)}`
  return {
    kind: 'gap',
    offsetMinutes: postOffset,
    normalizedLocal,
    normalizedIso: `${normalizedLocal}${formatOffsetMinutes(postOffset)}`,
  }
}

export function parsePgRangeSlot(slot: string): { start: string; end: string } | null {
  const m = slot.trim().match(/^[[(]\s*"?([^",]+)"?\s*,\s*"?([^",]+)"?\s*[\])]/)
  if (!m || !m[1] || !m[2]) return null
  return { start: m[1].trim(), end: m[2].trim() }
}

/**
 * Generates and holds a stable Idempotency-Key for retries of the exact same payload.
 * Call `settled()` only after a definitive server response (2xx or non-transport 4xx).
 */
export function createIdempotencyGuard() {
  let pending: { fingerprint: string; key: string } | null = null
  return {
    keyFor(payload: unknown): string {
      const fingerprint = JSON.stringify(payload)
      if (!pending || pending.fingerprint !== fingerprint) {
        pending = { fingerprint, key: crypto.randomUUID() }
      }
      return pending.key
    },
    currentKey(): string | null {
      return pending?.key ?? null
    },
    settled(): void {
      pending = null
    },
  }
}

export function reminderHasAccessibleSource(reminder: PersonalReminder): boolean {
  if (!reminder.source) return true
  if (reminder.sourceAccessible === false) return false
  if (typeof reminder.sourceTitle === 'string' && reminder.sourceTitle.trim().length > 0) return true
  return reminder.sourceAccessible === true
}

function assertIdempotencyKey(key: string): string {
  const trimmed = key.trim()
  if (!/^[!-~]{1,128}$/.test(trimmed)) {
    throw new Error('Некорректный Idempotency-Key')
  }
  return trimmed
}

export function assertValidWindowRange(start: string, end: string, tzid: string): void {
  const startMs = Date.parse(start)
  const endMs = Date.parse(end)
  if (!Number.isFinite(startMs) || !Number.isFinite(endMs) || endMs <= startMs) {
    throw new Error('Некорректный диапазон дат')
  }
  if (endMs - startMs > MAX_WINDOW_MS) {
    throw new Error(`Диапазон не может превышать ${MAX_WINDOW_DAYS} дн.`)
  }
  if (!tzid || !isValidIanaTimezone(tzid)) {
    throw new Error('Некорректный часовой пояс')
  }
}

export function isBusyOnlyItem(item: ScheduleWindowItem): boolean {
  if (item.kind === 'busy' || item.kind === 'busy_block' || item.busyOnly) return true
  if (
    item.source === 'calendar' &&
    (item.visibility === 'private' || item.visibility === 'confidential') &&
    !item.title?.trim()
  ) {
    return true
  }
  return false
}

export function normalizeScheduleItem(item: ScheduleWindowItem): ScheduleWindowItem {
  const busyOnly = isBusyOnlyItem(item)
  // Only Calendar is authoritative for occupancy (busy intervals).
  const busy = item.source === 'calendar' ? (busyOnly || item.busy) : false
  if (busyOnly) {
    return {
      ...item,
      kind: item.kind === 'busy_block' ? 'busy_block' : 'busy',
      title: null,
      busy: item.source === 'calendar',
      busyOnly: true,
      ownerId: null,
      ownerKind: null,
      entityId: null,
      subjectRef: null,
      allowedActions: [],
    }
  }
  const ownerId = item.ownerId ?? item.entityId ?? (item.source === 'tasks' || item.source === 'projects' ? item.id : null)
  return {
    ...item,
    busy,
    busyOnly: false,
    ownerId,
    ownerKind: item.ownerKind ?? (
      item.source === 'tasks' ? 'task' : item.source === 'projects' ? 'project' : 'calendar_event'
    ),
  }
}

export function scheduleItemKey(item: ScheduleWindowItem): string {
  return `${item.source}:${item.id}:${item.instanceKey ?? item.start}`
}

export function mergeScheduleItems(
  existing: readonly ScheduleWindowItem[],
  incoming: readonly ScheduleWindowItem[],
): ScheduleWindowItem[] {
  const byKey = new Map<string, ScheduleWindowItem>()
  for (const item of existing) {
    const normalized = normalizeScheduleItem(item)
    byKey.set(scheduleItemKey(normalized), normalized)
  }
  for (const item of incoming) {
    const normalized = normalizeScheduleItem(item)
    byKey.set(scheduleItemKey(normalized), normalized)
  }
  return [...byKey.values()].sort((a, b) => {
    const diff = Date.parse(a.start) - Date.parse(b.start)
    if (diff !== 0 && Number.isFinite(diff)) return diff
    return a.id.localeCompare(b.id)
  })
}

export function normalizeSlice(slice: ScheduleSourceSlice | undefined): ScheduleSourceSlice {
  if (!slice) {
    return { state: 'unavailable', items: [], nextCursor: null, retryable: true, error: null, errorCode: null }
  }
  if (slice.state === 'forbidden') {
    return { state: 'forbidden', items: [], nextCursor: null, retryable: false, error: slice.error ?? null, errorCode: slice.errorCode ?? null }
  }
  const seen = new Set<string>()
  const items: ScheduleWindowItem[] = []
  for (const raw of slice.items ?? []) {
    const normalized = normalizeScheduleItem(raw)
    const key = scheduleItemKey(normalized)
    if (seen.has(key)) continue
    seen.add(key)
    items.push(normalized)
  }
  items.sort((a, b) => {
    const diff = Date.parse(a.start) - Date.parse(b.start)
    if (diff !== 0 && Number.isFinite(diff)) return diff
    return a.id.localeCompare(b.id)
  })
  return {
    state: slice.state,
    items,
    nextCursor: slice.nextCursor ?? null,
    retryable: slice.state === 'timeout' || slice.state === 'error' || Boolean(slice.retryable),
    error: slice.error ?? null,
    errorCode: slice.errorCode ?? null,
  }
}

function buildWindowQuery(input: ScheduleWindowRequest): string {
  const query = new URLSearchParams()
  query.set('start', input.start)
  query.set('end', input.end)
  query.set('tzid', input.tzid)
  for (const source of input.sources) {
    query.append('sources[]', source)
  }
  if (input.projectId) query.set('projectId', input.projectId)
  if (typeof input.limit === 'number' && Number.isInteger(input.limit) && input.limit > 0) {
    query.set('limit', String(input.limit))
  }
  if (input.cursors) {
    for (const [source, cursor] of Object.entries(input.cursors)) {
      if (cursor && input.sources.includes(source as ScheduleSourceKey)) {
        query.set(`cursors[${source}]`, cursor)
      }
    }
  }
  return query.toString()
}

export function createCalendarSourceAdapter(options?: { signal?: AbortSignal; onDenied?: () => void }) {
  const session = useSessionStore()
  const owner = session.contextEpoch
  const scope = session.contextHeaders
  const retired = options?.signal ? AbortSignal.any([contextSignal(), options.signal]) : contextSignal()
  const base = getRuntimeConfigSnapshot().apiBaseUrl.replace(/\/+$/, '')
  const origin = new URL(base || window.location.origin, window.location.origin).origin
  const apiUrl = (path: string) => `${base}${path}`

  function assertCurrent() {
    retired.throwIfAborted()
    if (
      session.contextEpoch !== owner ||
      session.activeCompanyId !== scope.companyId ||
      session.activeRoleId !== scope.activeRoleId ||
      !scope.companyId ||
      !scope.activeRoleId
    ) {
      throw new Error('Рабочая область изменилась')
    }
  }

  const CALENDAR_PATH_RE = /^\/api\/v1\/(?:calendars|calendar\/(?:workspace-window|events(?:\/[0-9a-f-]{36}(?:\/rsvp)?)?|free-busy|resources|personal-reminders(?:\/[0-9a-f-]{36})?)|crm\/activities(?:\/[0-9a-f-]{36})?)$/i

  const authenticatedFetch: typeof fetch = async (input, init = {}) => {
    assertCurrent()
    const target = new URL(input instanceof Request ? input.url : String(input), window.location.origin)
    if (target.origin !== origin || !CALENDAR_PATH_RE.test(target.pathname)) {
      throw new Error('Некорректный адрес календаря')
    }
    const headers = new Headers(input instanceof Request ? input.headers : undefined)
    new Headers(init.headers).forEach((value, key) => headers.set(key, value))
    headers.set('FlexCrm-Company-Id', scope.companyId!)
    headers.set('FlexCrm-Active-Role', scope.activeRoleId!)
    headers.set('Accept', 'application/json')
    const signal = init.signal ? AbortSignal.any([retired, init.signal]) : retired

    async function send(refresh = false) {
      const assertion = await session.ensureAssertion(refresh)
      assertCurrent()
      signal.throwIfAborted()
      if (!assertion) {
        options?.onDenied?.()
        throw Object.assign(new Error('Сессия истекла'), { status: 401 })
      }
      headers.set('Authorization', `Bearer ${assertion}`)
      return fetch(input, { ...init, headers, signal, cache: 'no-store', credentials: 'include', redirect: 'error' })
    }

    const method = init.method ?? (input instanceof Request ? input.method : 'GET')
    let response = await send()
    if (response.status === 401 && (method === 'GET' || method === 'HEAD')) {
      response = await send(true)
    }
    assertCurrent()
    signal.throwIfAborted()
    if (isCalendarDenied(response)) options?.onDenied?.()
    return response
  }

  async function throwCalendarError(response: Response, fallbackPrefix: string): Promise<never> {
    const problem = await response.json().catch(() => null) as Record<string, unknown> | null
    assertCurrent()
    const title = typeof problem?.detail === 'string' && problem.detail.trim()
      ? problem.detail.trim()
      : typeof problem?.title === 'string' && problem.title.trim()
        ? problem.title.trim()
        : `${fallbackPrefix} (${response.status})`
    const message = !isCalendarDenied(response)
      ? title
      : `Доступ запрещён или запись недоступна (${response.status})`
    const errorCode = typeof problem?.error_code === 'string'
      ? problem.error_code
      : typeof problem?.code === 'string'
        ? problem.code
        : null
    const err: CalendarApiError = Object.assign(new Error(message), {
      status: response.status,
      errorCode,
      problem,
    })
    throw err
  }

  async function requestJson<T>(path: string, signal?: AbortSignal): Promise<T> {
    const response = await authenticatedFetch(apiUrl(path), { method: 'GET', signal })
    if (!response.ok) await throwCalendarError(response, 'Не удалось загрузить календарь')
    const payload = await response.json() as T
    assertCurrent()
    return payload
  }

  async function mutateJson<T>(
    method: 'POST' | 'PATCH' | 'DELETE',
    path: string,
    idempotencyKey: string,
    body?: unknown,
    signal?: AbortSignal,
    expectNoContent = false,
  ): Promise<T> {
    const key = assertIdempotencyKey(idempotencyKey)
    const headers: Record<string, string> = {
      'Idempotency-Key': key,
    }
    let serialized: string | undefined
    if (body !== undefined) {
      headers['Content-Type'] = 'application/json'
      serialized = JSON.stringify(body)
    }
    const response = await authenticatedFetch(apiUrl(path), {
      method,
      headers,
      body: serialized,
      signal,
    })
    if (!response.ok) await throwCalendarError(response, 'Не удалось выполнить операцию календаря')
    if (expectNoContent || response.status === 204) {
      assertCurrent()
      return undefined as T
    }
    const text = await response.text()
    assertCurrent()
    if (!text) return undefined as T
    return JSON.parse(text) as T
  }

  async function readWorkspaceWindow(
    input: ScheduleWindowRequest,
    signal?: AbortSignal,
  ): Promise<ScheduleWindowResponse> {
    assertValidWindowRange(input.start, input.end, input.tzid)
    if (!input.sources.length) {
      return { sources: {}, partial: false, tzid: input.tzid, start: input.start, end: input.end }
    }
    const raw = await requestJson<unknown>(`/api/v1/calendar/workspace-window?${buildWindowQuery(input)}`, signal)
    const parsed = v.parse(ScheduleWindowResponseSchema, raw)
    const normalizedSources: ScheduleWindowResponse['sources'] = {}
    for (const source of input.sources) {
      normalizedSources[source] = normalizeSlice(parsed.sources[source])
    }
    return {
      ...parsed,
      sources: normalizedSources,
      partial: Boolean(
        parsed.partial ||
        Object.values(normalizedSources).some((slice) => slice && slice.state !== 'ready'),
      ),
    }
  }

  async function retrySource(
    input: Omit<ScheduleWindowRequest, 'sources' | 'cursors'>,
    source: ScheduleSourceKey,
    cursor?: string | null,
    signal?: AbortSignal,
  ): Promise<ScheduleSourceSlice> {
    const response = await readWorkspaceWindow(
      {
        ...input,
        sources: [source],
        cursors: cursor ? { [source]: cursor } : undefined,
      },
      signal,
    )
    return normalizeSlice(response.sources[source])
  }

  async function listCalendars(signal?: AbortSignal): Promise<CalendarResource[]> {
    const raw = await requestJson<unknown>('/api/v1/calendars', signal)
    const parsed = v.parse(CalendarListEnvelopeSchema, raw)
    return Array.isArray(parsed) ? parsed : parsed.data
  }

  async function listCalendarEvents(
    input: CalendarEventsRequest,
    signal?: AbortSignal,
  ): Promise<CalendarEventOccurrence[]> {
    const query = new URLSearchParams({
      calendar_id: input.calendar_id,
      from: input.from,
      until: input.until,
    })
    const raw = await requestJson<unknown>(`/api/v1/calendar/events?${query.toString()}`, signal)
    const parsed = v.parse(CalendarEventsEnvelopeSchema, raw)
    return Array.isArray(parsed) ? parsed : parsed.data
  }

  async function getEvent(id: string, signal?: AbortSignal): Promise<CalendarEventDetail> {
    const raw = await requestJson<unknown>(`/api/v1/calendar/events/${encodeURIComponent(id)}`, signal)
    const parsed = v.parse(CalendarEventDetailEnvelopeSchema, raw)
    return 'data' in parsed ? parsed.data : parsed
  }

  async function createEvent(
    input: CreateCalendarEventInput,
    idempotencyKey: string,
    signal?: AbortSignal,
  ): Promise<CalendarEventDetail> {
    const raw = await mutateJson<unknown>('POST', '/api/v1/calendar/events', idempotencyKey, input, signal)
    const parsed = v.parse(CalendarEventDetailEnvelopeSchema, raw)
    return 'data' in parsed ? parsed.data : parsed
  }

  async function updateEvent(
    id: string,
    input: UpdateCalendarEventInput,
    idempotencyKey: string,
    signal?: AbortSignal,
  ): Promise<CalendarEventDetail> {
    const raw = await mutateJson<unknown>(
      'PATCH',
      `/api/v1/calendar/events/${encodeURIComponent(id)}`,
      idempotencyKey,
      input,
      signal,
    )
    const parsed = v.parse(CalendarEventDetailEnvelopeSchema, raw)
    return 'data' in parsed ? parsed.data : parsed
  }

  async function deleteEvent(
    id: string,
    input: DeleteCalendarEventInput,
    idempotencyKey: string,
    signal?: AbortSignal,
  ): Promise<void> {
    const query = new URLSearchParams()
    if (input.scope) query.set('scope', input.scope)
    if (input.recurrence_id) query.set('recurrence_id', input.recurrence_id)
    if (typeof input.version === 'number') query.set('version', String(input.version))
    const suffix = query.toString() ? `?${query.toString()}` : ''
    await mutateJson<void>(
      'DELETE',
      `/api/v1/calendar/events/${encodeURIComponent(id)}${suffix}`,
      idempotencyKey,
      undefined,
      signal,
      true,
    )
  }

  async function respondRsvp(
    id: string,
    input: RespondRsvpInput,
    idempotencyKey: string,
    signal?: AbortSignal,
  ): Promise<void> {
    await mutateJson<void>(
      'POST',
      `/api/v1/calendar/events/${encodeURIComponent(id)}/rsvp`,
      idempotencyKey,
      input,
      signal,
      true,
    )
  }

  async function getFreeBusy(input: FreeBusyRequest, signal?: AbortSignal): Promise<FreeBusyMap> {
    if (!input.calendar_ids.length) return {}
    const query = new URLSearchParams()
    query.set('from', input.from)
    query.set('until', input.until)
    for (const calId of input.calendar_ids.slice(0, 20)) {
      query.append('calendar_ids[]', calId)
    }
    const raw = await requestJson<unknown>(`/api/v1/calendar/free-busy?${query.toString()}`, signal)
    const parsed = v.parse(FreeBusyResponseSchema, raw)
    return Array.isArray(parsed) ? {} : parsed
  }

  async function listResources(signal?: AbortSignal): Promise<CalendarBookingResource[]> {
    const raw = await requestJson<unknown>('/api/v1/calendar/resources', signal)
    const parsed = v.parse(CalendarBookingResourcesEnvelopeSchema, raw)
    return Array.isArray(parsed) ? parsed : parsed.data
  }

  async function listPersonalReminders(
    input: ListPersonalRemindersRequest,
    signal?: AbortSignal,
  ): Promise<PersonalReminderPage> {
    const query = new URLSearchParams()
    query.set('start', input.start)
    query.set('end', input.end)
    if (input.cursor) query.set('cursor', input.cursor)
    if (typeof input.limit === 'number' && Number.isInteger(input.limit) && input.limit > 0) {
      query.set('limit', String(input.limit))
    }
    const raw = await requestJson<unknown>(`/api/v1/calendar/personal-reminders?${query.toString()}`, signal)
    const parsed = v.parse(PersonalReminderPageSchema, raw)
    const items = (parsed.items ?? [])
      .map((item) => {
        // Never leak or preserve sourceTitle if access has been explicitly revoked.
        if (item.sourceAccessible === false) {
          return { ...item, sourceTitle: null }
        }
        return item
      })
      .sort((a, b) => {
        const diff = Date.parse(a.fireAt) - Date.parse(b.fireAt)
        if (diff !== 0 && Number.isFinite(diff)) return diff
        return a.id.localeCompare(b.id)
      })
    return { items, nextCursor: parsed.nextCursor ?? null }
  }

  async function createPersonalReminder(
    input: CreatePersonalReminderInput,
    idempotencyKey: string,
    signal?: AbortSignal,
  ): Promise<PersonalReminder> {
    const hasRemindAt = Boolean(input.remindAt)
    const hasOffset = typeof input.offsetMinutes === 'number'
    if (hasRemindAt === hasOffset) {
      throw new Error('Укажите либо абсолютное время, либо относительное смещение')
    }
    if (hasOffset && !input.source) {
      throw new Error('Для относительного напоминания необходимо указать источник')
    }
    const raw = await mutateJson<unknown>(
      'POST',
      '/api/v1/calendar/personal-reminders',
      idempotencyKey,
      input,
      signal,
    )
    const parsed = v.parse(PersonalReminderEnvelopeSchema, raw)
    return 'data' in parsed ? parsed.data : parsed
  }

  async function updatePersonalReminder(
    id: string,
    input: UpdatePersonalReminderInput,
    idempotencyKey: string,
    signal?: AbortSignal,
  ): Promise<PersonalReminder> {
    const hasRemindAt = Boolean(input.remindAt)
    const hasOffset = typeof input.offsetMinutes === 'number'
    if (hasRemindAt === hasOffset) {
      throw new Error('Укажите либо абсолютное время, либо относительное смещение')
    }
    const raw = await mutateJson<unknown>(
      'PATCH',
      `/api/v1/calendar/personal-reminders/${encodeURIComponent(id)}`,
      idempotencyKey,
      input,
      signal,
    )
    const parsed = v.parse(PersonalReminderEnvelopeSchema, raw)
    return 'data' in parsed ? parsed.data : parsed
  }

  async function cancelPersonalReminder(
    id: string,
    expectedVersion: number,
    idempotencyKey: string,
    signal?: AbortSignal,
  ): Promise<void> {
    const query = new URLSearchParams({ expectedVersion: String(expectedVersion) })
    await mutateJson<void>(
      'DELETE',
      `/api/v1/calendar/personal-reminders/${encodeURIComponent(id)}?${query.toString()}`,
      idempotencyKey,
      undefined,
      signal,
      true,
    )
  }

  return {
    signal: retired,
    assertCurrent,
    readWorkspaceWindow,
    retrySource,
    listCalendars,
    listCalendarEvents,
    getEvent,
    createEvent,
    updateEvent,
    deleteEvent,
    respondRsvp,
    getFreeBusy,
    listResources,
    listPersonalReminders,
    createPersonalReminder,
    updatePersonalReminder,
    cancelPersonalReminder,
  }
}
