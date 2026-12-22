<script lang="ts">
import type {
  SidebarEntry,
  TopNavChild,
  TopNavItem,
  WorkspaceRailTab,
} from '~/core/contracts/shell.contracts'
import { panelKey, readPanels } from '~/core/contracts/panel'
import { flattenSidebarItems, normalizeSectionPath, SECTION_ROUTE_ALIASES } from '~/core/navigation/navTree'
import { routeInstalled } from '~/core/navigation/verticals'

export type SectionStateKind = 'prototype' | 'forbidden' | 'not_found'

export { normalizeSectionPath, SECTION_ROUTE_ALIASES, type SectionAliasRule } from '~/core/navigation/navTree'

export interface SectionAliasTarget {
  readonly path: string
  readonly query: Record<string, string | string[]>
  readonly hash?: string
}

export interface SectionExitLink {
  readonly label: string
  readonly path: string
  readonly query?: Record<string, string>
  readonly primary?: boolean
}

export interface SectionCatalogEntry {
  readonly title: string
  readonly description: string
  readonly icon: string
  readonly restrictedSectionId?: 'admin' | 'bi'
  readonly exits: readonly {
    readonly label: string
    readonly path: string
    readonly query?: Record<string, string>
  }[]
}

export interface ExactNavInfo {
  readonly section: SidebarEntry
  readonly topItem: TopNavItem | null
  readonly childItem: TopNavChild | null
  readonly railTab: WorkspaceRailTab | null
  readonly breadcrumbs: string[]
  readonly title: string
}

export interface ResolvedSectionView {
  readonly kind: SectionStateKind
  readonly path: string
  readonly title: string
  readonly description: string
  readonly icon: string
  readonly badgeLabel: string
  readonly badgeType: 'default' | 'info' | 'warning'
  readonly breadcrumbs: string[]
  readonly roleName: string | null
  readonly companyName: string | null
  readonly exits: SectionExitLink[]
  readonly emptyTitle: string
}

export const ALLOWED_SECTION_QUERY_KEYS: ReadonlySet<string> = new Set([
  // Shell & tenant context
  'workspace',
  'company',
  'notifications',
  'panels',
  // Sales & CRM views / selected objects
  'tab',
  'view',
  'viewId',
  'deal',
  'dealId',
  'lead',
  'leadId',
  'request',
  'requestId',
  'client',
  'clientId',
  'contact',
  'contactId',
  'pipeline',
  'pipelineId',
  'stage',
  'order',
  'orderId',
  'quote',
  'quoteId',
  // Feed, work, drive, messenger & calendar objects
  'post',
  'postId',
  'group',
  'groupId',
  'project',
  'projectId',
  'task',
  'taskId',
  'document',
  'node',
  'folder',
  'parent',
  'chat',
  'channel',
  'message',
  'event',
  'eventId',
  'date',
  'calendar',
  // Common list & selection state
  'id',
  'q',
  'search',
  'filter',
  'sort',
  'page',
  'limit',
  'cursor',
  'mode',
  'selected',
])

const SINGLE_VALUE_QUERY_KEYS: ReadonlySet<string> = new Set(['workspace', 'company', 'tab', 'view', 'viewId'])

