import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { nextTick, reactive } from 'vue'
import CompanyReconciliationTab, {
  RECONCILIATION_NO_COUNTERPARTY_MESSAGE,
  RECONCILIATION_PLACEMENT_CODE,
  clearCompanyReconciliationState,
  sanitizeReconciliationBasisRoute,
  sanitizeReconciliationDeepLink,
  type ReconciliationComparisonPayload,
  type ReconciliationGateState,
  type ReconciliationReadPort,
} from '~/features/aifina/CompanyReconciliationTab.vue'
import { useSessionStore } from '~/stores/session.store'

/**
 * C67d DOM/state regression tests for `CompanyReconciliationTab.vue` (`Z307`, `Z311`).
 * Explicit stub notice: `ReconciliationReadPort` responses simulating `C67b`/`C67c`
 * (`reconciliation.comparison.v1`) are test stubs for isolated frontend verification.
 */

const ACCOUNT_U = '0195a000-0000-7000-8000-000000000001'
const COMPANY_A = '0195a000-0000-7000-8000-000000000010'
const COMPANY_B = '0195a000-0000-7000-8000-000000000020'
const COMPANY_REF_A = `sales.company:${COMPANY_A}`
const COMPANY_REF_B = `sales.company:${COMPANY_B}`
const ROLE_ACC = 'aifina.accountant'
const ROLE_AUD = 'aifina.finance_auditor'

