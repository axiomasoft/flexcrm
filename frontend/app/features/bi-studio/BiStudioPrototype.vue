<script lang="ts">
export type BiTab = 'dashboards' | 'datasets'
export type BiRoleId = 'manager' | 'employee'
export type BiPeriodId = '7d' | '30d' | 'quarter'
export type BiTeamId = 'all' | 'sales_a' | 'sales_b' | 'support'
export type BiFieldSensitivity = 'operational' | 'financial'
export type BiFreshnessStatus = 'fresh' | 'stale'
export type BiDealStatus = 'won' | 'active' | 'lost'
export type BiWidgetFormat = 'currency' | 'count' | 'percent' | 'minutes'

export const BI_PROTOTYPE_BANNER = 'Макет · демо-данные / без реальной аналитики'

export interface BiRoleOption {
  readonly id: BiRoleId
  readonly label: string
  readonly badge: string
  readonly description: string
  readonly canViewFinance: boolean
  readonly canExportFinance: boolean
}

export interface BiPeriodOption {
  readonly id: BiPeriodId
  readonly label: string
  readonly comparisonLabel: string
  readonly maxRank: number
}

export interface BiTeamOption {
  readonly id: BiTeamId
  readonly label: string
}

export interface BiDashboardDef {
  readonly id: string
  readonly title: string
  readonly description: string
  readonly owner: string
}

export interface BiDatasetFieldDef {
  readonly key: string
  readonly label: string
  readonly type: 'string' | 'number' | 'money' | 'enum' | 'timestamp'
  readonly sensitivity: BiFieldSensitivity
  readonly description: string
  readonly sourceColumn: string
}

export interface BiDatasetDef {
  readonly id: string
  readonly title: string
  readonly description: string
  readonly owner: string
  readonly sourceSystem: string
  readonly sourceTable: string
  readonly freshness: BiFreshnessStatus
  readonly updatedAtLabel: string
  readonly updatedAtIso: string
  readonly freshnessAgeLabel: string
  readonly freshnessSlaLabel: string
  readonly staleReason?: string
  readonly refreshSchedule: string
  readonly managerAccessLabel: string
  readonly employeeAccessLabel: string
  readonly rowScopeNote: string
  readonly containsFinance: boolean
  readonly fields: readonly BiDatasetFieldDef[]
}

export interface BiWidgetDef {
  readonly id: string
  readonly dashboardId: string
  readonly title: string
  readonly description: string
  readonly datasetId: string
  readonly sourceFields: readonly string[]
  readonly formulaNote: string
  readonly unit: string
  readonly format: BiWidgetFormat
  readonly importance: number
  readonly requiresFinance: boolean
  readonly chartLabel: string
}

export interface BiDemoRow {
  readonly id: string
  readonly dealTitle: string
  readonly teamId: Exclude<BiTeamId, 'all'>
  readonly teamName: string
  readonly slice: 'current' | 'previous'
  /** 1 = last 7d, 2 = 8..30d, 3 = 31..90d */
  readonly periodRank: 1 | 2 | 3
  readonly status: BiDealStatus
  readonly leadSource: string
  readonly responseMinutes: number
  readonly tasksClosed: number
  readonly slaBreached: boolean
  /** Integer minor units (kopecks) stored as string to preserve exact BigInt math. */
  readonly amountMinor: string
  /** Integer minor units (kopecks). */
  readonly marginMinor: string
  /** Integer minor units (kopecks) sourced from stale marketing dataset. */
  readonly costMinor: string
  readonly updatedDate: string
}

export interface BiChartDatum {
  readonly key: string
  readonly label: string
  readonly valueRaw: bigint | number
  readonly formattedValue: string
  readonly ratioPercent: number
}

export interface BiComputedWidget {
  readonly def: BiWidgetDef
  readonly dataset: BiDatasetDef
  readonly restricted: boolean
  readonly restrictionReason: string | null
  readonly isStale: boolean
  readonly valueText: string
  readonly rawNumericValue: bigint | number | null
  readonly previousText: string
  readonly deltaText: string
  readonly deltaDirection: 'up' | 'down' | 'flat' | 'neutral'
  readonly rowCount: number
  readonly series: readonly BiChartDatum[]
}

export const BI_ROLES: readonly BiRoleOption[] = [
  {
    id: 'manager',
    label: 'Руководитель',
    badge: 'Полный доступ',
    description: 'Видит операционные и финансовые показатели, выручку, маржу, расходы и финансовую детализацию.',
    canViewFinance: true,
    canExportFinance: true,
  },
  {
    id: 'employee',
    label: 'Сотрудник',
    badge: 'Без финансов',
    description: 'Видит только операционные метрики. Финансовые виджеты, поля наборов и финансовый экспорт скрыты.',
    canViewFinance: false,
    canExportFinance: false,
  },
]

export const BI_PERIODS: readonly BiPeriodOption[] = [
  { id: '7d', label: '7 дней', comparisonLabel: 'к прошлым 7 дням', maxRank: 1 },
  { id: '30d', label: '30 дней', comparisonLabel: 'к прошлым 30 дням', maxRank: 2 },
  { id: 'quarter', label: 'Квартал', comparisonLabel: 'к прошлому кварталу', maxRank: 3 },
]

export const BI_TEAMS: readonly BiTeamOption[] = [
  { id: 'all', label: 'Все команды' },
  { id: 'sales_a', label: 'Продажи · Север' },
  { id: 'sales_b', label: 'Продажи · Центр' },
  { id: 'support', label: 'Поддержка и продления' },
]

export const BI_DASHBOARDS: readonly BiDashboardDef[] = [
  {
    id: 'sales-overview',
    title: 'Продажи и выручка',
    description: 'Воронка сделок, выручка, средний чек, маржинальность и расходы привлечения.',
    owner: 'Команда аналитики продаж',
  },
  {
    id: 'ops-efficiency',
    title: 'Операционная эффективность',
    description: 'Скорость первого ответа, закрытые задачи и соблюдение SLA по командам.',
    owner: 'Операционный офис',
  },
]

export const BI_DATASETS: readonly BiDatasetDef[] = [
  {
    id: 'ds-sales-deals',
    title: 'Сделки и выручка',
    description: 'Срез CRM-сделок со статусом, командой, источником обращения и финансовыми суммами.',
    owner: 'Команда аналитики продаж',
    sourceSystem: 'CRM · Реестр сделок (демо)',
    sourceTable: 'crm_deals_snapshot_demo',
    freshness: 'fresh',
    updatedAtLabel: '23 дек 2026, 02:45 UTC',
    updatedAtIso: '2026-12-23T02:45:00Z',
    freshnessAgeLabel: '15 мин назад',
    freshnessSlaLabel: 'До 1 часа',
    refreshSchedule: 'Каждые 30 минут',
    managerAccessLabel: 'Полный доступ: все поля, детализация и демо-экспорт',
    employeeAccessLabel: 'Ограничен: финансовые поля скрыты в карточках, таблице и экспорте',
    rowScopeNote: '8 записей текущего и 8 записей сравнительного периода (демо)',
    containsFinance: true,
    fields: [
      {
        key: 'deal_id',
        label: 'Код сделки',
        type: 'string',
        sensitivity: 'operational',
        description: 'Уникальный идентификатор записи в демо-срезе.',
        sourceColumn: 'deals.id',
      },
      {
        key: 'deal_title',
        label: 'Сделка',
        type: 'string',
        sensitivity: 'operational',
        description: 'Название сделки или продления.',
        sourceColumn: 'deals.title',
      },
      {
        key: 'team_name',
        label: 'Команда',
        type: 'enum',
        sensitivity: 'operational',
        description: 'Ответственное подразделение.',
        sourceColumn: 'teams.display_name',
      },
      {
        key: 'deal_status',
        label: 'Статус сделки',
        type: 'enum',
        sensitivity: 'operational',
        description: 'won (выиграна), active (в работе), lost (потеряна).',
        sourceColumn: 'deals.stage_kind',
      },
      {
        key: 'lead_source',
        label: 'Источник обращения',
        type: 'string',
        sensitivity: 'operational',
        description: 'Канал первичного контакта с клиентом.',
        sourceColumn: 'deals.attribution_channel',
      },
      {
        key: 'amount_minor',
        label: 'Сумма сделки',
        type: 'money',
        sensitivity: 'financial',
        description: 'Денежная сумма в минорных единицах (копейки). Доступна только руководителю.',
        sourceColumn: 'deals.amount_minor',
      },
      {
        key: 'margin_minor',
        label: 'Валовая маржа',
        type: 'money',
        sensitivity: 'financial',
        description: 'Расчётная маржа по сделке в копейках. Доступна только руководителю.',
        sourceColumn: 'finance.deal_margin_minor',
      },
    ],
  },
  {
    id: 'ds-operations-sla',
    title: 'Операционная активность и SLA',
    description: 'Время первого ответа, количество закрытых задач и фиксация нарушений SLA.',
    owner: 'Операционный офис',
    sourceSystem: 'Задачи и обращения (демо)',
    sourceTable: 'ops_sla_daily_demo',
    freshness: 'fresh',
    updatedAtLabel: '23 дек 2026, 02:30 UTC',
    updatedAtIso: '2026-12-23T02:30:00Z',
    freshnessAgeLabel: '30 мин назад',
    freshnessSlaLabel: 'До 2 часов',
    refreshSchedule: 'Каждый час',
    managerAccessLabel: 'Полный доступ: операционные поля и детализация',
    employeeAccessLabel: 'Полный доступ: финансовые поля отсутствуют',
    rowScopeNote: 'Агрегат по активностям сделок и обращений (демо)',
    containsFinance: false,
    fields: [
      {
        key: 'team_name',
        label: 'Команда',
        type: 'enum',
        sensitivity: 'operational',
        description: 'Команда обработки обращения.',
        sourceColumn: 'ops.team_name',
      },
      {
        key: 'response_minutes',
        label: 'Время ответа (мин)',
        type: 'number',
        sensitivity: 'operational',
        description: 'Минуты до первого содержательного ответа.',
        sourceColumn: 'ops.first_response_min',
      },
      {
        key: 'tasks_closed',
        label: 'Закрытые задачи',
        type: 'number',
        sensitivity: 'operational',
        description: 'Количество завершённых задач по сделке.',
        sourceColumn: 'tasks.closed_count',
      },
      {
        key: 'sla_breached',
        label: 'Нарушение SLA',
        type: 'enum',
        sensitivity: 'operational',
        description: 'Признак превышения целевого времени реакции.',
        sourceColumn: 'ops.sla_breached',
      },
    ],
  },
  {
    id: 'ds-marketing-costs',
    title: 'Расходы и атрибуция каналов',
    description: 'Импортированный срез затрат на привлечение и привязка обращений к каналам.',
    owner: 'Отдел маркетинга',
    sourceSystem: 'Рекламные кабинеты CSV (демо)',
    sourceTable: 'mkt_channel_cost_demo',
    freshness: 'stale',
    updatedAtLabel: '20 дек 2026, 20:00 UTC',
    updatedAtIso: '2026-12-20T20:00:00Z',
    freshnessAgeLabel: '54 ч назад',
    freshnessSlaLabel: 'До 24 часов',
    staleReason: 'Выгрузка CSV задержана на 30 ч сверх SLA. Значения затрат могут быть неполными.',
    refreshSchedule: 'Ежедневно в 04:00 UTC (последний запуск пропущен)',
    managerAccessLabel: 'Чтение с предупреждением об устаревании; экспорт помечается как устаревший',
    employeeAccessLabel: 'Ограничен: поле cost_minor скрыто; экспорт финансового среза запрещён',
    rowScopeNote: 'Связано с демо-строками атрибуции; устаревший источник',
    containsFinance: true,
    fields: [
      {
        key: 'lead_source',
        label: 'Канал атрибуции',
        type: 'string',
        sensitivity: 'operational',
        description: 'Канал привлечения, связанный со сделкой.',
        sourceColumn: 'mkt.channel_name',
      },
      {
        key: 'cost_minor',
        label: 'Расходы на привлечение',
        type: 'money',
        sensitivity: 'financial',
        description: 'Сумма затрат по каналу в копейках. Доступна только руководителю.',
        sourceColumn: 'mkt.cost_minor',
      },
      {
        key: 'updated_date',
        label: 'Дата выгрузки',
        type: 'timestamp',
        sensitivity: 'operational',
        description: 'Дата последней зафиксированной строки в CSV.',
        sourceColumn: 'mkt.batch_date',
      },
    ],
  },
]