export const SECTION_CATALOG: Readonly<Record<string, SectionCatalogEntry>> = {
  '/my-day/today': {
    title: 'Сегодня',
    description:
      'Персональная сводка задач, встреч и уведомлений на сегодня ещё готовится. Пока можно открыть задачи или календарь.',
    icon: 'calendar-check',
    exits: [
      { label: 'Открыть задачи', path: '/work/tasks' },
      { label: 'Открыть календарь', path: '/work/calendar' },
    ],
  },
  '/my-day/inbox': {
    title: 'Входящие',
    description:
      'Единая очередь сообщений, упоминаний и поручений ещё не подключена. Актуальные диалоги и задачи доступны в рабочих разделах.',
    icon: 'bell',
    exits: [
      { label: 'Открыть мессенджер', path: '/messenger/chats' },
      { label: 'Открыть задачи', path: '/work/tasks' },
    ],
  },
  '/my-day/approvals': {
    title: 'Согласования',
    description:
      'Лента заявок на согласование находится в разработке. Проверить текущие поручения и документы на подпись можно ниже.',
    icon: 'check-square',
    exits: [
      { label: 'Открыть задачи', path: '/work/tasks' },
      { label: 'Подписание документов', path: '/sales/signature' },
    ],
  },
  '/feed/groups': {
    title: 'Мои группы',
    description:
      'Отдельная выборка публикаций по группам ещё не подключена. Общая лента компании и список проектов уже доступны.',
    icon: 'users',
    exits: [
      { label: 'Открыть ленту', path: '/work/feed' },
      { label: 'Открыть проекты', path: '/work/projects' },
    ],
  },
  '/feed/ack': {
    title: 'К ознакомлению',
    description:
      'Список обязательных публикаций к ознакомлению находится в разработке. Пока все записи можно просмотреть в общей ленте.',
    icon: 'check',
    exits: [
      { label: 'Открыть ленту', path: '/work/feed' },
      { label: 'Открыть задачи', path: '/work/tasks' },
    ],
  },
  '/sales/inquiries': {
    title: 'Обращения',
    description:
      'Этот адрес используется как раздел меню для очереди обращений. Работа с обращениями, входящими и лидами доступна на экране продаж.',
    icon: 'messages',
    exits: [
      { label: 'Открыть обращения', path: '/sales', query: { tab: 'requests' } },
      { label: 'Открыть мессенджер', path: '/messenger/chats' },
    ],
  },
  '/sales/clients': {
    title: 'Контакты',
    description:
      'Отдельный реестр контактов ещё не подключён к оболочке. Клиентские запросы и квалификации доступны в разделе «Продажи».',
    icon: 'users',
    exits: [
      { label: 'Открыть продажи', path: '/sales' },
      { label: 'Открыть каталог', path: '/sales/catalog' },
    ],
  },
  '/sales/clients/companies': {
    title: 'Компании',
    description:
      'Отдельный реестр компаний-клиентов ещё в разработке. Работа с текущими обращениями и сделками доступна в разделе «Продажи».',
    icon: 'building',
    exits: [
      { label: 'Открыть продажи', path: '/sales' },
      { label: 'Открыть каталог', path: '/sales/catalog' },
    ],
  },
  '/sales/quotes': {
    title: 'Предложения',
    description:
      'Раздел коммерческих предложений ещё не подключён. Позиции и цены доступны в каталоге, а работа с клиентами — в «Продажах».',
    icon: 'file',
    exits: [
      { label: 'Открыть продажи', path: '/sales' },
      { label: 'Открыть каталог', path: '/sales/catalog' },
    ],
  },
  '/sales/orders': {
    title: 'Заказы',
    description:
      'Реестр заказов и оплат находится в разработке. Проверить остатки и складские операции можно в разделе «Склад».',
    icon: 'package',
    exits: [
      { label: 'Открыть склад', path: '/sales/inventory' },
      { label: 'Открыть продажи', path: '/sales' },
    ],
  },
  '/sales/analytics': {
    title: 'Аналитика продаж',
    description:
      'Сводные отчёты по воронке продаж ещё готовятся. Текущие данные доступны на экране продаж и в маркетинге.',
    icon: 'bar-chart-3',
    exits: [
      { label: 'Открыть продажи', path: '/sales' },
      { label: 'Открыть маркетинг', path: '/sales/marketing' },
    ],
  },
  '/sales/settings': {
    title: 'Настройки CRM',
    description:
      'Экран настройки воронок и полей CRM находится в разработке. Перейдите к продажам или управлению организацией.',
    icon: 'settings',
    exits: [
      { label: 'Открыть продажи', path: '/sales' },
      { label: 'Открыть организацию', path: '/admin/organization' },
    ],
  },
  '/work/boards': {
    title: 'Доски задач',
    description:
      'Универсальный канбан и сроки задач доступны внутри раздела «Задачи» (переключатель «Список / Сроки / Канбан»). Свободные холсты для схем и стикеров находятся отдельно на Диске.',
    icon: 'kanban',
    exits: [
      { label: 'Канбан задач', path: '/work/tasks?view=kanban' },
      { label: 'Задачи по срокам', path: '/work/tasks?view=deadlines' },
      { label: 'Свободные холсты', path: '/drive/boards' },
    ],
  },
  '/work/time': {
    title: 'Учёт времени',
    description:
      'Отчёты по трудозатратам и таймеры находятся в разработке. Сроки и исполнители доступны в задачах и проектах.',
    icon: 'clock',
    exits: [
      { label: 'Открыть задачи', path: '/work/tasks' },
      { label: 'Открыть проекты', path: '/work/projects' },
    ],
  },
  '/work/processes': {
    title: 'Процессы',
    description:
      'Конструктор и реестр рабочих процессов ещё не подключены. Используйте задачи и проекты для текущей работы.',
    icon: 'layers',
    exits: [
      { label: 'Открыть задачи', path: '/work/tasks' },
      { label: 'Открыть проекты', path: '/work/projects' },
    ],
  },
  '/work/automation': {
    title: 'Автоматизация',
    description:
      'Правила автоматизации ещё готовятся к подключению. Управлять текущими обращениями и задачами можно в рабочих разделах.',
    icon: 'sparkles',
    exits: [
      { label: 'Открыть задачи', path: '/work/tasks' },
      { label: 'Открыть продажи', path: '/sales' },
    ],
  },
  '/assistant/dialogs': {
    title: 'Диалоги с помощником',
    description:
      'Отдельный экран диалогов с AI-помощником ещё не подключён. Командные обсуждения и документы доступны ниже.',
    icon: 'sparkles',
    exits: [
      { label: 'Открыть мессенджер', path: '/messenger/chats' },
      { label: 'Недавние документы', path: '/drive/documents' },
    ],
  },
  '/assistant/knowledge': {
    title: 'База знаний',
    description:
      'Индекс базы знаний помощника находится в разработке. Храните и открывайте материалы на Диске и в документах.',
    icon: 'file',
    exits: [
      { label: 'Открыть Диск', path: '/drive/files' },
      { label: 'Недавние документы', path: '/drive/documents' },
    ],
  },
  '/assistant/actions': {
    title: 'Действия помощника',
    description:
      'Журнал предложенных действий помощника ещё не подключён. Перейдите к задачам или продажам для ручной работы.',
    icon: 'check-square',
    exits: [
      { label: 'Открыть задачи', path: '/work/tasks' },
      { label: 'Открыть продажи', path: '/sales' },
    ],
  },
  '/apps/catalog': {
    title: 'Каталог приложений',
    description:
      'Витрина расширений и модулей находится в разработке. Управление тарифами и компанией доступно ниже.',
    icon: 'package',
    exits: [
      { label: 'Открыть тарифы', path: '/storefront' },
      { label: 'Открыть организацию', path: '/admin/organization' },
    ],
  },
  '/apps/connected': {
    title: 'Подключённые приложения',
    description:
      'Список установленных расширений ещё не подключён. Управление компанией и доступом доступно в разделе «Управление».',
    icon: 'plug',
    exits: [
      { label: 'Открыть организацию', path: '/admin/organization' },
      { label: 'Открыть тарифы', path: '/storefront' },
    ],
  },
  '/admin/organization': {
    title: 'Организация',
    description: 'Управление структурой компании и сотрудниками.',
    icon: 'building',
    restrictedSectionId: 'admin',
    exits: [{ label: 'Открыть задачи', path: '/work/tasks' }],
  },
  '/admin/access': {
    title: 'Доступ и роли',
    description: 'Управление ролями и правами доступа.',
    icon: 'shield',
    restrictedSectionId: 'admin',
    exits: [{ label: 'Открыть задачи', path: '/work/tasks' }],
  },
  '/admin/settings': {
    title: 'Настройки компании',
    description:
      'Общие настройки компании ещё не вынесены на отдельный экран. Структура и роли доступны в соседних вкладках управления.',
    icon: 'settings',
    restrictedSectionId: 'admin',
    exits: [
      { label: 'Открыть организацию', path: '/admin/organization' },
      { label: 'Доступ и роли', path: '/admin/access' },
    ],
  },
  '/admin/billing': {
    title: 'Подписка',
    description:
      'Детализация подписки и счетов находится в разработке. Посмотреть тарифы и заказы компании можно на витрине.',
    icon: 'briefcase',
    restrictedSectionId: 'admin',
    exits: [
      { label: 'Тарифы и заказы', path: '/storefront' },
      { label: 'Открыть организацию', path: '/admin/organization' },
    ],
  },
  '/admin/integrations': {
    title: 'Интеграции',
    description:
      'Экран подключения внешних сервисов находится в разработке. Настройка организации и прав уже доступна.',
    icon: 'plug',
    restrictedSectionId: 'admin',
    exits: [
      { label: 'Открыть организацию', path: '/admin/organization' },
      { label: 'Доступ и роли', path: '/admin/access' },
    ],
  },
  '/admin/audit': {
    title: 'Журнал аудита',
    description:
      'Просмотр журнала безопасности и изменений ещё не подключён. Управление ролями и доступом уже работает.',
    icon: 'shield',
    restrictedSectionId: 'admin',
    exits: [
      { label: 'Доступ и роли', path: '/admin/access' },
      { label: 'Открыть организацию', path: '/admin/organization' },
    ],
  },
  '/bi/dashboards': {
    title: 'Дашборды',
    description:
      'Конструктор аналитических дашбордов ещё находится в разработке. Рабочие данные доступны в продажах и проектах.',
    icon: 'bar-chart-3',
    restrictedSectionId: 'bi',
    exits: [
      { label: 'Открыть продажи', path: '/sales' },
      { label: 'Открыть проекты', path: '/work/projects' },
    ],
  },
  '/bi/datasets': {
    title: 'Наборы данных',
    description:
      'Управление наборами данных для отчётов ещё не подключено. Перейдите к рабочим спискам продаж или проектов.',
    icon: 'layers',
    restrictedSectionId: 'bi',
    exits: [
      { label: 'Открыть продажи', path: '/sales' },
      { label: 'Открыть проекты', path: '/work/projects' },
    ],
  },
  '/marketing/campaigns': {
    title: 'Рассылки',
    description:
      'Этот адрес пока не подключён к отдельному разделу. Управление кампаниями доступно на странице маркетинга.',
    icon: 'megaphone',
    exits: [
      { label: 'Открыть маркетинг', path: '/sales/marketing' },
      { label: 'Открыть продажи', path: '/sales' },
    ],
  },
  '/marketing/segments': {
    title: 'Сегменты',
    description:
      'Редактор сегментов аудитории доступен в составе раздела маркетинга. Этот короткий адрес пока работает как макет.',
    icon: 'users',
    exits: [
      { label: 'Открыть маркетинг', path: '/sales/marketing' },
      { label: 'Открыть продажи', path: '/sales' },
    ],
  },
}

