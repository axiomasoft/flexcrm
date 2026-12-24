import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { computed, defineComponent, h, nextTick, provide, reactive, ref, shallowRef, vaporInteropPlugin } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { Editor } from '@tiptap/vue-3'
import type { Node } from '@vaulter/vue'
import {
  CARD_GAP,
  MAX_SHIFT,
  findMatchingRanges,
  formatDiscussionsLabel,
  formatGroupCounter,
  formatRepliesLabel,
  layoutMarginComments,
} from '~/features/drive/commentLayout'
import CommentPanel from '~/features/drive/CommentPanel.vue'
import AiPanel from '~/features/drive/AiPanel.vue'
import { useDocumentComments } from '~/features/drive/useDocumentComments'
import { AI_MAX_PROMPT_LENGTH, useDocumentAi } from '~/features/drive/useDocumentAi'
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
      name: (actorId: string) =>
        actorId === 'actor-1' ? 'Анна' : actorId === 'actor-2' ? 'Борис' : actorId,
    }
  },
}))

vi.mock('@tiptap/y-tiptap', async importOriginal => ({
  ...await importOriginal<typeof import('@tiptap/y-tiptap')>(),
  ySyncPluginKey: {
    getState: (...args: unknown[]) => mockYSyncGetState(...args),
  },
}))

vi.mock('@vaulter/editor-pro-vue', () => ({
  buildYjsRelativePayload: (...args: unknown[]) => mockBuildPayload(...args),
  resolveYjsRangeAnchor: (...args: unknown[]) => mockResolveAnchor(...args),
}))

const DOC_ID = '00000000-0000-4000-8000-000000000001'
const DRIVE_ID = '00000000-0000-4000-8000-000000000010'
const FOLDER_ID = '00000000-0000-4000-8000-000000000050'

function makePayload(relStart = 's1', relEnd = 'e1') {
  return {
    schema: 1,
    block_id: 'default',
    start: { rel: relStart, assoc: 0 },
    end: { rel: relEnd, assoc: -1 },
  }
}

function makeCommentRow(overrides: Record<string, unknown> = {}) {
  return {
    id: 'c-1',
    node_id: DOC_ID,
    parent_id: null,
    actor_id: 'actor-1',
    body: 'Проверить формулировку',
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
      quote_text: 'Оплата поступит в пятницу',
    },
    ...overrides,
  }
}

function makeContextState(version = 3, collabEpoch = 5) {
  const node = {
    id: DOC_ID,
    drive_id: DRIVE_ID,
    parent_id: FOLDER_ID,
    kind: 'document',
    name: 'Договор',
    etag: '"v3"',
    sequence: version,
    updated_at: '2026-12-22T10:00:00.000Z',
    viewer: { starred: false },
    abilities: {
      view: true,
      edit: true,
      comment: true,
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
      collab_epoch: collabEpoch,
    },
  } as unknown as Node
  const revision: RevisionState = {
    kind: 'document',
    nodeId: DOC_ID,
    type: 'vaulter/rich-text',
    mode: 'head',
    version,
    head: { revisionId: '00000000-0000-4000-8000-000000000088', version, checkpointVersion: version },
    pin: null,
    capabilities: ['read', 'redact', 'review'],
  }
  return { node, revision }
}

function makeFakeEditor(selection = { from: 1, to: 16 }, text = 'Оплата поступит в пятницу') {
  const dispatch = vi.fn()
  const run = vi.fn(() => true)
  const scrollIntoView = vi.fn(() => ({ run }))
  const setTextSelection = vi.fn(() => ({ scrollIntoView, run }))
  const doc = {
    content: { size: 500 },
    nodesBetween: (_from: number, _to: number, cb: (node: { isText: boolean; nodeSize: number }, pos: number) => void) => {
      cb({ isText: true, nodeSize: text.length }, 1)
    },
    textBetween: (from: number, to: number) => text.slice(Math.max(0, from - 1), Math.max(0, to - 1)),
  }
  const editor = {
    isDestroyed: false,
    state: {
      doc,
      selection,
      tr: { setMeta: vi.fn(() => ({ type: 'meta' })) },
    },
    view: { dispatch },
    commands: {
      setTextSelection: vi.fn((next: { from: number; to: number }) => {
        editor.state.selection = next
        return true
      }),
      aiTextPrompt: vi.fn(() => true),
      aiAbort: vi.fn(() => true),
      aiReject: vi.fn(() => true),
    },
    chain: vi.fn(() => ({
      setTextSelection,
      scrollIntoView,
      run,
      focus: () => ({
        aiAccept: () => ({ run }),
        aiReject: () => ({ insertContentAt: () => ({ run }) }),
      }),
    })),
  }
  return { editor: editor as unknown as Editor, doc, dispatch, setTextSelection, scrollIntoView, run }
}

