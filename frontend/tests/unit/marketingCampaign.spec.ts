import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import {
  CampaignWizard,
  MarketingScreen,
  UNSUBSCRIBE_TOKEN,
  buildCampaignStateLabel,
  computeCampaignRecipientStats,
  extractTemplateVariables,
  hasUnsubscribeMarker,
  isChannelDeferred,
  renderTemplatePreview,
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
const UUID_TPL_1 = '0193f1a0-0000-7000-8000-000000000401'
const UUID_CAMP_1 = '0193f1a0-0000-7000-8000-000000000501'
const UUID_CAMP_2 = '0193f1a0-0000-7000-8000-000000000502'
const UUID_C1 = '0193f1a0-0000-7000-8000-000000000301'
const UUID_C2 = '0193f1a0-0000-7000-8000-000000000302'
const UUID_C3 = '0193f1a0-0000-7000-8000-000000000303'
const UUID_C4 = '0193f1a0-0000-7000-8000-000000000304'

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

function sampleSegment(overrides: Partial<SegmentRecord> = {}): SegmentRecord {
  return {
    id: UUID_SEG_1,
    name: 'Подписчики email',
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
      totalCandidates: 4,
      eligibleCount: 2,
      duplicateCount: 1,
      excludedCount: 1,
    },
    eligible: [
      { recipientId: UUID_C1, destinationHash: 'aaaa1111' },
      { recipientId: UUID_C2, destinationHash: 'bbbb2222' },
    ],
    duplicates: [
      { recipientId: UUID_C3, reason: 'duplicate_destination', duplicateOf: UUID_C1 },
    ],
    excluded: [
      { recipientId: UUID_C4, reason: 'consent_revoked', detail: 'Согласие отозвано' },
    ],
    previewDigest: 'digest-abc-123',
    nextCursor: null,
    ...overrides,
  }
}

function sampleCampaign(overrides: Partial<CampaignRecord> = {}): CampaignRecord {
  return {
    id: UUID_CAMP_1,
    name: 'Весенняя рассылка',
    segmentId: UUID_SEG_1,
    segmentVersion: 1,
    ownerId: '0193f1a0-0000-7000-8000-000000000999',
    listId: UUID_LIST,
    channel: 'email',
    purpose: 'marketing_newsletter',
    templateRevisionId: UUID_TPL_1,
    scheduledAt: null,
    state: 'ready',
    version: 2,
    createdAt: '2026-12-20T10:00:00Z',
    updatedAt: '2026-12-21T10:00:00Z',
    ...overrides,
  }
}

describe('UI-52 campaign template & recipient helpers', () => {
  it('extracts unique template variables ignoring unsubscribe_url', () => {
    expect(
      extractTemplateVariables(`Привет, {{first_name}} из {{company_name}}! {{first_name}} ${UNSUBSCRIBE_TOKEN}`),
    ).toEqual(['first_name', 'company_name'])
  })

  it('detects unsubscribe marker and renders safe preview stripping HTML tags', () => {
    const body = `Привет, {{first_name}}! Скидка {{offer_title}}. Отписка: ${UNSUBSCRIBE_TOKEN}`
    expect(hasUnsubscribeMarker(body)).toBe(true)
    expect(hasUnsubscribeMarker('Текст без ссылки отписки')).toBe(false)

    const rendered = renderTemplatePreview(
      body,
      { first_name: '<b>Анна</b>', offer_title: '' },
      'https://unsub.example.test/t1',
    )
    expect(rendered.text).toContain('Привет, Анна!')
    expect(rendered.text).not.toContain('<b>')
    expect(rendered.text).toContain('{{offer_title}}')
    expect(rendered.text).toContain('https://unsub.example.test/t1')
    expect(rendered.missingVariables).toEqual(['offer_title'])
    expect(rendered.hasUnsubscribe).toBe(true)
  })

  it('computes recipient preview stats including revoked consent count', () => {
    const stats = computeCampaignRecipientStats(sampleEvaluation({
      summary: { totalCandidates: 5, eligibleCount: 1, duplicateCount: 1, excludedCount: 3 },
      excluded: [
        { recipientId: UUID_C2, reason: 'consent_revoked', detail: 'revoked' },
        { recipientId: UUID_C3, reason: 'suppressed', detail: 'complaint' },
        { recipientId: UUID_C4, reason: 'missing_channel', detail: 'no email' },
      ],
    }))
    expect(stats).toEqual({
      eligibleCount: 1,
      duplicateCount: 1,
      excludedCount: 3,
      revokedCount: 1,
      suppressedCount: 1,
      missingChannelCount: 1,
      noConsentCount: 0,
    })
  })

  it('marks sms as deferred and translates campaign states to Russian', () => {
    expect(isChannelDeferred('sms')).toBe(true)
    expect(isChannelDeferred('email')).toBe(false)
    expect(buildCampaignStateLabel('draft')).toBe('Черновик')
    expect(buildCampaignStateLabel('paused')).toBe('На паузе')
  })
})

