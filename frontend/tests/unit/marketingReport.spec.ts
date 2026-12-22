import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import {
  AttributionTable,
  CampaignReport,
  MarketingScreen,
  buildDeliveryReasonLabel,
  buildDeliveryStateLabel,
  buildDiagnosticLabel,
  computeDeliverySummaryFromItems,
  computeStageConversionLabel,
  extractReportReconciliation,
  formatCurrencyAmounts,
  type CampaignAttributionReport,
  type CampaignDeliveryItem,
  type CampaignRecord,
  type SegmentEvaluationResult,
  type SegmentRecord,
} from '~/features/marketing'
import { clearServerQueryCache, setApiRuntime } from '~/core/api/clientSingleton'
import { createMockTransport } from '~/core/api/mockTransport'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import { useSessionStore } from '~/stores/session.store'

const UUID_LIST = '0193f1a0-0000-7000-8000-000000000100'
const UUID_SEG_1 = '0193f1a0-0000-7000-8000-000000000201'
const UUID_CAMP_1 = '0193f1a0-0000-7000-8000-000000000501'
const UUID_CAMP_2 = '0193f1a0-0000-7000-8000-000000000502'
const UUID_R1 = '0193f1a0-0000-7000-8000-000000000601'
const UUID_R2 = '0193f1a0-0000-7000-8000-000000000602'
const UUID_R3 = '0193f1a0-0000-7000-8000-000000000603'
const UUID_R4 = '0193f1a0-0000-7000-8000-000000000604'
const UUID_A1 = '0193f1a0-0000-7000-8000-000000000701'
const UUID_A2 = '0193f1a0-0000-7000-8000-000000000702'
const UUID_A3 = '0193f1a0-0000-7000-8000-000000000703'
const UUID_REQ_1 = '0193f1a0-0000-7000-8000-000000000801'
const UUID_REQ_2 = '0193f1a0-0000-7000-8000-000000000802'
const UUID_CLICK_1 = '0193f1a0-0000-7000-8000-000000000901'
const UUID_CLICK_2 = '0193f1a0-0000-7000-8000-000000000902'
const UUID_DEAL_1 = '0193f1a0-0000-7000-8000-000000000951'

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

function getHeader(init: RequestInit | undefined, name: string): string | undefined {
  if (!init?.headers) return undefined
  if (init.headers instanceof Headers) return init.headers.get(name) ?? undefined
  if (Array.isArray(init.headers)) {
    const found = init.headers.find(([k]) => k.toLowerCase() === name.toLowerCase())
    return found?.[1]
  }
  const record = init.headers as Record<string, string>
  const key = Object.keys(record).find((k) => k.toLowerCase() === name.toLowerCase())
  return key ? record[key] : undefined
}

function setApiMode(apiMode: 'mock' | 'live', apiBaseUrl = ''): void {
  setApiRuntime({
    api: createMockTransport(),
    config: {
      ...DEFAULT_RUNTIME_CONFIG,
      apiMode,
      apiBaseUrl,
    },
  })
}

function seedSession(opts?: { companyId?: string; roleId?: string; accountId?: string }) {
  const session = useSessionStore()
  session.identity = {
    id: 'user-1',
    email: 'mkt@example.test',
    name: 'Маркетолог',
    roles: ['marketing'],
  } as any
  session.activeAccountId = opts?.accountId ?? 'acc-1'
  session.activeCompanyId = opts?.companyId ?? 'comp-1'
  session.activeRoleId = opts?.roleId ?? 'role-mkt'
  return session
}

function sampleSegment(): SegmentRecord {
  return {
    id: UUID_SEG_1,
    name: 'Активные клиенты',
    ownerId: '0193f1a0-0000-7000-8000-000000000999',
    mode: 'rules',
    rule: {
      logic: 'AND',
      conditions: [{ field: 'contact.has_email', op: 'eq', value: true }],
    },
    version: 1,
    createdAt: '2026-12-20T10:00:00Z',
  }
}