export const BI_WIDGETS: readonly BiWidgetDef[] = [
  {
    id: 'w-revenue',
    dashboardId: 'sales-overview',
    title: 'Выручка (выигранные сделки)',
    description: 'Сумма amount_minor по выигранным сделкам в выбранном фильтре.',
    datasetId: 'ds-sales-deals',
    sourceFields: ['deal_status', 'team_name', 'amount_minor'],
    formulaNote: 'SUM(amount_minor) WHERE deal_status = "won"',
    unit: '₽',
    format: 'currency',
    importance: 1,
    requiresFinance: true,
    chartLabel: 'Распределение выручки по командам',
  },
  {
    id: 'w-won-deals',
    dashboardId: 'sales-overview',
    title: 'Выигранные сделки',
    description: 'Количество успешно закрытых сделок за выбранный период.',
    datasetId: 'ds-sales-deals',
    sourceFields: ['deal_id', 'deal_status', 'team_name'],
    formulaNote: 'COUNT(deal_id) WHERE deal_status = "won"',
    unit: 'сд.',
    format: 'count',
    importance: 2,
    requiresFinance: false,
    chartLabel: 'Выигранные сделки по командам',
  },
  {
    id: 'w-avg-check',
    dashboardId: 'sales-overview',
    title: 'Средний чек',
    description: 'Средняя сумма одной выигранной сделки.',
    datasetId: 'ds-sales-deals',
    sourceFields: ['deal_status', 'amount_minor'],
    formulaNote: 'SUM(amount_minor) / COUNT(won)',
    unit: '₽',
    format: 'currency',
    importance: 3,
    requiresFinance: true,
    chartLabel: 'Средний чек по командам',
  },
  {
    id: 'w-gross-margin',
    dashboardId: 'sales-overview',
    title: 'Маржинальность',
    description: 'Доля валовой маржи в сумме выигранных сделок.',
    datasetId: 'ds-sales-deals',
    sourceFields: ['amount_minor', 'margin_minor', 'deal_status'],
    formulaNote: 'SUM(margin_minor) / SUM(amount_minor) × 100%',
    unit: '%',
    format: 'percent',
    importance: 4,
    requiresFinance: true,
    chartLabel: 'Маржинальность по командам',
  },
  {
    id: 'w-marketing-cost',
    dashboardId: 'sales-overview',
    title: 'Затраты на привлечение',
    description: 'Расходы маркетинга из CSV-импорта (набор помечен как устаревший).',
    datasetId: 'ds-marketing-costs',
    sourceFields: ['lead_source', 'cost_minor', 'updated_date'],
    formulaNote: 'SUM(cost_minor)',
    unit: '₽',
    format: 'currency',
    importance: 5,
    requiresFinance: true,
    chartLabel: 'Затраты по каналам (устаревшие данные)',
  },
  {
    id: 'w-active-deals',
    dashboardId: 'sales-overview',
    title: 'Сделки в работе',
    description: 'Текущее число открытых сделок в выбранном срезе.',
    datasetId: 'ds-sales-deals',
    sourceFields: ['deal_id', 'deal_status', 'team_name'],
    formulaNote: 'COUNT(deal_id) WHERE deal_status = "active"',
    unit: 'сд.',
    format: 'count',
    importance: 6,
    requiresFinance: false,
    chartLabel: 'Активные сделки по командам',
  },
  {
    id: 'w-avg-response',
    dashboardId: 'ops-efficiency',
    title: 'Среднее время ответа',
    description: 'Среднее время первого содержательного ответа по обращениям.',
    datasetId: 'ds-operations-sla',
    sourceFields: ['team_name', 'response_minutes', 'sla_breached'],
    formulaNote: 'AVG(response_minutes)',
    unit: 'мин',
    format: 'minutes',
    importance: 1,
    requiresFinance: false,
    chartLabel: 'Время ответа по командам',
  },
  {
    id: 'w-closed-tasks',
    dashboardId: 'ops-efficiency',
    title: 'Закрытые задачи',
    description: 'Суммарное количество завершённых задач по выбранным командам.',
    datasetId: 'ds-operations-sla',
    sourceFields: ['team_name', 'tasks_closed'],
    formulaNote: 'SUM(tasks_closed)',
    unit: 'задач',
    format: 'count',
    importance: 2,
    requiresFinance: false,
    chartLabel: 'Закрытые задачи по командам',
  },
  {
    id: 'w-attributed-leads',
    dashboardId: 'ops-efficiency',
    title: 'Атрибутированные обращения',
    description: 'Число обращений с заполненным каналом (из устаревшего набора).',
    datasetId: 'ds-marketing-costs',
    sourceFields: ['lead_source', 'updated_date'],
    formulaNote: 'COUNT(deal_id) WHERE lead_source IS NOT NULL',
    unit: 'обр.',
    format: 'count',
    importance: 3,
    requiresFinance: false,
    chartLabel: 'Обращения по каналам',
  },
]

/**
 * Deterministic demo dataset. All values in kopecks (minor units) are stored as integer strings.
 * Numbers are intentionally distinct per team and period so filtering clearly changes KPIs and tables.
 */
