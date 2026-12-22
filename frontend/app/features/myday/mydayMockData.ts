import { computed, reactive, ref } from 'vue'

export const PROTOTYPE_MARKER_LABEL = 'Макет · демо-данные'
export const PROTOTYPE_DATE_LABEL = 'Среда, 23 декабря'
export const PROTOTYPE_CURRENT_TIME = '10:00'
export const PROTOTYPE_CURRENT_MINUTES = 10 * 60

export type MyDaySource = 'tasks' | 'calendar' | 'messenger' | 'feed' | 'documents' | 'crm'

export type MyDayScenario = 'default' | 'empty' | 'overlap' | 'calendar_unavailable'

export interface MyDayTask {
  readonly id: string
  readonly title: string
  readonly project: string
  readonly source: 'tasks' | 'crm'
  readonly sourceLabel: string
  readonly dueTime: string
  readonly dueMinutes: number
  readonly overdue: boolean
  readonly overdueLabel?: string
  readonly priority: 'high' | 'normal' | 'low'
  readonly description: string
  readonly objectKey: string
  readonly href: string
  done: boolean
}

export interface MyDayMeeting {
  readonly id: string
  readonly title: string
  readonly startTime: string
  readonly endTime: string
  readonly startMinutes: number
  readonly endMinutes: number
  readonly location: string
  readonly source: 'calendar'
  readonly sourceLabel: string
  readonly participantsCount: number
  readonly organizer: string
  readonly objectKey: string
  readonly href: string
}

export interface MyDayInboxItem {
  readonly id: string
  readonly title: string
  readonly summary: string
  readonly source: MyDaySource
  readonly sourceLabel: string
  readonly dateGroup: 'today' | 'yesterday' | 'earlier'
  readonly dateLabel: string
  readonly time: string
  readonly author: string
  readonly requiresAction: boolean
  readonly objectKey: string
  readonly linkedApprovalId?: string
  readonly href: string
  read: boolean
}

export type MyDayApprovalStatus = 'pending' | 'approved' | 'returned' | 'decided_by_other'

export interface MyDayApprovalItem {
  readonly id: string
  readonly title: string
  readonly summary: string
  readonly basis: string
  readonly source: MyDaySource
  readonly sourceLabel: string
  readonly initiator: string
  readonly createdAt: string
  readonly dueAt: string
  readonly dueTime: string
  readonly dueMinutes: number
  readonly overdue: boolean
  readonly version: number
  readonly latestVersion: number
  readonly objectKey: string
  readonly href: string
  status: MyDayApprovalStatus
  decidedBy?: string
  decidedAt?: string
  comment?: string
}

export interface MyDayActionLogEntry {
  readonly id: string
  readonly time: string
  readonly message: string
}

export interface MyDayAgendaItem {
  readonly id: string
  readonly objectKey: string
  readonly kind: 'meeting' | 'task' | 'approval'
  readonly time: string
  readonly endTime?: string
  readonly minutes: number
  readonly title: string
  readonly subtitle: string
  readonly sources: readonly MyDaySource[]
  readonly sourceLabels: readonly string[]
  readonly mergedCount: number
  readonly hasOverlap: boolean
  readonly overdue: boolean
  readonly done: boolean
  readonly staleVersion: boolean
  readonly primaryTaskId?: string
  readonly primaryApprovalId?: string
  readonly href: string
}

export interface MyDayDecisionResult {
  readonly ok: boolean
  readonly reason?: string
}

export const MYDAY_SOURCE_LABELS: Readonly<Record<MyDaySource, string>> = {
  tasks: 'Задачи',
  calendar: 'Календарь',
  messenger: 'Мессенджер',
  feed: 'Лента',
  documents: 'Документы',
  crm: 'CRM',
}

export const MYDAY_SCENARIO_LABELS: Readonly<Record<MyDayScenario, string>> = {
  default: 'Обычный день',
  empty: 'Пустой день',
  overlap: 'Пересечение',
  calendar_unavailable: 'Сбой календаря',
}

