import { computed, nextTick, ref, shallowRef, watch, type Ref } from 'vue'
import { useQuery } from '@tanstack/vue-query'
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
import { useMessage } from '~/components/ui/controls'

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
    })
  ),
})
type Comment = v.InferOutput<typeof Comments>['items'][number]
type Range = { from: number; to: number }

function resolve(editor: Editor, payload: YjsRelativePayload) {
  const sync = ySyncPluginKey.getState(editor.state)
  if (!sync?.binding) return
  const { from, to } = resolveYjsRangeAnchor(sync.doc, sync.type, payload, sync.binding.mapping)
  if (from !== null && to !== null && from >= 0 && to <= editor.state.doc.content.size)
    return { from, to }
}

export function useDocumentComments(
  id: string,
  editor: Ref<Editor | undefined>,
  writable: Ref<boolean>
) {
  const { api, scope, notify, name } = useWorkspace({ view: 'drive' })
  const message = useMessage()
  const active = ref('')
  const draft = ref('')
  const anchor = shallowRef<{ payload: YjsRelativePayload; quote: string }>()
  const pending = ref(false)
  const ranges = shallowRef<ActiveRangeDecoration[]>([])
  const query = useQuery({
    queryKey: computed(() => [...scope.value, 'drive', 'comments', id]),
    queryFn: async ({ signal }) =>
      v.parse(Comments, await api('document-comments', { id }, signal)),
    refetchInterval: 10000,
    refetchOnWindowFocus: true,
    retry: false,
  })
  const items = computed(() => (query.isError.value ? [] : query.data.value?.items ?? []))
  const threads = computed(() => {
    const replies = new Map<string, Comment[]>()
    for (const comment of items.value) {
      if (!comment.parent) continue
      if (!replies.has(comment.parent)) replies.set(comment.parent, [])
      replies.get(comment.parent)!.push(comment)
    }
    return items.value
      .filter((c) => !c.parent)
      .reverse()
      .map((c) => ({
        ...c,
        replies: replies.get(c.id) ?? [],
        attached: ranges.value.some((r) => r.commentId === c.id),
      }))
  })
  const count = computed(() => threads.value.filter((t) => !t.resolved).length)
  function refresh() {
    const e = editor.value
    if (!e || e.isDestroyed) return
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
          active: active.value === c.id,
        })
    }
    ranges.value = next
    e.view.dispatch(e.state.tr.setMeta('addToHistory', false))
  }
  watch([editor, items, active], () => nextTick(refresh))
  function cancel() {
    anchor.value = undefined
    draft.value = ''
    active.value = ''
  }
  function canSwitch() {
    return (
      !pending.value && (!draft.value.trim() || window.confirm('Сбросить черновик комментария?'))
    )
  }
  function begin(range?: Range) {
    const e = editor.value
    if (!e || !writable.value || !canSwitch()) return false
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
    cancel()
    anchor.value = { payload, quote: quote.slice(0, 512) }
    e.commands.setTextSelection({ from, to })
    return true
  }
  function select(thread: string) {
    if (active.value !== thread) {
      if (!canSwitch()) return
      cancel()
      active.value = thread
    }
    const hit = ranges.value.find((r) => r.commentId === thread)
    if (hit) editor.value?.chain().setTextSelection(hit).scrollIntoView().run()
    void nextTick(() =>
      document.getElementById('thread-' + thread)?.scrollIntoView({ block: 'nearest' })
    )
  }
  async function mutate(action: string, data: object) {
    if (!writable.value || pending.value) return
    pending.value = true
    try {
      const result = v.parse(v.object({ id: v.string() }), await api(action, { id, ...data }))
      if (action !== 'document-resolve') {
        draft.value = ''
        anchor.value = undefined
        if (action === 'document-comment') active.value = result.id
      }
      notify('drive')
    } catch (error) {
      message.error(error instanceof Error ? error.message : 'Не удалось сохранить комментарий.')
    } finally {
      await query.refetch()
      pending.value = false
    }
  }
  function send() {
    const body = draft.value.trim()
    if (!body) return
    if (anchor.value) {
      const { payload, quote } = anchor.value
      if (!editor.value || !resolve(editor.value, payload)) {
        message.warning('Фрагмент удалён. Выберите текст заново.')
        return
      }
      return mutate('document-comment', {
        body,
        quote,
        start: payload.start.rel,
        end: payload.end.rel,
      })
    }
    if (active.value) return mutate('document-reply', { body, thread: active.value })
  }
  function toggle(thread: Comment) {
    return mutate('document-resolve', {
      thread: thread.id,
      version: thread.version,
      resolved: !thread.resolved,
    })
  }
  return {
    active,
    anchor,
    draft,
    pending,
    ranges,
    threads,
    count,
    name,
    failed: query.isError,
    retry: () => query.refetch(),
    refresh,
    begin,
    select,
    cancel,
    send,
    toggle,
  }
}
