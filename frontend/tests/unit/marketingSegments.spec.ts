import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import {
  ALLOWED_SEGMENT_FIELDS,
  ConsentHistory,
  MarketingScreen,
  SegmentBuilder,
  buildExclusionReasonLabel,
  compareEvaluatedSegments,
  evaluateSegmentCandidates,
  parseStaticContactIds,
  validateSegmentRuleTree,
  type ConsentEvidenceItem,
  type SegmentEvaluationResult,
  type SegmentRecord,
  type SegmentRuleGroup,
} from '~/features/marketing'
import { clearServerQueryCache, setApiRuntime } from '~/core/api/clientSingleton'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import { createMockTransport } from '~/core/api/mockTransport'
import { useSessionStore } from '~/stores/session.store'

const UUID_LIST = '0193f1a0-0000-7000-8000-000000000100'
const UUID_SEG_1 = '0193f1a0-0000-7000-8000-000000000201'
const UUID_SEG_2 = '0193f1a0-0000-7000-8000-000000000202'
const UUID_C1 = '0193f1a0-0000-7000-8000-000000000301'
const UUID_C2 = '0193f1a0-0000-7000-8000-000000000302'
const UUID_C3 = '0193f1a0-0000-7000-8000-000000000303'
const UUID_C4 = '0193f1a0-0000-7000-8000-000000000304'
const UUID_C5 = '0193f1a0-0000-7000-8000-000000000305'

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

