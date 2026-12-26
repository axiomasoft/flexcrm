import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import DealPanel, { type DealInvoiceLinkItem, type DealRecord } from '~/features/sales/DealPanel.vue'
import {
  buildF1ScopeKey,
  convertEmbedInvoiceFormRouteToHost,
  parseHostInvoiceFormRoute,
  readDealReturnContext,
  resolveHostInvoiceFormTarget,
  type F1InvoiceOpenTarget,
  type HostInvoiceVerifier,
} from '~/core/navigation/verticals'
import { useSessionStore } from '~/stores/session.store'

const ACCOUNT_ID = '01940000-0000-7000-8000-000000000001'
const COMPANY_A = '01940000-0000-7000-8000-000000000002'
const ROLE_ID = '01940000-0000-7000-8000-0000000000bb'
const USER_ID = '01940000-0000-7000-8000-0000000000aa'
const DEAL_D = '01940000-0000-7000-8000-000000000012'
const INVOICE_B = 'inv_184'

const DEAL: DealRecord = {
  id: DEAL_D,
  pipeline_id: '01940000-0000-7000-8000-000000000050',
  stage_id: '01940000-0000-7000-8000-000000000051',
  status: 'open',
  title: 'Сделка D',
  amount_minor: '550000',
  currency: 'RUB',
  version: 4,
}

const INVOICE_ROW_B: DealInvoiceLinkItem = {
  invoiceId: INVOICE_B,
  number: '184',
  date: '26.12.2026',
  revision: 'r12',
  snapshot: 'snap-r12',
  balanceMinor: '250000',
  currency: 'RUB',
  allowedActions: ['view'],
}

const TARGET_B: F1InvoiceOpenTarget = {
  kind: 'invoice',
  dealUuid: DEAL_D,
  invoiceId: INVOICE_B,
  orgId: COMPANY_A,
  role: ROLE_ID,
  snapshot: 'snap-r12',
  revision: 'r12',
  version: 'v1',
}

function makeSession(mappingVersion = 3) {
  const session = useSessionStore()
  session.$patch({
    activeAccountId: ACCOUNT_ID,
    activeCompanyId: COMPANY_A,
    activeRoleId: ROLE_ID,
    sessionEpoch: 1,
    contextEpoch: 7,
    mappingVersion,
    identity: {
      id: USER_ID,
      email: 'manager@example.test',
      display_name: 'Manager',
    } as never,
  })
  return session
}

function makeVerifier(overrides?: Partial<HostInvoiceVerifier>): {
  verifier: HostInvoiceVerifier
  confirmCalls: number
  readCalls: number
} {
  const state = { confirmCalls: 0, readCalls: 0 }
  const verifier: HostInvoiceVerifier = {
    async confirmDealLinks() {
      state.confirmCalls++
      return { status: 'ok', links: [{ dealUuid: DEAL_D, orgId: COMPANY_A, role: ROLE_ID }] }
    },
    async readInvoice() {
      state.readCalls++
      return { status: 'ok', target: TARGET_B }
    },
    ...overrides,
  }
  return {
    verifier,
    get confirmCalls() {
      return state.confirmCalls
    },
    get readCalls() {
      return state.readCalls
    },
  }
}

