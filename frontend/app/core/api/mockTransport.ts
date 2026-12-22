import * as v from 'valibot'
import {
  type AccountSummary,
  type AccountsResponse,
  type ForgotPasswordRequest,
  type LoginRequest,
  type LoginResponse,
  type MeResponse,
  type SwitchAccountResponse,
  type SwitchRoleResponse,
  type TwoFactorChallengeRequest,
} from '~/core/contracts/auth.contracts'
import { ApiError } from '~/core/contracts/problem.contracts'
import {
  type ShellBootstrap,
  ShellBootstrapSchema,
  type SidebarEntry,
} from '~/core/contracts/shell.contracts'
import type { ApiContextHeaders, ApiTransport } from './transport'

interface MockState {
  authenticated: boolean
  pendingMfa: boolean
  email: string
  fullName: string
  accountId: string
  companyId: string
  roleId: string
  sessionEpoch: number
}

const STORAGE_KEY = 'flexcrm.mock.session.v1'

const MOCK_ACCOUNTS: AccountSummary[] = [
  {
    account_id: '01941234-aaaa-7000-8000-000000000001',
    slug: 'buro-sever',
    display_name: 'Бюро Север',
    status: 'active',
    last_company_id: '01941234-bbbb-7000-8000-000000000010',
  },
  {
    account_id: '01941234-aaaa-7000-8000-000000000002',
    slug: 'axioma-stroy',
    display_name: 'Аксиома Строй',
    status: 'active',
    last_company_id: '01941234-bbbb-7000-8000-000000000020',
  },
]

const ROLES_BY_ACCOUNT: Record<string, Array<{ role_id: string; code: string; name: string }>> = {
  '01941234-aaaa-7000-8000-000000000001': [
    { role_id: 'role_head', code: 'department_head', name: 'Руководитель отдела' },
    { role_id: 'role_manager', code: 'manager', name: 'Менеджер' },
  ],
  '01941234-aaaa-7000-8000-000000000002': [
    { role_id: 'role_admin', code: 'account_admin', name: 'Администратор' },
    { role_id: 'role_manager', code: 'manager', name: 'Менеджер' },
  ],
}

function sleep(ms: number): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, ms))
}

function readPersistedState(defaultTenantSlug: string | null): MockState {
  const matchedAccount =
    MOCK_ACCOUNTS.find((a) => a.slug === defaultTenantSlug) ?? MOCK_ACCOUNTS[0]!
  const defaultRoles = ROLES_BY_ACCOUNT[matchedAccount.account_id]!
  const fallback: MockState = {
    authenticated: false,
    pendingMfa: false,
    email: 'marina.sokolova@flexcrm.ru',
    fullName: 'Марина Соколова',
    accountId: matchedAccount.account_id,
    companyId: matchedAccount.last_company_id!,
    roleId: defaultRoles[0]!.role_id,
    sessionEpoch: 1,
  }

  if (typeof window === 'undefined') return fallback
  try {
    const raw = window.sessionStorage.getItem(STORAGE_KEY)
    if (!raw) return fallback
    return { ...fallback, ...(JSON.parse(raw) as Partial<MockState>) }
  } catch {
    return fallback
  }
}

function writePersistedState(state: MockState): void {
  if (typeof window === 'undefined') return
  try {
    window.sessionStorage.setItem(STORAGE_KEY, JSON.stringify(state))
  } catch {
    // ignore storage quota failures
  }
}