function sampleCampaign(overrides: Partial<CampaignRecord> = {}): CampaignRecord {
  return {
    id: UUID_CAMP_1,
    name: 'Зимняя рассылка',
    segmentId: UUID_SEG_1,
    segmentVersion: 1,
    ownerId: '0193f1a0-0000-7000-8000-000000000999',
    listId: UUID_LIST,
    channel: 'email',
    purpose: 'marketing_newsletter',
    templateRevisionId: null,
    scheduledAt: null,
    state: 'completed',
    version: 2,
    createdAt: '2026-12-20T10:00:00Z',
    updatedAt: '2026-12-20T12:00:00Z',
    ...overrides,
  }
}

function sampleEvaluation(): SegmentEvaluationResult {
  return {
    segmentId: UUID_SEG_1,
    version: 1,
    channel: 'email',
    purpose: 'marketing_newsletter',
    listId: UUID_LIST,
    summary: {
      totalCandidates: 6,
      eligibleCount: 2,
      duplicateCount: 1,
      excludedCount: 3,
    },
    eligible: [
      { recipientId: UUID_R1, destinationHash: 'aaaa1111' },
      { recipientId: UUID_R2, destinationHash: 'bbbb2222' },
    ],
    duplicates: [
      { recipientId: UUID_R3, reason: 'duplicate_destination', duplicateOf: UUID_R1 },
    ],
    excluded: [
      { recipientId: '0193f1a0-0000-7000-8000-000000000611', reason: 'consent_revoked', detail: 'Отозвано' },
      { recipientId: '0193f1a0-0000-7000-8000-000000000612', reason: 'suppressed', detail: 'complaint' },
      { recipientId: '0193f1a0-0000-7000-8000-000000000613', reason: 'missing_channel', detail: 'Нет email' },
    ],
    previewDigest: 'digest-1',
    nextCursor: null,
  }
}

function sampleDeliveries(): CampaignDeliveryItem[] {
  return [
    {
      id: 'd-1',
      recipientId: UUID_R1,
      attemptId: UUID_A1,
      state: 'confirmed',
      reason: null,
      checkedAt: '2026-12-20T11:00:00Z',
    },
    {
      id: 'd-2',
      recipientId: UUID_R2,
      attemptId: UUID_A2,
      state: 'failed',
      reason: 'provider_rejected',
      checkedAt: '2026-12-20T11:01:00Z',
    },
    {
      id: 'd-3',
      recipientId: UUID_R3,
      attemptId: UUID_A3,
      state: 'uncertain',
      reason: 'provider_timeout',
      checkedAt: '2026-12-20T11:02:00Z',
    },
    {
      id: 'd-4',
      recipientId: UUID_R4,
      attemptId: null,
      state: 'excluded',
      reason: 'consent_revoked',
      checkedAt: '2026-12-20T10:59:00Z',
    },
  ]
}

function sampleAttribution(overrides: Partial<CampaignAttributionReport> = {}): CampaignAttributionReport {
  return {
    attempts: 3,
    deliveries: 1,
    opens: null,
    opensLabel: 'нет данных',
    clicks: 4,
    uniqueRecipients: 1,
    requests: 2,
    deals: 1,
    revenueByCurrency: { RUB: 150050 },
    items: [
      {
        requestId: UUID_REQ_1,
        campaignRecipientId: UUID_R1,
        clickReceiptId: UUID_CLICK_1,
        attributedAt: '2026-12-20T13:00:00Z',
        wonDeals: 1,
        amountByCurrency: { RUB: 150050 },
      },
      {
        requestId: UUID_REQ_2,
        campaignRecipientId: UUID_R1,
        clickReceiptId: UUID_CLICK_2,
        attributedAt: '2026-12-20T14:00:00Z',
        wonDeals: 0,
        amountByCurrency: {},
      },
    ],
    diagnostics: [],
    nextCursor: null,
    ...overrides,
  }
}

