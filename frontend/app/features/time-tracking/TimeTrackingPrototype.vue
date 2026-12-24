<script lang="ts">
export type TimeViewMode = 'day' | 'week'
export type TimeEntryFilter = 'all' | 'issues' | 'corrected' | 'cancelled'
export type TimeEntryStatus = 'recorded' | 'missed_stop' | 'corrected' | 'cancelled'

export const TIME_PROTOTYPE_BANNER = 'Макет · демо-данные / не меняет реальные задачи'
export const DEMO_ANCHOR_DATE = '2026-12-22'
export const DEMO_MISSED_STOP_REFERENCE_TIME = '2026-12-22T23:59:00'

export interface DemoTaskRef {
  readonly id: string
  readonly code: string
  readonly title: string
  readonly project: string
  readonly route: string
}

export interface TimeCorrectionMeta {
  readonly originalDate: string
  readonly originalEndDate: string
  readonly originalStartMinutes: number
  readonly originalEndMinutes: number | null
  readonly originalDurationMinutes: number | null
  readonly reason: string
  readonly correctedAtLabel: string
}

export interface TimeEntry {
  readonly id: string
  readonly taskId: string
  readonly taskCode: string
  readonly taskTitle: string
  readonly project: string
  readonly taskRoute: string
  readonly date: string
  readonly endDate: string
  readonly startMinutes: number
  readonly endMinutes: number | null
  readonly status: TimeEntryStatus
  readonly note: string
  readonly source: 'seed' | 'manual' | 'timer'
  readonly correction?: TimeCorrectionMeta
  readonly cancellationReason?: string
  readonly previousStatus?: Exclude<TimeEntryStatus, 'cancelled'>
}

export interface DaySegment {
  readonly entryId: string
  readonly date: string
  readonly startMinutes: number
  readonly endMinutes: number
  readonly minutes: number
  readonly rangeLabel: string
  readonly isOvernightPart: boolean
  readonly project: string
}

export interface DaySummaryItem {
  readonly date: string
  readonly weekdayShort: string
  readonly label: string
  readonly totalMinutes: number
  readonly effectiveMinutes: number
  readonly overlapMinutes: number
  readonly entryCount: number
  readonly issueCount: number
  readonly hasOvernight: boolean
  readonly hasMissedStop: boolean
  readonly hasOverlap: boolean
}

export interface ProjectSummaryItem {
  readonly project: string
  readonly totalMinutes: number
  readonly sharePercent: number
  readonly entryCount: number
}

export interface OverlapInfo {
  readonly withIds: string[]
  readonly overlapMinutes: number
}

export interface IntervalPreview {
  readonly valid: boolean
  readonly error: string | null
  readonly date: string
  readonly endDate: string
  readonly startMinutes: number | null
  readonly endMinutes: number | null
  readonly durationMinutes: number
  readonly spansMidnight: boolean
  readonly segments: DaySegment[]
  readonly overlapWithIds: string[]
  readonly overlapMinutes: number
  readonly dayBeforeMinutes: number
  readonly dayAfterMinutes: number
  readonly weekBeforeMinutes: number
  readonly weekAfterMinutes: number
}

export const DEMO_TASKS: readonly DemoTaskRef[] = [
  {
    id: 'task-142',
    code: 'TASK-142',
    title: 'Релиз карточки сделки и проверки полей',
    project: 'CRM-Портал',
    route: '/work/tasks',
  },
  {
    id: 'task-208',
    code: 'TASK-208',
    title: 'Синхронизация фильтров и прав доступа',
    project: 'CRM-Портал',
    route: '/work/tasks',
  },
  {
    id: 'task-315',
    code: 'TASK-315',
    title: 'Адаптивный список задач для телефона',
    project: 'Мобильный клиент',
    route: '/work/tasks',
  },
  {
    id: 'task-118',
    code: 'TASK-118',
    title: 'Офлайн-черновики комментариев в задачах',
    project: 'Мобильный клиент',
    route: '/work/tasks',
  },
  {
    id: 'task-409',
    code: 'TASK-409',
    title: 'Сверка показателей витрины продаж',
    project: 'Аналитика и BI',
    route: '/work/tasks',
  },
] as const

const WEEKDAY_SHORT_RU = ['Вс', 'Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб'] as const
const MONTH_SHORT_RU = [
  'янв',
  'фев',
  'мар',
  'апр',
  'мая',
  'июн',
  'июл',
  'авг',
  'сен',
  'окт',
  'ноя',
  'дек',
] as const

export function parseDateKey(dateKey: string): Date | null {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(dateKey.trim())
  if (!match) return null
  const year = Number(match[1])
  const month = Number(match[2])
  const day = Number(match[3])
  const dt = new Date(Date.UTC(year, month - 1, day))
  if (
    dt.getUTCFullYear() !== year
    || dt.getUTCMonth() !== month - 1
    || dt.getUTCDate() !== day
  ) {
    return null
  }
  return dt
}

export function formatDateKey(dt: Date): string {
  const y = String(dt.getUTCFullYear()).padStart(4, '0')
  const m = String(dt.getUTCMonth() + 1).padStart(2, '0')
  const d = String(dt.getUTCDate()).padStart(2, '0')
  return `${y}-${m}-${d}`
}

export function addDays(dateKey: string, delta: number): string {
  const dt = parseDateKey(dateKey)
  if (!dt) return dateKey
  dt.setUTCDate(dt.getUTCDate() + delta)
  return formatDateKey(dt)
}

export function dayNumberFromKey(dateKey: string): number {
  const dt = parseDateKey(dateKey)
  if (!dt) return 0
  return Math.floor(dt.getTime() / 86_400_000)
}

export function formatDateLabel(dateKey: string): string {
  const dt = parseDateKey(dateKey)
  if (!dt) return dateKey
  const wd = WEEKDAY_SHORT_RU[dt.getUTCDay()] ?? ''
  const day = dt.getUTCDate()
  const mon = MONTH_SHORT_RU[dt.getUTCMonth()] ?? ''
  return `${wd}, ${day}\u00A0${mon}`
}

export function formatShortDay(dateKey: string): string {
  const dt = parseDateKey(dateKey)
  if (!dt) return dateKey
  return `${dt.getUTCDate()}\u00A0${MONTH_SHORT_RU[dt.getUTCMonth()] ?? ''}`
}

export function getWeekdayShort(dateKey: string): string {
  const dt = parseDateKey(dateKey)
  if (!dt) return ''
  return WEEKDAY_SHORT_RU[dt.getUTCDay()] ?? ''
}

export function getWeekDates(anchorDate: string): string[] {
  const dt = parseDateKey(anchorDate) ?? new Date(Date.UTC(2026, 11, 22))
  const isoDay = dt.getUTCDay() === 0 ? 7 : dt.getUTCDay()
  const monday = new Date(dt.getTime())
  monday.setUTCDate(dt.getUTCDate() - (isoDay - 1))
  const days: string[] = []
  for (let i = 0; i < 7; i += 1) {
    const cur = new Date(monday.getTime())
    cur.setUTCDate(monday.getUTCDate() + i)
    days.push(formatDateKey(cur))
  }
  return days
}

export function parseClockTime(value: string): number | null {
  const trimmed = value.trim()
  const match = /^(\d{1,2}):(\d{2})$/.exec(trimmed)
  if (!match) return null
  const hours = Number(match[1])
  const minutes = Number(match[2])
  if (!Number.isInteger(hours) || !Number.isInteger(minutes)) return null
  if (hours < 0 || hours > 23 || minutes < 0 || minutes > 59) return null
  return hours * 60 + minutes
}

export function formatClockTime(minutes: number): string {
  const clamped = ((Math.round(minutes) % 1440) + 1440) % 1440
  const hh = String(Math.floor(clamped / 60)).padStart(2, '0')
  const mm = String(clamped % 60).padStart(2, '0')
  return `${hh}:${mm}`
}

export function formatDuration(minutes: number): string {
  const safe = Math.max(0, Math.round(minutes))
  const hours = Math.floor(safe / 60)
  const mins = safe % 60
  if (hours === 0) return `${mins}\u00A0мин`
  if (mins === 0) return `${hours}\u00A0ч`
  return `${hours}\u00A0ч\u00A0${String(mins).padStart(2, '0')}\u00A0мин`
}

export function formatStopwatch(totalSeconds: number): string {
  const safe = Math.max(0, Math.floor(totalSeconds))
  const hh = String(Math.floor(safe / 3600)).padStart(2, '0')
  const mm = String(Math.floor((safe % 3600) / 60)).padStart(2, '0')
  const ss = String(safe % 60).padStart(2, '0')
  return `${hh}:${mm}:${ss}`
}