function createInitialTasks(): MyDayTask[] {
  return [
    {
      id: 'task-overdue-contract',
      title: 'Проверить правки юристов по договору «Север»',
      project: 'Сделки Q4',
      source: 'crm',
      sourceLabel: 'CRM',
      dueTime: '09:00',
      dueMinutes: 9 * 60,
      overdue: true,
      overdueLabel: 'Просрочено на 1 день',
      priority: 'high',
      description: 'Сверить пункты 4.2 и 7.1 после комментариев юридического отдела перед финальной отправкой клиенту.',
      objectKey: 'deal:318',
      href: '/sales?deal=318',
      done: false,
    },
    {
      id: 'task-overdue-estimate',
      title: 'Согласовать смету внедрения модуля склада',
      project: 'Логистика 2027',
      source: 'tasks',
      sourceLabel: 'Задачи',
      dueTime: '09:30',
      dueMinutes: 9 * 60 + 30,
      overdue: true,
      overdueLabel: 'Просрочено на 4 часа',
      priority: 'high',
      description: 'Подтвердить часы на интеграцию с 1С и зафиксировать буфер рисков в карточке проекта.',
      objectKey: 'task:842',
      href: '/work/tasks?task=842',
      done: false,
    },
    {
      id: 'task-q1-deck',
      title: 'Подготовить слайды к защите бюджета Q1',
      project: 'Клиент Восток',
      source: 'tasks',
      sourceLabel: 'Задачи',
      dueTime: '10:30',
      dueMinutes: 10 * 60 + 30,
      overdue: false,
      priority: 'high',
      description: 'Добавить прогноз маржинальности и список этапов пилота. Связано со встречей «Защита бюджета Q1».',
      objectKey: 'deal:402',
      href: '/work/tasks?task=901',
      done: false,
    },
    {
      id: 'task-roadmap-notes',
      title: 'Обновить план релиза по итогам демо',
      project: 'Продукт',
      source: 'tasks',
      sourceLabel: 'Задачи',
      dueTime: '13:30',
      dueMinutes: 13 * 60 + 30,
      overdue: false,
      priority: 'normal',
      description: 'Перенести замечания из протокола демонстрации и отметить ответственных по блокам.',
      objectKey: 'task:915',
      href: '/work/tasks?task=915',
      done: false,
    },
    {
      id: 'task-client-followup',
      title: 'Отправить сводку встречи команде поддержки',
      project: 'Сопровождение',
      source: 'crm',
      sourceLabel: 'CRM',
      dueTime: '16:00',
      dueMinutes: 16 * 60,
      overdue: false,
      priority: 'low',
      description: 'Короткий итог договорённостей по SLA и график дежурств на январь.',
      objectKey: 'deal:427',
      href: '/sales?deal=427',
      done: false,
    },
  ]
}

function createInitialMeetings(scenario: MyDayScenario): MyDayMeeting[] {
  if (scenario === 'empty' || scenario === 'calendar_unavailable') return []

  const base: MyDayMeeting[] = [
    {
      id: 'meet-q1-review',
      title: 'Защита бюджета Q1 — клиент Восток',
      startTime: '10:30',
      endTime: '11:15',
      startMinutes: 10 * 60 + 30,
      endMinutes: 11 * 60 + 15,
      location: 'Переговорная А · Видеозвонок',
      source: 'calendar',
      sourceLabel: 'Календарь',
      participantsCount: 6,
      organizer: 'Ольга Смирнова',
      objectKey: 'deal:402',
      href: '/work/calendar?event=meet-q1-review',
    },
    {
      id: 'meet-team-sync',
      title: 'Короткая синхронизация отдела продаж',
      startTime: '14:00',
      endTime: '14:30',
      startMinutes: 14 * 60,
      endMinutes: 14 * 60 + 30,
      location: 'Онлайн-комната команды',
      source: 'calendar',
      sourceLabel: 'Календарь',
      participantsCount: 9,
      organizer: 'Дмитрий Волков',
      objectKey: 'calendar:sync-sales',
      href: '/work/calendar?event=meet-team-sync',
    },
    {
      id: 'meet-architecture',
      title: 'Разбор требований к интеграции склада',
      startTime: '16:30',
      endTime: '17:15',
      startMinutes: 16 * 60 + 30,
      endMinutes: 17 * 60 + 15,
      location: 'Переговорная Б',
      source: 'calendar',
      sourceLabel: 'Календарь',
      participantsCount: 4,
      organizer: 'Иван Кузнецов',
      objectKey: 'calendar:warehouse-req',
      href: '/work/calendar?event=meet-architecture',
    },
  ]

  if (scenario === 'overlap') {
    return [
      {
        ...base[0]!,
        endTime: '11:30',
        endMinutes: 11 * 60 + 30,
      },
      {
        id: 'meet-conflict-budget',
        title: 'Срочный разбор SLA с ключевым заказчиком',
        startTime: '11:00',
        endTime: '12:00',
        startMinutes: 11 * 60,
        endMinutes: 12 * 60,
        location: 'Линия 2 · Срочный звонок',
        source: 'calendar',
        sourceLabel: 'Календарь',
        participantsCount: 3,
        organizer: 'Анна Петрова',
        objectKey: 'deal:450',
        href: '/work/calendar?event=meet-conflict-budget',
      },
      ...base.slice(1),
    ]
  }

  return base
}