describe('UI-70 · commentLayout', () => {
  it('formats Russian discussion, reply and group counters accurately', () => {
    expect(formatDiscussionsLabel(1)).toBe('1 обсуждение')
    expect(formatDiscussionsLabel(3)).toBe('3 обсуждения')
    expect(formatDiscussionsLabel(10)).toBe('10 обсуждений')
    expect(formatDiscussionsLabel(11)).toBe('11 обсуждений')
    expect(formatDiscussionsLabel(21)).toBe('21 обсуждение')

    expect(formatRepliesLabel(1)).toBe('1 ответ')
    expect(formatRepliesLabel(4)).toBe('4 ответа')
    expect(formatRepliesLabel(10)).toBe('10 ответов')

    expect(formatGroupCounter(6, 10)).toBe('7 из 10')
  })

  it('keeps distant cards at exact first-line heights and shifts close neighbors within MAX_SHIFT', () => {
    const distant = layoutMarginComments([
      { id: 'a', from: 1, top: 40, createdAt: '2026-12-22T09:00:00Z', height: 100 },
      { id: 'b', from: 50, top: 420, createdAt: '2026-12-22T09:01:00Z', height: 100 },
    ])
    expect(distant).toEqual([
      { kind: 'thread', key: 'thread-a', top: 40, threadId: 'a' },
      { kind: 'thread', key: 'thread-b', top: 420, threadId: 'b' },
    ])

    // Slightly overlapping neighbors: shift second by CARD_GAP within MAX_SHIFT.
    const close = layoutMarginComments([
      { id: 'a', from: 1, top: 100, createdAt: '2026-12-22T09:00:00Z', height: 100 },
      { id: 'b', from: 20, top: 170, createdAt: '2026-12-22T09:01:00Z', height: 100 },
    ])
    expect(close).toHaveLength(2)
    expect(close[0]!.top).toBe(100)
    expect(close[1]!.top).toBe(100 + 100 + CARD_GAP)
    expect(close[1]!.top - 170).toBeLessThanOrEqual(MAX_SHIFT)
  })

  it('groups 10 discussions on one line into a single compact slot and pins the 7th when active', () => {
    // "Оплата поступит в пятницу": 3 on Оплата, 2 on поступит, 4 on пятницу, 1 on whole sentence
    const items = Array.from({ length: 10 }, (_, idx) => ({
      id: `t-${idx + 1}`,
      from: idx < 3 ? 1 : idx < 5 ? 8 : idx < 9 ? 19 : 1,
      top: 120 + (idx % 3),
      createdAt: `2026-12-22T10:${String(idx).padStart(2, '0')}:00Z`,
    }))

    const collapsed = layoutMarginComments(items)
    expect(collapsed).toHaveLength(1)
    expect(collapsed[0]).toMatchObject({
      kind: 'group',
      top: 120,
      label: '10 обсуждений',
    })
    if (collapsed[0]?.kind === 'group') {
      expect(collapsed[0].threadIds).toHaveLength(10)
    }

    // Activating the 7th thread keeps that card anchored at line 120 with group navigation.
    const expanded = layoutMarginComments(items, { activeId: 't-7' })
    expect(expanded).toHaveLength(1)
    expect(expanded[0]).toMatchObject({
      kind: 'thread',
      top: 120,
      threadId: 't-7',
      totalInGroup: 10,
    })
    if (expanded[0]?.kind === 'thread') {
      const counter = formatGroupCounter(expanded[0].indexInGroup!, expanded[0].totalInGroup!)
      expect(expanded[0].groupIds).toContain('t-7')
      expect(counter).toMatch(/^\d+ из 10$/)
    }
  })

  it('C10-01 keeps the entire group clear of a measured draft even beyond MAX_SHIFT', () => {
    const items = Array.from({ length: 10 }, (_, i) => ({
      id: String(i), from: 1, top: 120, createdAt: '',
    }))
    for (const draftHeight of [175, 260]) {
      const slots = layoutMarginComments(items, { draftTop: 120, draftHeight })
      expect(slots).toHaveLength(1)
      expect(slots[0]).toMatchObject({ kind: 'group', top: 120 + draftHeight + CARD_GAP })
    }
  })

  it('C10-01 propagates backward shifts before the pinned card', () => {
    const items = [100, 212, 288].map((top, i) => ({
      id: String(i), from: i, top, height: 100, createdAt: '',
    }))
    const slots = layoutMarginComments(items, { activeId: '2' })
    expect(slots.map((slot) => slot.top)).toEqual([64, 176, 288])
  })

  it('regroups ranges accurately when a word wraps to the next visual line', () => {
    const items = [
      { id: 'pay-1', from: 1, top: 100, createdAt: '2026-12-22T10:00:00Z' },
      { id: 'pay-2', from: 1, top: 100, createdAt: '2026-12-22T10:01:00Z' },
      { id: 'fri-1', from: 19, top: 260, createdAt: '2026-12-22T10:02:00Z' },
    ]
    const slots = layoutMarginComments(items)
    expect(slots).toHaveLength(2)
    expect(slots[0]).toMatchObject({ kind: 'group', top: 100, label: '2 обсуждения' })
    expect(slots[1]).toMatchObject({ kind: 'thread', top: 260, threadId: 'fri-1' })
  })

  it('findMatchingRanges returns exact overlap counts per word and excludes resolved unless active', () => {
    // "Оплата поступит в пятницу"
    //  1..7   8..16   17..18 19..26
    const ranges = [
      { commentId: 'o1', from: 1, to: 7, resolved: false },
      { commentId: 'o2', from: 1, to: 7, resolved: false },
      { commentId: 'o3', from: 1, to: 7, resolved: false },
      { commentId: 'p1', from: 8, to: 16, resolved: false },
      { commentId: 'p2', from: 8, to: 16, resolved: false },
      { commentId: 'f1', from: 19, to: 26, resolved: false },
      { commentId: 'f2', from: 19, to: 26, resolved: false },
      { commentId: 'f3', from: 19, to: 26, resolved: false },
      { commentId: 'f4', from: 19, to: 26, resolved: false },
      { commentId: 'all', from: 1, to: 26, resolved: false },
      { commentId: 'done', from: 1, to: 7, resolved: true },
    ]

    expect(findMatchingRanges(ranges, 2)).toHaveLength(4) // 3 Оплата + 1 sentence
    expect(findMatchingRanges(ranges, 10)).toHaveLength(3) // 2 поступит + 1 sentence
    expect(findMatchingRanges(ranges, 20)).toHaveLength(5) // 4 пятницу + 1 sentence
    expect(findMatchingRanges(ranges, 17)).toHaveLength(1) // space/в -> sentence only
    expect(findMatchingRanges(ranges, 2, 'done')).toHaveLength(5) // active resolved included
    expect(findMatchingRanges(ranges, 26)).toHaveLength(0) // half-open [from, to)
  })
})

