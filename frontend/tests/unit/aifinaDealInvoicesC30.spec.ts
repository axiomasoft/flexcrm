import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import {
  createF1ReadActionHost,
  type F1ReadActionHandler,
} from '~/features/aifina/f1ReadActionReceiver'
import DealPanel, {
  type DealRecord,
  type DealStageSummary,
  type F1InvoicePdfLoader,
} from '~/features/sales/DealPanel.vue'
import { useSessionStore } from '~/stores/session.store'

const ACCOUNT_U = '01950000-0000-7000-8000-000000000001'
const USER_ID = '01950000-0000-7000-8000-000000000002'
const COMPANY_A = '01950000-0000-7000-8000-000000000010'
const COMPANY_B = '01950000-0000-7000-8000-000000000020'
const DEAL_D = '01950000-0000-7000-8000-000000000100'
const INV_183 = 'doc_183_inv_a'
const INV_184 = 'doc_184_inv_b'
const INV_P2 = 'doc_201_inv_page2'
const ROLE_ACCT = 'role_chief_accountant'
const ROLE_MGR = 'role_manager'
const PIPE_1 = '01950000-0000-7000-8000-000000000300'
const STAGE_NEW = '01950000-0000-7000-8000-000000000301'

const PDF_BYTES = new TextEncoder().encode(
  '%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n% Invoice 184 verified\n%%EOF\n',
)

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

function makeScopeKey(companyId = COMPANY_A, roleId = ROLE_ACCT, sessionEpoch = 1, contextEpoch = 1) {
  return JSON.stringify([ACCOUNT_U, companyId, roleId, sessionEpoch, contextEpoch])
}

function createDeferred<T>() {
  let resolve!: (value: T) => void
  let reject!: (reason?: unknown) => void
  const promise = new Promise<T>((res, rej) => {
    resolve = res
    reject = rej
  })
  return { promise, resolve, reject }
}

function setupSession(companyId = COMPANY_A, roleId = ROLE_ACCT) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.identity = { id: USER_ID, email: 'mgr@example.test', display_name: 'Manager' } as never
  session.activeAccountId = ACCOUNT_U
  session.activeCompanyId = companyId
  session.activeRoleId = roleId
  session.sessionEpoch = 1
  session.contextEpoch = 1
  session.hydrated = true
  return { pinia, session }
}

