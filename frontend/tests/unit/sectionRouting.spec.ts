import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import { NMessageProvider } from 'naive-ui'
import { defineComponent, h, nextTick, vaporInteropPlugin } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { workspaceExtensions } from '~/core/contracts/extensions'
import type { ShellBootstrap, SidebarEntry } from '~/core/contracts/shell.contracts'
import { flattenSidebarItems } from '~/core/navigation/navTree'
import NavHorizontalBar from '~/components/navigation/NavHorizontalBar.vue'
import SalesScreen from '~/features/sales/SalesScreen.vue'
import SectionScreen from '~/features/workspace/SectionScreen.vue'
import SectionOverviewView, {
  SECTION_CATALOG,
  SECTION_ROUTE_ALIASES,
  findExactNavInfo,
  normalizeSectionPath,
  resolveSectionAlias,
  resolveSectionView,
  sanitizeSectionQuery,
} from '~/features/workspace/SectionOverviewView.vue'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { useShellStore } from '~/stores/shell.store'

vi.mock('~/features/sales/ClientPicker.vue', async (importOriginal) => ({
  ...await importOriginal<typeof import('~/features/sales/ClientPicker.vue')>(),
  createSalesApi: () => ({
    listPipelines: async () => [],
    listLostReasons: async () => [],
    listDeals: async () => ({ data: [], meta: { stages: [] } }),
    listRequests: async () => ({ data: [], meta: {} }),
    listLeads: async () => ({ data: [], meta: {} }),
    listSavedViews: async () => [],
    executeSavedView: async () => ({ rows: [] }),
  }),
}))

const IMPLEMENTED_PAGE_PREFIXES_AND_PATHS = [
  '/messenger/chats',
  '/messenger/tasks',
  '/drive/files',
  '/drive/documents',
  '/drive/boards',
  '/work/projects',
  '/work/tasks',
  '/work/calendar',
  '/work/feed',
  '/sales',
  '/sales/catalog',
  '/sales/inventory',
  '/sales/marketing',
  '/sales/signature',
  '/admin/organization',
  '/admin/access',
  '/storefront',
]

const SERVER_MENU_ROUTES = [
  '/my-day/today',
  '/my-day/inbox',
  '/my-day/approvals',
  '/messenger/chats',
  '/messenger/tasks',
  '/feed/all',
  '/feed/groups',
  '/feed/ack',
  '/drive/files',
  '/work/projects',
  '/work/tasks',
  '/sales/deals',
  '/sales/deals/list',
  '/sales/inquiries',
  '/sales/clients',
  '/sales/clients/companies',
  '/sales/analytics',
  '/admin/organization',
  '/admin/access',
  '/admin/settings',
  '/bi/dashboards',
  '/bi/datasets',
]

const MOCK_MENU_ROUTES = [
  '/my-day/today',
  '/my-day/inbox',
  '/my-day/approvals',
  '/messenger/chats',
  '/messenger/tasks',
  '/assistant/dialogs',
  '/assistant/knowledge',
  '/assistant/actions',
  '/feed/all',
  '/feed/groups',
  '/feed/ack',
  '/drive/files',
  '/work/projects',
  '/sales/deals',
  '/sales/deals/list',
  '/sales/inquiries',
  '/sales/clients',
  '/sales/clients/companies',
  '/sales/quotes',
  '/sales/orders',
  '/sales/analytics',
  '/sales/catalog',
  '/sales/settings',
  '/work/tasks',
  '/work/boards',
  '/work/calendar',
  '/work/time',
  '/work/processes',
  '/work/automation',
  '/apps/catalog',
  '/apps/connected',
  '/admin/organization',
  '/admin/access',
  '/admin/billing',
  '/admin/integrations',
  '/admin/audit',
  '/admin/settings',
  '/bi/dashboards',
  '/bi/datasets',
  '/marketing/campaigns',
  '/marketing/segments',
]