describe('UI-70 · comments overview, filters, search and keyboard step navigation', () => {
  beforeEach(() => {
    mockNotify.mockReset()
    mockBuildPayload.mockReturnValue(makePayload())
    mockYSyncGetState.mockReturnValue({ doc: {}, type: {}, binding: { mapping: {} } })
    mockResolveAnchor.mockImplementation((_doc, _type, payload: { start: { rel: string } }) => {
      if (payload.start.rel === 'collapsed') return { from: 5, to: 5 }
      if (payload.start.rel === 'r2') return { from: 10, to: 20 }
      return { from: 1, to: 7 }
    })
  })

  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('filters by status, searches quote/body/reply/author, treats collapsed anchor as detached, and steps through groups', async () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    const session = useSessionStore()
    session.$patch({ activeAccountId: 'acc-1', activeCompanyId: 'comp-1', activeRoleId: 'role-1' })
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    const stop = new AbortController()
    const currentState = ref(makeContextState())
    const writable = ref(true)
    const fake = makeFakeEditor()
    const editor = shallowRef<Editor | undefined>(fake.editor)

    const rows = [
      makeCommentRow({
        id: 't-open-1',
        actor_id: 'actor-1',
        body: 'Уточнить сумму оплаты',
        anchor: {
          generation: 5,
          source_position: 3,
          schema_version: 2,
          selector_kind: 'yjs_relative',
          selector_payload: makePayload('r1', 'e1'),
          quote_text: 'Оплата',
        },
      }),
      makeCommentRow({
        id: 't-reply-1',
        parent_id: 't-open-1',
        actor_id: 'actor-2',
        body: 'Подтвердил бухгалтер',
        anchor: null,
      }),
      makeCommentRow({
        id: 't-open-2',
        actor_id: 'actor-2',
        body: 'Срок поставки',
        anchor: {
          generation: 5,
          source_position: 3,
          schema_version: 2,
          selector_kind: 'yjs_relative',
          selector_payload: makePayload('r2', 'e2'),
          quote_text: 'поступит',
        },
      }),
      makeCommentRow({
        id: 't-resolved',
        actor_id: 'actor-1',
        body: 'Исправлено',
        resolved_at: '2026-12-22T11:00:00.000Z',
        anchor: {
          generation: 5,
          source_position: 3,
          schema_version: 2,
          selector_kind: 'yjs_relative',
          selector_payload: makePayload('r1', 'e1'),
          quote_text: 'Оплата',
        },
      }),
      makeCommentRow({
        id: 't-detached',
        actor_id: 'actor-1',
        body: 'Якорь схлопнулся',
        anchor: {
          generation: 5,
          source_position: 3,
          schema_version: 2,
          selector_kind: 'yjs_relative',
          selector_payload: makePayload('collapsed', 'collapsed'),
          quote_text: 'Удалённая строка',
        },
      }),
    ]

    const adapter = {
      historyEdits: async () => ({
        fromRevisionId: '0',
        toRevisionId: '1',
        completeness: 'complete' as const,
        reason: null,
        items: [{
          revisionId: '1',
          revisionNumber: 2,
          actor: 'actor-2',
          at: '2026-12-22T10:00:00Z',
          aiAssisted: false,
          blockId: 'blk-1',
          ranges: [{ path: [0, 0], unit: 'text', offset: 2, insert: 11, remove: 0, format: 0, block_id: 'blk-1' }],
        }],
      }),
      markRevisionSeen: async () => ({}),
      signal: stop.signal,
      assertCurrent: vi.fn(),
      json: vi.fn(async () => ({ data: rows, next_cursor: null })),
    } as unknown as ReturnType<typeof import('~/features/drive/driveAdapter').createDriveAdapter>

    let commentsApi!: ReturnType<typeof useDocumentComments>
    const Root = defineComponent({
      setup() {
        provide(documentContext, {
          adapter,
          current: () => currentState.value,
          refresh: async () => {},
          get revisionFailed() {
            return false
          },
          denied: () => stop.abort(),
        })
        const Child = defineComponent({
          setup() {
            commentsApi = useDocumentComments(DOC_ID, editor, writable)
            const rc = reactive(commentsApi)
            return () => h(CommentPanel, { comments: rc })
          },
        })
        return () =>
          h(NConfigProvider, null, {
            default: () => h(NMessageProvider, null, { default: () => h(Child) }),
          })
      },
    })

    const wrapper = mount(Root, {
      global: { plugins: [pinia, [VueQueryPlugin, { queryClient }], vaporInteropPlugin] },
    })
    await flushPromises()
    await nextTick()
    await flushPromises()

    // Collapsed range [5, 5] must be treated as detached.
    expect(commentsApi.detachedThreads.value.map((t) => t.id)).toEqual(['t-detached'])
    expect(commentsApi.openThreads.value.map((t) => t.id)).toEqual(['t-open-1', 't-open-2', 't-detached'])
    expect(commentsApi.resolvedThreads.value.map((t) => t.id)).toEqual(['t-resolved'])

    // Reply count badge renders without creating a separate thread.
    expect(wrapper.text()).toContain('1 ответ')

    // Filter by resolved.
    commentsApi.filter.value = 'resolved'
    await nextTick()
    expect(commentsApi.filteredThreads.value.map((t) => t.id)).toEqual(['t-resolved'])

    // Filter by detached.
    commentsApi.filter.value = 'detached'
    await nextTick()
    expect(commentsApi.filteredThreads.value.map((t) => t.id)).toEqual(['t-detached'])

    // Search inside reply body across all threads.
    commentsApi.filter.value = 'all'
    commentsApi.search.value = 'бухгалтер'
    await nextTick()
    expect(commentsApi.filteredThreads.value.map((t) => t.id)).toEqual(['t-open-1'])

    // Step through a group subset (e.g. from 10-thread cluster).
    commentsApi.search.value = ''
    await nextTick()
    commentsApi.select('t-open-1')
    await nextTick()
    expect(commentsApi.stepThread(1, ['t-open-1', 't-open-2'])).toBe('t-open-2')
    expect(commentsApi.active.value).toBe('t-open-2')
    expect(commentsApi.stepThread(-1, ['t-open-1', 't-open-2'])).toBe('t-open-1')
    await nextTick()

    // Hovering a thread highlights only hoveredId without changing active selection.
    const card = wrapper.get('#thread-t-open-2')
    await card.trigger('mouseenter')
    expect(commentsApi.hoveredId.value).toBe('t-open-2')
    expect(commentsApi.active.value).toBe('t-open-1')
    await card.trigger('mouseleave')
    expect(commentsApi.hoveredId.value).toBe('')

    // C10-03 and C10-08. Navigation clears hover and leaves the draft on its Yjs anchor.
    expect(commentsApi.begin({ from: 1, to: 7 })).toBe(true)
    commentsApi.draft.value = 'Не потерять'
    const anchor = commentsApi.anchor.value
    commentsApi.hoveredId.value = 't-open-1'
    commentsApi.select('t-open-1')
    commentsApi.stepThread(1)
    await flushPromises()
    expect(commentsApi.hoveredId.value).toBe('')
    expect(commentsApi.ranges.value.filter((r) => r.active).map((r) => r.commentId)).toEqual(['t-open-2'])
    expect(commentsApi.draft.value).toBe('Не потерять')
    expect(commentsApi.anchor.value).toBe(anchor)
    expect(commentsApi.draftPosition()).toBe(1)

    wrapper.unmount()
  })
})