const RESTRICTED_PREFIXES: ReadonlyArray<{ prefix: string; sectionId: 'admin' | 'bi' }> = [
  { prefix: '/admin', sectionId: 'admin' },
  { prefix: '/bi', sectionId: 'bi' },
]

export function sanitizeSectionQuery(
  query: Record<string, unknown> | undefined,
  defaultQuery?: Readonly<Record<string, string>>,
): Record<string, string | string[]> {
  const result: Record<string, string | string[]> = {}
  if (query) {
    for (const [key, rawValue] of Object.entries(query)) {
      if (!ALLOWED_SECTION_QUERY_KEYS.has(key)) continue
      if (key === 'panels' && typeof rawValue !== 'string') continue
      if (typeof rawValue === 'string') {
        const trimmed = rawValue.trim()
        if (trimmed) result[key] = trimmed
      } else if (Array.isArray(rawValue)) {
        const values = rawValue
          .filter((item): item is string => typeof item === 'string')
          .map((item) => item.trim())
          .filter(Boolean)
        if (values.length === 1 || (values.length > 1 && SINGLE_VALUE_QUERY_KEYS.has(key))) {
          result[key] = values[0]!
        } else if (values.length > 1) {
          result[key] = values
        }
      }
    }
  }
  if (defaultQuery) {
    for (const [key, value] of Object.entries(defaultQuery)) {
      if (ALLOWED_SECTION_QUERY_KEYS.has(key) && result[key] === undefined && value) {
        result[key] = value
      }
    }
  }
  // readPanels accepts a valid prefix. An alias must preserve the whole stack or discard it.
  if (result.panels !== undefined) {
    const stack = readPanels({ path: '/', query: result })
    if (!stack.length || stack.map(panelKey).join(',') !== result.panels) delete result.panels
  }
  return result
}