export function createInitialDemoEntries(): TimeEntry[] {
  return [
    {
      id: 'te-overnight-1',
      taskId: 'task-142',
      taskCode: 'TASK-142',
      taskTitle: 'Релиз карточки сделки и проверки полей',
      project: 'CRM-Портал',
      taskRoute: '/work/tasks',
      date: '2026-12-21',
      endDate: '2026-12-22',
      startMinutes: 23 * 60 + 10,
      endMinutes: 1 * 60 + 5,
      status: 'recorded',
      note: 'Ночной прогон миграций и проверка границы суток',
      source: 'seed',
    },
    {
      id: 'te-mon-1',
      taskId: 'task-118',
      taskCode: 'TASK-118',
      taskTitle: 'Офлайн-черновики комментариев в задачах',
      project: 'Мобильный клиент',
      taskRoute: '/work/tasks',
      date: '2026-12-21',
      endDate: '2026-12-21',
      startMinutes: 10 * 60,
      endMinutes: 12 * 60 + 30,
      status: 'corrected',
      note: 'Проверка восстановления черновиков после перезагрузки',
      source: 'seed',
      correction: {
        originalDate: '2026-12-21',
        originalEndDate: '2026-12-21',
        originalStartMinutes: 10 * 60,
        originalEndMinutes: 13 * 60 + 15,
        originalDurationMinutes: 195,
        reason: 'Вычтен обеденный перерыв 45 минут',
        correctedAtLabel: '21 дек, 14:10',
      },
    },
    {
      id: 'te-overlap-a',
      taskId: 'task-208',
      taskCode: 'TASK-208',
      taskTitle: 'Синхронизация фильтров и прав доступа',
      project: 'CRM-Портал',
      taskRoute: '/work/tasks',
      date: '2026-12-22',
      endDate: '2026-12-22',
      startMinutes: 9 * 60 + 30,
      endMinutes: 11 * 60 + 15,
      status: 'recorded',
      note: 'Созвон по ролевой модели и фильтрам',
      source: 'seed',
    },
    {
      id: 'te-overlap-b',
      taskId: 'task-315',
      taskCode: 'TASK-315',
      taskTitle: 'Адаптивный список задач для телефона',
      project: 'Мобильный клиент',
      taskRoute: '/work/tasks',
      date: '2026-12-22',
      endDate: '2026-12-22',
      startMinutes: 10 * 60 + 45,
      endMinutes: 12 * 60,
      status: 'recorded',
      note: 'Параллельно правилась вёрстка карточек (пересечение 30 мин)',
      source: 'seed',
    },
    {
      id: 'te-missed-1',
      taskId: 'task-409',
      taskCode: 'TASK-409',
      taskTitle: 'Сверка показателей витрины продаж',
      project: 'Аналитика и BI',
      taskRoute: '/work/tasks',
      date: '2026-12-22',
      endDate: '2026-12-22',
      startMinutes: 14 * 60,
      endMinutes: null,
      status: 'missed_stop',
      note: 'Запуск без остановки — требуется указать фактическое завершение',
      source: 'seed',
    },
    {
      id: 'te-wed-1',
      taskId: 'task-208',
      taskCode: 'TASK-208',
      taskTitle: 'Синхронизация фильтров и прав доступа',
      project: 'CRM-Портал',
      taskRoute: '/work/tasks',
      date: '2026-12-23',
      endDate: '2026-12-23',
      startMinutes: 9 * 60,
      endMinutes: 11 * 60 + 30,
      status: 'recorded',
      note: 'Подготовка сценариев приёмки',
      source: 'seed',
    },
    {
      id: 'te-wed-2',
      taskId: 'task-409',
      taskCode: 'TASK-409',
      taskTitle: 'Сверка показателей витрины продаж',
      project: 'Аналитика и BI',
      taskRoute: '/work/tasks',
      date: '2026-12-23',
      endDate: '2026-12-23',
      startMinutes: 13 * 60,
      endMinutes: 14 * 60 + 45,
      status: 'recorded',
      note: 'Сверка формулы маржи и дельты',
      source: 'seed',
    },
    {
      id: 'te-thu-1',
      taskId: 'task-315',
      taskCode: 'TASK-315',
      taskTitle: 'Адаптивный список задач для телефона',
      project: 'Мобильный клиент',
      taskRoute: '/work/tasks',
      date: '2026-12-24',
      endDate: '2026-12-24',
      startMinutes: 10 * 60,
      endMinutes: 12 * 60,
      status: 'recorded',
      note: 'Проверка touch-целей и компактных карточек',
      source: 'seed',
    },
    {
      id: 'te-fri-1',
      taskId: 'task-142',
      taskCode: 'TASK-142',
      taskTitle: 'Релиз карточки сделки и проверки полей',
      project: 'CRM-Портал',
      taskRoute: '/work/tasks',
      date: '2026-12-25',
      endDate: '2026-12-25',
      startMinutes: 9 * 60 + 30,
      endMinutes: 11 * 60,
      status: 'cancelled',
      note: 'Ошибочный дубликат записи',
      source: 'seed',
      cancellationReason: 'Дубликат существующего интервала',
      previousStatus: 'recorded',
    },
  ]
}

export function getEntryBounds(entry: Pick<TimeEntry, 'date' | 'endDate' | 'startMinutes' | 'endMinutes'>): {
  startAbs: number
  endAbs: number | null
} {
  const startAbs = dayNumberFromKey(entry.date) * 1440 + entry.startMinutes
  if (entry.endMinutes === null) {
    return { startAbs, endAbs: null }
  }
  const endAbs = dayNumberFromKey(entry.endDate) * 1440 + entry.endMinutes
  return { startAbs, endAbs }
}

export function isOvernightEntry(entry: Pick<TimeEntry, 'date' | 'endDate' | 'startMinutes' | 'endMinutes'>): boolean {
  if (entry.endMinutes === null) return false
  return entry.endDate > entry.date
}

export function computeEntryDuration(entry: Pick<TimeEntry, 'date' | 'endDate' | 'startMinutes' | 'endMinutes' | 'status'>): number | null {
  if (entry.status === 'missed_stop' || entry.endMinutes === null) return null
  const { startAbs, endAbs } = getEntryBounds(entry)
  if (endAbs === null || endAbs <= startAbs) return 0
  return endAbs - startAbs
}

export function splitEntryByDay(entry: TimeEntry): DaySegment[] {
  if (entry.status === 'cancelled' || entry.status === 'missed_stop' || entry.endMinutes === null) {
    return []
  }
  const { startAbs, endAbs } = getEntryBounds(entry)
  if (endAbs === null || endAbs <= startAbs) return []

  const spansMidnight = entry.endDate > entry.date
  const segments: DaySegment[] = []
  let cursor = startAbs
  while (cursor < endAbs) {
    const dayIdx = Math.floor(cursor / 1440)
    const dayEnd = (dayIdx + 1) * 1440
    const segmentEnd = Math.min(endAbs, dayEnd)
    const startMin = cursor - dayIdx * 1440
    const endMin = segmentEnd - dayIdx * 1440
    const dt = new Date(dayIdx * 86_400_000)
    const dateKey = formatDateKey(dt)
    const rangeLabel = endMin === 1440
      ? `${formatClockTime(startMin)}–24:00`
      : `${formatClockTime(startMin)}–${formatClockTime(endMin)}`
    segments.push({
      entryId: entry.id,
      date: dateKey,
      startMinutes: startMin,
      endMinutes: endMin,
      minutes: segmentEnd - cursor,
      rangeLabel,
      isOvernightPart: spansMidnight,
      project: entry.project,
    })
    cursor = segmentEnd
  }
  return segments
}

export function formatEntryRange(entry: Pick<TimeEntry, 'date' | 'endDate' | 'startMinutes' | 'endMinutes' | 'status'>): string {
  const startLabel = formatClockTime(entry.startMinutes)
  if (entry.status === 'missed_stop' || entry.endMinutes === null) {
    return `${startLabel}–? (не остановлен)`
  }
  const endLabel = formatClockTime(entry.endMinutes)
  if (entry.endDate > entry.date) {
    return `${startLabel}–${endLabel} (+1 дн.)`
  }
  return `${startLabel}–${endLabel}`
}

export function computeMissedStopElapsedLabel(entry: TimeEntry): string {
  const refDate = DEMO_MISSED_STOP_REFERENCE_TIME.slice(0, 10)
  const refClock = parseClockTime(DEMO_MISSED_STOP_REFERENCE_TIME.slice(11, 16)) ?? 0
  const startAbs = dayNumberFromKey(entry.date) * 1440 + entry.startMinutes
  const refAbs = dayNumberFromKey(refDate) * 1440 + refClock
  const diff = Math.max(0, refAbs - startAbs)
  return formatDuration(diff)
}

export function detectOverlaps(entries: readonly TimeEntry[]): Map<string, OverlapInfo> {
  const map = new Map<string, OverlapInfo>()
  const active = entries
    .filter((e) => e.status !== 'cancelled' && e.status !== 'missed_stop' && e.endMinutes !== null)
    .map((e) => ({ entry: e, bounds: getEntryBounds(e) }))
    .filter((item): item is { entry: TimeEntry; bounds: { startAbs: number; endAbs: number } } =>
      item.bounds.endAbs !== null && item.bounds.endAbs > item.bounds.startAbs,
    )

  for (let i = 0; i < active.length; i += 1) {
    for (let j = i + 1; j < active.length; j += 1) {
      const a = active[i]!
      const b = active[j]!
      const overlapStart = Math.max(a.bounds.startAbs, b.bounds.startAbs)
      const overlapEnd = Math.min(a.bounds.endAbs, b.bounds.endAbs)
      if (overlapEnd > overlapStart) {
        const diff = overlapEnd - overlapStart
        const prevA = map.get(a.entry.id) ?? { withIds: [], overlapMinutes: 0 }
        map.set(a.entry.id, { withIds: [...prevA.withIds, b.entry.id], overlapMinutes: prevA.overlapMinutes + diff })

        const prevB = map.get(b.entry.id) ?? { withIds: [], overlapMinutes: 0 }
        map.set(b.entry.id, { withIds: [...prevB.withIds, a.entry.id], overlapMinutes: prevB.overlapMinutes + diff })
      }
    }
  }
  return map
}