const FULL_SIDEBAR: SidebarEntry[] = [
  {
    id: 'my-day',
    type: 'item',
    title: 'Мой день',
    route: '/my-day/today',
    top_menu: [
      { id: 'today', title: 'Сегодня', route: '/my-day/today' },
      { id: 'inbox', title: 'Входящие', route: '/my-day/inbox' },
      { id: 'approvals', title: 'Согласования', route: '/my-day/approvals' },
    ],
  },
  {
    id: 'teamwork',
    type: 'group',
    title: 'Совместная работа',
    default_expanded: true,
    children: [
      {
        id: 'messenger',
        type: 'item',
        title: 'Мессенджер',
        route: '/messenger/chats',
        surface_mode: 'embedded_rail',
        workspace_rail: {
          mode: 'embedded_vertical_tabs',
          tabs: [
            { id: 'chats', title: 'Все', icon: 'message-circle', route: '/messenger/chats' },
            { id: 'tasks', title: 'Задачи', icon: 'check-square', route: '/messenger/tasks' },
          ],
        },
      },
      {
        id: 'assistant',
        type: 'item',
        title: 'Помощник AI',
        route: '/assistant/dialogs',
        top_menu: [
          { id: 'dialogs', title: 'Диалоги', route: '/assistant/dialogs' },
          { id: 'knowledge', title: 'База знаний', route: '/assistant/knowledge' },
          { id: 'actions', title: 'Действия', route: '/assistant/actions' },
        ],
      },
      {
        id: 'feed',
        type: 'item',
        title: 'Лента',
        route: '/feed/all',
        quick_create: { title: 'Новое сообщение', action: 'feed.create_post' },
        top_menu: [
          { id: 'all', title: 'Все публикации', route: '/feed/all' },
          { id: 'groups', title: 'Мои группы', route: '/feed/groups' },
          { id: 'ack', title: 'К ознакомлению', route: '/feed/ack' },
        ],
      },
      { id: 'drive', type: 'item', title: 'Диск', route: '/drive/files' },
      { id: 'projects', type: 'item', title: 'Проекты', route: '/work/projects' },
    ],
  },
  {
    id: 'sales',
    type: 'item',
    title: 'Продажи',
    route: '/sales/deals',
    quick_create: { title: 'Новая сделка', action: 'crm.create_deal' },
    top_menu: [
      {
        id: 'deals',
        title: 'Сделки',
        route: '/sales/deals',
        children: [
          { id: 'deals-pipeline', title: 'Воронка продаж', route: '/sales/deals' },
          { id: 'deals-list', title: 'Реестр сделок', route: '/sales/deals/list' },
        ],
      },
      { id: 'leads', title: 'Обращения', route: '/sales/inquiries' },
      {
        id: 'clients',
        title: 'Клиенты',
        route: '/sales/clients',
        children: [
          { id: 'contacts', title: 'Контакты', route: '/sales/clients' },
          { id: 'companies', title: 'Компании', route: '/sales/clients/companies' },
        ],
      },
      { id: 'quotes', title: 'Предложения', route: '/sales/quotes' },
      { id: 'orders', title: 'Заказы', route: '/sales/orders' },
      { id: 'analytics', title: 'Аналитика', route: '/sales/analytics' },
      { id: 'catalog', title: 'Каталог', route: '/sales/catalog' },
      { id: 'settings', title: 'Настройки CRM', route: '/sales/settings' },
    ],
  },
  {
    id: 'work',
    type: 'item',
    title: 'Задачи',
    route: '/work/tasks',
    top_menu: [
      { id: 'tasks', title: 'Задачи', route: '/work/tasks' },
      { id: 'projects', title: 'Проекты', route: '/work/projects' },
      { id: 'boards', title: 'Доски', route: '/work/boards' },
      { id: 'calendar', title: 'Календарь', route: '/work/calendar' },
      { id: 'time', title: 'Учёт времени', route: '/work/time' },
      { id: 'processes', title: 'Процессы', route: '/work/processes' },
      { id: 'automation', title: 'Автоматизация', route: '/work/automation' },
    ],
  },
  {
    id: 'apps',
    type: 'group',
    title: 'Приложения',
    children: [
      { id: 'apps-catalog', type: 'item', title: 'Каталог', route: '/apps/catalog' },
      { id: 'apps-connected', type: 'item', title: 'Подключённые', route: '/apps/connected' },
    ],
  },
  {
    id: 'admin',
    type: 'item',
    title: 'Управление',
    route: '/admin/organization',
    top_menu: [
      { id: 'org', title: 'Организация', route: '/admin/organization' },
      { id: 'access', title: 'Доступ и роли', route: '/admin/access' },
      { id: 'billing', title: 'Подписка', route: '/admin/billing' },
      { id: 'integrations', title: 'Интеграции', route: '/admin/integrations' },
      { id: 'audit', title: 'Аудит', route: '/admin/audit' },
      { id: 'settings', title: 'Настройки', route: '/admin/settings' },
    ],
  },
  {
    id: 'bi',
    type: 'item',
    title: 'BI Конструктор',
    route: '/bi/dashboards',
    top_menu: [
      { id: 'dashboards', title: 'Дашборды', route: '/bi/dashboards' },
      { id: 'datasets', title: 'Наборы данных', route: '/bi/datasets' },
    ],
  },
  {
    id: 'marketing',
    type: 'item',
    title: 'Маркетинг',
    route: '/marketing/campaigns',
    top_menu: [
      { id: 'campaigns', title: 'Рассылки', route: '/marketing/campaigns' },
      { id: 'segments', title: 'Сегменты', route: '/marketing/segments' },
    ],
  },
]