export function resolveSectionAlias(
  rawPath: string,
  query?: Record<string, unknown>,
  hash?: string,
  visited: Set<string> = new Set(),
): SectionAliasTarget | null {
  const normalized = normalizeSectionPath(rawPath)
  if (!Object.hasOwn(SECTION_ROUTE_ALIASES, normalized)) return null

  const rule = SECTION_ROUTE_ALIASES[normalized]!
  const targetPath = normalizeSectionPath(rule.targetPath)
  if (
    targetPath === normalized ||
    visited.has(targetPath) ||
    Object.hasOwn(SECTION_ROUTE_ALIASES, targetPath)
  ) {
    return null
  }

  visited.add(normalized)
  const cleanHash = typeof hash === 'string' && hash.startsWith('#') && hash.length > 1 ? hash : undefined
  return {
    path: targetPath,
    query: sanitizeSectionQuery(query, rule.defaultQuery),
    ...(cleanHash ? { hash: cleanHash } : {}),
  }
}

export function findExactNavInfo(
  entries: readonly SidebarEntry[],
  rawPath: string,
): ExactNavInfo | null {
  const target = normalizeSectionPath(rawPath)
  const items = flattenSidebarItems(entries)

  for (const section of items) {
    if (section.top_menu?.length) {
      for (const top of section.top_menu) {
        if (top.children?.length) {
          for (const child of top.children) {
            if (normalizeSectionPath(child.route) === target) {
              const breadcrumbs = [section.title]
              if (top.title !== section.title) breadcrumbs.push(top.title)
              if (child.title !== top.title && child.title !== section.title) {
                breadcrumbs.push(child.title)
              }
              return {
                section,
                topItem: top,
                childItem: child,
                railTab: null,
                breadcrumbs,
                title: child.title,
              }
            }
          }
        }
        if (normalizeSectionPath(top.route) === target) {
          const breadcrumbs = [section.title]
          if (top.title !== section.title) breadcrumbs.push(top.title)
          return {
            section,
            topItem: top,
            childItem: null,
            railTab: null,
            breadcrumbs,
            title: top.title,
          }
        }
      }
    }

    if (section.workspace_rail?.tabs?.length) {
      for (const tab of section.workspace_rail.tabs) {
        if (normalizeSectionPath(tab.route) === target) {
          const breadcrumbs = [section.title]
          if (tab.title !== section.title) breadcrumbs.push(tab.title)
          return {
            section,
            topItem: null,
            childItem: null,
            railTab: tab,
            breadcrumbs,
            title: tab.title,
          }
        }
      }
    }

    if (section.route && normalizeSectionPath(section.route) === target) {
      return {
        section,
        topItem: null,
        childItem: null,
        railTab: null,
        breadcrumbs: [section.title],
        title: section.title,
      }
    }
  }

  return null
}

