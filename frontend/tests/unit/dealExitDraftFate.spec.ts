import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import DealPanel, {
  clearPendingDraftAttemptRegistry,
  type DealRecord,
  type DraftAttemptServerResult,
  type DraftSaveBeforeExitResult,
} from '~/features/sales/DealPanel.vue'
import { useSessionStore } from '~/stores/session.store'

const ACCOUNT_ID = '01940000-0000-7000-8000-000000000001'
const COMPANY_A = '01940000-0000-7000-8000-000000000002'
const COMPANY_B = '01940000-0000-7000-8000-000000000003'
const ROLE_ID = '01940000-0000-7000-8000-0000000000bb'
const USER_ID = '01940000-0000-7000-8000-0000000000aa'
const DEAL_D = '01940000-0000-7000-8000-000000000012'
const DEAL_B = '01940000-0000-7000-8000-000000000099'
const ATTEMPT_O4 = '01940000-0000-7000-8000-0000000000d4'
const DOC_D = 'doc_01J9Z8K4M2N6P8Q0R2S4T6V8W1'
const RCP_Q4 = 'rcp_01J9Z8K4M2N6P8Q0R2S4T6V8W2'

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

const DEAL_COMPANY_B: DealRecord = {
  ...DEAL_A,
  id: DEAL_B,
  title: 'Сделка №184',
}

function makeDeferred<T>() {
  let resolve!: (value: T) => void
  const promise = new Promise<T>((res) => {
    resolve = res
  })
  return { promise, resolve }
}

