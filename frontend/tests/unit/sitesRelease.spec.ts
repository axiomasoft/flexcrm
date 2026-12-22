import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { FormMapping, ReleasePanel, SiteStudio } from '~/features/sites'
import { clearServerQueryCache, setApiRuntime } from '~/core/api/clientSingleton'
import { createMockTransport } from '~/core/api/mockTransport'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import { useSessionStore } from '~/stores/session.store'

const SITE_1 = '0193f1a0-0000-7000-8000-000000000101'
const PAGE_1 = '0193f1a0-0000-7000-8000-000000000201'
const RELEASE_OLD = '0193f1a0-0000-7000-8000-000000000501'
const RELEASE_NEW = '0193f1a0-0000-7000-8000-000000000502'
const FORM_VER_1 = '0193f1a0-0000-7000-8000-000000000601'
const OP_1 = '0193f1a0-0000-7000-8000-000000000701'
const REV_1 = '0193f1a0-0000-7000-8000-000000000301'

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
    email: 'sites@example.test',
    name: 'Редактор',
    roles: ['sites_editor'],
  } as any
  session.activeAccountId = opts?.accountId ?? 'acc-1'
  session.activeCompanyId = opts?.companyId ?? 'comp-1'
  session.activeRoleId = opts?.roleId ?? 'role-editor'
  return session
}

function makeStudioFetchMock() {
  return vi.fn(async (input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
    const url = typeof input === 'string' ? input : input instanceof URL ? input.toString() : input.url
    const method = (init?.method ?? 'GET').toUpperCase()

    if (url.includes('/api/v1/sites') && method === 'GET' && !url.includes('/pages')) {
      return jsonResponse({
        sites: [
          {
            id: SITE_1,
            hostname: 'promo.example.test',
            state: 'active',
            activeReleaseId: RELEASE_NEW,
            version: 5,
            updatedAt: '2026-12-22T12:00:00Z',
          },
        ],
      })
    }
    if (url.includes(`/api/v1/sites/${SITE_1}/pages`) && method === 'GET' && !url.includes('/preview')) {
      return jsonResponse({
        pages: [
          {
            id: PAGE_1,
            siteId: SITE_1,
            draftNo: 3,
            version: 4,
            title: 'Главная',
            path: '/',
            isHome: true,
            publishedRevisionNo: 2,
            sharedKeys: [],
          },
        ],
      })
    }
    if (url.includes(`/pages/${PAGE_1}/preview`) && method === 'GET') {
      return jsonResponse({
        revision: {
          id: REV_1,
          siteId: SITE_1,
          pageId: PAGE_1,
          revisionNo: 3,
          title: 'Исходный черновик',
          schemaVersion: 1,
          blocks: [{ id: 'b1', type: 'hero', props: { heading: 'Привет' } }],
          version: 4,
        },
      })
    }
    return jsonResponse({ detail: 'unexpected route' }, 404)
  })
}