describe('C30: aifina_deal_postings_tab connected via C28 + C20 PDF (Z275, Z281-Z283)', () => {
  const createdUrls: string[] = []
  const revokedUrls: string[] = []

  beforeEach(() => {
    createdUrls.length = 0
    revokedUrls.length = 0
    Object.defineProperty(URL, 'createObjectURL', {
      configurable: true,
      value: vi.fn(() => {
        const url = `blob:flexcrm-c30/${createdUrls.length + 1}`
        createdUrls.push(url)
        return url
      }),
    })
    Object.defineProperty(URL, 'revokeObjectURL', {
      configurable: true,
      value: vi.fn((url: string) => {
        revokedUrls.push(url)
      }),
    })
  })

  afterEach(() => {
    document.body.innerHTML = ''
    vi.restoreAllMocks()
  })

  it('loads invoices via C28 (row 2 and beyond page 1), renders №184 + 250000 minor RUB, rejects repeated cursor, and has zero accounting commands (Z275)', async () => {
    const { pinia } = setupSession()
    const host = createF1ReadActionHost()
    const handler = vi.fn<F1ReadActionHandler>(async (req) => {
      if (req.cursor === 'cur_p2') {
        return {
          data: {
            invoices: [
              {
                invoiceId: INV_P2,
                number: '201',
                date: '2026-12-17',
                revision: '1',
                snapshot: 'r12',
                balance: { minor: '50000', currency: 'RUB' },
                allowedActions: ['view', 'open', 'pdf'],
              },
            ],
            nextCursor: 'cur_p2', // intentionally repeated on next click
          },
        }
      }
      return {
        data: {
          invoices: [
            {
              invoiceId: INV_183,
              number: '183',
              date: '2026-12-15',
              revision: '1',
              snapshot: 'r12',
              balance: { minor: '100000', currency: 'RUB' },
              allowedActions: ['view', 'open', 'pdf'],
            },
            {
              invoiceId: INV_184,
              number: '184',
              date: '2026-12-16',
              revision: '2',
              snapshot: 'r12',
              balance: { minor: '250000', currency: 'RUB' },
              allowedActions: ['view', 'open', 'pdf'],
            },
          ],
          nextCursor: 'cur_p2',
        },
      }
    })
    const unregister = host.register(handler, { scopeKey: makeScopeKey(), generation: 1 })

    const pdfLoader = vi.fn<F1InvoicePdfLoader>(async (req) => ({
      dealUuid: req.dealUuid,
      invoiceId: req.invoiceId,
      orgId: COMPANY_A,
      role: ROLE_ACCT,
      revision: req.revision,
      snapshot: req.snapshot,
      contentType: 'application/pdf',
      bytes: PDF_BYTES,
    }))

    const wrapper = mount(DealPanel, {
      attachTo: document.body,
      props: {
        deal: makeDeal(),
        stages: STAGES,
        lostReasons: [],
        canMoveStage: false,
        canEditDeal: false,
        f1InvoiceModuleInstalled: true,
        f1ReadActionHost: host,
        f1PdfLoader: pdfLoader,
        f1FilterLabel: 'Мои, декабрь',
        f1ReturnFilterKey: 'my_december',
      },
      global: { plugins: [pinia] },
    })
    await flushPromises()

    // Tab metadata, breadcrumbs, filter label, zero postings/creation commands.
    expect(wrapper.get('[data-testid="deal-f1-invoices-tab"]').attributes('data-placement-id')).toBe(
      'aifina_deal_postings_tab',
    )
    expect(wrapper.get('[data-testid="deal-f1-breadcrumbs"]').text()).toContain('Сделка')
    expect(wrapper.get('[data-testid="deal-f1-breadcrumbs"]').text()).toContain('Счета')
    expect(wrapper.get('[data-testid="deal-f1-filter-label"]').text()).toContain('Мои, декабрь')
    expect(wrapper.text()).not.toContain('Создать поступление')
    expect(wrapper.text()).not.toContain('new_receipt')
    expect(wrapper.text()).not.toContain('Проводки')
    expect(wrapper.text()).not.toContain('ledger.manual_memo')

    // Second row №184 from 2026-12-16 with 250000 minor RUB to pay.
    const row184 = wrapper.get(`[data-f1-invoice-id="${INV_184}"]`)
    expect(row184.text()).toContain('№184')
    expect(row184.text()).toContain('2026-12-16')
    expect(row184.text()).toContain('250000')
    expect(row184.text()).toContain('копеек к оплате')

    // Load page 2 via cursor.
    await wrapper.get('[data-testid="deal-f1-load-more"]').trigger('click')
    await flushPromises()
    expect(wrapper.find(`[data-f1-invoice-id="${INV_P2}"]`).exists()).toBe(true)

    // Open C20 inline PDF for page-2 invoice and close it restoring focus to row.
    await wrapper.get(`[data-f1-invoice-pdf-id="${INV_P2}"]`).trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-testid="deal-f1-pdf-viewer"]').attributes('data')).toBe(createdUrls[0])
    await wrapper.get('[data-testid="deal-f1-pdf-close"]').trigger('click')
    await flushPromises()
    expect(revokedUrls).toContain(createdUrls[0])
    expect(document.activeElement?.getAttribute('data-f1-invoice-id')).toBe(INV_P2)

    // Clicking load-more again with repeated cursor cur_p2 triggers repeated_cursor guard.
    await wrapper.get('[data-testid="deal-f1-load-more"]').trigger('click')
    await flushPromises()
    const blocked = wrapper.emitted('f1NavigationBlocked') ?? []
    expect(blocked.some((args) => (args[0] as { reason: string }).reason === 'repeated_cursor')).toBe(true)

    // Open b and verify no raw vault:// link leak in DOM.
    await row184.trigger('click')
    expect(wrapper.html()).not.toContain('vault://')
    const opened = wrapper.emitted('openLegacyInvoiceRoute') ?? []
    expect(opened.length).toBe(1)

    unregister()
    wrapper.unmount()
  })

  it('revokes open PDF and hides list immediately when seat/module is revoked or C28 receiver disconnects (Z275, Z281)', async () => {
    const { pinia } = setupSession()
    const host = createF1ReadActionHost()
    const unregister = host.register(
      async () => ({
        data: {
          invoices: [
            {
              invoiceId: INV_184,
              number: '184',
              date: '2026-12-16',
              revision: '2',
              snapshot: 'r12',
              balance: { minor: '250000', currency: 'RUB' },
              allowedActions: ['view', 'open', 'pdf'],
            },
          ],
        },
      }),
      { scopeKey: makeScopeKey(), generation: 1 },
    )

    const pdfLoader = vi.fn<F1InvoicePdfLoader>(async (req) => ({
      dealUuid: req.dealUuid,
      invoiceId: req.invoiceId,
      orgId: COMPANY_A,
      role: ROLE_ACCT,
      revision: req.revision,
      snapshot: req.snapshot,
      contentType: 'application/pdf',
      bytes: PDF_BYTES,
    }))

    const wrapper = mount(DealPanel, {
      attachTo: document.body,
      props: {
        deal: makeDeal(),
        stages: STAGES,
        lostReasons: [],
        canMoveStage: false,
        canEditDeal: false,
        f1InvoiceModuleInstalled: true,
        f1ReadActionHost: host,
        f1PdfLoader: pdfLoader,
      },
      global: { plugins: [pinia] },
    })
    await flushPromises()

    await wrapper.get(`[data-f1-invoice-pdf-id="${INV_184}"]`).trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-testid="deal-f1-pdf-viewer"]').exists()).toBe(true)

    // Remove seat/module while PDF viewer is open.
    await wrapper.setProps({ f1InvoiceModuleInstalled: false })
    await nextTick()
    await flushPromises()
    expect(wrapper.find('[data-testid="deal-f1-invoices-list"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="deal-f1-pdf-panel"]').exists()).toBe(false)
    expect(revokedUrls).toContain(createdUrls[0])

    // Re-grant module, disconnect C28 receiver -> fails closed as receiver_unavailable.
    unregister()
    await wrapper.setProps({ f1InvoiceModuleInstalled: true })
    await flushPromises()
    expect(wrapper.find('[data-testid="deal-f1-invoices-list"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="deal-f1-invoices-error"]').exists()).toBe(true)
    const blocked = wrapper.emitted('f1NavigationBlocked') ?? []
    expect(blocked.some((args) => (args[0] as { reason: string }).reason === 'receiver_unavailable')).toBe(true)

    wrapper.unmount()
  })

  it('handles 403, bfcache pageshow wakeup, and ignores stale delayed responses after role/company switch (Z282, Z283)', async () => {
    const { pinia, session } = setupSession()
    const host = createF1ReadActionHost()
    const first = createDeferred<unknown>()
    let callCount = 0

    let unregister = host.register(
      async () => {
        callCount++
        if (callCount === 1) return first.promise
        throw Object.assign(new Error('Forbidden'), { status: 403 })
      },
      { scopeKey: makeScopeKey(COMPANY_A, ROLE_ACCT, 1, 1), generation: 1 },
    )

    const wrapper = mount(DealPanel, {
      attachTo: document.body,
      props: {
        deal: makeDeal(),
        stages: STAGES,
        lostReasons: [],
        canMoveStage: false,
        canEditDeal: false,
        f1InvoiceModuleInstalled: true,
        f1ReadActionHost: host,
      },
      global: { plugins: [pinia] },
    })
    await flushPromises()
    expect(callCount).toBe(1)

    // Switch company/role/epoch before delayed response ("Кедр") resolves.
    unregister()
    session.activeCompanyId = COMPANY_B
    session.activeRoleId = ROLE_MGR
    session.contextEpoch = 2
    unregister = host.register(
      async () => ({
        data: {
          invoices: [
            {
              invoiceId: 'doc_port_900',
              number: '900',
              date: '2026-12-18',
              balance: { minor: '15000', currency: 'RUB' },
              allowedActions: ['view', 'open'],
            },
          ],
        },
      }),
      { scopeKey: makeScopeKey(COMPANY_B, ROLE_MGR, 1, 2), generation: 2 },
    )
    await nextTick()
    await flushPromises()

    expect(wrapper.find('[data-f1-invoice-id="doc_port_900"]').exists()).toBe(true)

    // Resolve stale delayed first response ("Кедр"); MUST NOT replace fresh row "Порт".
    first.resolve({
      data: {
        invoices: [
          { invoiceId: 'doc_kedr_old', number: '1', date: '2026-11-01', allowedActions: ['view'] },
        ],
      },
    })
    await flushPromises()
    expect(wrapper.find('[data-f1-invoice-id="doc_kedr_old"]').exists()).toBe(false)
    expect(wrapper.find('[data-f1-invoice-id="doc_port_900"]').exists()).toBe(true)

    // 403 on refresh clears list cleanly and shows forbidden alert.
    unregister()
    unregister = host.register(
      async () => {
        throw Object.assign(new Error('Forbidden'), { status: 403 })
      },
      { scopeKey: makeScopeKey(COMPANY_B, ROLE_MGR, 1, 2), generation: 2 },
    )
    await wrapper.get('[data-testid="deal-f1-refresh-btn"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="deal-f1-invoices-list"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="deal-f1-invoices-forbidden"]').exists()).toBe(true)

    // bfcache pageshow wakeup triggers re-read automatically.
    const wakeupFn = vi.fn<F1ReadActionHandler>(async () => ({
      data: {
        invoices: [
          { invoiceId: INV_184, number: '184', date: '2026-12-16', allowedActions: ['view', 'open'] },
        ],
      },
    }))
    unregister()
    unregister = host.register(wakeupFn, {
      scopeKey: makeScopeKey(COMPANY_B, ROLE_MGR, 1, 2),
      generation: 2,
    })
    const pageShow = new Event('pageshow') as PageTransitionEvent
    Object.defineProperty(pageShow, 'persisted', { value: true })
    window.dispatchEvent(pageShow)
    await flushPromises()
    expect(wakeupFn).toHaveBeenCalledTimes(1)
    expect(wrapper.find(`[data-f1-invoice-id="${INV_184}"]`).exists()).toBe(true)

    unregister()
    wrapper.unmount()
  })
})