describe('UI-53 marketing report helpers', () => {
  it('formats delivery states, reasons, diagnostics, conversions, and currency amounts', () => {
    expect(buildDeliveryStateLabel('confirmed')).toBe('Доставлено')
    expect(buildDeliveryStateLabel('uncertain')).toBe('Неизвестный исход')
    expect(buildDeliveryStateLabel('failed')).toBe('Ошибка доставки')
    expect(buildDeliveryStateLabel('custom_state')).toBe('custom_state')

    expect(buildDeliveryReasonLabel(null)).toBe('—')
    expect(buildDeliveryReasonLabel('consent_revoked')).toContain('Согласие отозвано')
    expect(buildDeliveryReasonLabel('provider_timeout')).toContain('сверка')
    expect(buildDeliveryReasonLabel('suppressed:complaint')).toContain('жалоба')
    expect(buildDeliveryReasonLabel('unknown_reason')).toBe('unknown_reason')

    expect(
      buildDiagnosticLabel({
        code: 'deal_source_divergence',
        dealId: UUID_DEAL_1,
        selectedSourceRequestId: UUID_REQ_1,
        leadSourceRequestId: UUID_REQ_2,
      }),
    ).toContain(UUID_DEAL_1)

    expect(computeStageConversionLabel(1, 4)).toBe('25.0%')
    expect(computeStageConversionLabel(1, 0)).toBe('нет данных')
    expect(computeStageConversionLabel(1, null)).toBe('нет данных')
    expect(computeStageConversionLabel(-1, 5)).toBe('нет данных')

    expect(formatCurrencyAmounts(undefined)).toBe('нет данных')
    expect(formatCurrencyAmounts({})).toBe('0')
    expect(formatCurrencyAmounts({ RUB: 150050, USD: -250 })).toBe('1500.50 RUB, -2.50 USD')
  })

  it('computes delivery summary and reconciles rows against summary and attribution', () => {
    const items = sampleDeliveries()
    const summary = computeDeliverySummaryFromItems(items)
    expect(summary).toEqual({
      pending: 0,
      excluded: 1,
      accepted: 0,
      confirmed: 1,
      failed: 1,
      uncertain: 1,
    })

    const ok = extractReportReconciliation({
      items,
      summary,
      attribution: sampleAttribution(),
    })
    expect(ok.hasMismatch).toBe(false)
    expect(ok.deliveryMatchesSummary).toBe(true)
    expect(ok.attributionMatchesRequests).toBe(true)
    expect(ok.attributionMatchesDeals).toBe(true)

    const mismatched = extractReportReconciliation({
      items,
      summary: { ...summary, confirmed: 5 },
      attribution: sampleAttribution({ clicks: 1, uniqueRecipients: 3, requests: 5, deals: 4 }),
    })
    expect(mismatched.hasMismatch).toBe(true)
    expect(mismatched.deliveryMatchesSummary).toBe(false)
    expect(mismatched.uniqueExceedsClicks).toBe(true)
    expect(mismatched.attributionMatchesRequests).toBe(false)
    expect(mismatched.attributionMatchesDeals).toBe(false)

    // Pagination prevents false mismatch when loaded slice < summary total
    const paginated = extractReportReconciliation({
      items,
      summary: { ...summary, confirmed: 5 },
      isDeliveryPaginated: true,
      attribution: sampleAttribution({ requests: 5, deals: 4 }),
      isAttributionPaginated: true,
    })
    expect(paginated.hasMismatch).toBe(false)
  })
})