describe('UI-55 FormMapping', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    clearServerQueryCache()
    setApiMode('live')
    seedSession()
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
  })

  it('saves form revision with If-Match, Idempotency-Key, context headers, fieldMap, consentPolicy and queue', async () => {
    const fetchMock = vi.fn(async () =>
      jsonResponse({
        formRevision: {
          formVersionId: FORM_VER_1,
          version: 3,
          revisionNo: 4,
        },
      }, 201),
    )
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(FormMapping, {
      props: { siteId: SITE_1, pageId: PAGE_1, expectedVersion: 2 },
    })

    await wrapper.find('input[placeholder="queue:sales-inbound"]').setValue('queue:vip-sales')
    await wrapper.find('select[aria-label="Поле CRM для phone"]').setValue('company_inn')
    await wrapper.findAll('input[type="checkbox"]').find((el) => el.attributes('data-testid') !== 'processing-consent-checkbox' && el.element.parentElement?.textContent?.includes('маркетинговое'))!.setValue(true)
    await wrapper.find('button.form-btn--primary').trigger('click')
    await flushPromises()

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit]
    expect(url).toBe(`/api/v1/sites/${SITE_1}/pages/${PAGE_1}/form-revisions`)
    expect(init.method).toBe('POST')
    expect(getHeader(init, 'If-Match')).toBe('"2"')
    expect(getHeader(init, 'Idempotency-Key')).toBeTruthy()
    expect(getHeader(init, 'FlexCrm-Company-Id')).toBe('comp-1')
    expect(getHeader(init, 'FlexCrm-Active-Role')).toBe('role-editor')

    const body = JSON.parse(String(init.body))
    expect(body.expectedVersion).toBe(2)
    expect(body.fieldMap.phone).toBe('company_inn')
    expect(body.assigneeQueueRef).toBe('queue:vip-sales')
    expect(body.consentPolicy).toEqual({
      processingRequired: true,
      processingVersion: 'v1',
      marketingEnabled: true,
      marketingVersion: 'm1',
    })

    expect(wrapper.emitted('saved')?.[0]?.[0]).toEqual({
      formVersionId: FORM_VER_1,
      version: 3,
      revisionNo: 4,
    })
    expect(wrapper.find('[role="status"]').text()).toContain('ревизии 4')
  })

  it('highlights invalid blockKey, duplicate field keys and missing processing consent inline without network call', async () => {
    const fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(FormMapping, {
      props: { siteId: SITE_1, pageId: PAGE_1, expectedVersion: 1 },
    })

    await wrapper.find('.form-key-group input').setValue('bad key!')
    await wrapper.find('input[aria-label="Ключ поля 2"]').setValue('name')
    await wrapper.find('input[aria-label="Ключ поля 2"]').trigger('change')
    await wrapper.find('[data-testid="processing-consent-checkbox"]').setValue(false)
    await wrapper.find('button.form-btn--primary').trigger('click')
    await nextTick()

    expect(fetchMock).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="form-block-key-error"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="form-field-error-1"]').text()).toContain('дублирующийся ключ')
    expect(wrapper.find('[data-testid="form-consent-error"]').exists()).toBe(true)
  })

  it('supports reordering fields and 3-size preview with conditional visibleWhen rule', async () => {
    const wrapper = mount(FormMapping, {
      props: { siteId: SITE_1, pageId: PAGE_1, expectedVersion: 1 },
    })

    // Set conditional rule on field 'phone': visible only when 'name' equals 'vip'
    await wrapper.find('select[aria-label="Условие видимости для phone"]').setValue('name')
    await wrapper.find('input[aria-label="Значение условия для phone"]').setValue('vip')
    await nextTick()

    // Switch preview sizes
    await wrapper.find('[data-form-viewport="tablet"]').trigger('click')
    expect(wrapper.find('.form-preview-surface').attributes('data-viewport')).toBe('tablet')
    await wrapper.find('[data-form-viewport="mobile"]').trigger('click')
    expect(wrapper.find('.form-preview-surface').attributes('data-viewport')).toBe('mobile')

    // Phone is hidden until preview 'name' matches 'vip'
    expect(wrapper.find('.form-preview-surface').text()).not.toContain('Телефон')
    const previewInputs = wrapper.findAll('.form-preview-surface input')
    await previewInputs[0]!.setValue('vip')
    await nextTick()
    expect(wrapper.find('.form-preview-surface').text()).toContain('Телефон')

    // Move field 2 up
    await wrapper.find('button[aria-label="Поднять поле 2"]').trigger('click')
    await nextTick()
    const firstKeyInput = wrapper.find('input[aria-label="Ключ поля 1"]').element as HTMLInputElement
    expect(firstKeyInput.value).toBe('email')
  })

  it('fails closed on 403 and emits forbidden', async () => {
    const fetchMock = vi.fn(async () => jsonResponse({ detail: 'Forbidden' }, 403))
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(FormMapping, {
      props: { siteId: SITE_1, pageId: PAGE_1, expectedVersion: 1 },
    })

    await wrapper.find('button.form-btn--primary').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="form-mapping-forbidden"]').exists()).toBe(true)
    expect(wrapper.find('.form-fields').exists()).toBe(false)
    expect(wrapper.emitted('forbidden')).toHaveLength(1)
  })

  it('preserves input on 409/422 (rotating key) and reuses Idempotency-Key on network retry', async () => {
    let call = 0
    const fetchMock = vi.fn(async () => {
      call += 1
      if (call === 1) return jsonResponse({ currentVersion: 9 }, 409)
      if (call === 2) return jsonResponse({ detail: 'Invalid queue ref' }, 422)
      if (call === 3) throw new TypeError('offline')
      return jsonResponse({
        formRevision: { formVersionId: FORM_VER_1, version: 10, revisionNo: 5 },
      }, 201)
    })
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(FormMapping, {
      props: { siteId: SITE_1, pageId: PAGE_1, expectedVersion: 2 },
    })

    await wrapper.find('input[placeholder="queue:sales-inbound"]').setValue('queue:keep-me')

    // 409 conflict
    await wrapper.find('button.form-btn--primary').trigger('click')
    await flushPromises()
    expect((wrapper.find('input[placeholder="queue:sales-inbound"]').element as HTMLInputElement).value).toBe('queue:keep-me')
    expect(wrapper.find('[data-testid="form-mapping-error"]').text()).toContain('9')
    const key1 = getHeader(fetchMock.mock.calls[0]?.[1] as RequestInit, 'Idempotency-Key')

    // 422 validation
    await wrapper.find('button.form-btn--primary').trigger('click')
    await flushPromises()
    expect((wrapper.find('input[placeholder="queue:sales-inbound"]').element as HTMLInputElement).value).toBe('queue:keep-me')
    expect(wrapper.find('[data-testid="form-mapping-error"]').text()).toContain('Invalid queue ref')
    const key2 = getHeader(fetchMock.mock.calls[1]?.[1] as RequestInit, 'Idempotency-Key')
    expect(key2).not.toBe(key1)

    // Network error
    await wrapper.find('button.form-btn--primary').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="form-retry-save"]').exists()).toBe(true)
    const key3 = getHeader(fetchMock.mock.calls[2]?.[1] as RequestInit, 'Idempotency-Key')
    expect(key3).not.toBe(key2)

    // Retry after network error reuses key3
    await wrapper.find('[data-testid="form-retry-save"]').trigger('click')
    await flushPromises()
    const key4 = getHeader(fetchMock.mock.calls[3]?.[1] as RequestInit, 'Idempotency-Key')
    expect(key4).toBe(key3)
    expect(wrapper.find('[role="status"]').text()).toContain('ревизии 5')
  })

  it('shows honest disconnected state in mock mode without calling fetch', async () => {
    setApiMode('mock')
    const fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(FormMapping, {
      props: { siteId: SITE_1, pageId: PAGE_1, expectedVersion: 1 },
    })

    await wrapper.find('button.form-btn--primary').trigger('click')
    await flushPromises()

    expect(fetchMock).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="form-mapping-disconnected"]').exists()).toBe(true)
  })

  it('isolates state and ignores late response when queryScope changes', async () => {
    const session = useSessionStore()
    let resolveLate!: (res: Response) => void
    const fetchMock = vi.fn(() => new Promise<Response>((resolve) => {
      resolveLate = resolve
    }))
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(FormMapping, {
      props: { siteId: SITE_1, pageId: PAGE_1, expectedVersion: 1 },
    })

    await wrapper.find('input[placeholder="queue:sales-inbound"]').setValue('queue:comp-1')
    await wrapper.find('button.form-btn--primary').trigger('click')
    await nextTick()

    const signal = (fetchMock.mock.calls[0]?.[1] as RequestInit).signal
    session.activeCompanyId = 'comp-2'
    await flushPromises()

    expect(signal?.aborted).toBe(true)
    expect((wrapper.find('input[placeholder="queue:sales-inbound"]').element as HTMLInputElement).value).toBe('')

    resolveLate(jsonResponse({
      formRevision: { formVersionId: FORM_VER_1, version: 2, revisionNo: 2 },
    }, 201))
    await flushPromises()

    expect(wrapper.emitted('saved')).toBeUndefined()
    expect(wrapper.find('[role="status"]').exists()).toBe(false)
  })
})

