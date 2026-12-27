import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import DealPanel, {
  clearSettlementSummaryCache,
  type DealRecord,
  type DealSettlementSummarySnapshot,
  type DealStageSummary,
} from '~/features/sales/DealPanel.vue'
import { useSessionStore } from '~/stores/session.store'

const ACCOUNT_U = '01950000-0000-7000-8000-000000000001'
const USER_ID = '01950000-0000-7000-8000-000000000002'
const COMPANY_A = '01950000-0000-7000-8000-000000000010'
const COMPANY_B = '01950000-0000-7000-8000-000000000020'
const DEAL_D = '01950000-0000-7000-8000-000000000100'
const INV_A = 'doc_01J9Z8K4M2N6P8Q0R2S4T6V183'
const INV_B = 'doc_01J9Z8K4M2N6P8Q0R2S4T6V184'
const ROLE_ACCT = 'role_chief_accountant'
const PIPE_1 = '01950000-0000-7000-8000-000000000300'
const STAGE_NEW = '01950000-0000-7000-8000-000000000301'
const SOURCE_TIME_UTC = '2026-12-16T09:00:00Z'
const SOURCE_TIME_MS = Date.parse(SOURCE_TIME_UTC)

const STAGES: DealStageSummary[] = [
  {
    id: STAGE_NEW,
    pipeline_id: PIPE_1,
    code: 'new',
    name: 'Новая',
    semantics: 'open',
    sort_order: 1,
    color_hex: null,
    win_probability: 10,
    default_forecast_category: 'pipeline',
    required_fields: [],
    deal_count: 1,
    total_amount_minor: 250000,
  },
]

function makeDeal(): DealRecord {
  return {
    id: DEAL_D,
    pipeline_id: PIPE_1,
    stage_id: STAGE_NEW,
    status: 'open',
    title: 'Сделка D',
    amount_minor: '250000',
    currency: 'RUB',
    version: 4,
    lost_reason_id: null,
    owner_id: USER_ID,
    stage_history: [],
  }
}

function setupSession(companyId = COMPANY_A, roleId = ROLE_ACCT, policyEpoch = 7) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.identity = { id: USER_ID, email: 'mgr@example.test', display_name: 'Manager' } as never
  session.activeAccountId = ACCOUNT_U
  session.activeCompanyId = companyId
  session.activeRoleId = roleId
  session.policyEpoch = policyEpoch
  session.grantEpoch = 1
  session.sessionEpoch = 1
  session.contextEpoch = 1
  session.hydrated = true
  return { pinia, session }
}

function makeSnapshot(overrides: Partial<DealSettlementSummarySnapshot> = {}): DealSettlementSummarySnapshot {
  return {
    dealUuid: DEAL_D,
    companyId: COMPANY_A,
    roleId: ROLE_ACCT,
    policyEpoch: 7,
    grantEpoch: 1,
    settlementVersion: 'r12',
    sourceTimeUtc: SOURCE_TIME_UTC,
    stalenessSeconds: 0,
    complete: true,
    totalsByCurrency: [
      {
        currency: 'RUB',
        totalGross: { minor: '1250000', currency: 'RUB' },
        paid: { minor: '700000', currency: 'RUB' },
        due: { minor: '550000', currency: 'RUB' },
        invoiceCount: 2,
      },
    ],
    items: [
      {
        invoiceId: INV_A,
        number: '183',
        currency: 'RUB',
        paidMinor: '700000',
        dueMinor: '300000',
        settlementState: 'PARTIAL',
      },
      {
        invoiceId: INV_B,
        number: '184',
        currency: 'RUB',
        paidMinor: '0',
        dueMinor: '250000',
        settlementState: 'UNPAID',
      },
    ],
    ...overrides,
  }
}