function setupSession(companyId = COMPANY_A, roleId = ROLE_ACC, policyEpoch = 7) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.identity = {
    id: '0195a000-0000-7000-8000-000000000555',
    email: 'acc@example.test',
    fullName: 'Accountant',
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

function makeGate(overrides: Partial<ReconciliationGateState> = {}): ReconciliationGateState {
  return {
    featureEnabled: true,
    placementEnabled: true,
    hasAppSeat: true,
    hasCapability: true,
    canManageSettings: false,
    permissionsVersion: 'rv_7',
    f1ReadOnlyProfile: false,
    ...overrides,
  }
}

function makeZ307Payload(overrides: Partial<ReconciliationComparisonPayload> = {}): ReconciliationComparisonPayload {
  return {
    contractVersion: 'reconciliation.comparison.v1',
    kind: 'comparison',
    orgId: 'org_01J00000000000000000000001',
    companyRef: COMPANY_A,
    partyId: 'pty_01J00000000000000000000001',
    contractId: 'ctr_01J00000000000000000000001',
    bookCode: 'RSBU',
    periodStart: '2026-12-01',
    periodEnd: '2026-12-31',
    timeZone: 'Europe/Moscow',
    currency: 'RUB',
    signRule: 'OUR_MINUS_COUNTERPARTY',
    comparisonStatus: 'COMPARED_WITH_DISCREPANCIES',
    requiredCapability: 'aifina.reconciliation.read',
    rightsVersion: 'rv_7',
    policyEpoch: 7,
    ourSource: {
      sourceId: 'aifina-rsbu-r12',
      owner: 'aifina-store-pg/settlement',
      sourceKind: 'aifina.settlement.rsbu',
      sourceVersion: 'r12',
      capturedAtUtc: '2026-12-16T12:00:00Z',
      verified: true,
      pinnedWatermark: 'wm_2026_12_r12',
    },
    counterpartySource: {
      sourceId: 'cp-act-501-2026-12',
      owner: 'counterparty-edo-confirmed',
      sourceKind: 'counterparty.confirmed_act_501',
      sourceVersion: 'cp_v2',
      capturedAtUtc: '2026-12-16T12:05:00Z',
      verified: true,
      pinnedWatermark: 'cp_wm_2026_12',
    },
    rows: [
      {
        rowKey: 'row-183',
        basisDocumentId: 'doc_01J9Z8K4M2N6P8Q0R2S4T6V183',
        basisNumber: '183',
        occurredOn: '2026-12-10',
        entryId: 'jrn_183',
        currency: 'RUB',
        ourAmount: { minor: '300000', currency: 'RUB' },
        counterpartyAmount: { minor: '300000', currency: 'RUB' },
        discrepancy: { minor: '0', currency: 'RUB' },
        signRule: 'OUR_MINUS_COUNTERPARTY',
        basisRoute: '/sales/invoices/doc_01J9Z8K4M2N6P8Q0R2S4T6V183',
      },
      {
        rowKey: 'row-184',
        basisDocumentId: 'doc_01J9Z8K4M2N6P8Q0R2S4T6V184',
        basisNumber: '184',
        occurredOn: '2026-12-12',
        entryId: 'jrn_184',
        currency: 'RUB',
        ourAmount: { minor: '250000', currency: 'RUB' },
        counterpartyAmount: { minor: '249999', currency: 'RUB' },
        discrepancy: { minor: '1', currency: 'RUB' },
        signRule: 'OUR_MINUS_COUNTERPARTY',
        basisRoute: '/sales/invoices/doc_01J9Z8K4M2N6P8Q0R2S4T6V184',
      },
    ],
    totals: {
      ourClosing: { minor: '550000', currency: 'RUB' },
      counterpartyClosing: { minor: '549999', currency: 'RUB' },
      totalDiscrepancy: { minor: '1', currency: 'RUB' },
    },
    displayMessage: null,
    effectsCount: 0,
    rollbackSupportedTo: 'reports.reconciliation.v1',
    ...overrides,
  }
}

function deferred<T>() {
  let resolve!: (value: T) => void
  let reject!: (reason?: unknown) => void
  const promise = new Promise<T>((res, rej) => {
    resolve = res
    reject = rej
  })
  return { promise, resolve, reject }
}

describe('C67d: CompanyReconciliationTab Z307 and Z311', () => {
  afterEach(() => {
    clearCompanyReconciliationState()
    document.body.innerHTML = ''
    vi.restoreAllMocks()
  })

  it('Z307: opens second row b by keyboard, navigates to b, restores period and focus on Back under same admission', async () => {
    const { pinia } = setupSession()
    const onOpenBasisDocument = vi.fn()
    const readPort: ReconciliationReadPort = {
      readComparison: vi.fn(async () => makeZ307Payload()),
    }

    const wrapper1 = mount(CompanyReconciliationTab, {
      attachTo: document.body,
      global: { plugins: [pinia] },
      props: {
        companyTitle: 'Компания А',
        companyRef: COMPANY_REF_A,
        placementGate: makeGate(),
        readPort,
        onOpenBasisDocument,
      },
    })
    await flushPromises()

    expect(wrapper1.get('[data-testid="recon-row-diff-184"]').text()).toContain('+0.01 RUB (1 коп.)')
    expect(wrapper1.get('[data-testid="recon-period-label"]').text()).toContain('2026-12-01 — 2026-12-31')

    // Move focus to row 183, ArrowDown to row 184 (b), press Enter to select.
    const row183 = wrapper1.get('[data-testid="recon-row-btn-183"]')
    const row184 = wrapper1.get('[data-testid="recon-row-btn-184"]')
    ;(row183.element as HTMLButtonElement).focus()
    await row183.trigger('keydown', { key: 'ArrowDown' })
    expect(document.activeElement).toBe(row184.element)
    await row184.trigger('keydown', { key: 'Enter' })

    expect(wrapper1.get('[data-testid="recon-selected-detail"]').text()).toContain('№184')
    expect(wrapper1.get('[data-testid="recon-selected-detail"]').text()).toContain('2500.00 RUB')
    expect(wrapper1.get('[data-testid="recon-selected-detail"]').text()).toContain('2499.99 RUB')

    // Open basis document b and unmount (simulating route transition).
    await wrapper1.get('[data-testid="recon-open-basis-btn"]').trigger('click')
    expect(onOpenBasisDocument).toHaveBeenCalledTimes(1)
    expect(onOpenBasisDocument.mock.calls[0]?.[1]).toBe('/sales/invoices/doc_01J9Z8K4M2N6P8Q0R2S4T6V184')
    wrapper1.unmount()

    // Return (remount) under the SAME admission -> period, selected row b, and focus restored!
    const wrapper2 = mount(CompanyReconciliationTab, {
      attachTo: document.body,
      global: { plugins: [pinia] },
      props: {
        companyTitle: 'Компания А',
        companyRef: COMPANY_REF_A,
        placementGate: makeGate(),
        readPort,
      },
    })
    await flushPromises()
    await nextTick()

    expect(wrapper2.get('[data-testid="recon-selected-detail"]').text()).toContain('№184')
    expect(document.activeElement).toBe(wrapper2.get('[data-testid="recon-row-btn-184"]').element)
    wrapper2.unmount()
  })

  it('Z307: 409 missing pair shows settings button only when canManageSettings, else contact admin; NO_COUNTERPARTY_DATA shows message without zeros', async () => {
    const { pinia } = setupSession()
    const onOpenSettings = vi.fn()
    let mode: 'pair_missing' | 'no_counterparty' | 'ready' = 'pair_missing'

    const readPort: ReconciliationReadPort = {
      readComparison: vi.fn(async () => {
        if (mode === 'pair_missing') {
          throw Object.assign(new Error('Связь сторон разорвана.'), {
            status: 409,
            errorCode: 'aifina.reconciliation_pair_link_missing',
            permissionsVersion: 'rv_7',
          })
        }
        if (mode === 'no_counterparty') {
          return makeZ307Payload({
            comparisonStatus: 'NO_COUNTERPARTY_DATA',
            counterpartySource: null,
            rows: [],
            totals: null,
            displayMessage: RECONCILIATION_NO_COUNTERPARTY_MESSAGE,
          })
        }
        return makeZ307Payload()
      }),
    }

    // Without aifina.settings.manage -> shows contact admin, hides settings button.
    const wrapperNoSettings = mount(CompanyReconciliationTab, {
      global: { plugins: [pinia] },
      props: {
        companyRef: COMPANY_REF_A,
        placementGate: makeGate({ canManageSettings: false }),
        readPort,
        onOpenSettings,
      },
    })
    await flushPromises()
    expect(wrapperNoSettings.find('[data-testid="recon-pair-missing"]').exists()).toBe(true)
    expect(wrapperNoSettings.find('[data-testid="recon-setup-pair-btn"]').exists()).toBe(false)
    expect(wrapperNoSettings.find('[data-testid="recon-contact-admin"]').exists()).toBe(true)
    expect(wrapperNoSettings.find('[data-testid="recon-results"]').exists()).toBe(false)
    expect(wrapperNoSettings.attributes('data-rows-hidden')).toBe('true')
    expect(wrapperNoSettings.attributes('data-effects-created')).toBe('0')
    wrapperNoSettings.unmount()

    // With aifina.settings.manage -> offers setup button; restoring pair and refreshing recovers rows.
    const wrapperSettings = mount(CompanyReconciliationTab, {
      global: { plugins: [pinia] },
      props: {
        companyRef: COMPANY_REF_A,
        placementGate: makeGate({ canManageSettings: true }),
        readPort,
        onOpenSettings,
      },
    })
    await flushPromises()
    await wrapperSettings.get('[data-testid="recon-setup-pair-btn"]').trigger('click')
    expect(onOpenSettings).toHaveBeenCalledTimes(1)

    mode = 'no_counterparty'
    await wrapperSettings.get('[data-testid="recon-refresh-btn"]').trigger('click')
    await flushPromises()
    expect(wrapperSettings.get('[data-testid="recon-no-counterparty"]').text()).toContain(RECONCILIATION_NO_COUNTERPARTY_MESSAGE)
    expect(wrapperSettings.find('[data-testid="recon-totals"]').exists()).toBe(false)

    mode = 'ready'
    await wrapperSettings.get('[data-testid="recon-period-select"]').setValue('2026-12')
    await flushPromises()
    expect(wrapperSettings.get('[data-testid="recon-row-diff-184"]').text()).toContain('1 коп.')
    wrapperSettings.unmount()
  })

  it('Z311: discards late response and clears period/rows on revocation (feature, seat, cap, company, role, placement, F1)', async () => {
    const cases: Array<{
      name: string
      mutate: (gate: ReconciliationGateState, session: ReturnType<typeof useSessionStore>) => void
    }> = [
      { name: 'feature_removed', mutate: (g) => { g.featureEnabled = false; g.permissionsVersion = 'rv_8' } },
      { name: 'seat_removed', mutate: (g) => { g.hasAppSeat = false; g.permissionsVersion = 'rv_8' } },
      { name: 'reconciliation_cap_revoked', mutate: (g) => { g.hasCapability = false; g.permissionsVersion = 'rv_8' } },
      { name: 'placement_disabled_for_company', mutate: (g) => { g.disabledPlacementsByCompany = { [COMPANY_A]: [RECONCILIATION_PLACEMENT_CODE] } } },
      { name: 'company_switched', mutate: (_g, s) => { s.activeCompanyId = COMPANY_B } },
      { name: 'role_revoked_epoch_bump', mutate: (g, s) => { s.activeRoleId = ROLE_AUD; s.policyEpoch = 8; g.permissionsVersion = 'rv_8'; g.hasCapability = false } },
      { name: 'f1_profile_closed', mutate: (g) => { g.f1ReadOnlyProfile = true; g.permissionsVersion = 'rv_8' } },
    ]

    for (const tc of cases) {
      const { pinia, session } = setupSession()
      const gate = reactive(makeGate())
      const pending = deferred<ReconciliationComparisonPayload>()
      let capturedSignal: AbortSignal | null = null
      const readPort: ReconciliationReadPort = {
        readComparison: vi.fn((_req, signal) => {
          capturedSignal = signal
          return pending.promise
        }),
      }

      const wrapper = mount(CompanyReconciliationTab, {
        attachTo: document.body,
        global: { plugins: [pinia] },
        props: {
          companyRef: COMPANY_REF_A,
          placementGate: gate,
          readPort,
        },
      })
      await nextTick()

      // Revoke mid-flight while upstream response is still pending.
      tc.mutate(gate, session)
      await flushPromises()

      expect(capturedSignal?.aborted, `${tc.name}: request must be aborted`).toBe(true)

      // Even if slow transport ignores abort and resolves late, nothing is displayed.
      pending.resolve(makeZ307Payload())
      await flushPromises()

      expect(wrapper.find('[data-testid="recon-denied"]').exists(), `${tc.name}: denied must show`).toBe(true)
      expect(wrapper.attributes('data-period-hidden'), `${tc.name}: period hidden`).toBe('true')
      expect(wrapper.attributes('data-rows-hidden'), `${tc.name}: rows hidden`).toBe('true')
      expect(wrapper.attributes('data-effects-created'), `${tc.name}: 0 effects`).toBe('0')
      expect(wrapper.find('[data-testid="recon-controls"]').exists(), `${tc.name}: controls hidden`).toBe(false)
      expect(wrapper.find('[data-testid="recon-results"]').exists(), `${tc.name}: results must be hidden`).toBe(false)
      wrapper.unmount()
      clearCompanyReconciliationState()
    }
  })

  it('Z311: disabling Company A placement does not affect Company B, and re-admission refreshes selected slot cleanly', async () => {
    const { pinia, session } = setupSession(COMPANY_A)
    const gateA = reactive(makeGate({
      disabledPlacementsByCompany: { [COMPANY_A]: [RECONCILIATION_PLACEMENT_CODE] },
    }))
    const readA = vi.fn(async () => makeZ307Payload())
    const wrapperA = mount(CompanyReconciliationTab, {
      global: { plugins: [pinia] },
      props: {
        instanceKey: 'company-a',
        companyRef: COMPANY_REF_A,
        placementGate: gateA,
        readPort: { readComparison: readA },
      },
    })
    await flushPromises()
    expect(wrapperA.find('[data-testid="recon-denied"]').exists()).toBe(true)
    expect(readA).toHaveBeenCalledTimes(0)

    // Company B remains open with identical disabledPlacementsByCompany map.
    const { pinia: piniaB } = setupSession(COMPANY_B)
    const readB = vi.fn(async () => makeZ307Payload({ companyRef: COMPANY_B }))
    const wrapperB = mount(CompanyReconciliationTab, {
      global: { plugins: [piniaB] },
      props: {
        instanceKey: 'company-b',
        companyRef: COMPANY_REF_B,
        placementGate: makeGate({ disabledPlacementsByCompany: { [COMPANY_A]: [RECONCILIATION_PLACEMENT_CODE] } }),
        readPort: { readComparison: readB },
      },
    })
    await flushPromises()
    expect(wrapperB.find('[data-testid="recon-results"]').exists()).toBe(true)
    expect(readB).toHaveBeenCalledTimes(1)
    wrapperB.unmount()

    // Re-admission in Company A with unchanged permissionsVersion fetches fresh data for Company A.
    session.activeCompanyId = COMPANY_A
    gateA.disabledPlacementsByCompany = {}
    await flushPromises()
    expect(readA).toHaveBeenCalledTimes(1)
    expect(wrapperA.find('[data-testid="recon-results"]').exists()).toBe(true)
    wrapperA.unmount()
  })

  it('C67D-B1: closes ready view and re-reads on per-company placement toggle without changing permissionsVersion; ignores other company toggle', async () => {
    const { pinia } = setupSession(COMPANY_A)
    const gate = reactive(makeGate({ permissionsVersion: 'rv_7' }))
    const readA = vi.fn(async () => makeZ307Payload())

    const wrapper = mount(CompanyReconciliationTab, {
      global: { plugins: [pinia] },
      props: {
        companyRef: COMPANY_REF_A,
        placementGate: gate,
        readPort: { readComparison: readA },
      },
    })
    await flushPromises()
    expect(readA).toHaveBeenCalledTimes(1)
    expect(wrapper.find('[data-testid="recon-results"]').exists()).toBe(true)
    expect(wrapper.attributes('data-period-hidden')).toBe('false')
    expect(wrapper.attributes('data-rows-hidden')).toBe('false')

    // Disabling Company B must NOT trigger abort/reload in Company A.
    gate.disabledPlacementsByCompany = { [COMPANY_B]: [RECONCILIATION_PLACEMENT_CODE] }
    await flushPromises()
    expect(readA).toHaveBeenCalledTimes(1)
    expect(wrapper.find('[data-testid="recon-results"]').exists()).toBe(true)

    // Disable Company A placement WITHOUT changing permissionsVersion -> immediate denied state.
    gate.disabledPlacementsByCompany = { [COMPANY_A]: [RECONCILIATION_PLACEMENT_CODE] }
    await flushPromises()
    expect(wrapper.find('[data-testid="recon-denied"]').exists()).toBe(true)
    expect(wrapper.attributes('data-period-hidden')).toBe('true')
    expect(wrapper.attributes('data-rows-hidden')).toBe('true')
    expect(wrapper.attributes('data-permissions-version')).toBe('rv_7')
    expect(wrapper.attributes('data-effects-created')).toBe('0')
    expect(wrapper.find('[data-testid="recon-controls"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="recon-results"]').exists()).toBe(false)

    // Re-enable Company A placement WITHOUT changing permissionsVersion -> automatic reload.
    gate.disabledPlacementsByCompany = {}
    await flushPromises()
    expect(readA).toHaveBeenCalledTimes(2)
    expect(wrapper.find('[data-testid="recon-results"]').exists()).toBe(true)
    expect(wrapper.attributes('data-period-hidden')).toBe('false')
    expect(wrapper.attributes('data-rows-hidden')).toBe('false')

    // In-place array mutation on disabledPlacementsByCompany also closes the view.
    gate.disabledPlacementsByCompany = { [COMPANY_A]: [] }
    await flushPromises()
    expect(wrapper.find('[data-testid="recon-results"]').exists()).toBe(true)
    ;(gate.disabledPlacementsByCompany[COMPANY_A] as string[]).push(RECONCILIATION_PLACEMENT_CODE)
    await flushPromises()
    expect(wrapper.find('[data-testid="recon-denied"]').exists()).toBe(true)
    expect(wrapper.attributes('data-period-hidden')).toBe('true')
    expect(wrapper.attributes('data-rows-hidden')).toBe('true')
    wrapper.unmount()
  })

  it('C67D-B1: aborts in-flight request and denies on companyRef or initialDeepLink change', async () => {
    for (const tc of [
      { name: 'companyRef_changed', propUpdate: { companyRef: COMPANY_REF_B } },
      { name: 'initialDeepLink_foreign_company', propUpdate: { initialDeepLink: `/vertical/aifina?company=${COMPANY_B}` } },
    ] as const) {
      const { pinia } = setupSession(COMPANY_A)
      const pending = deferred<ReconciliationComparisonPayload>()
      let capturedSignal: AbortSignal | null = null
      const readPort: ReconciliationReadPort = {
        readComparison: vi.fn((_req, signal) => {
          capturedSignal = signal
          return pending.promise
        }),
      }
      const wrapper = mount(CompanyReconciliationTab, {
        global: { plugins: [pinia] },
        props: {
          companyRef: COMPANY_REF_A,
          placementGate: makeGate(),
          readPort,
        },
      })
      await nextTick()

      await wrapper.setProps(tc.propUpdate)
      await flushPromises()

      expect(capturedSignal?.aborted, `${tc.name}: request must be aborted`).toBe(true)

      pending.resolve(makeZ307Payload())
      await flushPromises()

      expect(wrapper.find('[data-testid="recon-denied"]').exists(), `${tc.name}: denied must show`).toBe(true)
      expect(wrapper.attributes('data-period-hidden'), `${tc.name}: period hidden`).toBe('true')
      expect(wrapper.attributes('data-rows-hidden'), `${tc.name}: rows hidden`).toBe('true')
      expect(wrapper.find('[data-testid="recon-results"]').exists(), `${tc.name}: results hidden`).toBe(false)
      wrapper.unmount()
      clearCompanyReconciliationState()
    }
  })

  it('resets saved period and selected row after Back when admission changes', async () => {
    const { pinia, session } = setupSession(COMPANY_A, ROLE_ACC, 7)
    const readPort: ReconciliationReadPort = {
      readComparison: vi.fn(async (req) => makeZ307Payload({
        periodStart: req.periodStart,
        periodEnd: req.periodEnd,
        timeZone: req.timeZone,
        rightsVersion: req.permissionsVersion,
        policyEpoch: req.policyEpoch ?? 7,
      })),
    }

    const wrapper1 = mount(CompanyReconciliationTab, {
      attachTo: document.body,
      global: { plugins: [pinia] },
      props: {
        companyRef: COMPANY_REF_A,
        placementGate: makeGate({ permissionsVersion: 'rv_7' }),
        readPort,
      },
    })
    await flushPromises()

    await wrapper1.get('[data-testid="recon-period-select"]').setValue('2026-11')
    await flushPromises()
    expect(wrapper1.get('[data-testid="recon-period-label"]').text()).toContain('2026-11-01 — 2026-11-30')

    await wrapper1.get('[data-testid="recon-row-btn-184"]').trigger('click')
    expect(wrapper1.find('[data-testid="recon-selected-detail"]').exists()).toBe(true)
    await wrapper1.get('[data-testid="recon-open-basis-btn"]').trigger('click')
    wrapper1.unmount()

    // Admission changes before Back -> period resets to default (2026-12) and row selection is cleared.
    session.policyEpoch = 8
    const wrapper2 = mount(CompanyReconciliationTab, {
      attachTo: document.body,
      global: { plugins: [pinia] },
      props: {
        companyRef: COMPANY_REF_A,
        placementGate: makeGate({ permissionsVersion: 'rv_8' }),
        readPort,
      },
    })
    await flushPromises()

    expect(wrapper2.get('[data-testid="recon-period-label"]').text()).toContain('2026-12-01 — 2026-12-31')
    expect(wrapper2.find('[data-testid="recon-selected-detail"]').exists()).toBe(false)
    wrapper2.unmount()
  })

  it('rejects 403/404/503, pageshow bfcache revocation, wrong discrepancy sign, and unsafe links without auto-substitution', async () => {
    const { pinia } = setupSession()
    let mode: 'ok' | 'bad_sign' | '503' | '404' | '403' = 'bad_sign'
    const readPort: ReconciliationReadPort = {
      readComparison: vi.fn(async () => {
        if (mode === 'bad_sign') {
          const bad = makeZ307Payload()
          return {
            ...bad,
            rows: [bad.rows[0]!, { ...bad.rows[1]!, discrepancy: { minor: '-1', currency: 'RUB' } }],
          }
        }
        if (mode === '503') throw Object.assign(new Error('Сервис временно недоступен'), { status: 503 })
        if (mode === '404') throw Object.assign(new Error('Объект не найден'), { status: 404 })
        if (mode === '403') {
          throw Object.assign(new Error('Право сверки отозвано'), {
            status: 403,
            errorCode: 'aifina.reconciliation_access_denied',
            permissionsVersion: 'rv_10',
          })
        }
        return makeZ307Payload()
      }),
    }

    const wrapper = mount(CompanyReconciliationTab, {
      global: { plugins: [pinia] },
      props: {
        companyRef: COMPANY_REF_A,
        placementGate: makeGate(),
        readPort,
      },
    })
    await flushPromises()
    expect(wrapper.find('[data-testid="recon-error"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="recon-error"]').attributes('data-error-code')).toBe('aifina.reconciliation_contract_invalid')

    mode = '503'
    await wrapper.get('[data-testid="recon-retry-btn"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="recon-unavailable"]').exists()).toBe(true)

    mode = '404'
    await wrapper.get('[data-testid="recon-retry-btn"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="recon-not_found"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="recon-results"]').exists()).toBe(false)

    // bfcache pageshow with persisted=true triggers fresh check -> 403 clears period & rows.
    mode = '403'
    window.dispatchEvent(Object.assign(new Event('pageshow'), { persisted: true }))
    await flushPromises()
    expect(wrapper.find('[data-testid="recon-denied"]').exists()).toBe(true)
    expect(wrapper.attributes('data-period-hidden')).toBe('true')
    expect(wrapper.attributes('data-permissions-version')).toBe('rv_10')
    expect(wrapper.attributes('data-effects-created')).toBe('0')

    // Link sanitizers reject javascript:, https://, .., foreign company, and token params.
    expect(sanitizeReconciliationBasisRoute('javascript:alert(1)')).toBeNull()
    expect(sanitizeReconciliationBasisRoute('https://evil.example/doc')).toBeNull()
    expect(sanitizeReconciliationBasisRoute('/sales/../admin')).toBeNull()
    expect(sanitizeReconciliationBasisRoute('/sales/invoices/184?token=secret')).toBeNull()
    expect(sanitizeReconciliationDeepLink(`/vertical/aifina?company=${COMPANY_B}`, COMPANY_A).allowed).toBe(false)
    expect(sanitizeReconciliationDeepLink(`/vertical/aifina?company=${COMPANY_A}`, COMPANY_A).allowed).toBe(true)

    wrapper.unmount()
  })
})