describe('UI-55 ReleasePanel', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    clearServerQueryCache()
    setApiMode('live')
    seedSession()
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
  })

  it('previews release diff, confirms publish with domain without window.confirm, sends If-Match/Idempotency-Key/storeBinding and checks status', async () => {
    const confirmSpy = vi.fn(() => false)
    vi.stubGlobal('confirm', confirmSpy)
    const fetchMock = vi.fn(async (input: RequestInfo | URL) => {
      const url = String(input)
      if (url.endsWith('/releases/preview')) {
        return jsonResponse({
          releaseDiff: {
            siteId: SITE_1,
            baseVersion: 4,
            activeReleaseId: RELEASE_OLD,
            manifestDigest: 'sha256:abcdef',
            addedPaths: ['/pricing'],
            changedPaths: ['/'],
            removedPaths: [],
            mediaRefs: [{ nodeId: 'n1', revisionId: 'r1' }],
            pageCount: 2,
          },
        })
      }
      if (url.endsWith('/releases')) {
        return jsonResponse({
          operation: {
            operationId: OP_1,
            releaseId: RELEASE_NEW,
            statusUrl: `/api/v1/sites/${SITE_1}/release-operations/${OP_1}`,
            status: 'queued',
          },
        }, 202)
      }
      if (url.includes('/release-operations/')) {
        return jsonResponse({
          operation: {
            operationId: OP_1,
            releaseId: RELEASE_NEW,
            status: 'ready',
          },
        })
      }
      return jsonResponse({}, 404)
    })
    vi.stubGlobal('fetch', fetchMock)

    const storeBinding = { storeId: 'store-1', priceChannelId: 'ch-1', fulfillmentRef: 'ff-1' }
    const wrapper = mount(ReleasePanel, {
      props: {
        siteId: SITE_1,
        siteVersion: 4,
        hostname: 'promo.example.test',
        activeReleaseId: RELEASE_OLD,
        draftRevisionNo: 7,
        pages: [{ path: '/', pageId: PAGE_1, revisionNo: 7 }],
        storeBinding,
      },
    })

    // Preview release diff
    await wrapper.find('[data-testid="release-preview-btn"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="release-diff"]').text()).toContain('/pricing')
    expect(wrapper.find('[data-testid="release-diff"]').text()).toContain('sha256:abcdef')

    // Open in-DOM confirmation dialog containing domain
    await wrapper.find('[data-testid="release-publish-btn"]').trigger('click')
    await nextTick()
    expect(confirmSpy).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="release-publish-confirm"]').text()).toContain('promo.example.test')
    expect(wrapper.find('[data-testid="release-publish-confirm"]').text()).toContain('v4 → v5')

    // Confirm publish
    await wrapper.find('[data-testid="release-publish-confirm-btn"]').trigger('click')
    await flushPromises()

    const publishCall = fetchMock.mock.calls.find(([url]) => String(url).endsWith('/releases'))!
    const publishInit = publishCall[1] as RequestInit
    expect(getHeader(publishInit, 'If-Match')).toBe('"4"')
    expect(getHeader(publishInit, 'Idempotency-Key')).toBeTruthy()
    expect(getHeader(publishInit, 'FlexCrm-Company-Id')).toBe('comp-1')
    const publishBody = JSON.parse(String(publishInit.body))
    expect(publishBody.confirmed).toBe(true)
    expect(publishBody.expectedVersion).toBe(4)
    expect(publishBody.storeBinding).toEqual(storeBinding)
    expect(wrapper.emitted('published')?.[0]?.[0]).toMatchObject({ operationId: OP_1, releaseId: RELEASE_NEW })

    // Check operation status
    await wrapper.find('[data-testid="release-status-btn"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="release-operation-status"]').text()).toContain('ready')
  })

  it('validates rollback UUID, confirms rollback without window.confirm, closes on Escape, and records rollback history', async () => {
    const confirmSpy = vi.fn(() => false)
    vi.stubGlobal('confirm', confirmSpy)
    const fetchMock = vi.fn(async () =>
      jsonResponse({
        release: {
          releaseId: RELEASE_OLD,
          previousReleaseId: RELEASE_NEW,
          version: 6,
          reason: 'Регрессия формы',
        },
      }),
    )
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(ReleasePanel, {
      props: {
        siteId: SITE_1,
        siteVersion: 5,
        hostname: 'promo.example.test',
        activeReleaseId: RELEASE_NEW,
        draftRevisionNo: 9,
        pages: [{ path: '/', pageId: PAGE_1, revisionNo: 9 }],
      },
    })

    // Invalid UUID blocked inline
    await wrapper.find('input[aria-label="ID предыдущего выпуска"]').setValue('not-a-uuid')
    await wrapper.find('input[aria-label="Причина отката"]').setValue('Регрессия формы')
    await wrapper.find('[data-testid="release-rollback-btn"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="rollback-validation-error"]').exists()).toBe(true)
    expect(fetchMock).not.toHaveBeenCalled()

    // Valid UUID opens in-DOM confirmation dialog
    await wrapper.find('input[aria-label="ID предыдущего выпуска"]').setValue(RELEASE_OLD)
    await wrapper.find('[data-testid="release-rollback-btn"]').trigger('click')
    await nextTick()
    expect(confirmSpy).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="release-rollback-confirm"]').text()).toContain('Новый черновик страницы останется сохранённым')

    // Escape closes dialog
    await wrapper.find('[data-testid="release-rollback-confirm"]').trigger('keydown', { key: 'Escape' })
    await nextTick()
    expect(wrapper.find('[data-testid="release-rollback-confirm"]').exists()).toBe(false)

    // Reopen and confirm
    await wrapper.find('[data-testid="release-rollback-btn"]').trigger('click')
    await nextTick()
    await wrapper.find('[data-testid="release-rollback-confirm-btn"]').trigger('click')
    await flushPromises()

    const activateInit = fetchMock.mock.calls[0]?.[1] as RequestInit
    expect(getHeader(activateInit, 'If-Match')).toBe('"5"')
    expect(getHeader(activateInit, 'Idempotency-Key')).toBeTruthy()
    expect(wrapper.find('[data-testid="active-release-id"]').text()).toContain(RELEASE_OLD)
    expect(wrapper.find('[data-testid="rollback-history"]').text()).toContain('Регрессия формы')
    expect(wrapper.emitted('activated')?.[0]?.[0]).toMatchObject({ releaseId: RELEASE_OLD, version: 6 })
  })

  it('preserves rollback input on 409/422/network error and reuses Idempotency-Key on retry', async () => {
    let call = 0
    const fetchMock = vi.fn(async () => {
      call += 1
      if (call === 1) return jsonResponse({ currentVersion: 8 }, 409)
      if (call === 2) return jsonResponse({ detail: 'Release not ready' }, 422)
      if (call === 3) throw new TypeError('network down')
      return jsonResponse({ release: { releaseId: RELEASE_OLD, version: 9 } })
    })
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(ReleasePanel, {
      props: {
        siteId: SITE_1,
        siteVersion: 5,
        activeReleaseId: RELEASE_NEW,
        pages: [{ path: '/', pageId: PAGE_1, revisionNo: 5 }],
      },
    })

    await wrapper.find('input[aria-label="ID предыдущего выпуска"]').setValue(RELEASE_OLD)
    await wrapper.find('input[aria-label="Причина отката"]').setValue('Проверка повтора')
    await wrapper.find('[data-testid="release-rollback-btn"]').trigger('click')
    await nextTick()

    // 409
    await wrapper.find('[data-testid="release-rollback-confirm-btn"]').trigger('click')
    await flushPromises()
    expect((wrapper.find('input[aria-label="Причина отката"]').element as HTMLInputElement).value).toBe('Проверка повтора')
    expect(wrapper.find('[data-testid="release-panel-error"]').text()).toContain('8')
    const key1 = getHeader(fetchMock.mock.calls[0]?.[1] as RequestInit, 'Idempotency-Key')

    // 422
    await wrapper.find('[data-testid="release-rollback-confirm-btn"]').trigger('click')
    await flushPromises()
    const key2 = getHeader(fetchMock.mock.calls[1]?.[1] as RequestInit, 'Idempotency-Key')
    expect(key2).not.toBe(key1)
    expect(wrapper.find('[data-testid="release-panel-error"]').text()).toContain('Release not ready')

    // Network error
    await wrapper.find('[data-testid="release-rollback-confirm-btn"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="release-retry-rollback"]').exists()).toBe(true)
    const key3 = getHeader(fetchMock.mock.calls[2]?.[1] as RequestInit, 'Idempotency-Key')

    // Retry reuses key3
    await wrapper.find('[data-testid="release-retry-rollback"]').trigger('click')
    await flushPromises()
    const key4 = getHeader(fetchMock.mock.calls[3]?.[1] as RequestInit, 'Idempotency-Key')
    expect(key4).toBe(key3)
    expect(wrapper.find('[data-testid="rollback-history"]').exists()).toBe(true)
  })

  it('fails closed on 403, syncs siteVersion prop, and isolates state on queryScope change', async () => {
    const session = useSessionStore()
    const fetchMock = vi.fn(async () => jsonResponse({ detail: 'Forbidden' }, 403))
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(ReleasePanel, {
      props: {
        siteId: SITE_1,
        siteVersion: 2,
        activeReleaseId: RELEASE_OLD,
        pages: [{ path: '/', pageId: PAGE_1, revisionNo: 2 }],
      },
    })

    await wrapper.setProps({ siteVersion: 7 })
    await nextTick()
    expect(wrapper.find('.release-version-meta').text()).toContain('v7 → следующая: v8')

    await wrapper.find('[data-testid="release-preview-btn"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="release-panel-forbidden"]').exists()).toBe(true)
    expect(wrapper.emitted('forbidden')).toHaveLength(1)

    // Scope change resets forbidden state and inputs
    session.activeRoleId = 'role-admin'
    await flushPromises()
    expect(wrapper.find('[data-testid="release-panel-forbidden"]').exists()).toBe(false)
  })
})

