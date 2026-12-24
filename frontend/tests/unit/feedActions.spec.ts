import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import AckReport, { type AckReportData } from '~/features/feed/AckReport.vue'
import FeedScreen from '~/features/feed/FeedScreen.vue'
import PostCard, { type FeedPostItem } from '~/features/feed/PostCard.vue'
import PostComposer from '~/features/feed/PostComposer.vue'
import { clearServerQueryCache } from '~/core/api/clientSingleton'
import { workspaceExtensions, type WorkspaceExtensions } from '~/core/contracts/extensions'
import EventEditorMock from '~/features/calendar/EventEditor.vue'
import { useSessionStore } from '~/stores/session.store'

const savedEventStub = {
  id: '01950000-0000-7000-8000-00000000e101',
  title: 'Квартальное планирование',
}

vi.mock('~/features/calendar/EventEditor.vue', () => ({
  __esModule: true,
  default: defineComponent({
    name: 'EventEditorMock',
    props: {
      show: { type: Boolean, default: false },
      mode: { type: String, default: 'create' },
      initialDraft: { type: Object, default: null },
    },
    emits: ['close', 'after-leave', 'saved'],
    setup(props, { emit }) {
      return () =>
        props.show
          ? h('div', { 'data-mock-event-editor': 'true', 'data-mock-title': props.initialDraft?.title ?? '' }, [
              h(
                'button',
                {
                  type: 'button',
                  'data-mock-event-save': 'true',
                  onClick: () => emit('saved', savedEventStub),
                },
                'Сохранить событие',
              ),
              h(
                'button',
                {
                  type: 'button',
                  'data-mock-event-cancel': 'true',
                  onClick: () => {
                    emit('close')
                    emit('after-leave')
                  },
                },
                'Отмена',
              ),
            ])
          : null
    },
  }),
}))

const ACCOUNT_A = '01950000-0000-7000-8000-00000000aa01'
const COMPANY_A = '01950000-0000-7000-8000-00000000ca01'
const USER_A = '01950000-0000-7000-8000-00000000ea01'
const USER_B = '01950000-0000-7000-8000-00000000eb02'
const USER_C = '01950000-0000-7000-8000-00000000ec03'
const ROLE_A = 'role-member-a'
const POST_ANN = '01950000-0000-7000-8000-000000000511'
const POST_POLL = '01950000-0000-7000-8000-000000000512'
const POLL_ID = '01950000-0000-7000-8000-000000000521'
const OPT_1 = '01950000-0000-7000-8000-000000000531'
const OPT_2 = '01950000-0000-7000-8000-000000000532'
const OPT_3 = '01950000-0000-7000-8000-000000000533'
const EVENT_ID = savedEventStub.id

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

function setSessionScope(session: ReturnType<typeof useSessionStore>) {
  session.activeAccountId = ACCOUNT_A
  session.activeCompanyId = COMPANY_A
  session.activeRoleId = ROLE_A
  session.identity = { id: USER_A, email: 'user@example.test', name: 'Test User' }
  session.contextEpoch++
}

async function mountFeed(initialPath = '/work/feed', extensions?: Partial<WorkspaceExtensions>) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  setSessionScope(session)
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/:pathMatch(.*)*', component: defineComponent({ render: () => h('div') }) }],
  })
  await router.push(initialPath)
  const provide: Record<PropertyKey, unknown> = {
    [workspaceExtensions]: { EventEditor: EventEditorMock, ...extensions },
  }
  const wrapper = mount(FeedScreen, {
    attachTo: document.body,
    global: {
      plugins: [pinia, router, vaporInteropPlugin],
      provide,
    },
  })
  await flushPromises()
  return { wrapper, session, router }
}

async function mountComposer(extensions?: Partial<WorkspaceExtensions>) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  setSessionScope(session)
  const provide: Record<PropertyKey, unknown> = {
    [workspaceExtensions]: { EventEditor: EventEditorMock, ...extensions },
  }
  const wrapper = mount(PostComposer, {
    props: { companyId: COMPANY_A },
    attachTo: document.body,
    global: {
      plugins: [pinia, vaporInteropPlugin],
      provide,
    },
  })
  await flushPromises()
  return { wrapper, session }
}

async function setInputValue(wrapper: ReturnType<typeof mount>, selector: string, value: string) {
  const el = wrapper.find(selector).element as HTMLInputElement | HTMLTextAreaElement
  const target =
    el.tagName === 'INPUT' || el.tagName === 'TEXTAREA'
      ? el
      : (wrapper.find(`${selector} input, ${selector} textarea`).element as HTMLInputElement | HTMLTextAreaElement)
  target.value = value
  target.dispatchEvent(new Event('input', { bubbles: true }))
  await nextTick()
}

