import { computed, inject, onScopeDispose, nextTick, ref, shallowRef, watch, type Ref } from 'vue'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import type { Editor } from '@tiptap/vue-3'
import { ySyncPluginKey } from '@tiptap/y-tiptap'
import {
  buildYjsRelativePayload,
  resolveYjsRangeAnchor,
  type ActiveRangeDecoration,
  type YjsRelativePayload,
} from '@vaulter/editor-pro-vue'
import * as v from 'valibot'
import { useWorkspace } from '~/composables/useWorkspace'
import { isDriveDenied } from './driveAdapter'
import { documentContext } from './useDocumentSession'
import { useMessage } from '~/components/ui/controls'
import { formatRepliesLabel } from './commentLayout'

export type CommentFilter = 'all' | 'open' | 'resolved' | 'detached'

const nullable = v.nullable(v.string())
const Comments = v.object({
  items: v.array(
    v.object({
      id: v.string(),
      parent: nullable,
      author: v.string(),
      body: v.string(),
      at: v.string(),
      quote: nullable,
      start: nullable,
      end: nullable,
      resolved: v.boolean(),
      version: v.number(),
      source: v.nullable(v.number()),
    })
  ),
})
type Comment = v.InferOutput<typeof Comments>['items'][number]
type Range = { from: number; to: number }

function resolve(editor: Editor, payload: YjsRelativePayload) {
  const sync = ySyncPluginKey.getState(editor.state)
  if (!sync?.binding) return
  const { from, to } = resolveYjsRangeAnchor(sync.doc, sync.type, payload, sync.binding.mapping)
  if (from !== null && to !== null && from >= 0 && from < to && to <= editor.state.doc.content.size)
    return { from, to }
}

export type CommentMutationError = {
  kind: 'conflict' | 'transient' | 'invalid'
  message: string
  retryable: boolean
  thread?: string
}

function httpStatus(error: unknown): number | undefined {
  return typeof error === 'object' && error !== null && 'status' in error && typeof error.status === 'number'
    ? error.status
    : undefined
}

