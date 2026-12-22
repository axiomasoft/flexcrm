import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import {
  BlockEditor,
  SiteStudio,
  validateBlocks,
  validatePageTitle,
  validateSafeUrl,
  type SiteBlock,
  type SitePageSummary,
} from '~/features/sites'
import { clearServerQueryCache, setApiRuntime } from '~/core/api/clientSingleton'
import { createMockTransport } from '~/core/api/mockTransport'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import { useSessionStore } from '~/stores/session.store'

const SITE_1 = '0193f1a0-0000-7000-8000-000000000101'
const SITE_2 = '0193f1a0-0000-7000-8000-000000000102'
const PAGE_1 = '0193f1a0-0000-7000-8000-000000000201'
const PAGE_2 = '0193f1a0-0000-7000-8000-000000000202'
const PAGE_COPY = '0193f1a0-0000-7000-8000-000000000203'
const REV_1 = '0193f1a0-0000-7000-8000-000000000301'
const COVER_UUID = '0193f1a0-0000-7000-8000-000000000401'
const RELEASE_1 = '0193f1a0-0000-7000-8000-000000000501'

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

function makeStandardFetchMock(overrides?: {
  onRevision?: (url: string, init?: RequestInit) => Promise<Response> | Response
  onSites?: (url: string, init?: RequestInit) => Promise<Response> | Response
  onPages?: (url: string, init?: RequestInit) => Promise<Response> | Response
  onPreview?: (url: string, init?: RequestInit) => Promise<Response> | Response
}) {
  return vi.fn(async (input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
    const url = typeof input === 'string' ? input : input instanceof URL ? input.toString() : input.url
    const method = (init?.method ?? 'GET').toUpperCase()

    if (url.includes('/api/v1/sites') && method === 'GET' && !url.includes('/pages')) {
      if (overrides?.onSites) return overrides.onSites(url, init)
      return jsonResponse({
        sites: [
          {
            id: SITE_1,
            hostname: 'promo.example.test',
            state: 'draft',
            activeReleaseId: null,
            version: 1,
            updatedAt: '2026-12-22T10:00:00Z',
          },
          {
            id: SITE_2,
            hostname: 'shop.example.test',
            state: 'active',
            activeReleaseId: RELEASE_1,
            version: 3,
            updatedAt: '2026-12-22T11:00:00Z',
          },
        ],
      })
    }

    if (url.endsWith('/api/v1/sites') && method === 'POST') {
      const body = JSON.parse(String(init?.body ?? '{}')) as { hostname?: string }
      return jsonResponse({
        id: '0193f1a0-0000-7000-8000-000000000199',
        hostname: body.hostname ?? 'new.example.test',
        state: 'draft',
        activeReleaseId: null,
        version: 1,
      }, 201)
    }

    if (url.includes(`/api/v1/sites/${SITE_1}/pages`) && method === 'GET' && !url.includes('/preview')) {
      if (overrides?.onPages) return overrides.onPages(url, init)
      return jsonResponse({
        pages: [
          {
            id: PAGE_1,
            siteId: SITE_1,
            editorId: 'user-1',
            draftNo: 2,
            version: 2,
            title: 'Главная страница',
            path: '/',
            isHome: true,
            publishedRevisionNo: null,
            sharedKeys: ['main-menu'],
            updatedAt: '2026-12-22T10:00:00Z',
          },
          {
            id: PAGE_2,
            siteId: SITE_1,
            editorId: 'user-1',
            draftNo: 1,
            version: 1,
            title: 'О компании',
            path: '/about',
            isHome: false,
            publishedRevisionNo: 1,
            sharedKeys: ['main-menu'],
            updatedAt: '2026-12-22T09:00:00Z',
          },
        ],
      })
    }

    if (url.includes(`/api/v1/sites/${SITE_1}/pages`) && method === 'POST' && !url.includes('/revisions')) {
      const body = JSON.parse(String(init?.body ?? '{}')) as { title?: string; blocks?: SiteBlock[]; schemaVersion?: number }
      return jsonResponse({
        revision: {
          id: '0193f1a0-0000-7000-8000-000000000399',
          siteId: SITE_1,
          pageId: PAGE_COPY,
          revisionNo: 1,
          title: body.title ?? 'Копия',
          schemaVersion: body.schemaVersion ?? 1,
          blocks: body.blocks ?? [],
          version: 1,
        },
      }, 201)
    }

    if (url.includes('/preview') && method === 'GET') {
      if (overrides?.onPreview) return overrides.onPreview(url, init)
      return jsonResponse({
        revision: {
          id: REV_1,
          siteId: SITE_1,
          pageId: PAGE_1,
          revisionNo: 2,
          schemaVersion: 1,
          title: 'Главная страница',
          blocks: [
            {
              id: 'blk-hero',
              type: 'hero',
              props: { heading: 'Добро пожаловать', text: 'Описание', shared: true, sharedKey: 'main-menu' },
            },
            {
              id: 'blk-btn',
              type: 'button',
              props: { label: 'Оставить заявку', ctaUrl: '/contact' },
            },
          ],
          version: 2,
        },
        width: 'wide',
        cache: 'no-store',
      })
    }

    if (url.includes('/revisions') && method === 'POST') {
      if (overrides?.onRevision) return overrides.onRevision(url, init)
      const body = JSON.parse(String(init?.body ?? '{}')) as {
        expectedVersion: number
        title: string
        blocks: SiteBlock[]
        schemaVersion: number
      }
      return jsonResponse({
        revision: {
          id: '0193f1a0-0000-7000-8000-000000000302',
          siteId: SITE_1,
          pageId: PAGE_1,
          revisionNo: 3,
          schemaVersion: body.schemaVersion,
          title: body.title,
          blocks: body.blocks,
          version: body.expectedVersion + 1,
        },
      }, 201)
    }

    return jsonResponse({ detail: 'unexpected' }, 404)
  })
}

