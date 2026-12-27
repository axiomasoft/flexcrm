import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { nextTick, reactive } from 'vue'
import ConnectionSettingsPanel, {
  CONNECTION_STATUS_FORBIDDEN_SECRET_KEYS,
  CONNECTION_STATUS_PLACEMENT_CODE,
  clearConnectionSettingsPanelState,
  findForbiddenSecretKey,
  formatConnectionWarning,
  sanitizeConnectionDeepLink,
  sanitizeConnectionReturnParent,
  type ConnectionStatusGateState,
  type ConnectionStatusPayload,
  type ConnectionStatusReadPort,
} from '~/features/aifina/ConnectionSettingsPanel.vue'
import { useSessionStore } from '~/stores/session.store'

/**
 * C69c DOM/state regression tests for `ConnectionSettingsPanel.vue` (`Z309`, `Z311`).
 * Explicit stub notice: `ConnectionStatusReadPort` responses simulating `C69b`
 * (`connection.status.v1`, `GET /federated/v1/connection/status`) are test stubs
 * for isolated frontend verification.
 */

const ACCOUNT_U = '0195a000-0000-7000-8000-000000000001'
const COMPANY_A = '0195a000-0000-7000-8000-000000000010'
const COMPANY_B = '0195a000-0000-7000-8000-000000000020'
const INSTALL_ID = 'inst_01J00000000000000000000001'
const ORG_A = 'org_01J00000000000000000000001'
const ORG_B = 'org_01J00000000000000000000002'
const ROLE_ADMIN = 'crm.settings_admin'
const ROLE_VIEWER = 'crm.employee'

function setupSession(companyId = COMPANY_A, roleId = ROLE_ADMIN, policyEpoch = 7) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.identity = {
    id: '0195a000-0000-7000-8000-000000000555',
    email: 'admin@example.invalid',
    fullName: 'Settings Admin',
    avatarUrl: null,
    locale: 'ru-RU',
    timezone: 'Europe/Moscow',
  }
  session.activeAccountId = ACCOUNT_U
  session.activeCompanyId = companyId
  session.activeRoleId = roleId
  session.policyEpoch = policyEpoch
  session.sessionEpoch = 1
  session.contextEpoch = 1
  session.hydrated = true
  return { pinia, session }
}

function makeGate(overrides: Partial<ConnectionStatusGateState> = {}): ConnectionStatusGateState {
  return {
    featureEnabled: true,
    placementEnabled: true,
    hasAppSeat: true,
    hasCapability: true,
    permissionsVersion: 'rv_7',
    f1ReadOnlyProfile: false,
    adapterVersion: 'v1',
    manifestSchemaVersion: '2.0',
    uiSchemaVersion: 'aifina.ui/v2',
    transportVersion: 'v1',
    ...overrides,
  }
}

function makePayload(overrides: Partial<ConnectionStatusPayload> = {}): ConnectionStatusPayload {
  return {
    contract_version: 'connection.status.v1',
    kind: 'connection_status',
    placement_code: 'aifina_settings_panel',
    required_capability: 'aifina.settings.manage',
    permissions_version: 'rv_7',
    policy_epoch: 7,
    overall_status: 'healthy',
    warnings: [],
    recovery_action: 'none',
    return_parent: '/settings',
    pair: {
      company_id: COMPANY_A,
      installation_id: INSTALL_ID,
      org_id: ORG_A,
      environment: 'cloud',
      mapping_version: 'm3',
      mapping_confirmed: true,
      assignment_epoch: 4,
      binding_count: 1,
      owner_decision_confirmed: true,
      owner_contact: 'owner-ops@example.invalid',
    },
    seat: {
      status: 'active',
      app_slot: 'app:accounting',
      seat_epoch: 3,
      pool_id: 'pool_acc_1',
      owner_matches: true,
      consistent: true,
      active_count: 1,
      expires_at: '2027-01-31T23:59:59Z',
    },
    api: {
      status: 'reachable',
      reachable: true,
      fresh: true,
      observed_at: '2026-12-27T11:30:00Z',
      age_seconds: 12,
      mapping_version: 'm3',
      org_id: ORG_A,
      installation_id: INSTALL_ID,
      assignment_epoch: 4,
      last_reconciliation_position: 12,
      error_code: null,
    },
    reconciliation: {
      status: 'matched',
      local_cursor_seq: 12,
      api_last_position: 12,
      position_in_sync: true,
      last_executed_at: '2026-12-27T11:29:50Z',
      diff_gross_minor: 0,
    },
    intents: {
      total_checked: 1,
      has_unfinished_intent: false,
      unfinished_count: 0,
      has_unknown_o4: false,
      unknown_o4_count: 0,
      items: [],
    },
    read_only: true,
    allows_rebind: false,
    grants_transfer_rights: false,
    existing_pair_preserved: true,
    fallback_used: false,
    effects_created: 0,
    ...overrides,
  }
}