describe('UI-53 CampaignReport & AttributionTable', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    clearServerQueryCache()
    setApiMode('live', 'https://api.example.test')
    seedSession()
  })

  afterEach(() => {
    vi.restoreAllMocks()
    clearServerQueryCache()
  })

  it('explains segment composition, exclusions, duplicates, and shows honest missing data when evaluation is null', () => {
    const withEval = mount(CampaignReport, {
      props: {
        items: sampleDeliveries(),
        summary: computeDeliverySummaryFromItems(sampleDeliveries()),
        evaluation: sampleEvaluation(),
        apiConnected: true,
      },
    })
    expect(withEval.text()).toContain('Всего кандидатов')
    expect(withEval.text()).toContain('Дубли адресов')
    expect(withEval.text()).toContain('Отозвано согласие')
    expect(withEval.text()).toContain('Подавлен: жалоба')
    expect(withEval.text()).toContain('Нет канала связи')

    const withoutEval = mount(CampaignReport, {
      props: {
        items: [],
        summary: {},
        evaluation: null,
        apiConnected: true,
      },
    })
    expect(withoutEval.text()).toContain('Состав сегмента не рассчитан (нет данных)')
  })

  it('retries only confirmed failed attempts and excludes uncertain/excluded/null attempts', async () => {
    const items = [
      ...sampleDeliveries(),
      {
        id: 'd-5',
        recipientId: '0193f1a0-0000-7000-8000-000000000605',
        attemptId: null,
        state: 'failed' as const,
        reason: 'invalid_destination',
        checkedAt: null,
      },
    ]
    const wrapper = mount(CampaignReport, {
      props: {
        items,
        summary: computeDeliverySummaryFromItems(items),
        apiConnected: true,
        demoMode: false,
      },
    })

    expect(wrapper.text()).toContain('Неизвестный исход')
    expect(wrapper.text()).toContain('исключены из автоматического повтора')

    const retryBtn = wrapper.find('.campaign-report__retry-btn')
    expect((retryBtn.element as HTMLButtonElement).disabled).toBe(false)
    await retryBtn.trigger('click')

    expect(wrapper.emitted('retryFailed')).toEqual([[[UUID_A2]]])
  })

  it('honestly blocks retry and labels demo mode when demoMode is true', async () => {
    const items = sampleDeliveries()
    const wrapper = mount(CampaignReport, {
      props: {
        items,
        summary: computeDeliverySummaryFromItems(items),
        apiConnected: true,
        demoMode: true,
      },
    })

    expect(wrapper.text()).toContain('Демо · без реальной отправки')
    expect(wrapper.text()).toContain('Демо-режим: реальная рассылка отключена')
    const retryBtn = wrapper.find('.campaign-report__retry-btn')
    expect((retryBtn.element as HTMLButtonElement).disabled).toBe(true)
    await retryBtn.trigger('click')
    expect(wrapper.emitted('retryFailed')).toBeUndefined()
  })

  it('distinguishes disconnected API and unverified opens from zero sales', () => {
    const offline = mount(CampaignReport, {
      props: {
        items: sampleDeliveries(),
        summary: computeDeliverySummaryFromItems(sampleDeliveries()),
        attribution: sampleAttribution(),
        apiConnected: false,
      },
    })
    expect(offline.attributes('data-state')).toBe('disconnected')
    expect(offline.text()).toContain('API маркетинга не подключён — нет данных')
    expect(offline.text()).toContain('а не нулевую доставку или нулевые продажи')
    expect(offline.text()).not.toContain('Обнаружены записи с неизвестным исходом')
    expect(offline.find('.attribution-table').exists()).toBe(false)
  })

  it('fails closed on 403 forbidden and hides all metrics, rows, funnel, and amounts', () => {
    const wrapper = mount(CampaignReport, {
      props: {
        items: sampleDeliveries(),
        summary: computeDeliverySummaryFromItems(sampleDeliveries()),
        evaluation: sampleEvaluation(),
        attribution: sampleAttribution(),
        showAmounts: true,
        forbidden: true,
        apiConnected: true,
      },
    })

    expect(wrapper.attributes('data-state')).toBe('forbidden')
    expect(wrapper.text()).toContain('Доступ к отчёту кампании запрещён')
    expect(wrapper.text()).not.toContain('1500.50 RUB')
    expect(wrapper.text()).not.toContain(UUID_REQ_1)
    expect(wrapper.find('.campaign-report__retry-btn').exists()).toBe(false)
    expect(wrapper.find('.attribution-table').exists()).toBe(false)
  })

  it('shows error state with local retry emitting retry event', async () => {
    const wrapper = mount(CampaignReport, {
      props: {
        items: [],
        summary: {},
        apiConnected: true,
        errorMessage: 'Сбой чтения отчёта',
        errorStatus: 500,
      },
    })

    expect(wrapper.attributes('data-state')).toBe('error')
    expect(wrapper.text()).toContain('Сбой чтения отчёта')
    const retryBtn = wrapper.findAll('button').find((b) => b.text().trim() === 'Повторить')
    expect(retryBtn).toBeDefined()
    await retryBtn!.trigger('click')
    expect(wrapper.emitted('retry')).toHaveLength(1)
  })

  it('renders funnel separation (clicks vs unique recipients), opens as нет данных, FLS amounts, diagnostics, and reconciliation warnings', async () => {
    const wrapper = mount(CampaignReport, {
      props: {
        items: sampleDeliveries(),
        summary: computeDeliverySummaryFromItems(sampleDeliveries()),
        attribution: sampleAttribution({
          diagnostics: [
            {
              code: 'deal_source_divergence',
              dealId: UUID_DEAL_1,
              selectedSourceRequestId: UUID_REQ_1,
              leadSourceRequestId: UUID_REQ_2,
            },
          ],
        }),
        showAmounts: true,
        apiConnected: true,
      },
    })

    expect(wrapper.text()).toContain('Уникальные перешедшие (Unique Clicked Recipients)')
    expect(wrapper.text()).toContain('Зафиксированы повторные клики: 3.')
    expect(wrapper.text()).toContain('нет данных')
    expect(wrapper.text()).toContain('1500.50 RUB')
    expect(wrapper.text()).toContain('Расхождение источника сделки')
    expect(wrapper.text()).toContain('50.0% от заявок')

    // FLS: hiding amounts when showAmounts is false
    await wrapper.setProps({ showAmounts: false })
    expect(wrapper.text()).not.toContain('1500.50 RUB')

    // Reconciliation warning on mismatch
    await wrapper.setProps({
      attribution: sampleAttribution({ clicks: 1, uniqueRecipients: 4, deals: 3 }),
    })
    expect(wrapper.text()).toContain('Требуется сверка итогов отчёта')
    expect(wrapper.text()).toContain('Аномалия кликов')
    expect(wrapper.text()).toContain('Расхождение по выигранным сделкам')
  })

  it('preserves period/channel filters across details, filters deliveries by state, and resets on scopeKey change', async () => {
    const items = sampleDeliveries()
    const wrapper = mount(CampaignReport, {
      props: {
        items,
        summary: computeDeliverySummaryFromItems(items),
        attribution: sampleAttribution(),
        apiConnected: true,
        scopeKey: 'comp-1:role-1',
        deliveriesNextCursor: 'cur-del-2',
        attributionNextCursor: 'cur-attr-2',
      },
    })

    await wrapper.find('input[name="reportFrom"]').setValue('2026-12-01')
    await wrapper.find('input[name="reportUntil"]').setValue('2026-12-31')
    await wrapper.find('select[name="reportChannel"]').setValue('email')
    await wrapper.find('select[name="reportDeliveryState"]').setValue('failed')

    expect(wrapper.findAll('.campaign-report__desktop-table tbody tr')).toHaveLength(1)
    expect(wrapper.find('.campaign-report__desktop-table').text()).toContain(UUID_R2)

    const applyBtn = wrapper.findAll('button').find((b) => b.text().trim() === 'Применить')
    await applyBtn!.trigger('click')
    expect(wrapper.emitted('filterChange')?.[0]).toEqual([
      {
        from: '2026-12-01',
        until: '2026-12-31',
        channel: 'email',
        windowDays: 30,
      },
    ])

    // Pagination buttons
    const loadMoreDelBtn = wrapper.findAll('button').find((b) => b.text().includes('Загрузить ещё доставки'))
    await loadMoreDelBtn!.trigger('click')
    expect(wrapper.emitted('loadMoreDeliveries')).toEqual([['cur-del-2']])

    const loadMoreAttrBtn = wrapper.findAll('button').find((b) => b.text().includes('Загрузить ещё заявки'))
    await loadMoreAttrBtn!.trigger('click')
    expect(wrapper.emitted('loadMoreAttribution')).toEqual([['cur-attr-2']])

    // AttributionTable preserves period & channel context
    const table = wrapper.findComponent(AttributionTable)
    expect(table.text()).toContain('2026-12-01 — 2026-12-31')
    expect(table.text()).toContain('Email')

    // Expand row details
    const detailBtn = table.findAll('button').find((b) => b.text().trim() === 'Подробнее')
    await detailBtn!.trigger('click')
    expect(table.find('.attribution-table__detail-row').exists()).toBe(true)
    expect(table.find('.attribution-table__detail-row').text()).toContain(UUID_CLICK_1)

    // Switch queryScope -> local filters and state reset
    await wrapper.setProps({ scopeKey: 'comp-2:role-2' })
    await nextTick()
    expect((wrapper.find('input[name="reportFrom"]').element as HTMLInputElement).value).toBe('')
    expect((wrapper.find('select[name="reportChannel"]').element as HTMLSelectElement).value).toBe('all')
    expect((wrapper.find('select[name="reportDeliveryState"]').element as HTMLSelectElement).value).toBe('all')
  })
})

