import { flushPromises, mount, config } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick, vaporInteropPlugin } from 'vue'
import { clearServerQueryCache, setApiRuntime } from '~/core/api/clientSingleton'
import { createMockTransport } from '~/core/api/mockTransport'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import { RegisterSettings, VaultScreen } from '~/features/signing'
import RevisionSheet, { type SigningArtifactDetail } from '~/features/signing/RevisionSheet.vue'
import { useSessionStore } from '~/stores/session.store'

vi.mock('~/components/ui/FxSheet.vue', async () => {
  const { defineComponent: def, h: create } = await import('vue')
  return {
    default: def({
      name: 'FxSheet',
      props: {
        show: { type: Boolean, default: false },
        title: { type: String, default: '' },
        width: { type: Number, default: 500 },
        busy: { type: Boolean, default: false },
      },
      emits: ['close', 'afterLeave'],
      setup(props, { slots, emit }) {
        return () =>
          props.show
            ? create('div', { 'data-mock-sheet': 'true', 'aria-label': props.title }, [
                create(
                  'button',
                  {
                    type: 'button',
                    'data-mock-sheet-close': 'true',
                    onClick: () => {
                      emit('close')
                      emit('afterLeave')
                    },
                  },
                  'Закрыть лист',
                ),
                slots.default?.(),
              ])
            : null
      },
    }),
  }
})

const ART_1 = '0193f1a0-0000-7000-8000-000000003001'
const ART_2 = '0193f1a0-0000-7000-8000-000000003002'
const NODE_1 = '0193f1a0-0000-7000-8000-000000003101'
const REV_1 = '0193f1a0-0000-7000-8000-000000003201'
const REV_2 = '0193f1a0-0000-7000-8000-000000003202'
const ENV_1 = '0193f1a0-0000-7000-8000-000000002001'
const PARTY_1 = '0193f1a0-0000-7000-8000-000000002011'
const COMPANY_A = '0193f1a0-0000-7000-8000-000000009001'
const COMPANY_B = '0193f1a0-0000-7000-8000-000000009002'
const ROLE_1 = '0193f1a0-0000-7000-8000-000000007001'
const ROLE_2 = '0193f1a0-0000-7000-8000-000000007002'
const ACTOR_1 = '0193f1a0-0000-7000-8000-000000008001'
const DIGEST_1 = 'a'.repeat(64)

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

function makeItem(overrides: Partial<{
  artifactId: string
  nodeId: string
  revisionKind: 'file' | 'document'
  revisionRef: string
  state: 'sealed' | 'held'
  hold: boolean
  issuedAt: string
}> = {}) {
  return {
    artifactId: ART_1,
    nodeId: NODE_1,
    revisionKind: 'document' as const,
    revisionRef: REV_1,
    state: 'sealed' as const,
    hold: false,
    issuedAt: '2026-12-01T10:00:00Z',
    ...overrides,
  }
}

function makeDetail(overrides: Partial<SigningArtifactDetail> = {}): SigningArtifactDetail {
  return {
    artifactId: ART_1,
    nodeId: NODE_1,
    revisionKind: 'document',
    revisionRef: REV_1,
    state: 'sealed',
    hold: false,
    capabilities: ['read', 'verify', 'download'],
    issuedAt: '2026-12-01T10:00:00Z',
    artifactDigest: DIGEST_1,
    ...overrides,
  }
}

