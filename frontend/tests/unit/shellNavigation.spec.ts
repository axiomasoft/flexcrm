import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter, createWebHistory } from 'vue-router'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { h, nextTick, ref, vaporInteropPlugin } from 'vue'
import { THEME_INJECTION_KEY } from '@themeply/vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import NavHorizontalBar from '~/components/navigation/NavHorizontalBar.vue'
import NavTree from '~/components/navigation/NavTree.vue'
import NavGroup from '~/components/navigation/NavGroup.vue'
import AppShell from '~/components/layout/AppShell.vue'
import ShellSidebar from '~/components/layout/ShellSidebar.vue'
import ShellHeader from '~/components/layout/ShellHeader.vue'
import FxPageHeader from '~/components/ui/FxPageHeader.vue'
import type { SidebarEntry, TopNavItem } from '~/core/contracts/shell.contracts'
import { useShellStore } from '~/stores/shell.store'
import { useSessionStore } from '~/stores/session.store'

function createTestRouter(initialPath = '/sales/deals') {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/:pathMatch(.*)*', component: { render: () => h('div') } },
    ],
  })
  void router.push(initialPath)
  return router
}

function provideTheme() {
  const preference = ref('light')
  return {
    [THEME_INJECTION_KEY]: { preference, set: (v: string) => { preference.value = v } },
  }
}

const SALES_TABS: TopNavItem[] = [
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
  { id: 'clients', title: 'Клиенты', route: '/sales/clients', priority: 90 },
  { id: 'quotes', title: 'Предложения', route: '/sales/quotes', priority: 80 },
  { id: 'orders', title: 'Заказы', route: '/sales/orders', priority: 70 },
  { id: 'catalog', title: 'Каталог', route: '/sales/catalog', priority: 30, badge_count: 2 },
  { id: 'settings', title: 'Настройки CRM', route: '/sales/settings', priority: 10 },
]

const SAMPLE_SIDEBAR: SidebarEntry[] = [
  {
    id: 'my-day',
    type: 'item',
    section_group: 'primary',
    title: 'Мой день',
    icon: 'calendar-check',
    route: '/my-day/today',
    badge_count: 3,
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
        id: 'feed',
        type: 'item',
        title: 'Лента',
        icon: 'newspaper',
        route: '/feed/all',
        badge_count: 2,
      },
      {
        id: 'nested-group',
        type: 'group',
        title: 'Пространство',
        icon: 'folder',
        children: [
          {
            id: 'drive',
            type: 'item',
            title: 'Диск',
            icon: 'hard-drive',
            route: '/drive/files',
          },
        ],
      },
    ],
  },
  {
    id: 'bi',
    type: 'item',
    section_group: 'more',
    title: 'BI Конструктор',
    icon: 'bar-chart-3',
    route: '/bi/dashboards',
  },
]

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

describe('UI-03 NavHorizontalBar', () => {
  it('moves rare tabs (priority < 50) into «Ещё» even on wide screens and shows overflow badge count', () => {
    const wrapper = mount(NavHorizontalBar, {
      props: {
        items: SALES_TABS,
        activeItemId: 'deals',
      },
      global: { plugins: [vaporInteropPlugin] },
    })

    const texts = wrapper.findAll('.fx-subnav__text').map((n) => n.text())
    expect(texts).toContain('Сделки')
    expect(texts).toContain('Обращения')
    expect(texts).toContain('Клиенты')
    expect(texts).toContain('Предложения')
    expect(texts).toContain('Заказы')
    expect(texts).not.toContain('Каталог')
    expect(texts).not.toContain('Настройки CRM')
    expect(texts).toContain('Ещё')

    const moreBtn = wrapper.find('.fx-subnav__item.--more')
    expect(moreBtn.attributes('aria-label')).toBe('Ещё разделы (2)')
    expect(moreBtn.attributes('aria-haspopup')).toBe('menu')
    expect(moreBtn.attributes('aria-expanded')).toBe('false')
  })

  it('keeps an active rare tab visible with aria-current="page" on direct navigation', () => {
    const wrapper = mount(NavHorizontalBar, {
      props: {
        items: SALES_TABS,
        activeItemId: 'settings',
      },
      global: { plugins: [vaporInteropPlugin] },
    })

    const active = wrapper.find('[aria-current="page"]')
    expect(active.exists()).toBe(true)
    expect(active.text()).toContain('Настройки CRM')

    const visibleTexts = wrapper.findAll('.fx-subnav__text').map((n) => n.text())
    expect(visibleTexts).toContain('Настройки CRM')
    expect(visibleTexts).not.toContain('Каталог')
  })

  it('exposes keyboard-accessible split trigger for tabs with submenus', async () => {
    const wrapper = mount(NavHorizontalBar, {
      attachTo: document.body,
      props: {
        items: SALES_TABS,
        activeItemId: 'deals',
      },
      global: { plugins: [vaporInteropPlugin] },
    })
    try {
      const mainBtn = wrapper.find('.fx-subnav__item.--split-main')
      expect(mainBtn.attributes('aria-current')).toBe('page')
      await mainBtn.trigger('click')
      expect(wrapper.emitted('navigate')?.[0]).toEqual(['/sales/deals'])

      const toggleBtn = wrapper.find('.fx-subnav__item.--split-toggle')
      expect(toggleBtn.attributes('aria-label')).toBe('Подменю: Сделки')
      expect(toggleBtn.attributes('aria-haspopup')).toBe('menu')
      expect(toggleBtn.attributes('aria-expanded')).toBe('false')

      await toggleBtn.trigger('click')
      await nextTick()
      expect(toggleBtn.attributes('aria-expanded')).toBe('true')
    } finally {
      wrapper.unmount()
    }
  })
})

