import { computed, onScopeDispose, ref, shallowRef, watch, type Ref } from 'vue'
import type { Editor } from '@tiptap/vue-3'
import { VaulterAiCommands } from '@vaulter/ai-vue'
import * as v from 'valibot'
import { useWorkspace } from '~/composables/useWorkspace'
import { isDriveDenied } from './driveAdapter'

export const AI_MAX_PROMPT_LENGTH = 2000
export const AI_MAX_SELECTION_LENGTH = 8000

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

export type AiSelectionSnapshot = {
  doc: Editor['state']['doc']
  from: number
  to: number
  text: string
}

function readSelectionText(doc: Editor['state']['doc'], from: number, to: number): string {
  if (from >= to) return ''
  if (typeof (doc as { textBetween?: unknown }).textBetween !== 'function') return ''
  return doc.textBetween(from, to, ' ')
}

export function useDocumentAi(
  id: string,
  editor: Ref<Editor | undefined>,
  writable: Ref<boolean>,
  writeAccess: Ref<boolean> = writable,
) {
  const { api } = useWorkspace(null)
  const available = computed(() => writable.value && writeAccess.value)
  const prompt = ref('')
  const messages = ref<{ user: boolean; text: string }[]>([])
  const proposal = shallowRef<v.InferOutput<typeof Proposal>>()
  const pending = ref(false)
  const replacing = ref(false)
  const error = ref('')
  const capturedSelection = shallowRef<AiSelectionSnapshot>()
  let lastPrompt = ''
  let target: { doc: Editor['state']['doc']; from: number; to: number } | undefined

  const hasSelection = computed(() => {
    const snap = capturedSelection.value
    if (snap && editor.value && snap.doc === editor.value.state.doc) return snap.from < snap.to
    const sel = editor.value?.state.selection
    return !!sel && sel.from < sel.to
  })
  const scopeLabel = computed(() => (hasSelection.value ? 'Выделенный фрагмент' : 'Вставить у курсора'))

  function captureSelection() {
    const e = editor.value
    if (!e || !available.value) return undefined
    if (capturedSelection.value && (prompt.value || pending.value || proposal.value))
      return capturedSelection.value
    const { from, to } = e.state.selection
    const text = readSelectionText(e.state.doc, from, to)
    capturedSelection.value = { doc: e.state.doc, from, to, text }
    return capturedSelection.value
  }

  function clearSelection() {
    capturedSelection.value = undefined
  }

  const extension = VaulterAiCommands.configure({
    resourceId: id,
    defaultInsert: false,
    defaultFormat: 'plain-text',
    async completionResolver({ prompt, text, signal }) {
      if (!pending.value || !available.value || signal.aborted) throw new Error('Запрос отменён.')
      let response: unknown
      try {
        response = await api('document-ai', { id, prompt, selection: text }, signal)
      } catch (problem) {
        if (!signal.aborted && isDriveDenied(problem)) reset()
        throw problem
      }
      const result = v.parse(Proposal, response)
      if (signal.aborted || !pending.value || result.id !== id || !available.value)
        throw new Error('Документ недоступен для изменения.')
      proposal.value = result
      return result.tool === 'insert_text'
        ? result.text
        : 'Таблица ' + result.rows + ' × ' + result.columns
    },
    onSuccess({ response }) {
      if (!pending.value || !available.value) return
      pending.value = false
      messages.value.push({ user: false, text: response })
    },
    onError({ error: problem }) {
      if (!pending.value || !available.value) return
      pending.value = false
      proposal.value = undefined
      error.value = problem.message
    },
  })
  function ask() {
    const e = editor.value
    const text = prompt.value.trim()
    if (!text || !e || !available.value || pending.value || proposal.value) return
    if (text.length > AI_MAX_PROMPT_LENGTH) {
      error.value = 'Запрос не должен превышать 2 000 символов.'
      return
    }
    const snap = capturedSelection.value
    if (snap && snap.doc !== e.state.doc) {
      clearSelection()
      error.value = 'Документ изменился. Выберите фрагмент и повторите запрос.'
      return
    }
    const from = snap ? snap.from : e.state.selection.from
    const to = snap ? snap.to : e.state.selection.to
    const selectedText = snap ? snap.text : readSelectionText(e.state.doc, from, to)
    if (to - from > AI_MAX_SELECTION_LENGTH || selectedText.length > AI_MAX_SELECTION_LENGTH) {
      error.value = 'Выделите фрагмент до 8 000 символов.'
      return
    }
    if (snap && (e.state.selection.from !== from || e.state.selection.to !== to)) {
      e.commands.setTextSelection?.({ from, to })
    }
    error.value = ''
    lastPrompt = text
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
    if (!e || !available.value || !target || !result) return
    if (target.doc !== e.state.doc) {
      const savedPrompt = lastPrompt
      discard()
      if (!prompt.value.trim() && savedPrompt) prompt.value = savedPrompt
      capturedSelection.value = undefined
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
    capturedSelection.value = undefined
  }
  function reset() {
    if (pending.value || proposal.value) discard()
    clearSelection()
    prompt.value = ''
    messages.value = []
    lastPrompt = ''
    target = undefined
    replacing.value = false
    error.value = ''
  }
  watch(writeAccess, (allowed) => {
    if (!allowed) reset()
  }, { flush: 'sync' })
  watch(available, (canWrite) => {
    if (!canWrite && writeAccess.value && (pending.value || proposal.value)) {
      discard()
      if (!prompt.value) prompt.value = lastPrompt
    }
  }, { flush: 'sync' })
  onScopeDispose(reset)
  return {
    extension,
    state: {
      messages,
      pending,
      prompt,
      proposal,
      replacing,
      error,
      capturedSelection,
      hasSelection,
      scopeLabel,
      captureSelection,
      clearSelection,
      reset,
      ask,
      apply,
      discard,
    },
  }
}