describe('UI-70 · Vaulter AI shared session and selection preservation', () => {
  beforeEach(() => {
    mockApi.mockReset()
  })

  it('C10-07 preserves a request offline but clears the entire AI session on revocation', () => {
    const fake = makeFakeEditor()
    const writable = ref(true)
    const access = ref(true)
    let chat!: ReturnType<typeof useDocumentAi>['state']
    const wrapper = mount(defineComponent({
      setup() {
        chat = useDocumentAi(DOC_ID, shallowRef(fake.editor), writable, access).state
        return () => null
      },
    }))
    chat.captureSelection()
    chat.prompt.value = 'Сократи'
    chat.ask()
    writable.value = false
    expect(fake.editor.commands.aiAbort).toHaveBeenCalledOnce()
    expect(chat.prompt.value).toBe('Сократи')
    expect(chat.messages.value).toHaveLength(1)
    expect(chat.capturedSelection.value?.text).toBe('Оплата поступит')
    writable.value = true
    chat.ask()
    chat.prompt.value = 'Личный черновик'
    access.value = false
    writable.value = false
    expect(fake.editor.commands.aiAbort).toHaveBeenCalledTimes(2)
    access.value = true
    writable.value = true
    expect(chat.prompt.value).toBe('')
    expect(chat.messages.value).toEqual([])
    expect(chat.pending.value).toBe(false)
    expect(chat.capturedSelection.value).toBeUndefined()
    expect(chat.replacing.value).toBe(false)
    wrapper.unmount()
  })

  it('captures selection before focus moves, enforces limits, preserves draft on discard/stale doc, and ignores IME Enter', async () => {
    const writable = ref(true)
    const fake = makeFakeEditor({ from: 1, to: 16 }, 'Оплата поступит в пятницу')
    const editor = shallowRef<Editor | undefined>(fake.editor)

    let aiApi!: ReturnType<typeof useDocumentAi>
    const Root = defineComponent({
      setup() {
        aiApi = useDocumentAi(DOC_ID, editor, writable)
        const chat = reactive(aiApi.state)
        return () =>
          h(NConfigProvider, null, {
            default: () => h(NMessageProvider, null, { default: () => h(AiPanel, { chat }) }),
          })
      },
    })
    const wrapper = mount(Root, { global: { plugins: [vaporInteropPlugin] } })
    await nextTick()

    // Capture selection (simulating mousedown.prevent on header AI button or bottom AI pill).
    const snap = aiApi.state.captureSelection()
    expect(snap).toMatchObject({ from: 1, to: 16, text: 'Оплата поступит' })
    expect(aiApi.state.scopeLabel.value).toBe('Выделенный фрагмент')
    expect(wrapper.text()).toContain('Выделенный фрагмент')

    // Even if DOM/editor selection collapses later, captured selection stays intact.
    fake.editor.state.selection = { from: 0, to: 0 } as Editor['state']['selection']
    expect(aiApi.state.scopeLabel.value).toBe('Выделенный фрагмент')

    // Prompt length > 2000 rejected without calling editor command.
    aiApi.state.prompt.value = 'а'.repeat(AI_MAX_PROMPT_LENGTH + 1)
    aiApi.state.ask()
    expect(fake.editor.commands.aiTextPrompt).not.toHaveBeenCalled()
    expect(aiApi.state.error.value).toContain('2 000')

    // IME Enter must not submit.
    aiApi.state.prompt.value = 'Сократи выделение'
    const textarea = wrapper.get('textarea[aria-label="Запрос Vaulter AI"]')
    await textarea.trigger('keydown', { key: 'Enter', isComposing: true })
    expect(fake.editor.commands.aiTextPrompt).not.toHaveBeenCalled()

    expect(aiApi.state.captureSelection()).toBe(snap)

    // Normal ask restores captured selection and sends prompt.
    aiApi.state.ask()
    expect(fake.editor.commands.setTextSelection).toHaveBeenCalledWith({ from: 1, to: 16 })
    expect(fake.editor.commands.aiTextPrompt).toHaveBeenCalledWith('Сократи выделение')

    // Draft text survives discard().
    aiApi.state.prompt.value = 'Незаконченный черновик'
    aiApi.state.discard()
    expect(aiApi.state.prompt.value).toBe('Незаконченный черновик')

    // Stale document on apply() discards proposal, warns user and restores lastPrompt if prompt is empty.
    aiApi.state.prompt.value = 'Перефразируй'
    aiApi.state.ask()
    aiApi.state.proposal.value = { id: DOC_ID, provider: 'local', tool: 'insert_text', text: 'Новый текст' }
    ;(fake.editor.state as { doc: unknown }).doc = { changed: true }
    aiApi.state.apply()
    expect(aiApi.state.proposal.value).toBeUndefined()
    expect(aiApi.state.error.value).toContain('Документ изменился')
    expect(aiApi.state.prompt.value).toBe('Перефразируй')

    wrapper.unmount()
  })
})

