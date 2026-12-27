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

/**
 * Z294 regression suite verifying separation of subsequent operations after draft receipt q4:
 * - Draft creation (`q4` / `DRAFT`) NEVER claims issuance, accounting posting, or channel delivery.
 * - Interrupted reads (`503`), `403`, `policyEpoch` drift (`p7 -> p9`), foreign scope, and
 *   non-DRAFT state claims (`ISSUED`, `POSTED`, `DELIVERED`) fail closed with zero repeat commands.
 *
 * Explicit neighbor stubs:
 * - `draftAttemptLookup` stubs the backend SemanticQuery attempt lookup endpoint (`GET .../invoice-attempts/{k4}`).
 * - `session.store` provides synthetic tenant/role/epoch state (`COMPANY_A`, `ROLE_ID`, `p7 -> p9`).
 */
const ACCOUNT_ID = '01940000-0000-7000-8000-000000000001'
const COMPANY_A = '01940000-0000-7000-8000-000000000002'
const COMPANY_B = '01940000-0000-7000-8000-000000000003'
const ROLE_ID = '01940000-0000-7000-8000-0000000000bb'
const USER_ID = '01940000-0000-7000-8000-0000000000aa'
const DEAL_D = '01940000-0000-7000-8000-000000000012'
const DEAL_OTHER = '01940000-0000-7000-8000-000000000099'
const DOC_D = 'doc_01J9Z8K4M2N6P8Q0R2S4T6V8W1'
const RCP_Q4 = 'rcp_01J9Z8K4M2N6P8Q0R2S4T6V8W2'
const ATTEMPT_O4 = '01940000-0000-7000-8000-0000000000d4'
const BACK_ROUTE = '/sales/deals/01940000-0000-7000-8000-000000000012'

const DEAL_RECORD: DealRecord = {
  id: DEAL_D,
  pipeline_id: '01940000-0000-7000-8000-000000000050',
  stage_id: '01940000-0000-7000-8000-000000000051',
  status: 'open',
  title: 'Сделка №184',
  amount_minor: '34050',
  currency: 'RUB',
  version: 4,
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

function committedDraftQ4(overrides?: Partial<DraftAttemptServerResult>): DraftAttemptServerResult {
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
    policyEpoch: 7,
    rightsVersion: 7,
    backRoute: BACK_ROUTE,
    postedConfirmed: false,
    retryAllowed: false,
    seatAcquired: false,
    httpStatus: 200,
    ...overrides,
  }
}

async function flushUi(ticks = 4) {
  for (let i = 0; i < ticks; i += 1) {
    await Promise.resolve()
    await nextTick()
  }
}

function mountPanel(
  lookup: (req: DraftAttemptLookupRequest, signal: AbortSignal) => Promise<DraftAttemptServerResult>,
  overrides?: { deal?: DealRecord; forbidden?: boolean; f3DeliveryEnabled?: boolean },
) {
  return mount(DealPanel, {
    props: {
      deal: overrides?.deal ?? DEAL_RECORD,
      stages: [],
      lostReasons: [],
      canMoveStage: false,
      canEditDeal: false,
      forbidden: overrides?.forbidden ?? false,
      f1InvoiceModuleInstalled: true,
      f3DeliveryEnabled: overrides?.f3DeliveryEnabled ?? true,
      f1InvoiceRows: [INVOICE_ROW_B],
      draftAttemptLookup: lookup,
      draftAttemptSource: {
        sourceKind: 'commerce.invoice',
        sourceId: '01940000-0000-7000-8000-000000000020',
        settlementPartId: 'P3',
      },
      draftAttemptWorkerId: 'worker-1',
      draftAttemptBackRoute: BACK_ROUTE,
    },
  })
}