function createInitialInbox(): MyDayInboxItem[] {
  return [
    {
      id: 'inbox-approval-discount',
      title: 'Запрос на согласование скидки 12% по сделке «Восток»',
      summary: 'Инициатор Анна Петрова. Отметка прочтения не заменяет решение в согласованиях.',
      source: 'crm',
      sourceLabel: 'CRM',
      dateGroup: 'today',
      dateLabel: 'Сегодня',
      time: '09:42',
      author: 'Анна Петрова',
      requiresAction: true,
      objectKey: 'approval:apr-discount-402',
      linkedApprovalId: 'apr-discount-402',
      href: '/my-day/approvals?selected=apr-discount-402',
      read: false,
    },
    {
      id: 'inbox-mention-chat',
      title: 'Упоминание в чате «Запуск Q1»',
      summary: '«Проверь, пожалуйста, итоговую презентацию до 10:30, чтобы не задерживать встречу».',
      source: 'messenger',
      sourceLabel: 'Мессенджер',
      dateGroup: 'today',
      dateLabel: 'Сегодня',
      time: '09:18',
      author: 'Ольга Смирнова',
      requiresAction: false,
      objectKey: 'chat:q1-launch',
      href: '/messenger/chats?chat=q1-launch',
      read: false,
    },
    {
      id: 'inbox-doc-version',
      title: 'Загружена новая редакция (v3) регламента закупок',
      summary: 'Документ ожидает согласования. Предыдущая версия v2 больше не актуальна.',
      source: 'documents',
      sourceLabel: 'Документы',
      dateGroup: 'today',
      dateLabel: 'Сегодня',
      time: '08:55',
      author: 'Иван Кузнецов',
      requiresAction: true,
      objectKey: 'doc:procurement-policy',
      linkedApprovalId: 'apr-policy-stale',
      href: '/my-day/approvals?selected=apr-policy-stale',
      read: false,
    },
    {
      id: 'inbox-feed-digest',
      title: 'Публикация в ленте: график работы в праздничные дни',
      summary: 'Сводка смен дежурных инженеров и контактов ответственных менеджеров.',
      source: 'feed',
      sourceLabel: 'Лента',
      dateGroup: 'yesterday',
      dateLabel: 'Вчера',
      time: '17:40',
      author: 'Кадровый отдел',
      requiresAction: false,
      objectKey: 'feed:holiday-schedule',
      href: '/work/feed?post=holiday-schedule',
      read: true,
    },
    {
      id: 'inbox-task-comment',
      title: 'Комментарий к задаче «Обновить план релиза»',
      summary: 'Максим добавил ссылку на список замечаний от пилотной группы.',
      source: 'tasks',
      sourceLabel: 'Задачи',
      dateGroup: 'earlier',
      dateLabel: 'Ранее',
      time: '14:15',
      author: 'Максим Соколов',
      requiresAction: false,
      objectKey: 'task:915',
      href: '/work/tasks?task=915',
      read: true,
    },
  ]
}

