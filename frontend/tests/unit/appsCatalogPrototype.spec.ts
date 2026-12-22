import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { nextTick, vaporInteropPlugin } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  APPS_PROTOTYPE_MARKER_LABEL,
  AppsCatalogPrototype,
  createDemoApps,
  groupPermissionsByArea,
  maskSecretValue,
  type AppsCatalogPrototypeProps,
} from '~/features/apps-catalog'
import AppsCatalogPage from '~/pages/apps/catalog.vue'
import AppsConnectedPage from '~/pages/apps/connected.vue'
import AdminIntegrationsPage from '~/pages/admin/integrations.vue'
import { useShellStore } from '~/stores/shell.store'

function mountPrototype(
  props: AppsCatalogPrototypeProps = {},
  options?: { withPinia?: boolean },
) {
  const plugins = options?.withPinia ? [createPinia(), vaporInteropPlugin] : [vaporInteropPlugin]
  return mount(AppsCatalogPrototype, {
    props,
    attachTo: document.body,
    global: {
      plugins,
    },
  })
}

describe('UI-64 appsCatalogPrototype helpers', () => {
  it('groups permissions by scope area with missing and sensitive counts', () => {
    const apps = createDemoApps()
    const mailApp = apps.find((a) => a.id === 'app-mail-gateway')!
    const groups = groupPermissionsByArea(mailApp.permissions)

    const messengerGroup = groups.find((g) => g.area === 'messenger')
    expect(messengerGroup).toBeDefined()
    expect(messengerGroup?.label).toBe('Коммуникации')
    expect(messengerGroup?.missingCount).toBe(1)
    expect(messengerGroup?.sensitiveCount).toBe(1)

    const crmGroup = groups.find((g) => g.area === 'crm')
    expect(crmGroup?.missingCount).toBe(0)
  })

  it('always masks secrets and never returns raw secret tokens', () => {
    expect(maskSecretValue(null)).toContain('Не задан')
    expect(maskSecretValue('sk_demo_••••••••••••9a4c')).toBe('sk_demo_••••••••••••9a4c')
    expect(maskSecretValue('super-secret-value-1234')).toBe('••••••••••••1234')
    expect(maskSecretValue('short')).toBe('••••••••••••hort')
  })

  it('returns isolated clones from createDemoApps', () => {
    const first = createDemoApps()
    const second = createDemoApps()
    first[0]!.permissions[0]!.granted = false
    expect(second[0]!.permissions[0]!.granted).toBe(true)
  })
})