describe('vaultScreen (UI-60)', () => {
  beforeEach(() => {
    config.global.plugins = [vaporInteropPlugin]
    setActivePinia(createPinia())
    clearServerQueryCache()
    setApiRuntime({
      api: createMockTransport(),
      config: { ...DEFAULT_RUNTIME_CONFIG, apiMode: 'live', apiBaseUrl: '' },
    })
    const session = useSessionStore()
    session.activeCompanyId = COMPANY_A
    session.activeRoleId = ROLE_1
    session.identity = {
      id: ACTOR_1,
      email: 'auditor@example.test',
      name: 'Аудитор',
      locale: 'ru',
    }
    const store = new Map<string, string>()
    const memoryStorage: Storage = {
      get length() {
        return store.size
      },
      clear: () => store.clear(),
      getItem: (key: string) => store.get(key) ?? null,
      key: (index: number) => [...store.keys()][index] ?? null,
      removeItem: (key: string) => {
        store.delete(key)
      },
      setItem: (key: string, value: string) => {
        store.set(key, String(value))
      },
    }
    Object.defineProperty(window, 'localStorage', {
      value: memoryStorage,
      configurable: true,
      writable: true,
    })
    window.history.replaceState({}, '', '/work/vault')
  })

  afterEach(() => {
    config.global.plugins = []
    vi.restoreAllMocks()
    clearServerQueryCache()
    window.history.replaceState({}, '', '/')
  })

  it('sends FlexCrm-Company-Id, FlexCrm-Active-Role and AbortSignal on list, read, verify and download-grant', async () => {
    const captured: Array<{ url: string; method: string; init?: RequestInit }> = []
    const openSpy = vi.spyOn(window, 'open').mockImplementation(() => null)
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
        const url = String(input)
        const method = init?.method ?? 'GET'
        captured.push({ url, method, init })
        if (method === 'POST' && url.endsWith('/download-grant')) {
          return jsonResponse({ downloadPath: '/api/v1/files/stream/grant-1', expiresIn: 60 })
        }
        if (url.includes(`/signing/safe/${ART_1}`)) {
          return jsonResponse(makeDetail())
        }
        return jsonResponse({ items: [makeItem()], nextCursor: null })
      }),
    )

    const wrapper = mount(VaultScreen, { props: { envelopeRef: ENV_1 } })
    await flushPromises()

    await wrapper.find(`[data-vault-open="${ART_1}"]`).trigger('click')
    await flushPromises()
    await wrapper.find('[data-signing-action="verify"]').trigger('click')
    await flushPromises()
    await wrapper.find('[data-signing-action="download"]').trigger('click')
    await flushPromises()

    expect(captured.length).toBe(4)
    for (const call of captured) {
      expect(getHeader(call.init, 'FlexCrm-Company-Id')).toBe(COMPANY_A)
      expect(getHeader(call.init, 'FlexCrm-Active-Role')).toBe(ROLE_1)
      expect(call.init?.signal).toBeInstanceOf(AbortSignal)
      expect(call.init?.cache).toBe('no-store')
      expect(call.init?.redirect).toBe('error')
    }

    const downloadCall = captured[3]!
    expect(downloadCall.method).toBe('POST')
    expect(JSON.parse(String(downloadCall.init?.body))).toEqual({
      revisionRef: REV_1,
      envelopeRef: ENV_1,
    })
    expect(openSpy).toHaveBeenCalledWith(
      '/api/v1/files/stream/grant-1',
      '_blank',
      'noopener,noreferrer',
    )
  })

  it('aborts in-flight safe request when global context cache is invalidated', async () => {
    let listSignal: AbortSignal | undefined
    vi.stubGlobal(
      'fetch',
      vi.fn((_input: RequestInfo | URL, init?: RequestInit) => {
        listSignal = init?.signal as AbortSignal | undefined
        return new Promise<Response>(() => {})
      }),
    )

    mount(VaultScreen)
    await nextTick()
    expect(listSignal).toBeInstanceOf(AbortSignal)
    expect(listSignal?.aborted).toBe(false)

    clearServerQueryCache()
    expect(listSignal?.aborted).toBe(true)
  })

  it('renders localized table, applies server/client filters, validates UUID and appends pages', async () => {
    const urls: string[] = []
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => {
        const url = String(input)
        urls.push(url)
        if (url.includes('cursor=c1')) {
          return jsonResponse({
            items: [
              makeItem(), // duplicate ignored
              makeItem({
                artifactId: ART_2,
                revisionKind: 'file',
                revisionRef: REV_2,
                state: 'held',
                hold: true,
              }),
            ],
            nextCursor: null,
          })
        }
        return jsonResponse({
          items: [makeItem()],
          nextCursor: 'c1',
        })
      }),
    )

    const wrapper = mount(VaultScreen)
    await flushPromises()

    expect(wrapper.find(`[data-vault-artifact="${ART_1}"]`).text()).toContain('Закреплено')
    expect(wrapper.find(`[data-vault-artifact="${ART_1}"]`).text()).toContain('Документ')
    expect(wrapper.find(`[data-vault-artifact="${ART_1}"]`).text()).toContain('Не сверено')

    // Load next page and verify deduplication + append
    await wrapper.find('.signing-vault__pager button').trigger('click')
    await flushPromises()
    expect(wrapper.findAll('[data-vault-artifact]')).toHaveLength(2)
    expect(wrapper.find(`[data-vault-artifact="${ART_2}"]`).text()).toContain('На удержании')
    expect(wrapper.find(`[data-vault-artifact="${ART_2}"]`).text()).toContain('Удерживается')

    // Client-side revision kind filter
    await wrapper.find('[data-vault-kind-filter]').setValue('file')
    await nextTick()
    expect(wrapper.findAll('[data-vault-artifact]')).toHaveLength(1)
    expect(wrapper.find(`[data-vault-artifact="${ART_2}"]`).exists()).toBe(true)

    // Invalid partyId UUID fails locally without firing a fetch
    const callsBefore = urls.length
    await wrapper.find('#vault-party-filter').setValue('not-a-uuid')
    await wrapper.find('form.signing-vault__filters').trigger('submit')
    await flushPromises()
    expect(urls.length).toBe(callsBefore)
    expect(wrapper.find('[data-vault-filter-error]').text()).toContain('UUID')

    // Valid partyId and state filter hit backend
    await wrapper.find('#vault-party-filter').setValue(PARTY_1)
    await wrapper.find('[data-vault-state-filter]').setValue('held')
    await wrapper.find('form.signing-vault__filters').trigger('submit')
    await flushPromises()
    expect(urls[urls.length - 1]).toContain(`partyId=${PARTY_1}`)
    expect(urls[urls.length - 1]).toContain('state=held')

    // Reset filters clears inputs and reloads
    await wrapper.find('[data-vault-reset-filters]').trigger('click')
    await flushPromises()
    expect(urls[urls.length - 1]).not.toContain('partyId=')
    expect(urls[urls.length - 1]).not.toContain('state=')
  })

  it('shows empty state and error state with local retry', async () => {
    let attempt = 0
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => {
        attempt += 1
        if (attempt === 1) {
          return jsonResponse({ message: 'unavailable' }, 503)
        }
        return jsonResponse({ items: [], nextCursor: null })
      }),
    )

    const wrapper = mount(VaultScreen)
    await flushPromises()

    expect(wrapper.find('[data-state="error"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Служба сейфа временно недоступна')

    await wrapper.find('[data-state="error"] button').trigger('click')
    await flushPromises()

    expect(attempt).toBe(2)
    expect(wrapper.find('[data-state="empty"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Документы не найдены')
  })

  it('fails closed on 403 list response and clears previous rows and open sheet', async () => {
    let forbidden = false
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => {
        const url = String(input)
        if (forbidden) return jsonResponse({ message: 'forbidden' }, 403)
        if (url.includes(`/signing/safe/${ART_1}`)) return jsonResponse(makeDetail())
        return jsonResponse({ items: [makeItem()], nextCursor: null })
      }),
    )

    const wrapper = mount(VaultScreen)
    await flushPromises()
    await wrapper.find(`[data-vault-open="${ART_1}"]`).trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-signing-revision-sheet]').exists()).toBe(true)

    forbidden = true
    await wrapper.find('.signing-vault__filters').trigger('submit')
    await flushPromises()

    expect(wrapper.find('[data-state="error"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('403')
    expect(wrapper.find(`[data-vault-artifact="${ART_1}"]`).exists()).toBe(false)
    expect(wrapper.find('[data-signing-revision-sheet]').exists()).toBe(false)
  })

  it('never shows "Проверено" without confirming data and requires explicit verify check', async () => {
    let withDigest = false
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => {
        const url = String(input)
        if (url.includes(`/signing/safe/${ART_1}`)) {
          return jsonResponse(
            withDigest
              ? makeDetail({ capabilities: ['read', 'verify'], artifactDigest: DIGEST_1 })
              : makeDetail({ capabilities: ['read'], artifactDigest: undefined }),
          )
        }
        return jsonResponse({ items: [makeItem()], nextCursor: null })
      }),
    )

    const wrapper = mount(VaultScreen)
    await flushPromises()

    // Case 1: no verify capability / no digest
    await wrapper.find(`[data-vault-open="${ART_1}"]`).trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-signing-verification-status]').attributes('data-verification-state')).toBe('missing')
    expect(wrapper.find('[data-signing-verification-status]').text()).toBe('Нет подтверждающих данных')
    expect(wrapper.find('[data-signing-no-materials]').exists()).toBe(true)
    expect(wrapper.find('[data-signing-action="verify"]').exists()).toBe(false)
    expect(wrapper.find('[data-signing-action="download"]').exists()).toBe(false)

    // Case 2: digest present, unverified until user verifies
    withDigest = true
    await wrapper.find('[data-mock-sheet-close]').trigger('click')
    await wrapper.find(`[data-vault-open="${ART_1}"]`).trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-signing-verification-status]').attributes('data-verification-state')).toBe('unverified')
    expect(wrapper.find('[data-signing-verification-status]').text()).toBe('Не сверено')
    expect(wrapper.find('[data-signing-digest]').text()).toBe(DIGEST_1)

    // After verify succeeds with digest, status becomes "Проверено"
    await wrapper.find('[data-signing-action="verify"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-signing-verification-status]').attributes('data-verification-state')).toBe('verified')
    expect(wrapper.find('[data-signing-verification-status]').text()).toBe('Проверено')
    expect(wrapper.find(`[data-vault-artifact="${ART_1}"]`).text()).toContain('Проверено')
  })

  it('fails closed on download-grant 403, missing envelopeRef, and invalid stream URL', async () => {
    const openSpy = vi.spyOn(window, 'open').mockImplementation(() => null)
    let grantMode: '403' | 'bad-url' | 'network' = '403'
    const postBodies: unknown[] = []

    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
        const url = String(input)
        if (init?.method === 'POST' && url.endsWith('/download-grant')) {
          postBodies.push(JSON.parse(String(init.body)))
          if (grantMode === '403') return jsonResponse({ message: 'denied' }, 403)
          if (grantMode === 'bad-url') return jsonResponse({ downloadPath: 'https://evil.example/file' })
          throw new TypeError('network down')
        }
        if (url.includes(`/signing/safe/${ART_1}`)) return jsonResponse(makeDetail())
        return jsonResponse({ items: [makeItem()], nextCursor: null })
      }),
    )

    // Without envelopeRef: fails locally before POST
    const noEnvWrapper = mount(VaultScreen)
    await flushPromises()
    await noEnvWrapper.find(`[data-vault-open="${ART_1}"]`).trigger('click')
    await flushPromises()
    await noEnvWrapper.find('[data-signing-action="download"]').trigger('click')
    await flushPromises()
    expect(postBodies).toHaveLength(0)
    expect(noEnvWrapper.text()).toContain('envelopeRef')
    expect(openSpy).not.toHaveBeenCalled()

    // With envelopeRef: 403, bad URL, network error all fail closed
    const wrapper = mount(VaultScreen, { props: { envelopeRef: ENV_1 } })
    await flushPromises()
    await wrapper.find(`[data-vault-open="${ART_1}"]`).trigger('click')
    await flushPromises()

    await wrapper.find('[data-signing-action="download"]').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('403')
    expect(openSpy).not.toHaveBeenCalled()

    grantMode = 'bad-url'
    await wrapper.find('[data-signing-action="download"]').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('некорректный адрес загрузки')
    expect(openSpy).not.toHaveBeenCalled()

    grantMode = 'network'
    await wrapper.find('[data-signing-action="download"]').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('uncertain')
    expect(openSpy).not.toHaveBeenCalled()
  })

  it('opens linked artifact from query params and warns on malformed deep-link UUID', async () => {
    window.history.replaceState({}, '', `/work/vault?envelopeRef=${ENV_1}&artifact=${ART_1}`)
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => {
        const url = String(input)
        if (url.includes(`/signing/safe/${ART_1}`)) return jsonResponse(makeDetail())
        return jsonResponse({ items: [makeItem()], nextCursor: null })
      }),
    )

    const wrapper = mount(VaultScreen)
    await flushPromises()

    expect(wrapper.find('[data-vault-envelope-context]').text()).toContain(ENV_1)
    expect(wrapper.find('[data-signing-revision-sheet]').exists()).toBe(true)
    expect(wrapper.find('[data-signing-artifact-id]').text()).toBe(ART_1)

    window.history.replaceState({}, '', '/work/vault?envelopeRef=bad&artifact=also-bad')
    const badWrapper = mount(VaultScreen)
    await flushPromises()
    expect(badWrapper.text()).toContain('некорректный идентификатор')
    expect(badWrapper.find('[data-vault-envelope-context]').exists()).toBe(false)
  })

  it('isolates vault state across queryScope switches and ignores stale responses', async () => {
    const session = useSessionStore()
    let resolveCompanyA!: (res: Response) => void
    let callIdx = 0

    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
        callIdx += 1
        const url = String(input)
        if (url.includes(`/signing/safe/${ART_1}`)) return jsonResponse(makeDetail())
        const company = getHeader(init, 'FlexCrm-Company-Id')
        if (company === COMPANY_A && callIdx === 1) {
          return jsonResponse({ items: [makeItem({ artifactId: ART_1 })], nextCursor: null })
        }
        if (company === COMPANY_A) {
          return new Promise<Response>((resolve) => {
            resolveCompanyA = resolve
          })
        }
        return jsonResponse({ items: [makeItem({ artifactId: ART_2, revisionRef: REV_2 })], nextCursor: null })
      }),
    )

    const wrapper = mount(VaultScreen)
    await flushPromises()
    await wrapper.find(`[data-vault-open="${ART_1}"]`).trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-signing-revision-sheet]').exists()).toBe(true)

    // Trigger in-flight request in company A
    void wrapper.find('.signing-vault__filters').trigger('submit')
    await nextTick()

    // Switch company & role
    session.activeCompanyId = COMPANY_B
    session.activeRoleId = ROLE_2
    await flushPromises()

    // Sheet is closed and company B row is shown
    expect(wrapper.find('[data-signing-revision-sheet]').exists()).toBe(false)
    expect(wrapper.find(`[data-vault-artifact="${ART_1}"]`).exists()).toBe(false)
    expect(wrapper.find(`[data-vault-artifact="${ART_2}"]`).exists()).toBe(true)

    // Late response from company A must be ignored
    resolveCompanyA(jsonResponse({ items: [makeItem({ artifactId: ART_1 })], nextCursor: null }))
    await flushPromises()
    expect(wrapper.find(`[data-vault-artifact="${ART_1}"]`).exists()).toBe(false)
    expect(wrapper.find(`[data-vault-artifact="${ART_2}"]`).exists()).toBe(true)
  })

  it('keeps RevisionSheet mobile-friendly with expandable details, receipts and history', () => {
    const wrapper = mount(RevisionSheet, {
      props: {
        show: true,
        artifact: makeDetail({
          hold: true,
          envelopeRef: ENV_1,
          receipts: [{ id: 'rcpt-1', kind: 'квитанция', label: 'Квитанция имитатора', digest: 'b'.repeat(64) }],
          history: [{ id: 'h-1', at: '2026-12-01T10:05:00Z', label: 'Удержание включено' }],
        }),
        verified: true,
      },
    })

    expect(wrapper.find('[data-signing-hold]').exists()).toBe(true)
    expect(wrapper.find('[data-signing-verification-status]').text()).toBe('Проверено')
    expect(wrapper.find('[data-signing-envelope-ref]').text()).toBe(ENV_1)
    expect(wrapper.find('[data-signing-materials]').text()).toContain('Квитанция имитатора')
    expect(wrapper.find('[data-signing-history]').text()).toContain('Удержание включено')
  })

  it('RegisterSettings resets columns per company scope and gates admin rules behind isAdmin', async () => {
    const wrapper = mount(RegisterSettings, {
      props: {
        companyId: COMPANY_A,
        actorId: ACTOR_1,
        viewFormat: 'expanded',
        open: true,
      },
    })

    // Non-admin does not see numbering/visibility admin section
    expect(wrapper.find('[data-testid="register-admin-rules"]').exists()).toBe(false)

    // Select extra column in company A
    await wrapper.find('[data-testid="register-col-legalEntityRef"]').setValue(true)
    expect((wrapper.find('[data-testid="register-col-legalEntityRef"]').element as HTMLInputElement).checked).toBe(true)

    // Switch to company B (no saved prefs) -> must reset to default, no bleed from company A
    await wrapper.setProps({ companyId: COMPANY_B })
    expect((wrapper.find('[data-testid="register-col-legalEntityRef"]').element as HTMLInputElement).checked).toBe(false)

    // Admin sees numbering and visibility rules
    await wrapper.setProps({ isAdmin: true })
    expect(wrapper.find('[data-testid="register-admin-rules"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="register-admin-rules"]').text()).toContain('Уникальный номер')
  })
})