function getHeader(init: RequestInit | undefined, name: string): string | undefined {
  if (!init?.headers) return undefined
  if (init.headers instanceof Headers) {
    return init.headers.get(name) ?? undefined
  }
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

function sampleSegment(overrides: Partial<SegmentRecord> = {}): SegmentRecord {
  return {
    id: UUID_SEG_1,
    name: 'Активные подписчики email',
    ownerId: '0193f1a0-0000-7000-8000-000000000999',
    mode: 'rules',
    rule: {
      logic: 'AND',
      conditions: [{ field: 'contact.has_email', op: 'eq', value: true }],
    },
    version: 1,
    createdAt: '2026-12-20T10:00:00Z',
    ...overrides,
  }
}

function sampleEvaluation(overrides: Partial<SegmentEvaluationResult> = {}): SegmentEvaluationResult {
  return {
    segmentId: UUID_SEG_1,
    version: 1,
    channel: 'email',
    purpose: 'marketing_newsletter',
    listId: UUID_LIST,
    summary: {
      totalCandidates: 5,
      eligibleCount: 2,
      duplicateCount: 1,
      excludedCount: 2,
    },
    eligible: [
      { recipientId: UUID_C1, destinationHash: 'aaaa1111bbbb2222' },
      { recipientId: UUID_C3, destinationHash: 'cccc3333dddd4444' },
    ],
    duplicates: [
      { recipientId: UUID_C2, reason: 'duplicate_destination', duplicateOf: UUID_C1 },
    ],
    excluded: [
      { recipientId: UUID_C4, reason: 'suppressed', detail: 'complaint' },
      { recipientId: UUID_C5, reason: 'no_consent_basis', detail: 'Active consent required.' },
    ],
    previewDigest: 'sha256-digest-test',
    nextCursor: null,
    ...overrides,
  }
}

function sampleConsentItems(): ConsentEvidenceItem[] {
  return [
    {
      id: 'ev-2',
      recipientId: UUID_C4,
      listId: UUID_LIST,
      channel: 'email',
      purpose: 'marketing_newsletter',
      policyVersion: 'v1.0',
      evidenceRef: '0193f1a0-0000-7000-8000-000000000802',
      action: 'revoke',
      revision: 2,
      effectiveAt: '2026-12-21T12:00:00Z',
      destinationKeyVersion: 1,
    },
    {
      id: 'ev-1',
      recipientId: UUID_C4,
      listId: UUID_LIST,
      channel: 'email',
      purpose: 'marketing_newsletter',
      policyVersion: 'v1.0',
      evidenceRef: '0193f1a0-0000-7000-8000-000000000801',
      action: 'grant',
      revision: 1,
      effectiveAt: '2026-12-20T12:00:00Z',
      destinationKeyVersion: 1,
    },
    {
      id: 'ev-3',
      recipientId: UUID_C4,
      listId: UUID_LIST,
      channel: 'sms',
      purpose: 'promo_sms',
      policyVersion: 'v1.0',
      evidenceRef: '0193f1a0-0000-7000-8000-000000000803',
      action: 'grant',
      revision: 1,
      effectiveAt: '2026-12-19T12:00:00Z',
      destinationKeyVersion: 1,
    },
  ]
}

describe('UI-51 marketing helpers (rules, static list, consent exclusion & overlap)', () => {
  it('validates allowed rule trees and fails closed on unknown/hidden fields', () => {
    const validRule: SegmentRuleGroup = {
      logic: 'AND',
      conditions: [
        { field: 'contact.has_email', op: 'eq', value: true },
        {
          logic: 'OR',
          conditions: [
            { field: 'deal.amount_minor', op: 'gte', value: 10000 },
            { field: 'lead.source_id', op: 'exists', value: true },
          ],
        },
      ],
    }
    expect(validateSegmentRuleTree(validRule)).toMatchObject({
      valid: true,
      conditionCount: 3,
      forbiddenFields: [],
      error: null,
    })

    const hiddenFieldRule: SegmentRuleGroup = {
      logic: 'AND',
      conditions: [{ field: 'contact.secret_salary', op: 'eq', value: '100' }],
    }
    const invalid = validateSegmentRuleTree(hiddenFieldRule)
    expect(invalid.valid).toBe(false)
    expect(invalid.forbiddenFields).toEqual(['contact.secret_salary'])
    expect(invalid.error).toContain('fail-closed')
    expect(ALLOWED_SEGMENT_FIELDS).toContain('contact.created_at')
  })

  it('parses static contact UUID lists, deduplicates case-insensitively and flags invalid tokens', () => {
    const parsed = parseStaticContactIds(`${UUID_C1}\n${UUID_C1.toUpperCase()}, bad-id; ${UUID_C2}`)
    expect(parsed.validIds).toEqual([UUID_C1, UUID_C2])
    expect(parsed.duplicateCount).toBe(1)
    expect(parsed.invalidTokens).toEqual(['bad-id'])
    expect(parsed.exceedsLimit).toBe(false)
  })

  it('evaluates 5 candidates deterministically: deduplicates, excludes missing channel, suppressed, revoked and no consent', () => {
    const res = evaluateSegmentCandidates(
      [
        {
          recipientId: UUID_C1,
          destinationKeyHex: 'aaaa1111bbbb2222cccc3333',
          suppressionReason: null,
          hasActiveConsent: true,
          latestEvidenceAction: 'grant',
        },
        {
          recipientId: UUID_C2,
          destinationKeyHex: 'aaaa1111bbbb2222cccc3333',
          suppressionReason: null,
          hasActiveConsent: true,
          latestEvidenceAction: 'grant',
        },
        {
          recipientId: UUID_C3,
          destinationKeyHex: 'eeee5555ffff666600001111',
          suppressionReason: 'complaint',
          hasActiveConsent: false,
          latestEvidenceAction: 'revoke',
        },
        {
          recipientId: UUID_C4,
          destinationKeyHex: '999988887777666655554444',
          suppressionReason: null,
          hasActiveConsent: true,
          latestEvidenceAction: 'revoke',
        },
        {
          recipientId: UUID_C5,
          destinationKeyHex: null,
          suppressionReason: null,
          hasActiveConsent: true,
          latestEvidenceAction: 'grant',
        },
      ],
      'email',
    )

    expect(res.summary).toEqual({
      totalCandidates: 5,
      eligibleCount: 1,
      duplicateCount: 1,
      excludedCount: 3,
    })
    expect(res.eligible.map((i) => i.recipientId)).toEqual([UUID_C1])
    expect(res.duplicates[0]).toMatchObject({
      recipientId: UUID_C2,
      duplicateOf: UUID_C1,
      reason: 'duplicate_destination',
    })
    expect(res.excluded.map((i) => i.reason)).toEqual([
      'suppressed',
      'consent_revoked',
      'missing_channel',
    ])
    expect(buildExclusionReasonLabel('suppressed', 'complaint')).toContain('жалоба')
    expect(buildExclusionReasonLabel('missing_channel')).toContain('Нет канала')
  })

  it('compares overlapping segments without double counting and excludes revoked consent', () => {
    const segA = sampleEvaluation({
      segmentId: UUID_SEG_1,
      eligible: [{ recipientId: UUID_C1, destinationHash: 'h1' }],
      excluded: [{ recipientId: UUID_C4, reason: 'consent_revoked', detail: 'revoked' }],
    })
    const segB = sampleEvaluation({
      segmentId: UUID_SEG_2,
      eligible: [
        { recipientId: UUID_C1, destinationHash: 'h1' },
        { recipientId: UUID_C3, destinationHash: 'h3' },
        // Even if stale B listed C4 as eligible, A has C4 excluded/revoked -> must stay excluded!
        { recipientId: UUID_C4, destinationHash: 'h4' },
      ],
      excluded: [],
    })

    const overlap = compareEvaluatedSegments(segA, segB)
    expect(overlap).toEqual({
      segmentAId: UUID_SEG_1,
      segmentBId: UUID_SEG_2,
      uniqueTotal: 3,
      intersectionCount: 2,
      onlyACount: 0,
      onlyBCount: 1,
      eligibleCount: 2,
      excludedRevokedOrMissingCount: 1,
    })
  })
})

describe('UI-51 SegmentBuilder & ConsentHistory components', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    clearServerQueryCache()
    setApiMode('live', 'https://crm.example.test')
    seedSession()
  })

  afterEach(() => {
    vi.restoreAllMocks()
    setApiMode('mock')
  })

  it('shows honest idle state when calculation has not run yet (distinct from 0 matches)', () => {
    const wrapper = mount(SegmentBuilder, {
      props: {
        apiConnected: true,
        evaluationState: 'idle',
        evaluation: null,
      },
    })

    expect(wrapper.attributes('data-state')).toBe('idle')
    expect(wrapper.text()).toContain('Расчёт ещё не выполнялся')
    expect(wrapper.text()).toContain('Реальная отправка рассылки отключена')
  })

  it('shows honest disconnected state when API is not connected and hides fake counts', () => {
    const wrapper = mount(SegmentBuilder, {
      props: {
        apiConnected: false,
        evaluation: sampleEvaluation(),
      },
    })

    expect(wrapper.attributes('data-state')).toBe('disconnected')
    expect(wrapper.text()).toContain('Нет подключённого API')
    expect(wrapper.text()).toContain('Вымышленные числа не показываются')
    expect(wrapper.find('.segment-builder__summary').exists()).toBe(false)
  })

  it('builds dynamic conditions/groups, marks dirty after edits, inspects consent and handles Escape', async () => {
    const wrapper = mount(SegmentBuilder, {
      props: {
        apiConnected: true,
        activeSegment: sampleSegment(),
        evaluation: null,
        evaluationState: 'idle',
        initialListId: UUID_LIST,
      },
    })

    // Add a nested AND/OR group and verify it renders
    const addGroupBtn = wrapper.findAll('button').find((b) => b.text().includes('Добавить группу И/ИЛИ'))
    expect(addGroupBtn).toBeDefined()
    await addGroupBtn!.trigger('click')
    expect(wrapper.findAll('[data-testid="segment-subgroup"]').length).toBe(1)

    // Set evaluation result and confirm clean state
    await wrapper.setProps({
      evaluation: sampleEvaluation(),
      evaluationState: 'ready',
    })
    await nextTick()
    expect(wrapper.attributes('data-dirty')).toBeUndefined()
    expect(wrapper.text()).toContain('Подавлен: жалоба')

    // Click "История согласий" on the first excluded row
    const inspectBtn = wrapper.findAll('.segment-builder__list button').find((b) => b.text().includes('История согласий'))
    expect(inspectBtn).toBeDefined()
    await inspectBtn!.trigger('click')
    expect(wrapper.emitted('inspectConsent')?.[0]?.[0]).toEqual({
      recipientId: UUID_C4,
      listId: UUID_LIST,
      channel: 'email',
      purpose: 'marketing_newsletter',
    })

    // Modify channel -> dirty flag must appear until recalculation
    const selects = wrapper.findAll('select')
    const channelSelect = selects.find((s) =>
      s.findAll('option').some((o) => o.attributes('value') === 'messenger'),
    )
    expect(channelSelect).toBeDefined()
    await channelSelect!.setValue('messenger')
    expect(wrapper.attributes('data-dirty')).toBe('true')
    expect(wrapper.text()).toContain('Условия изменены — требуется пересчёт')

    // Escape emits close
    await wrapper.trigger('keydown', { key: 'Escape' })
    expect(wrapper.emitted('close')).toHaveLength(1)
  })

  it('blocks saving/evaluating when active segment contains a disallowed field (fail-closed)', () => {
    const wrapper = mount(SegmentBuilder, {
      props: {
        apiConnected: true,
        activeSegment: sampleSegment({
          rule: {
            logic: 'AND',
            conditions: [{ field: 'contact.forbidden_field', op: 'eq', value: 'x' }],
          },
        }),
      },
    })

    expect(wrapper.text()).toContain('Недопустимые поля фильтрации')
    expect(wrapper.text()).toContain('contact.forbidden_field')
    const evalBtn = wrapper.findAll('button').find((b) => b.text().includes('Рассчитать состав'))
    expect(evalBtn?.attributes('disabled')).toBeDefined()
  })

  it('renders ConsentHistory in Russian, filters by channel and fails closed on 403', async () => {
    const wrapper = mount(ConsentHistory, {
      props: {
        items: sampleConsentItems(),
        recipientId: UUID_C4,
        listId: UUID_LIST,
        channel: 'email',
        apiConnected: true,
      },
    })

    expect(wrapper.text()).toContain('История согласий')
    expect(wrapper.text()).toContain('Отозвано')
    expect(wrapper.text()).toContain('Выдано')
    // Only 2 email items visible, sms item excluded by channel filter
    expect(wrapper.findAll('tbody tr').length).toBe(2)

    await wrapper.find('select').setValue('sms')
    expect(wrapper.findAll('tbody tr').length).toBe(1)
    expect(wrapper.emitted('filterChange')?.[0]?.[0]).toEqual({
      channel: 'sms',
      purpose: '',
    })

    // 403 fail-closed hides all rows
    await wrapper.setProps({ forbidden: true })
    expect(wrapper.attributes('data-state')).toBe('forbidden')
    expect(wrapper.findAll('tbody tr').length).toBe(0)
    expect(wrapper.text()).toContain('Доступ к истории согласий запрещён')
  })
})

