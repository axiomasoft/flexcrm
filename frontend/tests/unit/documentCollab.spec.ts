import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { computed, defineComponent, h, nextTick, provide, reactive, ref, shallowRef, vaporInteropPlugin } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { Editor } from '@tiptap/vue-3'
import type { Node } from '@vaulter/vue'
import CommentPanel from '~/features/drive/CommentPanel.vue'
import AiPanel from '~/features/drive/AiPanel.vue'
import { useDocumentComments } from '~/features/drive/useDocumentComments'
import { useDocumentAi } from '~/features/drive/useDocumentAi'
import { documentContext, type RevisionState } from '~/features/drive/useDocumentSession'
import { useSessionStore } from '~/stores/session.store'

const mockNotify = vi.fn()
const mockApi = vi.fn()
const mockBuildPayload = vi.fn()
const mockResolveAnchor = vi.fn()
const mockYSyncGetState = vi.fn()

vi.mock('~/composables/useWorkspace', () => ({
  localDate: (value: string) => value,
  useWorkspace: () => {
    const session = useSessionStore()
    return {
      scope: computed(() => session.queryScope),
      notify: mockNotify,
      api: mockApi,
      name: (actorId: string) => actorId === 'actor-1' ? 'Анна' : actorId === 'actor-2' ? 'Борис' : actorId,
    }
  },
}))

vi.mock('@tiptap/y-tiptap', () => ({
  ySyncPluginKey: {
    getState: (...args: unknown[]) => mockYSyncGetState(...args),
  },
}))

vi.mock('@vaulter/editor-pro-vue', () => ({
  buildYjsRelativePayload: (...args: unknown[]) => mockBuildPayload(...args),
  resolveYjsRangeAnchor: (...args: unknown[]) => mockResolveAnchor(...args),
}))

const DOC_ID = '00000000-0000-4000-8000-000000000001'
const OTHER_DOC_ID = '00000000-0000-4000-8000-000000000002'
const DRIVE_ID = '00000000-0000-4000-8000-000000000010'
const FOLDER_ID = '00000000-0000-4000-8000-000000000050'

type CommentRow = {
  id: string
  node_id: string
  parent_id: string | null
  actor_id: string
  body: string
  version: number
  created_at: string
  resolved_at: string | null
  archived_at: string | null
  anchor: {
    generation: number
    source_position: number
    schema_version: number
    selector_kind: string
    selector_payload: {
      schema: number
      block_id: string
      start: { rel: string; assoc: number }
      end: { rel: string; assoc: number }
    }
    quote_text: string | null
  } | null
}

function makePayload(relStart = 's1', relEnd = 'e1') {
  return {
    schema: 1,
    block_id: 'default',
    start: { rel: relStart, assoc: 0 },
    end: { rel: relEnd, assoc: -1 },
  }
}

function makeCommentRow(overrides: Partial<CommentRow> = {}): CommentRow {
  return {
    id: 'c-1',
    node_id: DOC_ID,
    parent_id: null,
    actor_id: 'actor-1',
    body: 'Проверить сумму',
    version: 1,
    created_at: '2026-12-22T10:00:00.000Z',
    resolved_at: null,
    archived_at: null,
    anchor: {
      generation: 5,
      source_position: 3,
      schema_version: 2,
      selector_kind: 'yjs_relative',
      selector_payload: makePayload(),
      quote_text: 'Итого 1000 руб.',
    },
    ...overrides,
  }
}

function makeContextState(options: {
  commentAbility?: boolean
  mode?: 'head' | 'pin'
  version?: number
  collabEpoch?: number
} = {}) {
  const node = {
    id: DOC_ID,
    drive_id: DRIVE_ID,
    parent_id: FOLDER_ID,
    kind: 'document',
    name: 'Договор',
    etag: '"v3"',
    sequence: options.version ?? 3,
    updated_at: '2026-12-22T10:00:00.000Z',
    viewer: { starred: false },
    abilities: {
      view: true,
      edit: true,
      comment: options.commentAbility ?? true,
      download: true,
      create: false,
      move: false,
      copy: false,
      trash: false,
      manage: false,
      share: false,
      restore: false,
    },
    document: {
      type: 'vaulter/rich-text',
      schema_version: 2,
      collab_epoch: options.collabEpoch ?? 5,
    },
  } as unknown as Node
  const revision: RevisionState = {
    kind: 'document',
    nodeId: DOC_ID,
    type: 'vaulter/rich-text',
    mode: options.mode ?? 'head',
    version: options.version ?? 3,
    head: { revisionId: '00000000-0000-4000-8000-000000000088', version: options.version ?? 3, checkpointVersion: options.version ?? 3 },
    pin: null,
    capabilities: ['read', 'redact', 'review'],
  }
  return { node, revision }
}