export const BI_DEMO_ROWS: readonly BiDemoRow[] = [
  // CURRENT PERIOD — 7d (rank 1)
  {
    id: 'D-101',
    dealTitle: 'Поставка лицензий «Север-Энерго»',
    teamId: 'sales_a',
    teamName: 'Продажи · Север',
    slice: 'current',
    periodRank: 1,
    status: 'won',
    leadSource: 'Поиск',
    responseMinutes: 18,
    tasksClosed: 11,
    slaBreached: false,
    amountMinor: '48500000',
    marginMinor: '19400000',
    costMinor: '3200000',
    updatedDate: '2026-12-22',
  },
  {
    id: 'D-102',
    dealTitle: 'Продление контракта «ТехноЦентр»',
    teamId: 'sales_b',
    teamName: 'Продажи · Центр',
    slice: 'current',
    periodRank: 1,
    status: 'won',
    leadSource: 'Партнёры',
    responseMinutes: 24,
    tasksClosed: 8,
    slaBreached: false,
    amountMinor: '31200000',
    marginMinor: '12100000',
    costMinor: '1850000',
    updatedDate: '2026-12-21',
  },
  {
    id: 'D-103',
    dealTitle: 'Доп. пакет поддержки «Вектор»',
    teamId: 'support',
    teamName: 'Поддержка и продления',
    slice: 'current',
    periodRank: 1,
    status: 'active',
    leadSource: 'Рекомендация',
    responseMinutes: 12,
    tasksClosed: 14,
    slaBreached: false,
    amountMinor: '9500000',
    marginMinor: '4200000',
    costMinor: '450000',
    updatedDate: '2026-12-23',
  },
  // CURRENT PERIOD — 30d (rank 2)
  {
    id: 'D-104',
    dealTitle: 'Внедрение CRM «БалтЛогистика»',
    teamId: 'sales_a',
    teamName: 'Продажи · Север',
    slice: 'current',
    periodRank: 2,
    status: 'won',
    leadSource: 'Поиск',
    responseMinutes: 29,
    tasksClosed: 16,
    slaBreached: false,
    amountMinor: '74000000',
    marginMinor: '29600000',
    costMinor: '5100000',
    updatedDate: '2026-12-10',
  },
  {
    id: 'D-105',
    dealTitle: 'Пилот склада «Меридиан»',
    teamId: 'sales_b',
    teamName: 'Продажи · Центр',
    slice: 'current',
    periodRank: 2,
    status: 'active',
    leadSource: 'Вебинар',
    responseMinutes: 46,
    tasksClosed: 9,
    slaBreached: true,
    amountMinor: '42000000',
    marginMinor: '14700000',
    costMinor: '2900000',
    updatedDate: '2026-12-08',
  },
  {
    id: 'D-106',
    dealTitle: 'Годовое сопровождение «Альфа»',
    teamId: 'support',
    teamName: 'Поддержка и продления',
    slice: 'current',
    periodRank: 2,
    status: 'won',
    leadSource: 'Рекомендация',
    responseMinutes: 15,
    tasksClosed: 19,
    slaBreached: false,
    amountMinor: '22500000',
    marginMinor: '10125000',
    costMinor: '600000',
    updatedDate: '2026-12-03',
  },
  // CURRENT PERIOD — quarter (rank 3)
  {
    id: 'D-107',
    dealTitle: 'Мультиофис «ПромСинтез»',
    teamId: 'sales_a',
    teamName: 'Продажи · Север',
    slice: 'current',
    periodRank: 3,
    status: 'won',
    leadSource: 'Партнёры',
    responseMinutes: 35,
    tasksClosed: 22,
    slaBreached: true,
    amountMinor: '118000000',
    marginMinor: '41300000',
    costMinor: '7400000',
    updatedDate: '2026-11-11',
  },
  {
    id: 'D-108',
    dealTitle: 'Миграция архива «Сфера»',
    teamId: 'sales_b',
    teamName: 'Продажи · Центр',
    slice: 'current',
    periodRank: 3,
    status: 'lost',
    leadSource: 'Вебинар',
    responseMinutes: 52,
    tasksClosed: 6,
    slaBreached: true,
    amountMinor: '28000000',
    marginMinor: '8400000',
    costMinor: '2100000',
    updatedDate: '2026-10-25',
  },

  // PREVIOUS PERIOD — comparable baselines
  {
    id: 'P-101',
    dealTitle: 'Продление «Север-Энерго» (прошл.)',
    teamId: 'sales_a',
    teamName: 'Продажи · Север',
    slice: 'previous',
    periodRank: 1,
    status: 'won',
    leadSource: 'Поиск',
    responseMinutes: 22,
    tasksClosed: 9,
    slaBreached: false,
    amountMinor: '41000000',
    marginMinor: '15580000',
    costMinor: '3000000',
    updatedDate: '2026-12-14',
  },
  {
    id: 'P-102',
    dealTitle: 'Лицензии «Дельта» (прошл.)',
    teamId: 'sales_b',
    teamName: 'Продажи · Центр',
    slice: 'previous',
    periodRank: 1,
    status: 'won',
    leadSource: 'Партнёры',
    responseMinutes: 27,
    tasksClosed: 7,
    slaBreached: false,
    amountMinor: '29000000',
    marginMinor: '10440000',
    costMinor: '1950000',
    updatedDate: '2026-12-13',
  },
  {
    id: 'P-103',
    dealTitle: 'Поддержка «Кварц» (прошл.)',
    teamId: 'support',
    teamName: 'Поддержка и продления',
    slice: 'previous',
    periodRank: 1,
    status: 'active',
    leadSource: 'Рекомендация',
    responseMinutes: 14,
    tasksClosed: 11,
    slaBreached: false,
    amountMinor: '8000000',
    marginMinor: '3200000',
    costMinor: '400000',
    updatedDate: '2026-12-12',
  },
  {
    id: 'P-104',
    dealTitle: 'Интеграция «Омега» (прошл.)',
    teamId: 'sales_a',
    teamName: 'Продажи · Север',
    slice: 'previous',
    periodRank: 2,
    status: 'won',
    leadSource: 'Поиск',
    responseMinutes: 33,
    tasksClosed: 13,
    slaBreached: true,
    amountMinor: '62000000',
    marginMinor: '22940000',
    costMinor: '4900000',
    updatedDate: '2026-11-28',
  },
  {
    id: 'P-105',
    dealTitle: 'Каталог «Рассвет» (прошл.)',
    teamId: 'sales_b',
    teamName: 'Продажи · Центр',
    slice: 'previous',
    periodRank: 2,
    status: 'active',
    leadSource: 'Вебинар',
    responseMinutes: 40,
    tasksClosed: 8,
    slaBreached: false,
    amountMinor: '38000000',
    marginMinor: '12920000',
    costMinor: '2600000',
    updatedDate: '2026-11-24',
  },
  {
    id: 'P-106',
    dealTitle: 'Поддержка «Бета» (прошл.)',
    teamId: 'support',
    teamName: 'Поддержка и продления',
    slice: 'previous',
    periodRank: 2,
    status: 'won',
    leadSource: 'Рекомендация',
    responseMinutes: 17,
    tasksClosed: 16,
    slaBreached: false,
    amountMinor: '19000000',
    marginMinor: '7980000',
    costMinor: '550000',
    updatedDate: '2026-11-19',
  },
  {
    id: 'P-107',
    dealTitle: 'Корпоративный пакет «Норд» (прошл.)',
    teamId: 'sales_a',
    teamName: 'Продажи · Север',
    slice: 'previous',
    periodRank: 3,
    status: 'won',
    leadSource: 'Партнёры',
    responseMinutes: 38,
    tasksClosed: 20,
    slaBreached: true,
    amountMinor: '98000000',
    marginMinor: '33320000',
    costMinor: '7100000',
    updatedDate: '2026-10-05',
  },
  {
    id: 'P-108',
    dealTitle: 'Аудит «Орион» (прошл.)',
    teamId: 'sales_b',
    teamName: 'Продажи · Центр',
    slice: 'previous',
    periodRank: 3,
    status: 'lost',
    leadSource: 'Вебинар',
    responseMinutes: 48,
    tasksClosed: 5,
    slaBreached: true,
    amountMinor: '22000000',
    marginMinor: '6160000',
    costMinor: '2000000',
    updatedDate: '2026-09-29',
  },
]

const PERIOD_RANK_MAP: Readonly<Record<BiPeriodId, number>> = {
  '7d': 1,
  '30d': 2,
  quarter: 3,
}

const DEAL_STATUS_LABELS: Readonly<Record<BiDealStatus, string>> = {
  won: 'Выиграна',
  active: 'В работе',
  lost: 'Потеряна',
}

export function getDealStatusLabel(status: BiDealStatus): string {
  return DEAL_STATUS_LABELS[status]
}

export function parseMinorBigInt(raw: string): bigint {
  return BigInt(raw)
}

export function formatMinorRub(minor: bigint): string {
  const negative = minor < 0n
  const abs = negative ? -minor : minor
  const whole = abs / 100n
  const frac = abs % 100n
  const grouped = whole.toString().replace(/\B(?=(\d{3})+(?!\d))/g, '\u00A0')
  const suffix = frac === 0n ? '' : `,${frac.toString().padStart(2, '0')}`
  return `${negative ? '−' : ''}${grouped}${suffix}\u00A0₽`
}

export function formatPercentTenths(basisPoints: number): string {
  const rounded = Math.round(basisPoints) / 10
  return `${rounded.toFixed(1).replace('.', ',')}\u00A0%`
}

export function canViewField(role: BiRoleId, sensitivity: BiFieldSensitivity): boolean {
  if (sensitivity === 'operational') return true
  return role === 'manager'
}

export function canViewWidget(role: BiRoleId, widget: BiWidgetDef): boolean {
  if (!widget.requiresFinance) return true
  return role === 'manager'
}

export function canExportDataset(role: BiRoleId, dataset: BiDatasetDef, includeFinance: boolean): boolean {
  if (role === 'manager') return true
  if (dataset.containsFinance && includeFinance) return false
  return true
}

export function filterDemoRows(
  rows: readonly BiDemoRow[],
  options: { period: BiPeriodId; team: BiTeamId; slice: 'current' | 'previous' },
): BiDemoRow[] {
  const maxRank = PERIOD_RANK_MAP[options.period]
  return rows.filter((row) => {
    if (row.slice !== options.slice) return false
    if (row.periodRank > maxRank) return false
    if (options.team !== 'all' && row.teamId !== options.team) return false
    return true
  })
}

function sumMinor(rows: readonly BiDemoRow[], pick: (row: BiDemoRow) => string): bigint {
  let acc = 0n
  for (const row of rows) {
    acc += parseMinorBigInt(pick(row))
  }
  return acc
}

function computeDeltaPercent(current: number, previous: number): {
  text: string
  direction: 'up' | 'down' | 'flat' | 'neutral'
} {
  if (previous === 0) {
    return current === 0
      ? { text: '0,0\u00A0%', direction: 'flat' }
      : { text: 'н/д', direction: 'neutral' }
  }
  const pct = ((current - previous) / Math.abs(previous)) * 100
  if (Math.abs(pct) < 0.05) return { text: '0,0\u00A0%', direction: 'flat' }
  const sign = pct > 0 ? '+' : '−'
  return {
    text: `${sign}${Math.abs(pct).toFixed(1).replace('.', ',')}\u00A0%`,
    direction: pct > 0 ? 'up' : 'down',
  }
}

function buildTeamSeries(
  rows: readonly BiDemoRow[],
  widget: BiWidgetDef,
): BiChartDatum[] {
  const isChannelWidget = widget.id === 'w-marketing-cost' || widget.id === 'w-attributed-leads'
  const buckets = new Map<string, { label: string; rows: BiDemoRow[] }>()
  for (const row of rows) {
    const key = isChannelWidget ? row.leadSource : row.teamId
    const label = isChannelWidget ? row.leadSource : row.teamName
    const existing = buckets.get(key)
    if (existing) {
      existing.rows.push(row)
    } else {
      buckets.set(key, { label, rows: [row] })
    }
  }

  const rawItems: Array<{ key: string; label: string; valueRaw: bigint | number; formattedValue: string; barMeasure: number }> = []
  for (const [key, entry] of buckets.entries()) {
    const won = entry.rows.filter((r) => r.status === 'won')
    if (widget.id === 'w-revenue') {
      const val = sumMinor(won, (r) => r.amountMinor)
      rawItems.push({ key, label: entry.label, valueRaw: val, formattedValue: formatMinorRub(val), barMeasure: Number(val) })
    } else if (widget.id === 'w-won-deals') {
      const val = won.length
      rawItems.push({ key, label: entry.label, valueRaw: val, formattedValue: `${val}\u00A0сд.`, barMeasure: val })
    } else if (widget.id === 'w-avg-check') {
      const val = won.length > 0 ? sumMinor(won, (r) => r.amountMinor) / BigInt(won.length) : 0n
      rawItems.push({ key, label: entry.label, valueRaw: val, formattedValue: won.length > 0 ? formatMinorRub(val) : '—', barMeasure: Number(val) })
    } else if (widget.id === 'w-gross-margin') {
      const rev = sumMinor(won, (r) => r.amountMinor)
      const mar = sumMinor(won, (r) => r.marginMinor)
      const tenths = rev > 0n ? Number((mar * 1000n) / rev) : 0
      rawItems.push({ key, label: entry.label, valueRaw: tenths, formattedValue: rev > 0n ? formatPercentTenths(tenths) : '—', barMeasure: Math.max(0, tenths) })
    } else if (widget.id === 'w-marketing-cost') {
      const val = sumMinor(entry.rows, (r) => r.costMinor)
      rawItems.push({ key, label: entry.label, valueRaw: val, formattedValue: formatMinorRub(val), barMeasure: Number(val) })
    } else if (widget.id === 'w-active-deals') {
      const val = entry.rows.filter((r) => r.status === 'active').length
      rawItems.push({ key, label: entry.label, valueRaw: val, formattedValue: `${val}\u00A0сд.`, barMeasure: val })
    } else if (widget.id === 'w-avg-response') {
      const total = entry.rows.reduce((acc, r) => acc + r.responseMinutes, 0)
      const val = entry.rows.length > 0 ? Math.round(total / entry.rows.length) : 0
      rawItems.push({ key, label: entry.label, valueRaw: val, formattedValue: entry.rows.length > 0 ? `${val}\u00A0мин` : '—', barMeasure: val })
    } else if (widget.id === 'w-closed-tasks') {
      const val = entry.rows.reduce((acc, r) => acc + r.tasksClosed, 0)
      rawItems.push({ key, label: entry.label, valueRaw: val, formattedValue: `${val}\u00A0задач`, barMeasure: val })
    } else {
      const val = entry.rows.length
      rawItems.push({ key, label: entry.label, valueRaw: val, formattedValue: `${val}\u00A0обр.`, barMeasure: val })
    }
  }

  const maxMeasure = rawItems.reduce((max, item) => Math.max(max, item.barMeasure), 0)
  return rawItems.map((item) => ({
    key: item.key,
    label: item.label,
    valueRaw: item.valueRaw,
    formattedValue: item.formattedValue,
    ratioPercent: maxMeasure > 0 ? Math.round((item.barMeasure / maxMeasure) * 100) : 0,
  }))
}