describe('UI-51 MarketingScreen (no-API honesty, 403 fail-closed, queryScope isolation)', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    clearServerQueryCache()
    seedSession()
  })

  afterEach(() => {
    vi.restoreAllMocks()
    setApiMode('mock')
  })

  it('does not call fetch or fabricate reach when runtime config is mock (no connected API)', async () => {
    setApiMode('mock')
    const fetchSpy = vi.spyOn(globalThis, 'fetch')

    const wrapper = mount(MarketingScreen)
    await flushPromises()

    expect(fetchSpy).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('Нет подключённого API маркетинга')
    expect(wrapper.text()).toContain('API не подключён')
    expect(wrapper.find('.segment-builder__summary').exists()).toBe(false)
  })

  it('loads segments with context headers, treats 404 endpoint as unavailable (not 0 matches)', async () => {
    setApiMode('live', 'https://crm.example.test')
    const fetchSpy = vi
      .spyOn(globalThis, 'fetch')
      .mockResolvedValueOnce(jsonResponse({ detail: 'Not found' }, 404))

    const wrapper = mount(MarketingScreen)
    await flushPromises()

    expect(fetchSpy).toHaveBeenCalledTimes(1)
    const [url, init] = fetchSpy.mock.calls[0]!
    expect(String(url)).toBe('https://crm.example.test/api/v1/crm/marketing/segments')
    expect(init?.credentials).toBe('include')
    expect(init?.cache).toBe('no-store')
    expect(init?.redirect).toBe('error')
    expect(getHeader(init, 'FlexCrm-Company-Id')).toBe('comp-1')
    expect(getHeader(init, 'FlexCrm-Active-Role')).toBe('role-mkt')

    expect(wrapper.text()).toContain('Нет подключённого API маркетинга')
    expect(wrapper.find('.segment-builder__summary').exists()).toBe(false)
  })

  it('fails closed on 403 and wipes previously loaded segments and evaluations', async () => {
    setApiMode('live', 'https://crm.example.test')
    const fetchSpy = vi
      .spyOn(globalThis, 'fetch')
      .mockResolvedValueOnce(jsonResponse({ data: { items: [sampleSegment()], nextCursor: null } }))
      .mockResolvedValueOnce(jsonResponse({ detail: 'Forbidden' }, 403))

    const wrapper = mount(MarketingScreen)
    await flushPromises()

    expect(wrapper.find('#segment-select').exists()).toBe(true)

    // Trigger refresh -> 403 wipes data and locks out controls
    const refreshBtn = wrapper.findAll('button').find((b) => b.text().includes('Обновить'))
    expect(refreshBtn).toBeDefined()
    await refreshBtn!.trigger('click')
    await flushPromises()

    expect(fetchSpy).toHaveBeenCalledTimes(2)
    expect(wrapper.text()).toContain('Доступ запрещён')
    expect(wrapper.find('#segment-select').exists()).toBe(false)
  })

  it('isolates state by queryScope: aborts in-flight requests, clears stale data and ignores late responses', async () => {
    setApiMode('live', 'https://crm.example.test')
    const session = useSessionStore()

    let resolveLate!: (res: Response) => void
    let firstSignal: AbortSignal | undefined

    const fetchSpy = vi
      .spyOn(globalThis, 'fetch')
      .mockImplementationOnce(
        (_url, init) =>
          new Promise<Response>((resolve) => {
            firstSignal = init?.signal ?? undefined
            resolveLate = resolve
          }),
      )
      .mockResolvedValueOnce(
        jsonResponse({
          data: {
            items: [sampleSegment({ id: UUID_SEG_2, name: 'Сегмент компании 2' })],
            nextCursor: null,
          },
        }),
      )

    const wrapper = mount(MarketingScreen)
    await nextTick()
    expect(fetchSpy).toHaveBeenCalledTimes(1)

    // Switch tenant/company scope before first response arrives
    session.activeCompanyId = 'comp-2'
    session.invalidateContext()
    await flushPromises()

    expect(firstSignal?.aborted).toBe(true)
    expect(fetchSpy).toHaveBeenCalledTimes(2)
    expect(getHeader(fetchSpy.mock.calls[1]?.[1], 'FlexCrm-Company-Id')).toBe('comp-2')
    expect(wrapper.text()).toContain('Сегмент компании 2')

    // Late response from comp-1 must be ignored completely
    resolveLate(
      jsonResponse({
        data: {
          items: [sampleSegment({ id: UUID_SEG_1, name: 'УТЕЧКА КОМПАНИИ 1' })],
          nextCursor: null,
        },
      }),
    )
    await flushPromises()

    expect(wrapper.text()).toContain('Сегмент компании 2')
    expect(wrapper.text()).not.toContain('УТЕЧКА КОМПАНИИ 1')
  })

  it('evaluates segment and loads consent history on row click with context headers', async () => {
    setApiMode('live', 'https://crm.example.test')
    document.cookie = 'XSRF-TOKEN=xsrf-mkt-token'

    const fetchSpy = vi
      .spyOn(globalThis, 'fetch')
      .mockResolvedValueOnce(jsonResponse({ data: { items: [sampleSegment()], nextCursor: null } }))
      .mockResolvedValueOnce(jsonResponse({ data: sampleEvaluation() }))
      .mockResolvedValueOnce(jsonResponse({ data: { items: sampleConsentItems().slice(0, 2), nextCursor: null } }))

    const wrapper = mount(MarketingScreen)
    await flushPromises()

    const listInput = wrapper.find('input[placeholder="UUID списка согласий"]')
    await listInput.setValue(UUID_LIST)

    const evalBtn = wrapper.findAll('button').find((b) => b.text().includes('Рассчитать состав'))
    expect(evalBtn).toBeDefined()
    await evalBtn!.trigger('click')
    await flushPromises()

    expect(fetchSpy).toHaveBeenCalledTimes(2)
    const [evalUrl, evalInit] = fetchSpy.mock.calls[1]!
    expect(String(evalUrl)).toBe(
      `https://crm.example.test/api/v1/crm/marketing/segments/${UUID_SEG_1}/evaluate`,
    )
    expect(evalInit?.method).toBe('POST')
    expect(getHeader(evalInit, 'X-XSRF-TOKEN')).toBe('xsrf-mkt-token')
    expect(JSON.parse(String(evalInit?.body))).toEqual({
      version: 1,
      channel: 'email',
      purpose: 'marketing_newsletter',
      listId: UUID_LIST,
    })

    expect(wrapper.text()).toContain('Подавлен: жалоба')

    // Click "История согласий" from excluded row
    const inspectBtn = wrapper.findAll('.segment-builder__list button').find((b) => b.text().includes('История согласий'))
    expect(inspectBtn).toBeDefined()
    await inspectBtn!.trigger('click')
    await flushPromises()

    expect(fetchSpy).toHaveBeenCalledTimes(3)
    const [consentUrl] = fetchSpy.mock.calls[2]!
    expect(String(consentUrl)).toContain('/api/v1/crm/marketing/consents?')
    expect(String(consentUrl)).toContain(`recipientId=${UUID_C4}`)
    expect(String(consentUrl)).toContain(`listId=${UUID_LIST}`)
    expect(String(consentUrl)).toContain('channel=email')
    expect(wrapper.text()).toContain('Отозвано')
  })
})