describe('UI-54 SiteStudio & BlockEditor', () => {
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

  it('validates titles, URLs and block payloads matching backend rules', () => {
    expect(validatePageTitle('Главная')).toBeNull()
    expect(validatePageTitle('')).toMatch(/Заголовок/)
    expect(validatePageTitle('<script>alert(1)</script>')).toMatch(/недопустимые символы/)

    expect(validateSafeUrl('/contact')).toBeNull()
    expect(validateSafeUrl('#form')).toBeNull()
    expect(validateSafeUrl('https://example.test/page')).toBeNull()
    expect(validateSafeUrl('javascript:alert(1)')).toMatch(/Запрещённая схема/)
    expect(validateSafeUrl('//evil.test')).toMatch(/Относительная ссылка/)

    expect(validateBlocks([
      { id: 'blk-1', type: 'hero', props: { heading: 'Hello' } },
    ])).toBeNull()
    expect(validateBlocks([
      { id: 'blk-1', type: 'custom-script', props: {} },
    ])).toMatch(/неподдерживаемый тип/)
    expect(validateBlocks([
      { id: 'blk-1', type: 'text', props: { onclick: 'alert(1)' } },
    ])).toMatch(/Небезопасный ключ/)
    expect(validateBlocks([
      { id: 'blk-1', type: 'image', props: { assetRef: 'not-a-uuid' } },
    ])).toMatch(/UUID/)
  })

  it('shows honest disconnected state when API mode is not live', async () => {
    setApiMode('mock')
    const fetchSpy = vi.fn()
    vi.stubGlobal('fetch', fetchSpy)

    const wrapper = mount(SiteStudio)
    await flushPromises()

    expect(wrapper.find('[data-testid="sites-disconnected"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('не подключён')
    expect(wrapper.findAll('.site-card')).toHaveLength(0)
    expect(fetchSpy).not.toHaveBeenCalled()
  })

  it('renders site registry with friendly domain/status and lets user select site and page without raw ID inputs', async () => {
    const fetchMock = makeStandardFetchMock()
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(SiteStudio)
    await flushPromises()

    expect(wrapper.find('input[aria-label="ID сайта"]').exists()).toBe(false)
    expect(wrapper.find('input[aria-label="ID страницы"]').exists()).toBe(false)

    const cards = wrapper.findAll('.site-card')
    expect(cards).toHaveLength(2)
    expect(cards[0]!.text()).toContain('promo.example.test')
    expect(cards[0]!.text()).toContain('Черновик')
    expect(cards[1]!.text()).toContain('shop.example.test')
    expect(cards[1]!.text()).toContain('Опубликован')

    await cards[0]!.find('button').trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('Главная страница')
    expect(wrapper.text()).toContain('О компании')
    expect(wrapper.find('[data-testid="page-status-badge"]').text()).toBe('Черновик')
    expect(wrapper.find('.preview-surface').attributes('data-surface-state')).toBe('draft')
    expect(wrapper.find('.preview-title').text()).toBe('Главная страница')
    expect(wrapper.text()).toContain('main-menu')
    expect(wrapper.text()).toContain('затронуто страниц: 2')
  })

  it('saves revision with If-Match, Idempotency-Key, context headers and strict payload', async () => {
    let capturedUrl = ''
    let capturedInit: RequestInit | undefined
    const fetchMock = makeStandardFetchMock({
      onRevision: async (url, init) => {
        capturedUrl = url
        capturedInit = init
        const body = JSON.parse(String(init?.body ?? '{}')) as {
          expectedVersion: number
          schemaVersion: number
          title: string
          blocks: SiteBlock[]
        }
        return jsonResponse({
          revision: {
            id: '0193f1a0-0000-7000-8000-000000000302',
            siteId: SITE_1,
            pageId: PAGE_1,
            revisionNo: 3,
            schemaVersion: body.schemaVersion,
            title: body.title,
            blocks: body.blocks,
            version: body.expectedVersion + 1,
          },
        }, 201)
      },
    })
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(SiteStudio, { props: { siteId: SITE_1, pageId: PAGE_1 } })
    await flushPromises()

    const titleInput = wrapper.find('input[aria-label="Заголовок страницы"]')
    await titleInput.setValue('Обновлённая главная')

    await wrapper.find('button.studio-btn--primary').trigger('click')
    await flushPromises()

    expect(capturedUrl).toContain(`/api/v1/sites/${SITE_1}/pages/${PAGE_1}/revisions`)
    expect(getHeader(capturedInit, 'If-Match')).toBe('"2"')
    expect(getHeader(capturedInit, 'Idempotency-Key')).toBeTruthy()
    expect(getHeader(capturedInit, 'FlexCrm-Company-Id')).toBe('comp-1')
    expect(getHeader(capturedInit, 'FlexCrm-Active-Role')).toBe('role-editor')

    const parsed = JSON.parse(String(capturedInit?.body ?? '{}')) as Record<string, unknown>
    expect(Object.keys(parsed).sort()).toEqual(['blocks', 'expectedVersion', 'schemaVersion', 'title'])
    expect(parsed.expectedVersion).toBe(2)
    expect(parsed.title).toBe('Обновлённая главная')
    expect(wrapper.text()).toContain('Ревизия сохранена')
  })

  it('blocks saving client-side on unsafe title, invalid coverRef UUID, or unsafe button URL', async () => {
    const onRevision = vi.fn(() => jsonResponse({}, 201))
    vi.stubGlobal('fetch', makeStandardFetchMock({ onRevision }))

    const wrapper = mount(SiteStudio, { props: { siteId: SITE_1, pageId: PAGE_1 } })
    await flushPromises()

    await wrapper.find('input[aria-label="Заголовок страницы"]').setValue('<script>xss</script>')
    await wrapper.find('button.studio-btn--primary').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="sites-error"]').text()).toContain('недопустимые символы')
    expect(onRevision).not.toHaveBeenCalled()

    await wrapper.find('input[aria-label="Заголовок страницы"]').setValue('Безопасный заголовок')
    await wrapper.find('input[aria-label="UUID обложки Vaulter"]').setValue('bad-uuid')
    await wrapper.find('button.studio-btn--primary').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="sites-error"]').text()).toContain('UUID')
    expect(onRevision).not.toHaveBeenCalled()

    await wrapper.find('input[aria-label="UUID обложки Vaulter"]').setValue(COVER_UUID)
    await wrapper.find('button.studio-btn--primary').trigger('click')
    await flushPromises()
    expect(onRevision).toHaveBeenCalledTimes(1)
  })

  it('fails closed on 403 by wiping sites, pages, blocks and hiding editor panels', async () => {
    vi.stubGlobal('fetch', makeStandardFetchMock({
      onRevision: () => jsonResponse({ detail: 'Forbidden', error_code: 'sites.authorization_denied' }, 403),
    }))

    const wrapper = mount(SiteStudio, { props: { siteId: SITE_1, pageId: PAGE_1 } })
    await flushPromises()
    expect(wrapper.find('.block-editor').exists()).toBe(true)

    await wrapper.find('button.studio-btn--primary').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="sites-forbidden"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="sites-forbidden"]').text()).toContain('Доступ запрещён')
    expect(wrapper.find('.block-editor').exists()).toBe(false)
    expect(wrapper.find('.site-registry').exists()).toBe(false)
    expect(wrapper.find('.form-mapping').exists()).toBe(false)
    expect(wrapper.find('.release-panel').exists()).toBe(false)
  })

  it('preserves draft on 409 conflict and exposes currentVersion + reload button', async () => {
    vi.stubGlobal('fetch', makeStandardFetchMock({
      onRevision: () =>
        jsonResponse(
          {
            detail: 'Page version conflict.',
            error_code: 'sites.version_conflict',
            context: { currentVersion: 7 },
          },
          409,
        ),
    }))

    const wrapper = mount(SiteStudio, { props: { siteId: SITE_1, pageId: PAGE_1 } })
    await flushPromises()

    await wrapper.find('input[aria-label="Заголовок страницы"]').setValue('Мой черновик 409')
    await wrapper.find('button.studio-btn--primary').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="sites-error"]').text()).toContain('текущая: 7')
    expect(wrapper.text()).toContain('Обновить версию с сервера')
    expect((wrapper.find('input[aria-label="Заголовок страницы"]').element as HTMLInputElement).value).toBe(
      'Мой черновик 409',
    )
  })

  it('preserves draft on 422 validation error', async () => {
    vi.stubGlobal('fetch', makeStandardFetchMock({
      onRevision: () => jsonResponse({ detail: 'Unsafe block properties.', error_code: 'sites.blocks_invalid' }, 422),
    }))

    const wrapper = mount(SiteStudio, { props: { siteId: SITE_1, pageId: PAGE_1 } })
    await flushPromises()

    await wrapper.find('input[aria-label="Заголовок страницы"]').setValue('Черновик 422')
    await wrapper.find('button.studio-btn--primary').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="sites-error"]').text()).toContain('Unsafe block properties.')
    expect((wrapper.find('input[aria-label="Заголовок страницы"]').element as HTMLInputElement).value).toBe(
      'Черновик 422',
    )
  })

  it('preserves draft and reuses Idempotency-Key across network error retries', async () => {
    const keys: Array<string | undefined> = []
    let attempt = 0
    vi.stubGlobal('fetch', makeStandardFetchMock({
      onRevision: (_url, init) => {
        attempt += 1
        keys.push(getHeader(init, 'Idempotency-Key'))
        if (attempt === 1) throw new TypeError('Failed to fetch')
        return jsonResponse({
          revision: {
            id: REV_1,
            siteId: SITE_1,
            pageId: PAGE_1,
            revisionNo: 3,
            schemaVersion: 1,
            title: 'Черновик после сети',
            blocks: [],
            version: 3,
          },
        }, 201)
      },
    }))

    const wrapper = mount(SiteStudio, { props: { siteId: SITE_1, pageId: PAGE_1 } })
    await flushPromises()

    await wrapper.find('input[aria-label="Заголовок страницы"]').setValue('Черновик после сети')
    await wrapper.find('button.studio-btn--primary').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="sites-error"]').text()).toContain('Ошибка сети')
    expect((wrapper.find('input[aria-label="Заголовок страницы"]').element as HTMLInputElement).value).toBe(
      'Черновик после сети',
    )

    // Retry using the retry button in the alert
    const retryBtn = wrapper.findAll('button').find((b) => b.text() === 'Повторить сохранение')
    expect(retryBtn).toBeTruthy()
    await retryBtn!.trigger('click')
    await flushPromises()

    expect(keys).toHaveLength(2)
    expect(keys[0]).toBeTruthy()
    expect(keys[1]).toBe(keys[0])
    expect(wrapper.text()).toContain('Ревизия сохранена')

    // Next distinct save rotates the key
    await wrapper.find('input[aria-label="Заголовок страницы"]').setValue('Новая правка')
    await wrapper.find('button.studio-btn--primary').trigger('click')
    await flushPromises()
    expect(keys[2]).toBeTruthy()
    expect(keys[2]).not.toBe(keys[0])
  })

  it('supports page duplication, cover edit, and undo/redo without altering original page', async () => {
    const fetchMock = makeStandardFetchMock()
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(SiteStudio, { props: { siteId: SITE_1, pageId: PAGE_1 } })
    await flushPromises()

    // Duplicate the home page
    const copyBtn = wrapper.find('button[aria-label="Копировать страницу Главная страница"]')
    await copyBtn.trigger('click')
    await flushPromises()

    expect((wrapper.find('input[aria-label="Заголовок страницы"]').element as HTMLInputElement).value).toBe(
      'Главная страница (копия)',
    )

    // Change cover and undo it
    await wrapper.find('input[aria-label="UUID обложки Vaulter"]').setValue(COVER_UUID)
    expect((wrapper.find('input[aria-label="UUID обложки Vaulter"]').element as HTMLInputElement).value).toBe(
      COVER_UUID,
    )

    const undoBtn = wrapper.findAll('.studio-toolbar button').find((b) => b.text() === 'Отменить')
    await undoBtn!.trigger('click')
    await nextTick()
    expect((wrapper.find('input[aria-label="UUID обложки Vaulter"]').element as HTMLInputElement).value).toBe('')

    const redoBtn = wrapper.findAll('.studio-toolbar button').find((b) => b.text() === 'Повторить')
    await redoBtn!.trigger('click')
    await nextTick()
    expect((wrapper.find('input[aria-label="UUID обложки Vaulter"]').element as HTMLInputElement).value).toBe(
      COVER_UUID,
    )

    // Verify original page entry still exists unchanged
    const originalPageItem = wrapper.find(`[data-page-id="${PAGE_1}"]`)
    expect(originalPageItem.text()).toContain('Главная страница')
    expect(originalPageItem.text()).not.toContain('(копия)')
  })

  it('isolates state by queryScope and aborts stale in-flight requests on company/role switch', async () => {
    const session = seedSession({ companyId: 'comp-a', roleId: 'role-a' })
    let resolveStale!: (res: Response) => void
    let callCount = 0

    vi.stubGlobal('fetch', vi.fn((_url: RequestInfo | URL, init?: RequestInit) => {
      callCount += 1
      if (callCount === 1) {
        return new Promise<Response>((resolve) => {
          resolveStale = resolve
          init?.signal?.addEventListener('abort', () => {
            resolve(new Response(null, { status: 499 }))
          })
        })
      }
      return Promise.resolve(jsonResponse({
        sites: [
          {
            id: SITE_2,
            hostname: 'tenant-b.example.test',
            state: 'draft',
            activeReleaseId: null,
            version: 1,
          },
        ],
      }))
    }))

    const wrapper = mount(SiteStudio)
    await flushPromises()

    // Switch queryScope before first response settles
    session.activeCompanyId = 'comp-b'
    session.activeRoleId = 'role-b'
    session.invalidateContext()
    await flushPromises()

    // Resolve stale response with tenant-a data — must be ignored
    resolveStale(jsonResponse({
      sites: [
        {
          id: SITE_1,
          hostname: 'tenant-a-stale.example.test',
          state: 'draft',
          activeReleaseId: null,
          version: 1,
        },
      ],
    }))
    await flushPromises()

    expect(wrapper.text()).toContain('tenant-b.example.test')
    expect(wrapper.text()).not.toContain('tenant-a-stale.example.test')
  })

  it('clears 403 forbidden state when queryScope switches to an authorized role', async () => {
    const session = seedSession({ companyId: 'comp-1', roleId: 'role-denied' })
    vi.stubGlobal('fetch', vi.fn(() => {
      if (session.activeRoleId === 'role-denied') {
        return Promise.resolve(jsonResponse({ detail: 'Denied' }, 403))
      }
      return Promise.resolve(jsonResponse({
        sites: [{ id: SITE_1, hostname: 'allowed.example.test', state: 'draft', activeReleaseId: null, version: 1 }],
      }))
    }))

    const wrapper = mount(SiteStudio)
    await flushPromises()
    expect(wrapper.find('[data-testid="sites-forbidden"]').exists()).toBe(true)

    session.activeRoleId = 'role-editor'
    session.invalidateContext()
    await flushPromises()

    expect(wrapper.find('[data-testid="sites-forbidden"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('allowed.example.test')
  })

  it('supports adding, editing, keyboard moving, hiding, duplicating, and deleting blocks in BlockEditor', async () => {
    const pages: SitePageSummary[] = [
      {
        id: PAGE_1,
        siteId: SITE_1,
        editorId: 'user-1',
        draftNo: 1,
        version: 1,
        updatedAt: null,
        title: 'Главная',
        path: '/',
        isHome: true,
        publishedRevisionNo: null,
        coverRef: null,
        sharedKeys: ['main-menu'],
      },
      {
        id: PAGE_2,
        siteId: SITE_1,
        editorId: 'user-1',
        draftNo: 1,
        version: 1,
        updatedAt: null,
        title: 'Контакты',
        path: '/contact',
        isHome: false,
        publishedRevisionNo: null,
        coverRef: null,
        sharedKeys: ['main-menu'],
      },
    ]

    let model: SiteBlock[] = [
      { id: 'b1', type: 'hero', props: { heading: 'Первый', shared: true, sharedKey: 'main-menu' } },
      { id: 'b2', type: 'button', props: { label: 'Кнопка', ctaUrl: '/contact' } },
    ]

    const wrapper = mount(BlockEditor, {
      props: {
        modelValue: model,
        selectedId: 'b1',
        pages,
        activePageId: PAGE_1,
        'onUpdate:modelValue': async (next: SiteBlock[]) => {
          model = next
          await wrapper.setProps({ modelValue: next })
        },
        'onUpdate:selectedId': async (next: string | null) => {
          await wrapper.setProps({ selectedId: next })
        },
      },
    })

    // Shared block shows affected pages
    expect(wrapper.find('.shared-impact').text()).toContain('Главная')
    expect(wrapper.find('.shared-impact').text()).toContain('Контакты')

    // Move first block down without mouse using Alt+ArrowDown
    const firstItem = wrapper.find('[data-block-id="b1"]')
    await firstItem.trigger('keydown', { key: 'ArrowDown', altKey: true })
    await flushPromises()
    expect(model.map((b) => b.id)).toEqual(['b2', 'b1'])

    // Move back up with Alt+ArrowUp
    await wrapper.find('[data-block-id="b1"]').trigger('keydown', { key: 'ArrowUp', altKey: true })
    await flushPromises()
    expect(model.map((b) => b.id)).toEqual(['b1', 'b2'])

    // Add a new text block
    await wrapper.find('[data-add-block="text"]').trigger('click')
    await flushPromises()
    expect(model).toHaveLength(3)
    expect(model[2]!.type).toBe('text')

    // Edit text of newly added selected block
    await wrapper.find('textarea[aria-label="Текст блока"]').setValue('Новый абзац')
    await flushPromises()
    expect(model[2]!.props.text).toBe('Новый абзац')

    // Hide the newly added block
    await wrapper.findAll('[data-block-id]')[2]!.find('button[aria-label="Скрыть блок text"]').trigger('click')
    await flushPromises()
    expect(model[2]!.props.hidden).toBe(true)

    // Duplicate the block
    await wrapper.findAll('[data-block-id]')[2]!.find('button[aria-label="Копировать блок text"]').trigger('click')
    await flushPromises()
    expect(model).toHaveLength(4)
    expect(model[3]!.id).not.toBe(model[2]!.id)

    // Delete the duplicated block
    await wrapper.findAll('[data-block-id]')[3]!.find('button[aria-label="Удалить блок text"]').trigger('click')
    await flushPromises()
    expect(model).toHaveLength(3)
  })

  it('validates unsafe URL inline inside BlockEditor inspector and supports compact Escape close', async () => {
    let model: SiteBlock[] = [
      { id: 'b-btn', type: 'button', props: { label: 'Открыть', ctaUrl: '/ok' } },
    ]
    const wrapper = mount(BlockEditor, {
      props: {
        modelValue: model,
        selectedId: 'b-btn',
        compact: true,
        'onUpdate:modelValue': async (next: SiteBlock[]) => {
          model = next
          await wrapper.setProps({ modelValue: next })
        },
        'onUpdate:selectedId': async (next: string | null) => {
          await wrapper.setProps({ selectedId: next })
        },
      },
    })

    // In compact mode inspector opens when user clicks a block
    await wrapper.find('[data-block-id="b-btn"]').trigger('click')
    await nextTick()
    expect(wrapper.find('.block-inspector').exists()).toBe(true)

    await wrapper.find('input[aria-label="Ссылка кнопки"]').setValue('javascript:alert(1)')
    await flushPromises()
    expect(wrapper.find('.field-error').text()).toContain('Запрещённая схема')

    // Escape closes the compact inspector sheet
    await wrapper.find('.block-inspector').trigger('keydown', { key: 'Escape' })
    await nextTick()
    expect(wrapper.find('.block-inspector').exists()).toBe(false)
  })
})