const MANAGER_SIDEBAR: SidebarEntry[] = FULL_SIDEBAR.filter(
  (entry) => entry.id !== 'admin' && entry.id !== 'bi',
)

function makeBootstrap(sidebar: SidebarEntry[], roleName: string, companyName = 'Бюро Север'): ShellBootstrap {
  return {
    schema_version: 'ui-bootstrap/v1',
    tenant: {
      account_id: 'acc-1',
      slug: 'buro-sever',
      display_name: companyName,
      logo_text: 'БС',
      subdomain_host: 'buro.local',
      theme_patch: null,
    },
    context: {
      company_id: 'comp-1',
      company_name: companyName,
      companies: [{ company_id: 'comp-1', name: companyName }],
      active_role_id: roleName === 'Менеджер' ? 'role_manager' : 'role_admin',
      active_role_name: roleName,
      switchable_roles: [],
      ui_capabilities_hash: 'hash',
      role_epoch: 1,
    },
    navigation: {
      default_route: '/messenger/chats',
      sidebar,
    },
    topbar_actions: {
      global_search_enabled: true,
      notifications_unread: 0,
    },
  }
}

function createTestRouter(initialPath: string) {
  const history = createMemoryHistory()
  const router = createRouter({
    history,
    routes: [
      { path: '/work/feed', component: { render: () => h('div', { 'data-page': 'feed' }) } },
      { path: '/sales', component: SalesScreen },
      { path: '/:pathMatch(.*)*', component: SectionScreen },
    ],
  })
  return { router, history, init: async () => { await router.push(initialPath); await router.isReady() } }
}

const EmbeddedRailStub = defineComponent({
  name: 'EmbeddedRailStub',
  render: () => h('div', { 'data-embedded-rail': 'true' }),
})

function provideExtensions() {
  return {
    [workspaceExtensions]: {
      locateDrive: async () => '/drive/files',
      DrivePicker: defineComponent({ render: () => h('div') }),
      taskExtensions: [],
      EmbeddedRail: EmbeddedRailStub,
      Conversation: defineComponent({ render: () => h('div') }),
      discussions: { messageActions: [] },
      panels: {},
    },
  }
}