describe('C40a Z285 F2 read-only invoice form navigation', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    window.sessionStorage.clear()
  })

  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('opens read-only form for invoice b (250000 RUB, r12) and returns focus to row b with zero effects', async () => {
    const fetchSpy = vi.spyOn(globalThis, 'fetch')
    const session = makeSession(3)
    const wrapper = mount(DealPanel, {
      attachTo: document.body,
      props: {
        deal: DEAL,
        stages: [],
        lostReasons: [],
        canMoveStage: false,
        canEditDeal: false,
        f1InvoiceModuleInstalled: true,
        f1InvoiceRows: [INVOICE_ROW_B],
        f1ActiveInvoiceId: INVOICE_B,
        f1ReturnFilterKey: 'my_december',
      },
    })

    const openBtn = wrapper.get(`[data-f1-invoice-form-id="${INVOICE_B}"]`)
    await openBtn.trigger('click')
    await nextTick()

    expect(wrapper.find('[data-testid="deal-f2-form-panel"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="deal-f2-form-balance"]').text()).toContain('250000')
    expect(wrapper.get('[data-testid="deal-f2-form-balance"]').text()).toContain('RUB')

    const emitted = wrapper.emitted('openInvoiceForm')
    expect(emitted).toHaveLength(1)
    const ev = emitted![0]![0] as {
      route: { path: string; query: Record<string, string> }
      historyMode: string
      confirmInvoiceBlocked: boolean
      effectsCount: number
      intentsCreated: number
      draftsCreated: number
      leasesAcquired: number
      dispatchesSent: number
      returnContext: { returnKey: string; scopeKey: string }
    }
    expect(ev.route.path).toBe(`/vertical/aifina/invoices/${INVOICE_B}/form`)
    expect(ev.historyMode).toBe('push')
    expect(ev.confirmInvoiceBlocked).toBe(false)
    expect(ev.effectsCount).toBe(0)
    expect(ev.intentsCreated).toBe(0)
    expect(ev.draftsCreated).toBe(0)
    expect(ev.leasesAcquired).toBe(0)
    expect(ev.dispatchesSent).toBe(0)
    expect(ev.returnContext.scopeKey).toBe(buildF1ScopeKey({ ...session.f1ScopeDescriptor, mappingVersion: 3 }))

    // Close form -> focus restored to invoice row b
    await wrapper.get('[data-testid="deal-f2-form-close"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="deal-f2-form-panel"]').exists()).toBe(false)
    expect((document.activeElement as HTMLElement | null)?.dataset.f1InvoiceId).toBe(INVOICE_B)
    expect(fetchSpy).not.toHaveBeenCalled()

    wrapper.unmount()
  })

  it('strips confirmInvoice and normalizes legacy URL with single replace transition and zero effects', async () => {
    makeSession(3)
    const converted = convertEmbedInvoiceFormRouteToHost(
      `/app/accounting/invoices/${INVOICE_B}?dealUuid=${DEAL_D}&revision=r12&snapshot=snap-r12&confirmInvoice=true`,
      { expectedOrgId: COMPANY_A, expectedRoleId: ROLE_ID },
    )
    expect(converted).not.toBeNull()
    expect(converted!.route.path).toBe(`/vertical/aifina/invoices/${INVOICE_B}/form`)
    expect(converted!.historyMode).toBe('replace')
    expect(converted!.strippedConfirmInvoice).toBe(true)
    expect(converted!.effectsCount).toBe(0)
    expect(converted!.route.query.confirmInvoice).toBeUndefined()

    const wrapper = mount(DealPanel, {
      attachTo: document.body,
      props: {
        deal: DEAL,
        stages: [],
        lostReasons: [],
        canMoveStage: false,
        canEditDeal: false,
        f1InvoiceModuleInstalled: true,
        f1InvoiceRows: [INVOICE_ROW_B],
      },
    })

    const vm = wrapper.vm as unknown as {
      openInvoiceReadForm: (
        inv: DealInvoiceLinkItem,
        opts?: { rawPath?: string; confirmInvoice?: boolean },
      ) => boolean
    }
    const ok = vm.openInvoiceReadForm(INVOICE_ROW_B, {
      rawPath: `/app/accounting/invoices/${INVOICE_B}?dealUuid=${DEAL_D}&confirmInvoice=1`,
      confirmInvoice: true,
    })
    await nextTick()

    expect(ok).toBe(true)
    expect(wrapper.get('[data-testid="deal-f2-form-notice"]').text()).toContain('confirmInvoice')
    const ev = wrapper.emitted('openInvoiceForm')![0]![0] as {
      historyMode: string
      confirmInvoiceBlocked: boolean
      effectsCount: number
    }
    expect(ev.historyMode).toBe('replace')
    expect(ev.confirmInvoiceBlocked).toBe(true)
    expect(ev.effectsCount).toBe(0)

    wrapper.unmount()
  })

  it('closes old form immediately on m3 mappingVersion change with zero stale renders and invalidates return context', async () => {
    const session = makeSession(3)
    const wrapper = mount(DealPanel, {
      attachTo: document.body,
      props: {
        deal: DEAL,
        stages: [],
        lostReasons: [],
        canMoveStage: false,
        canEditDeal: false,
        f1InvoiceModuleInstalled: true,
        f1InvoiceRows: [INVOICE_ROW_B],
      },
    })

    await wrapper.get(`[data-f1-invoice-form-id="${INVOICE_B}"]`).trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="deal-f2-form-balance"]').exists()).toBe(true)

    const ev = wrapper.emitted('openInvoiceForm')![0]![0] as { returnContext: { returnKey: string } }
    // Valid under m3=3
    expect(
      readDealReturnContext(ev.returnContext.returnKey, { ...session.f1ScopeDescriptor, mappingVersion: 3 }, 7),
    ).not.toBeNull()

    // m3 changes from 3 -> 4 (mapping swap)
    session.mappingVersion = 4
    await nextTick()

    expect(wrapper.find('[data-testid="deal-f2-form-balance"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="deal-f2-form-panel"]').attributes('data-state')).toBe('blocked')
    expect(wrapper.get('[data-testid="deal-f2-form-notice"]').text()).toContain('Выберите компанию заново')
    expect(
      readDealReturnContext(ev.returnContext.returnKey, { ...session.f1ScopeDescriptor, mappingVersion: 4 }, 7),
    ).toBeNull()

    const blocked = wrapper.emitted('f1NavigationBlocked')
    expect(blocked?.[0]?.[0]).toEqual({ reason: 'mapping_mismatch', eventName: 'invoice-form' })

    wrapper.unmount()
  })

  it('resolves direct F2 form route, blocks stale m3 before/during fetch, and parses route strictly', async () => {
    expect(parseHostInvoiceFormRoute(`/vertical/aifina/invoices/${INVOICE_B}/form`)).toEqual({
      invoiceId: INVOICE_B,
    })
    expect(parseHostInvoiceFormRoute('/vertical/aifina/invoices/new/form')).toBeNull()

    const session = makeSession(3)
    const { verifier } = makeVerifier()

    // Authorized direct entry without confirmInvoice -> push
    const okRes = await resolveHostInvoiceFormTarget({
      path: `/vertical/aifina/invoices/${INVOICE_B}/form`,
      query: { deal: DEAL_D, revision: 'r12', snapshot: 'snap-r12' },
      scope: { ...session.f1ScopeDescriptor, mappingVersion: 3 },
      expectedMappingVersion: 3,
      clientGeneration: 7,
      installedVerticals: ['aifina'],
      verifier,
      isCurrent: () => session.mappingVersion === 3,
    })
    expect(okRes.status).toBe('authorized')
    if (okRes.status === 'authorized') {
      expect(okRes.historyMode).toBe('push')
      expect(okRes.confirmInvoiceBlocked).toBe(false)
      expect(okRes.effectsCount).toBe(0)
    }

    // With confirmInvoice -> replace + blocked flag + zero effects
    const confirmRes = await resolveHostInvoiceFormTarget({
      path: `/vertical/aifina/invoices/${INVOICE_B}/form`,
      query: { deal: DEAL_D, revision: 'r12', confirmInvoice: 'true' },
      scope: { ...session.f1ScopeDescriptor, mappingVersion: 3 },
      expectedMappingVersion: 3,
      clientGeneration: 7,
      installedVerticals: ['aifina'],
      verifier,
      isCurrent: () => session.mappingVersion === 3,
    })
    expect(confirmRes.status).toBe('authorized')
    expect(confirmRes.historyMode).toBe('replace')
    expect(confirmRes.confirmInvoiceBlocked).toBe(true)
    expect(confirmRes.effectsCount).toBe(0)

    // m3 mismatch before call -> mapping_mismatch + company_picker + zero gateway calls
    const mismatchVerifier = makeVerifier()
    const mmRes = await resolveHostInvoiceFormTarget({
      path: `/vertical/aifina/invoices/${INVOICE_B}/form`,
      query: { deal: DEAL_D, confirmInvoice: 'true' },
      scope: { ...session.f1ScopeDescriptor, mappingVersion: 4 },
      expectedMappingVersion: 3,
      clientGeneration: 7,
      installedVerticals: ['aifina'],
      verifier: mismatchVerifier.verifier,
      isCurrent: () => true,
    })
    expect(mmRes.status).toBe('mapping_mismatch')
    expect(mmRes.fallback).toBe('company_picker')
    expect(mmRes.removeFromHistory).toBe(true)
    expect(mmRes.effectsCount).toBe(0)
    expect(mismatchVerifier.confirmCalls).toBe(0)
    expect(mismatchVerifier.readCalls).toBe(0)

    // m3 changes mid-flight -> stale_generation, zero old form rendered
    const inflightVerifier = makeVerifier({
      async readInvoice() {
        session.mappingVersion = 4
        return { status: 'ok', target: TARGET_B }
      },
    })
    const staleRes = await resolveHostInvoiceFormTarget({
      path: `/vertical/aifina/invoices/${INVOICE_B}/form`,
      query: { deal: DEAL_D },
      scope: { ...session.f1ScopeDescriptor, mappingVersion: 3 },
      expectedMappingVersion: 3,
      clientGeneration: 7,
      installedVerticals: ['aifina'],
      verifier: inflightVerifier.verifier,
      isCurrent: () => session.mappingVersion === 3,
    })
    expect(staleRes.status).toBe('stale_generation')
    expect(staleRes.effectsCount).toBe(0)
  })
})