describe('UI-52 CampaignWizard component', () => {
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

  it('renders 5 Russian steps, marks deferred channels/features and separates test vs real audience', async () => {
    const wrapper = mount(CampaignWizard, {
      props: {
        segments: [sampleSegment()],
        evaluation: sampleEvaluation(),
        apiConnected: false,
        demoMode: true,
      },
    })

    const stepLabels = wrapper.findAll('.campaign-wizard__step').map((el) => el.text())
    expect(stepLabels.join(' ')).toContain('Канал')
    expect(stepLabels.join(' ')).toContain('Аудитория')
    expect(stepLabels.join(' ')).toContain('Письмо')
    expect(stepLabels.join(' ')).toContain('Расписание')
    expect(stepLabels.join(' ')).toContain('Проверка')

    // Honest demo mode banner and disabled dispatches
    expect(wrapper.attributes('data-state')).toBe('demo')
    expect(wrapper.text()).toContain('Демо / без реальной отправки')
    expect(wrapper.text()).toContain('рекламные аудитории')
    expect(wrapper.text()).toContain('генератор продаж')

    const startBtn = wrapper.findAll('button').find((b) => b.text().includes('Запуск отключён (демо)'))
    const testBtn = wrapper.findAll('button').find((b) => b.text().includes('Тест на имитаторе'))
    expect(startBtn?.attributes('disabled')).toBeDefined()
    expect(testBtn?.attributes('disabled')).toBeDefined()

    // Select deferred SMS channel -> alert shown
    await wrapper.find('select[name="campaignChannel"]').setValue('sms')
    expect(wrapper.text()).toContain('Канал SMS недоступен')

    // Go to audience step -> real and test audience boxes separated
    await wrapper.findAll('.campaign-wizard__step')[1]!.trigger('click')
    expect(wrapper.find('[data-testid="real-audience-box"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="test-audience-box"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('никогда не затрагивает реальных получателей')
  })

  it('opens separate mobile preview screen and restores editor cursor position on return', async () => {
    const wrapper = mount(CampaignWizard, {
      attachTo: document.body,
      props: {
        apiConnected: true,
        demoMode: true,
      },
    })

    await wrapper.findAll('.campaign-wizard__step')[2]!.trigger('click')
    const textarea = wrapper.find('textarea[name="emailBody"]')
    const el = textarea.element as HTMLTextAreaElement
    await textarea.setValue('Строка 1\nСтрока 2\n{{unsubscribe_url}}')
    el.setSelectionRange(6, 12)
    await textarea.trigger('click')

    // Open mobile preview screen
    const previewBtn = wrapper.findAll('button').find((b) => b.text().includes('Открыть предпросмотр'))
    await previewBtn!.trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="campaign-mobile-preview"]').exists()).toBe(true)

    // Return to editing -> cursor position must be restored
    const returnBtn = wrapper.findAll('button').find((b) => b.text().includes('Вернуться к редактированию'))
    await returnBtn!.trigger('click')
    await nextTick()

    expect(wrapper.find('[data-testid="campaign-mobile-preview"]').exists()).toBe(false)
    const restoredEl = wrapper.find('textarea[name="emailBody"]').element as HTMLTextAreaElement
    expect(restoredEl.selectionStart).toBe(6)
    expect(restoredEl.selectionEnd).toBe(12)

    wrapper.unmount()
  })

  it('preserves draft when closed via Escape or close button and emits close with draft', async () => {
    const wrapper = mount(CampaignWizard, {
      props: {
        apiConnected: true,
        demoMode: true,
      },
    })

    await wrapper.find('input[name="campaignName"]').setValue('Сохраняемый черновик')
    await wrapper.trigger('keydown', { key: 'Escape' })
    await nextTick()

    expect((wrapper.find('input[name="campaignName"]').element as HTMLInputElement).value).toBe(
      'Сохраняемый черновик',
    )
    expect(wrapper.text()).toContain('Черновик сохранён')
    expect(wrapper.emitted('close')?.[0]?.[0]).toMatchObject({
      name: 'Сохраняемый черновик',
    })
  })

  it('blocks start for unfilled variable, missing unsubscribe, revoked consent and exceeded quota', async () => {
    const wrapper = mount(CampaignWizard, {
      props: {
        segments: [sampleSegment()],
        activeSegment: sampleSegment(),
        evaluation: sampleEvaluation(),
        apiConnected: true,
        demoMode: false,
        initialListId: UUID_LIST,
      },
    })

    await wrapper.find('input[name="campaignName"]').setValue('Акция декабрь')
    await wrapper.findAll('.campaign-wizard__step')[2]!.trigger('click')
    await wrapper.find('input[name="templateRevisionId"]').setValue(UUID_TPL_1)
    // Remove unsubscribe marker and leave {{first_name}} empty
    await wrapper.find('textarea[name="emailBody"]').setValue('Привет, {{first_name}}!')

    await wrapper.findAll('.campaign-wizard__step')[3]!.trigger('click')
    await wrapper.find('input[name="dailyQuota"]').setValue('1')

    await wrapper.findAll('.campaign-wizard__step')[4]!.trigger('click')
    const blockersText = wrapper.find('[data-testid="campaign-blockers"]').text()
    expect(blockersText).toContain('отсутствует обязательная ссылка отписки')
    expect(blockersText).toContain('Не заполнены переменные шаблона: first_name')
    expect(blockersText).toContain('Превышена дневная квота')
    expect(blockersText).toContain('Обнаружено отозванное согласие')
    expect(wrapper.find('[data-testid="campaign-recipient-preview"]').text()).toContain(UUID_C4)
    expect(wrapper.find('[data-testid="campaign-recipient-preview"]').text()).toContain('Согласие отозвано')

    const startBtn = wrapper.findAll('button').find((b) => b.text().includes('Запустить кампанию'))
    expect(startBtn?.attributes('disabled')).toBeDefined()

    // Fix all blockers -> start becomes enabled and emits digest + schedule metadata
    await wrapper.setProps({
      evaluation: sampleEvaluation({
        summary: { totalCandidates: 2, eligibleCount: 2, duplicateCount: 0, excludedCount: 0 },
        excluded: [],
        duplicates: [],
      }),
    })
    await wrapper.findAll('.campaign-wizard__step')[2]!.trigger('click')
    await wrapper.find('textarea[name="emailBody"]').setValue(`Привет, {{first_name}}! ${UNSUBSCRIBE_TOKEN}`)
    await wrapper.find('input[data-var="first_name"]').setValue('Мария')
    await wrapper.findAll('.campaign-wizard__step')[3]!.trigger('click')
    await wrapper.find('input[name="dailyQuota"]').setValue('100')
    await wrapper.findAll('.campaign-wizard__step')[4]!.trigger('click')

    expect(wrapper.find('[data-testid="campaign-blockers"]').exists()).toBe(false)
    expect(startBtn?.attributes('disabled')).toBeUndefined()

    await startBtn!.trigger('click')
    expect(wrapper.emitted('start')?.[0]?.[0]).toBe('digest-abc-123')
    expect(wrapper.emitted('start')?.[0]?.[1]).toMatchObject({
      timezone: 'Europe/Moscow',
      dailyQuota: 100,
      eligibleCount: 2,
    })
  })

  it('emits saveTemplate with parsed variables and unsubscribe status', async () => {
    const wrapper = mount(CampaignWizard, {
      props: { apiConnected: true, demoMode: true },
    })

    await wrapper.find('input[name="campaignName"]').setValue('Шаблон Q1')
    await wrapper.findAll('.campaign-wizard__step')[2]!.trigger('click')
    await wrapper.find('input[name="templateRevisionId"]').setValue(UUID_TPL_1)

    const saveTplBtn = wrapper.findAll('button').find((b) => b.text().includes('Сохранить как шаблон'))
    await saveTplBtn!.trigger('click')

    expect(wrapper.emitted('saveTemplate')?.[0]?.[0]).toMatchObject({
      name: 'Шаблон Q1',
      channel: 'email',
      templateRevisionId: UUID_TPL_1,
      variables: ['first_name'],
      unsubscribeIncluded: true,
    })
  })

  it('fails closed on 403 and hides draft form controls', () => {
    const wrapper = mount(CampaignWizard, {
      props: {
        campaigns: [sampleCampaign()],
        activeCampaign: sampleCampaign(),
        forbidden: true,
        apiConnected: true,
        demoMode: false,
      },
    })

    expect(wrapper.attributes('data-state')).toBe('forbidden')
    expect(wrapper.text()).toContain('Доступ к кампаниям запрещён (403)')
    expect(wrapper.find('input[name="campaignName"]').exists()).toBe(false)
    expect(wrapper.find('#campaign-select').exists()).toBe(false)
  })
})

describe('UI-52 MarketingScreen campaign integration (403, 409/422/network, queryScope)', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    clearServerQueryCache()
    seedSession()
  })

  afterEach(() => {
    vi.restoreAllMocks()
    setApiMode('mock')
  })

  it('preserves user draft input on 409, 422 and network errors when saving campaign', async () => {
    setApiMode('live', 'https://crm.example.test')
    const fetchSpy = vi
      .spyOn(globalThis, 'fetch')
      .mockResolvedValueOnce(jsonResponse({ data: { items: [sampleSegment()], nextCursor: null } }))
      .mockResolvedValueOnce(jsonResponse({ detail: 'Version conflict' }, 409))
      .mockResolvedValueOnce(jsonResponse({ detail: 'Invalid payload' }, 422))
      .mockRejectedValueOnce(new TypeError('Failed to fetch'))

    const wrapper = mount(MarketingScreen)
    await flushPromises()

    const wizard = wrapper.findComponent(CampaignWizard)
    await wizard.find('input[name="campaignName"]').setValue('Черновик для проверки ошибок')
    await wizard.findAll('.campaign-wizard__step')[1]!.trigger('click')
    await wizard.find('input[name="segmentId"]').setValue(UUID_SEG_1)
    await wizard.find('input[name="listId"]').setValue(UUID_LIST)

    const saveBtn = wizard.findAll('button').find((b) => b.text().includes('Сохранить черновик'))
    expect(saveBtn?.attributes('disabled')).toBeUndefined()

    // 409 conflict
    await saveBtn!.trigger('click')
    await flushPromises()
    expect(wizard.text()).toContain('Конфликт версии кампании (409) — ввод сохранён')
    expect((wizard.find('input[name="campaignName"]').element as HTMLInputElement).value).toBe(
      'Черновик для проверки ошибок',
    )

    // 422 validation
    await saveBtn!.trigger('click')
    await flushPromises()
    expect(wizard.text()).toContain('Ошибка валидации (422)')
    expect((wizard.find('input[name="campaignName"]').element as HTMLInputElement).value).toBe(
      'Черновик для проверки ошибок',
    )

    // Network error
    await saveBtn!.trigger('click')
    await flushPromises()
    expect(wizard.text()).toContain('Ошибка операции — ввод сохранён')
    expect((wizard.find('input[name="campaignName"]').element as HTMLInputElement).value).toBe(
      'Черновик для проверки ошибок',
    )
    expect(fetchSpy).toHaveBeenCalledTimes(4)
  })

  it('fails closed on 403 when loading campaigns and wipes loaded data', async () => {
    setApiMode('live', 'https://crm.example.test')
    vi.spyOn(globalThis, 'fetch')
      .mockResolvedValueOnce(jsonResponse({ data: { items: [sampleSegment()], nextCursor: null } }))
      .mockResolvedValueOnce(jsonResponse({ data: { items: [sampleCampaign()], nextCursor: null } }))
      .mockResolvedValueOnce(jsonResponse({ detail: 'Forbidden' }, 403))

    const wrapper = mount(MarketingScreen)
    await flushPromises()

    const loadBtn = wrapper.findAll('button').find((b) => b.text().includes('Загрузить кампании'))
    await loadBtn!.trigger('click')
    await flushPromises()

    const wizard = wrapper.findComponent(CampaignWizard)
    expect(wizard.find('#campaign-select').exists()).toBe(true)

    // Second load returns 403 -> wipes campaign data and locks out wizard
    await loadBtn!.trigger('click')
    await flushPromises()

    expect(wizard.attributes('data-state')).toBe('forbidden')
    expect(wizard.find('#campaign-select').exists()).toBe(false)
  })

  it('isolates campaign state and draft by queryScope and aborts in-flight campaign requests', async () => {
    setApiMode('live', 'https://crm.example.test')
    const session = useSessionStore()

    let resolveLateCampaigns!: (res: Response) => void
    let campaignSignal: AbortSignal | undefined

    const fetchSpy = vi
      .spyOn(globalThis, 'fetch')
      .mockResolvedValueOnce(jsonResponse({ data: { items: [sampleSegment()], nextCursor: null } }))
      .mockImplementationOnce(
        (_url, init) =>
          new Promise<Response>((resolve) => {
            campaignSignal = init?.signal ?? undefined
            resolveLateCampaigns = resolve
          }),
      )
      .mockResolvedValueOnce(jsonResponse({ data: { items: [], nextCursor: null } }))
      .mockResolvedValueOnce(
        jsonResponse({
          data: {
            items: [sampleCampaign({ id: UUID_CAMP_2, name: 'Кампания компании 2' })],
            nextCursor: null,
          },
        }),
      )

    const wrapper = mount(MarketingScreen)
    await flushPromises()

    const wizard = wrapper.findComponent(CampaignWizard)
    await wizard.find('input[name="campaignName"]').setValue('Черновик компании 1')

    const loadBtn = wrapper.findAll('button').find((b) => b.text().includes('Загрузить кампании'))
    await loadBtn!.trigger('click')
    await nextTick()
    expect(fetchSpy).toHaveBeenCalledTimes(2)

    // Switch tenant/company scope before response arrives
    session.activeCompanyId = 'comp-2'
    session.invalidateContext()
    await flushPromises()

    expect(campaignSignal?.aborted).toBe(true)
    expect((wizard.find('input[name="campaignName"]').element as HTMLInputElement).value).toBe('')

    // Load comp-2 campaigns
    const loadBtn2 = wrapper.findAll('button').find((b) => b.text().includes('Загрузить кампании'))
    await loadBtn2!.trigger('click')
    await flushPromises()
    expect(getHeader(fetchSpy.mock.calls[3]?.[1], 'FlexCrm-Company-Id')).toBe('comp-2')
    expect(wizard.text()).toContain('Кампания компании 2')

    // Late comp-1 response must be ignored
    resolveLateCampaigns(
      jsonResponse({
        data: {
          items: [sampleCampaign({ id: UUID_CAMP_1, name: 'УТЕЧКА КАМПАНИИ 1' })],
          nextCursor: null,
        },
      }),
    )
    await flushPromises()

    expect(wizard.text()).toContain('Кампания компании 2')
    expect(wizard.text()).not.toContain('УТЕЧКА КАМПАНИИ 1')
  })
})