beforeEach(() => {
  const entries = new Map<string, string>()
  vi.stubGlobal('localStorage', {
    get length() { return entries.size },
    getItem: vi.fn((key: string) => entries.get(key) ?? null),
    setItem: vi.fn((key: string, value: string) => { entries.set(key, value) }),
    removeItem: vi.fn((key: string) => { entries.delete(key) }),
  })
})

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('UI-06 alias resolution & query preservation', () => {
  it.each([
    ['/sales/deals', 'pipeline'],
    ['/sales/deals/list', 'list'],
  ])('keeps the query through %s, SalesScreen mount and tab changes', async (alias, view) => {
    const pinia = createPinia()
    setActivePinia(pinia)
    useShellStore().bootstrap = makeBootstrap(FULL_SIDEBAR, 'Администратор')
    const { router, init } = createTestRouter('/work/tasks')
    await init()
    const context = { workspace: 'acc-1', company: 'comp-1', deal: 'd7', page: '2', filter: ['a', 'b'] }
    await router.push({ path: alias, query: { ...context, viewId: 'v1' }, hash: '#detail' })
    const wrapper = mount(RouterView, {
      global: { plugins: [pinia, router, vaporInteropPlugin], provide: provideExtensions() },
    })
    await flushPromises()
    expect(wrapper.find('[data-sales-screen]').exists()).toBe(true)
    expect(router.currentRoute.value).toMatchObject({
      path: '/sales', hash: '#detail', query: { ...context, view, viewId: 'v1' },
    })
    await wrapper.get('[data-sales-tab="leads"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query).toEqual({ ...context, view, tab: 'leads' })
    expect(router.currentRoute.value.hash).toBe('#detail')
    router.back()
    await flushPromises()
    expect(router.currentRoute.value.path).toBe('/work/tasks')
    wrapper.unmount()
  })

  it.each([
    ['/feed/all', '/work/feed', 'feed', 'all'],
    ['/sales/deals', '/sales', 'sales', 'deals'],
    ['/sales/deals/list', '/sales', 'sales', 'deals'],
  ])('keeps the active section and tab after replacing %s', (alias, path, section, tab) => {
    setActivePinia(createPinia())
    const shell = useShellStore()
    shell.bootstrap = makeBootstrap(FULL_SIDEBAR, 'Администратор')
    shell.setCurrentPath(alias)
    const match = shell.activeMatch
    shell.expandedGroupIds = []
    shell.setCurrentPath(path)
    expect(shell.activeMatch).toEqual(match)
    expect(shell.activeMatch?.section.id).toBe(section)
    expect(shell.activeMatch?.topItem?.id).toBe(tab)
    if (section === 'feed') expect(shell.expandedGroupIds).toContain('teamwork')
    const wrapper = mount(NavHorizontalBar, {
      props: { items: shell.activeTopMenu, activeItemId: shell.activeMatch?.topItem?.id ?? null },
      global: { plugins: [vaporInteropPlugin] },
    })
    expect(wrapper.get('[aria-current="page"]').text()).toContain(shell.activeMatch!.topItem!.title)
    wrapper.unmount()
  })

  it('builds panel history only on the canonical page after a feed alias', async () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    useShellStore().bootstrap = makeBootstrap(FULL_SIDEBAR, 'Администратор')
    const { router, init } = createTestRouter('/work/calendar')
    await init()
    await router.push('/feed/all/?post=p1&panels=project:p1,task:t1#post')
    const wrapper = mount(RouterView, {
      global: { plugins: [pinia, router, vaporInteropPlugin], provide: provideExtensions() },
    })
    const panels = usePanelStackStore(pinia)
    await flushPromises()
    for (const depth of [2, 1, 0]) {
      expect(router.currentRoute.value.path).toBe('/work/feed')
      expect(router.currentRoute.value.query.post).toBe('p1')
      expect(router.currentRoute.value.hash).toBe('#post')
      expect(panels.stack).toHaveLength(depth)
      router.back()
      await flushPromises()
    }
    expect(router.currentRoute.value.path).toBe('/work/calendar')
    wrapper.unmount()
  })

  it('preserves complete panel stacks on aliases and rejects invalid or repeated descriptors', () => {
    const panels = 'project:p1,task:t1,document:d1'
    const query = { panels, post: 'p1', workspace: 'a1' }
    expect(resolveSectionAlias('/feed/all', query, '#post')).toEqual({ path: '/work/feed', query, hash: '#post' })
    for (const invalid of ['task:t1,unknown:x', 'task:t1,task:t1', 'document:d1', 'task:', 'task:t1:x',
      'task:a,task:b,task:c,task:d,task:e', ['task:t1', 'task:t2']]) {
      expect(sanitizeSectionQuery({ post: 'p1', panels: invalid })).toEqual({ post: 'p1' })
    }
  })

  it('normalizes paths with repeated and trailing slashes', () => {
    expect(normalizeSectionPath('/feed/all/')).toBe('/feed/all')
    expect(normalizeSectionPath('/sales//deals///list/')).toBe('/sales/deals/list')
    expect(normalizeSectionPath('/feed/all?workspace=a1#top')).toBe('/feed/all')
    expect(normalizeSectionPath('/')).toBe('/')
    expect(normalizeSectionPath('')).toBe('/')
  })

  it('maps /feed/all -> /work/feed and preserves allowed params while dropping junk/unsafe params', () => {
    const target = resolveSectionAlias(
      '/feed/all/',
      {
        workspace: 'acc-1',
        company: 'comp-1',
        post: 'post-42',
        q: 'договор',
        redirect: 'https://evil.example',
        unknownParam: 'drop-me',
        empty: '',
      },
      '#post-42',
    )

    expect(target).toEqual({
      path: '/work/feed',
      query: {
        workspace: 'acc-1',
        company: 'comp-1',
        post: 'post-42',
        q: 'договор',
      },
      hash: '#post-42',
    })
  })

  it('maps /sales/deals and /sales/deals/list -> /sales with view param and preserves object selection', () => {
    const pipeline = resolveSectionAlias('/sales/deals', {
      workspace: 'acc-1',
      company: 'comp-1',
      deal: 'deal-7',
      viewId: 'view-9',
    })
    expect(pipeline).toEqual({
      path: '/sales',
      query: {
        workspace: 'acc-1',
        company: 'comp-1',
        deal: 'deal-7',
        viewId: 'view-9',
        view: 'pipeline',
      },
    })

    const list = resolveSectionAlias('/sales/deals/list', {
      workspace: 'acc-1',
      company: 'comp-1',
      sort: 'amount_desc',
      page: '2',
    })
    expect(list).toEqual({
      path: '/sales',
      query: {
        workspace: 'acc-1',
        company: 'comp-1',
        sort: 'amount_desc',
        page: '2',
        view: 'list',
      },
    })

    const explicitView = resolveSectionAlias('/sales/deals', { view: 'list', workspace: 'acc-1' })
    expect(explicitView?.query.view).toBe('list')
  })

  it('prevents redirect loops and alias chains structurally', () => {
    for (const [alias, rule] of Object.entries(SECTION_ROUTE_ALIASES)) {
      expect(rule.targetPath).not.toBe(alias)
      expect(Object.hasOwn(SECTION_ROUTE_ALIASES, rule.targetPath)).toBe(false)
    }

    const visited = new Set(['/work/feed'])
    expect(resolveSectionAlias('/feed/all', {}, undefined, visited)).toBeNull()
    expect(resolveSectionAlias('/work/feed')).toBeNull()
    expect(resolveSectionAlias('/sales')).toBeNull()
  })

  it('sanitizes single-value and array query values safely', () => {
    const sanitized = sanitizeSectionQuery({
      workspace: ['acc-1', 'acc-2'],
      company: ['comp-1'],
      filter: ['open', 'urgent', '  '],
      __proto__: 'bad',
      redirect: '/evil',
    })
    expect(sanitized).toEqual({
      workspace: 'acc-1',
      company: 'comp-1',
      filter: ['open', 'urgent'],
    })
  })
})

