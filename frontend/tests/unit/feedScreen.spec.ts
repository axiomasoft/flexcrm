import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import FeedScreen from '~/features/feed/FeedScreen.vue'
import PostCard, { type FeedPostItem } from '~/features/feed/PostCard.vue'
import PostComposer from '~/features/feed/PostComposer.vue'
import {
  getFeedAnchorKey,
  getFeedDraftKey,
  readFeedDraft,
  writeFeedAnchor,
  writeFeedDraft,
  type FeedStorageScope,
} from '~/features/feed/feedStorage'
import { clearServerQueryCache } from '~/core/api/clientSingleton'
import { useSessionStore } from '~/stores/session.store'

const ACCOUNT_A = '01950000-0000-7000-8000-00000000aa01'
const ACCOUNT_B = '01950000-0000-7000-8000-00000000bb02'
const COMPANY_A = '01950000-0000-7000-8000-00000000ca01'
const COMPANY_B = '01950000-0000-7000-8000-00000000cb02'
const USER_A = '01950000-0000-7000-8000-00000000ea01'
const USER_B = '01950000-0000-7000-8000-00000000eb02'
const ROLE_A = 'role-member-a'
const ROLE_B = 'role-member-b'
const GROUP_1 = '01950000-0000-7000-8000-000000009001'
const GROUP_2 = '01950000-0000-7000-8000-000000009002'
const POST_1 = '01950000-0000-7000-8000-000000000101'
const POST_2 = '01950000-0000-7000-8000-000000000102'
const POST_3 = '01950000-0000-7000-8000-000000000103'
const POST_ACK = '01950000-0000-7000-8000-000000000104'

const LEGACY_ANCHOR_KEY = 'flexcrm:feed:anchor:v1'
const LEGACY_DRAFT_KEY = 'flexcrm:feed:composer:draft:v1'

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

function deferred<T>() {
  let resolve!: (value: T) => void
  let reject!: (reason?: unknown) => void
  const promise = new Promise<T>((res, rej) => {
    resolve = res
    reject = rej
  })
  return { promise, resolve, reject }
}

function setSessionScope(
  session: ReturnType<typeof useSessionStore>,
  scope: {
    accountId?: string | null
    companyId?: string | null
    userId?: string | null
    roleId?: string | null
  },
) {
  session.activeAccountId = scope.accountId === undefined ? ACCOUNT_A : scope.accountId
  session.activeCompanyId = scope.companyId === undefined ? COMPANY_A : scope.companyId
  session.activeRoleId = scope.roleId === undefined ? ROLE_A : scope.roleId
  session.identity =
    scope.userId === null
      ? null
      : {
          id: scope.userId ?? USER_A,
          email: 'user@example.test',
          name: 'Test User',
        }
  session.contextEpoch++
}

function makeRouter(initialPath = '/work/feed') {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/:pathMatch(.*)*', component: defineComponent({ render: () => h('div') }) }],
  })
  return router.push(initialPath).then(() => router)
}

async function mountFeed(
  options: {
    initialPath?: string
    props?: Record<string, unknown>
    scope?: {
      accountId?: string | null
      companyId?: string | null
      userId?: string | null
      roleId?: string | null
    }
  } = {},
) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  setSessionScope(session, options.scope ?? {})
  const router = await makeRouter(options.initialPath)
  const wrapper = mount(FeedScreen, {
    props: options.props,
    attachTo: document.body,
    global: {
      plugins: [pinia, router, vaporInteropPlugin],
    },
  })
  await flushPromises()
  return { wrapper, session, router }
}

async function mountComposer(
  options: {
    companyId?: string
    pollFeatureEnabled?: boolean
    initialSurface?: 'company.feed' | 'dept.feed' | 'group.feed' | 'holding.feed'
    initialTargetId?: string
    scope?: {
      accountId?: string | null
      companyId?: string | null
      userId?: string | null
      roleId?: string | null
    }
  } = {},
) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  setSessionScope(session, options.scope ?? {})
  const wrapper = mount(PostComposer, {
    props: {
      companyId: options.companyId ?? session.activeCompanyId ?? '',
      pollFeatureEnabled: options.pollFeatureEnabled ?? true,
      initialSurface: options.initialSurface ?? 'company.feed',
      initialTargetId: options.initialTargetId ?? '',
    },
    attachTo: document.body,
    global: {
      plugins: [pinia, vaporInteropPlugin],
    },
  })
  await flushPromises()
  return { wrapper, session }
}

async function setInputValue(wrapper: ReturnType<typeof mount>, selector: string, value: string) {
  const input = wrapper.find(selector).element as HTMLInputElement | HTMLTextAreaElement
  const target =
    input.tagName === 'INPUT' || input.tagName === 'TEXTAREA'
      ? input
      : (wrapper.find(`${selector} input, ${selector} textarea`).element as HTMLInputElement | HTMLTextAreaElement)
  target.value = value
  target.dispatchEvent(new Event('input', { bubbles: true }))
  await nextTick()
}