describe('UI-53 MarketingScreen report integration', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    clearServerQueryCache()
    setApiMode('live', 'https://api.example.test')
    seedSession()
  })

  afterEach(() => {
    vi.restoreAllMocks()
    clearServerQueryCache()
  })

  it('shows honest offline state in mock mode without fabricating sales or deliveries', async () => {
    setApiMode('mock')
    const wrapper = mount(MarketingScreen)
    await flushPromises()

    const report = wrapper.findComponent(CampaignReport)
    expect(report.attributes('data-state')).toBe('disconnected')
    expect(report.text()).toContain('API маркетинга не подключён — нет данных')
  })

  it('loads deliveries and attribution with context headers, handles 403 fail-closed, and supports local retry on 500', async () => {
    const fetchSpy = vi
      .spyOn(globalThis, 'fetch')
      .mockResolvedValueOnce(jsonResponse({ data: { items: [sampleSegment()], nextCursor: null } }))
      .mockResolvedValueOnce(jsonResponse({ data: { items: [sampleCampaign()], nextCursor: null } }))
      .mockResolvedValueOnce(jsonResponse({ data: { items: sampleDeliveries(), nextCursor: null } }))
      .mockResolvedValueOnce(jsonResponse({ data: sampleAttribution() }))
      // Next load -> 500 error
      .mockResolvedValueOnce(jsonResponse({ detail: 'Временный сбой отчёта' }, 500))
      .mockResolvedValueOnce(jsonResponse({ data: sampleAttribution() }))
      // Retry -> 403 fail-closed
      .mockResolvedValueOnce(jsonResponse({ detail: 'Доступ запрещён' }, 403))
      .mockResolvedValueOnce(jsonResponse({ data: sampleAttribution() }))

    const wrapper = mount(MarketingScreen)
    await flushPromises()

    const loadCampaignsBtn = wrapper.findAll('button').find((b) => b.text().includes('Загрузить кампании'))
    await loadCampaignsBtn!.trigger('click')
    await flushPromises()

    const loadReportBtn = wrapper.findAll('button').find((b) => b.text().includes('Загрузить отчёт'))
    expect(loadReportBtn).toBeDefined()
    await loadReportBtn!.trigger('click')
    await flushPromises()

    const delCall = fetchSpy.mock.calls[2]
    const attrCall = fetchSpy.mock.calls[3]
    expect(String(delCall?.[0])).toContain(`/api/v1/crm/marketing/campaigns/${UUID_CAMP_1}/deliveries`)
    expect(String(attrCall?.[0])).toContain(`/api/v1/crm/marketing/campaigns/${UUID_CAMP_1}/attribution`)
    expect(getHeader(delCall?.[1], 'FlexCrm-Company-Id')).toBe('comp-1')
    expect(getHeader(attrCall?.[1], 'FlexCrm-Active-Role')).toBe('role-mkt')

    const report = wrapper.findComponent(CampaignReport)
    expect(report.text()).toContain('1500.50 RUB')
    expect(report.text()).toContain('Демо · без реальной отправки')

    // Trigger 500 error on reload
    await loadReportBtn!.trigger('click')
    await flushPromises()
    expect(report.attributes('data-state')).toBe('error')
    expect(report.text()).toContain('Временный сбой отчёта')

    // Local retry hits 403 -> fail-closed
    const retryBtn = report.findAll('button').find((b) => b.text().trim() === 'Повторить')
    await retryBtn!.trigger('click')
    await flushPromises()
    expect(report.attributes('data-state')).toBe('forbidden')
    expect(report.text()).not.toContain('1500.50 RUB')
  })

  it('aborts in-flight report request and isolates state when queryScope changes', async () => {
    const session = useSessionStore()
    let resolveLateReport!: (res: Response) => void
    let reportSignal: AbortSignal | undefined

    vi.spyOn(globalThis, 'fetch')
      .mockResolvedValueOnce(jsonResponse({ data: { items: [sampleSegment()], nextCursor: null } }))
      .mockResolvedValueOnce(jsonResponse({ data: { items: [sampleCampaign()], nextCursor: null } }))
      .mockImplementationOnce(
        (_url, init) =>
          new Promise<Response>((resolve) => {
            reportSignal = init?.signal ?? undefined
            resolveLateReport = resolve
          }),
      )
      .mockResolvedValueOnce(jsonResponse({ data: sampleAttribution() }))
      // After scope switch -> segments reload
      .mockResolvedValueOnce(jsonResponse({ data: { items: [], nextCursor: null } }))
      // comp-2 campaigns + report
      .mockResolvedValueOnce(
        jsonResponse({
          data: {
            items: [sampleCampaign({ id: UUID_CAMP_2, name: 'Кампания компании 2' })],
            nextCursor: null,
          },
        }),
      )
      .mockResolvedValueOnce(jsonResponse({ data: { items: [], nextCursor: null } }))
      .mockResolvedValueOnce(
        jsonResponse({
          data: sampleAttribution({
            clicks: 0,
            uniqueRecipients: 0,
            requests: 0,
            deals: 0,
            revenueByCurrency: {},
            items: [],
          }),
        }),
      )

    const wrapper = mount(MarketingScreen)
    await flushPromises()

    await wrapper.findAll('button').find((b) => b.text().includes('Загрузить кампании'))!.trigger('click')
    await flushPromises()

    await wrapper.findAll('button').find((b) => b.text().includes('Загрузить отчёт'))!.trigger('click')
    await nextTick()

    // Switch tenant/company scope mid-flight
    session.activeCompanyId = 'comp-2'
    session.invalidateContext()
    await flushPromises()

    expect(reportSignal?.aborted).toBe(true)

    // Load comp-2 campaigns & report
    await wrapper.findAll('button').find((b) => b.text().includes('Загрузить кампании'))!.trigger('click')
    await flushPromises()
    await wrapper.findAll('button').find((b) => b.text().includes('Загрузить отчёт'))!.trigger('click')
    await flushPromises()

    const report = wrapper.findComponent(CampaignReport)
    expect(report.text()).toContain('Кампания компании 2')

    // Late comp-1 response must be ignored
    resolveLateReport(jsonResponse({ data: { items: sampleDeliveries(), nextCursor: null } }))
    await flushPromises()

    expect(report.text()).not.toContain(UUID_R1)
    expect(report.text()).not.toContain(UUID_R2)
  })
})