describe('UI-06 SectionScreen redirect & mobile drawer behavior', () => {
  it.each(['groups', 'ack'])('redirects /feed/%s through SectionScreen to the feed tab', async (tab) => {
    const pinia = createPinia()
    setActivePinia(pinia)
    const { router, init } = createTestRouter(`/feed/${tab}?company=comp-1`)
    await init()
    const wrapper = mount(SectionScreen, {
      global: { plugins: [pinia, router, vaporInteropPlugin], provide: provideExtensions() },
    })
    await flushPromises()
    expect(router.currentRoute.value.path).toBe('/work/feed')
    expect(router.currentRoute.value.query).toEqual({ company: 'comp-1', tab })
    wrapper.unmount()
  })

  it('replaces alias routes without pushing an extra history entry and closes mobile drawer', async () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    const { router, init } = createTestRouter('/work/tasks')
    await init()
    const replaceSpy = vi.spyOn(router, 'replace')
    const pushSpy = vi.spyOn(router, 'push')

    await router.push('/feed/all?workspace=acc-1&company=comp-1&post=p-1')
    pushSpy.mockClear()

    const shell = useShellStore()
    shell.bootstrap = makeBootstrap(FULL_SIDEBAR, 'Администратор')
    shell.mobileDrawerOpen = true

    const wrapper = mount(SectionScreen, {
      global: {
        plugins: [pinia, router, vaporInteropPlugin],
        provide: provideExtensions(),
      },
    })
    await flushPromises()

    expect(replaceSpy).toHaveBeenCalledTimes(1)
    expect(replaceSpy).toHaveBeenCalledWith({
      path: '/work/feed',
      query: { workspace: 'acc-1', company: 'comp-1', post: 'p-1' },
    })
    expect(pushSpy).not.toHaveBeenCalled()
    expect(shell.mobileDrawerOpen).toBe(false)
    expect(router.currentRoute.value.path).toBe('/work/feed')
    expect(router.currentRoute.value.query).toEqual({
      workspace: 'acc-1',
      company: 'comp-1',
      post: 'p-1',
    })
    router.back()
    await flushPromises()
    expect(router.currentRoute.value.path).toBe('/work/tasks')
    expect(wrapper.text()).not.toContain('Конфиг от API')
    wrapper.unmount()
  })

  it('closes mobile drawer when navigating between section routes', async () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    const { router, init } = createTestRouter('/sales/quotes')
    await init()

    const shell = useShellStore()
    shell.bootstrap = makeBootstrap(FULL_SIDEBAR, 'Администратор')

    const wrapper = mount({
      render: () => h(NMessageProvider, null, { default: () => h(SectionScreen) }),
    }, {
      global: {
        plugins: [pinia, router, vaporInteropPlugin],
        provide: provideExtensions(),
      },
    })

    shell.mobileDrawerOpen = true
    await router.push('/sales/orders?workspace=acc-1&company=comp-1')
    await nextTick()
    expect(shell.mobileDrawerOpen).toBe(false)
    wrapper.unmount()
  })

  it('renders EmbeddedRail only for exact embedded_rail routes and not for unknown sub-paths', async () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    const { router, init } = createTestRouter('/messenger/chats')
    await init()

    const shell = useShellStore()
    shell.bootstrap = makeBootstrap(FULL_SIDEBAR, 'Администратор')

    const exactWrapper = mount(SectionScreen, {
      global: {
        plugins: [pinia, router, vaporInteropPlugin],
        provide: provideExtensions(),
      },
    })
    expect(exactWrapper.find('[data-embedded-rail]').exists()).toBe(true)
    exactWrapper.unmount()

    await router.push('/messenger/unknown-subpath')
    await nextTick()
    const unknownWrapper = mount(SectionScreen, {
      global: {
        plugins: [pinia, router, vaporInteropPlugin],
        provide: provideExtensions(),
      },
    })
    expect(unknownWrapper.find('[data-embedded-rail]').exists()).toBe(false)
    expect(unknownWrapper.find('[data-section-state="not_found"]').exists()).toBe(true)
    unknownWrapper.unmount()
  })
})