function findRestrictedSectionId(path: string): 'admin' | 'bi' | null {
  for (const rule of RESTRICTED_PREFIXES) {
    if (path === rule.prefix || path.startsWith(`${rule.prefix}/`)) {
      return rule.sectionId
    }
  }
  return null
}

function hasSidebarSection(entries: readonly SidebarEntry[], sectionId: string): boolean {
  return flattenSidebarItems(entries).some((item) => item.id === sectionId)
}

export function isRouteAccessible(
  entries: readonly SidebarEntry[],
  targetPath: string,
): boolean {
  const normalized = normalizeSectionPath(targetPath)
  if (!routeInstalled(normalized)) return false
  const restricted = findRestrictedSectionId(normalized)
  if (!restricted) return true
  return hasSidebarSection(entries, restricted)
}

function buildContextQuery(
  sourceQuery: Record<string, unknown> | undefined,
  extraQuery?: Readonly<Record<string, string>>,
): Record<string, string> | undefined {
  const next: Record<string, string> = {}
  if (sourceQuery) {
    for (const key of ['workspace', 'company'] as const) {
      const raw = sourceQuery[key]
      const value = typeof raw === 'string' ? raw.trim() : Array.isArray(raw) && typeof raw[0] === 'string' ? raw[0].trim() : ''
      if (value) next[key] = value
    }
  }
  if (extraQuery) {
    for (const [key, value] of Object.entries(extraQuery)) {
      if (ALLOWED_SECTION_QUERY_KEYS.has(key) && value) {
        next[key] = value
      }
    }
  }
  return Object.keys(next).length > 0 ? next : undefined
}