function makeFakeEditor() {
  const dispatch = vi.fn()
  const run = vi.fn(() => true)
  const scrollIntoView = vi.fn(() => ({ run }))
  const setTextSelection = vi.fn(() => ({ scrollIntoView, run }))
  const doc = {
    content: { size: 100 },
    nodesBetween: (_from: number, _to: number, cb: (node: { isText: boolean; nodeSize: number }, pos: number) => void) => {
      cb({ isText: true, nodeSize: 20 }, 1)
    },
    textBetween: () => 'Итого 1000 руб.',
  }
  const editor = {
    isDestroyed: false,
    state: {
      doc,
      selection: { from: 1, to: 16 },
      tr: { setMeta: vi.fn(() => ({ type: 'meta' })) },
    },
    view: { dispatch },
    commands: { setTextSelection: vi.fn(() => true) },
    chain: vi.fn(() => ({ setTextSelection, scrollIntoView, run })),
  }
  return { editor: editor as unknown as Editor, dispatch, setTextSelection, scrollIntoView, run }
}

function httpError(status: number, message = `HTTP ${status}`) {
  return Object.assign(new Error(message), { status })
}

async function mountCommentsHarness(options: {
  jsonImpl: (path: string, init?: RequestInit) => Promise<unknown>
  writable?: boolean
  commentAbility?: boolean
  mode?: 'head' | 'pin'
  version?: number
  collabEpoch?: number
}) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.$patch({
    activeAccountId: 'acc-1',
    activeCompanyId: 'comp-1',
    activeRoleId: 'role-1',
  })
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  })
  const stop = new AbortController()
  const deniedSpy = vi.fn(() => {
    if (!stop.signal.aborted) stop.abort()
  })
  const currentState = ref(makeContextState({
    commentAbility: options.commentAbility,
    mode: options.mode,
    version: options.version,
    collabEpoch: options.collabEpoch,
  }))
  const writable = ref(options.writable ?? true)
  const refresh = vi.fn(async () => {})
  const revisionFailed = ref(false)
  const fake = makeFakeEditor()
  const editor = shallowRef<Editor | undefined>(fake.editor)

  const adapter = {
    signal: stop.signal,
    assertCurrent: vi.fn(),
    json: vi.fn(options.jsonImpl),
  } as unknown as ReturnType<typeof import('~/features/drive/driveAdapter').createDriveAdapter>

  let commentsApi!: ReturnType<typeof useDocumentComments>

  const Harness = defineComponent({
    setup() {
      provide(documentContext, {
        adapter,
        current: () => currentState.value,
        refresh,
        get revisionFailed() { return revisionFailed.value },
        denied: deniedSpy,
      })
      const Child = defineComponent({
        setup() {
          commentsApi = useDocumentComments(DOC_ID, editor, writable)
          const reactiveComments = reactive(commentsApi)
          return () => h(CommentPanel, { comments: reactiveComments, writable: writable.value })
        },
      })
      return () => h(Child)
    },
  })

  const Root = defineComponent({
    setup: () => () => h(NConfigProvider, null, {
      default: () => h(NMessageProvider, null, {
        default: () => h(Harness),
      }),
    }),
  })

  const wrapper = mount(Root, {
    global: {
      plugins: [pinia, [VueQueryPlugin, { queryClient }], vaporInteropPlugin],
    },
  })
  await flushPromises()
  await nextTick()
  await flushPromises()

  return {
    wrapper,
    comments: commentsApi,
    adapter,
    stop,
    deniedSpy,
    currentState,
    refresh,
    revisionFailed,
    writable,
    editor,
    fake,
    queryClient,
    session,
  }
}