function mergeSegmentIntervals(segments: readonly DaySegment[]): number {
  if (segments.length === 0) return 0
  const sorted = [...segments].sort((a, b) => a.startMinutes - b.startMinutes)
  let total = 0
  let curStart = sorted[0]!.startMinutes
  let curEnd = sorted[0]!.endMinutes
  for (let i = 1; i < sorted.length; i += 1) {
    const seg = sorted[i]!
    if (seg.startMinutes <= curEnd) {
      curEnd = Math.max(curEnd, seg.endMinutes)
    } else {
      total += curEnd - curStart
      curStart = seg.startMinutes
      curEnd = seg.endMinutes
    }
  }
  total += curEnd - curStart
  return total
}

export function computePeriodSummary(entries: readonly TimeEntry[], weekDates: readonly string[]): {
  days: DaySummaryItem[]
  weekTotalMinutes: number
  weekEffectiveMinutes: number
  weekOverlapMinutes: number
  projects: ProjectSummaryItem[]
  overlapEntryCount: number
  overnightEntryCount: number
  missedStopCount: number
  cancelledCount: number
  confirmedCount: number
} {
  const weekSet = new Set(weekDates)
  const overlaps = detectOverlaps(entries)
  const segmentsByDate = new Map<string, DaySegment[]>()
  const projectMap = new Map<string, { minutes: number; entryIds: Set<string> }>()

  for (const date of weekDates) {
    segmentsByDate.set(date, [])
  }

  for (const entry of entries) {
    const segments = splitEntryByDay(entry)
    for (const seg of segments) {
      if (!weekSet.has(seg.date)) continue
      const list = segmentsByDate.get(seg.date)
      if (list) list.push(seg)
      const proj = projectMap.get(seg.project) ?? { minutes: 0, entryIds: new Set<string>() }
      proj.minutes += seg.minutes
      proj.entryIds.add(entry.id)
      projectMap.set(seg.project, proj)
    }
  }

  const days: DaySummaryItem[] = weekDates.map((date) => {
    const daySegments = segmentsByDate.get(date) ?? []
    const totalMinutes = daySegments.reduce((acc, s) => acc + s.minutes, 0)
    const effectiveMinutes = mergeSegmentIntervals(daySegments)
    const overlapMinutes = Math.max(0, totalMinutes - effectiveMinutes)
    const entriesTouchingDay = entries.filter((e) => {
      if (e.status === 'cancelled') return false
      if (e.status === 'missed_stop') return e.date === date
      return splitEntryByDay(e).some((s) => s.date === date)
    })
    const hasOvernight = entriesTouchingDay.some((e) => isOvernightEntry(e))
    const hasMissedStop = entriesTouchingDay.some((e) => e.status === 'missed_stop')
    const hasOverlap = entriesTouchingDay.some((e) => overlaps.has(e.id))
    const issueCount = entriesTouchingDay.filter(
      (e) => e.status === 'missed_stop' || isOvernightEntry(e) || overlaps.has(e.id),
    ).length
    return {
      date,
      weekdayShort: getWeekdayShort(date),
      label: formatShortDay(date),
      totalMinutes,
      effectiveMinutes,
      overlapMinutes,
      entryCount: entriesTouchingDay.length,
      issueCount,
      hasOvernight,
      hasMissedStop,
      hasOverlap,
    }
  })

  const weekTotalMinutes = days.reduce((acc, d) => acc + d.totalMinutes, 0)
  const weekEffectiveMinutes = days.reduce((acc, d) => acc + d.effectiveMinutes, 0)
  const weekOverlapMinutes = days.reduce((acc, d) => acc + d.overlapMinutes, 0)

  const projects: ProjectSummaryItem[] = [...projectMap.entries()]
    .map(([project, info]) => ({
      project,
      totalMinutes: info.minutes,
      sharePercent: weekTotalMinutes > 0 ? Math.round((info.minutes / weekTotalMinutes) * 100) : 0,
      entryCount: info.entryIds.size,
    }))
    .sort((a, b) => b.totalMinutes - a.totalMinutes)

  const weekEntries = entries.filter((e) => {
    if (e.date && weekSet.has(e.date)) return true
    if (e.endDate && weekSet.has(e.endDate)) return true
    return false
  })

  return {
    days,
    weekTotalMinutes,
    weekEffectiveMinutes,
    weekOverlapMinutes,
    projects,
    overlapEntryCount: weekEntries.filter((e) => e.status !== 'cancelled' && overlaps.has(e.id)).length,
    overnightEntryCount: weekEntries.filter((e) => e.status !== 'cancelled' && isOvernightEntry(e)).length,
    missedStopCount: weekEntries.filter((e) => e.status === 'missed_stop').length,
    cancelledCount: weekEntries.filter((e) => e.status === 'cancelled').length,
    confirmedCount: weekEntries.filter((e) => e.status === 'recorded' || e.status === 'corrected').length,
  }
}

export function buildIntervalPreview(params: {
  entries: readonly TimeEntry[]
  weekDates: readonly string[]
  date: string
  startTime: string
  endTime: string
  crossesMidnight: boolean
  excludeEntryId?: string
}): IntervalPreview {
  const baselineEntries = params.excludeEntryId
    ? params.entries.filter((e) => e.id !== params.excludeEntryId)
    : params.entries
  const beforeSummary = computePeriodSummary(baselineEntries, params.weekDates)
  const dayBefore = beforeSummary.days.find((d) => d.date === params.date)?.totalMinutes ?? 0

  const startMinutes = parseClockTime(params.startTime)
  const endMinutes = parseClockTime(params.endTime)
  if (!parseDateKey(params.date) || startMinutes === null || endMinutes === null) {
    return {
      valid: false,
      error: 'Укажите дату и корректное время начала и окончания (ЧЧ:ММ).',
      date: params.date,
      endDate: params.date,
      startMinutes,
      endMinutes,
      durationMinutes: 0,
      spansMidnight: false,
      segments: [],
      overlapWithIds: [],
      overlapMinutes: 0,
      dayBeforeMinutes: dayBefore,
      dayAfterMinutes: dayBefore,
      weekBeforeMinutes: beforeSummary.weekTotalMinutes,
      weekAfterMinutes: beforeSummary.weekTotalMinutes,
    }
  }

  const autoOvernight = endMinutes < startMinutes
  const spansMidnight = params.crossesMidnight || autoOvernight
  const endDate = spansMidnight ? addDays(params.date, 1) : params.date

  if (!spansMidnight && endMinutes === startMinutes) {
    return {
      valid: false,
      error: 'Начало и окончание совпадают. Для 24 часов включите переход через полночь.',
      date: params.date,
      endDate,
      startMinutes,
      endMinutes,
      durationMinutes: 0,
      spansMidnight: false,
      segments: [],
      overlapWithIds: [],
      overlapMinutes: 0,
      dayBeforeMinutes: dayBefore,
      dayAfterMinutes: dayBefore,
      weekBeforeMinutes: beforeSummary.weekTotalMinutes,
      weekAfterMinutes: beforeSummary.weekTotalMinutes,
    }
  }

  const candidate: TimeEntry = {
    id: '__preview__',
    taskId: '',
    taskCode: '',
    taskTitle: '',
    project: '__preview__',
    taskRoute: '/work/tasks',
    date: params.date,
    endDate,
    startMinutes,
    endMinutes,
    status: 'recorded',
    note: '',
    source: 'manual',
  }

  const durationMinutes = computeEntryDuration(candidate) ?? 0
  if (durationMinutes <= 0 || durationMinutes > 24 * 60) {
    return {
      valid: false,
      error: 'Длительность одного интервала должна быть от 1 минуты до 24 часов.',
      date: params.date,
      endDate,
      startMinutes,
      endMinutes,
      durationMinutes,
      spansMidnight,
      segments: [],
      overlapWithIds: [],
      overlapMinutes: 0,
      dayBeforeMinutes: dayBefore,
      dayAfterMinutes: dayBefore,
      weekBeforeMinutes: beforeSummary.weekTotalMinutes,
      weekAfterMinutes: beforeSummary.weekTotalMinutes,
    }
  }

  const segments = splitEntryByDay(candidate)
  const simulated = [...baselineEntries, candidate]
  const overlaps = detectOverlaps(simulated)
  const candidateOverlap = overlaps.get('__preview__')
  const afterSummary = computePeriodSummary(simulated, params.weekDates)
  const dayAfter = afterSummary.days.find((d) => d.date === params.date)?.totalMinutes ?? dayBefore

  return {
    valid: true,
    error: null,
    date: params.date,
    endDate,
    startMinutes,
    endMinutes,
    durationMinutes,
    spansMidnight,
    segments,
    overlapWithIds: candidateOverlap?.withIds ?? [],
    overlapMinutes: candidateOverlap?.overlapMinutes ?? 0,
    dayBeforeMinutes: dayBefore,
    dayAfterMinutes: dayAfter,
    weekBeforeMinutes: beforeSummary.weekTotalMinutes,
    weekAfterMinutes: afterSummary.weekTotalMinutes,
  }
}

export function statusLabel(status: TimeEntryStatus): string {
  if (status === 'recorded') return 'Зафиксировано'
  if (status === 'missed_stop') return 'Пропущена остановка'
  if (status === 'corrected') return 'Исправлено'
  return 'Отменено'
}
</script>