describe('UI-64 · AppsCatalogPrototype', () => {
  let fetchSpy: ReturnType<typeof vi.fn>

  beforeEach(() => {
    setActivePinia(undefined as never)
    fetchSpy = vi.fn(() => {
      throw new Error('Network fetch must never be called in AppsCatalogPrototype!')
    })
    vi.stubGlobal('fetch', fetchSpy)
  })

  afterEach(() => {
    document.body.innerHTML = ''
    vi.unstubAllGlobals()
  })

  it('shows explicit mockup marker, catalog apps, grouped permissions and makes 0 fetch calls', async () => {
    const wrapper = mountPrototype({ initialTab: 'catalog', isAdmin: true })
    await nextTick()

    const banner = wrapper.find('[data-testid="apps-prototype-banner"]')
    expect(banner.exists()).toBe(true)
    expect(banner.text()).toContain(APPS_PROTOTYPE_MARKER_LABEL)

    expect(wrapper.find('[data-testid="app-card-app-1c-sync"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="app-card-app-courier-api"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="app-card-app-edo-docs"]').exists()).toBe(true)

    expect(wrapper.find('[data-testid="app-detail-panel"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="perm-group-crm"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="perm-group-finance"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="app-secret-mask"]').text()).toContain('••••')
    expect(fetchSpy).toHaveBeenCalledTimes(0)
    wrapper.unmount()
  })

  it('supports local search, filtering, empty state and reset without fetch', async () => {
    const wrapper = mountPrototype({ initialTab: 'catalog', isAdmin: true })
    await nextTick()

    const searchInput = wrapper.find('[data-testid="apps-search-input"] input')
    await searchInput.setValue('телефон')
    await nextTick()

    expect(wrapper.find('[data-testid="app-card-app-telephony"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="app-card-app-1c-sync"]').exists()).toBe(false)

    await searchInput.setValue('несуществующее-приложение-xyz')
    await nextTick()
    expect(wrapper.find('[data-testid="apps-empty-state"]').exists()).toBe(true)

    await wrapper.find('[data-testid="apps-reset-filters-btn"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="app-card-app-1c-sync"]').exists()).toBe(true)
    expect(fetchSpy).toHaveBeenCalledTimes(0)
    wrapper.unmount()
  })

  it('shows only installed integrations on connected tab with owner, state and last sync', async () => {
    const wrapper = mountPrototype({ initialTab: 'connected', isAdmin: true })
    await nextTick()

    expect(wrapper.find('[data-testid="app-card-app-1c-sync"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="app-card-app-telephony"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="app-card-app-mail-gateway"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="app-card-app-bi-export"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="app-card-app-courier-api"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="app-card-app-edo-docs"]').exists()).toBe(false)

    const cardText = wrapper.find('[data-testid="app-card-app-1c-sync"]').text()
    expect(cardText).toContain('Ольга Смирнова')
    expect(cardText).toContain('2026-12-22 14:20')
    expect(cardText).toContain('Активно')
    expect(fetchSpy).toHaveBeenCalledTimes(0)
    wrapper.unmount()
  })

  it('handles missing permission and expired access recovery locally in diagnostics tab', async () => {
    const wrapper = mountPrototype({ initialTab: 'integrations', isAdmin: true })
    await nextTick()

    // Missing permission scenario
    await wrapper.find('[data-testid="inspect-app-app-mail-gateway"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="app-status-app-mail-gateway"]').text()).toContain('Нет разрешения')
    expect(wrapper.find('[data-testid="app-error-SCOPE_MISSING_403"]').text()).toContain('Требует внимания')
    expect(wrapper.find('[data-testid="app-mapping-section"]').exists()).toBe(true)

    await wrapper.find('[data-testid="grant-missing-btn-app-mail-gateway"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="app-status-app-mail-gateway"]').text()).toContain('Активно')
    expect(wrapper.find('[data-testid="app-error-SCOPE_MISSING_403"]').text()).toContain('Устранено в макете')

    // Expired access reconnect scenario
    await wrapper.find('[data-testid="inspect-app-app-telephony"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="app-status-app-telephony"]').text()).toContain('Истёк доступ')
    expect(wrapper.find('[data-testid="app-error-TOKEN_EXPIRED_401"]').text()).toContain('Требует внимания')

    await wrapper.find('[data-testid="reconnect-app-app-telephony"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="app-status-app-telephony"]').text()).toContain('Активно')
    expect(wrapper.find('[data-testid="app-error-TOKEN_EXPIRED_401"]').text()).toContain('Устранено в макете')
    expect(wrapper.find('[data-testid="app-local-log"]').exists()).toBe(true)
    expect(fetchSpy).toHaveBeenCalledTimes(0)
    wrapper.unmount()
  })

  it('connects a catalog app locally for admin without fetch calls', async () => {
    const wrapper = mountPrototype({ initialTab: 'catalog', isAdmin: true })
    await nextTick()

    expect(wrapper.find('[data-testid="app-status-app-courier-api"]').text()).toContain('Не подключено')
    await wrapper.find('[data-testid="connect-app-app-courier-api"]').trigger('click')
    await nextTick()

    expect(wrapper.find('[data-testid="app-status-app-courier-api"]').text()).toContain('Активно')
    expect(fetchSpy).toHaveBeenCalledTimes(0)
    wrapper.unmount()
  })

  it('shows dependent modules on disconnect confirmation and preserves state on safe cancel', async () => {
    const wrapper = mountPrototype({ initialTab: 'connected', isAdmin: true })
    await nextTick()

    await wrapper.find('[data-testid="disconnect-app-app-1c-sync"]').trigger('click')
    await nextTick()

    const impactList = document.body.querySelector('[data-testid="disconnect-impact-list"]')
    expect(impactList).not.toBeNull()
    expect(impactList?.textContent).toContain('Сделки')
    expect(impactList?.textContent).toContain('Счета и акты')

    // Safe cancel
    const cancelBtn = document.body.querySelector('[data-testid="disconnect-cancel-btn"]') as HTMLButtonElement
    cancelBtn.click()
    await nextTick()
    expect(wrapper.find('[data-testid="app-status-app-1c-sync"]').text()).toContain('Активно')

    // Confirm disconnect
    await wrapper.find('[data-testid="disconnect-app-app-1c-sync"]').trigger('click')
    await nextTick()
    const confirmBtn = document.body.querySelector('[data-testid="disconnect-confirm-btn"]') as HTMLButtonElement
    confirmBtn.click()
    await nextTick()
    expect(wrapper.find('[data-testid="app-status-app-1c-sync"]').text()).toContain('Отключено')
    expect(fetchSpy).toHaveBeenCalledTimes(0)
    wrapper.unmount()
  })

  it('fails closed and forbids permission grants and mutations for non-admin', async () => {
    const wrapper = mountPrototype({ initialTab: 'connected' })
    await nextTick()

    const vm = wrapper.vm as unknown as {
      effectiveIsAdmin: boolean
      connectApp: (id: string) => void
      togglePermission: (appId: string, code: string) => void
      grantMissingPermissions: (id: string) => void
      reconnectApp: (id: string) => void
      requestDisconnect: (id: string) => void
    }

    expect(vm.effectiveIsAdmin).toBe(false)
    expect(wrapper.find('[data-testid="apps-non-admin-notice"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="apps-role-badge"]').text()).toContain('не-админ')

    const disconnectBtn = wrapper.find('[data-testid="disconnect-app-app-1c-sync"]')
    expect(disconnectBtn.attributes('disabled')).toBeDefined()
    const grantBtn = wrapper.find('[data-testid="grant-missing-btn-app-mail-gateway"]')
    expect(grantBtn.attributes('disabled')).toBeDefined()
    const reconnectBtn = wrapper.find('[data-testid="reconnect-app-app-telephony"]')
    expect(reconnectBtn.attributes('disabled')).toBeDefined()

    // Direct programmatic invocation must still refuse and leave state untouched
    vm.grantMissingPermissions('app-mail-gateway')
    await nextTick()
    expect(wrapper.find('[data-testid="apps-access-denied-notice"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="app-status-app-mail-gateway"]').text()).toContain('Нет разрешения')

    vm.reconnectApp('app-telephony')
    await nextTick()
    expect(wrapper.find('[data-testid="app-status-app-telephony"]').text()).toContain('Истёк доступ')

    vm.togglePermission('app-1c-sync', 'finance.invoices:write')
    await nextTick()
    expect(wrapper.find('[data-testid="app-status-app-1c-sync"]').text()).toContain('Активно')

    vm.requestDisconnect('app-1c-sync')
    await nextTick()
    expect(document.body.querySelector('[data-testid="disconnect-confirm-modal"]')).toBeNull()

    vm.connectApp('app-courier-api')
    await nextTick()
    expect(wrapper.find('[data-testid="apps-access-denied-notice"]').text()).toContain('администратору')
    expect(fetchSpy).toHaveBeenCalledTimes(0)
    wrapper.unmount()
  })

  it('infers admin permissions fail-closed from active Pinia bootstrap role code', async () => {
    const store = new Map<string, string>()
    vi.stubGlobal('localStorage', {
      getItem: (key: string) => store.get(key) ?? null,
      setItem: (key: string, value: string) => void store.set(key, value),
      removeItem: (key: string) => void store.delete(key),
      clear: () => void store.clear(),
    })

    const pinia = createPinia()
    setActivePinia(pinia)
    const shell = useShellStore(pinia)

    // department_head is NOT an admin role
    shell.bootstrap = {
      schema_version: '1',
      tenant: {
        account_id: 'acc-1',
        slug: 'demo',
        display_name: 'Demo',
        subdomain_host: 'demo.local',
      },
      context: {
        company_id: 'comp-1',
        company_name: 'ООО Ромашка',
        companies: [{ company_id: 'comp-1', name: 'ООО Ромашка' }],
        active_role_id: 'role_head',
        active_role_name: 'Руководитель отдела',
        switchable_roles: [
          { role_id: 'role_head', code: 'department_head', name: 'Руководитель отдела' },
          { role_id: 'role_admin', code: 'account_admin', name: 'Администратор' },
        ],
        role_epoch: 1,
      },
      navigation: { default_route: '/messenger/chats', sidebar: [] },
    } as never

    const headWrapper = mount(AppsCatalogPrototype, {
      props: { initialTab: 'integrations' },
      global: { plugins: [pinia, vaporInteropPlugin] },
    })
    await nextTick()
    expect(headWrapper.find('[data-testid="apps-non-admin-notice"]').exists()).toBe(true)
    expect(headWrapper.text()).toContain('ООО Ромашка')
    headWrapper.unmount()

    // account_admin IS an admin role
    shell.bootstrap!.context.active_role_id = 'role_admin'
    shell.bootstrap!.context.active_role_name = 'Администратор'

    const adminWrapper = mount(AppsCatalogPrototype, {
      props: { initialTab: 'integrations' },
      global: { plugins: [pinia, vaporInteropPlugin] },
    })
    await nextTick()
    expect(adminWrapper.find('[data-testid="apps-non-admin-notice"]').exists()).toBe(false)
    expect(adminWrapper.find('[data-testid="apps-role-badge"]').text()).toContain('Администратор')
    expect(fetchSpy).toHaveBeenCalledTimes(0)
    adminWrapper.unmount()
  })

  it('mounts all three thin route pages on the right tab with 0 fetch calls', async () => {
    const catalog = mount(AppsCatalogPage, { global: { plugins: [vaporInteropPlugin] } })
    await nextTick()
    expect(catalog.find('[data-testid="apps-tab-catalog"]').attributes('aria-selected')).toBe('true')
    expect(catalog.find('[data-testid="apps-prototype-banner"]').text()).toContain(
      APPS_PROTOTYPE_MARKER_LABEL,
    )
    catalog.unmount()

    const connected = mount(AppsConnectedPage, { global: { plugins: [vaporInteropPlugin] } })
    await nextTick()
    expect(connected.find('[data-testid="apps-tab-connected"]').attributes('aria-selected')).toBe('true')
    connected.unmount()

    const integrations = mount(AdminIntegrationsPage, { global: { plugins: [vaporInteropPlugin] } })
    await nextTick()
    expect(integrations.find('[data-testid="apps-tab-integrations"]').attributes('aria-selected')).toBe('true')
    integrations.unmount()

    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })
})