function buildSidebarForContext(accountId: string, roleId: string): SidebarEntry[] {
  const isManagerOnly = roleId === 'role_manager'
  const messengerRailTabs = [
    { id: 'chats', title: 'Все', icon: 'message-circle', route: '/messenger/chats' },
    { id: 'tasks', title: 'Задачи', icon: 'check-square', route: '/messenger/tasks' },
  ]

  const entries: SidebarEntry[] = [
    {
      id: 'my-day',
      type: 'item',
      section_group: 'primary',
      title: 'Мой день',
      icon: 'calendar-check',
      route: '/my-day/today',
      badge_count: 3,
      badge_tone: 'alert',
      top_menu: [
        { id: 'today', title: 'Сегодня', route: '/my-day/today', priority: 100 },
        {
          id: 'inbox',
          title: 'Входящие',
          route: '/my-day/inbox',
          priority: 90,
          badge_count: 3,
          badge_tone: 'alert',
        },
        {
          id: 'approvals',
          title: 'Согласования',
          route: '/my-day/approvals',
          priority: 80,
        },
      ],
    },
    {
      id: 'teamwork',
      type: 'group',
      section_group: 'primary',
      title: 'Совместная работа',
      icon: 'layers',
      default_expanded: true,
      children: [
        {
          id: 'messenger',
          type: 'item',
          title: 'Мессенджер',
          icon: 'message-circle',
          route: '/messenger/chats',
          pinned: true,
          surface_mode: 'embedded_rail',
          workspace_rail: {
            mode: 'embedded_vertical_tabs',
            tabs: messengerRailTabs,
          },
        },
        {
          id: 'assistant',
          type: 'item',
          title: 'Помощник AI',
          icon: 'sparkles',
          route: '/assistant/dialogs',
          top_menu: [
            {
              id: 'dialogs',
              title: 'Диалоги',
              route: '/assistant/dialogs',
              priority: 100,
            },
            {
              id: 'knowledge',
              title: 'База знаний',
              route: '/assistant/knowledge',
              priority: 90,
            },
            {
              id: 'actions',
              title: 'Действия',
              route: '/assistant/actions',
              priority: 80,
            },
          ],
        },
        {
          id: 'feed',
          type: 'item',
          title: 'Лента',
          icon: 'newspaper',
          route: '/feed/all',
          badge_count: 2,
          badge_tone: 'primary',
          quick_create: { title: 'Новое сообщение', action: 'feed.create_post' },
          top_menu: [
            { id: 'all', title: 'Все публикации', route: '/feed/all', priority: 100 },
            { id: 'groups', title: 'Мои группы', route: '/feed/groups', priority: 90 },
            {
              id: 'ack',
              title: 'К ознакомлению',
              route: '/feed/ack',
              priority: 80,
              badge_count: 2,
              badge_tone: 'primary',
            },
          ],
        },
        {
          id: 'drive',
          type: 'item',
          title: 'Диск',
          icon: 'hard-drive',
          route: '/drive/files',
          pinned: true,
        },
        {
          id: 'projects',
          type: 'item',
          title: 'Проекты',
          route: '/work/projects',
          icon: 'folder',
          pinned: true,
        },
      ],
    },
    {
      id: 'sales',
      type: 'item',
      section_group: 'primary',
      title: 'Продажи',
      icon: 'briefcase',
      route: '/sales/deals',
      quick_create: { title: 'Новая сделка', action: 'crm.create_deal' },
      top_menu: [
        {
          id: 'deals',
          title: 'Сделки',
          route: '/sales/deals',
          priority: 100,
          children: [
            { id: 'deals-pipeline', title: 'Воронка продаж', route: '/sales/deals' },
            { id: 'deals-list', title: 'Реестр сделок', route: '/sales/deals/list' },
          ],
        },
        { id: 'leads', title: 'Обращения', route: '/sales/inquiries', priority: 95 },
        {
          id: 'clients',
          title: 'Клиенты',
          route: '/sales/clients',
          priority: 90,
          children: [
            { id: 'contacts', title: 'Контакты', route: '/sales/clients' },
            { id: 'companies', title: 'Компании', route: '/sales/clients/companies' },
          ],
        },
        { id: 'quotes', title: 'Предложения', route: '/sales/quotes', priority: 80 },
        { id: 'orders', title: 'Заказы', route: '/sales/orders', priority: 70 },
        { id: 'analytics', title: 'Аналитика', route: '/sales/analytics', priority: 60 },
        { id: 'catalog', title: 'Каталог', route: '/sales/catalog', priority: 30 },
        { id: 'settings', title: 'Настройки CRM', route: '/sales/settings', priority: 10 },
      ],
    },
    {
      id: 'work',
      type: 'item',
      section_group: 'primary',
      title: 'Задачи',
      icon: 'check-square',
      route: '/work/tasks',
      badge_count: 4,
      badge_tone: 'primary',
      quick_create: { title: 'Новая задача', action: 'tasks.create' },
      top_menu: [
        {
          id: 'tasks',
          title: 'Задачи',
          route: '/work/tasks',
          priority: 100,
          badge_count: 4,
          badge_tone: 'primary',
        },
        { id: 'projects', title: 'Проекты', route: '/work/projects', priority: 90 },
        { id: 'boards', title: 'Доски', route: '/work/boards', priority: 85 },
        { id: 'calendar', title: 'Календарь', route: '/work/calendar', priority: 80 },
        { id: 'time', title: 'Учёт времени', route: '/work/time', priority: 70 },
        { id: 'processes', title: 'Процессы', route: '/work/processes', priority: 30 },
        {
          id: 'automation',
          title: 'Автоматизация',
          route: '/work/automation',
          priority: 20,
        },
      ],
    },
    {
      id: 'apps',
      type: 'group',
      section_group: 'secondary',
      title: 'Приложения',
      icon: 'grid',
      default_expanded: false,
      children: [
        {
          id: 'apps-catalog',
          type: 'item',
          title: 'Каталог',
          icon: 'package',
          route: '/apps/catalog',
          top_menu: [
            { id: 'catalog', title: 'Каталог', route: '/apps/catalog', priority: 100 },
            {
              id: 'connected',
              title: 'Подключённые',
              route: '/apps/connected',
              priority: 90,
            },
          ],
        },
        {
          id: 'apps-connected',
          type: 'item',
          title: 'Подключённые',
          icon: 'plug',
          route: '/apps/connected',
          top_menu: [
            {
              id: 'connected',
              title: 'Подключённые',
              route: '/apps/connected',
              priority: 100,
            },
            { id: 'catalog', title: 'Каталог', route: '/apps/catalog', priority: 90 },
          ],
        },
      ],
    },
    ...(!isManagerOnly
      ? [
          {
            id: 'admin',
            type: 'item' as const,
            section_group: 'secondary' as const,
            title: 'Управление',
            icon: 'shield',
            route: '/admin/organization',
            top_menu: [
              {
                id: 'org',
                title: 'Организация',
                route: '/admin/organization',
                priority: 100,
              },
              {
                id: 'access',
                title: 'Доступ и роли',
                route: '/admin/access',
                priority: 90,
              },
              {
                id: 'billing',
                title: 'Подписка',
                route: '/admin/billing',
                priority: 80,
              },
              {
                id: 'integrations',
                title: 'Интеграции',
                route: '/admin/integrations',
                priority: 70,
              },
              { id: 'audit', title: 'Аудит', route: '/admin/audit', priority: 60 },
              {
                id: 'settings',
                title: 'Настройки',
                route: '/admin/settings',
                priority: 20,
              },
            ],
          },
        ]
      : []),
    {
      id: 'bi',
      type: 'item',
      section_group: 'more',
      title: 'BI Конструктор',
      icon: 'bar-chart-3',
      route: '/bi/dashboards',
      top_menu: [
        { id: 'dashboards', title: 'Дашборды', route: '/bi/dashboards', priority: 100 },
        { id: 'datasets', title: 'Наборы данных', route: '/bi/datasets', priority: 90 },
      ],
    },
    {
      id: 'marketing',
      type: 'item',
      section_group: 'more',
      title: 'Маркетинг',
      icon: 'megaphone',
      route: '/marketing/campaigns',
      top_menu: [
        {
          id: 'campaigns',
          title: 'Рассылки',
          route: '/marketing/campaigns',
          priority: 100,
        },
        { id: 'segments', title: 'Сегменты', route: '/marketing/segments', priority: 90 },
      ],
    },
  ]

  return entries
}

