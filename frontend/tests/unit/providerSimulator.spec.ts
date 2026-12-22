import { flushPromises, mount, config } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick, vaporInteropPlugin } from 'vue'
import { clearServerQueryCache, setApiRuntime } from '~/core/api/clientSingleton'
import { createMockTransport } from '~/core/api/mockTransport'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import ProviderSettings from '~/features/personnel/ProviderSettings.vue'
import { useSessionStore } from '~/stores/session.store'

const COMPANY_A = '0193f1a0-0000-7000-8000-000000009001'
const COMPANY_B = '0193f1a0-0000-7000-8000-000000009002'
const ROLE_HR = '0193f1a0-0000-7000-8000-000000007002'
const ROLE_OUTSIDER = '0193f1a0-0000-7000-8000-000000007099'
const ACTOR_1 = '0193f1a0-0000-7000-8000-000000008001'
const LEGAL_ENTITY_1 = '0193f1a0-0000-7000-8000-000000000057'
const REP_1 = '0193f1a0-0000-7000-8000-000000000101'
const PROFILE_1 = '0193f1a0-0000-7000-8000-000000004001'
const PROFILE_2 = '0193f1a0-0000-7000-8000-000000004002'
const FOREIGN_SECRET = 'FOREIGN_PROFILE_SECRET_999'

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

function seedSession(companyId = COMPANY_A, roleId = ROLE_HR, accountId = 'acc-1') {
  const session = useSessionStore()
  session.identity = {
    id: ACTOR_1,
    name: 'Кадровый специалист',
    email: 'hr@example.test',
    locale: 'ru',
  }
  session.activeAccountId = accountId
  session.activeCompanyId = companyId
  session.activeRoleId = roleId
  session.sessionEpoch = 1
  session.hydrated = true
  return session
}

function setApiMode(mode: 'mock' | 'live') {
  setApiRuntime({
    api: createMockTransport(),
    config: { ...DEFAULT_RUNTIME_CONFIG, apiMode: mode, apiBaseUrl: '' },
  })
}