describe('Document collaboration & review (UI-21)', () => {
  beforeEach(() => {
    mockNotify.mockReset()
    mockApi.mockReset()
    mockBuildPayload.mockReset()
    mockResolveAnchor.mockReset()
    mockYSyncGetState.mockReset()

    mockYSyncGetState.mockReturnValue({
      doc: {},
      type: {},
      binding: { mapping: {} },
    })
    mockBuildPayload.mockReturnValue(makePayload())
    mockResolveAnchor.mockReturnValue({ from: 1, to: 16 })
    Object.defineProperty(window, 'confirm', {
      configurable: true,
      writable: true,
      value: vi.fn(() => true),
    })
  })

  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('loads paginated comments, filters archived/foreign rows, groups replies and marks outdated threads', async () => {
    const jsonImpl = async (path: string) => {
      if (!path.includes('cursor=')) {
        return {
          data: [
            makeCommentRow({
              id: 'c-1',
              body: 'Старая правка',
              actor_id: 'actor-1',
              anchor: {
                generation: 5,
                source_position: 1,
                schema_version: 2,
                selector_kind: 'yjs_relative',
                selector_payload: makePayload('s1', 'e1'),
                quote_text: 'Старый фрагмент',
              },
            }),
            makeCommentRow({
              id: 'c-archived',
              archived_at: '2026-12-22T11:00:00.000Z',
              body: 'Архивный',
            }),
            makeCommentRow({
              id: 'c-foreign',
              node_id: OTHER_DOC_ID,
              body: 'Чужой документ',
            }),
          ],
          next_cursor: 'page-2',
        }
      }
      return {
        data: [
          makeCommentRow({
            id: 'c-reply-1',
            parent_id: 'c-1',
            actor_id: 'actor-2',
            body: 'Принято, поправил',
            anchor: null,
          }),
          makeCommentRow({
            id: 'c-2',
            body: 'Актуальное замечание',
            resolved_at: '2026-12-22T12:00:00.000Z',
            anchor: {
              generation: 4, // mismatched epoch -> detached
              source_position: 1,
              schema_version: 2,
              selector_kind: 'yjs_relative',
              selector_payload: makePayload('s2', 'e2'),
              quote_text: 'Удалённая цитата',
            },
          }),
        ],
        next_cursor: null,
      }
    }

    const { wrapper, comments } = await mountCommentsHarness({ jsonImpl, version: 3, collabEpoch: 5 })

    expect(comments.threads.value).toHaveLength(2)
    expect(comments.count.value).toBe(1)
    expect(wrapper.text()).toContain('Старая правка')
    expect(wrapper.text()).toContain('Принято, поправил')
    expect(wrapper.text()).toContain('Анна')
    expect(wrapper.text()).toContain('Борис')
    expect(wrapper.text()).toContain('требуется сверка (текущая 3)')
    expect(wrapper.text()).toContain('Обсуждение завершено')
    expect(wrapper.text()).toContain('Фрагмент удалён или недоступен')
    expect(wrapper.text()).toContain('Удалённая цитата')
    expect(wrapper.text()).not.toContain('Архивный')
    expect(wrapper.text()).not.toContain('Чужой документ')

    // Selecting detached thread must not crash or alter text selection.
    comments.select('c-2')
    expect(comments.active.value).toBe('c-2')

    wrapper.unmount()
  })

  it('creates an anchored comment with Idempotency-Key and clears draft on success', async () => {
    const rows: CommentRow[] = []
    const jsonImpl = async (path: string, init?: RequestInit) => {
      if (init?.method === 'POST') {
        const payload = JSON.parse(String(init.body))
        const created = makeCommentRow({
          id: 'c-new',
          body: payload.body,
          anchor: payload.anchor,
        })
        rows.push(created)
        return { data: created }
      }
      return { data: [...rows], next_cursor: null }
    }

    const { wrapper, comments, adapter } = await mountCommentsHarness({ jsonImpl })

    expect(comments.begin({ from: 1, to: 16 })).toBe(true)
    await nextTick()

    const textarea = wrapper.get('textarea[aria-label="Комментарий"]')
    await textarea.setValue('Уточнить срок оплаты')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    await nextTick()

    const postCall = (adapter.json as ReturnType<typeof vi.fn>).mock.calls.find(
      ([, init]) => init?.method === 'POST',
    )
    expect(postCall).toBeTruthy()
    expect(postCall![0]).toBe(`/api/v1/docs/${DOC_ID}/comments`)
    expect(postCall![1].headers['Idempotency-Key']).toBeTruthy()
    expect(JSON.parse(postCall![1].body)).toMatchObject({
      body: 'Уточнить срок оплаты',
      anchor: {
        generation: 5,
        source_position: 3,
        schema_version: 2,
        block_id: 'default',
        selector_kind: 'yjs_relative',
        quote_text: 'Итого 1000 руб.',
      },
    })
    expect(comments.draft.value).toBe('')
    expect(comments.anchor.value).toBeUndefined()
    expect(comments.active.value).toBe('c-new')
    expect(mockNotify).toHaveBeenCalledWith('drive')
    expect(wrapper.text()).toContain('Уточнить срок оплаты')

    wrapper.unmount()
  })

  it('resolves and reopens a comment thread using PUT resolution endpoint', async () => {
    let row = makeCommentRow({ id: 'c-1', version: 2, resolved_at: null })
    const jsonImpl = async (_path: string, init?: RequestInit) => {
      if (init?.method === 'PUT') {
        const body = JSON.parse(String(init.body))
        row = {
          ...row,
          version: row.version + 1,
          resolved_at: body.value ? '2026-12-22T12:00:00.000Z' : null,
        }
        return { data: row }
      }
      return { data: [row], next_cursor: null }
    }

    const { wrapper, comments, adapter } = await mountCommentsHarness({ jsonImpl })

    expect(comments.count.value).toBe(1)
    const resolveBtn = wrapper.findAll('button').find(b => b.text().includes('Завершить'))!
    await resolveBtn.trigger('click')
    await flushPromises()
    await nextTick()

    const putCall = (adapter.json as ReturnType<typeof vi.fn>).mock.calls.find(
      ([, init]) => init?.method === 'PUT',
    )
    expect(putCall![0]).toBe(`/api/v1/docs/${DOC_ID}/comments/c-1/resolution`)
    expect(JSON.parse(putCall![1].body)).toEqual({ version: 2, value: true })
    expect(comments.count.value).toBe(0)
    expect(wrapper.text()).toContain('Обсуждение завершено')

    const reopenBtn = wrapper.findAll('button').find(b => b.text().includes('Открыть снова'))!
    await reopenBtn.trigger('click')
    await flushPromises()
    await nextTick()
    expect(comments.count.value).toBe(1)

    wrapper.unmount()
  })

  it('refreshes the revision after 409 and requires an explicit rebind without losing the draft', async () => {
    const keys: string[] = []
    const posts: { body: string; anchor: CommentRow['anchor'] }[] = []
    let failNextPost = true
    const rows: CommentRow[] = [makeCommentRow({ id: 'c-existing', body: 'Существующий' })]
    const jsonImpl = async (_path: string, init?: RequestInit) => {
      if (init?.method === 'POST') {
        keys.push(init.headers && (init.headers as Record<string, string>)['Idempotency-Key'] || '')
        posts.push(JSON.parse(String(init.body)))
        if (failNextPost) {
          failNextPost = false
          throw httpError(409, 'Conflict')
        }
        const payload = JSON.parse(String(init.body))
        const created = makeCommentRow({ id: 'c-after-conflict', body: payload.body })
        rows.push(created)
        return { data: created }
      }
      return { data: [...rows], next_cursor: null }
    }

    const { wrapper, comments, refresh, currentState } = await mountCommentsHarness({ jsonImpl })
    refresh.mockImplementation(async () => {
      currentState.value = makeContextState({ version: 4 })
    })

    comments.begin({ from: 1, to: 16 })
    await nextTick()
    await wrapper.get('textarea[aria-label="Комментарий"]').setValue('Мой важный черновик')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    await nextTick()

    expect(comments.draft.value).toBe('Мой важный черновик')
    expect(comments.anchor.value).toBeTruthy()
    expect(comments.mutationError.value?.kind).toBe('conflict')
    expect(wrapper.text()).toContain('Документ изменён в другой сессии')
    expect(wrapper.text()).toContain('Черновик сохранён')

    expect(refresh).toHaveBeenCalledTimes(1)
    expect(wrapper.text()).toContain('текущая версия 4')
    expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeDefined()
    await wrapper.get('form').trigger('submit')
    expect(keys).toHaveLength(1)

    mockBuildPayload.mockReturnValue(makePayload('new-start', 'new-end'))
    await wrapper.findAll('button').find(b => b.text().includes('Привязать к выделению'))!.trigger('click')
    expect(window.confirm).not.toHaveBeenCalled()
    expect(comments.draft.value).toBe('Мой важный черновик')
    expect(comments.needsReview.value).toBe(false)
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    await nextTick()

    expect(keys).toHaveLength(2)
    expect(keys[0]).toBeTruthy()
    expect(keys[1]).toBeTruthy()
    expect(keys[0]).not.toBe(keys[1])
    expect(posts[0]?.anchor?.source_position).toBe(3)
    expect(posts[1]).toMatchObject({
      body: 'Мой важный черновик',
      anchor: { source_position: 4, selector_payload: makePayload('new-start', 'new-end') },
    })
    expect(comments.draft.value).toBe('')
    expect(comments.mutationError.value).toBeUndefined()

    wrapper.unmount()
  })

  it('warns before submit if the head advances and blocks stale keyboard sends', async () => {
    const { wrapper, comments, currentState, adapter } = await mountCommentsHarness({
      jsonImpl: async () => ({ data: [], next_cursor: null }),
    })
    comments.begin()
    comments.draft.value = 'Не потерять'
    currentState.value = makeContextState({ version: 4 })
    await nextTick()
    expect(wrapper.text()).toContain('Версия фрагмента 3, текущая версия 4')
    await wrapper.get('textarea').trigger('keydown', { key: 'Enter', ctrlKey: true })
    expect(adapter.json).toHaveBeenCalledTimes(1)
    expect(comments.begin()).toBe(true)
    expect(comments.anchor.value?.version).toBe(4)
    expect(comments.draft.value).toBe('Не потерять')
    wrapper.unmount()
  })

  it('keeps the draft blocked if the revision refresh after 409 fails', async () => {
    const { wrapper, comments, refresh, revisionFailed } = await mountCommentsHarness({
      jsonImpl: async (_, init) => {
        if (init?.method === 'POST') throw httpError(409)
        return { data: [], next_cursor: null }
      },
    })
    refresh.mockImplementation(async () => { revisionFailed.value = true })
    comments.begin()
    comments.draft.value = 'Текст'
    await comments.send()
    expect(comments.begin()).toBe(false)
    expect(comments.draft.value).toBe('Текст')
    expect(comments.needsReview.value).toBe(true)
    wrapper.unmount()
  })

  it('handles 409 conflict on resolve by refetching the latest thread version', async () => {
    let serverRow = makeCommentRow({ id: 'c-1', version: 1, resolved_at: null })
    let putAttempts = 0
    const jsonImpl = async (_path: string, init?: RequestInit) => {
      if (init?.method === 'PUT') {
        putAttempts += 1
        if (putAttempts === 1) {
          // Simulate another session resolving concurrently.
          serverRow = { ...serverRow, version: 2, resolved_at: '2026-12-22T12:00:00.000Z' }
          throw httpError(409, 'Version conflict')
        }
        const body = JSON.parse(String(init.body))
        expect(body).toEqual({ version: 2, value: false })
        serverRow = { ...serverRow, version: 3, resolved_at: null }
        return { data: serverRow }
      }
      return { data: [serverRow], next_cursor: null }
    }

    const { wrapper, comments } = await mountCommentsHarness({ jsonImpl })

    const resolveBtn = wrapper.findAll('button').find(b => b.text().includes('Завершить'))!
    await resolveBtn.trigger('click')
    await flushPromises()
    await nextTick()

    expect(comments.mutationError.value?.kind).toBe('conflict')
    expect(wrapper.text()).toContain('Комментарий изменён в другой сессии')
    expect(comments.threads.value[0]?.version).toBe(2)
    expect(comments.threads.value[0]?.resolved).toBe(true)

    const reopenBtn = wrapper.findAll('button').find(b => b.text().includes('Открыть снова'))!
    await reopenBtn.trigger('click')
    await flushPromises()
    await nextTick()

    expect(comments.threads.value[0]?.version).toBe(3)
    expect(comments.threads.value[0]?.resolved).toBe(false)

    wrapper.unmount()
  })

  it('preserves draft and reuses Idempotency-Key on transient 503 mutation error with local retry', async () => {
    const keys: string[] = []
    let failPost = true
    const rows: CommentRow[] = [makeCommentRow({ id: 'c-1', body: 'Первая ветка' })]
    const jsonImpl = async (_path: string, init?: RequestInit) => {
      if (init?.method === 'POST') {
        keys.push((init.headers as Record<string, string>)['Idempotency-Key']!)
        if (failPost) {
          failPost = false
          throw httpError(503, 'Service unavailable')
        }
        const payload = JSON.parse(String(init.body))
        const created = makeCommentRow({ id: 'c-retried', body: payload.body })
        rows.push(created)
        return { data: created }
      }
      return { data: [...rows], next_cursor: null }
    }

    const { wrapper, comments } = await mountCommentsHarness({ jsonImpl })

    comments.begin({ from: 1, to: 16 })
    await nextTick()
    await wrapper.get('textarea[aria-label="Комментарий"]').setValue('Черновик при 503')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    await nextTick()

    // Existing thread stays visible; draft and anchor are preserved; retry button shown.
    expect(wrapper.text()).toContain('Первая ветка')
    expect(comments.draft.value).toBe('Черновик при 503')
    expect(comments.anchor.value).toBeTruthy()
    expect(comments.mutationError.value).toMatchObject({ kind: 'transient', retryable: true })

    const retryBtn = wrapper.find('.mutation-alert')!.findAll('button').find(b => b.text().includes('Повторить'))!
    await retryBtn.trigger('click')
    await flushPromises()
    await nextTick()

    expect(keys).toHaveLength(2)
    expect(keys[0]).toBe(keys[1])
    expect(comments.draft.value).toBe('')
    expect(comments.mutationError.value).toBeUndefined()
    expect(wrapper.text()).toContain('Черновик при 503')

    wrapper.unmount()
  })

  it('retries the edited draft with a new key and preserves edits made while the request is pending', async () => {
    const posts: RequestInit[] = []
    let finish!: () => void
    const { wrapper, comments } = await mountCommentsHarness({
      jsonImpl: async (_, init) => {
        if (init?.method !== 'POST') return { data: [], next_cursor: null }
        posts.push(init)
        if (posts.length === 1) throw httpError(503)
        await new Promise<void>(resolve => { finish = resolve })
        return { data: makeCommentRow() }
      },
    })
    comments.begin()
    comments.draft.value = 'draft A'
    await comments.send()
    await wrapper.get('textarea').setValue('draft B')
    await wrapper.get('.mutation-alert button').trigger('click')
    expect(posts.map(post => JSON.parse(String(post.body)).body)).toEqual(['draft A', 'draft B'])
    const keys = posts.map(post => new Headers(post.headers).get('Idempotency-Key'))
    expect(keys[1]).toBeTruthy()
    expect(keys[1]).not.toBe(keys[0])
    comments.draft.value = 'draft C'
    finish()
    await flushPromises()
    expect(comments.draft.value).toBe('draft C')
    expect(comments.anchor.value).toBeDefined()
    wrapper.unmount()
  })

  it('scopes identical resolution attempts to the thread, retaining the key for a retry', async () => {
    const keys: (string | null)[] = []
    const { wrapper, comments } = await mountCommentsHarness({
      jsonImpl: async (_, init) => {
        if (init?.method !== 'PUT')
          return { data: [makeCommentRow(), makeCommentRow({ id: 'c-2' })], next_cursor: null }
        keys.push(new Headers(init.headers).get('Idempotency-Key'))
        throw httpError(503)
      },
    })
    await comments.toggle(comments.threads.value[0]!)
    await comments.retryMutation()
    await comments.toggle(comments.threads.value[1]!)
    await comments.toggle(comments.threads.value[0]!)
    expect(keys).toHaveLength(4)
    expect(keys[0]).toBeTruthy()
    expect(keys[1]).toBe(keys[0])
    expect(keys[2]).not.toBe(keys[0])
    expect(keys[3]).toBe(keys[0])
    wrapper.unmount()
  })

  it('shows local retry for transient GET error while preserving active comment draft', async () => {
    let failGet = true
    const jsonImpl = async () => {
      if (failGet) {
        failGet = false
        throw httpError(503, 'Temporary outage')
      }
      return { data: [makeCommentRow({ id: 'c-recovered', body: 'Загружено после повтора' })], next_cursor: null }
    }

    const { wrapper, comments } = await mountCommentsHarness({ jsonImpl })

    expect(comments.failed.value).toBe(true)
    expect(comments.denied.value).toBe(false)
    expect(comments.threads.value).toHaveLength(0)

    comments.begin({ from: 1, to: 16 })
    await nextTick()
    await wrapper.get('textarea[aria-label="Комментарий"]').setValue('Не потерять при сбое GET')

    const alert = wrapper.get('[role="alert"]')
    expect(alert.text()).toContain('Не удалось загрузить обсуждения.')
    const retryBtn = alert.findAll('button').find(b => b.text().includes('Повторить'))!
    await retryBtn.trigger('click')
    await flushPromises()
    await nextTick()

    expect(comments.failed.value).toBe(false)
    expect(comments.draft.value).toBe('Не потерять при сбое GET')
    expect(wrapper.text()).toContain('Загружено после повтора')

    wrapper.unmount()
  })

  it('fails closed on 403 GET error: clears comments, ranges, draft, cache and offers no retry', async () => {
    let deny = false
    const jsonImpl = async () => {
      if (deny) throw httpError(403, 'Forbidden')
      return { data: [makeCommentRow({ id: 'c-secret', body: 'Секретное обсуждение' })], next_cursor: null }
    }

    const { wrapper, comments, deniedSpy, queryClient, session } = await mountCommentsHarness({ jsonImpl })

    expect(wrapper.text()).toContain('Секретное обсуждение')
    comments.begin({ from: 1, to: 16 })
    await nextTick()
    comments.draft.value = 'Секретный черновик'
    expect(comments.ranges.value).toHaveLength(1)

    deny = true
    await comments.retry()
    await flushPromises()
    await nextTick()

    expect(comments.denied.value).toBe(true)
    expect(comments.threads.value).toHaveLength(0)
    expect(comments.ranges.value).toHaveLength(0)
    expect(comments.draft.value).toBe('')
    expect(comments.anchor.value).toBeUndefined()
    expect(comments.active.value).toBe('')
    expect(deniedSpy).toHaveBeenCalledTimes(1)
    expect(queryClient.getQueryData([...session.queryScope, 'drive', 'comments', DOC_ID])).toBeUndefined()
    expect(wrapper.text()).not.toContain('Секретное обсуждение')
    expect(wrapper.text()).not.toContain('Повторить')
    expect(wrapper.find('form').exists()).toBe(false)
    expect(wrapper.get('[role="alert"]').text()).toContain('Обсуждения недоступны.')

    wrapper.unmount()
  })

  it('fails closed on 403 mutation error without refetching comments', async () => {
    let getCalls = 0
    const jsonImpl = async (_path: string, init?: RequestInit) => {
      if (init?.method === 'POST') throw httpError(403, 'Forbidden')
      getCalls += 1
      return { data: [makeCommentRow({ id: 'c-1', body: 'Открытая ветка' })], next_cursor: null }
    }

    const { wrapper, comments, deniedSpy } = await mountCommentsHarness({ jsonImpl })
    const initialGetCalls = getCalls

    comments.begin({ from: 1, to: 16 })
    await nextTick()
    await wrapper.get('textarea[aria-label="Комментарий"]').setValue('Попытка без прав')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    await nextTick()

    expect(comments.denied.value).toBe(true)
    expect(comments.draft.value).toBe('')
    expect(comments.anchor.value).toBeUndefined()
    expect(comments.threads.value).toHaveLength(0)
    expect(comments.ranges.value).toHaveLength(0)
    expect(deniedSpy).toHaveBeenCalledTimes(1)
    expect(getCalls).toBe(initialGetCalls)
    expect(wrapper.text()).not.toContain('Открытая ветка')

    wrapper.unmount()
  })

  it('clears draft and hides comment controls when comment ability is revoked while keeping threads readable', async () => {
    const jsonImpl = async () => ({ data: [makeCommentRow({ id: 'c-1', body: 'Видимое замечание' })], next_cursor: null })
    const { wrapper, comments, currentState } = await mountCommentsHarness({ jsonImpl, commentAbility: true })

    comments.begin({ from: 1, to: 16 })
    await nextTick()
    comments.draft.value = 'Черновик до отзыва права'

    currentState.value = makeContextState({ commentAbility: false })
    await nextTick()

    expect(comments.permitted.value).toBe(false)
    expect(comments.draft.value).toBe('')
    expect(comments.anchor.value).toBeUndefined()
    expect(wrapper.find('form').exists()).toBe(false)
    expect(wrapper.findAll('button').some(b => b.text().includes('Завершить'))).toBe(false)
    expect(wrapper.text()).toContain('Видимое замечание')

    wrapper.unmount()
  })

  it('keeps draft and warns if anchored text becomes unavailable before send', async () => {
    const jsonImpl = async () => ({ data: [], next_cursor: null })
    const { wrapper, comments, adapter } = await mountCommentsHarness({ jsonImpl })

    comments.begin({ from: 1, to: 16 })
    await nextTick()
    await wrapper.get('textarea[aria-label="Комментарий"]').setValue('Сохранить текст')

    mockResolveAnchor.mockReturnValue({ from: null, to: null })
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    await nextTick()

    expect(comments.draft.value).toBe('Сохранить текст')
    expect(comments.mutationError.value?.kind).toBe('conflict')
    expect(wrapper.text()).toContain('Фрагмент недоступен. Выберите текст заново.')
    expect((adapter.json as ReturnType<typeof vi.fn>).mock.calls.some(([, init]) => init?.method === 'POST')).toBe(false)

    wrapper.unmount()
  })

  it('does not send AI prompt when document is read-only and discards proposal without modifying document', async () => {
    const writable = ref(false)
    const aiReject = vi.fn(() => true)
    const aiAccept = vi.fn(() => true)
    const aiAbort = vi.fn(() => true)
    const aiTextPrompt = vi.fn(() => true)
    const fakeDoc = { id: 'doc-v1' }
    const fakeEditor = shallowRef<Editor | undefined>({
      state: { doc: fakeDoc, selection: { from: 0, to: 10 } },
      commands: { aiTextPrompt, aiAbort, aiReject },
      chain: () => ({
        focus: () => ({
          aiAccept: () => ({ run: aiAccept }),
          aiReject: () => ({ insertContentAt: () => ({ run: aiReject }) }),
        }),
      }),
    } as unknown as Editor)

    let aiApi!: ReturnType<typeof useDocumentAi>
    const Root = defineComponent({
      setup() {
        aiApi = useDocumentAi(DOC_ID, fakeEditor, writable)
        const chat = reactive(aiApi.state)
        return () => h(NConfigProvider, null, {
          default: () => h(NMessageProvider, null, {
            default: () => h(AiPanel, { chat }),
          }),
        })
      },
    })
    const wrapper = mount(Root, { global: { plugins: [vaporInteropPlugin] } })
    await nextTick()

    aiApi.state.prompt.value = 'Перепиши абзац'
    aiApi.state.ask()
    expect(aiTextPrompt).not.toHaveBeenCalled()
    expect(mockApi).not.toHaveBeenCalled()

    // Simulate proposal while writable, then discarding and losing write access.
    writable.value = true
    aiApi.state.proposal.value = { id: DOC_ID, provider: 'local', tool: 'insert_text', text: 'Предложенный текст' }
    await nextTick()
    expect(wrapper.text()).toContain('Отмена')

    aiApi.state.discard()
    expect(aiReject).toHaveBeenCalledTimes(1)
    expect(aiAccept).not.toHaveBeenCalled()
    expect(aiApi.state.proposal.value).toBeUndefined()

    aiApi.state.proposal.value = { id: DOC_ID, provider: 'local', tool: 'insert_text', text: 'Ещё предложение' }
    writable.value = false
    await nextTick()
    expect(aiApi.state.proposal.value).toBeUndefined()

    wrapper.unmount()
  })
})
