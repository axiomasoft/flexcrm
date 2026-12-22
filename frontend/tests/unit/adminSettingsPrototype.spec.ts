import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick } from 'vue'
import { RouterView, createMemoryHistory, createRouter } from 'vue-router'
import {
  AdminSettingsPrototype,
  INITIAL_AUDIT_ENTRIES,
  INITIAL_SETTING_FIELDS,
  PROTOTYPE_SETTINGS_BANNER,
  REDACTED_FIELD_LABEL,
  SETTING_GROUPS,
  buildSettingConsequences,
  filterAuditEntries,
  filterSettingGroups,
  isSensitiveFieldKey,
  sanitizeAuditChange,
  sanitizeAuditValue,
} from '~/features/admin-settings'

describe('UI-63 adminSettingsData pure helpers', () => {
  it('always redacts sensitive fields and keys', () => {
    expect(isSensitiveFieldKey('sso_client_secret')).toBe(true)
    expect(isSensitiveFieldKey('webhook_signing_secret')).toBe(true)
    expect(isSensitiveFieldKey('api_key_hash')).toBe(true)
    expect(isSensitiveFieldKey('timezone')).toBe(false)

    expect(sanitizeAuditValue('sso_client_secret', 'super-secret-123')).toBe(
      REDACTED_FIELD_LABEL,
    )
    expect(sanitizeAuditValue('custom_field', 'raw-val', true)).toBe(
      REDACTED_FIELD_LABEL,
    )
    expect(
      sanitizeAuditChange({
        fieldKey: 'webhook_signing_secret',
        label: 'Секрет подписи',
        before: 'old-secret',
        after: 'new-secret',
      }),
    ).toEqual({
      fieldKey: 'webhook_signing_secret',
      label: 'Секрет подписи',
      before: REDACTED_FIELD_LABEL,
      after: REDACTED_FIELD_LABEL,
      sensitive: true,
    })
  })

  it('builds timezone consequences covering notifications, deadlines and daily reports', () => {
    const items = buildSettingConsequences('timezone', 'Europe/Moscow', 'Asia/Novosibirsk')
    expect(items.length).toBeGreaterThanOrEqual(3)
    const combined = items.map((item) => `${item.area} ${item.message}`).join(' ')
    expect(combined).toContain('Уведомления')
    expect(combined).toContain('SLA')
    expect(combined).toContain('Отчётные сутки')
    expect(buildSettingConsequences('timezone', 'Europe/Moscow', 'Europe/Moscow')).toEqual([])
  })

  it('filters setting groups by search and hides restricted security group for managers', () => {
    const adminGroups = filterSettingGroups(
      SETTING_GROUPS,
      INITIAL_SETTING_FIELDS,
      '',
      true,
    )
    expect(adminGroups.find((g) => g.group.id === 'security')?.restricted).toBe(false)

    const managerGroups = filterSettingGroups(
      SETTING_GROUPS,
      INITIAL_SETTING_FIELDS,
      '',
      false,
    )
    const security = managerGroups.find((g) => g.group.id === 'security')
    expect(security?.restricted).toBe(true)
    expect(security?.fields).toEqual([])

    const searchTimezone = filterSettingGroups(
      SETTING_GROUPS,
      INITIAL_SETTING_FIELDS,
      'часовой пояс',
      true,
    )
    expect(searchTimezone).toHaveLength(1)
    expect(searchTimezone[0]?.group.id).toBe('locale')
    expect(searchTimezone[0]?.fields.map((f) => f.key)).toEqual(['timezone'])
  })

  it('filters audit entries by date, actor, object type, result and query', () => {
    const byDenied = filterAuditEntries(INITIAL_AUDIT_ENTRIES, {
      query: '',
      dateFrom: '',
      dateTo: '',
      actor: '',
      objectType: '',
      result: 'denied',
    })
    expect(byDenied).toHaveLength(1)
    expect(byDenied[0]?.actorName).toBe('Дмитрий Орлов')

    const byDateAndObject = filterAuditEntries(INITIAL_AUDIT_ENTRIES, {
      query: '',
      dateFrom: '2026-12-18',
      dateTo: '2026-12-22',
      actor: 'Елена Соколова',
      objectType: 'locale',
      result: 'success',
    })
    expect(byDateAndObject).toHaveLength(1)
    expect(byDateAndObject[0]?.id).toBe('aud-1004')
  })
})