describe('UI-70 · DriveDocument margin cards, overlapping picker and dual AI entry', () => {
  const mockSessionDoc = shallowRef({ destroy: vi.fn() })
  const mockSessionConnected = ref(true)
  const mockSessionWritable = ref(true)
  const mockSessionDirty = ref(false)
  const mockSessionFailed = ref(false)

  const editorRefHolder: { current?: Editor } = {}
  let readDecorations: () => { active?: boolean; commentId: string }[]
  let lineTop = 140
  const observed = new Map<Element, () => void>()
  let cleanup: () => void

  afterEach(() => {
    cleanup?.()
    mockSessionWritable.value = true
    observed.clear()
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
  })

  async function mountDocument(count = 10) {
    lineTop = 140
    vi.stubGlobal('ResizeObserver', class {
      constructor(private callback: () => void) {}
      observe(el: Element) { observed.set(el, this.callback) }
      unobserve(el: Element) { observed.delete(el) }
      disconnect() {}
    })
    vi.doMock('~/features/drive/useDocumentSession', () => ({
      documentContext,
      useDocumentSession: () => ({
        doc: mockSessionDoc,
        connected: mockSessionConnected,
        writable: mockSessionWritable,
        label: ref('Сохранено'),
        peers: ref([]),
        failed: mockSessionFailed,
        connect: vi.fn(),
        dirty: mockSessionDirty,
      }),
    }))

    const fakeDoc = {
      content: { size: 200 },
      resolve: () => ({ parent: { isTextblock: true }, start: () => 1, end: () => 26 }),
      nodesBetween: (_f: number, _t: number, cb: (n: { isText: boolean; nodeSize: number }, p: number) => void) =>
        cb({ isText: true, nodeSize: 25 }, 1),
      textBetween: (from: number, to: number) => 'Оплата поступит в пятницу'.slice(from - 1, to - 1),
    }
    vi.doMock('@tiptap/vue-3', () => ({
      Editor: class MockEditor {
        isDestroyed = false
        isEditable = true
        isEmpty = false
        state = {
          doc: fakeDoc,
          selection: { from: 1, to: 7, empty: false },
          tr: { setMeta: () => ({}) },
        }
        view = {
          dom: { setAttribute: vi.fn() },
          dispatch: vi.fn(),
          coordsAtPos: () => ({ top: lineTop, left: 40, bottom: 160, right: 90 }),
          posAtCoords: () => ({ pos: 3, inside: 0 }),
        }
        commands = {
          focus: vi.fn(),
          setTextSelection: vi.fn((sel: { from: number; to: number }) => {
            this.state.selection = { ...sel, empty: sel.from === sel.to }
            return true
          }),
          aiTextPrompt: vi.fn(() => true),
          aiAbort: vi.fn(() => true),
          aiReject: vi.fn(() => true),
        }
        chain = () => ({
          focus: () => ({
            aiAccept: () => ({ run: () => true }),
            aiReject: () => ({ insertContentAt: () => ({ run: () => true }) }),
          }),
          setTextSelection: () => ({ scrollIntoView: () => ({ run: () => true }) }),
        })
        getText = () => 'Оплата поступит в пятницу'
        isActive = () => false
        getAttributes = () => ({})
        can = () => ({ mergeCells: () => false, splitCell: () => false })
        setEditable = vi.fn((val: boolean) => { this.isEditable = val })
        destroy = vi.fn(() => { this.isDestroyed = true })
        constructor(options: { onCreate?: (arg: { editor: MockEditor }) => void }) {
          editorRefHolder.current = this as unknown as Editor
          options.onCreate?.({ editor: this })
        }
      },
      EditorContent: defineComponent({
        props: ['editor'],
        setup: () => () => h('div', { class: 'tiptap', 'data-testid': 'mock-tiptap' }, 'Оплата поступит в пятницу'),
      }),
    }))
    vi.doMock('@tiptap/extension-collaboration', () => ({ default: { configure: () => ({}) } }))
    vi.doMock('@vaulter/editor-pro-vue', async (importOriginal) => {
      const actual = await importOriginal<typeof import('@vaulter/editor-pro-vue')>()
      return {
        ...actual,
        RangeAnchorHighlight: { configure: ({ ranges }: { ranges: typeof readDecorations }) => {
          readDecorations = ranges
          return {}
        } },
        buildYjsRelativePayload: (...args: unknown[]) => mockBuildPayload(...args),
        resolveYjsRangeAnchor: (...args: unknown[]) => mockResolveAnchor(...args),
      }
    })
    vi.doMock('~/features/drive/documentFiles', () => ({
      documentImage: () => ({}),
      validUrl: () => true,
      saveAs: vi.fn(),
      uploadImage: vi.fn(),
    }))

    mockYSyncGetState.mockReturnValue({ doc: {}, type: {}, binding: { mapping: {} } })
    mockResolveAnchor.mockReturnValue({ from: 1, to: 26 })

    mockBuildPayload.mockReturnValue(makePayload())
    const rows = Array.from({ length: count }, (_, idx) =>
      makeCommentRow({
        id: `m-${idx + 1}`,
        anchor: { ...makeCommentRow().anchor, selector_payload: makePayload(String(idx), 'end') },
        body: `Ветка №${idx + 1}`,
        created_at: `2026-12-22T10:${String(idx).padStart(2, '0')}:00.000Z`,
      })
    )

    const { default: DriveDocument } = await import('~/features/drive/DriveDocument.vue')
    const pinia = createPinia()
    setActivePinia(pinia)
    const session = useSessionStore()
    session.$patch({ activeAccountId: 'acc-1', activeCompanyId: 'comp-1', activeRoleId: 'role-1' })
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    const stop = new AbortController()
    const currentState = ref(makeContextState())
    if (!mockSessionWritable.value) {
      currentState.value.revision.capabilities = ['read']
      currentState.value.node.abilities.edit = false
    }
    const history = ['В пятницу', 'В понедельник'].map((text, index) => ({
      type: 'vaulter/rich-text', id: String(index), number: index + 1, content_hash: String(index),
      created_by: 'actor-1', created_at: '2026-12-22T10:00:00Z', is_head: !!index,
      content: { type: 'doc', content: [{ type: 'paragraph', attrs: { blockId: 'blk-1' }, content: [{ type: 'text', text }] }] },
      edits: { items: [{ actor: 'actor-2', at: '2026-12-22T10:00:00Z',
        ranges: [{ path: [0, 0], unit: 'text', offset: 2, insert: 11, remove: 0, format: 0, block_id: 'blk-1' }] }] },
    }))
    const adapter = {
      client: { documents: {
        revisions: async () => ({ data: [...history].reverse(), meta: { next_cursor: null } }),
        revision: async (_id: string, revision: string) => history[Number(revision)],
      } },
      historyEdits: async () => ({
        fromRevisionId: '0',
        toRevisionId: '1',
        completeness: 'complete' as const,
        reason: null,
        items: [{
          revisionId: '1',
          revisionNumber: 2,
          actor: 'actor-2',
          at: '2026-12-22T10:00:00Z',
          aiAssisted: false,
          blockId: 'blk-1',
          ranges: [{ path: [0, 0], unit: 'text', offset: 2, insert: 11, remove: 0, format: 0, block_id: 'blk-1' }],
        }],
      }),
      markRevisionSeen: async () => ({}),
      signal: stop.signal,
      assertCurrent: vi.fn(),
      json: vi.fn(async () => ({ data: rows, next_cursor: null })),
    } as unknown as ReturnType<typeof import('~/features/drive/driveAdapter').createDriveAdapter>

    const Root = defineComponent({
      setup() {
        provide(documentContext, {
          adapter,
          current: () => currentState.value,
          refresh: async () => {},
          get revisionFailed() {
            return false
          },
          denied: () => stop.abort(),
        })
        return () =>
          h(NConfigProvider, null, {
            default: () =>
              h(NMessageProvider, null, {
                default: () => h(DriveDocument, { id: DOC_ID, name: 'Договор', parent: FOLDER_ID }),
              }),
          })
      },
    })

    const wrapper = mount(Root, {
      attachTo: document.body,
      global: { plugins: [pinia, [VueQueryPlugin, { queryClient }], vaporInteropPlugin] },
    })
    cleanup = () => wrapper.unmount()
    await flushPromises()
    await nextTick()
    await flushPromises()

    const frame = () => new Promise<void>((resolve) => requestAnimationFrame(() => resolve()))
    await frame()
    await nextTick()
    const toolbar = wrapper.getComponent({ name: 'DocumentToolbar' })
    return { wrapper, toolbar, editor: editorRefHolder.current!, frame }
  }

  it('shows checkpoint creators separately from verified edit ranges and switches panels', async () => {
    const { wrapper } = await mountDocument()
    await wrapper.get('[aria-label="Изменения"]').trigger('click')
    await flushPromises()
    const panel = wrapper.get('aside[aria-label="Изменения"]')
    expect(panel.text()).toContain('Борис')
    expect(panel.text()).toContain('В понедельник')
    await panel.get('[data-action="toggle-all-saves"]').trigger('click')
    await nextTick()
    expect(panel.text()).toContain('Анна')
    await wrapper.get('button[aria-label="Vaulter AI"]').trigger('click')
    expect(wrapper.find('.history').exists()).toBe(false)
    expect(wrapper.get('aside').attributes('aria-label')).toBe('Vaulter AI')
  })

  it.each([1440, 1024, 390])('opens a read-only comparison and restores the editor at %i px', async width => {
    const { wrapper, editor, frame } = await mountDocument()
    const canvas = wrapper.get('.canvas').element
    Object.defineProperty(canvas, 'clientWidth', { value: width })
    observed.get(canvas)!()
    await frame()
    await wrapper.get('[aria-label="Изменения"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-action="show-on-sheet"]').trigger('click')
    await flushPromises()
    const overlay = wrapper.get('[data-testid="history-compare-overlay"]')
    const sheet = overlay.get('.compare-sheet').element.cloneNode(true) as HTMLElement
    expect(sheet.querySelector('[data-diff-kind="delete"]')?.textContent).toBe('ятницу')
    sheet.querySelectorAll('[data-diff-kind="delete"]').forEach(node => node.remove())
    expect(sheet.textContent).toContain('В понедельник')
    expect(overlay.text().includes('Две колонки')).toBe(width === 1440)
    expect(wrapper.find('.history').exists()).toBe(width !== 390)
    expect(editor.isEditable).toBe(false)
    await wrapper.get('[data-action="exit-compare"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="history-compare-overlay"]').exists()).toBe(false)
    expect(editor.isEditable).toBe(true)
    expect(editor.commands.setTextSelection).toHaveBeenCalled()
  })

  it('C10-05 transfers the original selection and draft to the sidebar after focus collapses it', async () => {
    const { wrapper, editor } = await mountDocument()
    // Ensure floating AI dock exists and shares draft with sidebar AI panel.
    const pill = wrapper.get('button[aria-label="Открыть Vaulter AI"]')
    await pill.trigger('click')
    await nextTick()
    const quickInput = wrapper.get('textarea[aria-label="Быстрый запрос Vaulter AI"]')
    await quickInput.setValue('Сократи абзац про оплату')
    expect(wrapper.text()).toContain('Выделенный фрагмент')

    // Esc collapses the floating bar while keeping the draft text inside the document.
    await quickInput.trigger('keydown', { key: 'Escape' })
    await nextTick()
    expect(wrapper.find('textarea[aria-label="Быстрый запрос Vaulter AI"]').exists()).toBe(false)

    editor.commands.setTextSelection({ from: 7, to: 7 })
    // Opening header Vaulter AI button transfers the exact same draft into sidebar AiPanel.
    await wrapper.get('button[aria-label="Vaulter AI"]').trigger('click')
    await nextTick()
    const sidebarInput = wrapper.get('textarea[aria-label="Запрос Vaulter AI"]')
    expect((sidebarInput.element as HTMLTextAreaElement).value).toBe('Сократи абзац про оплату')
    expect(wrapper.text()).toContain('Выделенный фрагмент')
    expect(wrapper.get('.quote-snippet').text()).toBe('«Оплата»')

    await sidebarInput.trigger('keydown', { key: 'Enter' })
    expect(editor.commands.aiTextPrompt).toHaveBeenCalledOnce()
    expect(editor.state.selection).toMatchObject({ from: 1, to: 7 })
  })

  it('C10-06 keeps keyboard focus through Enter and cancels from the dock', async () => {
    const { wrapper, editor } = await mountDocument()
    const pill = wrapper.get<HTMLButtonElement>('.ai-pill')
    pill.element.focus()
    await nextTick()
    expect(document.activeElement).toBe(pill.element)
    await pill.trigger('keydown', { key: 'Enter' })
    await nextTick()
    const input = wrapper.get('textarea[aria-label="Быстрый запрос Vaulter AI"]')
    expect(document.activeElement).toBe(input.element)
    await input.setValue('Сократи')
    await input.trigger('keydown', { key: 'Enter' })
    await wrapper.get('button[aria-label="Отменить запрос"]').trigger('click')
    expect(editor.commands.aiAbort).toHaveBeenCalledOnce()
    expect(wrapper.text()).not.toContain('Готовлю предложение')
  })

  it('C10-01/02 measures the form and uses unscaled margin pixels after zoom and image load', async () => {
    const { wrapper, toolbar, frame } = await mountDocument()
    expect(observed.has(wrapper.get('.paper').element)).toBe(true)
    lineTop = 600
    toolbar.vm.$emit('zoom', 150)
    await flushPromises()
    await frame()
    expect(wrapper.get<HTMLElement>('.margin-group').element.style.top).toBe('600px')
    lineTop = 710
    await wrapper.get('.tiptap').trigger('load')
    await frame()
    expect(wrapper.get<HTMLElement>('.margin-group').element.style.top).toBe('710px')
    toolbar.vm.$emit('comment')
    await flushPromises()
    await frame()
    const form = wrapper.get('.draft-card').element
    expect(observed.has(form)).toBe(true)
    Object.defineProperty(form, 'offsetHeight', { get: () => 175 })
    observed.get(form)!()
    await frame()
    expect(wrapper.get<HTMLElement>('.margin-group').element.style.top).toBe('897px')
    toolbar.vm.$emit('commentsMode', 'markers')
    await flushPromises()
    await frame()
    expect(parseFloat(wrapper.get<HTMLElement>('.edge-marker').element.style.top)).toBeCloseTo(710 / 1.5)
  })

  it('C10-04 opens a single marker on a wide screen', async () => {
    const { wrapper, toolbar, editor } = await mountDocument(1)
    toolbar.vm.$emit('commentsMode', 'markers')
    await nextTick()
    await wrapper.get('.edge-marker').trigger('click')
    expect(wrapper.get('.thread-panel .quote').text()).toContain('Оплата')
    expect(wrapper.findAll('.thread-panel article')).toHaveLength(1)
    await wrapper.get('[aria-label="Закрыть обсуждение"]').trigger('click')
    await nextTick()
    expect(editor.commands.focus).toHaveBeenCalledOnce()
  })

  it('C10-04 shows one mobile thread at a time and returns to the selected fragment', async () => {
    const { wrapper, frame, editor } = await mountDocument()
    Object.defineProperty(wrapper.get('.canvas').element, 'clientWidth', { value: 390 })
    observed.get(wrapper.get('.canvas').element)!()
    await frame()
    await wrapper.get('.edge-marker').trigger('click')
    await wrapper.findAll('.comment-picker .picker-item')[6]!.trigger('click')
    expect(wrapper.findAll('.bottom-sheet article')).toHaveLength(1)
    expect(wrapper.get('.bottom-sheet').text()).toContain('Ветка №7')
    await wrapper.get('[aria-label="Следующее обсуждение"]').trigger('click')
    expect(wrapper.get('.bottom-sheet').text()).toContain('Ветка №8')
    await wrapper.get('.bottom-sheet .quote').trigger('click')
    await nextTick()
    expect(editor.commands.focus).toHaveBeenCalledOnce()
    expect(wrapper.find('.bottom-sheet').exists()).toBe(false)
  })

  it('C10-07 allows comments without editing or AI', async () => {
    mockSessionWritable.value = false
    const { wrapper, frame } = await mountDocument()
    expect(wrapper.find('.ai-dock').exists()).toBe(false)
    expect(wrapper.find('button[aria-label="Vaulter AI"]').exists()).toBe(false)
    await wrapper.get('button[aria-label="Комментарий"]').trigger('click')
    await flushPromises()
    await frame()
    expect(wrapper.get('.draft-card').text()).toContain('Оплата')
  })

  it('C10-08 toggles the document outline and renders a guide above the paper', async () => {
    const { wrapper } = await mountDocument()
    const heading = document.createElement('h2')
    heading.textContent = 'Порядок оплаты'
    wrapper.get('.tiptap').element.append(heading)
    expect(wrapper.find('.ruler').exists()).toBe(true)
    await wrapper.get('button[aria-label="Структура документа"]').trigger('click')
    expect(wrapper.get('nav.outline').text()).toContain('Порядок оплаты')
    await wrapper.get('[aria-label="Свернуть структуру"]').trigger('click')
    expect(wrapper.find('nav.outline').exists()).toBe(false)
  })

  it('C10-03/08 keeps one highlight, refreshes the picker and shows the active quote', async () => {
    const { wrapper, toolbar } = await mountDocument()
    // Group pill renders "10 обсуждений", expands popover, opens 7th thread with "7 из 10".
    const groupPill = wrapper.get('button.group-pill')
    expect(groupPill.text()).toContain('10 обсуждений')
    await groupPill.trigger('click')
    await nextTick()
    const items = wrapper.findAll('.group-popover button.picker-item')
    expect(items).toHaveLength(10)
    await items[6]!.trigger('mouseenter')
    await items[6]!.trigger('click')
    await nextTick()
    expect(wrapper.text()).toContain('7 из 10')

    expect(wrapper.get('.margin-card.active .margin-quote').text()).toBe('Оплата поступит в пятницу')
    await wrapper.get('[aria-label="Следующее обсуждение в группе"]').trigger('click')
    await flushPromises()
    expect(readDecorations().filter((r) => r.active).map((r) => r.commentId)).toEqual(['m-8'])

    // Clicking overlapping text opens the multi-range comment picker.
    await wrapper.get('.paper').trigger('click', { clientX: 50, clientY: 145 })
    await nextTick()
    const picker = wrapper.find('.comment-picker')
    expect(picker.exists()).toBe(true)
    expect(picker.text()).toContain('10 пересекающихся обсуждения')

    // Re-resolve after a remote deletion. Four detached threads must leave the picker.
    mockResolveAnchor.mockImplementation((_doc, _type, payload) =>
      Number(payload.start.rel) < 4 ? { from: 5, to: 5 } : { from: 1, to: 26 }
    )
    await picker.findAll('.picker-item')[0]!.trigger('mouseenter')
    await flushPromises()
    expect(picker.findAll('.picker-item')).toHaveLength(6)
    expect(picker.text()).not.toContain('Ветка №4')
    mockResolveAnchor.mockReturnValue({ from: 1, to: 26 })
    toolbar.vm.$emit('commentsMode', 'hidden')
    await nextTick()
    expect(readDecorations()).toEqual([])
    await wrapper.get('.paper').trigger('click', { clientX: 50, clientY: 145 })
    expect(wrapper.find('.comment-picker').exists()).toBe(false)
    toolbar.vm.$emit('commentsMode', 'cards')
    await nextTick()
    expect(readDecorations()).toHaveLength(10)
  })
})
