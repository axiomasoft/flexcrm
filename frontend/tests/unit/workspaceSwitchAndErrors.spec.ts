import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { THEME_INJECTION_KEY } from '@themeply/vue'
import { createPinia, setActivePinia } from 'pinia'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { defineComponent, h, nextTick, ref, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const { clearErrorMock } = vi.hoisted(() => ({
  clearErrorMock: vi.fn(),
}))

vi.mock('#app', () => ({
  clearError: clearErrorMock,
  defineNuxtRouteMiddleware: (guard: unknown) => guard,
  navigateTo: (target: unknown) => target,
  createError: (error: unknown) => error,
}))

import authGuard from '~/middleware/auth.global'
import AppShell from '~/components/layout/AppShell.vue'
import ShellGlobalSearch from '~/components/layout/ShellGlobalSearch.vue'
import ShellHeader from '~/components/layout/ShellHeader.vue'
import ShellUserMenu from '~/components/layout/ShellUserMenu.vue'
import ShellWorkspaceSwitcher from '~/components/layout/ShellWorkspaceSwitcher.vue'
import ErrorPage from '~/error.vue'
import { setApiRuntime } from '~/core/api/clientSingleton'
import { createMockTransport } from '~/core/api/mockTransport'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import type { ShellBootstrap, SidebarEntry } from '~/core/contracts/shell.contracts'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

function provideTheme() {
  const preference = ref('light')
  return {
    [THEME_INJECTION_KEY]: {
      preference,
      set: (v: string) => {
        preference.value = v
      },
    },
  }
}

function makeRouter(initialPath = '/sales?panel=deal:1&notifications=1') {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/:pathMatch(.*)*', component: { render: () => h('div') } }],
  })
  return router.push(initialPath).then(() => router)
}

function makeBootstrap(overrides: {
  accountId: string
  tenantName: string
  subdomain?: string
  companyId: string
  companyName: string
  companies?: { company_id: string; name: string }[]
  roleId?: string
  roleName?: string
  roleEpoch?: number
  unread?: number
  searchEnabled?: boolean
  sidebar?: SidebarEntry[]
}): ShellBootstrap {
  const roleId = overrides.roleId ?? 'role-admin'
  return {
    schema_version: 'ui-bootstrap/v1',
    tenant: {
      account_id: overrides.accountId,
      slug: overrides.accountId,
      display_name: overrides.tenantName,
      subdomain_host: overrides.subdomain ?? `${overrides.accountId}.flexcrm.ru`,
    },
    context: {
      company_id: overrides.companyId,
      company_name: overrides.companyName,
      companies: overrides.companies ?? [
        { company_id: 'comp-a', name: 'Альфа ООО' },
        { company_id: 'comp-b', name: 'Бета Групп' },
      ],
      active_role_id: roleId,
      active_role_name: overrides.roleName ?? 'Администратор',
      switchable_roles: [
        { role_id: roleId, code: 'admin', name: overrides.roleName ?? 'Администратор' },
        { role_id: 'role-sales', code: 'sales', name: 'Менеджер' },
      ],
      ui_capabilities_hash: 'hash-1',
      role_epoch: overrides.roleEpoch ?? 1,
    },
    navigation: {
      default_route: '/work/tasks',
      sidebar: overrides.sidebar ?? [
        {
          id: 'sales',
          type: 'group',
          title: 'Продажи',
          icon: 'briefcase',
          default_expanded: true,
          children: [
            {
              id: 'crm',
              type: 'item',
              title: 'Сделки Альфа',
              icon: 'kanban',
              route: '/sales',
              top_menu: [
                {
                  id: 'pipeline',
                  title: 'Воронка Альфа',
                  route: '/sales?view=pipeline',
                  children: [
                    {
                      id: 'deals-list',
                      title: 'Реестр сделок Альфа',
                      route: '/sales?view=list',
                    },
                  ],
                },
              ],
              workspace_rail: {
                mode: 'embedded_vertical_tabs',
                tabs: [
                  {
                    id: 'calls',
                    title: 'Звонки Альфа',
                    icon: 'phone',
                    route: '/sales/calls',
                  },
                ],
              },
            },
          ],
        },
      ],
    },
    topbar_actions: {
      global_search_enabled: overrides.searchEnabled ?? true,
      notifications_unread: overrides.unread ?? 7,
    },
  }
}