describe('UI-30 Feed actions: polls, ack report, and calendar event', () => {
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

  it('uses the project group on entry, blocks group polls and posts to the selected group', async () => {
    const { wrapper } = await mountFeed('/work/feed?group=' + USER_B)
    wrappers.push(wrapper)
    await wrapper.get('[data-feed-open-composer]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-feed-composer-submit-audience]').text()).toContain(USER_B)
    await setInputValue(wrapper, '[data-feed-composer-title]', 'Вопрос')
    await wrapper.get('[data-feed-kind-tab="poll"]').trigger('click')
    await setInputValue(wrapper, '[data-feed-poll-option="0"]', 'Да')
    await setInputValue(wrapper, '[data-feed-poll-option="1"]', 'Нет')
    fetchMock.mockClear()
    await wrapper.get('form').trigger('submit')
    expect(wrapper.get('[data-feed-poll-audience-error]').text()).toContain('компании')
    expect(wrapper.get('[data-feed-publish-btn]').attributes('disabled')).toBeDefined()
    expect(fetchMock).not.toHaveBeenCalled()
    await wrapper.get('[data-feed-kind-tab="post"]').trigger('click')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(JSON.parse(fetchMock.mock.calls[0]![1].body)).toMatchObject({ surface: 'group.feed', target_id: USER_B })
  })

  it('discards a delayed company preview after switching to a group', async () => {
    const delayed = deferred<Response>()
    fetchMock.mockImplementation(() => delayed.promise)
    const { wrapper } = await mountComposer()
    wrappers.push(wrapper)
    await wrapper.get('[data-feed-preview-btn]').trigger('click')
    await wrapper.get('[data-feed-composer-surface]').setValue('group.feed')
    delayed.resolve(jsonResponse({ surface: 'company.feed', recipient_count: 99 }))
    await flushPromises()
    expect(wrapper.find('[data-feed-audience-preview]').exists()).toBe(false)
    expect(wrapper.get('[data-feed-preview-btn]').attributes('disabled')).toBeUndefined()
  })

  it('preserves the default poll deadline and idempotency key across a network retry', async () => {
    const { wrapper } = await mountComposer()
    wrappers.push(wrapper)
    await wrapper.get('[data-feed-kind-tab="poll"]').trigger('click')
    await setInputValue(wrapper, '[data-feed-composer-title]', 'Когда?')
    await setInputValue(wrapper, '[data-feed-poll-option="0"]', 'Сегодня')
    await setInputValue(wrapper, '[data-feed-poll-option="1"]', 'Завтра')
    const start = Date.now() + 1000
    const now = vi.spyOn(Date, 'now').mockReturnValue(start)
    fetchMock.mockRejectedValueOnce(new Error('offline'))
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    now.mockReturnValue(start + 60000)
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    const [first, second] = fetchMock.mock.calls.map((call) => call[1])
    expect(first.headers['Idempotency-Key']).toBeTruthy()
    expect(first.headers['Idempotency-Key']).toBe(second.headers['Idempotency-Key'])
    expect(first.body).toEqual(second.body)
  })

  it('resumes an accepted publication and retains the event on terminal failure', async () => {
    const statusUrl = '/api/v1/feed/posts/publish-status/' + USER_C
    let state = 'pending'
    const bodies: Array<{ subjects: { subject_id: string }[] }> = []
    fetchMock.mockImplementation(async (url: string, init?: RequestInit) => {
      if (url === statusUrl) return jsonResponse({ operation_id: USER_C, state, post_id: POST_ANN })
      if (url === '/api/v1/feed/posts') {
        bodies.push(JSON.parse(String(init?.body)))
        return jsonResponse({ operation_id: USER_C, status_url: statusUrl, state: 'pending' }, 202)
      }
      return jsonResponse({ items: [] })
    })
    const { wrapper } = await mountFeed()
    wrappers.push(wrapper)
    await wrapper.get('[data-feed-open-composer]').trigger('click')
    await setInputValue(wrapper, '[data-feed-composer-title]', 'Анонс')
    await setInputValue(wrapper, '[data-feed-composer-body]', 'Текст встречи')
    await wrapper.get('[data-feed-composer-event]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-mock-event-save]').trigger('click')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.get('[data-feed-composer-status]').text()).toContain(USER_C)
    await wrapper.get('form').trigger('submit')
    expect(bodies).toHaveLength(1)
    await wrapper.get('[data-feed-composer-cancel]').trigger('click')
    state = 'failed'
    await wrapper.get('[data-feed-open-composer]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-feed-composer-error]').text()).toContain('Черновик сохранён')
    expect((wrapper.get('[data-feed-composer-body] textarea').element as HTMLTextAreaElement).value).toBe('Текст встречи')
    expect(wrapper.get('[data-feed-composer-open-event]').attributes('data-feed-composer-open-event')).toBe(EVENT_ID)
    state = 'published'
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(bodies).toHaveLength(2)
    expect(bodies[1]!.subjects).toEqual(bodies[0]!.subjects)
    expect(bodies[1]!.subjects[0]!.subject_id).toBe(EVENT_ID)
    expect(wrapper.find('[data-feed-composer]').exists()).toBe(false)
    await wrapper.get('[data-feed-open-composer]').trigger('click')
    expect(wrapper.find('[data-feed-composer-open-event]').exists()).toBe(false)
  })

  it.each([true, false])('uses allowed event subjects and removes revoked links (embedded %s)', async (embedded) => {
    let allowed = true
    fetchMock.mockImplementation(async (url: string) => {
      const subjects = allowed ? [{
        subject_type: 'event', subject_id: EVENT_ID, subject_company_id: COMPANY_A,
        route: '/work/calendar/events/' + EVENT_ID,
      }] : []
      if (url.endsWith('subjects/resolve')) return jsonResponse({ subjects: { [POST_ANN]: subjects } })
      return jsonResponse({ items: [{
        post_id: POST_ANN, title: 'Анонс', kind: 'post', subjects: embedded ? subjects : undefined,
      }] })
    })
    const { wrapper, router } = await mountFeed()
    wrappers.push(wrapper)
    await wrapper.get('[data-feed-subject-event-link]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.path).toBe('/work/calendar')
    expect(router.currentRoute.value.query).toEqual({ eventId: EVENT_ID, mode: 'view' })
    allowed = false
    await wrapper.get('[data-feed-search-btn]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-feed-subject-event-link]').exists()).toBe(false)
  })

  it('reads poll and acknowledgement outcomes from sparse stream rows and handles RFC 9457 conflicts', async () => {
    let voted = false
    let acknowledged = false
    let conflict = ''
    let denied = false
    const votes: string[][] = []
    fetchMock.mockImplementation(async (url: string, init?: RequestInit) => {
      if (url.endsWith('/outcome') && denied) return jsonResponse({}, 403)
      if (url.endsWith(POST_POLL + '/outcome')) return jsonResponse({
        post_id: POST_POLL, kind: 'poll', requires_ack: false, acknowledged_by_actor: false,
        poll: {
          poll_id: POLL_ID, question: 'Вопрос', state: 'open', is_anonymous: false, allow_multiple: false,
          allow_vote_change: false, closes_at: '2030-01-01T12:00:00Z', closed_at: null,
          results_suppressed: false, vote_count: Number(voted),
          options: [{ option_id: OPT_1, label: 'Да', votes: Number(voted) }, { option_id: OPT_2, label: 'Нет', votes: 0 }],
        },
      })
      if (url.endsWith(POST_ANN + '/outcome')) return jsonResponse({
        post_id: POST_ANN, kind: 'announcement', requires_ack: true, acknowledged_by_actor: acknowledged,
        ack_deadline_at: '2020-01-01T12:00:00Z', poll: null, ack_report: null,
      })
      if (url.endsWith('/ack')) {
        acknowledged = true
        return new Response(null, { status: 204 })
      }
      if (url.endsWith('/vote')) {
        votes.push(JSON.parse(String(init?.body)).option_ids)
        if (conflict) return jsonResponse({ error_code: conflict }, 409)
        voted = true
        return new Response(null, { status: 204 })
      }
      if (url.endsWith('subjects/resolve')) return jsonResponse({ subjects: {} })
      return jsonResponse({
        sticky_mandatory_ack: [{ post_id: POST_ANN, kind: 'announcement', title: 'Приказ', requires_ack: true }],
        items: [{ post_id: POST_POLL, kind: 'poll', title: 'Вопрос', requires_ack: false }],
      })
    })
    for (const code of ['', 'feed.poll_already_voted', 'feed.poll_closed']) {
      conflict = code
      const { wrapper } = await mountFeed()
      wrappers.push(wrapper)
      expect(wrapper.get('[data-feed-poll-closes-at]').text()).toContain('2030')
      if (!code) {
        expect(wrapper.get('[data-feed-ack-deadline]').text()).toContain('просрочено')
        await wrapper.get('[data-feed-ack-btn]').trigger('click')
        await flushPromises()
      } else {
        expect(wrapper.find('[data-feed-ack-btn]').exists()).toBe(false)
        expect(wrapper.find('[data-feed-ack-confirmed-badge]').exists()).toBe(true)
      }
      await wrapper.get('[data-feed-poll-form] input').setValue()
      await wrapper.get('[data-feed-poll-vote-btn]').trigger('click')
      await flushPromises()
      expect(votes.at(-1)).toEqual([OPT_1])
      expect(wrapper.find(code === 'feed.poll_closed' ? '[data-feed-poll-closed-note]' : '[data-feed-poll-locked]').exists()).toBe(true)
      if (!code) expect(wrapper.get('[data-feed-poll-total]').text()).toContain('1')
    }
    denied = true
    const { wrapper } = await mountFeed()
    wrappers.push(wrapper)
    expect(wrapper.find('[data-feed-post]').exists()).toBe(false)
  })

  it('keeps acknowledgement unavailable until a local outcome retry succeeds', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({
      items: [{ post_id: POST_ANN, kind: 'announcement', title: 'Правила', requires_ack: true, subjects: [] }],
    })).mockResolvedValueOnce(jsonResponse({}, 503)).mockResolvedValueOnce(jsonResponse({
      post_id: POST_ANN, acknowledged_by_actor: true, ack_deadline_at: null,
    }))
    const { wrapper } = await mountFeed()
    wrappers.push(wrapper)
    expect(wrapper.find('[data-feed-ack-btn]').exists()).toBe(false)
    expect(wrapper.get('[data-feed-stat-ack]').text()).toBe('0')
    await wrapper.get('[data-feed-outcome-error] button').trigger('click')
    await flushPromises()
    expect(fetchMock.mock.calls[2]![0]).toBe('/api/v1/feed/posts/' + POST_ANN + '/outcome')
    expect(wrapper.find('[data-feed-ack-confirmed-badge]').exists()).toBe(true)
  })

  it('mounts the post conversation and returns focus to its card on close', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({ items: [{ post_id: POST_ANN, kind: 'post', title: 'Пост', subjects: [] }] }))
    const Conversation = defineComponent({
      props: { kind: String, id: String },
      setup: (props) => () => h('div', props.kind + '/' + props.id),
    })
    const { wrapper } = await mountFeed('/work/feed', { Conversation })
    wrappers.push(wrapper)
    const button = wrapper.get('[data-feed-discussion-toggle]')
    await button.trigger('click')
    expect(wrapper.get('[data-feed-discussion-panel]').text()).toContain('post/' + POST_ANN)
    await button.trigger('click')
    await nextTick()
    expect(document.activeElement).toBe(button.element)
  })

  it('opens the recipients in a separate sheet on mobile', async () => {
    vi.stubGlobal('innerWidth', 390)
    const FxSheet = defineComponent({
      setup: (_, { slots }) => () => h('aside', { 'data-sheet': '' }, slots.default?.()),
    })
    const wrapper = mount(AckReport, {
      props: { report: null, denied: true },
      global: { stubs: { FxSheet } },
    })
    wrappers.push(wrapper)
    await nextTick()
    expect(wrapper.find('[data-sheet] [data-feed-ack-report]').exists()).toBe(true)
    await wrapper.get('[data-feed-ack-report-close]').trigger('click')
    expect(wrapper.emitted('close')).toHaveLength(1)
  })

  describe('Ack & AckReport', () => {
    it('does not auto-acknowledge on view or discussion toggle and shows overdue deadline', async () => {
      let ackCalls = 0
      fetchMock.mockImplementation(async (input: RequestInfo | URL) => {
        const url = String(input)
        if (url.endsWith('/ack')) {
          ackCalls++
          return jsonResponse({ ok: true })
        }
        return jsonResponse({
          items: [
            {
              id: POST_ANN,
              kind: 'announcement',
              title: 'Важный приказ',
              body: 'Прочитайте внимательно',
              surface: 'company.feed',
              target_id: COMPANY_A,
              requires_ack: true,
              acknowledged_by_actor: false,
              ack_deadline_at: '2020-01-10T10:00:00Z',
              subjects: [],
            },
          ],
          next_cursor: null,
        })
      })

      const { wrapper } = await mountFeed('/feed/ack')
      wrappers.push(wrapper)

      expect(wrapper.find('[data-feed-ack-deadline]').text()).toContain('просрочено')
      await wrapper.find('[data-feed-discussion-toggle]').trigger('click')
      await flushPromises()

      expect(ackCalls).toBe(0)
      expect(wrapper.find('[data-feed-ack-pending-badge]').exists()).toBe(true)
      expect(wrapper.find('[data-feed-ack-btn]').exists()).toBe(true)
    })

    it('renders backend pending_users shape without status, switches filter, and paginates with double-click guard', async () => {
      const morePending = deferred<Response>()
      let page2Calls = 0
      fetchMock.mockImplementation(async (input: RequestInfo | URL) => {
        const url = String(input)
        if (url.startsWith('/api/v1/feed/posts?')) {
          return jsonResponse({
            items: [
              {
                id: POST_ANN,
                kind: 'announcement',
                title: 'Регламент',
                surface: 'company.feed',
                requires_ack: true,
                acknowledged_by_actor: false,
                subjects: [],
              },
            ],
            next_cursor: null,
          })
        }
        if (url.includes('/ack-report') && url.includes(`cursor=${USER_B}`)) {
          page2Calls++
          return morePending.promise
        }
        if (url.includes('/ack-report')) {
          return jsonResponse({
            post_id: POST_ANN,
            total_targets: 3,
            acknowledged_count: 1,
            pending_count: 2,
            exempt_count: 0,
            pending_users: [
              {
                user_id: USER_B,
                enrolled_at: '2026-12-20T09:00:00Z',
                reminder_count: 2,
                next_reminder_at: null,
              },
            ],
            next_cursor: USER_B,
          } satisfies AckReportData)
        }
        return jsonResponse({})
      })

      const { wrapper } = await mountFeed()
      wrappers.push(wrapper)

      await wrapper.find('[data-feed-ack-report-toggle]').trigger('click')
      await flushPromises()

      const pendingRow = wrapper.find(`[data-feed-ack-pending-user="${USER_B}"]`)
      expect(pendingRow.exists()).toBe(true)
      expect(pendingRow.text()).toContain('Ожидает')
      expect(pendingRow.text()).toContain('Напоминаний: 2')

      await wrapper.find('[data-feed-ack-report-more]').trigger('click')
      await wrapper.find('[data-feed-ack-report-more]').trigger('click')
      expect(page2Calls).toBe(1)

      morePending.resolve(
        jsonResponse({
          post_id: POST_ANN,
          total_targets: 3,
          acknowledged_count: 1,
          pending_count: 2,
          exempt_count: 0,
          pending_users: [{ user_id: USER_C, reminder_count: 0 }],
          next_cursor: null,
        }),
      )
      await flushPromises()

      expect(wrapper.find(`[data-feed-ack-pending-user="${USER_C}"]`).exists()).toBe(true)
      expect(wrapper.find('[data-feed-ack-report-more]').exists()).toBe(false)

      await wrapper.find('[data-feed-ack-report-filter="all"]').trigger('click')
      await nextTick()
      expect(wrapper.find('[data-feed-ack-report-summary]').text()).toContain('Ознакомились: 1')
    })

    it('separates retryable AckReport errors from fail-closed 403', async () => {
      let reportCalls = 0
      fetchMock.mockImplementation(async (input: RequestInfo | URL) => {
        const url = String(input)
        if (url.startsWith('/api/v1/feed/posts?')) {
          return jsonResponse({
            items: [
              {
                id: POST_ANN,
                kind: 'announcement',
                title: 'Доступ к отчёту',
                surface: 'company.feed',
                requires_ack: true,
                acknowledged_by_actor: true,
                subjects: [],
              },
            ],
            next_cursor: null,
          })
        }
        if (url.includes('/ack-report')) {
          reportCalls++
          if (reportCalls === 1) {
            return Promise.reject(new TypeError('Failed to fetch'))
          }
          return jsonResponse({
            post_id: POST_ANN,
            total_targets: 2,
            acknowledged_count: 2,
            pending_count: 0,
            exempt_count: 0,
            pending_users: [],
            next_cursor: null,
          })
        }
        return jsonResponse({})
      })

      const { wrapper } = await mountFeed()
      wrappers.push(wrapper)

      await wrapper.find('[data-feed-ack-report-toggle]').trigger('click')
      await flushPromises()

      expect(wrapper.find('[data-feed-ack-report-denied]').exists()).toBe(false)
      const errAlert = wrapper.find('[data-feed-ack-report-error]')
      expect(errAlert.exists()).toBe(true)
      await errAlert.find('button').trigger('click')
      await flushPromises()

      expect(reportCalls).toBe(2)
      expect(wrapper.find('[data-feed-ack-report-pending-empty]').text()).toContain('Все получатели ознакомились')

      // Standalone AckReport with denied=true fails closed with no retry button or leaked rows.
      const deniedWrapper = mount(AckReport, {
        props: {
          denied: true,
          error: 'Network error',
          report: {
            post_id: POST_ANN,
            total_targets: 10,
            acknowledged_count: 1,
            pending_count: 9,
            exempt_count: 0,
            pending_users: [{ user_id: 'secret-user' }],
          },
        },
        global: { plugins: [vaporInteropPlugin] },
      })
      wrappers.push(deniedWrapper)
      expect(deniedWrapper.find('[data-feed-ack-report-denied]').exists()).toBe(true)
      expect(deniedWrapper.find('[data-feed-ack-report-error]').exists()).toBe(false)
      expect(deniedWrapper.text()).not.toContain('secret-user')
    })

    it('handles acknowledge 409 already_acknowledged, retryable error, and 403 fail-closed', async () => {
      let mode: 'network' | 'conflict_already' | 'forbidden' | 'ok' = 'network'
      let ackCalls = 0
      fetchMock.mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
        const url = String(input)
        if (url.startsWith('/api/v1/feed/posts?')) {
          return jsonResponse({
            items: [
              {
                id: POST_ANN,
                kind: 'announcement',
                title: 'Политика ИБ',
                surface: 'company.feed',
                requires_ack: true,
                acknowledged_by_actor: false,
                ack_report: {
                  post_id: POST_ANN,
                  total_targets: 5,
                  acknowledged_count: 1,
                  pending_count: 4,
                  exempt_count: 0,
                  pending_users: [],
                  next_cursor: null,
                },
                subjects: [],
              },
            ],
            next_cursor: null,
          })
        }
        if (url.endsWith('/ack') && init?.method === 'POST') {
          ackCalls++
          if (mode === 'network') return Promise.reject(new TypeError('Offline'))
          if (mode === 'conflict_already') {
            return jsonResponse({ code: 'feed.already_acknowledged', detail: 'Уже подтверждено' }, 409)
          }
          if (mode === 'forbidden') {
            return jsonResponse({ detail: 'Нет прав' }, 403)
          }
          return jsonResponse({ ok: true })
        }
        if (url.includes('/ack-report')) {
          return jsonResponse({
            post_id: POST_ANN,
            total_targets: 5,
            acknowledged_count: 2,
            pending_count: 3,
            exempt_count: 0,
            pending_users: [],
            next_cursor: null,
          })
        }
        return jsonResponse({})
      })

      const { wrapper } = await mountFeed()
      wrappers.push(wrapper)

      await wrapper.find('[data-feed-ack-btn]').trigger('click')
      await flushPromises()
      expect(wrapper.find('[data-feed-ack-error]').exists()).toBe(true)

      mode = 'ok'
      await wrapper.find('[data-feed-ack-error] button').trigger('click')
      await flushPromises()
      expect(ackCalls).toBe(2)
      expect(wrapper.find('[data-feed-ack-confirmed-badge]').exists()).toBe(true)

      // Embedded stale ack_report was cleared after successful ack, so opening report refetches updated counts.
      await wrapper.find('[data-feed-ack-report-toggle]').trigger('click')
      await flushPromises()
      expect(wrapper.find('[data-feed-ack-done]').text()).toContain('2')

      // Test 403 fail-closed on a fresh mount.
      mode = 'forbidden'
      const forbiddenMount = await mountFeed()
      wrappers.push(forbiddenMount.wrapper)
      await forbiddenMount.wrapper.find('[data-feed-ack-btn]').trigger('click')
      await flushPromises()
      expect(forbiddenMount.wrapper.find('[data-feed-ack-error]').exists()).toBe(true)
      expect(forbiddenMount.wrapper.find('[data-feed-ack-error] button').exists()).toBe(false)
      expect(forbiddenMount.wrapper.find('[data-feed-ack-btn]').exists()).toBe(false)

      // Test 409 feed.already_acknowledged transitions to confirmed.
      mode = 'conflict_already'
      const conflictMount = await mountFeed()
      wrappers.push(conflictMount.wrapper)
      await conflictMount.wrapper.find('[data-feed-ack-btn]').trigger('click')
      await flushPromises()
      expect(conflictMount.wrapper.find('[data-feed-ack-confirmed-badge]').exists()).toBe(true)
    })
  })

  describe('Polls: voting, revote, closing, suppression, and errors', () => {
    it('hides counts when anonymous results are suppressed and keeps close button visible without options', () => {
      const post: FeedPostItem = {
        id: POST_POLL,
        kind: 'poll',
        title: 'Скрытые итоги',
        surface: 'company.feed',
        poll: {
          poll_id: POLL_ID,
          question: 'Скрытые итоги',
          state: 'open',
          is_anonymous: true,
          allow_multiple: false,
          allow_vote_change: false,
          can_close: true,
          results_suppressed: true,
          vote_count: null,
          options: null,
        },
      }
      const wrapper = mount(PostCard, {
        props: { post },
        global: { plugins: [vaporInteropPlugin] },
      })
      wrappers.push(wrapper)

      expect(wrapper.find('[data-feed-poll-suppressed]').exists()).toBe(true)
      expect(wrapper.find('[data-feed-poll-results]').exists()).toBe(false)
      expect(wrapper.find('[data-feed-poll-close-btn]').exists()).toBe(true)
    })

    it('enforces single vs multiple selection and shows numeric results with percentages', async () => {
      const post: FeedPostItem = {
        id: POST_POLL,
        kind: 'poll',
        title: 'Выбор времени',
        surface: 'company.feed',
        poll: {
          poll_id: POLL_ID,
          question: 'Выбор времени',
          state: 'open',
          is_anonymous: false,
          allow_multiple: true,
          allow_vote_change: true,
          has_voted: true,
          results_suppressed: false,
          vote_count: 3,
          options: [
            { option_id: OPT_1, label: 'Утро', votes: 3 },
            { option_id: OPT_2, label: 'День', votes: 1 },
            { option_id: OPT_3, label: 'Вечер', votes: 0 },
          ],
        },
      }
      const wrapper = mount(PostCard, {
        props: { post },
        global: { plugins: [vaporInteropPlugin] },
      })
      wrappers.push(wrapper)

      expect(wrapper.find('[data-feed-poll-vote-btn]').text()).toContain('Изменить голос')
      expect(wrapper.find('[data-feed-poll-total]').text()).toContain('3')
      expect(wrapper.find(`[data-feed-poll-result-option="${OPT_1}"] [data-feed-poll-result-count]`).text()).toBe('3 (75%)')
      expect(wrapper.find(`[data-feed-poll-result-option="${OPT_2}"] [data-feed-poll-result-count]`).text()).toBe('1 (25%)')

      const checkboxes = wrapper.findAll('input[type="checkbox"]')
      await checkboxes[0]!.setValue(true)
      await checkboxes[1]!.setValue(true)
      await wrapper.find('[data-feed-poll-vote-btn]').trigger('click')

      expect(wrapper.emitted('vote-poll')).toEqual([[{ pollId: POLL_ID, optionIds: [OPT_1, OPT_2] }]])
    })

    it('locks inputs when already voted and vote change is disabled', () => {
      const post: FeedPostItem = {
        id: POST_POLL,
        kind: 'poll',
        title: 'Один голос',
        surface: 'company.feed',
        poll: {
          poll_id: POLL_ID,
          question: 'Один голос',
          state: 'open',
          is_anonymous: false,
          allow_multiple: false,
          allow_vote_change: false,
          has_voted: true,
          options: [
            { option_id: OPT_1, label: 'Да', votes: 1 },
            { option_id: OPT_2, label: 'Нет', votes: 0 },
          ],
        },
      }
      const wrapper = mount(PostCard, {
        props: { post },
        global: { plugins: [vaporInteropPlugin] },
      })
      wrappers.push(wrapper)

      expect(wrapper.find('[data-feed-poll-locked]').exists()).toBe(true)
      const radio = wrapper.find('input[type="radio"]').element as HTMLInputElement
      expect(radio.disabled).toBe(true)
      const voteBtn = wrapper.find('[data-feed-poll-vote-btn]').element as HTMLButtonElement
      expect(voteBtn.disabled).toBe(true)
    })

    it('guards double-click on vote, retries transient error with same options, and handles 409 poll_closed & 403 fail-closed', async () => {
      let voteCalls = 0
      const voteBodies: unknown[] = []
      let closeCalls = 0
      const closeKeys: string[] = []
      let pollState: 'open' | 'closed' = 'open'
      let pollClosedAt: string | null = null
      let voteResponse: () => Promise<Response> = async () => jsonResponse({ detail: 'Temporary error' }, 500)
      let closeResponse: () => Promise<Response> = async () => Promise.reject(new TypeError('Network lost'))

      fetchMock.mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
        const url = String(input)
        if (url.startsWith('/api/v1/feed/posts?')) {
          return jsonResponse({
            items: [
              {
                id: POST_POLL,
                kind: 'poll',
                title: 'Опрос дня',
                surface: 'company.feed',
                poll: {
                  poll_id: POLL_ID,
                  question: 'Опрос дня',
                  state: pollState,
                  is_anonymous: false,
                  allow_multiple: false,
                  allow_vote_change: true,
                  can_close: pollState === 'open',
                  closed_at: pollClosedAt,
                  results_suppressed: false,
                  vote_count: 1,
                  options: [
                    { option_id: OPT_1, label: 'Вариант А', votes: 1 },
                    { option_id: OPT_2, label: 'Вариант Б', votes: 0 },
                  ],
                },
                subjects: [],
              },
            ],
            next_cursor: null,
          })
        }
        if (url.endsWith(`/polls/${POLL_ID}/vote`) && init?.method === 'POST') {
          voteCalls++
          voteBodies.push(JSON.parse(String(init.body)))
          return voteResponse()
        }
        if (url.endsWith(`/polls/${POLL_ID}/close`) && init?.method === 'POST') {
          closeCalls++
          const headers = init.headers as Record<string, string>
          closeKeys.push(headers['Idempotency-Key'] ?? '')
          return closeResponse()
        }
        return jsonResponse({})
      })

      const { wrapper } = await mountFeed()
      wrappers.push(wrapper)

      await wrapper.find(`input[value="${OPT_2}"]`).setValue(true)
      const votePending = deferred<Response>()
      voteResponse = () => votePending.promise
      await wrapper.find('[data-feed-poll-vote-btn]').trigger('click')
      await wrapper.find('[data-feed-poll-vote-btn]').trigger('click')
      expect(voteCalls).toBe(1)

      votePending.resolve(jsonResponse({ detail: 'Ошибка сервера' }, 500))
      await flushPromises()
      expect(wrapper.find('[data-feed-poll-error]').exists()).toBe(true)

      // Retry resends exact option_ids.
      voteResponse = async () => new Response(null, { status: 204 })
      await wrapper.find('[data-feed-poll-error] button').trigger('click')
      await flushPromises()
      expect(voteCalls).toBe(2)
      expect(voteBodies[1]).toEqual({ option_ids: [OPT_2] })

      // Close failure retains Idempotency-Key across retry.
      await wrapper.find('[data-feed-poll-close-btn]').trigger('click')
      await flushPromises()
      expect(closeCalls).toBe(1)
      expect(wrapper.find('[data-feed-poll-error]').exists()).toBe(true)

      closeResponse = async () => {
        pollState = 'closed'
        pollClosedAt = '2026-12-22T12:00:00Z'
        return jsonResponse({ state: 'closed', closed_at: pollClosedAt })
      }
      await wrapper.find('[data-feed-poll-error] button').trigger('click')
      await flushPromises()
      expect(closeCalls).toBe(2)
      expect(closeKeys[0]).toBeTruthy()
      expect(closeKeys[1]).toBe(closeKeys[0])
      expect(wrapper.find('[data-feed-poll-closed-note]').exists()).toBe(true)

      // Reset mock to open for subsequent isolated mounts.
      pollState = 'open'
      pollClosedAt = null

      // 409 poll_closed updates local state without retry button.
      voteResponse = async () => jsonResponse({ code: 'feed.poll_closed', detail: 'Опрос уже закрыт' }, 409)
      const conflictMount = await mountFeed()
      wrappers.push(conflictMount.wrapper)
      await conflictMount.wrapper.find(`input[value="${OPT_1}"]`).setValue(true)
      await conflictMount.wrapper.find('[data-feed-poll-vote-btn]').trigger('click')
      await flushPromises()
      expect(conflictMount.wrapper.find('[data-feed-poll-closed-note]').exists()).toBe(true)
      expect(conflictMount.wrapper.find('[data-feed-poll-error] button').exists()).toBe(false)

      // 403 on vote fails closed without retry button and hides poll form.
      voteResponse = async () => jsonResponse({ detail: 'Forbidden' }, 403)
      const forbiddenMount = await mountFeed()
      wrappers.push(forbiddenMount.wrapper)
      await forbiddenMount.wrapper.find(`input[value="${OPT_1}"]`).setValue(true)
      await forbiddenMount.wrapper.find('[data-feed-poll-vote-btn]').trigger('click')
      await flushPromises()
      expect(forbiddenMount.wrapper.find('[data-feed-poll-form]').exists()).toBe(false)
      expect(forbiddenMount.wrapper.find('[data-feed-poll-error] button').exists()).toBe(false)
    })

    it('validates duplicate poll options, past ack deadline, invalid subject UUID, and kind-specific submit label in PostComposer', async () => {
      const { wrapper } = await mountComposer()
      wrappers.push(wrapper)

      expect(wrapper.find('[data-feed-publish-btn]').text()).toBe('Опубликовать')

      await wrapper.find('[data-feed-kind-tab="announcement"]').trigger('click')
      expect(wrapper.find('[data-feed-publish-btn]').text()).toBe('Опубликовать объявление')

      await wrapper.find('[data-feed-composer-ack]').setValue(true)
      await setInputValue(wrapper, '[data-feed-composer-title]', 'Объявление')
      await setInputValue(wrapper, '[data-feed-composer-ack-deadline]', '2020-01-01T10:00')
      await wrapper.find('[data-feed-composer]').trigger('submit')
      await flushPromises()
      expect(wrapper.find('[data-feed-composer-error]').text()).toContain('будущем')

      await setInputValue(wrapper, '[data-feed-composer-subject-id]', 'not-a-uuid')
      await wrapper.find('[data-feed-composer-add-subject]').trigger('click')
      await nextTick()
      expect(wrapper.find('[data-feed-composer-error]').text()).toContain('UUID')

      await wrapper.find('[data-feed-kind-tab="poll"]').trigger('click')
      expect(wrapper.find('[data-feed-publish-btn]').text()).toBe('Создать опрос')
      await setInputValue(wrapper, '[data-feed-composer-title]', 'Лучший день?')
      await setInputValue(wrapper, '[data-feed-poll-option="0"]', 'Пятница')
      await setInputValue(wrapper, '[data-feed-poll-option="1"]', 'пятница')
      await wrapper.find('[data-feed-composer]').trigger('submit')
      await flushPromises()
      expect(wrapper.find('[data-feed-composer-error]').text()).toContain('повторяться')
      expect(fetchMock).not.toHaveBeenCalled()
    })
  })

  describe('Calendar event creation and navigation', () => {
    it('opens EventEditor in PostComposer, attaches saved event ID without losing draft, and navigates once with eventId', async () => {
      const { wrapper, router } = await mountFeed()
      wrappers.push(wrapper)
      const pushSpy = vi.spyOn(router, 'push')

      await wrapper.find('[data-feed-open-composer]').trigger('click')
      await flushPromises()

      await setInputValue(wrapper, '[data-feed-composer-title]', 'Анонс планирования')
      await setInputValue(wrapper, '[data-feed-composer-body]', 'Обсуждаем цели квартала')

      await wrapper.find('[data-feed-composer-event]').trigger('click')
      await flushPromises()

      const editor = wrapper.find('[data-mock-event-editor]')
      expect(editor.exists()).toBe(true)
      expect(editor.attributes('data-mock-title')).toBe('Анонс планирования')

      await wrapper.find('[data-mock-event-save]').trigger('click')
      await flushPromises()

      expect(wrapper.find('[data-mock-event-editor]').exists()).toBe(false)
      expect(wrapper.find('[data-feed-composer-event-saved]').text()).toContain(savedEventStub.title)

      // Composer draft is preserved after returning from EventEditor.
      const titleInput = wrapper.find('[data-feed-composer-title] input').element as HTMLInputElement
      expect(titleInput.value).toBe('Анонс планирования')

      await wrapper.find('[data-feed-composer-event-link]').trigger('click')
      await flushPromises()
      expect(pushSpy).toHaveBeenCalledTimes(1)
      expect(pushSpy).toHaveBeenCalledWith({
        path: '/work/calendar',
        query: { eventId: EVENT_ID, mode: 'view' },
      })
    })

    it('navigates accessible event subject to calendar even without route and blocks inaccessible event', async () => {
      fetchMock.mockImplementation(async () =>
        jsonResponse({
          items: [
            {
              id: POST_ANN,
              kind: 'post',
              title: 'Пост со встречей',
              surface: 'company.feed',
              subjects: [
                {
                  subject_company_id: COMPANY_A,
                  subject_type: 'event',
                  subject_id: EVENT_ID,
                  accessible: true,
                  title: 'Демо-день',
                },
                {
                  subject_company_id: COMPANY_A,
                  subject_type: 'event',
                  subject_id: '01950000-0000-7000-8000-00000000e999',
                  accessible: false,
                  title: 'Секретная встреча',
                },
              ],
            },
          ],
          next_cursor: null,
        }),
      )

      const { wrapper, router } = await mountFeed()
      wrappers.push(wrapper)
      const pushSpy = vi.spyOn(router, 'push')

      expect(wrapper.text()).not.toContain('Секретная встреча')
      expect(wrapper.find('[data-feed-subject-restricted]').exists()).toBe(true)

      const eventLink = wrapper.find(`[data-feed-subject-event-link="${EVENT_ID}"]`)
      expect(eventLink.exists()).toBe(true)
      expect(eventLink.text()).toContain('Событие в календаре: Демо-день')

      await eventLink.trigger('click')
      await flushPromises()
      expect(pushSpy).toHaveBeenCalledWith({
        path: '/work/calendar',
        query: { eventId: EVENT_ID, mode: 'view' },
      })
    })
  })
})