describe('UI-06 SectionOverviewView states: prototype, forbidden, not_found', () => {
  it('replaces raw API JSON and fake quick-create with honest mockup info and working exit links', async () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    const { router, init } = createTestRouter('/sales/clients/companies?workspace=acc-1&company=comp-1')
    await init()

    const shell = useShellStore()
    shell.bootstrap = makeBootstrap(FULL_SIDEBAR, 'Администратор')
    shell.setCurrentPath('/sales/clients/companies')

    const wrapper = mount(SectionOverviewView, {
      global: {
        plugins: [pinia, router, vaporInteropPlugin],
      },
    })

    expect(wrapper.find('[data-section-state="prototype"]').exists()).toBe(true)
    expect(wrapper.find('h1').text()).toBe('Компании')
    expect(wrapper.find('[data-section-badge]').text()).toContain('Макет')
    expect(wrapper.text()).not.toContain('Конфиг от API')
    expect(wrapper.text()).not.toContain('/api/v1/ui/bootstrap')
    expect(wrapper.text()).not.toContain('crm.create_deal')
    expect(wrapper.find('pre').exists()).toBe(false)

    const salesExit = wrapper.find('[data-section-exit="/sales"]')
    expect(salesExit.exists()).toBe(true)

    shell.mobileDrawerOpen = true
    await salesExit.trigger('click')
    await flushPromises()
    expect(shell.mobileDrawerOpen).toBe(false)
    expect(router.currentRoute.value.path).toBe('/sales')
    expect(router.currentRoute.value.query).toEqual({
      workspace: 'acc-1',
      company: 'comp-1',
    })
    wrapper.unmount()
  })

  it('distinguishes forbidden restricted sections for roles without admin/bi access', async () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    const { router, init } = createTestRouter('/admin/billing?workspace=acc-1&company=comp-1')
    await init()

    const shell = useShellStore()
    shell.bootstrap = makeBootstrap(MANAGER_SIDEBAR, 'Менеджер', 'Бюро Север')

    const wrapper = mount(SectionOverviewView, {
      global: {
        plugins: [pinia, router, vaporInteropPlugin],
      },
    })

    expect(wrapper.find('[data-section-state="forbidden"]').exists()).toBe(true)
    expect(wrapper.find('[data-section-badge]').text()).toBe('Нет доступа')
    expect(wrapper.find('.fx-empty-state').attributes('data-variant')).toBe('forbidden')
    expect(wrapper.text()).toContain('Менеджер')
    expect(wrapper.text()).toContain('Бюро Север')
    expect(wrapper.text()).not.toContain('Конфиг от API')
    expect(wrapper.find('pre').exists()).toBe(false)

    const exitButtons = wrapper.findAll('[data-section-exit]')
    expect(exitButtons.length).toBeGreaterThan(0)
    for (const btn of exitButtons) {
      const exitPath = btn.attributes('data-section-exit') ?? ''
      expect(exitPath.startsWith('/admin')).toBe(false)
      expect(exitPath.startsWith('/bi')).toBe(false)
    }
    wrapper.unmount()
  })

  it('distinguishes unknown paths and unknown sub-paths as not_found', async () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    const { router, init } = createTestRouter('/sales/nonexistent-subpage?workspace=acc-1&company=comp-1')
    await init()

    const shell = useShellStore()
    shell.bootstrap = makeBootstrap(FULL_SIDEBAR, 'Администратор')

    const wrapper = mount(SectionOverviewView, {
      global: {
        plugins: [pinia, router, vaporInteropPlugin],
      },
    })

    expect(wrapper.find('[data-section-state="not_found"]').exists()).toBe(true)
    expect(wrapper.find('[data-section-badge]').text()).toBe('Не найден')
    expect(wrapper.find('.fx-empty-state').attributes('data-variant')).toBe('search')
    expect(wrapper.find('[data-section-path]').text()).toContain('/sales/nonexistent-subpage')
    expect(wrapper.find('[data-section-back]').exists()).toBe(true)
    expect(wrapper.find('pre').exists()).toBe(false)
    wrapper.unmount()

    const adminUnknown = resolveSectionView({
      path: '/admin/no-such-page',
      query: {},
      sidebar: FULL_SIDEBAR,
      defaultRoute: '/messenger/chats',
      bootstrapReady: true,
    })
    expect(adminUnknown.kind).toBe('not_found')
  })

  it('shows loading state instead of misclassifying while shell bootstrap is pending', async () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    const { router, init } = createTestRouter('/admin/settings')
    await init()

    const shell = useShellStore()
    shell.bootstrap = null
    shell.loading = true

    const wrapper = mount(SectionOverviewView, {
      global: {
        plugins: [pinia, router, vaporInteropPlugin],
      },
    })

    expect(wrapper.find('[data-section-loading]').exists()).toBe(true)
    expect(wrapper.find('[data-section-state]').exists()).toBe(false)
    wrapper.unmount()
  })
})

