import { onScopeDispose, ref, shallowRef, watch, type Ref } from 'vue'
import type { Editor } from '@tiptap/vue-3'
import { VaulterAiCommands } from '@vaulter/ai-vue'
import * as v from 'valibot'
import { useWorkspace } from '~/composables/useWorkspace'

const dimension = (max: number) => v.pipe(v.number(), v.integer(), v.minValue(1), v.maxValue(max))
const Proposal = v.intersect([
  v.object({ id: v.string(), provider: v.literal('local') }),
  v.variant('tool', [
    v.object({
      tool: v.literal('insert_text'),
      text: v.pipe(v.string(), v.nonEmpty(), v.maxLength(16000)),
    }),
    v.object({
      tool: v.literal('insert_table'),
      rows: dimension(30),
      columns: dimension(10),
      headers: v.pipe(v.array(v.pipe(v.string(), v.maxLength(80))), v.maxLength(10)),
    }),
  ]),
])

export function useDocumentAi(id: string, editor: Ref<Editor | undefined>, writable: Ref<boolean>) {
  const { api } = useWorkspace(null)
  const prompt = ref('')
  const messages = ref<{ user: boolean; text: string }[]>([])
  const proposal = shallowRef<v.InferOutput<typeof Proposal>>()
  const pending = ref(false)
  const replacing = ref(false)
  const error = ref('')
  let target: { doc: Editor['state']['doc']; from: number; to: number } | undefined
  const extension = VaulterAiCommands.configure({
    resourceId: id,
    defaultInsert: false,
    defaultFormat: 'plain-text',
    async completionResolver({ prompt, text, signal }) {
      const result = v.parse(
        Proposal,
        await api('document-ai', { id, prompt, selection: text }, signal)
      )
      if (signal.aborted || result.id !== id || !writable.value)
        throw new Error('Документ недоступен для изменения.')
      proposal.value = result
      return result.tool === 'insert_text'
        ? result.text
        : 'Таблица ' + result.rows + ' × ' + result.columns
    },
    onSuccess({ response }) {
      pending.value = false
      messages.value.push({ user: false, text: response })
    },
    onError({ error: problem }) {
      pending.value = false
      proposal.value = undefined
      error.value = problem.message
    },
  })
  function ask() {
    const e = editor.value
    const text = prompt.value.trim()
    if (!text || !e || !writable.value || pending.value || proposal.value) return
    const { from, to } = e.state.selection
    if (to - from > 8000) {
      error.value = 'Выделите фрагмент до 8 000 символов.'
      return
    }
    error.value = ''
    target = { doc: e.state.doc, from, to }
    replacing.value = from !== to
    messages.value.push({ user: true, text })
    prompt.value = ''
    pending.value = true
    if (!e.commands.aiTextPrompt(text)) pending.value = false
  }
  function discard() {
    const e = editor.value
    if (pending.value) e?.commands.aiAbort()
    else e?.commands.aiReject()
    pending.value = false
    proposal.value = undefined
    target = undefined
  }
  function apply() {
    const e = editor.value
    const result = proposal.value
    if (!e || !writable.value || !target || !result) return
    if (target.doc !== e.state.doc) {
      discard()
      error.value = 'Документ изменился. Выберите место вставки и повторите запрос.'
      return
    }
    const { from, to } = target
    let ok: boolean
    if (result.tool === 'insert_text') {
      ok = e.chain().focus().aiAccept().run()
    } else {
      const content = Array.from({ length: result.rows }, (_, row) => ({
        type: 'tableRow',
        content: Array.from({ length: result.columns }, (_, col) => ({
          type: row ? 'tableCell' : 'tableHeader',
          content: [
            {
              type: 'paragraph',
              content: row
                ? []
                : [
                    {
                      type: 'text',
                      text: result.headers[col] || 'Столбец ' + (col + 1),
                    },
                  ],
            },
          ],
        })),
      }))
      ok = e
        .chain()
        .focus()
        .aiReject()
        .insertContentAt({ from, to }, { type: 'table', content })
        .run()
    }
    if (!ok) {
      error.value = 'Здесь вставка недоступна.'
      return
    }
    messages.value.push({
      user: false,
      text: 'Изменения внесены. Их можно отменить в меню «Правка».',
    })
    proposal.value = undefined
    target = undefined
  }
  watch(writable, (canWrite) => {
    if (!canWrite && (pending.value || proposal.value)) discard()
  })
  onScopeDispose(() => {
    if (pending.value || proposal.value) discard()
  })
  return {
    extension,
    state: { messages, pending, prompt, proposal, replacing, error, ask, apply, discard },
  }
}