<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue'
import { FxAlert } from '~/components/ui'
import FxButton from '~/components/ui/FxButton.vue'
import FxPageHeader from '~/components/ui/FxPageHeader.vue'
import { FxTag } from '~/components/ui/controls'

const props = withDefaults(
  defineProps<{
    initialView?: TimeViewMode
    initialDate?: string
  }>(),
  {
    initialView: 'week',
    initialDate: DEMO_ANCHOR_DATE,
  },
)

const viewMode = ref<TimeViewMode>(props.initialView)
const selectedDate = ref<string>(props.initialDate)
const entryFilter = ref<TimeEntryFilter>('all')
const entries = ref<TimeEntry[]>(createInitialDemoEntries())
const localSeq = ref(1)
const notice = ref<{ type: 'info' | 'success' | 'warning'; text: string } | null>(null)

// Local-only demo stopwatch (does NOT start automatically or call any API)
const timerTaskId = ref<string>(DEMO_TASKS[0]!.id)
const timerNote = ref('')
const timerRunning = ref(false)
const timerSeconds = ref(0)
let timerHandle: ReturnType<typeof setInterval> | null = null

// Manual entry form state (works without drag-and-drop on mobile & desktop)
const manualTaskId = ref<string>(DEMO_TASKS[1]!.id)
const manualDate = ref<string>(props.initialDate)
const manualStart = ref('15:00')
const manualEnd = ref('16:30')
const manualOvernight = ref(false)
const manualNote = ref('')

// Local correction / edit panel state
const editingEntryId = ref<string | null>(null)
const editDate = ref('')
const editStart = ref('')
const editEnd = ref('')
const editOvernight = ref(false)
const editNote = ref('')
const editReason = ref('')
const editError = ref<string | null>(null)

// Local cancel confirmation state
const cancellingEntryId = ref<string | null>(null)
const cancelReason = ref('')

const weekDates = computed(() => getWeekDates(selectedDate.value))
const overlaps = computed(() => detectOverlaps(entries.value))
const summary = computed(() => computePeriodSummary(entries.value, weekDates.value))

const selectedDaySummary = computed<DaySummaryItem>(
  () =>
    summary.value.days.find((d) => d.date === selectedDate.value) ?? {
      date: selectedDate.value,
      weekdayShort: getWeekdayShort(selectedDate.value),
      label: formatShortDay(selectedDate.value),
      totalMinutes: 0,
      effectiveMinutes: 0,
      overlapMinutes: 0,
      entryCount: 0,
      issueCount: 0,
      hasOvernight: false,
      hasMissedStop: false,
      hasOverlap: false,
    },
)

const missedStopEntry = computed(() => entries.value.find((e) => e.status === 'missed_stop') ?? null)

const maxDayMinutes = computed(() =>
  Math.max(120, ...summary.value.days.map((d) => d.totalMinutes)),
)

const weekRangeLabel = computed(() => {
  const first = weekDates.value[0]
  const last = weekDates.value[6]
  if (!first || !last) return ''
  return `${formatShortDay(first)} — ${formatShortDay(last)}`
})

const manualPreview = computed(() =>
  buildIntervalPreview({
    entries: entries.value,
    weekDates: weekDates.value,
    date: manualDate.value,
    startTime: manualStart.value,
    endTime: manualEnd.value,
    crossesMidnight: manualOvernight.value,
  }),
)

const editingEntry = computed(
  () => entries.value.find((e) => e.id === editingEntryId.value) ?? null,
)

const editPreview = computed(() => {
  if (!editingEntry.value) return null
  return buildIntervalPreview({
    entries: entries.value,
    weekDates: weekDates.value,
    date: editDate.value,
    startTime: editStart.value,
    endTime: editEnd.value,
    crossesMidnight: editOvernight.value,
    excludeEntryId: editingEntry.value.id,
  })
})

const taskById = (id: string): DemoTaskRef =>
  DEMO_TASKS.find((t) => t.id === id) ?? DEMO_TASKS[0]!

function entryHasIssue(entry: TimeEntry): boolean {
  if (entry.status === 'cancelled') return false
  return entry.status === 'missed_stop' || isOvernightEntry(entry) || overlaps.value.has(entry.id)
}

function entryMatchesDate(entry: TimeEntry, date: string): boolean {
  if (entry.date === date || entry.endDate === date) return true
  return false
}

const visibleEntries = computed(() => {
  const weekSet = new Set(weekDates.value)
  const scoped = entries.value.filter((entry) => {
    if (viewMode.value === 'day') {
      return entryMatchesDate(entry, selectedDate.value)
    }
    return weekSet.has(entry.date) || weekSet.has(entry.endDate)
  })

  const filtered = scoped.filter((entry) => {
    if (entryFilter.value === 'issues') return entryHasIssue(entry)
    if (entryFilter.value === 'corrected') return entry.status === 'corrected'
    if (entryFilter.value === 'cancelled') return entry.status === 'cancelled'
    return true
  })

  return [...filtered].sort((a, b) => {
    const aAbs = dayNumberFromKey(a.date) * 1440 + a.startMinutes
    const bAbs = dayNumberFromKey(b.date) * 1440 + b.startMinutes
    return aAbs - bAbs
  })
})

function setNotice(type: 'info' | 'success' | 'warning', text: string) {
  notice.value = { type, text }
}

function stopTimerInterval() {
  if (timerHandle !== null) {
    clearInterval(timerHandle)
    timerHandle = null
  }
  timerRunning.value = false
}

function startDemoTimer() {
  if (timerRunning.value) return
  timerRunning.value = true
  timerHandle = setInterval(() => {
    timerSeconds.value += 1
  }, 1000)
  setNotice('info', 'Запущен локальный демо-таймер. Реальный учёт времени не запускается.')
}

function pauseDemoTimer() {
  stopTimerInterval()
  setNotice('info', 'Демо-таймер поставлен на паузу локально.')
}

function resetDemoTimer() {
  stopTimerInterval()
  timerSeconds.value = 0
  timerNote.value = ''
  setNotice('info', 'Демо-таймер сброшен.')
}

function commitDemoTimerToLog() {
  stopTimerInterval()
  const task = taskById(timerTaskId.value)
  const minutes = Math.max(1, Math.round(timerSeconds.value / 60))
  const startMinutes = 16 * 60 + 30
  const endAbs = startMinutes + minutes
  const crossesMidnight = endAbs >= 1440
  const endMinutes = endAbs % 1440
  const id = `te-local-${localSeq.value++}`
  entries.value = [
    ...entries.value,
    {
      id,
      taskId: task.id,
      taskCode: task.code,
      taskTitle: task.title,
      project: task.project,
      taskRoute: task.route,
      date: selectedDate.value,
      endDate: crossesMidnight ? addDays(selectedDate.value, 1) : selectedDate.value,
      startMinutes,
      endMinutes,
      status: 'recorded',
      note: timerNote.value.trim() || 'Сохранено из локального демо-таймера',
      source: 'timer',
    },
  ]
  timerSeconds.value = 0
  timerNote.value = ''
  setNotice(
    'success',
    `Интервал ${formatDuration(minutes)} добавлен локально в макет (${task.code}). Реальные задачи не изменены.`,
  )
}

function selectDay(date: string) {
  selectedDate.value = date
  manualDate.value = date
}

function shiftDate(deltaDays: number) {
  const step = viewMode.value === 'week' ? deltaDays * 7 : deltaDays
  const next = addDays(selectedDate.value, step)
  selectedDate.value = next
  manualDate.value = next
}

function resetDemoScenario() {
  stopTimerInterval()
  timerSeconds.value = 0
  timerNote.value = ''
  entries.value = createInitialDemoEntries()
  selectedDate.value = DEMO_ANCHOR_DATE
  manualDate.value = DEMO_ANCHOR_DATE
  entryFilter.value = 'all'
  editingEntryId.value = null
  cancellingEntryId.value = null
  setNotice('info', 'Демо-данные восстановлены локально.')
}

function submitManualEntry() {
  const preview = manualPreview.value
  if (!preview.valid || preview.startMinutes === null || preview.endMinutes === null) {
    setNotice('warning', preview.error ?? 'Проверьте введённый интервал.')
    return
  }
  const task = taskById(manualTaskId.value)
  const id = `te-local-${localSeq.value++}`
  entries.value = [
    ...entries.value,
    {
      id,
      taskId: task.id,
      taskCode: task.code,
      taskTitle: task.title,
      project: task.project,
      taskRoute: task.route,
      date: preview.date,
      endDate: preview.endDate,
      startMinutes: preview.startMinutes,
      endMinutes: preview.endMinutes,
      status: 'recorded',
      note: manualNote.value.trim() || 'Ручной ввод в макете',
      source: 'manual',
    },
  ]
  manualNote.value = ''
  manualOvernight.value = false
  if (preview.overlapWithIds.length > 0) {
    setNotice(
      'warning',
      `Добавлено локально с пересечением (${formatDuration(preview.overlapMinutes)}). Реальные задачи не изменены.`,
    )
  } else {
    setNotice(
      'success',
      `Добавлен локальный интервал ${formatDuration(preview.durationMinutes)} по ${task.code}. Реальные задачи не изменены.`,
    )
  }
}

function openEdit(entry: TimeEntry) {
  cancellingEntryId.value = null
  editingEntryId.value = entry.id
  editDate.value = entry.date
  editStart.value = formatClockTime(entry.startMinutes)
  editEnd.value = entry.endMinutes !== null ? formatClockTime(entry.endMinutes) : '18:00'
  editOvernight.value = isOvernightEntry(entry)
  editNote.value = entry.note
  editReason.value = entry.status === 'missed_stop' ? 'Закрытие пропущенной остановки' : ''
  editError.value = null
}