describe('UI-06 complete server and mock menu route audit', () => {
  it('handles every server and mock menu route cleanly with zero JSON, loops, or dead exits', () => {
    const allRoutes = [...new Set([...SERVER_MENU_ROUTES, ...MOCK_MENU_ROUTES])]
    const sidebarItems = flattenSidebarItems(FULL_SIDEBAR)
    expect(sidebarItems.length).toBeGreaterThan(0)

    for (const routePath of allRoutes) {
      if (IMPLEMENTED_PAGE_PREFIXES_AND_PATHS.includes(routePath)) {
        continue
      }

      const alias = resolveSectionAlias(routePath, {
        workspace: 'acc-1',
        company: 'comp-1',
        id: 'obj-1',
      })
      if (alias) {
        expect(IMPLEMENTED_PAGE_PREFIXES_AND_PATHS).toContain(alias.path)
        expect(alias.query.workspace).toBe('acc-1')
        expect(alias.query.company).toBe('comp-1')
        expect(alias.query.id).toBe('obj-1')
        expect(resolveSectionAlias(alias.path)).toBeNull()
        continue
      }

      expect(Object.hasOwn(SECTION_CATALOG, routePath)).toBe(true)
      const exact = findExactNavInfo(FULL_SIDEBAR, routePath)
      expect(exact).not.toBeNull()

      const view = resolveSectionView({
        path: routePath,
        query: { workspace: 'acc-1', company: 'comp-1' },
        sidebar: FULL_SIDEBAR,
        defaultRoute: '/messenger/chats',
        roleName: 'Администратор',
        companyName: 'Бюро Север',
        bootstrapReady: true,
      })

      expect(view.kind).toBe('prototype')
      expect(view.title.length).toBeGreaterThan(0)
      expect(view.description.length).toBeGreaterThan(0)
      expect(view.description).not.toContain('/api/v1/ui/bootstrap')
      expect(view.exits.length).toBeGreaterThan(0)
      for (const exit of view.exits) {
        expect(IMPLEMENTED_PAGE_PREFIXES_AND_PATHS).toContain(exit.path)
        expect(exit.query?.workspace).toBe('acc-1')
        expect(exit.query?.company).toBe('comp-1')
        expect(Object.hasOwn(SECTION_ROUTE_ALIASES, exit.path)).toBe(false)
      }
    }
  })

  it('denies every restricted admin and bi route for a manager role', () => {
    const restrictedRoutes = [
      '/admin/settings',
      '/admin/billing',
      '/admin/integrations',
      '/admin/audit',
      '/bi/dashboards',
      '/bi/datasets',
    ]

    for (const path of restrictedRoutes) {
      const view = resolveSectionView({
        path,
        query: { workspace: 'acc-1', company: 'comp-1' },
        sidebar: MANAGER_SIDEBAR,
        defaultRoute: '/messenger/chats',
        roleName: 'Менеджер',
        companyName: 'Бюро Север',
        bootstrapReady: true,
      })
      expect(view.kind).toBe('forbidden')
      expect(view.exits.length).toBeGreaterThan(0)
      for (const exit of view.exits) {
        expect(exit.path.startsWith('/admin')).toBe(false)
        expect(exit.path.startsWith('/bi')).toBe(false)
        expect(exit.query?.workspace).toBe('acc-1')
        expect(exit.query?.company).toBe('comp-1')
      }
    }
  })
})