describe('UI-55 SiteStudio integration', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    clearServerQueryCache()
    setApiMode('live')
    seedSession()
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
  })

  it('updates site activeReleaseId and version on rollback while preserving unsaved draft edits', async () => {
    const baseFetch = makeStudioFetchMock()
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
      const url = String(input)
      if (url.endsWith(`/releases/${RELEASE_OLD}/activate`)) {
        expect(getHeader(init, 'If-Match')).toBe('"5"')
        return jsonResponse({
          release: {
            releaseId: RELEASE_OLD,
            previousReleaseId: RELEASE_NEW,
            version: 6,
            reason: 'Откат в студии',
          },
        })
      }
      return baseFetch(input, init)
    })
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(SiteStudio, {
      props: { siteId: SITE_1, pageId: PAGE_1 },
    })
    await flushPromises()

    // Edit title to create unsaved draft
    const titleInput = wrapper.find('input[aria-label="Заголовок страницы"]')
    await titleInput.setValue('Новый черновик заголовка')
    await nextTick()
    expect(wrapper.find('.dirty-indicator').exists()).toBe(true)

    // Trigger rollback in embedded ReleasePanel
    await wrapper.find('input[aria-label="ID предыдущего выпуска"]').setValue(RELEASE_OLD)
    await wrapper.find('input[aria-label="Причина отката"]').setValue('Откат в студии')
    await wrapper.find('[data-testid="release-rollback-btn"]').trigger('click')
    await nextTick()
    await wrapper.find('[data-testid="release-rollback-confirm-btn"]').trigger('click')
    await flushPromises()

    // Site release updated, unsaved draft preserved!
    expect(wrapper.find('[data-testid="active-release-id"]').text()).toContain(RELEASE_OLD)
    expect((titleInput.element as HTMLInputElement).value).toBe('Новый черновик заголовка')
    expect(wrapper.find('.dirty-indicator').exists()).toBe(true)
  })
})