export function computeWidgetView(
  widget: BiWidgetDef,
  currentRows: readonly BiDemoRow[],
  previousRows: readonly BiDemoRow[],
  role: BiRoleId,
  datasets: readonly BiDatasetDef[] = BI_DATASETS,
): BiComputedWidget {
  const dataset = datasets.find((d) => d.id === widget.datasetId) ?? datasets[0]!
  const restricted = !canViewWidget(role, widget)
  const isStale = dataset.freshness === 'stale'

  if (restricted) {
    return {
      def: widget,
      dataset,
      restricted: true,
      restrictionReason: 'Нет доступа к финансовым полям для роли «Сотрудник»',
      isStale,
      valueText: 'Скрыто по правам роли',
      rawNumericValue: null,
      previousText: 'Скрыто',
      deltaText: 'Нет доступа',
      deltaDirection: 'neutral',
      rowCount: 0,
      series: [],
    }
  }

  const curWon = currentRows.filter((r) => r.status === 'won')
  const prevWon = previousRows.filter((r) => r.status === 'won')

  let valueText = '—'
  let rawNumericValue: bigint | number = 0
  let previousText = '—'
  let delta = { text: '0,0\u00A0%', direction: 'flat' as 'up' | 'down' | 'flat' | 'neutral' }
  let rowCount = currentRows.length

  if (widget.id === 'w-revenue') {
    const cur = sumMinor(curWon, (r) => r.amountMinor)
    const prev = sumMinor(prevWon, (r) => r.amountMinor)
    rawNumericValue = cur
    valueText = formatMinorRub(cur)
    previousText = formatMinorRub(prev)
    delta = computeDeltaPercent(Number(cur), Number(prev))
    rowCount = curWon.length
  } else if (widget.id === 'w-won-deals') {
    const cur = curWon.length
    const prev = prevWon.length
    rawNumericValue = cur
    valueText = `${cur}\u00A0сд.`
    previousText = `${prev}\u00A0сд.`
    delta = computeDeltaPercent(cur, prev)
    rowCount = curWon.length
  } else if (widget.id === 'w-avg-check') {
    const cur = curWon.length > 0 ? sumMinor(curWon, (r) => r.amountMinor) / BigInt(curWon.length) : 0n
    const prev = prevWon.length > 0 ? sumMinor(prevWon, (r) => r.amountMinor) / BigInt(prevWon.length) : 0n
    rawNumericValue = cur
    valueText = curWon.length > 0 ? formatMinorRub(cur) : '—'
    previousText = prevWon.length > 0 ? formatMinorRub(prev) : '—'
    delta = computeDeltaPercent(Number(cur), Number(prev))
    rowCount = curWon.length
  } else if (widget.id === 'w-gross-margin') {
    const curRev = sumMinor(curWon, (r) => r.amountMinor)
    const curMar = sumMinor(curWon, (r) => r.marginMinor)
    const prevRev = sumMinor(prevWon, (r) => r.amountMinor)
    const prevMar = sumMinor(prevWon, (r) => r.marginMinor)
    const curTenths = curRev > 0n ? Number((curMar * 1000n) / curRev) : 0
    const prevTenths = prevRev > 0n ? Number((prevMar * 1000n) / prevRev) : 0
    rawNumericValue = curTenths
    valueText = curRev > 0n ? formatPercentTenths(curTenths) : '—'
    previousText = prevRev > 0n ? formatPercentTenths(prevTenths) : '—'
    const diffPts = (curTenths - prevTenths) / 10
    delta = Math.abs(diffPts) < 0.05
      ? { text: '0,0\u00A0п.п.', direction: 'flat' }
      : {
          text: `${diffPts > 0 ? '+' : '−'}${Math.abs(diffPts).toFixed(1).replace('.', ',')}\u00A0п.п.`,
          direction: diffPts > 0 ? 'up' : 'down',
        }
    rowCount = curWon.length
  } else if (widget.id === 'w-marketing-cost') {
    const cur = sumMinor(currentRows, (r) => r.costMinor)
    const prev = sumMinor(previousRows, (r) => r.costMinor)
    rawNumericValue = cur
    valueText = formatMinorRub(cur)
    previousText = formatMinorRub(prev)
    delta = computeDeltaPercent(Number(cur), Number(prev))
  } else if (widget.id === 'w-active-deals') {
    const cur = currentRows.filter((r) => r.status === 'active').length
    const prev = previousRows.filter((r) => r.status === 'active').length
    rawNumericValue = cur
    valueText = `${cur}\u00A0сд.`
    previousText = `${prev}\u00A0сд.`
    delta = computeDeltaPercent(cur, prev)
    rowCount = cur
  } else if (widget.id === 'w-avg-response') {
    const curTotal = currentRows.reduce((acc, r) => acc + r.responseMinutes, 0)
    const prevTotal = previousRows.reduce((acc, r) => acc + r.responseMinutes, 0)
    const cur = currentRows.length > 0 ? Math.round(curTotal / currentRows.length) : 0
    const prev = previousRows.length > 0 ? Math.round(prevTotal / previousRows.length) : 0
    rawNumericValue = cur
    valueText = currentRows.length > 0 ? `${cur}\u00A0мин` : '—'
    previousText = previousRows.length > 0 ? `${prev}\u00A0мин` : '—'
    delta = computeDeltaPercent(cur, prev)
  } else if (widget.id === 'w-closed-tasks') {
    const cur = currentRows.reduce((acc, r) => acc + r.tasksClosed, 0)
    const prev = previousRows.reduce((acc, r) => acc + r.tasksClosed, 0)
    rawNumericValue = cur
    valueText = `${cur}\u00A0задач`
    previousText = `${prev}\u00A0задач`
    delta = computeDeltaPercent(cur, prev)
  } else {
    const cur = currentRows.length
    const prev = previousRows.length
    rawNumericValue = cur
    valueText = `${cur}\u00A0обр.`
    previousText = `${prev}\u00A0обр.`
    delta = computeDeltaPercent(cur, prev)
  }

  return {
    def: widget,
    dataset,
    restricted: false,
    restrictionReason: null,
    isStale,
    valueText,
    rawNumericValue,
    previousText,
    deltaText: delta.text,
    deltaDirection: delta.direction,
    rowCount,
    series: buildTeamSeries(currentRows, widget),
  }
}
</script>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'

const props = withDefaults(defineProps<{
  initialTab?: BiTab
  initialRole?: BiRoleId
  initialPeriod?: BiPeriodId
  initialTeam?: BiTeamId
}>(), {
  initialTab: 'dashboards',
  initialRole: 'manager',
  initialPeriod: '30d',
  initialTeam: 'all',
})

const emit = defineEmits<{
  (e: 'update:tab', value: BiTab): void
  (e: 'update:role', value: BiRoleId): void
}>()

const activeTab = ref<BiTab>(props.initialTab)
const activeRole = ref<BiRoleId>(props.initialRole)
const activeDashboardId = ref<string>(BI_DASHBOARDS[0]!.id)
const activePeriod = ref<BiPeriodId>(props.initialPeriod)
const activeTeam = ref<BiTeamId>(props.initialTeam)
const selectedWidgetId = ref<string | null>(null)
const selectedDatasetId = ref<string>(BI_DATASETS[0]!.id)
const widgetTableOpen = ref<Record<string, boolean>>({})
const exportNotice = ref<{ tone: 'info' | 'denied'; text: string } | null>(null)

watch(() => props.initialTab, (next) => {
  activeTab.value = next
})

watch(activeRole, (next) => {
  emit('update:role', next)
  exportNotice.value = null
  if (next === 'employee' && selectedWidgetId.value) {
    const widget = BI_WIDGETS.find((w) => w.id === selectedWidgetId.value)
    if (widget?.requiresFinance) {
      selectedWidgetId.value = null
    }
  }
})

const roleMeta = computed<BiRoleOption>(() =>
  BI_ROLES.find((r) => r.id === activeRole.value) ?? BI_ROLES[0]!,
)

const periodMeta = computed<BiPeriodOption>(() =>
  BI_PERIODS.find((p) => p.id === activePeriod.value) ?? BI_PERIODS[1]!,
)

const currentDashboard = computed<BiDashboardDef>(() =>
  BI_DASHBOARDS.find((d) => d.id === activeDashboardId.value) ?? BI_DASHBOARDS[0]!,
)

const currentRows = computed<BiDemoRow[]>(() =>
  filterDemoRows(BI_DEMO_ROWS, {
    period: activePeriod.value,
    team: activeTeam.value,
    slice: 'current',
  }),
)

const previousRows = computed<BiDemoRow[]>(() =>
  filterDemoRows(BI_DEMO_ROWS, {
    period: activePeriod.value,
    team: activeTeam.value,
    slice: 'previous',
  }),
)

const dashboardWidgets = computed<BiComputedWidget[]>(() =>
  BI_WIDGETS
    .filter((w) => w.dashboardId === activeDashboardId.value)
    .sort((a, b) => a.importance - b.importance)
    .map((w) => computeWidgetView(w, currentRows.value, previousRows.value, activeRole.value)),
)