function closeEdit() {
  editingEntryId.value = null
  editError.value = null
}

function saveEdit() {
  const target = editingEntry.value
  const preview = editPreview.value
  if (!target || !preview) return
  if (!preview.valid || preview.startMinutes === null || preview.endMinutes === null) {
    editError.value = preview.error ?? 'Проверьте корректность интервала.'
    return
  }
  const reason = editReason.value.trim()
  if (!reason) {
    editError.value = 'Укажите причину локальной корректировки.'
    return
  }

  const originalDuration = computeEntryDuration(target)
  entries.value = entries.value.map((item) => {
    if (item.id !== target.id) return item
    return {
      ...item,
      date: preview.date,
      endDate: preview.endDate,
      startMinutes: preview.startMinutes!,
      endMinutes: preview.endMinutes!,
      status: 'corrected',
      note: editNote.value.trim() || item.note,
      correction: {
        originalDate: target.correction?.originalDate ?? target.date,
        originalEndDate: target.correction?.originalEndDate ?? target.endDate,
        originalStartMinutes: target.correction?.originalStartMinutes ?? target.startMinutes,
        originalEndMinutes: target.correction?.originalEndMinutes ?? target.endMinutes,
        originalDurationMinutes: target.correction?.originalDurationMinutes ?? originalDuration,
        reason,
        correctedAtLabel: 'локально (макет)',
      },
    }
  })
  editingEntryId.value = null
  editError.value = null
  setNotice(
    'success',
    `Запись ${target.taskCode} исправлена локально (${formatDuration(preview.durationMinutes)}). Реальные задачи не изменены.`,
  )
}

function openCancel(entry: TimeEntry) {
  editingEntryId.value = null
  cancellingEntryId.value = entry.id
  cancelReason.value = 'Ошибочная запись (отмена в макете)'
}

function confirmCancel(entry: TimeEntry) {
  const reason = cancelReason.value.trim() || 'Отменено пользователем в макете'
  entries.value = entries.value.map((item) => {
    if (item.id !== entry.id) return item
    return {
      ...item,
      previousStatus: item.status === 'cancelled' ? item.previousStatus ?? 'recorded' : item.status,
      status: 'cancelled',
      cancellationReason: reason,
    }
  })
  cancellingEntryId.value = null
  setNotice('info', `Запись ${entry.taskCode} отменена локально и исключена из итога.`)
}

function restoreEntry(entry: TimeEntry) {
  entries.value = entries.value.map((item) => {
    if (item.id !== entry.id) return item
    return {
      ...item,
      status: item.previousStatus ?? 'recorded',
      cancellationReason: undefined,
    }
  })
  setNotice('success', `Запись ${entry.taskCode} восстановлена локально.`)
}

function statusTagType(status: TimeEntryStatus): 'success' | 'warning' | 'info' | 'default' {
  if (status === 'recorded') return 'success'
  if (status === 'missed_stop') return 'warning'
  if (status === 'corrected') return 'info'
  return 'default'
}

onBeforeUnmount(() => {
  stopTimerInterval()
})
</script>