function resolveSafeFallbackRoute(entries: readonly SidebarEntry[], defaultRoute: string): string {
  const candidates = [defaultRoute, '/work/tasks', '/drive/files', '/messenger/chats', '/work/feed', '/sales']
  for (const candidate of candidates) {
    const normalized = normalizeSectionPath(candidate)
    if (!Object.hasOwn(SECTION_ROUTE_ALIASES, normalized) && isRouteAccessible(entries, normalized)) {
      return normalized
    }
  }
  return '/messenger/chats'
}

function labelForRoute(path: string, entries: readonly SidebarEntry[]): string {
  const exact = findExactNavInfo(entries, path)
  if (exact) return `Открыть «${exact.title}»`
  const labels: Readonly<Record<string, string>> = {
    '/messenger/chats': 'Открыть мессенджер',
    '/work/tasks': 'Открыть задачи',
    '/work/projects': 'Открыть проекты',
    '/work/feed': 'Открыть ленту',
    '/drive/files': 'Открыть Диск',
    '/sales': 'Открыть продажи',
  }
  return labels[normalizeSectionPath(path)] ?? 'В рабочий раздел'
}

function buildExits(
  preferred: readonly { readonly label: string; readonly path: string; readonly query?: Record<string, string> }[],
  entries: readonly SidebarEntry[],
  defaultRoute: string,
  sourceQuery: Record<string, unknown> | undefined,
  currentPath: string,
): SectionExitLink[] {
  const result: SectionExitLink[] = []
  const seen = new Set<string>()

  const pushExit = (label: string, rawPath: string, extraQuery?: Readonly<Record<string, string>>) => {
    const path = normalizeSectionPath(rawPath)
    if (path === currentPath || Object.hasOwn(SECTION_ROUTE_ALIASES, path)) return
    if (!isRouteAccessible(entries, path)) return
    const key = `${path}?${JSON.stringify(extraQuery ?? {})}`
    if (seen.has(key)) return
    seen.add(key)
    const query = buildContextQuery(sourceQuery, extraQuery)
    result.push({
      label,
      path,
      ...(query ? { query } : {}),
      primary: result.length === 0,
    })
  }

  for (const exit of preferred) {
    pushExit(exit.label, exit.path, exit.query)
  }

  if (result.length === 0) {
    const fallback = resolveSafeFallbackRoute(entries, defaultRoute)
    pushExit(labelForRoute(fallback, entries), fallback)
  }

  if (result.length === 1) {
    const secondary = ['/work/tasks', '/drive/files', '/messenger/chats'].find(
      (candidate) => candidate !== result[0]!.path && isRouteAccessible(entries, candidate),
    )
    if (secondary) {
      pushExit(labelForRoute(secondary, entries), secondary)
    }
  }

  return result.slice(0, 3)
}