describe('UI-63 AdminSettingsPrototype component', () => {
  let fetchSpy: ReturnType<typeof vi.spyOn>

  beforeEach(() => {
    fetchSpy = vi.spyOn(globalThis, 'fetch').mockImplementation(() => {
      throw new Error('fetch must not be called by UI-63 mockup')
    })
  })

  afterEach(() => {
    fetchSpy.mockRestore()
  })

  it('renders explicit mockup banner and performs 0 fetch calls on mount and navigation', async () => {
    const wrapper = mount(AdminSettingsPrototype)
    expect(wrapper.find('[data-testid="prototype-banner"]').text()).toContain(
      PROTOTYPE_SETTINGS_BANNER,
    )
    expect(wrapper.find('[data-testid="settings-view"]').exists()).toBe(true)

    await wrapper.find('[data-testid="settings-group-locale"]').trigger('click')
    await wrapper.find('[data-testid="settings-group-security"]').trigger('click')
    await wrapper.find('[data-testid="tab-audit"]').trigger('click')
    await nextTick()

    expect(wrapper.find('[data-testid="audit-view"]').exists()).toBe(true)
    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })

  it('previews timezone consequences, saves locally and appends an audit entry with before/after, author and timestamp', async () => {
    const wrapper = mount(AdminSettingsPrototype)

    await wrapper.find('[data-testid="settings-group-locale"]').trigger('click')
    await nextTick()

    const tzSelect = wrapper.find('[data-testid="setting-input-timezone"]')
    await tzSelect.setValue('Asia/Novosibirsk')
    await nextTick()

    const preview = wrapper.find('[data-testid="changes-preview-panel"]')
    expect(preview.exists()).toBe(true)
    expect(preview.text()).toContain('Москва (UTC+03:00)')
    expect(preview.text()).toContain('Новосибирск (UTC+07:00)')
    expect(wrapper.find('[data-testid="consequences-preview"]').text()).toContain(
      'Уведомления и дайджесты',
    )

    await wrapper.find('[data-testid="save-settings-btn"]').trigger('click')
    await nextTick()

    expect(wrapper.find('[data-testid="settings-saved-notice"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="changes-preview-panel"]').exists()).toBe(false)

    await wrapper.find('[data-testid="open-saved-audit-btn"]').trigger('click')
    await nextTick()

    expect(wrapper.find('[data-testid="audit-view"]').exists()).toBe(true)
    const diffPanel = wrapper.find('[data-testid="audit-detail-panel"]')
    expect(diffPanel.text()).toContain('Часовой пояс компании')
    expect(diffPanel.text()).toContain('Москва (UTC+03:00)')
    expect(diffPanel.text()).toContain('Новосибирск (UTC+07:00)')
    expect(diffPanel.text()).toContain('Елена Соколова')
    expect(diffPanel.text()).toMatch(/\d{2}\.\d{2}\.\d{4} \d{2}:\d{2} UTC/)
    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })

  it('protects unsaved changes on tab switch, role switch and mobile back', async () => {
    const wrapper = mount(AdminSettingsPrototype)

    await wrapper.find('[data-testid="settings-group-profile"]').trigger('click')
    await wrapper.find('[data-testid="setting-input-company_display_name"]').setValue(
      'ООО «Новое имя»',
    )
    await nextTick()

    // Try switching to audit tab -> guarded
    await wrapper.find('[data-testid="tab-audit"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="unsaved-guard-banner"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="settings-view"]').exists()).toBe(true)

    // Stay keeps unsaved value
    await wrapper.find('[data-testid="unsaved-stay-btn"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="unsaved-guard-banner"]').exists()).toBe(false)
    expect(
      (
        wrapper.find('[data-testid="setting-input-company_display_name"]')
          .element as HTMLInputElement
      ).value,
    ).toBe('ООО «Новое имя»')

    // Try role switch -> guarded, then discard and continue
    await wrapper.find('[data-testid="role-switch-manager"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="unsaved-guard-banner"]').exists()).toBe(true)
    await wrapper.find('[data-testid="unsaved-discard-btn"]').trigger('click')
    await nextTick()

    expect(wrapper.find('[data-testid="settings-readonly-notice"]').exists()).toBe(true)
    expect(
      (
        wrapper.find('[data-testid="setting-input-company_display_name"]')
          .element as HTMLInputElement
      ).value,
    ).toBe('ООО «Северный Вектор»')
    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })

  it('protects unsaved changes on route leave when router is present', async () => {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/admin/settings', component: AdminSettingsPrototype },
        { path: '/admin/access', component: { render: () => h('div', 'access') } },
      ],
    })
    await router.push('/admin/settings')
    await router.isReady()

    const wrapper = mount(
      { render: () => h(RouterView) },
      { global: { plugins: [router] } },
    )
    await nextTick()

    await wrapper.find('[data-testid="setting-input-support_email"]').setValue(
      'changed@vector.demo.test',
    )
    await nextTick()

    await router.push('/admin/access')
    await nextTick()

    expect(router.currentRoute.value.path).toBe('/admin/settings')
    expect(wrapper.find('[data-testid="unsaved-guard-banner"]').exists()).toBe(true)

    await wrapper.find('[data-testid="unsaved-discard-btn"]').trigger('click')
    await nextTick()
    await new Promise((resolve) => setTimeout(resolve, 0))
    expect(router.currentRoute.value.path).toBe('/admin/access')
    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })

  it('masks closed secret fields in both settings and audit details for admin', async () => {
    const wrapper = mount(AdminSettingsPrototype)

    await wrapper.find('[data-testid="settings-group-security"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="secret-mask-sso_client_secret"]').text()).toContain(
      REDACTED_FIELD_LABEL,
    )
    expect(wrapper.find('[data-testid="secret-mask-webhook_signing_secret"]').text()).toContain(
      REDACTED_FIELD_LABEL,
    )

    await wrapper.find('[data-testid="tab-audit"]').trigger('click')
    await nextTick()
    // aud-1006 is the newest seeded entry and contains webhook_signing_secret
    const diff = wrapper.find('[data-testid="audit-diff-webhook_signing_secret"]')
    expect(diff.exists()).toBe(true)
    expect(diff.text()).toContain(REDACTED_FIELD_LABEL)
    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })

  it('filters audit entries and supports empty state reset', async () => {
    const wrapper = mount(AdminSettingsPrototype, {
      props: { initialView: 'audit' },
    })

    expect(wrapper.findAll('[data-testid^="audit-entry-"]').length).toBe(
      INITIAL_AUDIT_ENTRIES.length,
    )

    await wrapper.find('[data-testid="audit-filter-result"]').setValue('denied')
    await nextTick()
    const deniedEntries = wrapper.findAll('[data-testid^="audit-entry-"]')
    expect(deniedEntries).toHaveLength(1)
    expect(deniedEntries[0]?.text()).toContain('Дмитрий Орлов')

    await wrapper.find('[data-testid="audit-filter-query"]').setValue('несуществующий-запрос')
    await nextTick()
    expect(wrapper.find('[data-testid="audit-empty-state"]').exists()).toBe(true)

    await wrapper.find('[data-testid="audit-reset-filters"]').trigger('click')
    await nextTick()
    expect(wrapper.findAll('[data-testid^="audit-entry-"]').length).toBe(
      INITIAL_AUDIT_ENTRIES.length,
    )
    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })

  it('differentiates admin vs manager: read-only settings and forbidden audit view', async () => {
    const wrapper = mount(AdminSettingsPrototype, {
      props: { initialRole: 'manager' },
    })

    expect(wrapper.find('[data-testid="settings-readonly-notice"]').exists()).toBe(true)
    expect(
      (
        wrapper.find('[data-testid="setting-input-company_display_name"]')
          .element as HTMLInputElement
      ).disabled,
    ).toBe(true)
    expect(
      (wrapper.find('[data-testid="save-settings-btn"]').element as HTMLButtonElement).disabled,
    ).toBe(true)

    await wrapper.find('[data-testid="settings-group-security"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="security-group-forbidden"]').exists()).toBe(true)

    await wrapper.find('[data-testid="tab-audit"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="audit-forbidden-state"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="audit-list"]').exists()).toBe(false)
    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })

  it('supports mobile group back navigation and settings search', async () => {
    const wrapper = mount(AdminSettingsPrototype)

    await wrapper.find('[data-testid="settings-group-locale"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="settings-view"]').classes()).toContain(
      'is-mobile-detail',
    )

    await wrapper.find('[data-testid="mobile-back-to-groups"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="settings-view"]').classes()).not.toContain(
      'is-mobile-detail',
    )

    await wrapper.find('[data-testid="settings-search-input"]').setValue('несуществующая')
    await nextTick()
    expect(wrapper.find('[data-testid="settings-search-empty"]').exists()).toBe(true)
    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })
})