<template>
  <section class="tt-page" data-testid="time-tracking-prototype">
    <FxPageHeader
      eyebrow="Макет · UI-67"
      title="Учёт времени"
      description="Личный журнал интервалов с привязкой к задачам, проверкой пересечений, границы суток и пропущенной остановки."
    >
      <template #actions>
        <div class="tt-header-actions">
          <div class="tt-segmented" role="tablist" aria-label="Режим просмотра">
            <button
              type="button"
              role="tab"
              :aria-selected="viewMode === 'day'"
              :class="['tt-segmented__btn', { 'is-active': viewMode === 'day' }]"
              data-testid="time-view-day"
              @click="viewMode = 'day'"
            >
              День
            </button>
            <button
              type="button"
              role="tab"
              :aria-selected="viewMode === 'week'"
              :class="['tt-segmented__btn', { 'is-active': viewMode === 'week' }]"
              data-testid="time-view-week"
              @click="viewMode = 'week'"
            >
              Неделя
            </button>
          </div>
          <FxButton size="small" secondary data-testid="time-reset-demo" @click="resetDemoScenario">
            Сбросить демо
          </FxButton>
        </div>
      </template>
    </FxPageHeader>

    <FxAlert type="warning" data-testid="time-prototype-banner">
      <div class="tt-banner">
        <strong class="tt-banner__title">{{ TIME_PROTOTYPE_BANNER }}</strong>
        <span class="tt-banner__meta">
          Фактический учёт времени не запускается. Все таймеры, добавления, правки и отмены живут только в памяти страницы.
        </span>
        <span class="tt-net-badge" data-testid="time-network-badge">0 API-запросов</span>
      </div>
    </FxAlert>

    <FxAlert
      v-if="notice"
      :type="notice.type"
      closable
      data-testid="time-notice"
      @close="notice = null"
    >
      {{ notice.text }}
    </FxAlert>

    <!-- Period navigation & summary KPIs -->
    <div class="tt-kpi-grid" data-testid="time-kpi-grid">
      <div class="tt-kpi">
        <span class="tt-kpi__label">Итого за {{ formatShortDay(selectedDate) }}</span>
        <strong class="tt-kpi__value" data-testid="time-day-total">
          {{ formatDuration(selectedDaySummary.totalMinutes) }}
        </strong>
        <span v-if="selectedDaySummary.overlapMinutes > 0" class="tt-kpi__hint is-warn">
          Из них пересечение: {{ formatDuration(selectedDaySummary.overlapMinutes) }}
          (без дублей: {{ formatDuration(selectedDaySummary.effectiveMinutes) }})
        </span>
        <span v-else class="tt-kpi__hint">
          Подтверждено интервалов: {{ selectedDaySummary.entryCount }}
        </span>
      </div>

      <div class="tt-kpi">
        <span class="tt-kpi__label">Итого за неделю ({{ weekRangeLabel }})</span>
        <strong class="tt-kpi__value" data-testid="time-week-total">
          {{ formatDuration(summary.weekTotalMinutes) }}
        </strong>
        <span class="tt-kpi__hint">
          Без дублей: {{ formatDuration(summary.weekEffectiveMinutes) }}
        </span>
      </div>

      <div class="tt-kpi">
        <span class="tt-kpi__label">Проблемные интервалы</span>
        <strong class="tt-kpi__value" data-testid="time-issues-count">
          {{ summary.overlapEntryCount + summary.missedStopCount }}
        </strong>
        <span class="tt-kpi__hint">
          Пересечений: {{ summary.overlapEntryCount }} · Пропущена остановка: {{ summary.missedStopCount }}
        </span>
      </div>

      <div class="tt-kpi">
        <span class="tt-kpi__label">Граница суток</span>
        <strong class="tt-kpi__value" data-testid="time-overnight-count">
          {{ summary.overnightEntryCount }}
        </strong>
        <span class="tt-kpi__hint">
          Разбивается по дням автоматически для сверки итога
        </span>
      </div>
    </div>

    <!-- Top controls: Active demo timer (pinned first on mobile) + Manual entry -->
    <div class="tt-top-grid">
      <div class="tt-card tt-timer-card" data-testid="time-timer-card">
        <div class="tt-card__head">
          <div>
            <h2>Текущий интервал · демо-таймер</h2>
            <p class="tt-muted">Локальный секундомер без запуска реального учёта</p>
          </div>
          <FxTag :type="timerRunning ? 'success' : 'default'" size="small">
            {{ timerRunning ? 'Идёт локально' : 'Остановлен' }}
          </FxTag>
        </div>

        <div class="tt-timer-display" data-testid="time-timer-display">
          {{ formatStopwatch(timerSeconds) }}
        </div>

        <div class="tt-field-grid">
          <label class="tt-field">
            <span>Задача</span>
            <select v-model="timerTaskId" data-testid="time-timer-task">
              <option v-for="task in DEMO_TASKS" :key="task.id" :value="task.id">
                {{ task.code }} · {{ task.title }}
              </option>
            </select>
          </label>
          <label class="tt-field">
            <span>Комментарий</span>
            <input
              v-model="timerNote"
              type="text"
              placeholder="Чем занимаетесь сейчас..."
              data-testid="time-timer-note"
            />
          </label>
        </div>

        <div class="tt-actions-row">
          <FxButton
            v-if="!timerRunning"
            type="primary"
            size="small"
            data-testid="time-timer-start"
            @click="startDemoTimer"
          >
            Запустить демо-таймер
          </FxButton>
          <FxButton
            v-else
            type="warning"
            size="small"
            data-testid="time-timer-pause"
            @click="pauseDemoTimer"
          >
            Пауза
          </FxButton>
          <FxButton
            size="small"
            secondary
            :disabled="timerSeconds === 0 && !timerRunning"
            data-testid="time-timer-save"
            @click="commitDemoTimerToLog"
          >
            Сохранить в макет
          </FxButton>
          <FxButton
            size="small"
            quaternary
            :disabled="timerSeconds === 0 && !timerRunning"
            data-testid="time-timer-reset"
            @click="resetDemoTimer"
          >
            Сбросить
          </FxButton>
        </div>

        <div v-if="missedStopEntry" class="tt-inline-warn" data-testid="time-missed-stop-banner">
          <div>
            <strong>Пропущена остановка:</strong>
            {{ missedStopEntry.taskCode }} с {{ formatClockTime(missedStopEntry.startMinutes) }}
            ({{ formatShortDay(missedStopEntry.date) }}, открыт уже ~{{ computeMissedStopElapsedLabel(missedStopEntry) }})
          </div>
          <FxButton
            size="small"
            type="warning"
            secondary
            data-testid="time-fix-missed-stop"
            @click="openEdit(missedStopEntry)"
          >
            Закрыть с причиной
          </FxButton>
        </div>
      </div>

      <form class="tt-card" data-testid="time-manual-form" @submit.prevent="submitManualEntry">
        <div class="tt-card__head">
          <div>
            <h2>Ручной ввод времени</h2>
            <p class="tt-muted">Без перетаскивания · удобно с телефона и клавиатуры</p>
          </div>
          <FxTag type="info" size="small">Предпросмотр</FxTag>
        </div>

        <div class="tt-field-grid">
          <label class="tt-field tt-field--full">
            <span>Задача</span>
            <select v-model="manualTaskId" data-testid="time-manual-task">
              <option v-for="task in DEMO_TASKS" :key="task.id" :value="task.id">
                {{ task.code }} · {{ task.title }} ({{ task.project }})
              </option>
            </select>
          </label>

          <label class="tt-field">
            <span>Дата начала</span>
            <input v-model="manualDate" type="date" data-testid="time-manual-date" />
          </label>

          <label class="tt-field">
            <span>Начало</span>
            <input v-model="manualStart" type="time" data-testid="time-manual-start" />
          </label>

          <label class="tt-field">
            <span>Окончание</span>
            <input v-model="manualEnd" type="time" data-testid="time-manual-end" />
          </label>

          <label class="tt-checkbox-field">
            <input v-model="manualOvernight" type="checkbox" data-testid="time-manual-overnight" />
            <span>Переход через полночь</span>
          </label>

          <label class="tt-field tt-field--full">
            <span>Комментарий</span>
            <input
              v-model="manualNote"
              type="text"
              placeholder="Кратко о выполненной работе"
              data-testid="time-manual-note"
            />
          </label>
        </div>

        <div class="tt-preview-box" data-testid="time-manual-preview">
          <template v-if="manualPreview.valid">
            <div class="tt-preview-row">
              <span>Длительность интервала:</span>
              <strong data-testid="time-manual-preview-duration">
                {{ formatDuration(manualPreview.durationMinutes) }}
              </strong>
            </div>
            <div class="tt-preview-row">
              <span>Итог дня ({{ formatShortDay(manualPreview.date) }}):</span>
              <strong data-testid="time-manual-preview-day-total">
                {{ formatDuration(manualPreview.dayBeforeMinutes) }} → {{ formatDuration(manualPreview.dayAfterMinutes) }}
              </strong>
            </div>
            <div class="tt-preview-row">
              <span>Итог недели:</span>
              <strong data-testid="time-manual-preview-week-total">
                {{ formatDuration(manualPreview.weekBeforeMinutes) }} → {{ formatDuration(manualPreview.weekAfterMinutes) }}
              </strong>
            </div>
            <p v-if="manualPreview.spansMidnight" class="tt-preview-note is-info">
              Граница суток: {{ manualPreview.segments.map((s) => `${formatShortDay(s.date)} ${formatDuration(s.minutes)}`).join(' · ') }}
            </p>
            <p v-if="manualPreview.overlapWithIds.length > 0" class="tt-preview-note is-warn" data-testid="time-manual-preview-overlap">
              Пересечение с существующим интервалом: {{ formatDuration(manualPreview.overlapMinutes) }}.
            </p>
          </template>
          <p v-else class="tt-preview-note is-error" data-testid="time-manual-preview-error">
            {{ manualPreview.error }}
          </p>
        </div>

        <div class="tt-actions-row">
          <FxButton
            attr-type="submit"
            type="primary"
            size="small"
            :disabled="!manualPreview.valid"
            data-testid="time-manual-submit"
          >
            Добавить в макет
          </FxButton>
        </div>
      </form>
    </div>

    <!-- Timesheet / period summary -->
    <div class="tt-card" data-testid="time-timesheet">
      <div class="tt-card__head">
        <div>
          <h2>Табель за период · {{ weekRangeLabel }}</h2>
          <p class="tt-muted">Выберите день, чтобы открыть его интервалы</p>
        </div>
        <div class="tt-actions-row">
          <FxButton size="small" secondary data-testid="time-prev-period" @click="shiftDate(-1)">
            ← Назад
          </FxButton>
          <input
            :value="selectedDate"
            type="date"
            aria-label="Выбрать дату"
            class="tt-date-input"
            data-testid="time-selected-date"
            @input="selectDay(($event.target as HTMLInputElement).value)"
          />
          <FxButton size="small" secondary data-testid="time-next-period" @click="shiftDate(1)">
            Вперёд →
          </FxButton>
        </div>
      </div>

      <div class="tt-week-grid">
        <button
          v-for="day in summary.days"
          :key="day.date"
          type="button"
          :class="[
            'tt-day-cell',
            {
              'is-selected': day.date === selectedDate,
              'has-warn': day.hasOverlap || day.hasMissedStop,
            },
          ]"
          :data-testid="`time-day-cell-${day.date}`"
          @click="selectDay(day.date)"
        >
          <div class="tt-day-cell__head">
            <span class="tt-day-cell__wd">{{ day.weekdayShort }}</span>
            <span class="tt-day-cell__date">{{ day.label }}</span>
          </div>
          <div class="tt-day-cell__bar-track">
            <div
              class="tt-day-cell__bar-fill"
              :style="{ width: `${Math.min(100, Math.round((day.totalMinutes / maxDayMinutes) * 100))}%` }"
            />
          </div>
          <strong class="tt-day-cell__total">{{ formatDuration(day.totalMinutes) }}</strong>
          <div class="tt-day-cell__badges">
            <span v-if="day.hasOverlap" class="tt-mini-pill is-warn">Пересечение</span>
            <span v-if="day.hasMissedStop" class="tt-mini-pill is-error">Без стопа</span>
            <span v-if="day.hasOvernight" class="tt-mini-pill is-info">00:00</span>
          </div>
        </button>
      </div>

      <div class="tt-projects-wrap">
        <h3>Сводка по проектам за неделю</h3>
        <div class="tt-table-scroll">
          <table class="tt-table" data-testid="time-project-summary">
            <thead>
              <tr>
                <th>Проект</th>
                <th>Интервалов</th>
                <th>Время</th>
                <th>Доля</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="proj in summary.projects" :key="proj.project">
                <td>{{ proj.project }}</td>
                <td>{{ proj.entryCount }}</td>
                <td class="tt-num">{{ formatDuration(proj.totalMinutes) }}</td>
                <td class="tt-num">{{ proj.sharePercent }}%</td>
              </tr>
            </tbody>
            <tfoot>
              <tr>
                <th>Итого (сверено с табелем)</th>
                <th>{{ summary.confirmedCount }}</th>
                <th class="tt-num" data-testid="time-project-total">
                  {{ formatDuration(summary.weekTotalMinutes) }}
                </th>
                <th class="tt-num">100%</th>
              </tr>
            </tfoot>
          </table>
        </div>
      </div>
    </div>

    <!-- Local correction / edit panel -->
    <div v-if="editingEntry && editPreview" class="tt-card tt-editor-card" data-testid="time-edit-panel">
      <div class="tt-card__head">
        <div>
          <h2>Локальная корректировка: {{ editingEntry.taskCode }}</h2>
          <p class="tt-muted">Сравнение исходного и нового интервала с обязательной причиной</p>
        </div>
        <FxButton size="small" quaternary data-testid="time-edit-cancel" @click="closeEdit">
          Закрыть
        </FxButton>
      </div>

      <div class="tt-diff-grid">
        <div class="tt-diff-box">
          <span class="tt-diff-box__label">Исходное время</span>
          <strong data-testid="time-edit-before">
            {{ formatShortDay(editingEntry.date) }} · {{ formatEntryRange(editingEntry) }}
          </strong>
          <span class="tt-muted">
            {{
              computeEntryDuration(editingEntry) === null
                ? 'Длительность не зафиксирована'
                : formatDuration(computeEntryDuration(editingEntry)!)
            }}
          </span>
        </div>
        <div class="tt-diff-box is-after">
          <span class="tt-diff-box__label">Новое время (предпросмотр)</span>
          <strong data-testid="time-edit-after">
            <template v-if="editPreview.valid && editPreview.startMinutes !== null && editPreview.endMinutes !== null">
              {{ formatShortDay(editPreview.date) }} ·
              {{ formatClockTime(editPreview.startMinutes) }}–{{ formatClockTime(editPreview.endMinutes) }}
              <span v-if="editPreview.spansMidnight">(+1 дн.)</span>
            </template>
            <template v-else>—</template>
          </strong>
          <span class="tt-muted">
            <template v-if="editPreview.valid">
              {{ formatDuration(editPreview.durationMinutes) }} ·
              итог дня: {{ formatDuration(editPreview.dayAfterMinutes) }}
            </template>
            <template v-else>{{ editPreview.error }}</template>
          </span>
        </div>
      </div>

      <div class="tt-field-grid">
        <label class="tt-field">
          <span>Дата начала</span>
          <input v-model="editDate" type="date" data-testid="time-edit-date" />
        </label>
        <label class="tt-field">
          <span>Начало</span>
          <input v-model="editStart" type="time" data-testid="time-edit-start" />
        </label>
        <label class="tt-field">
          <span>Окончание</span>
          <input v-model="editEnd" type="time" data-testid="time-edit-end" />
        </label>
        <label class="tt-checkbox-field">
          <input v-model="editOvernight" type="checkbox" data-testid="time-edit-overnight" />
          <span>Через полночь</span>
        </label>
        <label class="tt-field tt-field--full">
          <span>Причина корректировки *</span>
          <input
            v-model="editReason"
            type="text"
            placeholder="Например: забыл остановить таймер перед встречей"
            data-testid="time-edit-reason"
          />
        </label>
        <label class="tt-field tt-field--full">
          <span>Комментарий</span>
          <input v-model="editNote" type="text" data-testid="time-edit-note" />
        </label>
      </div>

      <p v-if="editError" class="tt-preview-note is-error" data-testid="time-edit-error">
        {{ editError }}
      </p>

      <div class="tt-actions-row">
        <FxButton type="primary" size="small" data-testid="time-edit-save" @click="saveEdit">
          Сохранить исправление локально
        </FxButton>
        <FxButton size="small" secondary @click="closeEdit">Отмена</FxButton>
      </div>
    </div>

    <!-- Entries journal -->
    <div class="tt-card" data-testid="time-journal">
      <div class="tt-card__head">
        <div>
          <h2>
            Журнал интервалов ·
            {{ viewMode === 'day' ? formatDateLabel(selectedDate) : weekRangeLabel }}
          </h2>
          <p class="tt-muted">Показано записей: {{ visibleEntries.length }}</p>
        </div>

        <div class="tt-filter-chips" role="group" aria-label="Фильтр записей">
          <button
            v-for="item in [
              { id: 'all', label: 'Все' },
              { id: 'issues', label: `С замечаниями (${summary.overlapEntryCount + summary.overnightEntryCount + summary.missedStopCount})` },
              { id: 'corrected', label: 'Исправленные' },
              { id: 'cancelled', label: `Отменённые (${summary.cancelledCount})` },
            ]"
            :key="item.id"
            type="button"
            :class="['tt-chip', { 'is-active': entryFilter === item.id }]"
            :data-testid="`time-filter-${item.id}`"
            @click="entryFilter = item.id as TimeEntryFilter"
          >
            {{ item.label }}
          </button>
        </div>
      </div>

      <div v-if="visibleEntries.length === 0" class="tt-empty" data-testid="time-empty">
        За выбранный период и фильтр записей нет.
      </div>

      <ul v-else class="tt-entry-list">
        <li
          v-for="entry in visibleEntries"
          :key="entry.id"
          :class="[
            'tt-entry',
            {
              'is-cancelled': entry.status === 'cancelled',
              'is-missed': entry.status === 'missed_stop',
              'is-overlap': entry.status !== 'cancelled' && overlaps.has(entry.id),
            },
          ]"
          :data-testid="`time-entry-${entry.id}`"
        >
          <div class="tt-entry__main">
            <div class="tt-entry__top">
              <a
                :href="entry.taskRoute"
                class="tt-task-link"
                :data-testid="`time-entry-link-${entry.id}`"
              >
                {{ entry.taskCode }} · {{ entry.taskTitle }}
              </a>
              <FxTag size="small" :type="statusTagType(entry.status)">
                {{ statusLabel(entry.status) }}
              </FxTag>
            </div>

            <div class="tt-entry__meta">
              <span class="tt-project">{{ entry.project }}</span>
              <span>{{ formatDateLabel(entry.date) }}</span>
              <strong :data-testid="`time-entry-range-${entry.id}`">
                {{ formatEntryRange(entry) }}
              </strong>
              <span class="tt-duration" :data-testid="`time-entry-duration-${entry.id}`">
                {{
                  computeEntryDuration(entry) === null
                    ? '—'
                    : formatDuration(computeEntryDuration(entry)!)
                }}
              </span>
            </div>

            <div class="tt-entry__tags">
              <span
                v-if="entry.status !== 'cancelled' && overlaps.has(entry.id)"
                class="tt-mini-pill is-warn"
                :data-testid="`time-badge-overlap-${entry.id}`"
              >
                Пересечение: {{ formatDuration(overlaps.get(entry.id)!.overlapMinutes) }}
              </span>
              <span
                v-if="isOvernightEntry(entry)"
                class="tt-mini-pill is-info"
                :data-testid="`time-badge-overnight-${entry.id}`"
              >
                Граница суток
              </span>
              <span
                v-if="entry.status === 'missed_stop'"
                class="tt-mini-pill is-error"
                :data-testid="`time-badge-missed-${entry.id}`"
              >
                Пропущена остановка
              </span>
            </div>

            <p v-if="isOvernightEntry(entry) && entry.status !== 'cancelled'" class="tt-entry__note">
              Разделение по дням:
              {{
                splitEntryByDay(entry)
                  .map((s) => `${formatShortDay(s.date)} — ${s.rangeLabel} (${formatDuration(s.minutes)})`)
                  .join(' · ')
              }}
            </p>

            <p v-if="entry.note" class="tt-entry__note">{{ entry.note }}</p>

            <p v-if="entry.correction" class="tt-entry__diff" :data-testid="`time-entry-diff-${entry.id}`">
              Исправлено:
              было
              {{ formatClockTime(entry.correction.originalStartMinutes) }}–{{
                entry.correction.originalEndMinutes !== null
                  ? formatClockTime(entry.correction.originalEndMinutes)
                  : '?'
              }}
              ({{
                entry.correction.originalDurationMinutes !== null
                  ? formatDuration(entry.correction.originalDurationMinutes)
                  : 'без стопа'
              }})
              → стало {{ formatEntryRange(entry) }}.
              Причина: {{ entry.correction.reason }}
            </p>

            <p v-if="entry.status === 'cancelled' && entry.cancellationReason" class="tt-entry__note">
              Причина отмены: {{ entry.cancellationReason }}
            </p>
          </div>

          <div class="tt-entry__actions">
            <template v-if="entry.status !== 'cancelled'">
              <FxButton
                size="small"
                secondary
                :data-testid="`time-edit-btn-${entry.id}`"
                @click="openEdit(entry)"
              >
                {{ entry.status === 'missed_stop' ? 'Закрыть интервал' : 'Редактировать' }}
              </FxButton>
              <FxButton
                size="small"
                quaternary
                type="error"
                :data-testid="`time-cancel-btn-${entry.id}`"
                @click="openCancel(entry)"
              >
                Отменить
              </FxButton>
            </template>
            <FxButton
              v-else
              size="small"
              secondary
              :data-testid="`time-restore-btn-${entry.id}`"
              @click="restoreEntry(entry)"
            >
              Восстановить
            </FxButton>
          </div>

          <div
            v-if="cancellingEntryId === entry.id"
            class="tt-cancel-confirm"
            :data-testid="`time-cancel-confirm-${entry.id}`"
          >
            <label class="tt-field tt-field--full">
              <span>Причина отмены (локально)</span>
              <input
                v-model="cancelReason"
                type="text"
                :data-testid="`time-cancel-reason-${entry.id}`"
              />
            </label>
            <div class="tt-actions-row">
              <FxButton
                size="small"
                type="error"
                :data-testid="`time-cancel-submit-${entry.id}`"
                @click="confirmCancel(entry)"
              >
                Подтвердить отмену
              </FxButton>
              <FxButton size="small" secondary @click="cancellingEntryId = null">Назад</FxButton>
            </div>
          </div>
        </li>
      </ul>
    </div>
  </section>