function seedCompanyA() {
  const session = useSessionStore()
  const shell = useShellStore()
  session.identity = {
    id: 'user-1',
    fullName: 'Иван Петров',
    email: 'ivan@flexcrm.ru',
    avatarUrl: undefined,
  }
  session.accounts = [
    {
      account_id: 'acc-1',
      slug: 'acc-1',
      display_name: 'Холдинг Север',
      last_company_id: 'comp-a',
      role_code: 'admin',
      status: 'active',
    },
    {
      account_id: 'acc-2',
      slug: 'acc-2',
      display_name: 'Студия Восток',
      last_company_id: 'comp-v',
      role_code: 'admin',
      status: 'active',
    },
  ]
  session.activeAccountId = 'acc-1'
  session.activeCompanyId = 'comp-a'
  session.activeRoleId = 'role-admin'
  session.sessionEpoch = 1
  session.hydrated = true
  shell.bootstrap = makeBootstrap({
    accountId: 'acc-1',
    tenantName: 'Холдинг Север',
    companyId: 'comp-a',
    companyName: 'Альфа ООО',
    unread: 7,
  })
  return { session, shell }
}

function wrapWithProviders(component: unknown, props: Record<string, unknown> = {}) {
  return defineComponent({
    setup() {
      return () =>
        h(NConfigProvider, null, {
          default: () =>
            h(NMessageProvider, null, {
              default: () => h(component as any, props),
            }),
        })
    },
  })
}

