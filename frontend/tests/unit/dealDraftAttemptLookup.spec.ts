import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import DealPanel, {
  clearPendingDraftAttemptRegistry,
  type DealInvoiceLinkItem,
  type DealRecord,
  type DraftAttemptLookupRequest,
  type DraftAttemptServerResult,
} from '~/features/sales/DealPanel.vue'
import { useSessionStore } from '~/stores/session.store'

const ACCOUNT_ID = '01940000-0000-7000-8000-000000000001'
const COMPANY_A = '01940000-0000-7000-8000-000000000002'
const COMPANY_B = '01940000-0000-7000-8000-000000000003'
const ROLE_ID = '01940000-0000-7000-8000-0000000000bb'
const USER_ID = '01940000-0000-7000-8000-0000000000aa'
const DEAL_D = '01940000-0000-7000-8000-000000000012'
const DEAL_B_SAME_NUMBER = '01940000-0000-7000-8000-000000000099'
const DOC_D = 'doc_01J9Z8K4M2N6P8Q0R2S4T6V8W1'
const RCP_Q4 = 'rcp_01J9Z8K4M2N6P8Q0R2S4T6V8W2'
const ATTEMPT_O4 = '01940000-0000-7000-8000-0000000000d4'

const DEAL_A: DealRecord = {
  id: DEAL_D,
  pipeline_id: '01940000-0000-7000-8000-000000000050',
  stage_id: '01940000-0000-7000-8000-000000000051',
  status: 'open',
  title: 'Сделка №184',
  amount_minor: '34050',
  currency: 'RUB',
  version: 4,
}

const DEAL_B: DealRecord = {
  ...DEAL_A,
  id: DEAL_B_SAME_NUMBER,
  title: 'Сделка №184',
}

const INVOICE_ROW_B: DealInvoiceLinkItem = {
  invoiceId: 'inv_184',
  number: '184',
  date: '26.12.2026',
  revision: 'r12',
  balanceMinor: '250000',
  currency: 'RUB',
  allowedActions: ['view'],
}

function makeDeferred<T>() {
  let resolve!: (value: T) => void
  let reject!: (reason?: unknown) => void
  const promise = new Promise<T>((res, rej) => {
    resolve = res
    reject = rej
  })
  return { promise, resolve, reject }
}

function makeSession(overrides?: {
  companyId?: string
  roleId?: string
  policyEpoch?: number
  grantEpoch?: number
  mappingVersion?: number
  contextEpoch?: number
}) {
  const session = useSessionStore()
  session.$patch({
    activeAccountId: ACCOUNT_ID,
    activeCompanyId: overrides?.companyId ?? COMPANY_A,
    activeRoleId: overrides?.roleId ?? ROLE_ID,
    sessionEpoch: 1,
    contextEpoch: overrides?.contextEpoch ?? 7,
    policyEpoch: overrides?.policyEpoch ?? 7,
    grantEpoch: overrides?.grantEpoch ?? 1,
    mappingVersion: overrides?.mappingVersion ?? 3,
    protectedViewHidden: false,
    identity: {
      id: USER_ID,
      email: 'manager@example.test',
      display_name: 'Manager',
    } as never,
  })
  return session
}

function committedResult(overrides?: Partial<DraftAttemptServerResult>): DraftAttemptServerResult {
  return {
    outcome: 'committed',
    attemptId: ATTEMPT_O4,
    companyId: COMPANY_A,
    dealId: DEAL_D,
    invoiceId: DOC_D,
    cmdReceiptId: RCP_Q4,
    targetDocState: 'DRAFT',
    documentVersion: 1,
    digestVerified: true,
    receiptSchemaVersion: '2.0',
    workerCurrent: true,
    staleFenceToken: false,
    linkCommitted: true,
    retryAllowed: false,
    seatAcquired: false,
    policyEpoch: 7,
    mappingVersion: 3,
    postedConfirmed: false,
    rightsVersion: 7,
    backRoute: '/sales/deals',
    httpStatus: 200,
    ...overrides,
  }
}