</template>

<style scoped>
.tt-page {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md, 16px);
  padding: var(--spacing-md, 16px);
  color: var(--color-text);
  max-width: 1280px;
  margin-inline: auto;
  min-width: 0;
}

.tt-header-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs, 8px);
}

.tt-segmented {
  display: inline-flex;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md, 10px);
  overflow: hidden;
  background: var(--color-bg-elevated);
}

.tt-segmented__btn {
  appearance: none;
  border: 0;
  background: transparent;
  color: var(--color-text-muted);
  padding: 6px 12px;
  font: inherit;
  font-size: 0.875rem;
  font-weight: 500;
  cursor: pointer;
}

.tt-segmented__btn.is-active {
  background: var(--color-action-primary);
  color: #fff;
}

.tt-banner {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px 12px;
}

.tt-banner__title {
  font-weight: 600;
}

.tt-banner__meta {
  flex: 1 1 20rem;
  font-size: 0.875rem;
  color: var(--color-text-muted);
}

.tt-net-badge {
  display: inline-flex;
  align-items: center;
  padding: 2px 10px;
  border-radius: 999px;
  font-size: 0.75rem;
  font-weight: 600;
  border: 1px solid color-mix(in srgb, var(--color-status-warning) 50%, transparent);
  background: color-mix(in srgb, var(--color-status-warning) 14%, var(--color-bg-elevated));
  color: var(--color-text);
  white-space: nowrap;
}

.tt-kpi-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: var(--spacing-sm, 12px);
}

.tt-kpi {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 14px 16px;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md, 10px);
  background: var(--color-bg-elevated);
  min-width: 0;
}

.tt-kpi__label {
  font-size: 0.8125rem;
  color: var(--color-text-muted);
}

.tt-kpi__value {
  font-size: 1.375rem;
  line-height: 1.25;
  font-variant-numeric: tabular-nums;
}