describe('UI-29 FeedScreen & PostComposer', () => {
  const wrappers: Array<{ unmount: () => void }> = []
  let fetchMock: ReturnType<typeof vi.fn>

  beforeEach(() => {
    sessionStorage.clear()
    clearServerQueryCache()
    fetchMock = vi.fn(async () => jsonResponse({ items: [], next_cursor: null }))
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    while (wrappers.length > 0) {
      wrappers.pop()?.unmount()
    }
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
    sessionStorage.clear()
  })

  describe('storage isolation (UI-01 / flex 21)', () => {
    it('isolates anchor and draft keys by account, company, user, and role; fails closed when incomplete', () => {
      const scopeA: FeedStorageScope = {
        accountId: ACCOUNT_A,
        companyId: COMPANY_A,
        userId: USER_A,
        roleId: ROLE_A,
      }
      const scopeB: FeedStorageScope = {
        accountId: ACCOUNT_A,
        companyId: COMPANY_B,
        userId: USER_A,
        roleId: ROLE_A,
      }
      const scopeOtherAccount: FeedStorageScope = { ...scopeA, accountId: ACCOUNT_B }
      const scopeOtherUser: FeedStorageScope = { ...scopeA, userId: USER_B }
      const scopeOtherRole: FeedStorageScope = { ...scopeA, roleId: ROLE_B }

      const anchorA = getFeedAnchorKey(scopeA)
      const anchorB = getFeedAnchorKey(scopeB)
      expect(anchorA).toBeTruthy()
      expect(anchorA).not.toBe(LEGACY_ANCHOR_KEY)
      expect(anchorA).not.toBe(anchorB)
      expect(anchorA).not.toBe(getFeedAnchorKey(scopeOtherAccount))
      expect(anchorA).not.toBe(getFeedAnchorKey(scopeOtherUser))
      expect(anchorA).not.toBe(getFeedAnchorKey(scopeOtherRole))

      const draftA = getFeedDraftKey(scopeA)
      const draftB = getFeedDraftKey(scopeB)
      expect(draftA).toBeTruthy()
      expect(draftA).not.toBe(LEGACY_DRAFT_KEY)
      expect(draftA).not.toBe(draftB)

      // Incomplete scope must fail closed.
      expect(getFeedAnchorKey({ accountId: null, companyId: COMPANY_A, userId: USER_A })).toBeNull()
      expect(getFeedDraftKey({ accountId: ACCOUNT_A, companyId: '', userId: USER_A })).toBeNull()
      expect(getFeedDraftKey({ accountId: ACCOUNT_A, companyId: COMPANY_A, userId: null })).toBeNull()
    })

    it('rejects tampered draft records with mismatched embedded scope marker', () => {
      const scopeA: FeedStorageScope = {
        accountId: ACCOUNT_A,
        companyId: COMPANY_A,
        userId: USER_A,
        roleId: ROLE_A,
      }
      const keyA = getFeedDraftKey(scopeA)!
      sessionStorage.setItem(
        keyA,
        JSON.stringify({
          _scope: JSON.stringify([ACCOUNT_B, COMPANY_B, USER_B, ROLE_B]),
          title: 'Leaked title',
          body: 'Should not load',
        }),
      )
      expect(readFeedDraft(scopeA)).toBeNull()
    })

    it('never reads or writes legacy unscoped composer draft key and isolates drafts per company', async () => {
      sessionStorage.setItem(
        LEGACY_DRAFT_KEY,
        JSON.stringify({ title: 'Legacy leaked draft', body: 'Should be ignored' }),
      )
      writeFeedDraft(
        { accountId: ACCOUNT_A, companyId: COMPANY_B, userId: USER_A, roleId: ROLE_A },
        {
          kind: 'post',
          title: 'Company B secret draft',
          body: 'B body',
          surface: 'company.feed',
          targetId: '',
          departmentPath: '',
          requiresAck: false,
          ackDeadlineAt: '',
          pollOptions: ['', ''],
          pollAnonymous: false,
          pollMultiple: false,
          pollChangeable: false,
          pollClosesAt: '',
          subjects: [],
        },
      )

      const { wrapper, session } = await mountComposer()
      wrappers.push(wrapper)

      const titleInput = wrapper.find('[data-feed-composer-title] input').element as HTMLInputElement
      expect(titleInput.value).toBe('')

      await setInputValue(wrapper, '[data-feed-composer-title]', 'Company A draft')
      await setInputValue(wrapper, '[data-feed-composer-body]', 'A body')

      const keyA = getFeedDraftKey({
        accountId: ACCOUNT_A,
        companyId: COMPANY_A,
        userId: USER_A,
        roleId: ROLE_A,
      })!
      const keyB = getFeedDraftKey({
        accountId: ACCOUNT_A,
        companyId: COMPANY_B,
        userId: USER_A,
        roleId: ROLE_A,
      })!
      expect(sessionStorage.getItem(keyA)).toContain('Company A draft')
      expect(sessionStorage.getItem(keyB)).toContain('Company B secret draft')
      expect(sessionStorage.getItem(LEGACY_DRAFT_KEY)).toContain('Legacy leaked draft')

      // Switch to company B: must load only company B draft, not overwrite it with company A.
      setSessionScope(session, { companyId: COMPANY_B })
      await wrapper.setProps({ companyId: COMPANY_B })
      await flushPromises()
      expect((wrapper.find('[data-feed-composer-title] input').element as HTMLInputElement).value).toBe(
        'Company B secret draft',
      )
      expect(sessionStorage.getItem(keyA)).toContain('Company A draft')

      // Switch back to company A: company A draft is still intact.
      setSessionScope(session, { companyId: COMPANY_A })
      await wrapper.setProps({ companyId: COMPANY_A })
      await flushPromises()
      expect((wrapper.find('[data-feed-composer-title] input').element as HTMLInputElement).value).toBe(
        'Company A draft',
      )
    })

    it('never reads or writes legacy unscoped anchor key and isolates scroll anchors across companies', async () => {
      sessionStorage.setItem(LEGACY_ANCHOR_KEY, POST_2)
      const scrollSpy = vi.fn()
      const origScroll = HTMLElement.prototype.scrollIntoView
      HTMLElement.prototype.scrollIntoView = scrollSpy
      try {
        writeFeedAnchor(
          { accountId: ACCOUNT_A, companyId: COMPANY_B, userId: USER_A, roleId: ROLE_A },
          POST_2,
        )
        fetchMock.mockImplementation(async (input: RequestInfo | URL) => {
          const url = String(input)
          if (url.startsWith('/api/v1/feed/posts?')) {
            return jsonResponse({
              items: [
                { post_id: POST_1, kind: 'post', title: 'First', body_plain: 'Body 1', subjects: [] },
                { post_id: POST_2, kind: 'post', title: 'Second', body_plain: 'Body 2', subjects: [] },
              ],
              next_cursor: null,
            })
          }
          return jsonResponse({})
        })

        const { wrapper } = await mountFeed()
        wrappers.push(wrapper)

        // Neither legacy nor company B anchor should trigger scroll in company A.
        expect(scrollSpy).not.toHaveBeenCalled()

        await wrapper.find(`[data-feed-post="${POST_1}"]`).trigger('click')
        const keyA = getFeedAnchorKey({
          accountId: ACCOUNT_A,
          companyId: COMPANY_A,
          userId: USER_A,
          roleId: ROLE_A,
        })!
        expect(sessionStorage.getItem(keyA)).toBe(POST_1)
        expect(sessionStorage.getItem(LEGACY_ANCHOR_KEY)).toBe(POST_2)
      } finally {
        HTMLElement.prototype.scrollIntoView = origScroll
      }
    })
  })

  describe('company and groups feed', () => {
    it('normalizes backend feed payloads including sticky mandatory ack and pinned items and filters tabs', async () => {
      fetchMock.mockImplementation(async (input: RequestInfo | URL) => {
        const url = String(input)
        if (url.endsWith(POST_ACK + '/outcome')) {
          return jsonResponse({ post_id: POST_ACK, acknowledged_by_actor: false, ack_deadline_at: null })
        }
        if (url.startsWith('/api/v1/feed/posts?')) {
          return jsonResponse({
            sticky_mandatory_ack: [
              {
                post_id: POST_ACK,
                company_id: COMPANY_A,
                kind: 'announcement',
                title: 'Mandatory Policy',
                body_plain: 'Please acknowledge',
                requires_ack: true,
                published_at: '2026-12-20T09:00:00Z',
                subjects: [],
              },
            ],
            sticky_pinned: [
              {
                post_id: POST_1,
                company_id: COMPANY_A,
                kind: 'post',
                title: 'Pinned Company News',
                body_plain: 'Hello company',
                published_at: '2026-12-20T10:00:00Z',
                subjects: [],
              },
            ],
            items: [
              {
                post_id: POST_1, // duplicate of pinned item should be deduplicated
                company_id: COMPANY_A,
                kind: 'post',
                title: 'Pinned Company News',
                body_plain: 'Hello company',
                subjects: [],
              },
              {
                post_id: POST_2,
                company_id: COMPANY_A,
                group_id: GROUP_1,
                kind: 'post',
                title: 'Project Alpha Update',
                body_plain: 'Restricted group note',
                published_at: '2026-12-20T08:00:00Z',
                subjects: [],
              },
              {
                post_id: POST_3,
                company_id: COMPANY_A,
                group_id: GROUP_2,
                kind: 'post',
                title: 'Project Beta Update',
                body_plain: 'Another group',
                published_at: '2026-12-20T07:00:00Z',
                subjects: [],
              },
            ],
            next_cursor: null,
          })
        }
        return jsonResponse({})
      })

      const { wrapper } = await mountFeed()
      wrappers.push(wrapper)

      // All 4 unique items rendered, sidebar summary matches.
      expect(wrapper.findAll('[data-feed-post]')).toHaveLength(4)
      expect(wrapper.find('[data-feed-stat-total]').text()).toBe('4')
      expect(wrapper.find('[data-feed-stat-ack]').text()).toBe('1')
      expect(wrapper.find('[data-feed-stat-groups]').text()).toBe('2')

      // Group posts explicitly display restricted audience badge.
      expect(wrapper.find(`[data-feed-post="${POST_2}"] [data-feed-restricted-badge]`).exists()).toBe(true)

      // Filter to company posts.
      await wrapper.find('[data-feed-tab="company"]').trigger('click')
      expect(wrapper.findAll('[data-feed-post]')).toHaveLength(2)

      // Filter to groups and narrow by group UUID.
      await wrapper.find('[data-feed-tab="groups"]').trigger('click')
      expect(wrapper.find('[data-feed-group-audience-note]').exists()).toBe(true)
      expect(wrapper.findAll('[data-feed-post]')).toHaveLength(2)

      await setInputValue(wrapper, '[data-feed-group-input]', GROUP_1)
      expect(wrapper.findAll('[data-feed-post]')).toHaveLength(1)
      expect(wrapper.find(`[data-feed-post="${POST_2}"]`).exists()).toBe(true)

      // Opening composer from groups tab prefills group.feed surface & group target_id.
      await wrapper.find('[data-feed-open-composer]').trigger('click')
      await nextTick()
      expect((wrapper.find('[data-feed-composer-surface]').element as HTMLSelectElement).value).toBe('group.feed')
      expect((wrapper.find('[data-feed-composer-target] input').element as HTMLInputElement).value).toBe(GROUP_1)
      expect(wrapper.find('[data-feed-composer-submit-audience]').text()).toContain('Ограниченная аудитория')
    })

    it('opens on groups tab when navigated from /feed/groups with query param', async () => {
      fetchMock.mockResolvedValue(
        jsonResponse({
          items: [
            { post_id: POST_2, company_id: COMPANY_A, group_id: GROUP_1, kind: 'post', title: 'Group Post', subjects: [] },
            { post_id: POST_1, company_id: COMPANY_A, kind: 'post', title: 'Company Post', subjects: [] },
          ],
          next_cursor: null,
        }),
      )

      const { wrapper } = await mountFeed({ initialPath: `/feed/groups?group=${GROUP_1}` })
      wrappers.push(wrapper)

      expect(wrapper.find('[data-feed-group-filter]').exists()).toBe(true)
      expect(wrapper.findAll('[data-feed-post]')).toHaveLength(1)
      expect(wrapper.find(`[data-feed-post="${POST_2}"]`).exists()).toBe(true)
    })
  })

  describe('search and stale-request abort', () => {
    it('searches with trimmed q param, renders headline snippet, omits empty q, and clears search', async () => {
      const requestedUrls: string[] = []
      fetchMock.mockImplementation(async (input: RequestInfo | URL) => {
        const url = String(input)
        requestedUrls.push(url)
        if (url.includes('q=')) {
          return jsonResponse({
            items: [
              {
                post_id: POST_1,
                company_id: COMPANY_A,
                kind: 'post',
                title: 'Release Notes',
                headline: '[[Release]] highlights for Q4',
                subjects: [],
              },
            ],
          })
        }
        return jsonResponse({
          items: [
            { post_id: POST_1, company_id: COMPANY_A, kind: 'post', title: 'All Post', body_plain: 'Full body', subjects: [] },
          ],
          next_cursor: null,
        })
      })

      const { wrapper } = await mountFeed()
      wrappers.push(wrapper)

      expect(requestedUrls[0]).not.toContain('q=')

      await setInputValue(wrapper, '[data-feed-search]', '  Release  ')
      await wrapper.find('[data-feed-search-btn]').trigger('click')
      await flushPromises()

      expect(requestedUrls[1]).toContain('q=Release')
      expect(wrapper.find('[data-feed-post-headline]').text()).toContain('[[Release]] highlights')

      await wrapper.find('[data-feed-search-clear]').trigger('click')
      await flushPromises()
      expect(requestedUrls[2]).not.toContain('q=')
    })

    it('aborts previous search request and ignores late stale response', async () => {
      const slow = deferred<Response>()
      const signals: AbortSignal[] = []
      let callIndex = 0
      fetchMock.mockImplementation((_input: RequestInfo | URL, init?: RequestInit) => {
        callIndex++
        if (init?.signal) signals.push(init.signal)
        if (callIndex === 1) return Promise.resolve(jsonResponse({ items: [], next_cursor: null }))
        if (callIndex === 2) return slow.promise
        return Promise.resolve(
          jsonResponse({
            items: [{ post_id: POST_2, company_id: COMPANY_A, kind: 'post', title: 'Fresh result', subjects: [] }],
            next_cursor: null,
          }),
        )
      })

      const { wrapper } = await mountFeed()
      wrappers.push(wrapper)

      await setInputValue(wrapper, '[data-feed-search]', 'old')
      await wrapper.find('[data-feed-search-btn]').trigger('click')
      await nextTick()

      await setInputValue(wrapper, '[data-feed-search]', 'new')
      await wrapper.find('[data-feed-search-btn]').trigger('click')
      await flushPromises()

      expect(signals[1]?.aborted).toBe(true)
      expect(wrapper.find(`[data-feed-post="${POST_2}"]`).exists()).toBe(true)

      // Resolve slow older request after newer response rendered — must be ignored.
      slow.resolve(
        jsonResponse({
          items: [{ post_id: POST_1, company_id: COMPANY_A, kind: 'post', title: 'Stale result', subjects: [] }],
          next_cursor: null,
        }),
      )
      await flushPromises()

      expect(wrapper.find(`[data-feed-post="${POST_1}"]`).exists()).toBe(false)
      expect(wrapper.find(`[data-feed-post="${POST_2}"]`).exists()).toBe(true)
    })
  })

  describe('PostComposer creation, double-click guard, draft retention, and 403', () => {
    it('prevents duplicate POST on rapid double-submit and clears isolated draft only on success', async () => {
      const pending = deferred<Response>()
      const postCalls: Array<{ headers: Record<string, string>; body: string }> = []
      fetchMock.mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
        if (String(input) === '/api/v1/feed/posts' && init?.method === 'POST') {
          postCalls.push({
            headers: (init.headers ?? {}) as Record<string, string>,
            body: String(init.body ?? ''),
          })
          return pending.promise
        }
        return jsonResponse({})
      })

      const { wrapper } = await mountComposer()
      wrappers.push(wrapper)

      await setInputValue(wrapper, '[data-feed-composer-title]', 'Quarterly update')
      await setInputValue(wrapper, '[data-feed-composer-body]', 'Details here')

      const form = wrapper.find('[data-feed-composer]')
      await form.trigger('submit')
      await form.trigger('submit')
      expect(postCalls).toHaveLength(1)

      const keyA = getFeedDraftKey({
        accountId: ACCOUNT_A,
        companyId: COMPANY_A,
        userId: USER_A,
        roleId: ROLE_A,
      })!
      // Draft still exists while in-flight.
      expect(sessionStorage.getItem(keyA)).toContain('Quarterly update')

      pending.resolve(jsonResponse({ id: POST_1 }, 201))
      await flushPromises()

      expect(wrapper.emitted('published')?.[0]).toEqual([{ id: POST_1, status: 'published' }])
      expect(sessionStorage.getItem(keyA)).toBeNull()
    })

    it('preserves draft on error/403, clears stale audience preview on 403, and reuses Idempotency-Key on retry', async () => {
      const idempotencyKeys: string[] = []
      let step = 0
      fetchMock.mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
        const url = String(input)
        if (url === '/api/v1/feed/posts/preview-audience') {
          step++
          if (step === 1) {
            return jsonResponse({ surface: 'company.feed', target_id: COMPANY_A, recipient_count: 42 })
          }
          return jsonResponse({ detail: 'Forbidden' }, 403)
        }
        if (url === '/api/v1/feed/posts' && init?.method === 'POST') {
          const headers = (init.headers ?? {}) as Record<string, string>
          idempotencyKeys.push(headers['Idempotency-Key'] ?? '')
          return jsonResponse({ detail: 'Temporary error' }, 500)
        }
        return jsonResponse({})
      })

      const { wrapper } = await mountComposer()
      wrappers.push(wrapper)

      await setInputValue(wrapper, '[data-feed-composer-title]', 'Keep this draft')
      await wrapper.find('[data-feed-preview-btn]').trigger('click')
      await flushPromises()
      expect(wrapper.find('[data-feed-audience-preview]').text()).toContain('42')

      // Changing surface invalidates stale audience preview.
      await wrapper.find('[data-feed-composer-surface]').setValue('holding.feed')
      await nextTick()
      expect(wrapper.find('[data-feed-audience-preview]').exists()).toBe(false)

      // 403 on preview shows error and leaves preview empty.
      await wrapper.find('[data-feed-preview-btn]').trigger('click')
      await flushPromises()
      expect(wrapper.find('[data-feed-composer-error]').text()).toContain('403')
      expect(wrapper.find('[data-feed-audience-preview]').exists()).toBe(false)

      // Failed submit keeps draft and reuses Idempotency-Key on unchanged retry.
      await wrapper.find('[data-feed-composer]').trigger('submit')
      await flushPromises()
      await wrapper.find('[data-feed-composer]').trigger('submit')
      await flushPromises()

      expect(idempotencyKeys).toHaveLength(2)
      expect(idempotencyKeys[0]).toBeTruthy()
      expect(idempotencyKeys[1]).toBe(idempotencyKeys[0])

      // Editing payload rotates Idempotency-Key.
      await setInputValue(wrapper, '[data-feed-composer-title]', 'Edited draft')
      await wrapper.find('[data-feed-composer]').trigger('submit')
      await flushPromises()
      expect(idempotencyKeys[2]).not.toBe(idempotencyKeys[0])

      const keyA = getFeedDraftKey({
        accountId: ACCOUNT_A,
        companyId: COMPANY_A,
        userId: USER_A,
        roleId: ROLE_A,
      })!
      expect(sessionStorage.getItem(keyA)).toContain('Edited draft')
    })

    it('keeps typed text when poll feature is disabled', async () => {
      const { wrapper } = await mountComposer({ pollFeatureEnabled: false })
      wrappers.push(wrapper)

      await setInputValue(wrapper, '[data-feed-composer-title]', 'Important question')
      await wrapper.find('[data-feed-kind-tab="poll"]').trigger('click')
      await nextTick()

      expect(wrapper.find('[data-feed-composer-poll-gated]').exists()).toBe(true)
      expect((wrapper.find('[data-feed-composer-title] input').element as HTMLInputElement).value).toBe(
        'Important question',
      )
    })

    it('aborts in-flight submit when company scope changes', async () => {
      const pending = deferred<Response>()
      let capturedSignal: AbortSignal | undefined
      fetchMock.mockImplementation((input: RequestInfo | URL, init?: RequestInit) => {
        if (String(input) === '/api/v1/feed/posts' && init?.method === 'POST') {
          capturedSignal = init.signal ?? undefined
          return pending.promise
        }
        return Promise.resolve(jsonResponse({}))
      })

      const { wrapper, session } = await mountComposer()
      wrappers.push(wrapper)

      await setInputValue(wrapper, '[data-feed-composer-title]', 'Company A post')
      await wrapper.find('[data-feed-composer]').trigger('submit')
      await nextTick()
      expect(capturedSignal?.aborted).toBe(false)

      setSessionScope(session, { companyId: COMPANY_B })
      await wrapper.setProps({ companyId: COMPANY_B })
      await flushPromises()

      expect(capturedSignal?.aborted).toBe(true)
      expect((wrapper.find('[data-feed-composer-title] input').element as HTMLInputElement).value).toBe('')
    })
  })

  describe('company switch AbortSignal, empty state, retry, and 403 fail-closed', () => {
    it('aborts in-flight requests and clears state on company switch', async () => {
      const slowA = deferred<Response>()
      const signals: AbortSignal[] = []
      let call = 0
      fetchMock.mockImplementation((_input: RequestInfo | URL, init?: RequestInit) => {
        call++
        if (init?.signal) signals.push(init.signal)
        if (call === 1) {
          return Promise.resolve(
            jsonResponse({
              items: [{ post_id: POST_1, company_id: COMPANY_A, kind: 'post', title: 'Company A post', subjects: [] }],
              next_cursor: null,
            }),
          )
        }
        if (call === 2) return slowA.promise
        return Promise.resolve(
          jsonResponse({
            items: [{ post_id: POST_2, company_id: COMPANY_B, kind: 'post', title: 'Company B post', subjects: [] }],
            next_cursor: null,
          }),
        )
      })

      const { wrapper, session } = await mountFeed()
      wrappers.push(wrapper)
      expect(wrapper.find(`[data-feed-post="${POST_1}"]`).exists()).toBe(true)

      await wrapper.find('[data-feed-open-composer]').trigger('click')
      await wrapper.find('[data-feed-search-btn]').trigger('click')
      await nextTick()

      // Switch company while search request is in flight.
      setSessionScope(session, { companyId: COMPANY_B })
      await flushPromises()

      expect(signals[1]?.aborted).toBe(true)
      expect(wrapper.find('[data-feed-composer]').exists()).toBe(false)
      expect(wrapper.find(`[data-feed-post="${POST_1}"]`).exists()).toBe(false)
      expect(wrapper.find(`[data-feed-post="${POST_2}"]`).exists()).toBe(true)

      // Late response from company A is ignored.
      slowA.resolve(
        jsonResponse({
          items: [{ post_id: POST_3, company_id: COMPANY_A, kind: 'post', title: 'Late A', subjects: [] }],
          next_cursor: null,
        }),
      )
      await flushPromises()
      expect(wrapper.find(`[data-feed-post="${POST_3}"]`).exists()).toBe(false)
    })

    it('shows distinct empty feed and empty filtered states with reset button', async () => {
      fetchMock.mockResolvedValueOnce(jsonResponse({ items: [], next_cursor: null }))
      const { wrapper } = await mountFeed()
      wrappers.push(wrapper)

      expect(wrapper.find('[data-feed-empty]').text()).toContain('В ленте пока нет записей')
      expect(wrapper.find('[data-feed-reset-filters]').exists()).toBe(false)

      fetchMock.mockResolvedValueOnce(jsonResponse({ items: [] }))
      await setInputValue(wrapper, '[data-feed-search]', 'missing-term')
      await wrapper.find('[data-feed-search-btn]').trigger('click')
      await flushPromises()

      expect(wrapper.find('[data-feed-empty]').text()).toContain('ничего не найдено')
      expect(wrapper.find('[data-feed-reset-filters]').exists()).toBe(true)

      fetchMock.mockResolvedValueOnce(
        jsonResponse({
          items: [{ post_id: POST_1, company_id: COMPANY_A, kind: 'post', title: 'Restored', subjects: [] }],
          next_cursor: null,
        }),
      )
      await wrapper.find('[data-feed-reset-filters]').trigger('click')
      await flushPromises()
      expect(wrapper.find(`[data-feed-post="${POST_1}"]`).exists()).toBe(true)
    })

    it('supports local retry on initial load error and preserves items when pagination fails', async () => {
      let attempt = 0
      fetchMock.mockImplementation(async (input: RequestInfo | URL) => {
        const url = String(input)
        attempt++
        if (attempt === 1) return jsonResponse({ detail: 'Server error' }, 500)
        if (attempt === 2) {
          return jsonResponse({
            items: [{ post_id: POST_1, company_id: COMPANY_A, kind: 'post', title: 'Page 1', subjects: [] }],
            next_cursor: 'cur-1',
          })
        }
        if (attempt === 3) {
          expect(url).toContain('cursor=cur-1')
          return jsonResponse({ detail: 'Boom' }, 502)
        }
        expect(url).toContain('cursor=cur-1')
        return jsonResponse({
          items: [{ post_id: POST_2, company_id: COMPANY_A, kind: 'post', title: 'Page 2', subjects: [] }],
          next_cursor: null,
        })
      })

      const { wrapper } = await mountFeed()
      wrappers.push(wrapper)

      expect(wrapper.find('[data-feed-error]').exists()).toBe(true)
      await wrapper.find('[data-feed-error] button').trigger('click')
      await flushPromises()

      expect(wrapper.find('[data-feed-error]').exists()).toBe(false)
      expect(wrapper.find(`[data-feed-post="${POST_1}"]`).exists()).toBe(true)

      // Pagination fails -> Page 1 stays visible, retry re-requests cursor=cur-1.
      await wrapper.find('[data-feed-load-more]').trigger('click')
      await flushPromises()
      expect(wrapper.find(`[data-feed-post="${POST_1}"]`).exists()).toBe(true)
      expect(wrapper.find('[data-feed-error]').exists()).toBe(true)

      await wrapper.find('[data-feed-error] button').trigger('click')
      await flushPromises()
      expect(wrapper.find(`[data-feed-post="${POST_1}"]`).exists()).toBe(true)
      expect(wrapper.find(`[data-feed-post="${POST_2}"]`).exists()).toBe(true)
      expect(wrapper.find('[data-feed-error]').exists()).toBe(false)
    })

    it('fails closed on 403 during initial load, pagination, and subjects resolve', async () => {
      // 1) Initial 403 hides composer and sidebar and shows forbidden alert.
      fetchMock.mockResolvedValueOnce(jsonResponse({ detail: 'Forbidden' }, 403))
      const first = await mountFeed()
      wrappers.push(first.wrapper)
      expect(first.wrapper.find('[data-feed-forbidden]').exists()).toBe(true)
      expect(first.wrapper.find('[data-feed-open-composer]').exists()).toBe(false)
      expect(first.wrapper.find('[data-feed-sidebar]').exists()).toBe(false)
      expect(first.wrapper.find('[data-feed-stream]').exists()).toBe(false)

      // 2) Pagination 403 clears previously loaded posts.
      fetchMock.mockResolvedValueOnce(
        jsonResponse({
          items: [{ post_id: POST_1, company_id: COMPANY_A, kind: 'post', title: 'Secret', subjects: [] }],
          next_cursor: 'cur-2',
        }),
      )
      fetchMock.mockResolvedValueOnce(jsonResponse({ detail: 'Revoked' }, 403))
      const second = await mountFeed()
      wrappers.push(second.wrapper)
      expect(second.wrapper.find(`[data-feed-post="${POST_1}"]`).exists()).toBe(true)

      await second.wrapper.find('[data-feed-load-more]').trigger('click')
      await flushPromises()
      expect(second.wrapper.find('[data-feed-forbidden]').exists()).toBe(true)
      expect(second.wrapper.find(`[data-feed-post="${POST_1}"]`).exists()).toBe(false)

      // 3) subjects/resolve 403 clears subjects cleanly.
      fetchMock.mockImplementation(async (input: RequestInfo | URL) => {
        const url = String(input)
        if (url.startsWith('/api/v1/feed/posts?')) {
          return jsonResponse({
            items: [{ post_id: POST_1, company_id: COMPANY_A, kind: 'post', title: 'Post without subjects' }],
            next_cursor: null,
          })
        }
        if (url === '/api/v1/feed/posts/subjects/resolve') {
          return jsonResponse({ detail: 'Forbidden' }, 403)
        }
        return jsonResponse({})
      })
      const third = await mountFeed()
      wrappers.push(third.wrapper)
      expect(third.wrapper.find(`[data-feed-post="${POST_1}"]`).exists()).toBe(true)
      expect(third.wrapper.find('[data-feed-subjects]').exists()).toBe(false)
    })

    it('aborts in-flight feed fetch on unmount', async () => {
      const pending = deferred<Response>()
      let capturedSignal: AbortSignal | undefined
      fetchMock.mockImplementation((_input: RequestInfo | URL, init?: RequestInit) => {
        capturedSignal = init?.signal ?? undefined
        return pending.promise
      })

      const { wrapper } = await mountFeed()
      expect(capturedSignal?.aborted).toBe(false)
      wrapper.unmount()
      expect(capturedSignal?.aborted).toBe(true)
    })
  })

  describe('PostCard actions, ack report 403, and safe media/subjects', () => {
    it('acknowledges announcement with double-click guard and loads ack report failing closed on 403', async () => {
      const ackPending = deferred<Response>()
      let ackCalls = 0
      fetchMock.mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
        const url = String(input)
        if (url.startsWith('/api/v1/feed/posts?')) {
          return jsonResponse({
            items: [
              {
                post_id: POST_ACK,
                company_id: COMPANY_A,
                kind: 'announcement',
                title: 'Security Notice',
                body_plain: 'Read carefully',
                requires_ack: true,
                acknowledged_by_actor: false,
                subjects: [],
              },
            ],
            next_cursor: null,
          })
        }
        if (url.endsWith(`/ack`) && init?.method === 'POST') {
          ackCalls++
          return ackPending.promise
        }
        if (url.endsWith(`/ack-report`)) {
          return jsonResponse({ detail: 'Forbidden' }, 403)
        }
        return jsonResponse({})
      })

      const { wrapper } = await mountFeed()
      wrappers.push(wrapper)

      const ackBtn = wrapper.find('[data-feed-ack-btn]')
      await ackBtn.trigger('click')
      await ackBtn.trigger('click')
      expect(ackCalls).toBe(1)

      ackPending.resolve(jsonResponse({ ok: true }))
      await flushPromises()
      expect(wrapper.find('[data-feed-ack-confirmed-badge]').exists()).toBe(true)

      await wrapper.find('[data-feed-ack-report-toggle]').trigger('click')
      await flushPromises()
      expect(wrapper.find('[data-feed-ack-report-denied]').exists()).toBe(true)
    })

    it('drops unsafe media_url and hides inaccessible linked subject details', () => {
      const post: FeedPostItem = {
        id: POST_1,
        kind: 'post',
        title: 'Unsafe media test',
        surface: 'group.feed',
        target_id: GROUP_1,
        media_url: 'javascript:alert(1)',
        subjects: [
          {
            subject_company_id: COMPANY_A,
            subject_type: 'deal',
            subject_id: 'deal-secret-1',
            accessible: false,
            title: 'Confidential Deal',
          },
        ],
      }
      const wrapper = mount(PostCard, {
        props: { post },
        global: { plugins: [vaporInteropPlugin] },
      })
      wrappers.push(wrapper)

      expect(wrapper.find('img').exists()).toBe(false)
      expect(wrapper.find('[data-feed-subject-restricted]').exists()).toBe(true)
      expect(wrapper.text()).not.toContain('Confidential Deal')
      expect(wrapper.find('[data-feed-restricted-badge]').exists()).toBe(true)
    })
  })
})