function makeUnavailableUnknownO4Payload(): ConnectionStatusPayload {
  return makePayload({
    overall_status: 'unavailable',
    warnings: ['api_unavailable', 'unfinished_sync_intent', 'unknown_o4_outcome'],
    recovery_action: 'verify_o4_and_retry_diagnostics',
    api: {
      status: 'unavailable',
      reachable: false,
      fresh: false,
      observed_at: '2026-12-27T11:00:00Z',
      age_seconds: null,
      mapping_version: null,
      org_id: null,
      installation_id: null,
      assignment_epoch: null,
      last_reconciliation_position: null,
      error_code: 'api_unreachable',
    },
    reconciliation: {
      status: 'matched',
      local_cursor_seq: 11,
      api_last_position: null,
      position_in_sync: null,
      last_executed_at: '2026-12-27T10:55:00Z',
      diff_gross_minor: 0,
    },
    intents: {
      total_checked: 2,
      has_unfinished_intent: true,
      unfinished_count: 1,
      has_unknown_o4: true,
      unknown_o4_count: 1,
      items: [
        {
          operation_id: 'op_o4_unknown_1',
          delivery_state: 'uncertain',
          cursor_seq: 12,
          attempt_count: 2,
          q4_verified: false,
          last_error_code: 'network_timeout',
          updated_at: '2026-12-27T11:10:00Z',
        },
      ],
    },
  })
}

afterEach(() => {
  clearConnectionSettingsPanelState()
  vi.restoreAllMocks()
})