const hiddenFinanceWidgetCount = computed(() =>
  dashboardWidgets.value.filter((w) => w.restricted).length,
)

const staleWidgetCount = computed(() =>
  dashboardWidgets.value.filter((w) => w.isStale).length,
)

const activeDrilldownWidget = computed<BiComputedWidget | null>(() => {
  if (!selectedWidgetId.value) return null
  return dashboardWidgets.value.find((w) => w.def.id === selectedWidgetId.value) ?? null
})

const drilldownRows = computed<BiDemoRow[]>(() => {
  const widget = activeDrilldownWidget.value
  if (!widget || widget.restricted) return []
  if (widget.def.id === 'w-revenue' || widget.def.id === 'w-won-deals' || widget.def.id === 'w-avg-check' || widget.def.id === 'w-gross-margin') {
    return currentRows.value.filter((r) => r.status === 'won')
  }
  if (widget.def.id === 'w-active-deals') {
    return currentRows.value.filter((r) => r.status === 'active')
  }
  return currentRows.value
})

const selectedDataset = computed<BiDatasetDef>(() =>
  BI_DATASETS.find((d) => d.id === selectedDatasetId.value) ?? BI_DATASETS[0]!,
)

const selectedDatasetWidgets = computed<BiWidgetDef[]>(() =>
  BI_WIDGETS.filter((w) => w.datasetId === selectedDataset.value.id),
)

const visibleFieldCount = computed(() =>
  selectedDataset.value.fields.filter((f) => canViewField(activeRole.value, f.sensitivity)).length,
)

const hiddenFieldCount = computed(() =>
  selectedDataset.value.fields.length - visibleFieldCount.value,
)

const drilldownSumAmountMinor = computed(() =>
  drilldownRows.value.reduce((acc, r) => acc + parseMinorBigInt(r.amountMinor), 0n),
)

const drilldownSumMarginMinor = computed(() =>
  drilldownRows.value.reduce((acc, r) => acc + parseMinorBigInt(r.marginMinor), 0n),
)

const drilldownSumCostMinor = computed(() =>
  drilldownRows.value.reduce((acc, r) => acc + parseMinorBigInt(r.costMinor), 0n),
)

const widgetsUsingDataset = (datasetId: string): BiWidgetDef[] =>
  BI_WIDGETS.filter((w) => w.datasetId === datasetId)

function selectTab(tab: BiTab) {
  activeTab.value = tab
  exportNotice.value = null
  emit('update:tab', tab)
}

function selectRole(role: BiRoleId) {
  activeRole.value = role
}

function toggleWidgetTable(widgetId: string) {
  widgetTableOpen.value = {
    ...widgetTableOpen.value,
    [widgetId]: !widgetTableOpen.value[widgetId],
  }
}

function openDrilldown(widget: BiComputedWidget) {
  if (widget.restricted) {
    exportNotice.value = {
      tone: 'denied',
      text: 'Детализация заблокирована: роль «Сотрудник» не имеет доступа к финансовым полям.',
    }
    return
  }
  selectedWidgetId.value = widget.def.id
  exportNotice.value = null
}

function inspectDatasetFromWidget(datasetId: string) {
  selectedDatasetId.value = datasetId
  selectTab('datasets')
}

function simulateExport(dataset: BiDatasetDef) {
  if (!canExportDataset(activeRole.value, dataset, true)) {
    exportNotice.value = {
      tone: 'denied',
      text: `Экспорт набора «${dataset.title}» запрещён: для роли «Сотрудник» финансовые поля закрыты.`,
    }
    return
  }
  if (dataset.freshness === 'stale') {
    exportNotice.value = {
      tone: 'info',
      text: `Демо-экспорт «${dataset.title}» не отправляется на сервер. Предупреждение: набор устарел (${dataset.freshnessAgeLabel}).`,
    }
    return
  }
  exportNotice.value = {
    tone: 'info',
    text: `Демо-экспорт «${dataset.title}» (макет): файл не формируется, сетевых запросов 0.`,
  }
}

function formatFieldType(type: BiDatasetFieldDef['type']): string {
  switch (type) {
    case 'string': return 'Строка'
    case 'number': return 'Число'
    case 'money': return 'Деньги (коп.)'
    case 'enum': return 'Справочник'
    case 'timestamp': return 'Дата/время'
  }
}
</script>