describe('UI-35: workspace switch, global search and error page', () => {
  let pinia: ReturnType<typeof createPinia>

  beforeEach(() => {
    clearErrorMock.mockReset()
    const entries = new Map<string, string>()
    vi.stubGlobal('localStorage', {
      get length() {
        return entries.size
      },
      getItem: vi.fn((key: string) => entries.get(key) ?? null),
      setItem: vi.fn((key: string, value: string) => {
        entries.set(key, value)
      }),
      removeItem: vi.fn((key: string) => {
        entries.delete(key)
      }),
      clear: vi.fn(() => {
        entries.clear()
      }),
      key: vi.fn((index: number) => Array.from(entries.keys())[index] ?? null),
    })
    pinia = createPinia()
    setActivePinia(pinia)
    setApiRuntime({ api: createMockTransport(), config: DEFAULT_RUNTIME_CONFIG })
    document.body.innerHTML = ''
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
  })

  describe('ShellWorkspaceSwitcher', () => {
    it('replaces the mobile drawer with company B and returns directly to A on Back', async () => {
      const router = await makeRouter('/work/tasks?workspace=acc-1&company=comp-a&notifications=1')
      const { session, shell } = seedCompanyA()
      const api = createMockTransport()
      vi.spyOn(api, 'fetchShellBootstrap').mockImplementation(async context => makeBootstrap({
        accountId: 'acc-1',
        tenantName: 'Холдинг Север',
        companyId: context?.companyId!,
        companyName: context?.companyId === 'comp-a' ? 'Альфа ООО' : 'Бета Групп',
      }))
      setApiRuntime({ api, config: DEFAULT_RUNTIME_CONFIG })
      router.beforeEach(authGuard)
      const wrapper = mount(wrapWithProviders(AppShell), {
        global: {
          plugins: [pinia, router, [VueQueryPlugin, { queryClient: new QueryClient() }], vaporInteropPlugin],
          provide: provideTheme(),
          stubs: { NuxtLink: true, ShellGlobalSearch: true, WorkspacePanelHost: true },
        },
      })
      try {
        const back = vi.spyOn(router, 'back')
        shell.setGlobalSearchOpen(true)
        await wrapper.get('[data-mobile-menu-trigger]').trigger('click')
        await flushPromises()
        expect(router.options.history.state.__fxMobileDrawer).toBe(true)
        const switchers = wrapper.findAllComponents(ShellWorkspaceSwitcher)
        const drawer = switchers.find(item => item.element.closest('.fx-shell__drawer'))
        drawer!.getComponent({ name: 'Dropdown' }).vm.$emit('select', 'company/comp-b')
        await flushPromises()
        expect(back).not.toHaveBeenCalled()
        expect(router.currentRoute.value.query).toEqual({ workspace: 'acc-1', company: 'comp-b' })
        expect(session.activeCompanyId).toBe('comp-b')
        expect(shell.mobileDrawerOpen).toBe(false)
        expect(shell.globalSearchOpen).toBe(false)
        expect(router.options.history.state.__fxMobileDrawer).toBeFalsy()
        router.back()
        await flushPromises()
        expect(router.currentRoute.value.query).toEqual({ workspace: 'acc-1', company: 'comp-a' })
        expect(wrapper.get('[data-notification-bell]').attributes('aria-expanded')).toBe('false')
        expect(session.activeCompanyId).toBe('comp-a')
        expect(shell.mobileDrawerOpen).toBe(false)
        await wrapper.get('[data-mobile-menu-trigger]').trigger('click')
        expect(router.options.history.state.__fxMobileDrawer).toBe(true)
        router.back()
        await flushPromises()
        expect(shell.mobileDrawerOpen).toBe(false)
        expect(session.activeCompanyId).toBe('comp-a')
      } finally {
        wrapper.unmount()
      }
    })

    it('shows active tenant and company and guards against stale bootstrap data', async () => {
      const router = await makeRouter('/sales')
      const { session, shell } = seedCompanyA()

      const wrapper = mount(wrapWithProviders(ShellWorkspaceSwitcher), {
        global: {
          plugins: [pinia, router, vaporInteropPlugin],
        },
      })

      const trigger = wrapper.find('[data-workspace-switcher]')
      expect(trigger.exists()).toBe(true)
      expect(trigger.text()).toContain('Холдинг Север')
      expect(trigger.text()).toContain('Альфа ООО')
      expect(trigger.attributes('title')).toBe('Холдинг Север (Альфа ООО)')

      // Simulate active company changing while old bootstrap is still in memory
      session.activeCompanyId = 'comp-b'
      await nextTick()
      expect(trigger.text()).not.toContain('Альфа ООО')
      expect(trigger.attributes('title')).not.toContain('Альфа ООО')
      expect(trigger.attributes('title')).not.toContain('()')

      // When new bootstrap matches active company, display updates cleanly
      shell.bootstrap = makeBootstrap({
        accountId: 'acc-1',
        tenantName: 'Холдинг Север',
        companyId: 'comp-b',
        companyName: 'Бета Групп',
      })
      await nextTick()
      expect(trigger.text()).toContain('Бета Групп')
      expect(trigger.attributes('title')).toBe('Холдинг Север (Бета Групп)')
    })

    it('closes search and drawer and strips stale query params when switching company or account', async () => {
      const router = await makeRouter('/sales?panel=deal:9&notifications=1&q=secret')
      const { shell } = seedCompanyA()
      shell.setGlobalSearchOpen(true)
      shell.setMobileDrawer(true)

      const wrapper = mount(wrapWithProviders(ShellWorkspaceSwitcher), {
        global: {
          plugins: [pinia, router, vaporInteropPlugin],
        },
      })

      const dropdown = wrapper.findComponent({ name: 'Dropdown' })
      expect(dropdown.exists()).toBe(true)
      const options = dropdown.props('options') as Array<{
        key: string
        children: Array<{ key: string; disabled?: boolean; icon?: unknown }>
      }>
      const companies = options.find((g) => g.key === 'companies')!
      expect(companies.children.find((c) => c.key === 'company/comp-a')?.disabled).toBe(true)
      expect(companies.children.find((c) => c.key === 'company/comp-a')?.icon).toBeTypeOf('function')
      expect(companies.children.find((c) => c.key === 'company/comp-b')?.disabled).toBe(false)

      // No-op when selecting already active company
      const pushSpy = vi.spyOn(router, 'push')
      dropdown.vm.$emit('select', 'company/comp-a')
      await flushPromises()
      expect(pushSpy).not.toHaveBeenCalled()

      // Switching to another company closes open layers and drops stale query layers
      dropdown.vm.$emit('select', 'company/comp-b')
      await flushPromises()
      expect(shell.globalSearchOpen).toBe(false)
      expect(shell.mobileDrawerOpen).toBe(false)
      expect(router.currentRoute.value.path).toBe('/work/tasks')
      expect(router.currentRoute.value.query).toEqual({
        workspace: 'acc-1',
        company: 'comp-b',
      })

      // Switching account from /drive/files keeps /drive/files and drops old company param
      await router.push('/drive/files?workspace=acc-1&company=comp-b&panel=doc:1')
      dropdown.vm.$emit('select', 'account/acc-2')
      await flushPromises()
      expect(router.currentRoute.value.path).toBe('/drive/files')
      expect(router.currentRoute.value.query).toEqual({
        workspace: 'acc-2',
      })
    })
  })

  describe('ShellGlobalSearch', () => {
    it('groups results by type with icons, context and safe highlight marks', async () => {
      const router = await makeRouter('/sales')
      const { shell } = seedCompanyA()
      shell.setGlobalSearchOpen(true)

      const wrapper = mount(wrapWithProviders(ShellGlobalSearch), {
        attachTo: document.body,
        global: {
          plugins: [pinia, router, vaporInteropPlugin],
        },
      })
      await flushPromises()

      const input = document.body.querySelector<HTMLInputElement>('.fx-search input')
      expect(input).not.toBeNull()
      input!.value = 'Альфа'
      input!.dispatchEvent(new Event('input'))
      await flushPromises()

      const groups = Array.from(document.body.querySelectorAll('.fx-search__group-label')).map((el) =>
        el.textContent?.trim(),
      )
      expect(groups).toEqual(['Разделы', 'Страницы разделов', 'Вкладки'])

      const marks = Array.from(document.body.querySelectorAll('.fx-search__mark')).map((el) =>
        el.textContent?.trim(),
      )
      expect(marks.length).toBeGreaterThanOrEqual(4)
      expect(marks.every((m) => m === 'Альфа')).toBe(true)

      // Context shows parent group / section
      const contexts = Array.from(document.body.querySelectorAll('.fx-search__context')).map((el) =>
        el.textContent?.trim(),
      )
      expect(contexts.some((c) => c?.includes('Продажи'))).toBe(true)
      expect(contexts.some((c) => c?.includes('Воронка Альфа'))).toBe(true)

      // Nested top_menu child is found
      expect(document.body.textContent).toContain('Реестр сделок Альфа')

      // Keyboard navigation moves active option and Enter opens it
      input!.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }))
      await flushPromises()
      const optionsAfterDown = Array.from(
        document.body.querySelectorAll<HTMLElement>('.fx-search__row'),
      )
      expect(optionsAfterDown[1]?.getAttribute('aria-selected')).toBe('true')
      input!.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowUp', bubbles: true }))
      await flushPromises()
      expect(optionsAfterDown[0]?.getAttribute('aria-selected')).toBe('true')

      // Selecting a hit navigates, closes modal and clears draft
      const firstRow = document.body.querySelector<HTMLElement>('.fx-search__row')!
      firstRow.click()
      await flushPromises()
      expect(shell.globalSearchOpen).toBe(false)
      expect(router.currentRoute.value.path).toBe('/sales')

      wrapper.unmount()
    })

    it('clears query draft and never shows previous company results after switching company', async () => {
      const router = await makeRouter('/sales')
      const { session, shell } = seedCompanyA()
      shell.setGlobalSearchOpen(true)

      const wrapper = mount(wrapWithProviders(ShellGlobalSearch), {
        attachTo: document.body,
        global: {
          plugins: [pinia, router, vaporInteropPlugin],
        },
      })
      await flushPromises()

      const input = document.body.querySelector<HTMLInputElement>('.fx-search input')!
      input.value = 'Альфа'
      input.dispatchEvent(new Event('input'))
      await flushPromises()
      expect(document.body.textContent).toContain('Сделки Альфа')

      // Switch company context
      session.invalidateContext()
      session.activeCompanyId = 'comp-b'
      shell.bootstrap = makeBootstrap({
        accountId: 'acc-1',
        tenantName: 'Холдинг Север',
        companyId: 'comp-b',
        companyName: 'Бета Групп',
        sidebar: [
          {
            id: 'beta-sec',
            type: 'item',
            title: 'Проекты Бета',
            icon: 'layers',
            route: '/work/projects',
          },
        ],
      })
      await flushPromises()

      // Search modal is closed on context change
      expect(shell.globalSearchOpen).toBe(false)

      // Reopen search in the new company: old draft and old hits are gone
      shell.setGlobalSearchOpen(true)
      await flushPromises()
      const reopenedInput = document.body.querySelector<HTMLInputElement>('.fx-search input')!
      expect(reopenedInput.value).toBe('')
      expect(document.body.textContent).not.toContain('Сделки Альфа')
      expect(document.body.textContent).toContain('Проекты Бета')
      expect(document.body.querySelector('.fx-search__scope')?.textContent?.trim()).toBe(
        'Бета Групп',
      )

      wrapper.unmount()
    })

    it('shows empty state with reset action and prevents opening when search is disabled', async () => {
      const router = await makeRouter('/sales')
      const { shell } = seedCompanyA()
      shell.setGlobalSearchOpen(true)

      const wrapper = mount(wrapWithProviders(ShellGlobalSearch), {
        attachTo: document.body,
        global: {
          plugins: [pinia, router, vaporInteropPlugin],
        },
      })
      await flushPromises()

      const input = document.body.querySelector<HTMLInputElement>('.fx-search input')!
      input.value = 'несуществующийзапрос'
      input.dispatchEvent(new Event('input'))
      await flushPromises()

      expect(document.body.textContent).toContain('Ничего не найдено')
      const resetBtn = Array.from(document.body.querySelectorAll('button')).find((b) =>
        b.textContent?.includes('Сбросить запрос'),
      )
      expect(resetBtn).toBeDefined()
      resetBtn!.click()
      await flushPromises()
      expect(document.body.querySelector<HTMLInputElement>('.fx-search input')!.value).toBe('')

      // Disable search in bootstrap -> modal closes immediately
      shell.bootstrap!.topbar_actions.global_search_enabled = false
      shell.setGlobalSearchOpen(false)
      await flushPromises()
      shell.setGlobalSearchOpen(true)
      await flushPromises()
      expect(shell.globalSearchOpen).toBe(false)

      wrapper.unmount()
    })

    it('restores workspace scroll and focus on close when scope did not change', async () => {
      const router = await makeRouter('/sales')
      const { session, shell } = seedCompanyA()

      const workspace = document.createElement('div')
      workspace.className = 'fx-shell__workspace'
      workspace.scrollTop = 240
      workspace.scrollLeft = 15
      const trigger = document.createElement('button')
      trigger.textContent = 'Открыть поиск'
      workspace.appendChild(trigger)
      document.body.appendChild(workspace)
      trigger.focus()

      const wrapper = mount(wrapWithProviders(ShellGlobalSearch), {
        attachTo: document.body,
        global: {
          plugins: [pinia, router, vaporInteropPlugin],
        },
      })
      const modal = wrapper.findComponent({ name: 'Modal' })

      shell.setGlobalSearchOpen(true)
      await flushPromises()

      // User scrolled somewhere else while modal was open
      workspace.scrollTop = 0
      workspace.scrollLeft = 0
      shell.setGlobalSearchOpen(false)
      modal.vm.$emit('after-leave')
      await flushPromises()
      expect(workspace.scrollTop).toBe(240)
      expect(workspace.scrollLeft).toBe(15)
      expect(document.activeElement).toBe(trigger)

      // If scope changes while open, do NOT restore previous company's scroll
      shell.setGlobalSearchOpen(true)
      await flushPromises()
      workspace.scrollTop = 0
      session.invalidateContext()
      modal.vm.$emit('after-leave')
      await flushPromises()
      expect(workspace.scrollTop).toBe(0)

      wrapper.unmount()
    })
  })

  describe('ShellHeader, ShellUserMenu and AppShell scope isolation', () => {
    it('closes the notification query and bell on role change, preserving unrelated URL state', async () => {
      const router = await makeRouter('/sales?notifications=1&view=list#row')
      const { session } = seedCompanyA()
      const wrapper = mount(wrapWithProviders(ShellHeader, { ready: true }), {
        global: {
          plugins: [pinia, router, vaporInteropPlugin],
          provide: {
            ...provideTheme(),
            'flexcrm:notification-center': defineComponent(() => () => h('div', { class: 'center' })),
          },
          stubs: { ShellUserMenu: true },
        },
      })
      const bell = wrapper.get('[data-notification-bell]')
      expect(bell.attributes('aria-expanded')).toBe('true')
      session.activeRoleId = 'role-sales'
      await nextTick()
      expect(bell.attributes('aria-expanded')).toBe('false')
      expect(wrapper.find('.center').exists()).toBe(false)
      await flushPromises()
      expect(router.currentRoute.value.fullPath).toBe('/sales?view=list#row')
      await bell.trigger('click')
      await flushPromises()
      expect(bell.attributes('aria-expanded')).toBe('true')
      wrapper.unmount()
    })

    it('drops stale counters and search flag in ShellHeader and ignores late unread emits', async () => {
      const router = await makeRouter('/sales?notifications=1')
      const { session, shell } = seedCompanyA()
      let staleEmit: ((count: number, origin: string) => void) | null = null
      const FakeCenter = defineComponent({
        props: { show: Boolean },
        emits: ['unread', 'close', 'after-leave'],
        setup(_, { emit }) {
          if (!staleEmit) {
            const origin = JSON.stringify(session.queryScope)
            staleEmit = (count: number) => emit('unread', count, origin)
          }
          return () => h('div', { class: 'fake-center' })
        },
      })

      const wrapper = mount(wrapWithProviders(ShellHeader, { ready: true }), {
        global: {
          plugins: [pinia, router, vaporInteropPlugin],
          provide: {
            ...provideTheme(),
            'flexcrm:notification-center': FakeCenter,
          },
          stubs: { ShellUserMenu: true },
        },
      })

      expect(wrapper.find('.fx-header__bell-badge').text()).toContain('7')

      // Old scope notification count resets when switching company
      session.invalidateContext()
      session.activeCompanyId = 'comp-b'
      await nextTick()
      expect(wrapper.find('.fx-header__bell-badge').exists()).toBe(false)

      // When company B disables search, search button hides and globalSearchOpen closes
      shell.setGlobalSearchOpen(true)
      shell.bootstrap = makeBootstrap({
        accountId: 'acc-1',
        tenantName: 'Холдинг Север',
        companyId: 'comp-b',
        companyName: 'Бета Групп',
        unread: 2,
        searchEnabled: false,
      })
      await flushPromises()
      expect(wrapper.find('.fx-header__search-btn').exists()).toBe(false)
      expect(shell.globalSearchOpen).toBe(false)
      expect(wrapper.find('.fx-header__bell-badge').text()).toContain('2')

      // Late emit from the old company's NotificationCenter instance must be ignored
      expect(staleEmit).not.toBeNull()
      staleEmit!(99, '')
      await nextTick()
      expect(wrapper.find('.fx-header__bell-badge').text()).toContain('2')
    })

    it('closes ShellUserMenu popover and hides stale tenant/role on context change', async () => {
      const router = await makeRouter('/sales')
      const { session } = seedCompanyA()

      const wrapper = mount(wrapWithProviders(ShellUserMenu), {
        global: {
          plugins: [pinia, router, vaporInteropPlugin],
          provide: provideTheme(),
        },
      })

      await wrapper.find('.fx-user-trigger').trigger('click')
      await flushPromises()
      expect(wrapper.find('.fx-user-trigger').attributes('aria-expanded')).toBe('true')

      session.invalidateContext()
      session.activeCompanyId = 'comp-b'
      await flushPromises()
      expect(wrapper.find('.fx-user-trigger').attributes('aria-expanded')).toBe('false')
    })

    it('AppShell cancels queries and closes drawer and search when queryScope changes', async () => {
      const router = await makeRouter('/sales')
      const { session, shell } = seedCompanyA()
      const queryClient = new QueryClient()
      setApiRuntime({ api: createMockTransport(), config: DEFAULT_RUNTIME_CONFIG, queryClient })
      const cancelSpy = vi.spyOn(queryClient, 'cancelQueries')

      shell.setMobileDrawer(true)
      shell.setGlobalSearchOpen(true)

      mount(wrapWithProviders(AppShell), {
        global: {
          plugins: [pinia, router, [VueQueryPlugin, { queryClient }], vaporInteropPlugin],
          provide: provideTheme(),
          stubs: {
            NuxtLink: true,
            ShellGlobalSearch: true,
            WorkspacePanelHost: true,
          },
        },
      })

      session.invalidateContext()
      await flushPromises()
      expect(cancelSpy).toHaveBeenCalled()
      expect(shell.mobileDrawerOpen).toBe(false)
      expect(shell.globalSearchOpen).toBe(false)
    })
  })

  describe('error.vue', () => {
    it('renders 403 with clear copy, home button and company switcher without leaking internals', async () => {
      seedCompanyA()
      const wrapper = mount(
        wrapWithProviders(ErrorPage, {
          error: {
            statusCode: 403,
            message: 'ERROR: permission denied for relation crm_deals\n    at pg.query (/srv/app/db.ts:42:9)',
            stack: 'Error: secret token=xyz at /home/admin/secret.ts:1:1',
            statusMessage: 'INTERNAL_ACL_DENIED',
          },
        }),
        {
          global: { plugins: [pinia] },
        },
      )

      expect(wrapper.find('[data-error-status="403"]').exists()).toBe(true)
      expect(wrapper.text()).toContain('Нет доступа')
      expect(wrapper.text()).not.toContain('permission denied')
      expect(wrapper.text()).not.toContain('crm_deals')
      expect(wrapper.text()).not.toContain('secret.ts')
      expect(wrapper.text()).not.toContain('token=xyz')
      expect(wrapper.text()).not.toContain('INTERNAL_ACL_DENIED')

      await wrapper.find('[data-error-home]').trigger('click')
      expect(clearErrorMock).toHaveBeenCalledWith({ redirect: '/' })

      const switchBtn = wrapper.find('[data-error-switch]')
      expect(switchBtn.exists()).toBe(true)
      expect(switchBtn.text()).toContain('Сменить компанию')
      await switchBtn.trigger('click')
      expect(clearErrorMock).toHaveBeenCalledWith({
        redirect: '/?workspace=acc-1&company=comp-b',
      })
    })

    it('renders 404 with clear copy, home and back navigation', async () => {
      const backSpy = vi.spyOn(window.history, 'back').mockImplementation(() => {})
      Object.defineProperty(window.history, 'length', { value: 3, configurable: true })

      const wrapper = mount(
        wrapWithProviders(ErrorPage, {
          error: {
            status: 404,
            message: 'Cannot find module /app/.output/server/chunks/secret.mjs',
          },
        }),
        {
          global: { plugins: [pinia] },
        },
      )

      expect(wrapper.find('[data-error-status="404"]').exists()).toBe(true)
      expect(wrapper.text()).toContain('Страница не найдена')
      expect(wrapper.text()).not.toContain('chunks/secret.mjs')

      await wrapper.find('[data-error-back]').trigger('click')
      expect(backSpy).toHaveBeenCalledTimes(1)

      await wrapper.find('[data-error-home]').trigger('click')
      expect(clearErrorMock).toHaveBeenCalledWith({ redirect: '/' })
    })

    it('renders 5xx as temporary error and retries via safe GET navigation without reload()', async () => {
      const assignSpy = vi.fn()
      const reloadSpy = vi.fn()
      const originalLocation = window.location
      Object.defineProperty(window, 'location', {
        configurable: true,
        value: {
          ...originalLocation,
          pathname: '/work/tasks',
          search: '?view=board',
          hash: '#top',
          assign: assignSpy,
          reload: reloadSpy,
        },
      })

      try {
        const wrapper = mount(
          wrapWithProviders(ErrorPage, {
            error: {
              statusCode: 502,
              message: 'ECONNREFUSED 10.0.0.5:5432 postgres://admin:pass@db',
              stack: 'AggregateError\n    at internalConnectMultiple',
            },
          }),
          {
            global: { plugins: [pinia] },
          },
        )

        expect(wrapper.find('[data-error-status="500"]').exists()).toBe(true)
        expect(wrapper.text()).toContain('Временная ошибка')
        expect(wrapper.text()).not.toContain('ECONNREFUSED')
        expect(wrapper.text()).not.toContain('postgres://')
        expect(wrapper.text()).not.toContain('AggregateError')

        await wrapper.find('[data-error-retry]').trigger('click')
        expect(assignSpy).toHaveBeenCalledWith('/work/tasks?view=board#top')
        expect(reloadSpy).not.toHaveBeenCalled()

        await wrapper.find('[data-error-home]').trigger('click')
        expect(clearErrorMock).toHaveBeenCalledWith({ redirect: '/' })
      } finally {
        Object.defineProperty(window, 'location', {
          configurable: true,
          value: originalLocation,
        })
      }
    })

    it('renders safely even without an active Pinia instance', () => {
      setActivePinia(undefined)
      const wrapper = mount(
        wrapWithProviders(ErrorPage, {
          error: { statusCode: 403 },
        }),
      )
      expect(wrapper.text()).toContain('Нет доступа')
      expect(wrapper.find('[data-error-switch]').exists()).toBe(false)
      expect(wrapper.find('[data-error-home]').exists()).toBe(true)
    })
  })

  describe('shell.store fetchBootstrap loading race', () => {
    it('keeps loading true until the latest bootstrap request completes', async () => {
      const api = createMockTransport()
      setApiRuntime({ api, config: DEFAULT_RUNTIME_CONFIG })
      const shell = useShellStore()
      const first = Promise.withResolvers<ShellBootstrap>()
      const second = Promise.withResolvers<ShellBootstrap>()

      vi.spyOn(api, 'fetchShellBootstrap')
        .mockReturnValueOnce(first.promise)
        .mockReturnValueOnce(second.promise)

      const p1 = shell.fetchBootstrap(true)
      const p2 = shell.fetchBootstrap(true)
      expect(shell.loading).toBe(true)

      first.resolve(
        makeBootstrap({
          accountId: 'acc-1',
          tenantName: 'A',
          companyId: 'comp-a',
          companyName: 'A',
        }),
      )
      await p1
      expect(shell.loading).toBe(true)

      second.resolve(
        makeBootstrap({
          accountId: 'acc-1',
          tenantName: 'A',
          companyId: 'comp-a',
          companyName: 'A',
        }),
      )
      await p2
      expect(shell.loading).toBe(false)
    })
  })

  describe('session.store explicit activeAccount and company selection', () => {
    it('returns null activeAccount when activeAccountId is unset or unmatched instead of falling back to accounts[0]', () => {
      const session = useSessionStore()
      session.accounts = [
        {
          account_id: 'acc-u',
          slug: 'acc-u',
          display_name: 'Аккаунт U',
          status: 'active',
          last_company_id: 'comp-a',
        },
        {
          account_id: 'acc-v',
          slug: 'acc-v',
          display_name: 'Аккаунт V',
          status: 'active',
          last_company_id: 'comp-b',
        },
      ]
      session.activeAccountId = null
      expect(session.activeAccount).toBeNull()

      session.activeAccountId = 'acc-unknown'
      expect(session.activeAccount).toBeNull()

      session.activeAccountId = 'acc-v'
      expect(session.activeAccount?.account_id).toBe('acc-v')
    })

    it('does not backfill activeCompanyId when ensureAssertion refreshes an assertion with unset company', async () => {
      const api = createMockTransport()
      setApiRuntime({ api, config: DEFAULT_RUNTIME_CONFIG })
      const session = useSessionStore()
      session.activeAccountId = 'acc-u'
      session.activeCompanyId = null
      vi.spyOn(api, 'switchAccount').mockResolvedValueOnce({
        account_id: 'acc-u',
        company_id: 'comp-b',
        assertion: 'tok-fresh',
        expires_in: 60,
      })

      await session.ensureAssertion(true)
      expect(session.assertion).toBe('tok-fresh')
      expect(session.activeCompanyId).toBeNull()
    })
  })
})