describe('ProviderSettings & Goskey simulator (UI-62)', () => {
  beforeEach(() => {
    config.global.plugins = [vaporInteropPlugin]
    setActivePinia(createPinia())
    clearServerQueryCache()
    setApiMode('mock')
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
  })

  it('displays explicit mockup label and makes zero fetch calls in mock mode', async () => {
    seedSession()
    const fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(ProviderSettings)
    await flushPromises()

    expect(fetchMock).not.toHaveBeenCalled()
    expect(wrapper.find('[data-mockup-badge]').text()).toBe(
      'Макет · имитатор / без реального провайдера и Госключа',
    )
    expect(wrapper.find('[data-simulator-boundary-notice]').text()).toContain(
      'Макет · имитатор / без реального провайдера и Госключа',
    )
    expect(wrapper.find('[data-provider-disconnected]').exists()).toBe(true)

    wrapper.unmount()
  })

  it('sends context headers, AbortSignal, and stable Idempotency-Key + validFrom on retry in live mode', async () => {
    setApiMode('live')
    seedSession(COMPANY_A, ROLE_HR)

    const calls: Array<{ url: string; method: string; init: RequestInit | undefined; body: unknown }> = []
    let postCount = 0
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input)
      const method = init?.method ?? 'GET'
      const body = init?.body ? JSON.parse(String(init.body)) : undefined
      calls.push({ url, method, init, body })

      if (method === 'GET') {
        return jsonResponse({
          items: [
            {
              profileRef: PROFILE_1,
              legalEntityRef: LEGAL_ENTITY_1,
              provider: 'goskey_simulator',
              providerScopeKey: 'simulator:goskey-synthetic-happy-path',
              profileVersion: 1,
              validFrom: '2026-12-20T00:00:00Z',
              retiredAt: null,
            },
          ],
          nextCursor: null,
        })
      }

      postCount += 1
      if (postCount === 1) {
        return jsonResponse({ detail: 'Temporary conflict' }, 409)
      }
      return jsonResponse(
        {
          profileRef: PROFILE_2,
          legalEntityRef: LEGAL_ENTITY_1,
          provider: 'goskey_simulator',
          profileVersion: 2,
        },
        201,
      )
    })
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(ProviderSettings)
    await flushPromises()

    expect(calls[0]!.url).toContain('/api/v1/processes/signing/profiles?limit=25')
    expect(getHeader(calls[0]!.init, 'FlexCrm-Company-Id')).toBe(COMPANY_A)
    expect(getHeader(calls[0]!.init, 'FlexCrm-Active-Role')).toBe(ROLE_HR)
    expect(calls[0]!.init?.signal).toBeInstanceOf(AbortSignal)

    await wrapper.find('[data-provider-legal-entity]').setValue(LEGAL_ENTITY_1)
    await wrapper.find('[data-provider-representative]').setValue(REP_1)
    await wrapper.find('[data-provider-expected-version]').setValue('1')
    await wrapper.find('[data-provider-scenario]').setValue('goskey-retry-case')
    await wrapper.find('form').trigger('submit.prevent')
    await flushPromises()

    // First POST failed with 409 — form inputs preserved
    expect(wrapper.find('[data-provider-error]').text()).toContain('409')
    expect((wrapper.find('[data-provider-legal-entity]').element as HTMLInputElement).value).toBe(LEGAL_ENTITY_1)
    expect((wrapper.find('[data-provider-scenario]').element as HTMLInputElement).value).toBe('goskey-retry-case')

    const firstPost = calls.find((c) => c.method === 'POST')!
    const firstKey = getHeader(firstPost.init, 'Idempotency-Key')
    expect(firstKey).toBeTruthy()
    expect(getHeader(firstPost.init, 'FlexCrm-Company-Id')).toBe(COMPANY_A)
    expect(getHeader(firstPost.init, 'FlexCrm-Active-Role')).toBe(ROLE_HR)
    expect(firstPost.init?.signal).toBeInstanceOf(AbortSignal)

    // Retry with identical payload reuses same Idempotency-Key AND validFrom
    await wrapper.find('form').trigger('submit.prevent')
    await flushPromises()

    const posts = calls.filter((c) => c.method === 'POST')
    expect(posts).toHaveLength(2)
    expect(getHeader(posts[1]!.init, 'Idempotency-Key')).toBe(firstKey)
    expect((posts[1]!.body as { validFrom: string }).validFrom).toBe(
      (posts[0]!.body as { validFrom: string }).validFrom,
    )
    expect(wrapper.find('[data-provider-notice]').text()).toContain('v2')
    expect(wrapper.emitted('saved')?.[0]?.[0]).toMatchObject({ profileRef: PROFILE_2, profileVersion: 2 })

    wrapper.unmount()
  })

  it('rejects invalid UUID client-side without firing fetch', async () => {
    setApiMode('live')
    seedSession()
    const fetchMock = vi.fn(async () => jsonResponse({ items: [] }))
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(ProviderSettings)
    await flushPromises()
    const countAfterMount = fetchMock.mock.calls.length

    await wrapper.find('[data-provider-legal-entity]').setValue('not-a-uuid')
    await wrapper.find('form').trigger('submit.prevent')
    await flushPromises()

    expect(fetchMock.mock.calls.length).toBe(countAfterMount)
    expect(wrapper.find('[data-provider-error]').text()).toContain('UUID')

    wrapper.unmount()
  })

  it('runs simulator success scenario: return from app stays uncertain until explicit reconcile', async () => {
    seedSession()
    const fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(ProviderSettings)
    await flushPromises()

    await wrapper.find('[data-provider-tab="simulator"]').trigger('click')
    await wrapper.find('[data-simulator-scenario]').setValue('success')
    await wrapper.find('[data-simulator-launch]').trigger('click')
    await nextTick()

    expect(wrapper.find('[data-simulator-attempt-state]').text()).toBe('Отправлено (имитатор)')

    // Returning from external app must NOT auto-confirm
    await wrapper.find('[data-simulator-return]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-simulator-attempt-state]').text()).toBe('Ожидает сверки')
    expect(wrapper.find('[data-simulator-notice]').text()).toContain('не подтверждает подпись')

    // Explicit reconcile yields synthetic confirmed status
    await wrapper.find('[data-simulator-reconcile]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-simulator-attempt-state]').text()).toBe('Подтверждено')
    expect(wrapper.find('[data-simulator-attempt-note]').text()).toContain('без юридической силы')
    expect(wrapper.find('[data-simulator-reconcile-count]').text()).toBe('1')
    expect(fetchMock).not.toHaveBeenCalled()

    wrapper.unmount()
  })

  it('runs simulator refused scenario and records refusal state', async () => {
    seedSession()
    const wrapper = mount(ProviderSettings)
    await flushPromises()

    await wrapper.find('[data-provider-tab="simulator"]').trigger('click')
    await wrapper.find('[data-simulator-scenario]').setValue('refused')
    await wrapper.find('[data-simulator-launch]').trigger('click')
    await nextTick()

    await wrapper.find('[data-simulator-reconcile]').trigger('click')
    await nextTick()

    expect(wrapper.find('[data-simulator-attempt-state]').text()).toBe('Отказ')
    expect(wrapper.find('[data-simulator-attempt-note]').text()).toContain('отказ')
    expect(wrapper.find('[data-simulator-reconcile]').exists()).toBe(false)

    wrapper.unmount()
  })

  it('keeps uncertain attempt waiting across return and repeated reconciles', async () => {
    seedSession()
    const wrapper = mount(ProviderSettings)
    await flushPromises()

    await wrapper.find('[data-provider-tab="simulator"]').trigger('click')
    await wrapper.find('[data-simulator-scenario]').setValue('uncertain')
    await wrapper.find('[data-simulator-launch]').trigger('click')
    await nextTick()

    await wrapper.find('[data-simulator-return]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-simulator-attempt-state]').text()).toBe('Ожидает сверки')

    await wrapper.find('[data-simulator-reconcile]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-simulator-attempt-state]').text()).toBe('Ожидает сверки')
    expect(wrapper.find('[data-simulator-reconcile-count]').text()).toBe('1')

    await wrapper.find('[data-simulator-reconcile]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-simulator-attempt-state]').text()).toBe('Ожидает сверки')
    expect(wrapper.find('[data-simulator-reconcile-count]').text()).toBe('2')
    expect(wrapper.find('[data-simulator-notice]').text()).toContain('Не считайте документ подписанным')

    wrapper.unmount()
  })

  it('deduplicates repeated launch with identical Idempotency-Key and allows explicit new attempt', async () => {
    seedSession()
    const wrapper = mount(ProviderSettings)
    await flushPromises()

    await wrapper.find('[data-provider-tab="simulator"]').trigger('click')
    await wrapper.find('[data-simulator-document]').setValue('Приказ об отпуске (макет)')
    await wrapper.find('[data-simulator-launch]').trigger('click')
    await nextTick()

    const firstKey = wrapper.find('[data-simulator-idempotency-key]').text()
    expect(wrapper.findAll('[data-simulator-history-item]')).toHaveLength(1)

    // Repeat click without changing parameters -> same key, no duplicate history item
    await wrapper.find('[data-simulator-launch]').trigger('click')
    await nextTick()

    expect(wrapper.findAll('[data-simulator-history-item]')).toHaveLength(1)
    expect(wrapper.find('[data-simulator-idempotency-key]').text()).toBe(firstKey)
    expect(wrapper.find('[data-simulator-notice]').text()).toContain('дубликат попытки не создан')

    // Explicit new intent generates a distinct key and second history item
    await wrapper.find('[data-simulator-new-intent]').trigger('click')
    await wrapper.find('[data-simulator-launch]').trigger('click')
    await nextTick()

    expect(wrapper.findAll('[data-simulator-history-item]')).toHaveLength(2)
    expect(wrapper.find('[data-simulator-idempotency-key]').text()).not.toBe(firstKey)

    wrapper.unmount()
  })

  it('does not reassign an already started attempt when provider profile changes', async () => {
    seedSession()
    const wrapper = mount(ProviderSettings)
    await flushPromises()

    // Create local mock profile v1 (goskey_simulator)
    await wrapper.find('[data-provider-legal-entity]').setValue(LEGAL_ENTITY_1)
    await wrapper.find('[data-provider-select]').setValue('goskey_simulator')
    await wrapper.find('[data-provider-expected-version]').setValue('0')
    await wrapper.find('form').trigger('submit.prevent')
    await nextTick()

    // Launch simulator attempt locked to goskey_simulator · v1
    await wrapper.find('[data-provider-tab="simulator"]').trigger('click')
    await wrapper.find('[data-simulator-launch]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-simulator-locked-profile]').text()).toBe('goskey_simulator · v1')

    // Switch provider and save a new local profile version (simulator · v1)
    await wrapper.find('[data-provider-tab="settings"]').trigger('click')
    await wrapper.find('[data-provider-select]').setValue('simulator')
    await wrapper.find('[data-provider-expected-version]').setValue('0')
    await wrapper.find('form').trigger('submit.prevent')
    await nextTick()

    // Select the new profile into simulator
    const selectButtons = wrapper.findAll('[data-select-profile]')
    await selectButtons[0]!.trigger('click')
    await nextTick()

    expect(wrapper.find('[data-simulator-current-profile]').text()).toContain('simulator · v1')
    expect(wrapper.find('[data-simulator-locked-profile]').text()).toBe('goskey_simulator · v1')
    expect(wrapper.find('[data-simulator-profile-lock-notice]').exists()).toBe(true)

    wrapper.unmount()
  })

  it('supports window expiry, cancellation, and conflict states independently of process deadline', async () => {
    seedSession()
    const wrapper = mount(ProviderSettings)
    await flushPromises()

    await wrapper.find('[data-provider-tab="simulator"]').trigger('click')
    await wrapper.find('[data-simulator-scenario]').setValue('conflict')
    await wrapper.find('[data-simulator-launch]').trigger('click')
    await nextTick()

    await wrapper.find('[data-simulator-reconcile]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-simulator-attempt-state]').text()).toBe('Конфликт статусов — нужна проверка')
    expect(wrapper.find('[data-simulator-error]').text()).toContain('автоматическое завершение заблокировано')

    await wrapper.find('[data-simulator-new-intent]').trigger('click')
    await wrapper.find('[data-simulator-scenario]').setValue('uncertain')
    await wrapper.find('[data-simulator-launch]').trigger('click')
    await nextTick()
    await wrapper.find('[data-simulator-expire]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-simulator-attempt-state]').text()).toBe('Срок попытки истёк')

    await wrapper.find('[data-simulator-new-intent]').trigger('click')
    await wrapper.find('[data-simulator-launch]').trigger('click')
    await nextTick()
    await wrapper.find('[data-simulator-cancel]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-simulator-attempt-state]').text()).toBe('Отменено')

    wrapper.unmount()
  })

  it('fails closed on 403 from profiles API without leaking backend detail or foreign records', async () => {
    setApiMode('live')
    seedSession(COMPANY_A, ROLE_OUTSIDER)
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => jsonResponse({ detail: `LEAK_${FOREIGN_SECRET}` }, 403)),
    )

    const wrapper = mount(ProviderSettings)
    await flushPromises()

    expect(wrapper.find('[data-provider-forbidden]').text()).toContain('403')
    expect(wrapper.text()).not.toContain(FOREIGN_SECRET)
    expect(wrapper.findAll('[data-profile-item]')).toHaveLength(0)
    expect(wrapper.find('[data-simulator-panel]').exists()).toBe(false)
    expect(wrapper.find('[data-provider-save]').exists()).toBe(false)

    wrapper.unmount()
  })

  it('fails closed on 403 simulator scenario and clears prior attempts', async () => {
    seedSession()
    const wrapper = mount(ProviderSettings)
    await flushPromises()

    await wrapper.find('[data-provider-tab="simulator"]').trigger('click')
    await wrapper.find('[data-simulator-launch]').trigger('click')
    await nextTick()
    expect(wrapper.findAll('[data-simulator-history-item]')).toHaveLength(1)

    await wrapper.find('[data-simulator-scenario]').setValue('forbidden')
    await wrapper.find('[data-simulator-launch]').trigger('click')
    await nextTick()

    expect(wrapper.find('[data-provider-forbidden]').text()).toContain('403')
    expect(wrapper.findAll('[data-simulator-history-item]')).toHaveLength(0)
    expect(wrapper.find('[data-simulator-panel]').exists()).toBe(false)

    wrapper.unmount()
  })

  it('isolates profiles and simulator attempts by queryScope and aborts stale requests', async () => {
    setApiMode('live')
    const session = seedSession(COMPANY_A, ROLE_HR)

    let resolveFirst!: (res: Response) => void
    let firstSignal: AbortSignal | undefined
    let callIndex = 0
    vi.stubGlobal(
      'fetch',
      vi.fn((_input: RequestInfo | URL, init?: RequestInit) => {
        callIndex += 1
        if (callIndex === 1) {
          firstSignal = init?.signal ?? undefined
          return new Promise<Response>((resolve) => {
            resolveFirst = resolve
          })
        }
        return Promise.resolve(
          jsonResponse({
            items: [
              {
                profileRef: PROFILE_2,
                legalEntityRef: COMPANY_B,
                provider: 'simulator',
                profileVersion: 1,
              },
            ],
            nextCursor: null,
          }),
        )
      }),
    )

    const wrapper = mount(ProviderSettings)
    await nextTick()

    // Create a local simulator attempt while in Company A
    await wrapper.find('[data-provider-tab="simulator"]').trigger('click')
    await wrapper.find('[data-simulator-document]').setValue('Документ компании A')
    await wrapper.find('[data-simulator-launch]').trigger('click')
    await nextTick()
    expect(wrapper.findAll('[data-simulator-history-item]')).toHaveLength(1)

    // Switch queryScope to Company B before Company A request settles
    session.activeCompanyId = COMPANY_B
    await flushPromises()

    expect(firstSignal?.aborted).toBe(true)

    // Late response from Company A must be ignored
    resolveFirst(
      jsonResponse({
        items: [
          {
            profileRef: PROFILE_1,
            legalEntityRef: COMPANY_A,
            provider: 'goskey_simulator',
            profileVersion: 9,
          },
        ],
        nextCursor: null,
      }),
    )
    await flushPromises()

    expect(wrapper.find(`[data-profile-item="${PROFILE_1}"]`).exists()).toBe(false)
    expect(wrapper.find(`[data-profile-item="${PROFILE_2}"]`).exists()).toBe(true)
    expect(wrapper.findAll('[data-simulator-history-item]')).toHaveLength(0)
    expect(wrapper.text()).not.toContain('Документ компании A')

    wrapper.unmount()
  })

  it('emits close on Escape key', async () => {
    seedSession()
    const wrapper = mount(ProviderSettings)
    await flushPromises()

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await nextTick()

    expect(wrapper.emitted('close')).toHaveLength(1)
    wrapper.unmount()
  })
})