export function resolveSectionView(options: {
  path: string
  query: Record<string, unknown>
  sidebar: readonly SidebarEntry[]
  defaultRoute: string
  roleName?: string | null
  companyName?: string | null
  bootstrapReady: boolean
}): ResolvedSectionView {
  const path = normalizeSectionPath(options.path)
  const exact = findExactNavInfo(options.sidebar, path)
  const catalog = Object.hasOwn(SECTION_CATALOG, path) ? SECTION_CATALOG[path]! : undefined
  const restrictedId = catalog?.restrictedSectionId ?? findRestrictedSectionId(path)
  const roleName = options.roleName?.trim() || null
  const companyName = options.companyName?.trim() || null

  // 1. Forbidden: known restricted section withheld from the active role/company menu
  if (
    options.bootstrapReady &&
    !exact &&
    restrictedId !== null &&
    catalog !== undefined &&
    !hasSidebarSection(options.sidebar, restrictedId)
  ) {
    const fallback = resolveSafeFallbackRoute(options.sidebar, options.defaultRoute)
    const contextParts: string[] = []
    if (roleName) contextParts.push(`для роли «${roleName}»`)
    if (companyName) contextParts.push(`в компании «${companyName}»`)
    const contextClause = contextParts.length > 0 ? ` ${contextParts.join(' ')}` : ''
    return {
      kind: 'forbidden',
      path,
      title: catalog.title,
      emptyTitle: `Нет доступа к разделу «${catalog.title}»`,
      description: `Этот раздел недоступен${contextClause}. Выберите другую компанию или роль либо обратитесь к администратору.`,
      icon: 'shield',
      badgeLabel: 'Нет доступа',
      badgeType: 'warning',
      breadcrumbs: [],
      roleName,
      companyName,
      exits: buildExits(
        [{ label: labelForRoute(fallback, options.sidebar), path: fallback }],
        options.sidebar,
        options.defaultRoute,
        options.query,
        path,
      ),
    }
  }

  // 2. Prototype: exact menu item or catalogued unconnected section accessible to this role
  if (exact || catalog) {
    const title = exact?.title ?? catalog?.title ?? 'Раздел'
    const description =
      catalog?.description ??
      'Этот раздел присутствует в меню как макет и ещё не подключён к рабочим данным. Перейдите к одному из доступных разделов.'
    const icon = catalog?.icon ?? exact?.section.icon ?? 'layers'
    const breadcrumbs = exact?.breadcrumbs ?? [title]
    return {
      kind: 'prototype',
      path,
      title,
      emptyTitle: `Раздел «${title}» пока работает как макет`,
      description,
      icon,
      badgeLabel: 'Макет · в разработке',
      badgeType: 'info',
      breadcrumbs,
      roleName,
      companyName,
      exits: buildExits(
        catalog?.exits ?? [],
        options.sidebar,
        options.defaultRoute,
        options.query,
        path,
      ),
    }
  }

  // 3. Not found: unknown path or unknown sub-path
  const fallback = resolveSafeFallbackRoute(options.sidebar, options.defaultRoute)
  return {
    kind: 'not_found',
    path,
    title: 'Страница не найдена',
    emptyTitle: 'Такого раздела нет',
    description:
      'Проверьте адрес ссылки — страница могла быть перенесена или удалена. Вы можете вернуться назад или перейти в рабочий раздел.',
    icon: 'search',
    badgeLabel: 'Не найден',
    badgeType: 'default',
    breadcrumbs: [],
    roleName,
    companyName,
    exits: buildExits(
      [{ label: labelForRoute(fallback, options.sidebar), path: fallback }],
      options.sidebar,
      options.defaultRoute,
      options.query,
      path,
    ),
  }
}
</script>

<script setup lang="ts">
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import {
  FxBreadcrumb,
  FxBreadcrumbItem,
  FxCard,
  FxSpin,
  FxTag,
} from '~/components/ui/controls'
import FxButton from '~/components/ui/FxButton.vue'
import FxEmptyState from '~/components/ui/FxEmptyState.vue'
import { useShellStore } from '~/stores/shell.store'

const route = useRoute()
const router = useRouter()
const shell = useShellStore()

const isBootstrapping = computed(() => !shell.bootstrap && shell.loading)

const view = computed(() =>
  resolveSectionView({
    path: route.path,
    query: route.query,
    sidebar: shell.sidebarEntries,
    defaultRoute: shell.defaultRoute,
    roleName: shell.bootstrap?.context.active_role_name ?? null,
    companyName: shell.bootstrap?.context.company_name ?? null,
    bootstrapReady: Boolean(shell.bootstrap),
  }),
)

const emptyVariant = computed<'default' | 'search' | 'forbidden'>(() => {
  if (view.value.kind === 'forbidden') return 'forbidden'
  if (view.value.kind === 'not_found') return 'search'
  return 'default'
})