describe('UI-03 NavTree, NavGroup, NavItem', () => {
  it('highlights parent group and active leaf item and includes badge count when collapsed', () => {
    const wrapper = mount(NavTree, {
      props: {
        entries: SAMPLE_SIDEBAR,
        activeSectionId: 'feed',
        expandedGroupIds: ['teamwork'],
      },
      global: { plugins: [vaporInteropPlugin] },
    })

    const groupTrigger = wrapper.find('.fx-nav-group__trigger')
    expect(groupTrigger.classes()).toContain('--has-active-child')
    expect(groupTrigger.attributes('aria-expanded')).toBe('true')

    const activeLeaf = wrapper.find('[aria-current="page"]')
    expect(activeLeaf.exists()).toBe(true)
    expect(activeLeaf.text()).toContain('Лента')

    wrapper.unmount()

    const collapsed = mount(NavTree, {
      props: {
        entries: SAMPLE_SIDEBAR,
        activeSectionId: 'feed',
        expandedGroupIds: [],
        collapsed: true,
      },
      global: { plugins: [vaporInteropPlugin] },
    })

    expect(collapsed.find('.fx-nav-item__link').attributes('aria-label')).toBe('Мой день, 3')
    expect(collapsed.find('.fx-nav-group__trigger.--collapsed').attributes('aria-label')).toBe(
      'Совместная работа, 2',
    )
    collapsed.unmount()
  })

  it('auto-expands «Ещё» section when an item inside it is active', () => {
    const wrapper = mount(NavTree, {
      props: {
        entries: SAMPLE_SIDEBAR,
        activeSectionId: 'bi',
        expandedGroupIds: [],
      },
      global: { plugins: [vaporInteropPlugin] },
    })

    const moreBtn = wrapper.find('.fx-nav-tree__more-btn')
    expect(moreBtn.attributes('aria-expanded')).toBe('true')
    expect(moreBtn.classes()).toContain('--has-active-child')
    expect(wrapper.find('[aria-current="page"]').text()).toContain('BI Конструктор')
  })

  it('opens collapsed NavGroup flyout on click/keyboard and renders nested group items', async () => {
    const group = SAMPLE_SIDEBAR[1]!
    const wrapper = mount(NavGroup, {
      attachTo: document.body,
      props: {
        entry: group,
        activeSectionId: 'drive',
        collapsed: true,
      },
      global: { plugins: [vaporInteropPlugin] },
    })
    try {
      const trigger = wrapper.find('.fx-nav-group__trigger.--collapsed')
      expect(trigger.attributes('aria-haspopup')).toBe('true')
      expect(trigger.attributes('aria-expanded')).toBe('false')
      expect(trigger.classes()).toContain('--has-active-child')

      await trigger.trigger('click')
      await nextTick()
      expect(trigger.attributes('aria-expanded')).toBe('true')
      expect(document.body.textContent).toContain('Лента')
      expect(document.body.textContent).toContain('Пространство')
      expect(document.body.textContent).toContain('Диск')
    } finally {
      wrapper.unmount()
    }
  })
})

