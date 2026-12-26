import { mount, flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'

vi.mock('~/components/ui/controls', async () => {
  const actual = await vi.importActual<typeof import('~/components/ui/controls')>(
    '~/components/ui/controls',
  )
  const { defineComponent: def, h: create } = await import('vue')
  const FakeInput = def({
    name: 'FxInput',
    inheritAttrs: true,
    props: {
      value: { type: String, default: '' },
      placeholder: { type: String, default: '' },
      disabled: Boolean,
    },
    emits: ['update:value'],
    setup(props, { emit, attrs }) {
      return () =>
        create('input', {
          ...attrs,
          type: 'text',
          value: props.value,
          placeholder: props.placeholder,
          disabled: props.disabled,
          onInput: (event: Event) => emit('update:value', (event.target as HTMLInputElement).value),
        })
    },
  })
  return { ...actual, FxInput: FakeInput }
})

import DealPanel, {
  type DealInvoiceLinkItem,
  type DealRecord,
  type DealStageSummary,
  type F1InvoicePdfLoader,
  type F1InvoicePdfResponse,
} from '~/features/sales/DealPanel.vue'
import { useSessionStore } from '~/stores/session.store'

const ACCOUNT_U = '01950000-0000-7000-8000-000000000001'
const USER_ID = '01950000-0000-7000-8000-000000000002'
const COMPANY_A = '01950000-0000-7000-8000-000000000010'
const COMPANY_B = '01950000-0000-7000-8000-000000000020'
const DEAL_D = '01950000-0000-7000-8000-000000000100'
const INV_A = 'doc_183_inv_a'
const INV_B = 'doc_184_inv_b'
const INV_NO_PDF = 'doc_185_no_pdf'
const ROLE_ACCT = 'role_chief_accountant'
const ROLE_MGR = 'role_manager'
const PIPE_1 = '01950000-0000-7000-8000-000000000300'
const STAGE_NEW = '01950000-0000-7000-8000-000000000301'

const PDF_B_BYTES = new TextEncoder().encode(
  '%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n% Invoice B 184 verified\n%%EOF\n',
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

const ROWS: DealInvoiceLinkItem[] = [
  {
    invoiceId: INV_A,
    number: '183',
    date: '2026-12-15',
    revision: '1',
    snapshot: 'v1:7:snap1',
    allowedActions: ['view', 'open', 'pdf'],
  },
  {
    invoiceId: INV_B,
    number: '184',
    date: '2026-12-16',
    revision: '2',
    snapshot: 'v1:7:snap1',
    allowedActions: ['view', 'open', 'pdf'],
  },
  {
    invoiceId: INV_NO_PDF,
    number: '185',
    date: '2026-12-16',
    revision: '1',
    snapshot: 'v1:7:snap1',
    allowedActions: ['view', 'open'],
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

function setupSession(companyId: string, roleId: string) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.identity = { id: USER_ID, fullName: 'User U', email: 'u@example.test' }
  session.accounts = [
    {
      account_id: ACCOUNT_U,
      slug: 'tenant-u',
      display_name: 'Тенант U',
      last_company_id: companyId,
      role_code: 'chief_accountant',
      status: 'active',
    },
  ]
  session.activeAccountId = ACCOUNT_U
  session.activeCompanyId = companyId
  session.activeRoleId = roleId
  session.sessionEpoch = 1
  session.contextEpoch = 1
  session.hydrated = true
  return { pinia, session }
}

function validPdfResponse(overrides: Partial<F1InvoicePdfResponse> = {}): F1InvoicePdfResponse {
  return {
    dealUuid: DEAL_D,
    invoiceId: INV_B,
    orgId: COMPANY_A,
    role: ROLE_ACCT,
    revision: '2',
    snapshot: 'v1:7:snap1',
    contentType: 'application/pdf',
    bytes: PDF_B_BYTES,
    ...overrides,
  }
}

describe('C20b Z265 in-host F1 PDF viewer in DealPanel', () => {
  const createdUrls: string[] = []
  const revokedUrls: string[] = []
  let urlSeq = 0

  beforeEach(() => {
    setupSession(COMPANY_A, ROLE_ACCT)
    createdUrls.length = 0
    revokedUrls.length = 0
    urlSeq = 0
    vi.stubGlobal(
      'URL',
      Object.assign(URL, {
        createObjectURL: vi.fn(() => {
          const url = `blob:https://crm.local/pdf-${++urlSeq}`
          createdUrls.push(url)
          return url
        }),
        revokeObjectURL: vi.fn((url: string) => {
          revokedUrls.push(url)
        }),
      }),
    )
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  function mountPanel(f1PdfLoader?: F1InvoicePdfLoader, rows = ROWS) {
    return mount(DealPanel, {
      attachTo: document.body,
      props: {
        deal: makeDeal(),
        stages: STAGES,
        lostReasons: [],
        canMoveStage: false,
        canEditDeal: false,
        f1InvoiceModuleInstalled: true,
        f1InvoiceRows: rows,
        f1PdfLoader,
      },
    })
  }

  it('opens verified invoice B PDF inline, revokes object URL on close, and restores focus to row B', async () => {
    const loader = vi.fn<F1InvoicePdfLoader>(async () => validPdfResponse())
    const wrapper = mountPanel(loader)

    // Row without 'pdf' action offers no PDF button and explains how to request the document.
    expect(wrapper.find(`[data-f1-invoice-pdf-id="${INV_NO_PDF}"]`).exists()).toBe(false)
    expect(wrapper.find(`[data-f1-invoice-pdf-unavailable="${INV_NO_PDF}"]`).text()).toContain('ответственного')

    // No vault:// links exist anywhere in the panel DOM.
    expect(wrapper.html()).not.toContain('vault://')

    await wrapper.find(`[data-f1-invoice-pdf-id="${INV_B}"]`).trigger('click')
    await flushPromises()
    await nextTick()

    expect(loader).toHaveBeenCalledTimes(1)
    expect(loader.mock.calls[0]?.[0]).toEqual({
      dealUuid: DEAL_D,
      invoiceId: INV_B,
      revision: '2',
      snapshot: 'v1:7:snap1',
    })
    const viewer = wrapper.find('[data-testid="deal-f1-pdf-viewer"]')
    expect(viewer.exists()).toBe(true)
    expect(viewer.attributes('type')).toBe('application/pdf')
    expect(viewer.attributes('data')).toBe('blob:https://crm.local/pdf-1')
    expect(wrapper.html()).not.toContain('vault://')

    // Close PDF via button -> revokes object URL, removes viewer, restores focus to row B, zero effects.
    await wrapper.find('[data-testid="deal-f1-pdf-close"]').trigger('click')
    await nextTick()
    expect(revokedUrls).toEqual(['blob:https://crm.local/pdf-1'])
    expect(wrapper.find('[data-testid="deal-f1-pdf-viewer"]').exists()).toBe(false)
    expect((document.activeElement as HTMLElement | null)?.dataset.f1InvoiceId).toBe(INV_B)
    const closedEvents = wrapper.emitted('pdfViewerClosed')
    expect(closedEvents?.at(-1)?.[0]).toMatchObject({
      dealUuid: DEAL_D,
      invoiceId: INV_B,
      focusTarget: 'row',
      effectsCount: 0,
    })

    wrapper.unmount()
  })

  it('rejects vault:// and external schemes, wrong attachment A, invalid bytes, and forbidden 403 without stale thumbnails', async () => {
    const loader = vi.fn<F1InvoicePdfLoader>()
    const wrapper = mountPanel(loader)
    const vm = wrapper.vm as unknown as {
      openInvoicePdf: (opts: { invoiceId: string; rawUrl?: unknown }) => Promise<boolean>
      pdfViewerState: { state: string; hasObjectUrl: boolean; objectUrl: string | null }
    }

    // 1. Open valid B first so we verify subsequent failures clear any prior thumbnail/object URL.
    loader.mockResolvedValueOnce(validPdfResponse())
    expect(await vm.openInvoicePdf({ invoiceId: INV_B })).toBe(true)
    await nextTick()
    expect(wrapper.find('[data-testid="deal-f1-pdf-viewer"]').exists()).toBe(true)

    // 2. Z265: vault:// reference rejected immediately; old object URL revoked and viewer cleared.
    expect(await vm.openInvoicePdf({ invoiceId: INV_B, rawUrl: 'vault://secret/doc-b' })).toBe(false)
    await nextTick()
    expect(revokedUrls).toEqual(['blob:https://crm.local/pdf-1'])
    expect(wrapper.find('[data-testid="deal-f1-pdf-viewer"]').exists()).toBe(false)
    expect(wrapper.html()).not.toContain('vault://')

    // 3. Upstream returns link to attachment A (wrong invoiceId) -> fail closed, 0 object URLs created.
    loader.mockResolvedValueOnce(validPdfResponse({ invoiceId: INV_A }))
    expect(await vm.openInvoicePdf({ invoiceId: INV_B })).toBe(false)
    expect(createdUrls).toHaveLength(1)
    expect(wrapper.find('[data-testid="deal-f1-pdf-viewer"]').exists()).toBe(false)

    // 4. Upstream returns externalUrl -> fail closed.
    loader.mockResolvedValueOnce(validPdfResponse({ externalUrl: 'vault://sha256/abc' }))
    expect(await vm.openInvoicePdf({ invoiceId: INV_B })).toBe(false)
    expect(createdUrls).toHaveLength(1)

    // 5. Wrong Content-Type / HTML body -> fail closed.
    loader.mockResolvedValueOnce(validPdfResponse({ contentType: 'text/html', bytes: new TextEncoder().encode('<html></html>') }))
    expect(await vm.openInvoicePdf({ invoiceId: INV_B })).toBe(false)
    expect(createdUrls).toHaveLength(1)

    // 6. Revoked permission (403) -> forbidden state + contact hint + no bytes.
    loader.mockRejectedValueOnce(Object.assign(new Error('Forbidden'), { status: 403 }))
    expect(await vm.openInvoicePdf({ invoiceId: INV_B })).toBe(false)
    await nextTick()
    expect(vm.pdfViewerState.state).toBe('forbidden')
    expect(vm.pdfViewerState.hasObjectUrl).toBe(false)
    expect(wrapper.find('[data-testid="deal-f1-pdf-notice"]').text()).toContain('ответственного')

    // 7. Re-check after permission restored -> opens verified B again.
    loader.mockResolvedValueOnce(validPdfResponse())
    expect(await vm.openInvoicePdf({ invoiceId: INV_B })).toBe(true)
    await nextTick()
    expect(wrapper.find('[data-testid="deal-f1-pdf-viewer"]').attributes('data')).toBe('blob:https://crm.local/pdf-2')

    wrapper.unmount()
    expect(revokedUrls).toContain('blob:https://crm.local/pdf-2')
  })

  it('aborts in-flight stream, drops late replies, and clears thumbnail on role switch', async () => {
    let resolveLate!: (val: F1InvoicePdfResponse) => void
    const loader = vi.fn<F1InvoicePdfLoader>(
      () => new Promise<F1InvoicePdfResponse>((resolve) => { resolveLate = resolve }),
    )
    const wrapper = mountPanel(loader)
    const vm = wrapper.vm as unknown as {
      openInvoicePdf: (opts: { invoiceId: string }) => Promise<boolean>
      abortInvoicePdf: () => void
      pdfViewerState: { state: string; hasObjectUrl: boolean }
    }

    const pending = vm.openInvoicePdf({ invoiceId: INV_B })
    const signal = loader.mock.calls[0]?.[1]
    expect(signal?.aborted).toBe(false)
    vm.abortInvoicePdf()
    expect(signal?.aborted).toBe(true)
    resolveLate(validPdfResponse())
    expect(await pending).toBe(false)
    expect(createdUrls).toHaveLength(0)

    // Open PDF, then switch role -> object URL revoked and viewer removed immediately.
    loader.mockResolvedValueOnce(validPdfResponse())
    expect(await vm.openInvoicePdf({ invoiceId: INV_B })).toBe(true)
    await nextTick()
    expect(wrapper.find('[data-testid="deal-f1-pdf-viewer"]').exists()).toBe(true)

    const session = useSessionStore()
    session.activeRoleId = ROLE_MGR
    session.activeCompanyId = COMPANY_B
    session.contextEpoch = 2
    await nextTick()
    expect(revokedUrls).toEqual(['blob:https://crm.local/pdf-1'])
    expect(wrapper.find('[data-testid="deal-f1-pdf-viewer"]').exists()).toBe(false)
    expect(vm.pdfViewerState.hasObjectUrl).toBe(false)

    wrapper.unmount()
  })

  it('falls back to list focus when row B disappeared after closing PDF viewer', async () => {
    const loader = vi.fn<F1InvoicePdfLoader>(async () => validPdfResponse())
    const wrapper = mountPanel(loader)
    await wrapper.find(`[data-f1-invoice-pdf-id="${INV_B}"]`).trigger('click')
    await flushPromises()
    await nextTick()

    await wrapper.setProps({ f1InvoiceRows: ROWS.filter((r) => r.invoiceId !== INV_B) })
    await nextTick()
    await wrapper.find('[data-testid="deal-f1-pdf-close"]').trigger('click')
    await nextTick()

    const listEl = wrapper.find('[data-testid="deal-f1-invoices-list"]').element
    expect(document.activeElement).toBe(listEl)
    const closedEvents = wrapper.emitted('pdfViewerClosed')
    expect(closedEvents?.at(-1)?.[0]).toMatchObject({ focusTarget: 'list', effectsCount: 0 })
    wrapper.unmount()
  })
})