<template>
  <section class="bi-studio" data-testid="bi-studio-root">
    <!-- Explicit prototype honesty banner -->
    <header class="bi-banner" role="status" data-testid="bi-prototype-banner">
      <div class="bi-banner-copy">
        <span class="bi-banner-pill">МАКЕТ</span>
        <strong>{{ BI_PROTOTYPE_BANNER }}</strong>
        <span class="bi-banner-sub">
          Все показатели считаются локально из фиксированного демо-среза в памяти. Сетевых запросов и реальных выгрузок нет.
        </span>
      </div>
      <span class="bi-banner-chip" data-testid="bi-network-badge">0 API-запросов</span>
    </header>

    <!-- Page header + Role comparison switcher -->
    <div class="bi-topbar">
      <div class="bi-heading">
        <h1>Аналитика: дашборды и наборы данных</h1>
        <p>Происхождение каждого показателя, свежесть источника и матрица видимости по ролям.</p>
      </div>

      <div class="bi-role-panel" aria-label="Сравнение ролей">
        <span class="bi-role-label">Предпросмотр роли:</span>
        <div class="bi-role-switch" role="group" aria-label="Переключатель роли">
          <button
            v-for="role in BI_ROLES"
            :key="role.id"
            type="button"
            class="bi-role-btn"
            :class="{ 'is-active': activeRole === role.id }"
            :aria-pressed="activeRole === role.id"
            :data-testid="`bi-role-${role.id}`"
            @click="selectRole(role.id)"
          >
            <span class="bi-role-btn-title">{{ role.label }}</span>
            <span class="bi-role-btn-badge">{{ role.badge }}</span>
          </button>
        </div>
        <p class="bi-role-hint" data-testid="bi-role-description">
          {{ roleMeta.description }}
        </p>
      </div>
    </div>

    <!-- Primary section tabs -->
    <div class="bi-tabs" role="tablist" aria-label="Разделы BI-макета">
      <button
        type="button"
        role="tab"
        class="bi-tab-btn"
        :class="{ 'is-active': activeTab === 'dashboards' }"
        :aria-selected="activeTab === 'dashboards'"
        data-testid="bi-tab-dashboards"
        @click="selectTab('dashboards')"
      >
        Дашборды
        <span class="bi-tab-count">{{ BI_DASHBOARDS.length }}</span>
      </button>
      <button
        type="button"
        role="tab"
        class="bi-tab-btn"
        :class="{ 'is-active': activeTab === 'datasets' }"
        :aria-selected="activeTab === 'datasets'"
        data-testid="bi-tab-datasets"
        @click="selectTab('datasets')"
      >
        Наборы данных
        <span class="bi-tab-count">{{ BI_DATASETS.length }}</span>
      </button>
    </div>

    <!-- Shared action / denied notice -->
    <div
      v-if="exportNotice"
      class="bi-notice"
      :class="`is-${exportNotice.tone}`"
      role="alert"
      data-testid="bi-notice"
    >
      <span>{{ exportNotice.text }}</span>
      <button type="button" class="bi-link-btn" @click="exportNotice = null">Скрыть</button>
    </div>

    <!-- TAB: DASHBOARDS -->
    <div v-if="activeTab === 'dashboards'" class="bi-panel" data-testid="bi-dashboards-panel">
      <!-- Dashboard registry + shared filters -->
      <div class="bi-controls-bar">
        <div class="bi-dashboard-list" role="group" aria-label="Реестр дашбордов">
          <button
            v-for="dash in BI_DASHBOARDS"
            :key="dash.id"
            type="button"
            class="bi-dash-btn"
            :class="{ 'is-active': activeDashboardId === dash.id }"
            :aria-pressed="activeDashboardId === dash.id"
            :data-testid="`bi-dashboard-${dash.id}`"
            @click="activeDashboardId = dash.id; selectedWidgetId = null"
          >
            <strong>{{ dash.title }}</strong>
            <span>{{ dash.owner }}</span>
          </button>
        </div>

        <div class="bi-filters">
          <label class="bi-filter-field">
            <span>Период</span>
            <select v-model="activePeriod" class="bi-select" data-testid="bi-filter-period">
              <option v-for="period in BI_PERIODS" :key="period.id" :value="period.id">
                {{ period.label }}
              </option>
            </select>
          </label>
          <label class="bi-filter-field">
            <span>Команда</span>
            <select v-model="activeTeam" class="bi-select" data-testid="bi-filter-team">
              <option v-for="team in BI_TEAMS" :key="team.id" :value="team.id">
                {{ team.label }}
              </option>
            </select>
          </label>
        </div>
      </div>

      <!-- Summary status strip -->
      <div class="bi-context-strip">
        <div class="bi-context-item">
          <strong>{{ currentDashboard.title }}</strong>: {{ currentDashboard.description }}
        </div>
        <div class="bi-context-badges">
          <span class="bi-pill is-info" data-testid="bi-filtered-row-count">
            Записей в срезе: {{ currentRows.length }}
          </span>
          <span v-if="staleWidgetCount > 0" class="bi-pill is-warning" data-testid="bi-stale-summary">
            Устаревших виджетов: {{ staleWidgetCount }}
          </span>
          <span
            v-if="hiddenFinanceWidgetCount > 0"
            class="bi-pill is-restricted"
            data-testid="bi-restricted-summary"
          >
            Скрыто по роли: {{ hiddenFinanceWidgetCount }}
          </span>
        </div>
      </div>

      <!-- Widgets grid -->
      <div class="bi-widgets-grid">
        <article
          v-for="item in dashboardWidgets"
          :key="item.def.id"
          class="bi-widget-card"
          :class="{
            'is-restricted': item.restricted,
            'is-stale': item.isStale,
            'is-selected': selectedWidgetId === item.def.id,
          }"
          :data-testid="`bi-widget-${item.def.id}`"
        >
          <div class="bi-widget-head">
            <div>
              <h2 class="bi-widget-title">{{ item.def.title }}</h2>
              <p class="bi-widget-formula">{{ item.def.formulaNote }}</p>
            </div>
            <div class="bi-widget-badges">
              <span v-if="item.def.requiresFinance" class="bi-pill is-finance">Финансы</span>
              <span
                v-if="item.isStale"
                class="bi-pill is-warning"
                :data-testid="`bi-widget-stale-${item.def.id}`"
              >
                Устарел · {{ item.dataset.freshnessAgeLabel }}
              </span>
              <span v-else class="bi-pill is-fresh">
                Свежий · {{ item.dataset.freshnessAgeLabel }}
              </span>
            </div>
          </div>

          <!-- Restricted financial widget state -->
          <div
            v-if="item.restricted"
            class="bi-restricted-box"
            :data-testid="`bi-widget-restricted-${item.def.id}`"
          >
            <strong>Доступ ограничен</strong>
            <p>{{ item.restrictionReason }}</p>
            <p class="bi-muted">
              Детализация и экспорт значений из набора «{{ item.dataset.title }}» заблокированы.
            </p>
          </div>

          <!-- Normal KPI + accessible bar chart / table -->
          <template v-else>
            <div class="bi-widget-value-row">
              <div class="bi-widget-value fx-tabular" :data-testid="`bi-widget-value-${item.def.id}`">
                {{ item.valueText }}
              </div>
              <div class="bi-widget-compare">
                <span
                  class="bi-delta"
                  :class="`is-${item.deltaDirection}`"
                  :data-testid="`bi-widget-delta-${item.def.id}`"
                >
                  {{ item.deltaText }}
                </span>
                <span class="bi-muted">
                  {{ periodMeta.comparisonLabel }} ({{ item.previousText }})
                </span>
              </div>
            </div>

            <div class="bi-widget-unit-note">
              Единица: <strong>{{ item.def.unit }}</strong> · Записей в расчёте: <strong>{{ item.rowCount }}</strong>
            </div>

            <p v-if="item.isStale && item.dataset.staleReason" class="bi-stale-note">
              {{ item.dataset.staleReason }}
            </p>

            <!-- Accessible bar chart -->
            <div
              v-if="!widgetTableOpen[item.def.id]"
              class="bi-bars"
              role="img"
              :aria-label="`${item.def.chartLabel}: ${item.valueText}`"
            >
              <div v-if="item.series.length === 0" class="bi-muted">Нет данных по выбранным фильтрам</div>
              <div v-for="bar in item.series" :key="bar.key" class="bi-bar-row">
                <span class="bi-bar-label">{{ bar.label }}</span>
                <div class="bi-bar-track" aria-hidden="true">
                  <div class="bi-bar-fill" :class="{ 'is-stale': item.isStale }" :style="{ width: `${bar.ratioPercent}%` }" />
                </div>
                <span class="bi-bar-val fx-tabular">{{ bar.formattedValue }}</span>
              </div>
            </div>

            <!-- Inline table view toggle (critical for mobile & screen readers) -->
            <div v-else class="bi-mini-table-wrap" :data-testid="`bi-widget-table-${item.def.id}`">
              <table class="bi-table">
                <thead>
                  <tr>
                    <th>Сегмент</th>
                    <th class="is-num">Значение ({{ item.def.unit }})</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="bar in item.series" :key="bar.key">
                    <td>{{ bar.label }}</td>
                    <td class="is-num fx-tabular">{{ bar.formattedValue }}</td>
                  </tr>
                </tbody>
              </table>
            </div>
          </template>

          <!-- Provenance footer -->
          <div class="bi-widget-provenance">
            <div class="bi-provenance-meta">
              <span class="bi-muted">Источник:</span>
              <button
                type="button"
                class="bi-link-btn"
                :data-testid="`bi-provenance-link-${item.def.id}`"
                @click="inspectDatasetFromWidget(item.dataset.id)"
              >
                {{ item.dataset.title }}
              </button>
              <span class="bi-field-chips">
                <code v-for="fieldKey in item.def.sourceFields" :key="fieldKey" class="bi-code-chip">
                  {{ fieldKey }}
                </code>
              </span>
            </div>

            <div class="bi-widget-actions">
              <button
                v-if="!item.restricted"
                type="button"
                class="bi-btn"
                :data-testid="`bi-toggle-table-${item.def.id}`"
                @click="toggleWidgetTable(item.def.id)"
              >
                {{ widgetTableOpen[item.def.id] ? 'График' : 'Таблица' }}
              </button>
              <button
                type="button"
                class="bi-btn"
                :class="{ 'is-disabled': item.restricted }"
                :data-testid="`bi-drilldown-btn-${item.def.id}`"
                @click="openDrilldown(item)"
              >
                {{ item.restricted ? 'Закрыто по роли' : 'Детализация' }}
              </button>
            </div>
          </div>
        </article>
      </div>

      <!-- Drilldown reconciliation table -->
      <section
        v-if="activeDrilldownWidget && !activeDrilldownWidget.restricted"
        class="bi-drilldown-card"
        data-testid="bi-drilldown-panel"
      >
        <div class="bi-drilldown-head">
          <div>
            <h2>Детализация показателя: {{ activeDrilldownWidget.def.title }}</h2>
            <p class="bi-muted">
              Набор: {{ activeDrilldownWidget.dataset.title }} ·
              Показатель: <strong class="fx-tabular">{{ activeDrilldownWidget.valueText }}</strong> ·
              Строк: <strong>{{ drilldownRows.length }}</strong>
            </p>
          </div>
          <div class="bi-widget-actions">
            <button
              type="button"
              class="bi-btn"
              data-testid="bi-drilldown-export"
              @click="simulateExport(activeDrilldownWidget.dataset)"
            >
              Демо-экспорт CSV
            </button>
            <button type="button" class="bi-btn" @click="selectedWidgetId = null">
              Закрыть
            </button>
          </div>
        </div>

        <div class="bi-table-scroll">
          <table class="bi-table" data-testid="bi-drilldown-table">
            <thead>
              <tr>
                <th>Код</th>
                <th>Сделка</th>
                <th>Команда</th>
                <th>Статус</th>
                <th>Канал</th>
                <th class="is-num">Ответ (мин)</th>
                <th class="is-num">Задачи</th>
                <th v-if="roleMeta.canViewFinance" class="is-num" data-testid="bi-col-amount">Сумма</th>
                <th v-if="roleMeta.canViewFinance" class="is-num" data-testid="bi-col-margin">Маржа</th>
                <th v-if="roleMeta.canViewFinance" class="is-num" data-testid="bi-col-cost">Затраты</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in drilldownRows" :key="row.id" :data-testid="`bi-drilldown-row-${row.id}`">
                <td class="fx-tabular">{{ row.id }}</td>
                <td>{{ row.dealTitle }}</td>
                <td>{{ row.teamName }}</td>
                <td>{{ getDealStatusLabel(row.status) }}</td>
                <td>{{ row.leadSource }}</td>
                <td class="is-num fx-tabular">{{ row.responseMinutes }}</td>
                <td class="is-num fx-tabular">{{ row.tasksClosed }}</td>
                <td v-if="roleMeta.canViewFinance" class="is-num fx-tabular">
                  {{ formatMinorRub(parseMinorBigInt(row.amountMinor)) }}
                </td>
                <td v-if="roleMeta.canViewFinance" class="is-num fx-tabular">
                  {{ formatMinorRub(parseMinorBigInt(row.marginMinor)) }}
                </td>
                <td v-if="roleMeta.canViewFinance" class="is-num fx-tabular">
                  {{ formatMinorRub(parseMinorBigInt(row.costMinor)) }}
                </td>
              </tr>
            </tbody>
            <tfoot v-if="roleMeta.canViewFinance">
              <tr>
                <th colspan="7">Итого по строкам детализации ({{ drilldownRows.length }})</th>
                <th class="is-num fx-tabular" data-testid="bi-drilldown-sum-amount">
                  {{ formatMinorRub(drilldownSumAmountMinor) }}
                </th>
                <th class="is-num fx-tabular" data-testid="bi-drilldown-sum-margin">
                  {{ formatMinorRub(drilldownSumMarginMinor) }}
                </th>
                <th class="is-num fx-tabular" data-testid="bi-drilldown-sum-cost">
                  {{ formatMinorRub(drilldownSumCostMinor) }}
                </th>
              </tr>
            </tfoot>
          </table>
        </div>
      </section>
    </div>

    <!-- TAB: DATASETS -->
    <div v-else class="bi-panel" data-testid="bi-datasets-panel">
      <div class="bi-datasets-layout">
        <!-- Dataset list -->
        <aside class="bi-dataset-list" aria-label="Каталог наборов данных">
          <button
            v-for="ds in BI_DATASETS"
            :key="ds.id"
            type="button"
            class="bi-dataset-card-btn"
            :class="{ 'is-active': selectedDataset.id === ds.id, 'is-stale': ds.freshness === 'stale' }"
            :data-testid="`bi-dataset-item-${ds.id}`"
            @click="selectedDatasetId = ds.id; exportNotice = null"
          >
            <div class="bi-dataset-card-head">
              <strong>{{ ds.title }}</strong>
              <span
                class="bi-pill"
                :class="ds.freshness === 'stale' ? 'is-warning' : 'is-fresh'"
              >
                {{ ds.freshness === 'stale' ? 'Устарел' : 'Свежий' }}
              </span>
            </div>
            <span class="bi-muted">{{ ds.sourceSystem }}</span>
            <span class="bi-dataset-card-meta">
              {{ ds.owner }} · {{ ds.freshnessAgeLabel }}
            </span>
          </button>
        </aside>

        <!-- Dataset inspector -->
        <section class="bi-dataset-detail" :data-testid="`bi-dataset-detail-${selectedDataset.id}`">
          <div class="bi-dataset-detail-head">
            <div>
              <div class="bi-title-row">
                <h2>{{ selectedDataset.title }}</h2>
                <span
                  class="bi-pill"
                  :class="selectedDataset.freshness === 'stale' ? 'is-warning' : 'is-fresh'"
                  data-testid="bi-dataset-freshness-badge"
                >
                  {{ selectedDataset.freshness === 'stale' ? `Устарел · ${selectedDataset.freshnessAgeLabel}` : `Свежий · ${selectedDataset.freshnessAgeLabel}` }}
                </span>
              </div>
              <p class="bi-muted">{{ selectedDataset.description }}</p>
            </div>
            <button
              type="button"
              class="bi-btn"
              data-testid="bi-dataset-export-btn"
              @click="simulateExport(selectedDataset)"
            >
              Демо-экспорт
            </button>
          </div>

          <div
            v-if="selectedDataset.freshness === 'stale' && selectedDataset.staleReason"
            class="bi-stale-banner"
            role="alert"
            data-testid="bi-dataset-stale-banner"
          >
            <strong>Источник устарел:</strong> {{ selectedDataset.staleReason }}
          </div>

          <dl class="bi-meta-grid">
            <div>
              <dt>Владелец</dt>
              <dd>{{ selectedDataset.owner }}</dd>
            </div>
            <div>
              <dt>Источник</dt>
              <dd>{{ selectedDataset.sourceSystem }} (<code>{{ selectedDataset.sourceTable }}</code>)</dd>
            </div>
            <div>
              <dt>Последнее обновление</dt>
              <dd>{{ selectedDataset.updatedAtLabel }} ({{ selectedDataset.freshnessAgeLabel }})</dd>
            </div>
            <div>
              <dt>SLA свежести / расписание</dt>
              <dd>{{ selectedDataset.freshnessSlaLabel }} · {{ selectedDataset.refreshSchedule }}</dd>
            </div>
            <div>
              <dt>Права · Руководитель</dt>
              <dd>{{ selectedDataset.managerAccessLabel }}</dd>
            </div>
            <div>
              <dt>Права · Сотрудник</dt>
              <dd>{{ selectedDataset.employeeAccessLabel }}</dd>
            </div>
          </dl>

          <!-- Fields schema with role visibility -->
          <div class="bi-section-block">
            <div class="bi-section-head">
              <h3>Состав полей ({{ visibleFieldCount }} из {{ selectedDataset.fields.length }} доступно роли «{{ roleMeta.label }}»)</h3>
              <span v-if="hiddenFieldCount > 0" class="bi-pill is-restricted" data-testid="bi-hidden-fields-badge">
                Скрыто финансовых полей: {{ hiddenFieldCount }}
              </span>
            </div>

            <div class="bi-table-scroll">
              <table class="bi-table" data-testid="bi-dataset-fields-table">
                <thead>
                  <tr>
                    <th>Поле</th>
                    <th>Код / столбец источника</th>
                    <th>Тип</th>
                    <th>Категория</th>
                    <th>Видимость для роли «{{ roleMeta.label }}»</th>
                  </tr>
                </thead>
                <tbody>
                  <tr
                    v-for="field in selectedDataset.fields"
                    :key="field.key"
                    :class="{ 'is-field-hidden': !canViewField(activeRole, field.sensitivity) }"
                    :data-testid="`bi-field-row-${field.key}`"
                  >
                    <td>
                      <strong>{{ field.label }}</strong>
                      <div class="bi-muted bi-small">
                        {{ canViewField(activeRole, field.sensitivity) ? field.description : 'Описание и значения скрыты политикой роли.' }}
                      </div>
                    </td>
                    <td>
                      <code>{{ field.key }}</code>
                      <div class="bi-muted bi-small">{{ field.sourceColumn }}</div>
                    </td>
                    <td>{{ formatFieldType(field.type) }}</td>
                    <td>
                      <span
                        class="bi-pill"
                        :class="field.sensitivity === 'financial' ? 'is-finance' : 'is-info'"
                      >
                        {{ field.sensitivity === 'financial' ? 'Финансы' : 'Операционное' }}
                      </span>
                    </td>
                    <td>
                      <span
                        class="bi-pill"
                        :class="canViewField(activeRole, field.sensitivity) ? 'is-fresh' : 'is-restricted'"
                      >
                        {{ canViewField(activeRole, field.sensitivity) ? 'Доступно' : 'Скрыто' }}
                      </span>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>

          <!-- Lineage: which widgets depend on this dataset -->
          <div class="bi-section-block">
            <h3>Происхождение виджетов (где используется набор)</h3>
            <div class="bi-lineage-list" data-testid="bi-dataset-lineage">
              <div
                v-for="widget in selectedDatasetWidgets"
                :key="widget.id"
                class="bi-lineage-row"
              >
                <div>
                  <strong>{{ widget.title }}</strong>
                  <div class="bi-muted bi-small">{{ widget.formulaNote }}</div>
                </div>
                <div class="bi-lineage-fields">
                  <code v-for="fk in widget.sourceFields" :key="fk" class="bi-code-chip">{{ fk }}</code>
                  <span
                    class="bi-pill"
                    :class="canViewWidget(activeRole, widget) ? 'is-fresh' : 'is-restricted'"
                  >
                    {{ canViewWidget(activeRole, widget) ? 'Видим роли' : 'Скрыт для роли' }}
                  </span>
                </div>
              </div>
              <p v-if="widgetsUsingDataset(selectedDataset.id).length === 0" class="bi-muted">
                Нет привязанных виджетов.
              </p>
            </div>
          </div>
        </section>
      </div>
    </div>
  </section>