describe('UI-03 ShellSidebar, ShellHeader, FxPageHeader', () => {
  it('replaces the mobile drawer entry and returns to each preceding page once', async () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    const history = createWebHistory()
    const router = createRouter({
      history,
      routes: [{ path: '/:pathMatch(.*)*', component: { render: () => h('div') } }],
    })
    await router.push('/work/calendar')
    await router.push('/work/tasks')
    const session = useSessionStore()
    session.$patch({
      activeAccountId: 'a1', activeCompanyId: 'c1', activeRoleId: 'r1', sessionEpoch: 1,
      identity: { id: 'u1' },
    })
    const shell = useShellStore()
    shell.bootstrap = {
      tenant: { account_id: 'a1' },
      context: { company_id: 'c1', active_role_id: 'r1', role_epoch: 1, companies: [], roles: [] },
      navigation: {
        default_route: '/work/projects',
        sidebar: [{ id: 'projects', type: 'item', title: 'Проекты', route: '/work/projects', icon: 'folder' }],
      },
      topbar_actions: {},
    } as never
    const wrapper = mount({
      render: () => h(NMessageProvider, null, { default: () => h(AppShell) }),
    }, {
      attachTo: document.body,
      global: {
        plugins: [pinia, router, [VueQueryPlugin, { queryClient: new QueryClient() }], vaporInteropPlugin],
        provide: provideTheme(),
        stubs: { NuxtLink: true, ShellGlobalSearch: true, WorkspacePanelHost: true },
      },
    })
    try {
      const trigger = wrapper.get('[data-mobile-menu-trigger]').element as HTMLElement
      async function openDrawer() {
        trigger.focus()
        trigger.click()
        await flushPromises()
        expect(history.state.__fxMobileDrawer).toBe(true)
      }
      await openDrawer()
      router.back()
      await vi.waitFor(() => expect(shell.mobileDrawerOpen).toBe(false))
      expect(router.currentRoute.value.path).toBe('/work/tasks')
      await vi.waitFor(() => expect(document.activeElement).toBe(trigger))

      await openDrawer()
      document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', code: 'Escape', bubbles: true }))
      await vi.waitFor(() => expect(shell.mobileDrawerOpen).toBe(false))
      await vi.waitFor(() => expect(history.state.__fxMobileDrawer).toBeFalsy())
      await vi.waitFor(() => expect(document.activeElement).toBe(trigger))

      await openDrawer()
      document.querySelector<HTMLElement>('.fx-shell__drawer .fx-nav-item__link')!.click()
      await vi.waitFor(() => expect(router.currentRoute.value.path).toBe('/work/projects'))
      expect(history.state.__fxMobileDrawer).toBeFalsy()
      expect(shell.mobileDrawerOpen).toBe(false)
      for (const path of ['/work/tasks', '/work/calendar']) {
        router.back()
        await vi.waitFor(() => expect(router.currentRoute.value.path).toBe(path))
      }
    } finally {
      wrapper.unmount()
      history.destroy()
    }
  })

  it('toggles pin/collapse state with aria-expanded and emits navigate in drawer mode', async () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    const router = createTestRouter('/feed/all')
    await router.isReady()

    const shell = useShellStore()
    shell.sidebarCollapsed = false
    shell.bootstrap = {
      tenant: { account_id: 'a1', slug: 'acme', display_name: 'ACME', logo_text: 'FlexCRM', subdomain_host: 'acme.local' },
      context: { company_id: 'c1', company_name: 'Main', active_role_id: 'r1', role_epoch: 1, companies: [{ company_id: 'c1', name: 'Main' }], roles: [] },
      navigation: { default_route: '/feed/all', sidebar: SAMPLE_SIDEBAR },
      topbar_actions: { global_search_enabled: true, notifications_unread: 1 },
    } as never

    const desktop = mount({
      render: () => h(NMessageProvider, null, { default: () => h(ShellSidebar) }),
    }, {
      global: {
        plugins: [pinia, router, vaporInteropPlugin],
        stubs: {
          NuxtLink: {
            emits: ['click'],
            setup(_, { slots, emit }) {
              return () => h('a', { onClick: (e: MouseEvent) => emit('click', e) }, slots.default?.())
            },
          },
        },
      },
    })

    const toggle = desktop.find('[data-sidebar-toggle]')
    expect(toggle.attributes('aria-expanded')).toBe('true')
    await toggle.trigger('click')
    expect(shell.sidebarCollapsed).toBe(true)
    expect(toggle.attributes('aria-expanded')).toBe('false')
    desktop.unmount()

    shell.mobileDrawerOpen = true
    const onNavigate = vi.fn()
    const drawer = mount({
      render: () => h(NMessageProvider, null, {
        default: () => h(ShellSidebar, { inDrawer: true, onNavigate }),
      }),
    }, {
      global: {
        plugins: [pinia, router, vaporInteropPlugin],
        stubs: {
          NuxtLink: {
            emits: ['click'],
            setup(_, { slots, emit }) {
              return () => h('a', { onClick: (e: MouseEvent) => emit('click', e) }, slots.default?.())
            },
          },
        },
      },
    })

    const closeBtn = drawer.find('[aria-label="Закрыть меню"]')
    expect(closeBtn.exists()).toBe(true)

    await drawer.find('.fx-nav-item__link').trigger('click')
    expect(onNavigate).toHaveBeenCalledTimes(1)
    expect(shell.mobileDrawerOpen).toBe(false)
    drawer.unmount()
  })

  it('separates global header controls from section tabs and keeps UI-02 FxThemeSwitch', async () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    const router = createTestRouter('/sales/deals')
    await router.isReady()

    const session = useSessionStore()
    session.activeAccountId = 'a1'
    session.activeCompanyId = 'c1'
    session.activeRoleId = 'r1'
    session.sessionEpoch = 1
    session.identity = { id: 'u1', email: 'u@test.local', full_name: 'Тест Пользователь' } as never

    const shell = useShellStore()
    shell.bootstrap = {
      tenant: { account_id: 'a1', slug: 'acme', display_name: 'ACME', logo_text: 'FlexCRM', subdomain_host: 'acme.local' },
      context: { company_id: 'c1', company_name: 'Main', active_role_id: 'r1', role_epoch: 1, companies: [], roles: [] },
      navigation: {
        default_route: '/sales/deals',
        sidebar: [
          {
            id: 'sales',
            type: 'item',
            section_group: 'primary',
            title: 'Продажи',
            icon: 'briefcase',
            route: '/sales/deals',
            top_menu: SALES_TABS,
          },
        ],
      },
      topbar_actions: { global_search_enabled: true, notifications_unread: 0 },
    } as never
    shell.setCurrentPath('/sales/deals')

    const wrapper = mount({
      render: () => h(NConfigProvider, null, {
        default: () => h(NMessageProvider, null, {
          default: () => h(ShellHeader, { ready: true }, {
            utility: () => h('button', { 'data-test-utility': '1' }, 'Плотность'),
          }),
        }),
      }),
    }, {
      global: {
        plugins: [pinia, router, vaporInteropPlugin],
        provide: { ...provideTheme(), 'flexcrm:notification-center': undefined },
      },
    })

    const top = wrapper.find('.fx-header__top')
    const subnav = wrapper.find('.fx-header__subnav')

    expect(top.exists()).toBe(true)
    expect(subnav.exists()).toBe(true)
    expect(top.find('[data-mobile-menu-trigger]').exists()).toBe(true)
    expect(top.find('.fx-header__search-btn').exists()).toBe(true)
    expect(top.find('[data-notification-bell]').exists()).toBe(true)
    expect(top.find('[data-fx-appearance]').exists()).toBe(true)
    expect(top.find('[data-test-utility]').exists()).toBe(true)
    expect(top.find('.fx-subnav').exists()).toBe(false)
    expect(subnav.find('.fx-subnav').exists()).toBe(true)

    wrapper.unmount()
  })

  it('groups heading and primary action in FxPageHeader lead aligned to workspace start', () => {
    const wrapper = mount(FxPageHeader, {
      props: {
        title: 'Сделки',
        description: 'Текущая воронка',
      },
      slots: {
        primary: '<button data-primary>Новая сделка</button>',
        actions: '<button data-secondary>Экспорт</button>',
        search: '<input data-search />',
        tabs: '<div data-tabs>Вкладки</div>',
      },
    })

    const lead = wrapper.find('.fx-page-header__lead')
    expect(lead.exists()).toBe(true)
    expect(lead.find('h1').text()).toBe('Сделки')
    expect(lead.find('[data-primary]').exists()).toBe(true)
    expect(lead.find('[data-secondary]').exists()).toBe(false)
    expect(wrapper.find('[data-secondary]').exists()).toBe(true)
    expect(wrapper.find('[data-search]').exists()).toBe(true)
    expect(wrapper.find('[data-tabs]').exists()).toBe(true)
  })
})