describe('C59c: settlement staleness, offline notice, revocation and tooltip scrubbing (Z299, Z301, Z302)', () => {
  afterEach(() => {
    clearSettlementSummaryCache()
    document.body.innerHTML = ''
  })

  it('shows fresh r12 status, sourceTimeUtc, age, totals, and allows refresh from page 1', async () => {
    const { pinia } = setupSession()
    const wrapper = mount(DealPanel, {
      props: {
        deal: makeDeal(),
        stages: STAGES,
        lostReasons: [],
        canMoveStage: false,
        canEditDeal: false,
        f1InvoiceModuleInstalled: true,
        settlementSummary: makeSnapshot({ stalenessSeconds: 12 }),
        settlementNowMs: SOURCE_TIME_MS + 12_000,
      },
      global: { plugins: [pinia] },
    })

    const box = wrapper.get('[data-testid="deal-settlement-summary"]')
    expect(box.attributes('data-state')).toBe('fresh')
    expect(box.attributes('data-accepted-as-full-success')).toBe('true')
    expect(box.attributes('data-financial-commands-disabled')).toBe('false')
    expect(wrapper.get('[data-testid="deal-settlement-status"]').text()).toBe('Актуально')
    expect(wrapper.get('[data-testid="deal-settlement-age"]').text()).toContain('12 с')
    expect(wrapper.get('[data-testid="deal-settlement-source-time"]').text()).toBe(SOURCE_TIME_UTC)
    expect(wrapper.get('[data-testid="deal-settlement-totals"]').text()).toContain('550000')

    await wrapper.get('[data-testid="deal-settlement-refresh-btn"]').trigger('click')
    const emitted = wrapper.emitted('refreshSettlement')
    expect(emitted).toBeTruthy()
    expect(emitted![0]![0]).toMatchObject({ dealUuid: DEAL_D, fromPage: 1, effectsCount: 0 })
    wrapper.unmount()
  })

  it('Z301: disconnect 90s after r12 shows permitted slice with 90s age, Нет связи, Обновить, no total, and disables financial commands', async () => {
    const { pinia } = setupSession()
    const wrapper = mount(DealPanel, {
      props: {
        deal: makeDeal(),
        stages: STAGES,
        lostReasons: [],
        canMoveStage: false,
        canEditDeal: false,
        f1InvoiceModuleInstalled: true,
        settlementSummary: makeSnapshot({ disconnected: true, complete: false, totalsByCurrency: null }),
        settlementNowMs: SOURCE_TIME_MS + 90_000,
      },
      global: { plugins: [pinia] },
    })

    const box = wrapper.get('[data-testid="deal-settlement-summary"]')
    expect(box.attributes('data-state')).toBe('offline')
    expect(box.attributes('data-accepted-as-full-success')).toBe('false')
    expect(box.attributes('data-financial-commands-disabled')).toBe('true')
    expect(wrapper.get('[data-testid="deal-settlement-status"]').text()).toBe('Нет связи')
    expect(wrapper.get('[data-testid="deal-settlement-age"]').text()).toContain('90 с')
    expect(wrapper.get('[data-testid="deal-settlement-items"]').text()).toContain('700000')
    expect(wrapper.find('[data-testid="deal-settlement-totals"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="deal-settlement-refresh-btn"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="deal-settlement-financial-cmd"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('Z301/C59c: revoking access while stale 90s slice is displayed hides amounts, age, sourceTimeUtc, totals AND tooltips immediately', async () => {
    const { pinia, session } = setupSession()
    const wrapper = mount(DealPanel, {
      props: {
        deal: makeDeal(),
        stages: STAGES,
        lostReasons: [],
        canMoveStage: false,
        canEditDeal: false,
        f1InvoiceModuleInstalled: true,
        settlementSummary: makeSnapshot({ disconnected: true }),
        settlementNowMs: SOURCE_TIME_MS + 90_000,
      },
      global: { plugins: [pinia] },
    })

    // Sanity: before revocation, permitted slice and age 90s are visible.
    expect(wrapper.get('[data-testid="deal-settlement-age"]').text()).toContain('90 с')

    // Revoke policyEpoch / access -> even stale sums, age, sourceTimeUtc, and tooltip title must disappear!
    session.policyEpoch = 8
    await nextTick()

    const box = wrapper.get('[data-testid="deal-settlement-summary"]')
    expect(box.attributes('data-state')).toBe('revoked')
    expect(box.attributes('data-financial-commands-disabled')).toBe('true')
    expect(box.attributes('title')).toBe('Доступ к сводке расчётов ограничен')
    expect(wrapper.find('[data-testid="deal-settlement-age"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="deal-settlement-source-time"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="deal-settlement-items"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="deal-settlement-totals"]').exists()).toBe(false)
    const html = box.html()
    expect(html).not.toContain('700000')
    expect(html).not.toContain('550000')
    expect(html).not.toContain('90 с')
    expect(html).not.toContain(SOURCE_TIME_UTC)
    wrapper.unmount()
  })

  it('Z301: aborted page, currency mismatch, and repeated cursor remove overall total and allow reload from page 1', async () => {
    const { pinia } = setupSession()

    for (const bad of [
      makeSnapshot({ complete: false, pageAborted: true, totalsByCurrency: null }),
      makeSnapshot({ currencyMismatch: true, totalsByCurrency: null }),
      makeSnapshot({ repeatedCursor: true, totalsByCurrency: null }),
    ]) {
      const wrapper = mount(DealPanel, {
        props: {
          deal: makeDeal(),
          stages: STAGES,
          lostReasons: [],
          canMoveStage: false,
          canEditDeal: false,
          f1InvoiceModuleInstalled: true,
          settlementSummary: bad,
        },
        global: { plugins: [pinia] },
      })

      const box = wrapper.get('[data-testid="deal-settlement-summary"]')
      expect(box.attributes('data-accepted-as-full-success')).toBe('false')
      expect(wrapper.find('[data-testid="deal-settlement-totals"]').exists()).toBe(false)
      expect(box.html()).not.toContain('550000')
      expect(wrapper.get('[data-testid="deal-settlement-refresh-btn"]').exists()).toBe(true)
      wrapper.unmount()
    }
  })

  it('Z299: keeps r13 (500000) when late r12 arrives, and hides everything on first frame of company switch A -> B', async () => {
    const { pinia, session } = setupSession(COMPANY_A)
    const r13 = makeSnapshot({
      settlementVersion: 'r13',
      items: [
        {
          invoiceId: INV_A,
          number: '183',
          currency: 'RUB',
          paidMinor: '500000',
          dueMinor: '500000',
          settlementState: 'PARTIAL',
        },
      ],
      totalsByCurrency: [
        {
          currency: 'RUB',
          totalGross: { minor: '1000000', currency: 'RUB' },
          paid: { minor: '500000', currency: 'RUB' },
          due: { minor: '500000', currency: 'RUB' },
          invoiceCount: 1,
        },
      ],
    })
    const wrapper = mount(DealPanel, {
      props: {
        deal: makeDeal(),
        stages: STAGES,
        lostReasons: [],
        canMoveStage: false,
        canEditDeal: false,
        f1InvoiceModuleInstalled: true,
        settlementSummary: r13,
      },
      global: { plugins: [pinia] },
    })

    expect(wrapper.get('[data-testid="deal-settlement-items"]').text()).toContain('500000')

    // Late r12 arrives -> r13 stays intact!
    await wrapper.setProps({ settlementSummary: makeSnapshot({ settlementVersion: 'r12' }) })
    await nextTick()
    expect(wrapper.get('[data-testid="deal-settlement-items"]').text()).toContain('500000')
    expect(wrapper.get('[data-testid="deal-settlement-items"]').text()).not.toContain('700000')

    // Switch company A -> B synchronously -> zero stale A rows, amounts, or tooltips in B!
    session.activeCompanyId = COMPANY_B
    await nextTick()
    const box = wrapper.get('[data-testid="deal-settlement-summary"]')
    expect(box.attributes('data-state')).toBe('revoked')
    expect(box.html()).not.toContain('500000')
    expect(box.html()).not.toContain(SOURCE_TIME_UTC)
    wrapper.unmount()
  })

  it('Z302: incomplete batch with hidden direction and delayed page is never marked as full success', () => {
    const { pinia } = setupSession()
    const wrapper = mount(DealPanel, {
      props: {
        deal: makeDeal(),
        stages: STAGES,
        lostReasons: [],
        canMoveStage: false,
        canEditDeal: false,
        f1InvoiceModuleInstalled: true,
        settlementSummary: makeSnapshot({
          complete: false,
          hiddenDirection: true,
          delayedPage: true,
          totalsByCurrency: null,
        }),
      },
      global: { plugins: [pinia] },
    })

    const box = wrapper.get('[data-testid="deal-settlement-summary"]')
    expect(box.attributes('data-state')).toBe('incomplete')
    expect(box.attributes('data-accepted-as-full-success')).toBe('false')
    expect(wrapper.find('[data-testid="deal-settlement-totals"]').exists()).toBe(false)
    expect(box.text()).toContain('часть направлений скрыта')
    wrapper.unmount()
  })

  it('C59C-B1: blocks real F3 draft-write guard (isDraftWriteBlocked, deal-exit-save-btn, saveDraftAndWaitBeforeExit) when offline, stale, incomplete, conflict, or revoked', async () => {
    const cases: Array<{ label: string; expectedState: string; snapshot: DealSettlementSummarySnapshot; nowMs?: number }> = [
      {
        label: 'offline',
        expectedState: 'offline',
        snapshot: makeSnapshot({ disconnected: true, complete: false, totalsByCurrency: null }),
        nowMs: SOURCE_TIME_MS + 90_000,
      },
      {
        label: 'stale',
        expectedState: 'stale',
        snapshot: makeSnapshot({ stalenessSeconds: 95 }),
        nowMs: SOURCE_TIME_MS + 95_000,
      },
      {
        label: 'incomplete',
        expectedState: 'incomplete',
        snapshot: makeSnapshot({ complete: false, pageAborted: true, totalsByCurrency: null }),
      },
      {
        label: 'conflict',
        expectedState: 'conflict',
        snapshot: makeSnapshot({ repeatedCursor: true, totalsByCurrency: null }),
      },
      {
        label: 'revoked',
        expectedState: 'revoked',
        snapshot: makeSnapshot({ companyId: COMPANY_B }),
      },
    ]

    for (const c of cases) {
      clearSettlementSummaryCache()
      const { pinia } = setupSession()
      const draftSaveBeforeExit = vi.fn().mockResolvedValue({
        status: 'confirmed' as const,
        companyId: COMPANY_A,
        policyEpoch: 7,
      })
      const wrapper = mount(DealPanel, {
        props: {
          deal: makeDeal(),
          stages: STAGES,
          lostReasons: [],
          canMoveStage: false,
          canEditDeal: false,
          f1InvoiceModuleInstalled: true,
          f3DeliveryEnabled: true,
          draftSaveBeforeExit,
          settlementSummary: c.snapshot,
          settlementNowMs: c.nowMs ?? SOURCE_TIME_MS,
        },
        global: { plugins: [pinia] },
      })

      const vm = wrapper.vm as unknown as {
        onDraftP3Input: (v: string) => boolean
        requestCompanySwitchWithDraftCheck: (target: string | null) => boolean
        saveDraftAndWaitBeforeExit: () => Promise<boolean>
        isDraftWriteBlocked: boolean
      }
      expect(vm.isDraftWriteBlocked, c.label).toBe(true)
      vm.onDraftP3Input('Финансовый черновик')
      expect(vm.requestCompanySwitchWithDraftCheck(COMPANY_B), c.label).toBe(false)
      await nextTick()

      const saveBtn = wrapper.get('[data-testid="deal-exit-save-btn"]')
      expect(saveBtn.attributes('disabled'), c.label).toBeDefined()

      const saved = await vm.saveDraftAndWaitBeforeExit()
      expect(saved, c.label).toBe(false)
      expect(draftSaveBeforeExit, c.label).toHaveBeenCalledTimes(0)
      await nextTick()
      expect(wrapper.get('[data-testid="deal-exit-draft-notice"]').text().length, c.label).toBeGreaterThan(0)
      const blocked = wrapper.emitted('f1NavigationBlocked')
      expect(blocked, c.label).toBeTruthy()
      expect(blocked![blocked!.length - 1]![0], c.label).toMatchObject({
        reason: `settlement_${c.expectedState}`,
        eventName: 'draft-save-exit',
      })
      wrapper.unmount()
    }

    // Recovery: fresh settlement unblocks real F3 draft-write guard and sends save command.
    clearSettlementSummaryCache()
    const { pinia } = setupSession()
    const draftSaveFresh = vi.fn().mockResolvedValue({
      status: 'confirmed' as const,
      companyId: COMPANY_A,
      policyEpoch: 7,
    })
    const wrapper = mount(DealPanel, {
      props: {
        deal: makeDeal(),
        stages: STAGES,
        lostReasons: [],
        canMoveStage: false,
        canEditDeal: false,
        f1InvoiceModuleInstalled: true,
        f3DeliveryEnabled: true,
        draftSaveBeforeExit: draftSaveFresh,
        settlementSummary: makeSnapshot({ stalenessSeconds: 5 }),
        settlementNowMs: SOURCE_TIME_MS + 5_000,
      },
      global: { plugins: [pinia] },
    })
    const vm = wrapper.vm as unknown as {
      onDraftP3Input: (v: string) => boolean
      requestCompanySwitchWithDraftCheck: (target: string | null) => boolean
      saveDraftAndWaitBeforeExit: () => Promise<boolean>
      isDraftWriteBlocked: boolean
    }
    expect(vm.isDraftWriteBlocked).toBe(false)
    vm.onDraftP3Input('Финансовый черновик')
    expect(vm.requestCompanySwitchWithDraftCheck(COMPANY_B)).toBe(false)
    await nextTick()
    expect(wrapper.get('[data-testid="deal-exit-save-btn"]').attributes('disabled')).toBeUndefined()
    const savedFresh = await vm.saveDraftAndWaitBeforeExit()
    expect(savedFresh).toBe(true)
    expect(draftSaveFresh).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })
})