describe('ConnectionSettingsPanel (C69c · Z309 / Z311)', () => {
  it('Z309: displays confirmed pair, seat, API status, reconciliation, unknown o4 warning, denies rebind/org-change, and recovers after q4', async () => {
    const { pinia } = setupSession()
    let currentPayload = makeUnavailableUnknownO4Payload()
    const onVerifyOutcome = vi.fn()
    const readConnectionStatus = vi.fn(async () => currentPayload)
    const readPort: ConnectionStatusReadPort = { readConnectionStatus }

    const gate = reactive(makeGate())
    const wrapper = mount(ConnectionSettingsPanel, {
      global: { plugins: [pinia] },
      props: {
        placementGate: gate,
        readPort,
        onVerifyOutcome,
      },
    })
    await flushPromises()

    expect(wrapper.get('[data-testid="connection-settings-panel"]').attributes('data-allows-rebind')).toBe('false')
    expect(wrapper.get('[data-testid="connection-settings-panel"]').attributes('data-grants-transfer-rights')).toBe('false')
    expect(wrapper.get('[data-testid="connection-settings-panel"]').attributes('data-effects-created')).toBe('0')
    expect(wrapper.get('[data-testid="conn-pair-card"]').text()).toContain(ORG_A)
    expect(wrapper.get('[data-testid="conn-pair-card"]').text()).toContain('m3')
    expect(wrapper.get('[data-testid="conn-seat-card"]').text()).toContain('app:accounting')
    expect(wrapper.get('[data-testid="conn-api-card"]').text()).toContain('Недоступен')
    expect(wrapper.get('[data-testid="conn-reconciliation-card"]').text()).toContain('11')
    expect(wrapper.find('[data-testid="conn-warning-api_unavailable"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="conn-warning-unknown_o4_outcome"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="conn-intent-item-op_o4_unknown_1"]').exists()).toBe(true)

    // No rebind / change-org button exists anywhere in the panel DOM.
    const buttonsText = wrapper.findAll('button').map(b => b.text().toLowerCase()).join(' ')
    expect(buttonsText).not.toContain('перепривяз')
    expect(buttonsText).not.toContain('сменить организацию')

    // User triggers authorized q4 outcome verification.
    await wrapper.get('[data-testid="conn-verify-outcome-btn"]').trigger('click')
    expect(onVerifyOutcome).toHaveBeenCalledTimes(1)
    expect(onVerifyOutcome).toHaveBeenCalledWith(expect.objectContaining({
      companyId: COMPANY_A,
      installationId: INSTALL_ID,
      orgId: ORG_A,
      mappingVersion: 'm3',
      operationIds: ['op_o4_unknown_1'],
      hasUnknownO4: true,
      permissionsVersion: 'rv_7',
      returnParent: '/settings',
    }))

    // Attempt to change org via prop is rejected fail-closed with 403 and 0 effects.
    const callsBeforeRebind = readConnectionStatus.mock.calls.length
    await wrapper.setProps({ targetOrgId: ORG_B })
    await flushPromises()
    expect(wrapper.get('[data-testid="connection-settings-panel"]').attributes('data-view-state')).toBe('denied')
    expect(wrapper.get('[data-testid="conn-denied"]').attributes('data-error-code')).toBe('aifina.connection_rebind_forbidden')
    expect(wrapper.get('[data-testid="conn-denied"]').attributes('data-http-status')).toBe('403')
    expect(wrapper.find('[data-testid="conn-details"]').exists()).toBe(false)
    expect(readConnectionStatus.mock.calls.length).toBe(callsBeforeRebind)

    // After restoring link and confirming q4, refreshing returns healthy with 0 effects.
    currentPayload = makePayload({ overall_status: 'healthy', warnings: [] })
    await wrapper.setProps({ targetOrgId: null })
    await flushPromises()
    expect(wrapper.get('[data-testid="connection-settings-panel"]').attributes('data-view-state')).toBe('ready')
    expect(wrapper.get('[data-testid="connection-settings-panel"]').attributes('data-overall-status')).toBe('healthy')
    expect(wrapper.find('[data-testid="conn-warnings"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="conn-intents-section"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="conn-api-card"]').text()).toContain('Доступен')
  })

  it('Z309: denies requestedAction=rebind even with aifina.settings.manage and preserves read-only invariants', async () => {
    const { pinia } = setupSession()
    const readConnectionStatus = vi.fn(async () => makePayload())
    const wrapper = mount(ConnectionSettingsPanel, {
      global: { plugins: [pinia] },
      props: {
        placementGate: makeGate(),
        readPort: { readConnectionStatus },
        requestedAction: 'rebind',
      },
    })
    await flushPromises()

    expect(wrapper.get('[data-testid="conn-denied"]').attributes('data-error-code')).toBe('aifina.connection_rebind_forbidden')
    expect(wrapper.get('[data-testid="conn-denied"]').attributes('data-http-status')).toBe('403')
    expect(wrapper.get('[data-testid="conn-denied-meta"]').text()).toContain('Версия прав: rv_7')
    expect(wrapper.get('[data-testid="conn-denied-meta"]').text()).toContain('Эффектов: 0')
    expect(readConnectionStatus).not.toHaveBeenCalled()
  })

  it('Z309: persists unknown o4 warning and focus target outside destroyed component until admission matches, purges on revoke', async () => {
    const { pinia, session } = setupSession()
    let fail503 = false
    const readPort: ConnectionStatusReadPort = {
      readConnectionStatus: vi.fn(async () => {
        if (fail503) {
          throw Object.assign(new Error('Upstream timeout'), { status: 503, errorCode: 'aifina.api_unavailable' })
        }
        return makeUnavailableUnknownO4Payload()
      }),
    }

    const mountPanel = (gate: ConnectionStatusGateState) => mount(ConnectionSettingsPanel, {
      global: { plugins: [pinia] },
      attachTo: document.body,
      props: { placementGate: gate, readPort },
    })

    const gate = reactive(makeGate())
    const first = mountPanel(gate)
    await flushPromises()
    await first.get('[data-testid="conn-verify-outcome-btn"]').trigger('click')

    // Simulate resize / panel unmount + remount with same admission: focus returns to verify button.
    first.unmount()
    const second = mountPanel(gate)
    await flushPromises()
    await nextTick()
    expect(second.find('[data-testid="conn-intent-item-op_o4_unknown_1"]').exists()).toBe(true)
    expect(document.activeElement).toBe(second.get('[data-testid="conn-verify-outcome-btn"]').element)

    // 503 after entry hides live pair details while preserving pending o4 warning for the admitted session.
    fail503 = true
    await second.get('[data-testid="conn-refresh-btn"]').trigger('click')
    await flushPromises()
    expect(second.get('[data-testid="conn-unavailable"]').attributes('data-http-status')).toBe('503')
    expect(second.find('[data-testid="conn-details"]').exists()).toBe(false)
    expect(second.find('[data-testid="conn-persisted-o4-warning"]').exists()).toBe(true)

    // Revoking role purges persisted warning and hides everything.
    session.activeRoleId = ROLE_VIEWER
    session.policyEpoch = 8
    gate.hasCapability = false
    gate.permissionsVersion = 'rv_8'
    await flushPromises()
    expect(second.get('[data-testid="connection-settings-panel"]').attributes('data-view-state')).toBe('denied')
    expect(second.find('[data-testid="conn-persisted-o4-warning"]').exists()).toBe(false)
    expect(second.find('[data-testid="conn-details"]').exists()).toBe(false)
    second.unmount()
  })

  it('rejects secret keys in payload and mismatched pair/API responses fail-closed', async () => {
    const { pinia } = setupSession()
    const leaky = makePayload() as unknown as Record<string, unknown>
    const withSecret = { ...leaky, api: { ...(leaky.api as object), access_token: 'redacted-secret' } } as unknown as ConnectionStatusPayload
    expect(findForbiddenSecretKey(withSecret)).toBe('access_token')

    let nextResponse: ConnectionStatusPayload = withSecret
    const readPort: ConnectionStatusReadPort = {
      readConnectionStatus: vi.fn(async () => nextResponse),
    }

    const wrapper = mount(ConnectionSettingsPanel, {
      global: { plugins: [pinia] },
      props: { placementGate: makeGate(), readPort },
    })
    await flushPromises()
    expect(wrapper.get('[data-testid="conn-error"]').attributes('data-error-code')).toBe('aifina.connection_status_payload_unsafe')
    expect(wrapper.get('[data-testid="conn-error"]').attributes('data-http-status')).toBe('422')
    expect(wrapper.find('[data-testid="conn-details"]').exists()).toBe(false)

    // Mismatched API org_id -> 409 conflict without leaking details.
    nextResponse = makePayload({
      api: {
        status: 'reachable',
        reachable: true,
        fresh: true,
        observed_at: '2026-12-27T11:30:00Z',
        age_seconds: 5,
        mapping_version: 'm3',
        org_id: ORG_B,
        installation_id: INSTALL_ID,
        assignment_epoch: 4,
        last_reconciliation_position: 12,
        error_code: null,
      },
    })
    await wrapper.get('[data-testid="conn-retry-btn"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-testid="conn-conflict"]').attributes('data-error-code')).toBe('aifina.connection_pair_mismatch')
    expect(wrapper.get('[data-testid="conn-conflict"]').attributes('data-http-status')).toBe('409')
    expect(wrapper.find('[data-testid="conn-details"]').exists()).toBe(false)

    // DEV-C74-02: unified requisite and credential keys must all be rejected with HTTP 422.
    for (const key of ['inn', 'kpp', 'ogrn', 'iban', 'bik', 'account_number', 'accountnumber', 'grant_bearer', 'bearer', 'privatekey']) {
      expect(CONNECTION_STATUS_FORBIDDEN_SECRET_KEYS.has(key)).toBe(true)
      expect(findForbiddenSecretKey({ nested: { [key]: 'redacted' } })).toBe(key)
    }

    const withRequisite = { ...leaky, api: { ...(leaky.api as object), inn: '7701234567' } } as unknown as ConnectionStatusPayload
    const requisiteWrapper = mount(ConnectionSettingsPanel, {
      global: { plugins: [pinia] },
      props: {
        placementGate: makeGate(),
        readPort: { readConnectionStatus: vi.fn(async () => withRequisite) },
      },
    })
    await flushPromises()
    expect(requisiteWrapper.get('[data-testid="conn-error"]').attributes('data-error-code')).toBe('aifina.connection_status_payload_unsafe')
    expect(requisiteWrapper.get('[data-testid="conn-error"]').attributes('data-http-status')).toBe('422')
    expect(requisiteWrapper.find('[data-testid="conn-details"]').exists()).toBe(false)
    requisiteWrapper.unmount()

    // DEV-C74-01: upstream warning aliases render identically to canonical FlexCRM codes.
    expect(formatConnectionWarning('unfinished_intent_o4_unknown')).toBe(formatConnectionWarning('unknown_o4_outcome'))
    expect(formatConnectionWarning('unfinished_intent_present')).toBe(formatConnectionWarning('unfinished_sync_intent'))
  })

  it('handles 409 ambiguous pair with owner contact and 403/503 before entry', async () => {
    const { pinia } = setupSession()
    const readPort409: ConnectionStatusReadPort = {
      readConnectionStatus: vi.fn(async () => {
        throw Object.assign(new Error('Two pair bindings found'), {
          status: 409,
          errorCode: 'aifina.connection_pair_ambiguous',
          context: {
            permissions_version: 'rv_7',
            owner_contact: 'owner-ops@example.invalid',
            existing_pair_preserved: true,
          },
        })
      }),
    }
    const w409 = mount(ConnectionSettingsPanel, {
      global: { plugins: [pinia] },
      props: { placementGate: makeGate(), readPort: readPort409 },
    })
    await flushPromises()
    expect(w409.get('[data-testid="conn-conflict"]').attributes('data-error-code')).toBe('aifina.connection_pair_ambiguous')
    expect(w409.get('[data-testid="conn-conflict-meta"]').text()).toContain('Связь сохранена: да')
    expect(w409.get('[data-testid="conn-owner-contact"]').text()).toContain('owner-ops@example.invalid')

    const readPort503: ConnectionStatusReadPort = {
      readConnectionStatus: vi.fn(async () => {
        throw Object.assign(new Error('Service unavailable'), { status: 503, errorCode: 'aifina.api_unavailable' })
      }),
    }
    const w503 = mount(ConnectionSettingsPanel, {
      global: { plugins: [pinia] },
      props: { placementGate: makeGate(), readPort: readPort503 },
    })
    await flushPromises()
    expect(w503.get('[data-testid="conn-unavailable"]').attributes('data-http-status')).toBe('503')
    expect(w503.find('[data-testid="conn-details"]').exists()).toBe(false)

    const w403 = mount(ConnectionSettingsPanel, {
      global: { plugins: [pinia] },
      props: { placementGate: makeGate({ hasCapability: false }), readPort: readPort503 },
    })
    await flushPromises()
    expect(w403.get('[data-testid="conn-denied"]').attributes('data-error-code')).toBe('aifina.connection_status_access_denied')
    expect(readPort503.readConnectionStatus).toHaveBeenCalledTimes(1)
  })

  it('Z311: discards delayed response when feature, seat, capability, company, role epoch, or placement toggle changes in flight', async () => {
    const scenarios: Array<{
      name: string
      expectedCode: string
      expectedViewState?: 'denied' | 'conflict'
      mutate: (gate: ConnectionStatusGateState, session: ReturnType<typeof useSessionStore>) => void
    }> = [
      {
        name: 'feature disabled',
        expectedCode: 'entitlements.tariff_feature_disabled',
        mutate: (gate) => { (gate as { featureEnabled: boolean }).featureEnabled = false },
      },
      {
        name: 'seat revoked',
        expectedCode: 'entitlements.app_seat_required',
        mutate: (gate) => { (gate as { hasAppSeat: boolean }).hasAppSeat = false },
      },
      {
        name: 'capability revoked',
        expectedCode: 'aifina.connection_status_access_denied',
        mutate: (gate) => { (gate as { hasCapability: boolean }).hasCapability = false },
      },
      {
        name: 'company changed',
        expectedCode: 'aifina.connection_pair_mismatch',
        expectedViewState: 'conflict',
        mutate: (_gate, session) => { session.activeCompanyId = COMPANY_B },
      },
      {
        name: 'role revoked with epoch bump',
        expectedCode: 'aifina.connection_status_access_denied',
        mutate: (gate, session) => {
          session.activeRoleId = ROLE_VIEWER
          session.policyEpoch = 8
          ;(gate as { hasCapability: boolean }).hasCapability = false
          ;(gate as { permissionsVersion: string }).permissionsVersion = 'rv_8'
        },
      },
      {
        name: 'placement disabled for active company only',
        expectedCode: 'vertical_host.placement_disabled',
        mutate: (gate) => {
          ;(gate as { disabledPlacementsByCompany: Record<string, string[]> }).disabledPlacementsByCompany = {
            [COMPANY_A]: [CONNECTION_STATUS_PLACEMENT_CODE],
            [COMPANY_B]: ['aifina_deal_postings_tab'],
          }
        },
      },
      {
        name: 'unsupported adapter version',
        expectedCode: 'vertical_host.aifina_adapter_version_unsupported',
        mutate: (gate) => { (gate as { adapterVersion: string }).adapterVersion = 'v99' },
      },
      {
        name: 'F1 read-only profile enabled',
        expectedCode: 'aifina.placement_closed_in_f1',
        mutate: (gate) => { (gate as { f1ReadOnlyProfile: boolean }).f1ReadOnlyProfile = true },
      },
    ]

    for (const scenario of scenarios) {
      const { pinia, session } = setupSession()
      let resolveDelayed!: (value: ConnectionStatusPayload) => void
      const delayedPromise = new Promise<ConnectionStatusPayload>((resolve) => {
        resolveDelayed = resolve
      })
      let firstSignal: AbortSignal | null = null
      const readPort: ConnectionStatusReadPort = {
        readConnectionStatus: vi.fn((_req, signal) => {
          if (!firstSignal) firstSignal = signal
          if (signal.aborted) {
            return Promise.reject(Object.assign(new Error('aborted'), { name: 'AbortError' }))
          }
          return delayedPromise
        }),
      }
      const gate = reactive(makeGate())
      const wrapper = mount(ConnectionSettingsPanel, {
        global: { plugins: [pinia] },
        props: { placementGate: gate, readPort },
      })
      await nextTick()

      // Change admission while request is still in flight.
      scenario.mutate(gate, session)
      await nextTick()

      // Deliver late response after revocation / scope change.
      resolveDelayed(makePayload())
      await flushPromises()

      expect(firstSignal?.aborted, scenario.name).toBe(true)
      expect(wrapper.get('[data-testid="connection-settings-panel"]').attributes('data-details-hidden'), scenario.name).toBe('true')
      expect(wrapper.find('[data-testid="conn-details"]').exists(), scenario.name).toBe(false)
      expect(wrapper.text(), scenario.name).not.toContain(INSTALL_ID)
      const expectedState = scenario.expectedViewState ?? 'denied'
      expect(wrapper.get('[data-testid="connection-settings-panel"]').attributes('data-view-state'), scenario.name).toBe(expectedState)
      expect(wrapper.get(`[data-testid="conn-${expectedState}"]`).attributes('data-error-code'), scenario.name).toBe(scenario.expectedCode)
      wrapper.unmount()
    }
  })

  it('Z311: sanitizes deep links, returnParent, handles Back/refresh, and hides on protectedViewHidden', async () => {
    expect(sanitizeConnectionDeepLink('/settings/accounting?company=' + COMPANY_A, COMPANY_A).allowed).toBe(true)
    expect(sanitizeConnectionDeepLink('/settings/accounting?company=' + COMPANY_B, COMPANY_A).allowed).toBe(false)
    expect(sanitizeConnectionDeepLink('/settings/accounting?token=abc', COMPANY_A).allowed).toBe(false)
    expect(sanitizeConnectionDeepLink('/settings/accounting?targetOrgId=' + ORG_B, COMPANY_A).errorCode).toBe('aifina.connection_rebind_forbidden')
    expect(sanitizeConnectionDeepLink('/settings/accounting?action=rebind', COMPANY_A).errorCode).toBe('aifina.connection_rebind_forbidden')
    expect(sanitizeConnectionDeepLink('https://evil.example/settings', COMPANY_A).allowed).toBe(false)
    expect(sanitizeConnectionReturnParent('https://evil.example/settings')).toBe('/settings')
    expect(sanitizeConnectionReturnParent('/settings?token=leak')).toBe('/settings')
    expect(sanitizeConnectionReturnParent('/settings/modules')).toBe('/settings/modules')

    const { pinia, session } = setupSession()
    const onReturnToSettings = vi.fn()
    const readPort: ConnectionStatusReadPort = {
      readConnectionStatus: vi.fn(async () => makePayload()),
    }
    const wrapper = mount(ConnectionSettingsPanel, {
      global: { plugins: [pinia] },
      props: {
        placementGate: makeGate({
          disabledPlacementsByCompany: {
            [COMPANY_B]: [CONNECTION_STATUS_PLACEMENT_CODE],
          },
        }),
        readPort,
        onReturnToSettings,
      },
    })
    await flushPromises()
    expect(wrapper.find('[data-testid="conn-details"]').exists()).toBe(true)

    // Back button returns to safe parent `/settings`.
    await wrapper.get('[data-testid="conn-return-settings-btn"]').trigger('click')
    expect(onReturnToSettings).toHaveBeenCalledWith('/settings', null)

    // protectedViewHidden immediately wipes DOM details.
    session.protectedViewHidden = true
    await flushPromises()
    expect(wrapper.get('[data-testid="connection-settings-panel"]').attributes('data-view-state')).toBe('denied')
    expect(wrapper.find('[data-testid="conn-details"]').exists()).toBe(false)

    // Disabling another placement does NOT affect `aifina_settings_panel`.
    session.protectedViewHidden = false
    await wrapper.setProps({
      placementGate: makeGate({
        disabledPlacementsByCompany: {
          [COMPANY_A]: ['aifina_company_balance_widget', 'aifina_company_reconciliation_tab', 'aifina_ks2_accounting_tab'],
        },
      }),
    })
    await flushPromises()
    expect(wrapper.get('[data-testid="connection-settings-panel"]').attributes('data-view-state')).toBe('ready')
    expect(wrapper.find('[data-testid="conn-details"]').exists()).toBe(true)
  })
})