function createInitialApprovals(): MyDayApprovalItem[] {
  return [
    {
      id: 'apr-discount-402',
      title: 'Скидка 12% по сделке «Клиент Восток»',
      summary: 'Дополнительная скидка на годовой контракт при предоплате за 12 месяцев.',
      basis: 'Письмо клиента от 22.12 и расчёт маржинальности (итоговая маржа 34% при пороге 30%).',
      source: 'crm',
      sourceLabel: 'CRM',
      initiator: 'Анна Петрова',
      createdAt: '23 декабря, 09:40',
      dueAt: 'Сегодня, 12:00',
      dueTime: '12:00',
      dueMinutes: 12 * 60,
      overdue: false,
      version: 2,
      latestVersion: 2,
      objectKey: 'approval:apr-discount-402',
      href: '/sales?deal=402',
      status: 'pending',
    },
    {
      id: 'apr-travel-88',
      title: 'Командировка на запуск склада в Казани',
      summary: 'Поездка двух инженеров внедрения на 3 рабочих дня (билеты и проживание).',
      basis: 'План-график внедрения «Логистика 2027», бюджет командировок отдела на декабрь.',
      source: 'documents',
      sourceLabel: 'Документы',
      initiator: 'Дмитрий Волков',
      createdAt: '21 декабря, 15:10',
      dueAt: 'Просрочено (22 дек, 18:00)',
      dueTime: '09:50',
      dueMinutes: 9 * 60 + 50,
      overdue: true,
      version: 1,
      latestVersion: 1,
      objectKey: 'approval:apr-travel-88',
      href: '/drive/documents?document=travel-88',
      status: 'pending',
    },
    {
      id: 'apr-policy-stale',
      title: 'Регламент закупок (карточка открыта на v2)',
      summary: 'Обновление лимитов согласования для разовых закупок оборудования.',
      basis: 'Служебная записка финдиректора. В системе уже опубликована более новая редакция v3.',
      source: 'documents',
      sourceLabel: 'Документы',
      initiator: 'Иван Кузнецов',
      createdAt: '20 декабря, 11:20',
      dueAt: 'Сегодня, 15:00',
      dueTime: '15:00',
      dueMinutes: 15 * 60,
      overdue: false,
      version: 2,
      latestVersion: 3,
      objectKey: 'approval:apr-policy-stale',
      href: '/drive/documents?document=procurement-policy',
      status: 'pending',
    },
    {
      id: 'apr-other-decided',
      title: 'Продление лицензии дизайн-инструмента',
      summary: 'Ежегодное продление на 14 рабочих мест команды продукта.',
      basis: 'Счёт поставщика №4412, резерв ИТ-бюджета на Q4.',
      source: 'tasks',
      sourceLabel: 'Задачи',
      initiator: 'Ольга Смирнова',
      createdAt: '19 декабря, 10:05',
      dueAt: '22 декабря, 17:00',
      dueTime: '17:00',
      dueMinutes: 17 * 60,
      overdue: false,
      version: 1,
      latestVersion: 1,
      objectKey: 'approval:apr-other-decided',
      href: '/work/tasks?task=770',
      status: 'decided_by_other',
      decidedBy: 'Елена Морозова',
      decidedAt: '22 декабря, 16:12',
      comment: 'Согласовано в рамках лимита подразделения.',
    },
    {
      id: 'apr-completed-ok',
      title: 'Бюджет корпоративного обучения на Q1',
      summary: 'Курсы по аналитике и безопасности для 8 сотрудников.',
      basis: 'Утверждённая матрица компетенций на 2027 год.',
      source: 'feed',
      sourceLabel: 'Лента',
      initiator: 'Кадровый отдел',
      createdAt: '18 декабря, 13:00',
      dueAt: '21 декабря, 18:00',
      dueTime: '18:00',
      dueMinutes: 18 * 60,
      overdue: false,
      version: 1,
      latestVersion: 1,
      objectKey: 'approval:apr-completed-ok',
      href: '/work/feed?post=training-q1',
      status: 'approved',
      decidedBy: 'Вы (демо-профиль)',
      decidedAt: '20 декабря, 12:34',
      comment: 'Подтверждено в макете.',
    },
  ]
}