export function createMockTransport(defaultTenantSlug: string | null = null): ApiTransport {
  let state = readPersistedState(defaultTenantSlug)

  return {
    mode: 'mock',

    async login(payload: LoginRequest): Promise<LoginResponse> {
      await sleep(180)
      const email = payload.email.trim().toLowerCase()
      if (email === 'bad@flexcrm.ru' || payload.password.length < 4) {
        throw new ApiError({
          type: 'urn:flexcrm:error:invalid_credentials',
          title: 'Неверные учётные данные',
          status: 422,
          error_code: 'auth.invalid_credentials',
          detail: 'Неверный email или пароль. Проверьте данные и попробуйте снова.',
        })
      }

      if (email === '2fa@flexcrm.ru') {
        state = {
          ...state,
          email,
          fullName: 'Марина Соколова (2FA)',
          pendingMfa: true,
          authenticated: false,
        }
        writePersistedState(state)
        return { two_factor: true }
      }

      state = {
        ...state,
        email,
        fullName: email.startsWith('ivan') ? 'Иван Петров' : 'Марина Соколова',
        pendingMfa: false,
        authenticated: true,
      }
      writePersistedState(state)
      return {
        two_factor: false,
        identity_id: '01941234-1111-7000-8000-000000000099',
        refresh_token: `flx_refresh_${'a'.repeat(64)}`,
        accounts: MOCK_ACCOUNTS,
      }
    },

    async verifyTwoFactor(payload: TwoFactorChallengeRequest): Promise<LoginResponse> {
      await sleep(160)
      if (!state.pendingMfa) {
        throw new ApiError({
          type: 'urn:flexcrm:error:mfa_expired',
          title: 'Сессия подтверждения истекла',
          status: 401,
          error_code: 'auth.mfa_expired',
          detail: 'Запрос второго фактора истёк. Войдите заново.',
        })
      }
      const validCode = 'code' in payload && payload.code === '123456'
      const validRecovery =
        'recovery_code' in payload && payload.recovery_code === 'FLEXCRM-BACKUP-0000-0000-0000001'
      if (!validCode && !validRecovery) {
        throw new ApiError({
          type: 'urn:flexcrm:error:invalid_mfa_code',
          title: 'Неверный код подтверждения',
          status: 422,
          error_code: 'auth.invalid_mfa_code',
          detail:
            'Для демо используйте код 123456 или резервный код FLEXCRM-BACKUP-0000-0000-0000001.',
        })
      }
      state = { ...state, pendingMfa: false, authenticated: true }
      writePersistedState(state)
      return {
        two_factor: false,
        identity_id: '01941234-1111-7000-8000-000000000099',
        refresh_token: `flx_refresh_${'b'.repeat(64)}`,
        accounts: MOCK_ACCOUNTS,
      }
    },

    async forgotPassword(): Promise<{ status: string }> {
      await sleep(150)
      return { status: 'accepted' }
    },

    async register() {
      throw new ApiError({ type: 'about:blank', title: 'В деморежиме письма не отправляются.', status: 503 })
    },

    async verifyEmail() {
      throw new ApiError({ type: 'about:blank', title: 'В деморежиме регистрация недоступна.', status: 503 })
    },

    async fetchMe(): Promise<MeResponse> {
      await sleep(80)
      if (!state.authenticated) {
        throw new ApiError({
          type: 'urn:flexcrm:error:unauthenticated',
          title: 'Требуется вход',
          status: 401,
          error_code: 'auth.unauthenticated',
          detail: 'Сессия не найдена или завершена.',
        })
      }
      return {
        identity: {
          id: '01941234-1111-7000-8000-000000000099',
          email: state.email,
          full_name: state.fullName,
          avatar_url: null,
          locale: 'ru-RU',
          timezone: 'Europe/Moscow',
          profile_version: 1,
        },
        account_id: state.accountId,
        company_id: state.companyId,
        company_mode: 'single',
        locale: 'ru-RU',
        timezone: 'Europe/Moscow',
        active_role_id: state.roleId,
        session_epoch: state.sessionEpoch,
      }
    },

    async fetchAccounts(): Promise<AccountsResponse> {
      return { accounts: MOCK_ACCOUNTS }
    },

    async switchAccount(
      accountId: string,
      companyId?: string | null,
    ): Promise<SwitchAccountResponse> {
      await sleep(120)
      const acc = MOCK_ACCOUNTS.find((a) => a.account_id === accountId)
      if (!acc) {
        throw new ApiError({
          type: 'urn:flexcrm:error:account_not_found',
          title: 'Пространство не найдено',
          status: 404,
          error_code: 'tenant.account_not_found',
          detail: 'Выбранное рабочее пространство недоступно.',
        })
      }
      const roles = ROLES_BY_ACCOUNT[acc.account_id]!
      state = {
        ...state,
        accountId: acc.account_id,
        companyId: companyId ?? acc.last_company_id!,
        roleId: roles[0]!.role_id,
        sessionEpoch: state.sessionEpoch + 1,
      }
      writePersistedState(state)
      return {
        account_id: state.accountId,
        company_id: state.companyId,
        expires_in: 45,
      }
    },

    async switchRole(
      companyId: string,
      roleId: string,
      _context?: ApiContextHeaders,
    ): Promise<SwitchRoleResponse> {
      await sleep(100)
      const roles = ROLES_BY_ACCOUNT[state.accountId] ?? []
      const role = roles.find((r) => r.role_id === roleId) ?? roles[0]!
      state = {
        ...state,
        companyId,
        roleId: role.role_id,
        sessionEpoch: state.sessionEpoch + 1,
      }
      writePersistedState(state)
      return {
        company_id: state.companyId,
        active_role_id: role.role_id,
        role_code: role.code,
        role_revision: state.sessionEpoch,
        session_epoch: state.sessionEpoch,
        company_mode: 'single',
        ui_capabilities_hash: `mock-${state.accountId}-${role.role_id}`,
      }
    },

    async fetchShellBootstrap(): Promise<ShellBootstrap> {
      await sleep(90)
      if (!state.authenticated) {
        throw new ApiError({
          type: 'urn:flexcrm:error:unauthenticated',
          title: 'Требуется вход',
          status: 401,
          error_code: 'auth.unauthenticated',
          detail: 'Сессия не найдена или завершена.',
        })
      }

      const acc = MOCK_ACCOUNTS.find((a) => a.account_id === state.accountId) ?? MOCK_ACCOUNTS[0]!
      const roles = ROLES_BY_ACCOUNT[acc.account_id]!
      const activeRole = roles.find((r) => r.role_id === state.roleId) ?? roles[0]!
      const isAxioma = acc.slug === 'axioma-stroy'

      const payload: ShellBootstrap = {
        schema_version: 'ui-bootstrap/v1',
        tenant: {
          account_id: acc.account_id,
          slug: acc.slug,
          display_name: acc.display_name,
          logo_text: 'FlexCRM',
          subdomain_host: `${acc.slug}.flex1.ru`,
          theme_patch: isAxioma
            ? {
                version: 1,
                vars: {
                  '--color-action-primary': '#0f766e',
                  '--color-action-primary-hover': '#0d5f59',
                  '--color-action-primary-pressed': '#0a4a45',
                  '--color-on-primary': '#ffffff',
                  '--color-focus-ring': '#14b8a6',
                },
              }
            : null,
        },
        context: {
          company_id: state.companyId,
          company_name: isAxioma ? 'ГК «Аксиома Строй»' : 'ООО «Бюро Север»',
          companies: [
            {
              company_id: state.companyId,
              name: isAxioma ? 'ГК «Аксиома Строй»' : 'ООО «Бюро Север»',
            },
          ],
          active_role_id: activeRole.role_id,
          active_role_name: activeRole.name,
          switchable_roles: roles,
          locale: 'ru-RU',
          timezone: 'Europe/Moscow',
          ui_capabilities_hash: `mock-${acc.slug}-${activeRole.role_id}`,
          role_epoch: state.sessionEpoch,
        },
        navigation: {
          default_route: '/messenger/chats',
          sidebar: buildSidebarForContext(acc.account_id, activeRole.role_id),
        },
        topbar_actions: {
          global_search_enabled: true,
          notifications_unread: 3,
        },
      }

      return v.parse(ShellBootstrapSchema, payload)
    },

    async logout(): Promise<void> {
      await sleep(60)
      state = { ...state, authenticated: false, pendingMfa: false }
      writePersistedState(state)
    },
  }
}
