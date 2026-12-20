import * as v from 'valibot'
import { contextSignal, getRuntimeConfigSnapshot } from '~/core/api/clientSingleton'
import { useSessionStore } from '~/stores/session.store'

export type CalendarViewMode = 'month' | 'week' | 'day' | 'agenda'
export type ScheduleSourceKey = 'calendar' | 'tasks' | 'projects'
export type ScheduleLayerState = 'ready' | 'timeout' | 'error' | 'forbidden' | 'unavailable'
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
export const MAX_WINDOW_DAYS = 62
const MAX_WINDOW_MS = MAX_WINDOW_DAYS * 86_400_000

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

  const authenticatedFetch: typeof fetch = async (input, init = {}) => {
    assertCurrent()
    const target = new URL(input instanceof Request ? input.url : String(input), window.location.origin)
    if (target.origin !== origin || !/^\/api\/v1\/(?:calendar\/(?:workspace-window|events)|calendars)$/.test(target.pathname)) {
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

  async function requestJson<T>(path: string, signal?: AbortSignal): Promise<T> {
    const response = await authenticatedFetch(apiUrl(path), { method: 'GET', signal })
    if (!response.ok) {
      const problem = await response.json().catch(() => null)
      assertCurrent()
      const message = !isCalendarDenied(response) && typeof problem?.title === 'string'
        ? problem.title
        : `Не удалось загрузить календарь (${response.status})`
      throw Object.assign(new Error(message), { status: response.status })
    }
    const payload = await response.json() as T
    assertCurrent()
    return payload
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

  return {
    signal: retired,
    assertCurrent,
    readWorkspaceWindow,
    retrySource,
    listCalendars,
    listCalendarEvents,
  }
}