describe('C52a pending draft attempt lookup from DealPanel (Z289, Z292)', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    clearPendingDraftAttemptRegistry()
    window.sessionStorage.clear()
  })

  afterEach(() => {
    clearPendingDraftAttemptRegistry()
    vi.restoreAllMocks()
  })

  it('Z289: shows checking state, refuses tab keys, blocks stale worker, commits verified draft without second command, and restores focus', async () => {
    const session = makeSession({ policyEpoch: 7, mappingVersion: 3 })
    const requests: DraftAttemptLookupRequest[] = []
    const deferred = makeDeferred<DraftAttemptServerResult>()

    const lookup = vi.fn((req: DraftAttemptLookupRequest) => {
      requests.push(req)
      if (requests.length === 1) return deferred.promise
      return Promise.resolve(committedResult({ postedConfirmed: true }))
    })

    const wrapper = mount(DealPanel, {
      attachTo: document.body,
      props: {
        deal: DEAL_A,
        stages: [],
        lostReasons: [],
        canMoveStage: false,
        canEditDeal: false,
        f1InvoiceModuleInstalled: true,
        f1InvoiceRows: [INVOICE_ROW_B],
        draftAttemptLookup: lookup,
        draftAttemptSource: { sourceKind: 'commerce.invoice', sourceId: 'inv_src_X', settlementPartId: 'P3' },
      },
    })

    const vm = wrapper.vm as unknown as {
      reconcilePendingDraftAttempt: (opts?: Record<string, unknown>) => Promise<boolean>
    }

    // Refuse tab-supplied k4/h4/attemptKey with zero network calls.
    for (const forbidden of [{ attemptKey: 'k4_secret' }, { k4: 'abc' }, { bodyDigestSha256: 'deadbeef' }, { h4: 'xyz' }]) {
      const rejected = await vm.reconcilePendingDraftAttempt(forbidden)
      expect(rejected).toBe(false)
    }
    expect(lookup).toHaveBeenCalledTimes(0)
    expect(wrapper.emitted('f1NavigationBlocked')?.length).toBe(4)

    // Start lookup -> immediately renders "Уточняем результат".
    await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await nextTick()
    expect(wrapper.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('checking')
    expect(wrapper.get('[data-testid="deal-draft-attempt-status"]').text()).toBe('Уточняем результат')
    expect(wrapper.find('[data-testid="deal-draft-open-btn"]').exists()).toBe(false)

    // Verify request never carries k4/h4/tokens.
    expect(requests[0]).toMatchObject({
      dealUuid: DEAL_D,
      companyId: COMPANY_A,
      roleId: ROLE_ID,
      mappingVersion: 3,
      policyEpoch: 7,
      reconcile: true,
    })
    const reqKeys = Object.keys(requests[0]!)
    expect(reqKeys).not.toContain('attemptKey')
    expect(reqKeys).not.toContain('k4')
    expect(reqKeys).not.toContain('bodyDigestSha256')
    expect(reqKeys).not.toContain('h4')

    // Stale worker reply MUST be rejected and keep "Открыть" hidden.
    deferred.resolve(committedResult({ workerCurrent: false, staleFenceToken: true, linkCommitted: false }))
    await nextTick()
    await nextTick()
    expect(wrapper.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('unknown')
    expect(wrapper.find('[data-testid="deal-draft-open-btn"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="deal-draft-attempt-status"]').text()).toContain('устаревшего обработчика')

    // Fresh read by current worker commits verified draft; faulty postedConfirmed=true is neutralized.
    await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await nextTick()
    await nextTick()
    expect(wrapper.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('committed')
    expect(wrapper.get('[data-testid="deal-draft-attempt-status"]').text()).toBe('Черновик сохранён')
    expect(wrapper.text()).not.toContain('Проведено')
    expect(wrapper.text()).not.toContain('k4')
    expect(wrapper.text()).not.toContain('bodyDigestSha256')

    // Open draft -> read/draft view with zero second commands, then close -> focus returns to "Открыть".
    await wrapper.get('[data-testid="deal-draft-open-btn"]').trigger('click')
    await nextTick()
    expect(wrapper.get('[data-testid="deal-f2-form-panel"]').attributes('data-state')).toBe('open')
    const openEv = wrapper.emitted('openVerifiedDraft')?.[0]?.[0] as {
      target: Record<string, unknown>
      postedConfirmed: boolean
      retryAllowed: boolean
      seatAcquired: boolean
      commandsSent: number
      effectsCount: number
    }
    expect(openEv.postedConfirmed).toBe(false)
    expect(openEv.retryAllowed).toBe(false)
    expect(openEv.seatAcquired).toBe(false)
    expect(openEv.commandsSent).toBe(0)
    expect(openEv.effectsCount).toBe(0)
    expect(openEv.target.invoiceId).toBe(DOC_D)
    expect(openEv.target.cmdReceiptId).toBe(RCP_Q4)
    expect(openEv.target.stage).toBe('draft_saved')
    expect(Object.keys(openEv.target)).not.toContain('attemptKey')
    expect(Object.keys(openEv.target)).not.toContain('bodyDigestSha256')

    await wrapper.get('[data-testid="deal-f2-form-close"]').trigger('click')
    await nextTick()
    expect((document.activeElement as HTMLElement | null)?.dataset.testid).toBe('deal-draft-open-btn')
    expect(session.policyEpoch).toBe(7)

    wrapper.unmount()
  })

  it('rejects bad h4 digest, non-DRAFT state, and legacy v1 receipts; preserves unknown state across unmount/remount in same scope', async () => {
    makeSession({ policyEpoch: 7, mappingVersion: 3 })
    const queue: DraftAttemptServerResult[] = [
      committedResult({ digestVerified: false }),
      committedResult({ targetDocState: 'POSTED' }),
      committedResult({ receiptSchemaVersion: '1.0' }),
      { outcome: 'unknown', attemptId: ATTEMPT_O4, companyId: COMPANY_A, dealId: DEAL_D, policyEpoch: 7, mappingVersion: 3 },
    ]
    const lookup = vi.fn(() => Promise.resolve(queue.shift()!))

    const wrapper = mount(DealPanel, {
      attachTo: document.body,
      props: {
        deal: DEAL_A,
        stages: [],
        lostReasons: [],
        canMoveStage: false,
        canEditDeal: false,
        f1InvoiceModuleInstalled: true,
        draftAttemptLookup: lookup,
        draftAttemptSource: { sourceKind: 'commerce.invoice', sourceId: 'inv_src_X', settlementPartId: 'P3' },
      },
    })

    // digestVerified: false -> conflict
    await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await nextTick()
    await nextTick()
    expect(wrapper.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('conflict')
    expect(wrapper.find('[data-testid="deal-draft-open-btn"]').exists()).toBe(false)

    // POSTED -> conflict
    await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await nextTick()
    await nextTick()
    expect(wrapper.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('conflict')
    expect(wrapper.find('[data-testid="deal-draft-open-btn"]').exists()).toBe(false)

    // receiptSchemaVersion 1.0 -> unknown
    await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await nextTick()
    await nextTick()
    expect(wrapper.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('unknown')

    // unknown persisted outside component instance across close/reopen/resize
    await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await nextTick()
    await nextTick()
    expect(wrapper.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('unknown')
    wrapper.unmount()

    const remounted = mount(DealPanel, {
      attachTo: document.body,
      props: {
        deal: DEAL_A,
        stages: [],
        lostReasons: [],
        canMoveStage: false,
        canEditDeal: false,
        f1InvoiceModuleInstalled: true,
        draftAttemptLookup: lookup,
        draftAttemptSource: { sourceKind: 'commerce.invoice', sourceId: 'inv_src_X', settlementPartId: 'P3' },
      },
    })
    await nextTick()
    expect(remounted.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('unknown')
    expect(remounted.get('[data-testid="deal-draft-attempt-id"]').text()).toContain(ATTEMPT_O4)
    remounted.unmount()
  })

  it('Z292: hides A status in company B with same deal number, drops delayed p7 reply after A -> B -> A, and requires fresh p9 read', async () => {
    const session = makeSession({ companyId: COMPANY_A, policyEpoch: 7, mappingVersion: 3, contextEpoch: 7 })
    const delayedP7 = makeDeferred<DraftAttemptServerResult>()
    let callIdx = 0

    const lookup = vi.fn((req: DraftAttemptLookupRequest) => {
      callIdx++
      if (callIdx === 1) {
        // Waiting under s6 with 2 occupied seats does not acquire or free a seat.
        return Promise.resolve({
          outcome: 'pending',
          attemptId: ATTEMPT_O4,
          companyId: COMPANY_A,
          dealId: DEAL_D,
          policyEpoch: 7,
          mappingVersion: 3,
          seatAcquired: false,
          retryAllowed: false,
          httpStatus: 202,
        })
      }
      if (callIdx === 2) {
        return delayedP7.promise
      }
      // Fresh p9 read in A returns the preserved q4/d.
      expect(req.policyEpoch).toBe(9)
      expect(req.companyId).toBe(COMPANY_A)
      return Promise.resolve(committedResult({ policyEpoch: 9, rightsVersion: 9 }))
    })

    const wrapper = mount(DealPanel, {
      attachTo: document.body,
      props: {
        deal: DEAL_A,
        stages: [],
        lostReasons: [],
        canMoveStage: false,
        canEditDeal: false,
        f1InvoiceModuleInstalled: true,
        f1InvoiceRows: [INVOICE_ROW_B],
        draftAttemptLookup: lookup,
        draftAttemptSource: { sourceKind: 'commerce.invoice', sourceId: 'inv_src_X', settlementPartId: 'P3' },
      },
    })

    // First read in A at p7 -> pending, seatAcquired=false
    await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await nextTick()
    await nextTick()
    expect(wrapper.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('pending')
    expect(wrapper.text()).toContain(ATTEMPT_O4)

    // Second read in A at p7 hangs in flight...
    await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await nextTick()
    expect(wrapper.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('checking')

    // Switch A -> B (B has a deal with the exact same title "Сделка №184" and invoice number 184).
    session.$patch({ activeCompanyId: COMPANY_B, contextEpoch: 8, policyEpoch: 8 })
    await wrapper.setProps({ deal: DEAL_B })
    await nextTick()
    expect(wrapper.find('[data-testid="deal-draft-attempt-panel"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain(ATTEMPT_O4)
    expect(wrapper.text()).not.toContain(DOC_D)
    expect(wrapper.text()).not.toContain(RCP_Q4)

    // Switch back B -> A with new policyEpoch p9.
    session.$patch({ activeCompanyId: COMPANY_A, contextEpoch: 9, policyEpoch: 9 })
    await wrapper.setProps({ deal: DEAL_A })
    await nextTick()
    expect(wrapper.find('[data-testid="deal-draft-attempt-panel"]').exists()).toBe(false)

    // Delayed p7 response finally arrives -> MUST stay hidden!
    delayedP7.resolve(committedResult({ policyEpoch: 7, rightsVersion: 7 }))
    await nextTick()
    await nextTick()
    expect(wrapper.find('[data-testid="deal-draft-attempt-panel"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain(DOC_D)

    // Fresh read in A at p9 restores preserved draft!
    await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await nextTick()
    await nextTick()
    expect(wrapper.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('committed')
    expect(wrapper.get('[data-testid="deal-draft-attempt-status"]').text()).toBe('Черновик сохранён')
    expect(wrapper.text()).toContain(DOC_D)
    expect(wrapper.text()).toContain(RCP_Q4)

    wrapper.unmount()
  })

  it('handles 403 revocation, 503 outage, server-echoed stale policyEpoch, and session clear', async () => {
    const session = makeSession({ policyEpoch: 9, mappingVersion: 3 })
    let mode: 'ok' | '403' | '503' | 'stale_epoch' = 'stale_epoch'

    const lookup = vi.fn(() => {
      if (mode === 'stale_epoch') {
        return Promise.resolve(committedResult({ policyEpoch: 7 }))
      }
      if (mode === '403') {
        return Promise.reject(Object.assign(new Error('Forbidden'), { status: 403, code: 'forbidden' }))
      }
      if (mode === '503') {
        return Promise.reject(Object.assign(new Error('Unavailable'), { status: 503, code: 'unavailable' }))
      }
      return Promise.resolve(committedResult({ policyEpoch: 9 }))
    })

    const wrapper = mount(DealPanel, {
      attachTo: document.body,
      props: {
        deal: DEAL_A,
        stages: [],
        lostReasons: [],
        canMoveStage: false,
        canEditDeal: false,
        f1InvoiceModuleInstalled: true,
        draftAttemptLookup: lookup,
        draftAttemptSource: { sourceKind: 'commerce.invoice', sourceId: 'inv_src_X' },
      },
    })

    // Echoed stale policyEpoch 7 under live 9 -> hidden stale_epoch
    await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await nextTick()
    await nextTick()
    expect(wrapper.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('stale_epoch')
    expect(wrapper.find('[data-testid="deal-draft-open-btn"]').exists()).toBe(false)

    // 403 revocation -> forbidden, zero o4/d/q4 shown
    mode = '403'
    await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await nextTick()
    await nextTick()
    expect(wrapper.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('forbidden')
    expect(wrapper.text()).not.toContain(DOC_D)

    // 503 outage -> unavailable
    mode = '503'
    await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await nextTick()
    await nextTick()
    expect(wrapper.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('unavailable')

    // Recovery -> committed
    mode = 'ok'
    await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await nextTick()
    await nextTick()
    expect(wrapper.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('committed')

    // Session clear wipes state immediately
    session.resetLocalState()
    await nextTick()
    expect(wrapper.find('[data-testid="deal-draft-attempt-panel"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain(DOC_D)

    wrapper.unmount()
  })
})