.tt-kpi__hint {
  font-size: 0.75rem;
  color: var(--color-text-muted);
}

.tt-kpi__hint.is-warn {
  color: var(--color-status-warning);
}

.tt-top-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--spacing-md, 16px);
}

.tt-card {
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding: 16px;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg, 12px);
  background: var(--color-bg-elevated);
  min-width: 0;
}

.tt-editor-card {
  border-color: color-mix(in srgb, var(--color-action-primary) 55%, var(--color-border));
}

.tt-card__head {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-start;
  gap: 10px;
}

.tt-card__head h2 {
  margin: 0;
  font-size: 1.0625rem;
}

.tt-muted {
  margin: 2px 0 0;
  font-size: 0.8125rem;
  color: var(--color-text-muted);
}

.tt-timer-display {
  font-size: 2.25rem;
  font-weight: 700;
  letter-spacing: 0.04em;
  font-variant-numeric: tabular-nums;
  padding: 10px 14px;
  border-radius: var(--radius-md, 10px);
  border: 1px solid var(--color-border);
  background: color-mix(in srgb, var(--color-action-primary) 6%, var(--color-bg-elevated));
  text-align: center;
}

.tt-field-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px;
}

.tt-field {
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: 0.8125rem;
  color: var(--color-text-muted);
  min-width: 0;
}

.tt-field--full {
  grid-column: 1 / -1;
}

.tt-field input,
.tt-field select,
.tt-date-input {
  width: 100%;
  box-sizing: border-box;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md, 8px);
  padding: 8px 10px;
  background: var(--color-bg-page, var(--color-bg-elevated));
  color: var(--color-text);
  font: inherit;
  font-size: 0.875rem;
}

.tt-date-input {
  width: auto;
  padding: 5px 8px;
}

.tt-checkbox-field {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 0.875rem;
  color: var(--color-text);
  padding-top: 18px;
  cursor: pointer;
}

.tt-actions-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.tt-inline-warn {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 10px;
  padding: 10px 12px;
  border-radius: var(--radius-md, 10px);
  border: 1px solid color-mix(in srgb, var(--color-status-warning) 50%, transparent);
  background: color-mix(in srgb, var(--color-status-warning) 12%, var(--color-bg-elevated));
  font-size: 0.8125rem;
}

.tt-preview-box {
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: 10px 12px;
  border-radius: var(--radius-md, 10px);
  border: 1px dashed var(--color-border-strong, var(--color-border));
  background: color-mix(in srgb, var(--color-text) 3%, var(--color-bg-elevated));
  font-size: 0.8125rem;
}

.tt-preview-row {
  display: flex;
  justify-content: space-between;
  gap: 10px;
  font-variant-numeric: tabular-nums;
}

.tt-preview-note {
  margin: 2px 0 0;
  font-size: 0.8125rem;
}

.tt-preview-note.is-warn {
  color: var(--color-status-warning);
}

.tt-preview-note.is-error {
  color: var(--color-status-error);
}

.tt-preview-note.is-info {
  color: var(--color-link);
}

.tt-week-grid {
  display: grid;
  grid-template-columns: repeat(7, minmax(0, 1fr));
  gap: 8px;
}

.tt-day-cell {
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: 10px;
  text-align: left;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md, 10px);
  background: var(--color-bg-page, var(--color-bg-elevated));
  color: var(--color-text);
  font: inherit;
  cursor: pointer;
  min-width: 0;
}

.tt-day-cell.is-selected {
  border-color: var(--color-action-primary);
  box-shadow: inset 0 0 0 1px var(--color-action-primary);
}

.tt-day-cell.has-warn {
  border-color: color-mix(in srgb, var(--color-status-warning) 60%, var(--color-border));
}

.tt-day-cell__head {
  display: flex;
  justify-content: space-between;
  gap: 4px;
  font-size: 0.75rem;
  color: var(--color-text-muted);
}

.tt-day-cell__wd {
  font-weight: 600;
}

.tt-day-cell__bar-track {
  height: 6px;
  border-radius: 999px;
  background: color-mix(in srgb, var(--color-text) 10%, transparent);
  overflow: hidden;
}

.tt-day-cell__bar-fill {
  height: 100%;
  border-radius: inherit;
  background: var(--color-action-primary);
}

.tt-day-cell__total {
  font-size: 0.875rem;
  font-variant-numeric: tabular-nums;
}

.tt-day-cell__badges {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  min-height: 18px;
}

.tt-mini-pill {
  display: inline-flex;
  align-items: center;
  padding: 1px 6px;
  border-radius: 999px;
  font-size: 0.6875rem;
  font-weight: 600;
  white-space: nowrap;
}

.tt-mini-pill.is-warn {
  background: color-mix(in srgb, var(--color-status-warning) 18%, var(--color-bg-elevated));
  color: var(--color-status-warning);
}

.tt-mini-pill.is-error {
  background: color-mix(in srgb, var(--color-status-error) 16%, var(--color-bg-elevated));
  color: var(--color-status-error);
}

.tt-mini-pill.is-info {
  background: color-mix(in srgb, var(--color-action-primary) 16%, var(--color-bg-elevated));
  color: var(--color-link);
}

.tt-projects-wrap h3 {
  margin: 4px 0 8px;
  font-size: 0.9375rem;
}

.tt-table-scroll {
  overflow-x: auto;
}

.tt-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.875rem;
}

.tt-table th,
.tt-table td {
  padding: 8px 10px;
  border-bottom: 1px solid var(--color-border);
  text-align: left;
}

.tt-table tfoot th {
  border-bottom: 0;
  font-weight: 600;
}

.tt-num {
  text-align: right !important;
  font-variant-numeric: tabular-nums;
}

.tt-diff-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px;
}

.tt-diff-box {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 10px 12px;
  border-radius: var(--radius-md, 10px);
  border: 1px solid var(--color-border);
  background: var(--color-bg-page, var(--color-bg-elevated));
}

.tt-diff-box.is-after {
  border-color: color-mix(in srgb, var(--color-action-primary) 45%, var(--color-border));
}

.tt-diff-box__label {
  font-size: 0.75rem;
  color: var(--color-text-muted);
}

.tt-filter-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.tt-chip {
  appearance: none;
  border: 1px solid var(--color-border);
  border-radius: 999px;
  background: var(--color-bg-page, var(--color-bg-elevated));
  color: var(--color-text-muted);
  padding: 5px 12px;
  font: inherit;
  font-size: 0.8125rem;
  cursor: pointer;
}

.tt-chip.is-active {
  border-color: var(--color-action-primary);
  background: color-mix(in srgb, var(--color-action-primary) 14%, var(--color-bg-elevated));
  color: var(--color-text);
  font-weight: 600;
}

.tt-empty {
  padding: 20px;
  text-align: center;
  color: var(--color-text-muted);
  border: 1px dashed var(--color-border);
  border-radius: var(--radius-md, 10px);
}

.tt-entry-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.tt-entry {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  gap: 10px 16px;
  padding: 12px 14px;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md, 10px);
  background: var(--color-bg-page, var(--color-bg-elevated));
}

.tt-entry.is-overlap {
  border-color: color-mix(in srgb, var(--color-status-warning) 60%, var(--color-border));
}

.tt-entry.is-missed {
  border-color: color-mix(in srgb, var(--color-status-error) 55%, var(--color-border));
}

.tt-entry.is-cancelled {
  opacity: 0.68;
}

.tt-entry__main {
  display: flex;
  flex-direction: column;
  gap: 6px;
  min-width: 0;
}

.tt-entry__top {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.tt-task-link {
  color: var(--color-link);
  text-decoration: none;
  font-weight: 600;
  overflow-wrap: anywhere;
}

.tt-task-link:hover {
  text-decoration: underline;
}

.tt-entry__meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px 12px;
  font-size: 0.8125rem;
  color: var(--color-text-muted);
  font-variant-numeric: tabular-nums;
}

.tt-project {
  font-weight: 500;
  color: var(--color-text);
}

.tt-duration {
  font-weight: 600;
  color: var(--color-text);
}

.tt-entry__tags {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.tt-entry__note {
  margin: 0;
  font-size: 0.8125rem;
  color: var(--color-text-muted);
}

.tt-entry__diff {
  margin: 0;
  font-size: 0.8125rem;
  padding: 6px 8px;
  border-radius: var(--radius-md, 8px);
  background: color-mix(in srgb, var(--color-action-primary) 10%, var(--color-bg-elevated));
  color: var(--color-text);
}

.tt-entry__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  gap: 6px;
}

.tt-cancel-confirm {
  grid-column: 1 / -1;
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding-top: 8px;
  border-top: 1px dashed var(--color-border);
}

@media (max-width: 1024px) {
  .tt-kpi-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .tt-week-grid {
    grid-template-columns: repeat(4, minmax(0, 1fr));
  }
}

@media (max-width: 767px) {
  .tt-page {
    padding: 12px;
  }

  .tt-top-grid,
  .tt-field-grid,
  .tt-diff-grid {
    grid-template-columns: minmax(0, 1fr);
  }

  .tt-checkbox-field {
    padding-top: 4px;
  }

  .tt-week-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .tt-entry {
    grid-template-columns: minmax(0, 1fr);
  }

  .tt-segmented__btn,
  .tt-chip,
  .tt-day-cell,
  .tt-actions-row :deep(button) {
    min-height: var(--layout-touch-target, 44px);
  }
}
</style>