describe('Z294 subsequent operations separation (issuance / posting / delivery)', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    clearPendingDraftAttemptRegistry()
  })

  afterEach(() => {
    clearPendingDraftAttemptRegistry()
    vi.restoreAllMocks()
  })

  it('q4 shows only "Черновик сохранён" with zero issuance, posting, or delivery actions', async () => {
    makeSession()
    const lookup = vi.fn(async () => committedDraftQ4())
    const wrapper = mountPanel(lookup)

    await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await flushUi()

    expect(wrapper.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('committed')
    expect(wrapper.get('[data-testid="deal-draft-attempt-status"]').text()).toBe('Черновик сохранён')
    expect(wrapper.get('[data-testid="deal-draft-target-summary"]').text()).toContain(DOC_D)
    expect(wrapper.get('[data-testid="deal-draft-target-summary"]').text()).toContain(RCP_Q4)
    expect(wrapper.get('[data-testid="deal-draft-target-summary"]').text()).toContain('DRAFT v1')

    const panelText = wrapper.get('[data-testid="deal-draft-attempt-panel"]').text().toLowerCase()
    expect(panelText).not.toContain('выставлен')
    expect(panelText).not.toContain('проведён')
    expect(panelText).not.toContain('доставлен')
    expect(panelText).not.toContain('posted')

    const panelButtons = wrapper
      .get('[data-testid="deal-draft-attempt-panel"]')
      .findAll('button')
      .map((btn) => btn.text().trim())
    expect(panelButtons).toEqual(['Открыть'])

    const updated = wrapper.emitted('draftAttemptUpdated') ?? []
    const lastUpdate = updated[updated.length - 1]?.[0] as Record<string, unknown>
    expect(lastUpdate.postedConfirmed).toBe(false)
    expect(lastUpdate.commandsSent).toBe(0)
    expect(lastUpdate.rightsVersion).toBe(7)
    expect(lastUpdate.backRoute).toBe(BACK_ROUTE)

    await wrapper.get('[data-testid="deal-draft-open-btn"]').trigger('click')
    await flushUi()

    const opened = wrapper.emitted('openVerifiedDraft') ?? []
    expect(opened).toHaveLength(1)
    const openPayload = opened[0]?.[0] as Record<string, unknown>
    expect(openPayload.postedConfirmed).toBe(false)
    expect(openPayload.retryAllowed).toBe(false)
    expect(openPayload.seatAcquired).toBe(false)
    expect(openPayload.commandsSent).toBe(0)
    expect(openPayload.effectsCount).toBe(0)
    expect(lookup).toHaveBeenCalledTimes(1)
  })

  it.each(['ISSUED', 'POSTED', 'DELIVERED'])(
    'rejects non-DRAFT targetDocState=%s on q4 receipt lookup and fails closed to conflict',
    async (claimedState) => {
      makeSession()
      const lookup = vi.fn(async () =>
        committedDraftQ4({
          targetDocState: claimedState,
          postedConfirmed: true,
        }),
      )
      const wrapper = mountPanel(lookup)

      await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
      await flushUi()

      expect(wrapper.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('conflict')
      expect(wrapper.find('[data-testid="deal-draft-open-btn"]').exists()).toBe(false)

      const updated = wrapper.emitted('draftAttemptUpdated') ?? []
      const lastUpdate = updated[updated.length - 1]?.[0] as Record<string, unknown>
      expect(lastUpdate.stage).toBe('conflict')
      expect(lastUpdate.target).toBeNull()
      expect(lastUpdate.postedConfirmed).toBe(false)
      expect(lastUpdate.retryAllowed).toBe(false)
      expect(lastUpdate.commandsSent).toBe(0)
      expect(lastUpdate.effectsCount).toBe(0)
      expect(lastUpdate.rightsVersion).toBe(7)
      expect(lastUpdate.backRoute).toBe(BACK_ROUTE)

      const blocked = wrapper.emitted('f1NavigationBlocked') ?? []
      expect(blocked[blocked.length - 1]?.[0]).toMatchObject({ reason: 'receipt_verification_conflict' })
    },
  )

  it('recovers q4 status across interrupted 503 read and unmount/remount without repeat command', async () => {
    makeSession()
    let callCount = 0
    const lookup = vi.fn(async () => {
      callCount += 1
      if (callCount === 2) {
        return {
          outcome: 'unavailable' as const,
          attemptId: ATTEMPT_O4,
          companyId: COMPANY_A,
          dealId: DEAL_D,
          policyEpoch: 7,
          rightsVersion: 7,
          backRoute: BACK_ROUTE,
          httpStatus: 503,
          errorCode: 'upstream_timeout',
        }
      }
      return committedDraftQ4()
    })

    const wrapper = mountPanel(lookup)

    // 1. Initial read confirms q4 draft.
    await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await flushUi()
    expect(wrapper.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('committed')

    // 2. Interrupted read (503) hides openable target, keeps attemptId/rightsVersion/backRoute.
    await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await flushUi()
    expect(wrapper.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('unavailable')
    expect(wrapper.find('[data-testid="deal-draft-open-btn"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="deal-draft-attempt-id"]').text()).toContain(ATTEMPT_O4)

    // 3. Unmount & remount preserves unavailable attempt state outside the destroyed component.
    wrapper.unmount()
    const remounted = mountPanel(lookup)
    await flushUi()
    expect(remounted.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('unavailable')
    expect(remounted.get('[data-testid="deal-draft-attempt-id"]').text()).toContain(ATTEMPT_O4)

    // 4. Read-only retry restores the exact same q4 draft with zero repeat commands.
    await remounted.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await flushUi()
    expect(remounted.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('committed')
    expect(remounted.get('[data-testid="deal-draft-attempt-status"]').text()).toBe('Черновик сохранён')
    expect(remounted.get('[data-testid="deal-draft-target-summary"]').text()).toContain(DOC_D)
    expect(remounted.get('[data-testid="deal-draft-target-summary"]').text()).toContain(RCP_Q4)

    const updates = remounted.emitted('draftAttemptUpdated') ?? []
    const lastUpdated = updates[updates.length - 1]?.[0] as Record<string, unknown>
    expect(lastUpdated.postedConfirmed).toBe(false)
    expect(lastUpdated.commandsSent).toBe(0)
    expect(lookup).toHaveBeenCalledTimes(3)
  })

  it('wipes target and records rights version and back route on 403, epoch drift p7->p9, and foreign deal', async () => {
    const session = makeSession({ policyEpoch: 7 })
    let mode: 'ok' | 'forbidden' | 'stale_epoch' | 'foreign_deal' = 'ok'
    const lookup = vi.fn(async () => {
      if (mode === 'forbidden') {
        return {
          outcome: 'forbidden' as const,
          companyId: COMPANY_A,
          dealId: DEAL_D,
          policyEpoch: 7,
          rightsVersion: 7,
          backRoute: BACK_ROUTE,
          httpStatus: 403,
          errorCode: 'forbidden',
        }
      }
      if (mode === 'stale_epoch') {
        return {
          outcome: 'stale_epoch' as const,
          companyId: COMPANY_A,
          dealId: DEAL_D,
          policyEpoch: 9,
          rightsVersion: 9,
          backRoute: BACK_ROUTE,
          httpStatus: 409,
          errorCode: 'policy_epoch_stale',
        }
      }
      if (mode === 'foreign_deal') {
        return committedDraftQ4({ dealId: DEAL_OTHER, companyId: COMPANY_B })
      }
      return committedDraftQ4()
    })

    const wrapper = mountPanel(lookup)

    await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await flushUi()
    expect(wrapper.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('committed')

    mode = 'forbidden'
    await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await flushUi()
    expect(wrapper.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('forbidden')
    expect(wrapper.find('[data-testid="deal-draft-open-btn"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="deal-draft-attempt-id"]').exists()).toBe(false)
    const updates403 = wrapper.emitted('draftAttemptUpdated') ?? []
    const after403 = (updates403[updates403.length - 1]?.[0] ?? {}) as Record<string, unknown>
    expect(after403.rightsVersion).toBe(7)
    expect(after403.backRoute).toBe(BACK_ROUTE)
    expect(after403.commandsSent).toBe(0)

    mode = 'stale_epoch'
    session.$patch({ policyEpoch: 9 })
    await flushUi()
    await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await flushUi()
    expect(wrapper.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('stale_epoch')
    expect(wrapper.find('[data-testid="deal-draft-open-btn"]').exists()).toBe(false)
    const updatesEpoch = wrapper.emitted('draftAttemptUpdated') ?? []
    const afterEpoch = (updatesEpoch[updatesEpoch.length - 1]?.[0] ?? {}) as Record<string, unknown>
    expect(afterEpoch.rightsVersion).toBe(9)
    expect(afterEpoch.backRoute).toBe(BACK_ROUTE)
    expect(afterEpoch.commandsSent).toBe(0)

    mode = 'foreign_deal'
    await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await flushUi()
    expect(wrapper.find('[data-testid="deal-draft-open-btn"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).not.toBe('committed')
    const updatesForeign = wrapper.emitted('draftAttemptUpdated') ?? []
    const afterForeign = (updatesForeign[updatesForeign.length - 1]?.[0] ?? {}) as Record<string, unknown>
    expect(afterForeign.postedConfirmed).toBe(false)
    expect(afterForeign.commandsSent).toBe(0)
  })
})