export function useDocumentComments(
  id: string,
  editor: Ref<Editor | undefined>,
  connected: Ref<boolean>
) {
  const { scope, notify, name } = useWorkspace({ view: 'drive' })
  const cache = useQueryClient()
  const context = inject(documentContext)
  if (!context) throw new Error('Нет контекста документа')
  const { adapter, current, refresh: refreshRevision, denied: denyDocument } = context
  const path = '/api/v1/docs/' + id + '/comments'
  const queryKey = computed(() => [...scope.value, 'drive', 'comments', id])
  const denied = ref(false)
  const permitted = computed(() => !denied.value && connected.value &&
    current()?.revision.mode === 'head' && current()?.node.abilities.comment === true)
  const currentVersion = computed(() => current()?.revision.head.version)
  const message = useMessage()
  const active = ref('')
  const hoveredId = ref('')
  const filter = ref<CommentFilter>('all')
  const search = ref('')
  const draft = ref('')
  const mutationError = shallowRef<CommentMutationError>()
  type Anchor = { payload: YjsRelativePayload; quote: string; version: number; generation: number; schema: number }
  const anchor = shallowRef<Anchor>()
  const conflicted = ref(false)
  const needsReview = computed(() => {
    const saved = anchor.value
    const doc = current()?.node.document
    return !!saved && (conflicted.value || saved.version !== currentVersion.value ||
      saved.generation !== doc?.collab_epoch || saved.schema !== doc?.schema_version)
  })
  const revisionFailed = computed(() => context.revisionFailed)
  type Row = {
    id: string; node_id: string; parent_id: string | null; actor_id: string; body: string
    version: number; created_at: string; resolved_at: string | null; archived_at: string | null
    anchor: { generation: number; source_position: number; schema_version: number; selector_kind: string
      selector_payload: YjsRelativePayload; quote_text: string | null } | null
  }
  const pending = ref(false)
  const canSend = computed(() => permitted.value && !pending.value && !!anchor.value &&
    !needsReview.value && !revisionFailed.value && !!draft.value.trim())
  const ranges = shallowRef<ActiveRangeDecoration[]>([])
  // A failed resolution must not replace an outstanding draft's key, or another thread's.
  const attempts = new Map<string | undefined, { body: string; key: string }>()
  function clearDraftAndError() {
    anchor.value = undefined
    draft.value = ''
    conflicted.value = false
    attempts.delete(undefined)
    mutationError.value = undefined
  }
  function clearAll() {
    clearDraftAndError()
    attempts.clear()
    active.value = ''
    hoveredId.value = ''
    ranges.value = []
    const e = editor.value
    if (e && !e.isDestroyed) e.view.dispatch(e.state.tr.setMeta('addToHistory', false))
  }
  function failClosed() {
    if (denied.value) return
    denied.value = true
    clearAll()
    cache.removeQueries({ queryKey: queryKey.value, exact: true })
    denyDocument()
  }
  const onAbort = () => failClosed()
  adapter.signal.addEventListener('abort', onAbort, { once: true })
  const query = useQuery({
    queryKey,
    enabled: computed(() => !denied.value && current()?.revision.mode === 'head'),
    gcTime: 0,
    queryFn: async ({ signal }) => {
      const items = []
      const seen = new Set<string>()
      let cursor = ''
      do {
        if (seen.has(cursor)) throw new Error('Повтор страницы замечаний')
        seen.add(cursor)
        const page = await adapter.json<{ data: Row[]; next_cursor: string | null }>(
          path + (cursor ? '?cursor=' + encodeURIComponent(cursor) : ''), { signal })
        for (const row of page.data) {
          if (row.node_id !== id || row.archived_at) continue
          const a = row.anchor
          const selection = a?.selector_kind === 'yjs_relative' && a.generation === current()?.node.document?.collab_epoch
            ? a.selector_payload : null
          items.push({ id: row.id, parent: row.parent_id, author: row.actor_id, body: row.body, at: row.created_at,
            quote: a?.quote_text ?? null, start: selection?.start.rel ?? null, end: selection?.end.rel ?? null,
            resolved: row.resolved_at !== null, version: row.version, source: a?.source_position ?? null })
        }
        cursor = page.next_cursor ?? ''
      } while (cursor)
      return v.parse(Comments, { items })
    },
    refetchInterval: 10000,
    refetchOnWindowFocus: true,
    retry: false,
  })
  watch(
    () => query.error.value,
    (error) => {
      if (error && isDriveDenied(error)) failClosed()
    },
    { immediate: true },
  )
  watch(
    () => current()?.node.abilities.comment,
    (allowed) => {
      if (allowed === false) {
        clearDraftAndError()
        attempts.clear()
      }
    },
  )
  const items = computed(() => (denied.value || query.isError.value ? [] : query.data.value?.items ?? []))
  const threads = computed(() => {
    const replies = new Map<string, Comment[]>()
    for (const comment of items.value) {
      if (!comment.parent) continue
      if (!replies.has(comment.parent)) replies.set(comment.parent, [])
      replies.get(comment.parent)!.push(comment)
    }
    const rangeById = new Map(ranges.value.map((r) => [r.commentId, r]))
    return items.value
      .filter((c) => !c.parent)
      .reverse()
      .map((c) => {
        const range = rangeById.get(c.id)
        const threadReplies = replies.get(c.id) ?? []
        return {
          ...c,
          replies: threadReplies,
          attached: !!range,
          rangeFrom: range?.from ?? null,
          rangeTo: range?.to ?? null,
          outdated:
            !c.resolved &&
            c.source !== null &&
            currentVersion.value !== undefined &&
            c.source !== currentVersion.value,
        }
      })
  })
  const openThreads = computed(() =>
    [...threads.value]
      .filter((t) => !t.resolved)
      .sort((a, b) => {
        if (a.rangeFrom !== null && b.rangeFrom !== null && a.rangeFrom !== b.rangeFrom)
          return a.rangeFrom - b.rangeFrom
        if (a.rangeFrom !== null && b.rangeFrom === null) return -1
        if (a.rangeFrom === null && b.rangeFrom !== null) return 1
        if (a.at !== b.at) return a.at.localeCompare(b.at)
        return a.id.localeCompare(b.id)
      }),
  )
  const resolvedThreads = computed(() => threads.value.filter((t) => t.resolved))
  const detachedThreads = computed(() => threads.value.filter((t) => !t.attached))
  const filteredThreads = computed(() => {
    const q = search.value.trim().toLocaleLowerCase('ru')
    return threads.value.filter((t) => {
      if (filter.value === 'open' && t.resolved) return false
      if (filter.value === 'resolved' && !t.resolved) return false
      if (filter.value === 'detached' && t.attached) return false
      if (!q) return true
      const haystack = [
        t.quote ?? '',
        t.body,
        name(t.author),
        ...t.replies.flatMap((r) => [r.body, name(r.author)]),
      ]
        .join(' ')
        .toLocaleLowerCase('ru')
      return haystack.includes(q)
    })
  })
  const count = computed(() => openThreads.value.length)
  function refresh() {
    const e = editor.value
    if (!e || e.isDestroyed) return
    if (denied.value) {
      ranges.value = []
      e.view.dispatch(e.state.tr.setMeta('addToHistory', false))
      return
    }
    const next: ActiveRangeDecoration[] = []
    for (const c of items.value) {
      if (c.parent || !c.start || !c.end) continue
      const range = resolve(e, {
        schema: 1,
        block_id: 'default',
        start: { rel: c.start, assoc: 0 },
        end: { rel: c.end, assoc: -1 },
      })
      if (range)
        next.push({
          ...range,
          commentId: c.id,
          resolved: c.resolved,
          active: (hoveredId.value || active.value) === c.id,
        })
    }
    if (hoveredId.value && !next.some((range) => range.commentId === hoveredId.value))
      hoveredId.value = ''
    ranges.value = next
    e.view.dispatch(e.state.tr.setMeta('addToHistory', false))
  }
  watch([editor, items, active, hoveredId], () => nextTick(refresh))
  function cancel() {
    clearDraftAndError()
    active.value = ''
  }
  function draftPosition() {
    const e = editor.value
    if (!e || !anchor.value) return
    return resolve(e, anchor.value.payload)?.from
  }
  function begin(range?: Range) {
    const e = editor.value
    const state = current()
    if (!e || !permitted.value || !state?.node.document || pending.value || revisionFailed.value) return false
    const selection = range ?? e.state.selection
    // Select-all and cross-block selections can start outside a text node.
    let from = selection.to
    let to = selection.from
    e.state.doc.nodesBetween(selection.from, selection.to, (node, pos) => {
      if (!node.isText) return
      from = Math.min(from, Math.max(selection.from, pos))
      to = Math.max(to, Math.min(selection.to, pos + node.nodeSize))
    })
    const quote = from < to ? e.state.doc.textBetween(from, to, ' ').trim() : ''
    const sync = ySyncPluginKey.getState(e.state)
    const payload =
      sync &&
      quote &&
      buildYjsRelativePayload(sync.doc, sync.type, from, to, 'default', sync.binding.mapping)
    if (!payload) {
      message.info('Выделите фрагмент текста для комментария.')
      return false
    }
    // Changing the selection rebinds the current draft.
    active.value = ''
    mutationError.value = undefined
    conflicted.value = false
    anchor.value = { payload, quote: quote.slice(0, 512), version: state.revision.head.version,
      generation: state.node.document.collab_epoch, schema: state.node.document.schema_version }
    e.commands.setTextSelection({ from, to })
    return true
  }
  function select(thread: string, options?: { scroll?: boolean }) {
    if (denied.value) return
    hoveredId.value = ''
    active.value = thread
    if (options?.scroll !== false) {
      const hit = ranges.value.find((r) => r.commentId === thread)
      if (hit) editor.value?.chain().setTextSelection(hit).scrollIntoView().run()
    }
    void nextTick(() =>
      document.getElementById('thread-' + thread)?.scrollIntoView?.({ block: 'nearest' })
    )
  }
  function stepThread(delta: 1 | -1, groupIds?: readonly string[]) {
    if (denied.value) return undefined
    const pool = groupIds?.length ? groupIds : openThreads.value.map((t) => t.id)
    if (!pool.length) return undefined
    const currentIndex = pool.indexOf(active.value)
    const nextIndex =
      currentIndex < 0
        ? delta > 0
          ? 0
          : pool.length - 1
        : (currentIndex + delta + pool.length) % pool.length
    const nextId = pool[nextIndex]!
    select(nextId)
    return nextId
  }
  async function mutate(body: string, thread?: string) {
    if (denied.value || !permitted.value || pending.value) return
    pending.value = true
    mutationError.value = undefined
    const submittedDraft = draft.value
    const submittedAnchor = anchor.value
    const previous = attempts.get(thread)
    const key = previous?.body === body ? previous.key : crypto.randomUUID()
    attempts.set(thread, { body, key })
    try {
      const result = await adapter.json<{ data: Row }>(
        thread ? path + '/' + encodeURIComponent(thread) + '/resolution' : path,
        {
          method: thread ? 'PUT' : 'POST',
          body,
          headers: { 'Content-Type': 'application/json', 'Idempotency-Key': key },
        },
      )
      if (result.data.node_id !== id || !result.data.id) {
        throw Object.assign(new Error('Некорректный ответ сервера'), { invalidReceipt: true })
      }
      attempts.delete(thread)
      if (!thread && draft.value === submittedDraft && anchor.value === submittedAnchor) {
        draft.value = ''
        anchor.value = undefined
        active.value = result.data.id
      }
      notify('drive')
      if (!adapter.signal.aborted && !denied.value) await query.refetch()
    } catch (error) {
      if (isDriveDenied(error)) {
        failClosed()
        return
      }
      if (adapter.signal.aborted || denied.value) return
      const status = httpStatus(error)
      if (status === 409) {
        attempts.delete(thread)
        if (!thread) conflicted.value = true
        const msg = thread
          ? 'Комментарий изменён в другой сессии. Список обновлён — проверьте состояние перед повтором.'
          : 'Документ изменён в другой сессии. Черновик сохранён — сверьте фрагмент и повторите отправку.'
        mutationError.value = { kind: 'conflict', message: msg, retryable: false }
        message.warning(msg)
        await Promise.all([query.refetch(), thread ? undefined : refreshRevision()])
      } else if (typeof error === 'object' && error !== null && 'invalidReceipt' in error) {
        attempts.delete(thread)
        const msg = 'Не удалось подтвердить сохранение замечания. Сверьте его состояние перед повтором.'
        mutationError.value = { kind: 'invalid', message: msg, retryable: false }
        message.error(msg)
        await query.refetch()
      } else {
        const msg = thread
          ? 'Не удалось изменить состояние обсуждения. Повторите попытку.'
          : 'Не удалось сохранить замечание. Черновик сохранён — можно повторить отправку.'
        mutationError.value = { kind: 'transient', message: msg, retryable: true, thread }
        message.error(msg)
      }
    } finally {
      pending.value = false
    }
  }
  function retryMutation() {
    if (!mutationError.value?.retryable) return
    const { thread } = mutationError.value
    const attempt = attempts.get(thread)
    if (!attempt) return
    return thread ? mutate(attempt.body, thread) : send()
  }
  function submitShortcut(event: KeyboardEvent) {
    if (event.key !== 'Enter' || event.isComposing || !(event.ctrlKey || event.metaKey)) return
    event.preventDefault()
    void send()
  }
  function send() {
    const body = draft.value.trim()
    const saved = anchor.value
    if (!saved || !canSend.value) return
    const { payload, quote, version, generation, schema } = saved
    if (!editor.value || !resolve(editor.value, payload)) {
      conflicted.value = true
      const msg = 'Фрагмент недоступен. Выберите текст заново.'
      mutationError.value = { kind: 'conflict', message: msg, retryable: false }
      message.warning(msg)
      return
    }
    return mutate(JSON.stringify({ body, anchor: { generation, source_position: version, schema_version: schema,
      block_id: payload.block_id, selector_kind: 'yjs_relative', selector_payload: payload, quote_text: quote } }))
  }
  function toggle(thread: Comment) {
    return mutate(JSON.stringify({ version: thread.version, value: !thread.resolved }), thread.id)
  }
  onScopeDispose(() => {
    adapter.signal.removeEventListener('abort', onAbort)
    cancel()
    attempts.clear()
    ranges.value = []
  })
  return {
    active,
    hoveredId,
    filter,
    search,
    denied,
    permitted,
    currentVersion,
    canSend,
    needsReview,
    revisionFailed,
    anchor,
    draft,
    pending,
    loading: query.isFetching,
    mutationError,
    ranges,
    threads,
    openThreads,
    resolvedThreads,
    detachedThreads,
    filteredThreads,
    count,
    name,
    replyCountLabel: formatRepliesLabel,
    failed: query.isError,
    retry: () => {
      if (!denied.value && !adapter.signal.aborted) return query.refetch()
    },
    retryMutation,
    refresh,
    draftPosition,
    begin,
    select,
    stepThread,
    cancel,
    send,
    submitShortcut,
    toggle,
  }
}