// Module-level shared reactive prototype state so UI-39 (/my-day/today)
// and UI-40 (/my-day/inbox, /my-day/approvals) always share the same data and counters.
const state = reactive({
  scenario: 'default' as MyDayScenario,
  tasks: createInitialTasks(),
  meetings: createInitialMeetings('default'),
  inbox: createInitialInbox(),
  approvals: createInitialApprovals(),
  actionLog: [] as MyDayActionLogEntry[],
})

const lastSelectedAnchorTime = ref<string | null>(null)
let logCounter = 0

function pushLog(message: string): void {
  logCounter += 1
  state.actionLog.unshift({
    id: `log-${logCounter}`,
    time: PROTOTYPE_CURRENT_TIME,
    message,
  })
  if (state.actionLog.length > 10) {
    state.actionLog.length = 10
  }
}

export function resetMyDayPrototype(scenario: MyDayScenario = 'default'): void {
  state.scenario = scenario
  if (scenario === 'empty') {
    state.tasks = []
    state.meetings = []
    state.inbox = []
    state.approvals = []
  } else {
    state.tasks = createInitialTasks()
    state.meetings = createInitialMeetings(scenario)
    state.inbox = createInitialInbox()
    state.approvals = createInitialApprovals()
  }
  state.actionLog = []
  lastSelectedAnchorTime.value = null
}

export function isApprovalStale(item: MyDayApprovalItem): boolean {
  return item.version < item.latestVersion
}

export function getApprovalBlockReason(item: MyDayApprovalItem): string | null {
  if (item.status === 'decided_by_other') {
    return `Решение уже принял другой согласующий (${item.decidedBy ?? 'коллега'}). Повторное действие заблокировано.`
  }
  if (item.status === 'approved') {
    return 'Заявка уже согласована.'
  }
  if (item.status === 'returned') {
    return 'Заявка возвращена инициатору на доработку.'
  }
  if (isApprovalStale(item)) {
    return `Открыта устаревшая версия v${item.version}. Актуальна версия v${item.latestVersion} — сначала обновите документ.`
  }
  return null
}

function computeOverlappingMeetingIds(meetings: readonly MyDayMeeting[]): Set<string> {
  const overlaps = new Set<string>()
  for (let i = 0; i < meetings.length; i += 1) {
    const a = meetings[i]!
    for (let j = i + 1; j < meetings.length; j += 1) {
      const b = meetings[j]!
      if (a.startMinutes < b.endMinutes && b.startMinutes < a.endMinutes) {
        overlaps.add(a.id)
        overlaps.add(b.id)
      }
    }
  }
  return overlaps
}