function makeSession(overrides?: {
  companyId?: string
  policyEpoch?: number
  mappingVersion?: number
  contextEpoch?: number
}) {
  const session = useSessionStore()
  session.$patch({
    activeAccountId: ACCOUNT_ID,
    activeCompanyId: overrides?.companyId ?? COMPANY_A,
    activeRoleId: ROLE_ID,
    sessionEpoch: 1,
    contextEpoch: overrides?.contextEpoch ?? 7,
    policyEpoch: overrides?.policyEpoch ?? 7,
    grantEpoch: 1,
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

describe('C52c exit draft fate, revocation cleanup, F3 pause, and legacy widget (Z292, Z295)', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    clearPendingDraftAttemptRegistry()
    window.sessionStorage.clear()
  })

  afterEach(() => {
    clearPendingDraftAttemptRegistry()
    vi.restoreAllMocks()
  })

  it('Z295: edit P3 -> cancel keeps draft only in A and restores focus -> confirm discard clears input with zero sends', async () => {
    const session = makeSession({ companyId: COMPANY_A, policyEpoch: 7 })
    const saveSpy = vi.fn(() =>
      Promise.resolve<DraftSaveBeforeExitResult>({ status: 'confirmed', attemptId: ATTEMPT_O4, companyId: COMPANY_A, policyEpoch: 7 }),
    )

    const wrapper = mount(DealPanel, {
      attachTo: document.body,
      props: {
        deal: DEAL_A,
        stages: [],
        lostReasons: [],
        canMoveStage: false,
        canEditDeal: false,
        f1InvoiceModuleInstalled: true,
        draftSaveBeforeExit: saveSpy,
        draftAttemptSource: { sourceKind: 'commerce.invoice', sourceId: 'inv_src_X', settlementPartId: 'P3' },
      },
    })

    const input = wrapper.get('[data-testid="deal-draft-p3-input"]')
    await input.setValue('Часть расчёта P3: 34050 копеек RUB')
    await nextTick()

    // Scope switch is blocked and opens explicit exit fate dialog.
    expect(session.canSwitchScope()).toBe(false)
    await nextTick()
    expect(wrapper.get('[data-testid="deal-exit-draft-dialog"]').exists()).toBe(true)

    // Cancel -> keeps draft ONLY in A, restores focus, zero commands sent.
    await wrapper.get('[data-testid="deal-exit-cancel-btn"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="deal-exit-draft-dialog"]').exists()).toBe(false)
    expect((wrapper.get('[data-testid="deal-draft-p3-input"]').element as HTMLInputElement).value).toBe('Часть расчёта P3: 34050 копеек RUB')
    expect((document.activeElement as HTMLElement | null)?.dataset.testid).toBe('deal-draft-p3-input')
    expect(saveSpy).not.toHaveBeenCalled()

    const cancelEv = wrapper.emitted('exitDraftResolved')?.[0]?.[0] as {
      decision: string
      localInputCleared: boolean
      commandsSent: number
      effectsCount: number
    }
    expect(cancelEv).toMatchObject({
      decision: 'cancel',
      localInputCleared: false,
      commandsSent: 0,
      effectsCount: 0,
    })

    // Unmount & remount in same scope preserves dirty P3 input (resize/close safety).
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
        draftSaveBeforeExit: saveSpy,
        draftAttemptSource: { sourceKind: 'commerce.invoice', sourceId: 'inv_src_X', settlementPartId: 'P3' },
      },
    })
    await nextTick()
    expect((remounted.get('[data-testid="deal-draft-p3-input"]').element as HTMLInputElement).value).toBe('Часть расчёта P3: 34050 копеек RUB')

    // Confirm exit without sending -> clears input immediately, allows next scope switch once.
    expect(session.canSwitchScope()).toBe(false)
    await nextTick()
    await remounted.get('[data-testid="deal-exit-discard-btn"]').trigger('click')
    await nextTick()
    expect((remounted.get('[data-testid="deal-draft-p3-input"]').element as HTMLInputElement).value).toBe('')
    expect(session.canSwitchScope()).toBe(true)
    expect(saveSpy).not.toHaveBeenCalled()

    // Switching to company B sees zero draft data from A.
    session.$patch({ activeCompanyId: COMPANY_B, contextEpoch: 8, policyEpoch: 8 })
    await remounted.setProps({ deal: DEAL_COMPANY_B })
    await nextTick()
    expect((remounted.get('[data-testid="deal-draft-p3-input"]').element as HTMLInputElement).value).toBe('')

    remounted.unmount()
  })

  it('Z295: F3 disabled pauses saves (allows reading committed q4) and legacy widget blocks all writes', async () => {
    makeSession({ companyId: COMPANY_A, policyEpoch: 7 })
    const saveSpy = vi.fn()
    const lookup = vi.fn(() =>
      Promise.resolve<DraftAttemptServerResult>({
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
        policyEpoch: 7,
        mappingVersion: 3,
      }),
    )

    const wrapper = mount(DealPanel, {
      attachTo: document.body,
      props: {
        deal: DEAL_A,
        stages: [],
        lostReasons: [],
        canMoveStage: false,
        canEditDeal: false,
        f1InvoiceModuleInstalled: true,
        f3DeliveryEnabled: false,
        draftSaveBeforeExit: saveSpy,
        draftAttemptLookup: lookup,
        draftAttemptSource: { sourceKind: 'commerce.invoice', sourceId: 'inv_src_X', settlementPartId: 'P3' },
      },
    })

    expect(wrapper.get('[data-testid="deal-f3-paused-notice"]').exists()).toBe(true)
    const vm = wrapper.vm as unknown as {
      onDraftP3Input: (v: string) => boolean
      saveDraftAndWaitBeforeExit: () => Promise<boolean>
    }
    expect(await vm.saveDraftAndWaitBeforeExit()).toBe(false)
    expect(saveSpy).not.toHaveBeenCalled()

    // Reconciliation read of already-committed q4/d STILL succeeds with 0 repeat sends!
    await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await nextTick()
    await nextTick()
    expect(wrapper.get('[data-testid="deal-draft-attempt-panel"]').attributes('data-state')).toBe('committed')
    expect(wrapper.get('[data-testid="deal-draft-attempt-status"]').text()).toBe('Черновик сохранён')
    wrapper.unmount()

    // Legacy widget mode: input disabled and write attempts blocked.
    const legacyWrapper = mount(DealPanel, {
      attachTo: document.body,
      props: {
        deal: DEAL_A,
        stages: [],
        lostReasons: [],
        canMoveStage: false,
        canEditDeal: false,
        f1InvoiceModuleInstalled: true,
        isLegacyWidget: true,
        draftSaveBeforeExit: saveSpy,
      },
    })
    expect(legacyWrapper.get('[data-testid="deal-legacy-widget-notice"]').exists()).toBe(true)
    expect(legacyWrapper.get('[data-testid="deal-draft-p3-input"]').attributes('disabled')).toBeDefined()
    const legacyVm = legacyWrapper.vm as unknown as {
      onDraftP3Input: (v: string) => boolean
      saveDraftAndWaitBeforeExit: () => Promise<boolean>
    }
    expect(legacyVm.onDraftP3Input('hack')).toBe(false)
    expect(await legacyVm.saveDraftAndWaitBeforeExit()).toBe(false)
    expect(saveSpy).not.toHaveBeenCalled()
    legacyWrapper.unmount()
  })

  it('Z292: revocation clears input immediately preserving server o4; leaving o4 for reconciliation clears input; delayed p7 save after A -> B -> A is dropped', async () => {
    const session = makeSession({ companyId: COMPANY_A, policyEpoch: 7, contextEpoch: 7 })
    const delayedSave = makeDeferred<DraftSaveBeforeExitResult>()
    const saveSpy = vi.fn(() => delayedSave.promise)
    const lookup = vi.fn(() =>
      Promise.resolve<DraftAttemptServerResult>({
        outcome: 'pending',
        attemptId: ATTEMPT_O4,
        companyId: COMPANY_A,
        dealId: DEAL_D,
        policyEpoch: 7,
        mappingVersion: 3,
        seatAcquired: false,
        retryAllowed: false,
      }),
    )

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
        draftSaveBeforeExit: saveSpy,
        draftAttemptSource: { sourceKind: 'commerce.invoice', sourceId: 'inv_src_X', settlementPartId: 'P3' },
      },
    })

    // Establish accepted pending o4 and edit P3.
    await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await nextTick()
    await nextTick()
    await wrapper.get('[data-testid="deal-draft-p3-input"]').setValue('P3 draft note')
    await nextTick()

    // Trigger exit dialog -> leave accepted o4 for reconciliation.
    expect(session.canSwitchScope()).toBe(false)
    await nextTick()
    await wrapper.get('[data-testid="deal-exit-keep-pending-btn"]').trigger('click')
    await nextTick()
    const leaveEv = wrapper.emitted('exitDraftResolved')?.[0]?.[0] as {
      decision: string
      serverAttemptPreserved: boolean
      attemptId: string | null
      localInputCleared: boolean
      commandsSent: number
    }
    expect(leaveEv).toMatchObject({
      decision: 'leave_for_reconciliation',
      serverAttemptPreserved: true,
      attemptId: ATTEMPT_O4,
      localInputCleared: true,
      commandsSent: 0,
    })

    // Re-establish pending o4 + P3 edit, start save at p7, switch A -> B -> A (p9), resolve stale p7 save.
    await wrapper.get('[data-testid="deal-draft-reconcile-btn"]').trigger('click')
    await nextTick()
    await nextTick()
    await wrapper.get('[data-testid="deal-draft-p3-input"]').setValue('P3 p7 draft')
    const vm = wrapper.vm as unknown as { saveDraftAndWaitBeforeExit: () => Promise<boolean> }
    const savePromise = vm.saveDraftAndWaitBeforeExit()

    session.$patch({ activeCompanyId: COMPANY_B, contextEpoch: 8, policyEpoch: 8 })
    await wrapper.setProps({ deal: DEAL_COMPANY_B })
    await nextTick()
    session.$patch({ activeCompanyId: COMPANY_A, contextEpoch: 9, policyEpoch: 9 })
    await wrapper.setProps({ deal: DEAL_A })
    await nextTick()

    delayedSave.resolve({ status: 'confirmed', attemptId: ATTEMPT_O4, companyId: COMPANY_A, policyEpoch: 7 })
    expect(await savePromise).toBe(false)
    expect((wrapper.get('[data-testid="deal-draft-p3-input"]').element as HTMLInputElement).value).toBe('')

    // Revocation immediately clears input and hides screen while reporting serverAttemptPreserved.
    await wrapper.get('[data-testid="deal-draft-p3-input"]').setValue('Secret P3 before revoke')
    session.suspendProtectedView('cross_tab_revoked')
    await nextTick()
    const revokeEv = wrapper.emitted('exitDraftRevoked')?.[0]?.[0] as {
      localInputCleared: boolean
      disclosedFieldsCount: number
      commandsSent: number
      effectsCount: number
    }
    expect(revokeEv).toMatchObject({
      localInputCleared: true,
      disclosedFieldsCount: 0,
      commandsSent: 0,
      effectsCount: 0,
    })
    expect(wrapper.text()).not.toContain('Secret P3 before revoke')

    wrapper.unmount()
  })
})