async function openExit(exit: SectionExitLink): Promise<void> {
  if (shell.mobileDrawerOpen) {
    shell.setMobileDrawer(false)
  }
  await router.push({
    path: exit.path,
    ...(exit.query ? { query: exit.query } : {}),
  })
}

async function goBack(): Promise<void> {
  if (shell.mobileDrawerOpen) {
    shell.setMobileDrawer(false)
  }
  if (typeof window !== 'undefined' && window.history.length > 1) {
    router.back()
    return
  }
  const fallback = view.value.exits[0]
  if (fallback) {
    await openExit(fallback)
  }
}
</script>

<template>
  <div v-if="isBootstrapping" class="fx-section-view__loading" role="status" data-section-loading>
    <FxSpin size="medium" />
    <span>Загрузка раздела…</span>
  </div>

  <div v-else class="fx-section-view" :data-section-state="view.kind">
    <FxCard :bordered="true" class="fx-section-view__card">
      <div class="fx-section-view__header">
        <div class="fx-section-view__heading">
          <FxBreadcrumb v-if="view.breadcrumbs.length > 0" class="fx-section-view__crumbs">
            <FxBreadcrumbItem v-for="(crumb, idx) in view.breadcrumbs" :key="idx" :clickable="false">
              {{ crumb }}
            </FxBreadcrumbItem>
          </FxBreadcrumb>
          <h1 class="fx-section-view__title">{{ view.title }}</h1>
        </div>

        <div class="fx-section-view__meta">
          <FxTag size="small" :bordered="false" :type="view.badgeType" data-section-badge>
            {{ view.badgeLabel }}
          </FxTag>
          <FxTag
            v-if="view.kind === 'prototype' && view.roleName"
            size="small"
            :bordered="false"
            type="default"
          >
            {{ view.roleName }}
          </FxTag>
        </div>
      </div>

      <FxEmptyState
        :variant="emptyVariant"
        :icon="view.icon"
        :title="view.emptyTitle"
        :description="view.description"
      >
        <template #actions>
          <FxButton
            v-for="exit in view.exits"
            :key="`${exit.path}-${exit.label}`"
            :type="exit.primary ? 'primary' : 'default'"
            :secondary="!exit.primary"
            size="medium"
            :data-section-exit="exit.path"
            @click="openExit(exit)"
          >
            {{ exit.label }}
          </FxButton>
          <FxButton secondary size="medium" data-section-back @click="goBack">
            Назад
          </FxButton>
        </template>
      </FxEmptyState>

      <p v-if="view.kind === 'not_found'" class="fx-section-view__path" data-section-path>
        Запрошенный адрес: <span>{{ view.path }}</span>
      </p>
    </FxCard>
  </div>
</template>

<style scoped lang="scss">
.fx-section-view {
  max-width: 960px;
  margin: 0 auto;

  &__loading {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: var(--spacing-sm);
    min-height: 240px;
    color: var(--color-text-muted);
    font-size: var(--text-sm);
  }

  &__card {
    border-color: var(--color-border);
  }

  &__header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: var(--spacing-md);
    margin-bottom: var(--spacing-lg);
    flex-wrap: wrap;
  }

  &__heading {
    display: flex;
    flex-direction: column;
    gap: var(--spacing-2xs);
    min-width: 0;
  }

  &__crumbs {
    font-size: var(--text-xs);
    color: var(--color-text-muted);
  }

  &__title {
    margin: 0;
    font-size: var(--text-2xl);
    font-weight: 700;
    color: var(--color-text);
    overflow-wrap: anywhere;
  }

  &__meta {
    display: flex;
    align-items: center;
    gap: var(--spacing-xs);
    flex-wrap: wrap;
  }

  &__path {
    margin: var(--spacing-md) 0 0;
    text-align: center;
    font-size: var(--text-xs);
    color: var(--color-text-muted);
    overflow-wrap: anywhere;

    span {
      color: var(--color-text);
      font-weight: 500;
    }
  }

  @include fx-respond-below($bp-mobile) {
    &__title {
      font-size: var(--text-xl);
    }

    &__card :deep(.fx-empty-state__actions button) {
      min-height: var(--layout-touch-target);
    }
  }
}
</style>