export function useMyDayPrototype() {
  const scenario = computed(() => state.scenario)
  const isCalendarUnavailable = computed(() => state.scenario === 'calendar_unavailable')

  const tasks = computed(() => state.tasks)
  const meetings = computed(() => state.meetings)
  const inbox = computed(() => state.inbox)
  const approvals = computed(() => state.approvals)
  const actionLog = computed(() => state.actionLog)

  const overdueTasks = computed(() => state.tasks.filter((task) => task.overdue && !task.done))
  const todayTasks = computed(() => state.tasks.filter((task) => !task.overdue))
  const activeTodayTasksCount = computed(() => todayTasks.value.filter((task) => !task.done).length)
  const overdueTasksCount = computed(() => overdueTasks.value.length)
  const meetingsCount = computed(() => state.meetings.length)

  const unreadInboxCount = computed(() => state.inbox.filter((item) => !item.read).length)
  const pendingApprovals = computed(() =>
    state.approvals.filter((item) => item.status === 'pending'),
  )
  const completedApprovals = computed(() =>
    state.approvals.filter((item) => item.status !== 'pending'),
  )
  const pendingApprovalsCount = computed(() => pendingApprovals.value.length)
  const actionableApprovalsCount = computed(
    () => pendingApprovals.value.filter((item) => !isApprovalStale(item)).length,
  )
  const overdueApprovalsCount = computed(
    () => pendingApprovals.value.filter((item) => item.overdue).length,
  )

  const overlappingMeetingIds = computed(() => computeOverlappingMeetingIds(state.meetings))
  const hasOverlap = computed(() => overlappingMeetingIds.value.size > 0)

  const nextMeeting = computed<MyDayMeeting | null>(() => {
    if (isCalendarUnavailable.value || state.meetings.length === 0) return null
    const sorted = [...state.meetings].sort((a, b) => a.startMinutes - b.startMinutes)
    return sorted.find((meeting) => meeting.endMinutes > PROTOTYPE_CURRENT_MINUTES) ?? sorted[0] ?? null
  })

  // Unified chronological agenda with deduplication by objectKey.
  const agendaItems = computed<MyDayAgendaItem[]>(() => {
    const byObject = new Map<string, MyDayAgendaItem>()

    const upsert = (entry: MyDayAgendaItem) => {
      const existing = byObject.get(entry.objectKey)
      if (!existing) {
        byObject.set(entry.objectKey, entry)
        return
      }
      const nextSources = new Set<MyDaySource>([...existing.sources, ...entry.sources])
      const nextLabels = [...nextSources].map((source) => MYDAY_SOURCE_LABELS[source])
      const preferNewPrimary = existing.kind !== 'meeting' && entry.kind === 'meeting'
      const primary = preferNewPrimary ? entry : existing
      const secondary = preferNewPrimary ? existing : entry
      byObject.set(entry.objectKey, {
        ...primary,
        subtitle:
          primary.subtitle !== secondary.subtitle
            ? `${primary.subtitle} · также: ${secondary.title}`
            : primary.subtitle,
        sources: [...nextSources],
        sourceLabels: nextLabels,
        mergedCount: existing.mergedCount + entry.mergedCount,
        hasOverlap: existing.hasOverlap || entry.hasOverlap,
        overdue: existing.overdue || entry.overdue,
        done: primary.kind === 'task' ? primary.done : existing.done && entry.done,
        staleVersion: existing.staleVersion || entry.staleVersion,
        primaryTaskId: primary.primaryTaskId ?? secondary.primaryTaskId,
        primaryApprovalId: primary.primaryApprovalId ?? secondary.primaryApprovalId,
      })
    }

    for (const meeting of state.meetings) {
      upsert({
        id: `agenda-${meeting.id}`,
        objectKey: meeting.objectKey,
        kind: 'meeting',
        time: meeting.startTime,
        endTime: meeting.endTime,
        minutes: meeting.startMinutes,
        title: meeting.title,
        subtitle: `${meeting.location} · ${meeting.participantsCount} уч.`,
        sources: [meeting.source],
        sourceLabels: [meeting.sourceLabel],
        mergedCount: 1,
        hasOverlap: overlappingMeetingIds.value.has(meeting.id),
        overdue: false,
        done: false,
        staleVersion: false,
        href: meeting.href,
      })
    }

    for (const task of state.tasks) {
      upsert({
        id: `agenda-${task.id}`,
        objectKey: task.objectKey,
        kind: 'task',
        time: task.dueTime,
        minutes: task.dueMinutes,
        title: task.title,
        subtitle: task.overdueLabel ? `${task.project} · ${task.overdueLabel}` : task.project,
        sources: [task.source],
        sourceLabels: [task.sourceLabel],
        mergedCount: 1,
        hasOverlap: false,
        overdue: task.overdue && !task.done,
        done: task.done,
        staleVersion: false,
        primaryTaskId: task.id,
        href: task.href,
      })
    }

    for (const approval of pendingApprovals.value) {
      upsert({
        id: `agenda-${approval.id}`,
        objectKey: approval.objectKey,
        kind: 'approval',
        time: approval.dueTime,
        minutes: approval.dueMinutes,
        title: approval.title,
        subtitle: `Согласование · ${approval.initiator} · v${approval.version}${isApprovalStale(approval) ? ` (актуальна v${approval.latestVersion})` : ''}`,
        sources: [approval.source],
        sourceLabels: [approval.sourceLabel],
        mergedCount: 1,
        hasOverlap: false,
        overdue: approval.overdue,
        done: false,
        staleVersion: isApprovalStale(approval),
        primaryApprovalId: approval.id,
        href: `/my-day/approvals?selected=${approval.id}`,
      })
    }

    return [...byObject.values()].sort((a, b) => a.minutes - b.minutes || a.id.localeCompare(b.id))
  })

  const isEmptyDay = computed(
    () =>
      !isCalendarUnavailable.value &&
      state.tasks.length === 0 &&
      state.meetings.length === 0 &&
      state.inbox.length === 0 &&
      pendingApprovals.value.length === 0,
  )

  function setScenario(next: MyDayScenario): void {
    resetMyDayPrototype(next)
    pushLog(`Сценарий макета: «${MYDAY_SCENARIO_LABELS[next]}»`)
  }

  function toggleTaskDone(id: string): void {
    const task = state.tasks.find((item) => item.id === id)
    if (!task) return
    task.done = !task.done
    pushLog(task.done ? `Локально отмечено выполненным: ${task.title}` : `Возвращено в работу: ${task.title}`)
  }

  // Strictly separates "read" from "approved" (required by UI-40).
  function markInboxRead(id: string, read = true): void {
    const item = state.inbox.find((entry) => entry.id === id)
    if (!item || item.read === read) return
    item.read = read
    pushLog(read ? `Прочитано (без согласия): ${item.title}` : `Возвращено в непрочитанные: ${item.title}`)
  }

  function markAllInboxRead(): void {
    let changed = 0
    for (const item of state.inbox) {
      if (!item.read) {
        item.read = true
        changed += 1
      }
    }
    if (changed > 0) {
      pushLog(`Отмечено прочитанными: ${changed} (решения по согласованиям не изменены)`)
    }
  }

  function approveItem(id: string, comment = ''): MyDayDecisionResult {
    const item = state.approvals.find((entry) => entry.id === id)
    if (!item) return { ok: false, reason: 'Заявка не найдена в демо-наборе.' }
    const blocked = getApprovalBlockReason(item)
    if (blocked) return { ok: false, reason: blocked }
    item.status = 'approved'
    item.decidedBy = 'Вы (демо-профиль)'
    item.decidedAt = `${PROTOTYPE_DATE_LABEL}, ${PROTOTYPE_CURRENT_TIME}`
    item.comment = comment.trim() || 'Согласовано в макете.'
    pushLog(`Локально согласовано (не отправлено): ${item.title}`)
    return { ok: true }
  }

  function returnItem(id: string, comment: string): MyDayDecisionResult {
    const item = state.approvals.find((entry) => entry.id === id)
    if (!item) return { ok: false, reason: 'Заявка не найдена в демо-наборе.' }
    const blocked = getApprovalBlockReason(item)
    if (blocked) return { ok: false, reason: blocked }
    const reason = comment.trim()
    if (!reason) {
      return { ok: false, reason: 'Укажите причину возврата перед подтверждением.' }
    }
    item.status = 'returned'
    item.decidedBy = 'Вы (демо-профиль)'
    item.decidedAt = `${PROTOTYPE_DATE_LABEL}, ${PROTOTYPE_CURRENT_TIME}`
    item.comment = reason
    pushLog(`Локально возвращено (не отправлено): ${item.title}`)
    return { ok: true }
  }

  function setAnchorTime(time: string | null): void {
    lastSelectedAnchorTime.value = time
  }

  return {
    markerLabel: PROTOTYPE_MARKER_LABEL,
    dateLabel: PROTOTYPE_DATE_LABEL,
    currentTime: PROTOTYPE_CURRENT_TIME,
    currentMinutes: PROTOTYPE_CURRENT_MINUTES,
    scenario,
    isCalendarUnavailable,
    isEmptyDay,
    hasOverlap,
    tasks,
    overdueTasks,
    todayTasks,
    meetings,
    inbox,
    approvals,
    pendingApprovals,
    completedApprovals,
    agendaItems,
    nextMeeting,
    overlappingMeetingIds,
    actionLog,
    lastSelectedAnchorTime,
    overdueTasksCount,
    activeTodayTasksCount,
    meetingsCount,
    unreadInboxCount,
    pendingApprovalsCount,
    actionableApprovalsCount,
    overdueApprovalsCount,
    setScenario,
    reset: () => resetMyDayPrototype('default'),
    toggleTaskDone,
    markInboxRead,
    markAllInboxRead,
    approveItem,
    returnItem,
    setAnchorTime,
    isApprovalStale,
    getApprovalBlockReason,
  }
}