</template>

<style scoped>
.bi-studio {
  display: flex;
  flex-direction: column;
  gap: var(--space-md, 1rem);
  padding: var(--space-md, 1rem);
  max-width: 1360px;
  margin: 0 auto;
  color: var(--color-text, #1e293b);
}

.bi-banner {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-sm, 0.75rem);
  padding: var(--space-sm, 0.75rem) var(--space-md, 1rem);
  border: 1px dashed var(--color-status-warning, #d98a00);
  border-radius: var(--radius-md, 10px);
  background: color-mix(in srgb, var(--color-status-warning, #d98a00) 10%, var(--color-bg-elevated, #ffffff));
}

.bi-banner-copy {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
  font-size: var(--text-sm, 0.8125rem);
}

.bi-banner-pill {
  padding: 0.15rem 0.5rem;
  border-radius: var(--radius-full, 999px);
  background: var(--color-status-warning, #d98a00);
  color: var(--color-on-warning, #1e293b);
  font-weight: 700;
  font-size: var(--text-xs, 0.75rem);
  letter-spacing: 0.03em;
}

.bi-banner-sub {
  color: var(--color-text-muted, #535c69);
}

.bi-banner-chip {
  padding: 0.2rem 0.6rem;
  border-radius: var(--radius-full, 999px);
  border: 1px solid var(--color-border-strong, #c6d0dc);
  background: var(--color-bg-elevated, #ffffff);
  font-size: var(--text-xs, 0.75rem);
  font-weight: 600;
}

.bi-topbar {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-start;
  gap: var(--space-md, 1rem);
}

.bi-heading h1 {
  margin: 0;
  font-size: var(--text-2xl, 1.375rem);
  line-height: 1.25;
}

.bi-heading p {
  margin: 0.25rem 0 0;
  color: var(--color-text-muted, #535c69);
  font-size: var(--text-sm, 0.8125rem);
}

.bi-role-panel {
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
  max-width: 480px;
}

.bi-role-label {
  font-size: var(--text-xs, 0.75rem);
  font-weight: 600;
  color: var(--color-text-muted, #535c69);
}

.bi-role-switch {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.bi-role-btn {
  display: inline-flex;
  align-items: center;
  gap: 0.45rem;
  padding: 0.45rem 0.85rem;
  border-radius: var(--radius-md, 10px);
  border: 1px solid var(--color-border, #dfe5ec);
  background: var(--color-bg-elevated, #ffffff);
  color: var(--color-text, #1e293b);
  cursor: pointer;
  font-size: var(--text-sm, 0.8125rem);
}

.bi-role-btn.is-active {
  border-color: var(--color-action-primary, #0070e0);
  background: color-mix(in srgb, var(--color-action-primary, #0070e0) 10%, var(--color-bg-elevated, #ffffff));
}

.bi-role-btn-title {
  font-weight: 600;
}

.bi-role-btn-badge {
  font-size: var(--text-xs, 0.75rem);
  color: var(--color-text-muted, #535c69);
}

.bi-role-hint {
  margin: 0;
  font-size: var(--text-xs, 0.75rem);
  color: var(--color-text-muted, #535c69);
}

.bi-tabs {
  display: flex;
  gap: 0.5rem;
  border-bottom: 1px solid var(--color-border, #dfe5ec);
}

.bi-tab-btn {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  padding: 0.6rem 1rem;
  border: none;
  border-bottom: 2px solid transparent;
  background: transparent;
  color: var(--color-text-muted, #535c69);
  font-weight: 600;
  font-size: var(--text-base, 0.875rem);
  cursor: pointer;
}

.bi-tab-btn.is-active {
  color: var(--color-action-primary, #0070e0);
  border-bottom-color: var(--color-action-primary, #0070e0);
}

.bi-tab-count {
  padding: 0.05rem 0.45rem;
  border-radius: var(--radius-full, 999px);
  background: var(--color-bg-subtle, #f5f7fa);
  font-size: var(--text-xs, 0.75rem);
}

.bi-notice {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 0.5rem;
  padding: 0.6rem 0.9rem;
  border-radius: var(--radius-md, 10px);
  font-size: var(--text-sm, 0.8125rem);
}

.bi-notice.is-info {
  background: color-mix(in srgb, var(--color-status-info, #0369a1) 10%, var(--color-bg-elevated, #ffffff));
  border: 1px solid var(--color-status-info, #0369a1);
}

.bi-notice.is-denied {
  background: color-mix(in srgb, var(--color-status-error, #d93025) 10%, var(--color-bg-elevated, #ffffff));
  border: 1px solid var(--color-status-error, #d93025);
}

.bi-panel {
  display: flex;
  flex-direction: column;
  gap: var(--space-md, 1rem);
}

.bi-controls-bar {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: stretch;
  gap: var(--space-sm, 0.75rem);
}

.bi-dashboard-list {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.bi-dash-btn {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 0.15rem;
  padding: 0.55rem 0.9rem;
  border: 1px solid var(--color-border, #dfe5ec);
  border-radius: var(--radius-md, 10px);
  background: var(--color-bg-elevated, #ffffff);
  color: var(--color-text, #1e293b);
  cursor: pointer;
  text-align: left;
}

.bi-dash-btn span {
  font-size: var(--text-xs, 0.75rem);
  color: var(--color-text-muted, #535c69);
}

.bi-dash-btn.is-active {
  border-color: var(--color-action-primary, #0070e0);
  box-shadow: 0 0 0 1px var(--color-action-primary, #0070e0);
}

.bi-filters {
  display: flex;
  flex-wrap: wrap;
  gap: 0.65rem;
}

.bi-filter-field {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
  font-size: var(--text-xs, 0.75rem);
  color: var(--color-text-muted, #535c69);
}

.bi-select {
  min-width: 160px;
  padding: 0.45rem 0.65rem;
  border: 1px solid var(--color-border-strong, #c6d0dc);
  border-radius: var(--radius-sm, 6px);
  background: var(--color-bg-elevated, #ffffff);
  color: var(--color-text, #1e293b);
  font-size: var(--text-sm, 0.8125rem);
}

.bi-context-strip {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 0.5rem;
  padding: 0.6rem 0.85rem;
  border-radius: var(--radius-md, 10px);
  background: var(--color-bg-subtle, #f5f7fa);
  border: 1px solid var(--color-border, #dfe5ec);
  font-size: var(--text-sm, 0.8125rem);
}

.bi-context-badges {
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
}

.bi-widgets-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(340px, 1fr));
  gap: var(--space-md, 1rem);
}

.bi-widget-card {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  padding: var(--space-md, 1rem);
  border: 1px solid var(--color-border, #dfe5ec);
  border-radius: var(--radius-lg, 14px);
  background: var(--color-bg-elevated, #ffffff);
}

.bi-widget-card.is-stale {
  border-color: var(--color-status-warning, #d98a00);
}

.bi-widget-card.is-restricted {
  background: var(--color-bg-subtle, #f5f7fa);
}

.bi-widget-card.is-selected {
  box-shadow: 0 0 0 2px var(--color-action-primary, #0070e0);
}

.bi-widget-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 0.5rem;
}

.bi-widget-title {
  margin: 0;
  font-size: var(--text-lg, 1rem);
}

.bi-widget-formula {
  margin: 0.15rem 0 0;
  font-family: var(--font-mono, monospace);
  font-size: 0.72rem;
  color: var(--color-text-muted, #535c69);
}

.bi-widget-badges {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 0.3rem;
}

.bi-pill {
  display: inline-flex;
  align-items: center;
  padding: 0.12rem 0.5rem;
  border-radius: var(--radius-full, 999px);
  font-size: var(--text-xs, 0.75rem);
  font-weight: 600;
  white-space: nowrap;
}

.bi-pill.is-fresh {
  background: color-mix(in srgb, var(--color-status-success, #117c32) 12%, transparent);
  color: var(--color-status-success, #117c32);
}

.bi-pill.is-warning {
  background: color-mix(in srgb, var(--color-status-warning, #d98a00) 18%, transparent);
  color: #8a5600;
}

.bi-pill.is-info {
  background: color-mix(in srgb, var(--color-status-info, #0369a1) 12%, transparent);
  color: var(--color-status-info, #0369a1);
}

.bi-pill.is-finance {
  background: color-mix(in srgb, var(--color-action-primary, #0070e0) 12%, transparent);
  color: var(--color-action-primary, #0070e0);
}

.bi-pill.is-restricted {
  background: color-mix(in srgb, var(--color-status-error, #d93025) 12%, transparent);
  color: var(--color-status-error, #d93025);
}

.bi-restricted-box {
  padding: 0.9rem;
  border-radius: var(--radius-md, 10px);
  border: 1px dashed var(--color-status-error, #d93025);
  background: var(--color-bg-elevated, #ffffff);
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
  font-size: var(--text-sm, 0.8125rem);
}

.bi-restricted-box p {
  margin: 0;
}

.bi-widget-value-row {
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
}

.bi-widget-value {
  font-size: 1.65rem;
  font-weight: 700;
  line-height: 1.15;
}

.bi-widget-compare {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.4rem;
  font-size: var(--text-xs, 0.75rem);
}

.bi-delta {
  font-weight: 700;
}

.bi-delta.is-up {
  color: var(--color-status-success, #117c32);
}

.bi-delta.is-down {
  color: var(--color-status-error, #d93025);
}

.bi-widget-unit-note {
  font-size: var(--text-xs, 0.75rem);
  color: var(--color-text-muted, #535c69);
}

.bi-stale-note,
.bi-stale-banner {
  margin: 0;
  padding: 0.5rem 0.7rem;
  border-radius: var(--radius-sm, 6px);
  background: color-mix(in srgb, var(--color-status-warning, #d98a00) 12%, transparent);
  font-size: var(--text-xs, 0.75rem);
}

.bi-bars {
  display: flex;
  flex-direction: column;
  gap: 0.45rem;
}

.bi-bar-row {
  display: grid;
  grid-template-columns: minmax(90px, 140px) 1fr auto;
  align-items: center;
  gap: 0.5rem;
  font-size: var(--text-xs, 0.75rem);
}

.bi-bar-label {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.bi-bar-track {
  height: 10px;
  border-radius: var(--radius-full, 999px);
  background: var(--color-bg-subtle, #f5f7fa);
  overflow: hidden;
}

.bi-bar-fill {
  height: 100%;
  border-radius: var(--radius-full, 999px);
  background: var(--color-action-primary, #0070e0);
}

.bi-bar-fill.is-stale {
  background: var(--color-status-warning, #d98a00);
}

.bi-bar-val {
  font-weight: 600;
  white-space: nowrap;
}

.bi-widget-provenance {
  margin-top: auto;
  padding-top: 0.6rem;
  border-top: 1px solid var(--color-border, #dfe5ec);
  display: flex;
  flex-direction: column;
  gap: 0.55rem;
  font-size: var(--text-xs, 0.75rem);
}

.bi-provenance-meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.35rem;
}

.bi-field-chips {
  display: inline-flex;
  flex-wrap: wrap;
  gap: 0.25rem;
}

.bi-code-chip {
  padding: 0.08rem 0.35rem;
  border-radius: var(--radius-sm, 6px);
  background: var(--color-bg-subtle, #f5f7fa);
  border: 1px solid var(--color-border, #dfe5ec);
  font-family: var(--font-mono, monospace);
  font-size: 0.7rem;
}

.bi-widget-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.45rem;
}

.bi-btn {
  padding: 0.4rem 0.75rem;
  border-radius: var(--radius-sm, 6px);
  border: 1px solid var(--color-border-strong, #c6d0dc);
  background: var(--color-bg-elevated, #ffffff);
  color: var(--color-text, #1e293b);
  font-size: var(--text-xs, 0.75rem);
  font-weight: 600;
  cursor: pointer;
}

.bi-btn.is-disabled {
  opacity: 0.7;
  border-style: dashed;
}

.bi-link-btn {
  padding: 0;
  border: none;
  background: transparent;
  color: var(--color-link, #0066cc);
  font-weight: 600;
  font-size: inherit;
  cursor: pointer;
  text-decoration: underline;
}

.bi-drilldown-card,
.bi-dataset-detail {
  display: flex;
  flex-direction: column;
  gap: var(--space-md, 1rem);
  padding: var(--space-md, 1rem);
  border: 1px solid var(--color-border, #dfe5ec);
  border-radius: var(--radius-lg, 14px);
  background: var(--color-bg-elevated, #ffffff);
}

.bi-drilldown-head,
.bi-dataset-detail-head,
.bi-section-head {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-start;
  gap: 0.5rem;
}

.bi-drilldown-head h2,
.bi-dataset-detail-head h2,
.bi-section-block h3 {
  margin: 0;
}

.bi-table-scroll,
.bi-mini-table-wrap {
  overflow-x: auto;
}

.bi-table {
  width: 100%;
  border-collapse: collapse;
  font-size: var(--text-sm, 0.8125rem);
}

.bi-table th,
.bi-table td {
  padding: 0.5rem 0.65rem;
  border-bottom: 1px solid var(--color-border, #dfe5ec);
  text-align: left;
  vertical-align: top;
}

.bi-table th {
  font-size: var(--text-xs, 0.75rem);
  color: var(--color-text-muted, #535c69);
  background: var(--color-bg-subtle, #f5f7fa);
}

.bi-table .is-num {
  text-align: right;
  white-space: nowrap;
}

.bi-table tr.is-field-hidden td {
  opacity: 0.78;
  background: color-mix(in srgb, var(--color-status-error, #d93025) 4%, transparent);
}

.bi-datasets-layout {
  display: grid;
  grid-template-columns: minmax(260px, 320px) 1fr;
  gap: var(--space-md, 1rem);
  align-items: start;
}

.bi-dataset-list {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.bi-dataset-card-btn {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 0.3rem;
  padding: 0.75rem;
  border: 1px solid var(--color-border, #dfe5ec);
  border-radius: var(--radius-md, 10px);
  background: var(--color-bg-elevated, #ffffff);
  color: var(--color-text, #1e293b);
  cursor: pointer;
  text-align: left;
}

.bi-dataset-card-btn.is-active {
  border-color: var(--color-action-primary, #0070e0);
  box-shadow: 0 0 0 1px var(--color-action-primary, #0070e0);
}

.bi-dataset-card-btn.is-stale {
  border-left: 3px solid var(--color-status-warning, #d98a00);
}

.bi-dataset-card-head {
  width: 100%;
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 0.4rem;
}

.bi-dataset-card-meta {
  font-size: var(--text-xs, 0.75rem);
  color: var(--color-text-muted, #535c69);
}

.bi-title-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
}

.bi-meta-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
  gap: 0.75rem;
  margin: 0;
  padding: 0.85rem;
  border-radius: var(--radius-md, 10px);
  background: var(--color-bg-subtle, #f5f7fa);
}

.bi-meta-grid dt {
  font-size: var(--text-xs, 0.75rem);
  color: var(--color-text-muted, #535c69);
}

.bi-meta-grid dd {
  margin: 0.15rem 0 0;
  font-size: var(--text-sm, 0.8125rem);
}

.bi-section-block {
  display: flex;
  flex-direction: column;
  gap: 0.6rem;
}

.bi-lineage-list {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.bi-lineage-row {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 0.5rem;
  padding: 0.6rem 0.75rem;
  border: 1px solid var(--color-border, #dfe5ec);
  border-radius: var(--radius-md, 10px);
}

.bi-lineage-fields {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.3rem;
}

.bi-muted {
  color: var(--color-text-muted, #535c69);
}

.bi-small {
  font-size: var(--text-xs, 0.75rem);
}

@media (max-width: 768px) {
  .bi-studio {
    padding: 0.75rem;
  }

  .bi-widgets-grid {
    grid-template-columns: 1fr;
  }

  .bi-datasets-layout {
    grid-template-columns: 1fr;
  }

  .bi-role-btn,
  .bi-tab-btn,
  .bi-dash-btn,
  .bi-select,
  .bi-btn,
  .bi-dataset-card-btn {
    min-height: 44px;
  }

  .bi-bar-row {
    grid-template-columns: 1fr auto;
  }

  .bi-bar-track {
    grid-column: 1 / -1;
    order: 3;
  }
}
</style>
