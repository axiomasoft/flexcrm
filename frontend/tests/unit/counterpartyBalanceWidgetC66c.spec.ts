import { mount, flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { nextTick, reactive } from 'vue'
import CounterpartyBalanceWidget, {
  BALANCE_WIDGET_PLACEMENT_CODE,
  clearCounterpartyBalanceCache,
  sanitizeBalanceWidgetDeepLink,
  sumCurrencyBreakdownMinor,
  type CounterpartyBalanceGateState,
  type CounterpartyBalanceReadPort,
  type CounterpartyBalanceSnapshot,
} from '~/features/aifina/CounterpartyBalanceWidget.vue'
import { useSessionStore } from '~/stores/session.store'

const ACCOUNT_U = '0195a000-0000-7000-8000-000000000001'
const COMPANY_A = '0195a000-0000-7000-8000-000000000010'
const COMPANY_B = '0195a000-0000-7000-8000-000000000020'
const COUNTERPARTY_REF = 'sales.company:0195a000-0000-7000-8000-000000000222'
const ROLE_MGR = 'sales.manager'
const ROLE_VIEWER = 'sales.viewer'
const SOURCE_TIME = '2026-12-16T09:00:00Z'
const SOURCE_TIME_MS = Date.parse(SOURCE_TIME)

function setupSession(companyId = COMPANY_A, roleId = ROLE_MGR, policyEpoch = 7) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.identity = {
    id: '0195a000-0000-7000-8000-000000000555',
    email: 'mgr@example.test',
    fullName: 'Manager',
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

function makeGate(overrides: Partial<CounterpartyBalanceGateState> = {}): CounterpartyBalanceGateState {
  return {
    featureEnabled: true,
    placementEnabled: true,
    hasAppSeat: true,
    hasCapability: true,
    breakdownAllowed: true,
    permissionsVersion: 'policy-epoch-7',
    f1ReadOnlyProfile: false,
    ...overrides,
  }
}

function makeSnapshot(overrides: Partial<CounterpartyBalanceSnapshot> = {}): CounterpartyBalanceSnapshot {
  return {
    counterpartyCompanyRef: COUNTERPARTY_REF,
    companyId: COMPANY_A,
    accountId: ACCOUNT_U,
    roleId: ROLE_MGR,
    policyEpoch: 7,
    permissionsVersion: 'policy-epoch-7',
    settlementVersion: 'r12',
    asOfDate: '2026-12-16',
    sourceTimeUtc: SOURCE_TIME,
    effectsCreated: 0,
    balances: [
      {
        currency: 'RUB',
        openMinor: '550000',
        sourceTimeUtc: SOURCE_TIME,
        stalenessSeconds: 0,
        settlementVersion: 'r12',
        invoiceCount: 2,
        breakdownItems: [
          {
            invoiceId: 'inv-a-183',
            number: '183',
            currency: 'RUB',
            openMinor: '300000',
            settlementState: 'PARTIAL',
            sourceTimeUtc: SOURCE_TIME,
          },
          {
            invoiceId: 'inv-b-184',
            number: '184',
            currency: 'RUB',
            openMinor: '250000',
            settlementState: 'UNPAID',
            sourceTimeUtc: SOURCE_TIME,
          },
        ],
      },
      {
        currency: 'EUR',
        openMinor: '1200',
        sourceTimeUtc: SOURCE_TIME,
        stalenessSeconds: 0,
        settlementVersion: 'r12',
        invoiceCount: 1,
        breakdownItems: [
          {
            invoiceId: 'inv-e-1',
            number: 'E-1',
            currency: 'EUR',
            openMinor: '1200',
            settlementState: 'UNPAID',
            sourceTimeUtc: SOURCE_TIME,
          },
        ],
      },
    ],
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

describe('C66c: CounterpartyBalanceWidget currency separation, delay and Z311 revocation', () => {
  afterEach(() => {
    vi.useRealTimers()
    clearCounterpartyBalanceCache()
    document.body.innerHTML = ''
    vi.restoreAllMocks()
  })

  it('Z306: keeps RUB 550000 and EUR 1200 separate, expands RUB into a and b, and restores focus on return', async () => {
    const { pinia } = setupSession()
    const readPort: CounterpartyBalanceReadPort = {
      readBalance: vi.fn(async () => makeSnapshot()),
    }

    const wrapper = mount(CounterpartyBalanceWidget, {
      attachTo: document.body,
      global: { plugins: [pinia] },
      props: {
        companyTitle: 'Компания А',
        counterpartyCompanyRef: COUNTERPARTY_REF,
        placementGate: makeGate(),
        readPort,
        nowMs: () => SOURCE_TIME_MS + 15_000,
      },
    })
    await flushPromises()

    expect(wrapper.get('[data-testid="balance-amount-RUB"]').text()).toBe('5500.00 RUB')
    expect(wrapper.get('[data-testid="balance-amount-EUR"]').text()).toBe('12.00 EUR')
    expect(wrapper.get('[data-testid="balance-age-RUB"]').text()).toContain('15 с')
    expect(wrapper.get('[data-testid="balance-source-meta"]').text()).toContain(SOURCE_TIME)

    // Never mix currencies in sum helper
    const mixed = sumCurrencyBreakdownMinor(
      [
        { invoiceId: '1', number: '1', currency: 'RUB', openMinor: '550000', settlementState: 'PARTIAL', sourceTimeUtc: SOURCE_TIME },
        { invoiceId: '2', number: '2', currency: 'EUR', openMinor: '1200', settlementState: 'UNPAID', sourceTimeUtc: SOURCE_TIME },
      ],
      'RUB',
    )
    expect(mixed.totalMinor).toBe('550000')
    expect(mixed.currencyMismatch).toBe(true)

    // Expand RUB breakdown into a (183: 3000.00 RUB) and b (184: 2500.00 RUB)
    await wrapper.get('[data-testid="balance-expand-btn-RUB"]').trigger('click')
    await nextTick()
    expect(wrapper.get('[data-testid="balance-breakdown-item-inv-a-183"]').text()).toContain('3000.00 RUB')
    expect(wrapper.get('[data-testid="balance-breakdown-item-inv-b-184"]').text()).toContain('2500.00 RUB')
    expect(wrapper.get('[data-testid="balance-breakdown-sum"]').text()).toContain('5500.00 RUB')

    // Return restores focus cleanly to the RUB expand button
    await wrapper.get('[data-testid="balance-breakdown-close-btn"]').trigger('click')
    await nextTick()
    await nextTick()
    expect(wrapper.find('[data-testid="balance-breakdown-panel"]').exists()).toBe(false)
    expect(document.activeElement).toBe(wrapper.get('[data-testid="balance-expand-btn-RUB"]').element)

    wrapper.unmount()
  })

  it('Z306: delayed refresh >1500ms keeps previous authorized slice with age, and cold timeout shows unavailable without fake zero', async () => {
    vi.useFakeTimers()
    const { pinia } = setupSession()
    const delayed = deferred<CounterpartyBalanceSnapshot>()
    let calls = 0

    const readPort: CounterpartyBalanceReadPort = {
      readBalance: vi.fn(() => {
        calls++
        if (calls === 1) return Promise.resolve(makeSnapshot())
        return delayed.promise
      }),
    }

    const wrapper = mount(CounterpartyBalanceWidget, {
      global: { plugins: [pinia] },
      props: {
        counterpartyCompanyRef: COUNTERPARTY_REF,
        placementGate: makeGate(),
        readPort,
        nowMs: () => SOURCE_TIME_MS + 90_000,
      },
    })
    await flushPromises()
    expect(wrapper.get('[data-testid="balance-amount-RUB"]').text()).toBe('5500.00 RUB')

    // Trigger refresh that hangs beyond 1500ms
    await wrapper.get('[data-testid="balance-refresh-btn"]').trigger('click')
    vi.advanceTimersByTime(1501)
    await flushPromises()

    expect(wrapper.get('[data-testid="counterparty-balance-widget"]').attributes('data-widget-state')).toBe('stale_delayed')
    expect(wrapper.get('[data-testid="balance-delayed-banner"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="balance-amount-RUB"]').text()).toBe('5500.00 RUB')
    expect(wrapper.get('[data-testid="balance-age-RUB"]').text()).toContain('90 с')
    wrapper.unmount()

    // Cold start timeout without cached slice -> unavailable, NO fake zero!
    clearCounterpartyBalanceCache()
    const coldDelayed = deferred<CounterpartyBalanceSnapshot>()
    const coldWrapper = mount(CounterpartyBalanceWidget, {
      global: { plugins: [pinia] },
      props: {
        counterpartyCompanyRef: COUNTERPARTY_REF,
        placementGate: makeGate(),
        readPort: { readBalance: () => coldDelayed.promise },
      },
    })
    vi.advanceTimersByTime(1501)
    await flushPromises()

    expect(coldWrapper.get('[data-testid="balance-widget-unavailable"]').exists()).toBe(true)
    expect(coldWrapper.find('[data-testid="balance-content"]').exists()).toBe(false)
    expect(coldWrapper.text()).not.toContain('0.00 RUB')
    coldWrapper.unmount()
  })

  it('C66c: revoking breakdown access hides breakdown and old link/token params are rejected', async () => {
    const { pinia } = setupSession()
    const gate = reactive(makeGate())
    const wrapper = mount(CounterpartyBalanceWidget, {
      global: { plugins: [pinia] },
      props: {
        counterpartyCompanyRef: COUNTERPARTY_REF,
        placementGate: gate,
        initialDeepLink: `/sales/companies?company=${COMPANY_B}&token=secret`,
        readPort: { readBalance: async () => makeSnapshot() },
      },
    })
    await flushPromises()

    expect(wrapper.get('[data-testid="balance-stale-link-warning"]').attributes('data-reason')).toBe('company_mismatch')
    await wrapper.get('[data-testid="balance-expand-btn-RUB"]').trigger('click')
    expect(wrapper.find('[data-testid="balance-breakdown-panel"]').exists()).toBe(true)

    gate.breakdownAllowed = false
    await flushPromises()
    expect(wrapper.find('[data-testid="balance-breakdown-panel"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="balance-expand-btn-RUB"]').exists()).toBe(false)

    expect(sanitizeBalanceWidgetDeepLink('javascript:alert(1)', COMPANY_A).allowed).toBe(false)
    expect(sanitizeBalanceWidgetDeepLink(`/sales/companies?token=abc`, COMPANY_A).allowed).toBe(false)
    wrapper.unmount()
  })

  it('Z311: revoking feature, placement, seat, capability, company, or role clears balance, breakdown and tooltips', async () => {
    const cases: Array<{ label: string; mutate: (g: CounterpartyBalanceGateState, s: ReturnType<typeof useSessionStore>) => void; expectedCode: string }> = [
      { label: 'feature off', mutate: (g) => { g.featureEnabled = false }, expectedCode: 'entitlements.tariff_feature_disabled' },
      { label: 'placement off', mutate: (g) => { g.placementEnabled = false }, expectedCode: 'vertical_host.placement_disabled' },
      { label: 'seat revoked', mutate: (g) => { g.hasAppSeat = false }, expectedCode: 'entitlements.app_seat_required' },
      { label: 'capability off', mutate: (g) => { g.hasCapability = false }, expectedCode: 'access.missing_capability' },
      { label: 'f1 closed', mutate: (g) => { g.f1ReadOnlyProfile = true }, expectedCode: 'aifina.placement_closed_in_f1' },
      { label: 'company switched', mutate: (g, s) => { s.activeCompanyId = COMPANY_B; g.disabledPlacementsByCompany = { [COMPANY_B]: [BALANCE_WIDGET_PLACEMENT_CODE] } }, expectedCode: 'vertical_host.placement_disabled' },
      { label: 'role revoked', mutate: (g, s) => { s.activeRoleId = ROLE_VIEWER; g.hasCapability = false }, expectedCode: 'access.missing_capability' },
    ]

    for (const tc of cases) {
      const { pinia, session } = setupSession()
      const gate = reactive(makeGate())
      const inflight = deferred<CounterpartyBalanceSnapshot>()
      let capturedSignal: AbortSignal | null = null
      let calls = 0
      const onReturnToCompany = vi.fn()

      const wrapper = mount(CounterpartyBalanceWidget, {
        global: { plugins: [pinia] },
        props: {
          counterpartyCompanyRef: COUNTERPARTY_REF,
          placementGate: gate,
          onReturnToCompany,
          readPort: {
            readBalance: vi.fn((_req, signal) => {
              calls++
              if (calls === 1) return Promise.resolve(makeSnapshot())
              capturedSignal = signal
              return inflight.promise
            }),
          },
        },
      })
      await flushPromises()
      expect(wrapper.get('[data-testid="balance-row-RUB"]').attributes('title')).toContain('5500.00 RUB')

      // Start delayed refresh then revoke
      await wrapper.get('[data-testid="balance-refresh-btn"]').trigger('click')
      await nextTick()
      tc.mutate(gate, session)
      await nextTick()

      expect(capturedSignal?.aborted, tc.label).toBe(true)
      inflight.resolve(makeSnapshot())
      await flushPromises()

      const denied = wrapper.get('[data-testid="balance-widget-denied"]')
      expect(denied.attributes('data-error-code'), tc.label).toBe(tc.expectedCode)
      expect(denied.attributes('data-effects-created'), tc.label).toBe('0')
      expect(wrapper.find('[data-testid="balance-content"]').exists(), tc.label).toBe(false)
      expect(wrapper.find('[data-testid="balance-row-RUB"]').exists(), tc.label).toBe(false)
      expect(wrapper.html(), tc.label).not.toContain('5500.00 RUB')
      expect(wrapper.find('[data-testid="balance-scrubbed-notice"]').exists(), tc.label).toBe(true)

      await wrapper.get('[data-testid="balance-return-company-btn"]').trigger('click')
      expect(onReturnToCompany).toHaveBeenCalledTimes(1)
      wrapper.unmount()
    }
  })

  it('Z311: sibling widget stays intact when one placement is disabled, and 503/403/pageshow scrub cleanly', async () => {
    const { pinia } = setupSession()
    const gateA = reactive(makeGate())
    const gateB = reactive(makeGate())
    const wrapperA = mount(CounterpartyBalanceWidget, {
      global: { plugins: [pinia] },
      props: { counterpartyCompanyRef: COUNTERPARTY_REF, placementGate: gateA, readPort: { readBalance: async () => makeSnapshot() } },
    })
    const wrapperB = mount(CounterpartyBalanceWidget, {
      global: { plugins: [pinia] },
      props: { counterpartyCompanyRef: COUNTERPARTY_REF, placementGate: gateB, readPort: { readBalance: async () => makeSnapshot() } },
    })
    await flushPromises()

    gateA.placementEnabled = false
    await flushPromises()
    expect(wrapperA.find('[data-testid="balance-widget-denied"]').exists()).toBe(true)
    expect(wrapperB.find('[data-testid="balance-content"]').exists()).toBe(true)
    wrapperA.unmount()
    wrapperB.unmount()

    // 503 -> pageshow -> 403
    let step = 0
    const errWrapper = mount(CounterpartyBalanceWidget, {
      global: { plugins: [pinia] },
      props: {
        counterpartyCompanyRef: COUNTERPARTY_REF,
        placementGate: makeGate(),
        readPort: {
          readBalance: async () => {
            step++
            if (step === 1) return makeSnapshot()
            if (step === 2) {
              const e = new Error('Outage') as Error & { status: number; code: string }
              e.status = 503
              e.code = 'service.unavailable'
              throw e
            }
            const e = new Error('Denied') as Error & { status: number; code: string; permissionsVersion: string }
            e.status = 403
            e.code = 'access.revoked'
            e.permissionsVersion = 'policy-epoch-8'
            throw e
          },
        },
      },
    })
    await flushPromises()
    await errWrapper.get('[data-testid="balance-refresh-btn"]').trigger('click')
    await flushPromises()
    expect(errWrapper.get('[data-testid="balance-widget-unavailable"]').attributes('data-http-status')).toBe('503')

    const ev = new Event('pageshow') as PageTransitionEvent
    Object.defineProperty(ev, 'persisted', { value: true })
    window.dispatchEvent(ev)
    await flushPromises()
    expect(errWrapper.get('[data-testid="balance-widget-denied"]').attributes('data-permissions-version')).toBe('policy-epoch-8')
    errWrapper.unmount()
  })
})
