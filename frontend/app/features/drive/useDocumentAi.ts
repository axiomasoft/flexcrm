import { ySyncPluginKey } from '@tiptap/y-tiptap'
import { sha256Hex } from '@vaulter/vue-collaboration'
import { computed, inject, onScopeDispose, ref, shallowRef, watch, type Ref } from 'vue'
import type { Editor } from '@tiptap/vue-3'
import { useOfficeChat, VaulterAiCommands, type ChatMessage, type ChatProviderOption, type ChatRule, type ChatSessionSummary } from '@vaulter/ai-vue'
import * as v from 'valibot'
import { useWorkspace } from '~/composables/useWorkspace'
import { isDriveDenied } from './driveAdapter'
import { documentContext } from './useDocumentSession'

export const AI_MAX_PROMPT_LENGTH = 2000
export const AI_MAX_SELECTION_LENGTH = 8000

const dimension = (max: number) => v.pipe(v.number(), v.integer(), v.minValue(1), v.maxValue(max))
const Proposal = v.intersect([
  v.object({ id: v.string(), provider: v.string() }),
  v.variant('tool', [
    v.object({
      tool: v.literal('insert_text'),
      text: v.pipe(v.string(), v.nonEmpty(), v.maxLength(16000)),
      block_id: v.optional(v.nullable(v.string())),
    }),
    v.object({
      tool: v.literal('replace_block'),
      text: v.pipe(v.string(), v.nonEmpty(), v.maxLength(16000)),
      expected: v.optional(v.string()),
      block_id: v.optional(v.nullable(v.string())),
    }),
    v.object({
      tool: v.literal('insert_table'),
      rows: dimension(30),
      columns: dimension(10),
      headers: v.pipe(v.array(v.pipe(v.string(), v.maxLength(80))), v.maxLength(10)),
      block_id: v.optional(v.nullable(v.string())),
    }),
  ]),
])

export type AiProposal = v.InferOutput<typeof Proposal>

export type AiChatLine = {
  id: string
  user: boolean
  text: string
  proposal?: Record<string, unknown> | null
  applied_revision_id?: string | null
  applied_block_id?: string | null
  usage?: { input_tokens?: number | null; cached_tokens?: number | null; output_tokens?: number | null; unknown_cost?: boolean } | null
  provider?: string | null
  model?: string | null
}

export type AiSelectionSnapshot = {
  doc: Editor['state']['doc']
  from: number
  to: number
  text: string
  blockId: string | null
}

function readSelectionText(doc: Editor['state']['doc'], from: number, to: number): string {
  if (from >= to) return ''
  if (typeof (doc as { textBetween?: unknown }).textBetween !== 'function') return ''
  return doc.textBetween(from, to, ' ')
}

function readBlockId(editor: Editor, pos: number): string | null {
  try {
    const resolved = editor.state.doc.resolve(Math.max(0, Math.min(editor.state.doc.content.size, pos)))
    for (let depth = resolved.depth; depth >= 1; depth--) {
      const id = resolved.node(depth).attrs?.blockId
      if (typeof id === 'string' && id.trim() !== '') return id
    }
  } catch {
    return null
  }
  return null
}

function readOutline(editor: Editor): string[] {
  const headings: string[] = []
  try {
    editor.state.doc.descendants((node) => {
      if (headings.length >= 20) return false
      if (node.type?.name === 'heading' && node.textContent.trim()) {
        headings.push(Array.from(node.textContent.trim()).slice(0, 80).join(''))
      }
    })
  } catch {
    return []
  }
  return headings
}

export function useDocumentAi(
  id: string,
  editor: Ref<Editor | undefined>,
  writable: Ref<boolean>,
  writeAccess: Ref<boolean> = writable,
) {
  const { api } = useWorkspace(null)
  const docCtx = inject(documentContext, undefined)
  const aiApi = docCtx?.adapter?.aiChat?.(id)
  const persistent = Boolean(aiApi)
  const officeChat = aiApi
    ? useOfficeChat(aiApi, {
        resourceIds: [id],
        workspaceId: aiApi.workspaceId,
        onSessionChange: cancelThread,
        onAccessInvalidated: () => { error.value = 'Диалог недоступен.' },
        autoLoadProposals: false,
      })
    : null

  const available = computed(() => writable.value && writeAccess.value)
  const prompt = ref('')
  const localMessages = ref<AiChatLine[]>([])
  const proposal = shallowRef<AiProposal>()
  const activeProposalMessageId = ref<string | null>(null)
  const pending = ref(false)
  const replacing = ref(false)
  const error = ref('')
  const capturedSelection = shallowRef<AiSelectionSnapshot>()
  const deletingThread = ref(false)
  let lastPrompt = ''
  let generation = 0
  let newDraft = false
  let retry: { key: string; messageId: string } | undefined
  const confirmations = new Set<AbortController>()
  let target: { doc: Editor['state']['doc']; from: number; to: number; blockId: string | null } | undefined
  let abortController: AbortController | null = null

  const messages = computed<AiChatLine[]>(() => {
    if (!officeChat) return localMessages.value
    if (!writeAccess.value || !officeChat.sessionId.value) return []
    return officeChat.messages.value
      .filter((m): m is Exclude<ChatMessage, { hidden: true }> => !m.hidden)
      .map((m) => ({
        id: m.message_id,
        user: m.role === 'user',
        text: m.content,
        proposal: m.proposal ?? null,
        applied_revision_id: m.applied_revision_id ?? null,
        applied_block_id: m.applied_block_id ?? null,
        usage: m.usage ?? null,
        provider: m.provider ?? null,
        model: m.model ?? null,
      }))
  })

  const sessions = computed<ChatSessionSummary[]>(() => officeChat?.sessions.value ?? [])
  const sessionId = computed<string | null>(() => officeChat?.sessionId.value ?? null)
  const sessionTitle = computed<string>(() => officeChat?.session.value?.title ?? 'Новый диалог')
  const showArchived = computed({
    get: () => officeChat?.showArchived.value ?? false,
    set: (val: boolean) => {
      if (officeChat) {
        officeChat.showArchived.value = val
        void officeChat.loadSessions({ state: val ? 'archived' : 'active' }).catch(() => {})
      }
    },
  })
  const rules = computed<ChatRule[]>(() => officeChat?.rules.value ?? [])
  const summary = computed(() => officeChat?.summary.value ?? null)
  const providers = computed<ChatProviderOption[]>(() => officeChat?.providers.value ?? [])
  const selectedProvider = computed(() => officeChat?.selectedProvider.value ?? 'local')
  const selectedModel = computed(() => officeChat?.selectedModel.value ?? 'vaulter-local-v1')
  const requiresReconsent = computed(() => officeChat?.requiresReconsent.value ?? false)
  const hasMoreSessions = computed(() => Boolean(officeChat?.sessionsNextCursor.value))
  const archived = computed(() => officeChat?.session.value?.state === 'archived')
  const hasOlder = computed(() => officeChat?.hasOlder.value ?? false)
  const loadingOlder = computed(() => officeChat?.loadingOlder.value ?? false)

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
    const blockId = readBlockId(e, from)
    capturedSelection.value = { doc: e.state.doc, from, to, text, blockId }
    return capturedSelection.value
  }

  function clearSelection() {
    capturedSelection.value = undefined
  }

  function syncDraft(nextValue: string) {
    prompt.value = nextValue
    if (officeChat) {
      const key = officeChat.sessionId.value ?? '__new__'
      officeChat.draftsByThread.value = { ...officeChat.draftsByThread.value, [key]: nextValue }
    }
  }

  const extension = VaulterAiCommands.configure({
    resourceId: id,
    defaultInsert: false,
    defaultFormat: 'plain-text',
    async completionResolver({ prompt: q, text, signal }) {
      if (!pending.value || !available.value || signal.aborted) throw new Error('Запрос отменён.')
      let response: unknown
      try {
        response = await api('document-ai', { id, prompt: q, selection: text }, signal)
      } catch (problem) {
        if (!signal.aborted && isDriveDenied(problem)) reset()
        throw problem
      }
      const result = v.parse(Proposal, response)
      if (signal.aborted || !pending.value || result.id !== id || !available.value)
        throw new Error('Документ недоступен для изменения.')
      proposal.value = result
      return result.tool === 'insert_text' || result.tool === 'replace_block'
        ? result.text
        : 'Таблица ' + result.rows + ' × ' + result.columns
    },
    onSuccess({ response }) {
      if (!pending.value || !available.value) return
      pending.value = false
      localMessages.value.push({ id: `local-${Date.now()}`, user: false, text: response })
    },
    onError({ error: problem }) {
      if (!pending.value || !available.value) return
      pending.value = false
      proposal.value = undefined
      error.value = problem.message
    },
  })

  async function loadThreadList() {
    if (!officeChat || !aiApi || !writeAccess.value) return
    const ticket = generation
    try {
      const [list] = await Promise.all([
        officeChat.loadSessions({ state: officeChat.showArchived.value ? 'archived' : 'active' }),
        officeChat.loadProviders(),
      ])
      const first = list.sessions[0]
      if (ticket === generation && first && !newDraft && !sessionId.value && !prompt.value && !pending.value && !showArchived.value)
        await switchSession(first.session_id)
    } catch (caught) {
      if (ticket !== generation) return
      if (isDriveDenied(caught)) reset()
      else error.value = 'Не удалось загрузить диалоги.'
    }
  }

  function cancelThread() {
    generation++
    for (const controller of confirmations) controller.abort()
    confirmations.clear()
    abortController?.abort()
    abortController = null
    prompt.value = ''
    lastPrompt = ''
    retry = undefined
    target = undefined
    pending.value = false
    replacing.value = false
    proposal.value = undefined
    activeProposalMessageId.value = null
    clearSelection()
  }

  async function switchSession(targetSessionId: string) {
    if (!officeChat || sessionId.value === targetSessionId) return
    error.value = ''
    newDraft = false
    const loading = officeChat.switchSession(targetSessionId, false)
    const ticket = generation
    try {
      await loading
      if (ticket === generation && !prompt.value) prompt.value = officeChat.draftsByThread.value[targetSessionId] ?? ''
    } catch {
      if (ticket === generation) error.value = 'Не удалось открыть диалог.'
    }
  }

  function startNewThread() {
    if (!officeChat) {
      localMessages.value = []
      return
    }
    newDraft = true
    if (showArchived.value) showArchived.value = false
    officeChat.startNewDraftThread()
    proposal.value = undefined
    activeProposalMessageId.value = null
    error.value = ''
    prompt.value = officeChat.draftsByThread.value.__new__ ?? ''
  }

  async function renameThread(title: string) {
    if (!officeChat?.sessionId.value || !title.trim()) return
    await officeChat.renameSession(officeChat.sessionId.value, title.trim())
  }

  async function archiveThread() {
    if (!officeChat?.sessionId.value) return
    const sid = officeChat.sessionId.value
    await officeChat.archiveSession(sid)
    if (sessionId.value !== sid) return
    startNewThread()
    await officeChat.loadSessions({ state: officeChat.showArchived.value ? 'archived' : 'active' })
  }

  async function unarchiveThread() {
    if (!officeChat?.sessionId.value) return
    const sid = officeChat.sessionId.value
    await officeChat.unarchiveSession(sid)
    if (sessionId.value !== sid) return
    officeChat.showArchived.value = false
    await officeChat.loadSessions({ state: 'active' })
  }

  async function deleteThread() {
    if (!officeChat?.sessionId.value || deletingThread.value) return
    deletingThread.value = true
    try {
      const sid = officeChat.sessionId.value
      await officeChat.deleteSession(sid)
      if (sessionId.value && sessionId.value !== sid) return
      await officeChat.loadSessions({ state: officeChat.showArchived.value ? 'archived' : 'active' })
    } finally {
      deletingThread.value = false
    }
  }

  async function addRule(body: string) {
    if (!officeChat || !body.trim()) return
    await officeChat.addRule(body.trim(), true)
  }

  async function updateRule(ruleId: string, patch: { body?: string; pinned?: boolean }) {
    if (!officeChat) return
    await officeChat.updateRule(ruleId, patch)
  }

  async function deleteRule(ruleId: string) {
    if (!officeChat) return
    await officeChat.deleteRule(ruleId)
  }

  async function loadMoreSessions() {
    const cursor = officeChat?.sessionsNextCursor.value
    if (officeChat && cursor && !officeChat.loadingSessions.value)
      await officeChat.loadSessions({ cursor, append: true, state: showArchived.value ? 'archived' : 'active' })
  }

  async function loadOlder() {
    if (!officeChat) return
    await officeChat.loadOlderMessages()
  }

  async function selectProvider(providerId: string, model: string, recipient: string | null, consented = false) {
    if (!officeChat) return
    await officeChat.selectProvider(providerId, model, recipient, consented)
  }

  async function grantProviderConsent(recipient: string) {
    if (!officeChat) return
    officeChat.grantConsent(recipient)
    if (officeChat.sessionId.value) {
      await officeChat.selectProvider(selectedProvider.value, selectedModel.value, recipient, true)
    }
  }

  async function openHistoryForMessage(line: AiChatLine) {
    if (!docCtx?.openHistoryTarget || !line.applied_revision_id || !writeAccess.value) return
    const outcome = await docCtx.openHistoryTarget({
      revisionId: line.applied_revision_id ?? undefined,
      blockId: line.applied_block_id ?? undefined,
    })
    if (outcome.status !== 'opened') error.value = 'Сохранённая правка недоступна.'
  }

  function ask() {
    const e = editor.value
    const text = prompt.value.trim()
    if (!text || !e || !available.value || pending.value || proposal.value || archived.value) return
    if (requiresReconsent.value || selectedProvider.value !== 'local' || selectedModel.value !== 'vaulter-local-v1') {
      error.value = 'Выбранная модель недоступна.'
      return
    }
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
    const blockId = snap ? snap.blockId : readBlockId(e, from)
    if (to - from > AI_MAX_SELECTION_LENGTH || selectedText.length > AI_MAX_SELECTION_LENGTH) {
      error.value = 'Выделите фрагмент до 8 000 символов.'
      return
    }
    if (snap && (e.state.selection.from !== from || e.state.selection.to !== to)) {
      e.commands.setTextSelection?.({ from, to })
    }
    error.value = ''
    lastPrompt = text
    target = { doc: e.state.doc, from, to, blockId }
    replacing.value = from !== to
    syncDraft('')
    pending.value = true

    if (!officeChat || !aiApi) {
      localMessages.value.push({ id: `u-${Date.now()}`, user: true, text })
      if (!e.commands.aiTextPrompt(text)) pending.value = false
      return
    }

    abortController?.abort()
    abortController = new AbortController()
    const signal = abortController.signal
    const currentText = e.getText?.() ?? ''
    const documentText = currentText.slice(0, 12000).replace(/[\uD800-\uDBFF]$/, '')
    const input = {
      content: text,
      selection: selectedText ? { excerpt: selectedText, block_id: blockId ?? undefined } : null,
      document_text: documentText,
      outline: readOutline(e),
    }
    const key = JSON.stringify(input)
    if (retry?.key !== key) retry = { key, messageId: crypto.randomUUID() }
    const messageId = retry.messageId
    void (async () => {
      try {
        const asst = await officeChat.postDocumentTurn({ ...input, signal, messageId })
        if (!asst || signal.aborted || !available.value) return
        retry = undefined
        if (currentText.length > documentText.length)
          error.value = 'Для ответа использованы начало документа и выделение, если оно было.'
        if (asst.proposal?.status === 'pending') {
          const parsed = v.safeParse(Proposal, { ...asst.proposal, provider: asst.provider })
          if (parsed.success) {
            proposal.value = parsed.output
            replacing.value = parsed.output.tool === 'replace_block'
            activeProposalMessageId.value = asst.message_id
          }
        }
        if (!proposal.value) clearSelection()
        void officeChat.refreshSession().catch(() => {})
        void officeChat.loadSessions({ state: 'active' }).catch(() => {})
      } catch (caught) {
        if (!signal.aborted) {
          if (isDriveDenied(caught)) {
            reset()
          } else {
            error.value = caught instanceof Error ? caught.message : 'Не удалось получить ответ Vaulter AI.'
            if (!prompt.value) syncDraft(lastPrompt)
          }
        }
      } finally {
        if (!signal.aborted) pending.value = false
      }
    })()
  }

  function discard(reject = true) {
    abortController?.abort()
    abortController = null
    const e = editor.value
    if (pending.value && !persistent) e?.commands.aiAbort()
    else if (!persistent) e?.commands.aiReject()
    const rejectId = activeProposalMessageId.value
    if (reject && rejectId && officeChat) {
      const ticket = generation
      void officeChat.rejectProposalLink(rejectId).catch(() => {
        if (ticket === generation) error.value = 'Не удалось сохранить отказ от правки.'
      })
    }
    pending.value = false
    proposal.value = undefined
    activeProposalMessageId.value = null
    target = undefined
  }

  function apply() {
    const e = editor.value
    const result = proposal.value
    if (!e || !available.value || !target || !result || retired?.aborted || e.isDestroyed) return
    if (target.doc !== e.state.doc || archived.value || (persistent && result.tool === 'replace_block' && (
      target.from >= target.to || result.expected !== readSelectionText(e.state.doc, target.from, target.to)
      || (result.block_id && result.block_id !== readBlockId(e, target.from))
    ))) {
      const savedPrompt = lastPrompt
      discard(false)
      if (!prompt.value.trim() && savedPrompt) syncDraft(savedPrompt)
      capturedSelection.value = undefined
      error.value = 'Документ изменился. Выберите место вставки и повторите запрос.'
      return
    }
    const { from, to } = target
    const ydoc = persistent ? ySyncPluginKey.getState(e.state)?.doc : undefined
    const updates: Uint8Array[] = []
    const capture = (bytes: Uint8Array, _origin: unknown, _doc: unknown, transaction: { local: boolean }) => {
      if (transaction.local) updates.push(bytes)
    }
    let ok = false
    ydoc?.on('update', capture)
    try {
      if (result.tool === 'insert_table') {
        const content = Array.from({ length: result.rows }, (_, row) => ({
          type: 'tableRow',
          content: Array.from({ length: result.columns }, (_, col) => ({
            type: row ? 'tableCell' : 'tableHeader',
            content: [{ type: 'paragraph', content: row ? [] : [{ type: 'text', text: result.headers[col] || 'Столбец ' + (col + 1) }] }],
          })),
        }))
        const chain = e.chain().focus()
        ok = (persistent ? chain : chain.aiReject()).insertContentAt(to, { type: 'table', content }).run()
      } else if (persistent) {
        const pos = result.tool === 'replace_block' ? { from, to } : to
        ok = e.chain().focus().insertContentAt(pos, { type: 'text', text: result.text }).run()
      } else {
        ok = e.chain().focus().aiAccept().run()
      }
    } catch {
      if (updates.length) {
        discard(false)
        error.value = 'Проверьте документ перед повторной правкой.'
      } else error.value = 'Здесь вставка недоступна.'
      return
    } finally {
      ydoc?.off('update', capture)
    }

    if (!ok && !updates.length) {
      error.value = 'Здесь вставка недоступна.'
      return
    }

    const msgId = activeProposalMessageId.value
    if (aiApi && officeChat && msgId && sessionId.value) {
      const sid = sessionId.value
      const unavailable = 'Правка внесена. Связь с историей пока не подтверждена.'
      if (updates.length === 1) {
        const linkController = new AbortController()
        confirmations.add(linkController)
        const signal = linkController.signal
        void aiApi.linkUpdate(sid, msgId, sha256Hex(updates[0]!), signal).then(async () => {
          if (signal.aborted || sessionId.value !== sid) return
          await Promise.all([docCtx?.refresh(), officeChat.refreshAfterMutation(sid)])
        }).catch(() => {
          if (!signal.aborted && sessionId.value === sid) error.value = unavailable
        }).finally(() => confirmations.delete(linkController))
      } else error.value = unavailable
    } else {
      localMessages.value.push({
        id: `ok-${Date.now()}`,
        user: false,
        text: 'Изменения внесены. Их можно отменить в меню «Правка».',
      })
    }
    proposal.value = undefined
    activeProposalMessageId.value = null
    target = undefined
    capturedSelection.value = undefined
  }

  function reset() {
    if (!persistent && (pending.value || proposal.value)) discard(false)
    cancelThread()
    newDraft = false
    localMessages.value = []
    officeChat?.resetAll()
    error.value = ''
  }

  watch(() => docCtx?.current()?.revision.head.revisionId, () => {
    if (writeAccess.value && sessionId.value && messages.value.some(m => m.proposal?.status === 'applied' && !m.applied_revision_id))
      void officeChat?.refreshSession().catch(() => {})
  })
  watch(archived, value => { if (value) discard(false) })
  watch(messages, lines => {
    if (!activeProposalMessageId.value) return
    const line = lines.find(m => m.id === activeProposalMessageId.value)
    if (line?.proposal?.status !== 'pending') discard(false)
  })
  watch(writeAccess, (allowed) => {
    if (!allowed) reset()
  }, { flush: 'sync' })
  watch(available, (canWrite) => {
    if (!canWrite && writeAccess.value && (pending.value || proposal.value)) {
      discard(false)
      if (!prompt.value) syncDraft(lastPrompt)
    }
  }, { flush: 'sync' })
  const retired = docCtx?.adapter?.signal
  retired?.addEventListener('abort', reset, { once: true })
  onScopeDispose(() => {
    retired?.removeEventListener('abort', reset)
    reset()
  })

  function guarded<Args extends unknown[]>(operation: (...args: Args) => Promise<void>) {
    return async (...args: Args) => {
      const ticket = generation
      error.value = ''
      try {
        await operation(...args)
      } catch (problem) {
        if (ticket !== generation) return
        if (isDriveDenied(problem)) reset()
        error.value = 'Действие недоступно. Обновите диалог и повторите попытку.'
      }
    }
  }

  return {
    extension,
    state: {
      persistent,
      messages,
      pending,
      prompt,
      proposal,
      replacing,
      error,
      capturedSelection,
      hasSelection,
      scopeLabel,
      sessions,
      sessionId,
      sessionTitle,
      showArchived,
      rules,
      summary,
      providers,
      selectedProvider,
      selectedModel,
      requiresReconsent,
      archived,
      hasOlder,
      hasMoreSessions,
      loadMoreSessions: guarded(loadMoreSessions),
      loadingOlder,
      deletingThread,
      captureSelection,
      clearSelection,
      syncDraft,
      loadThreadList,
      switchSession,
      startNewThread,
      renameThread: guarded(renameThread),
      archiveThread: guarded(archiveThread),
      unarchiveThread: guarded(unarchiveThread),
      deleteThread: guarded(deleteThread),
      addRule: guarded(addRule),
      updateRule: guarded(updateRule),
      deleteRule: guarded(deleteRule),
      loadOlder: guarded(loadOlder),
      selectProvider: guarded(selectProvider),
      grantProviderConsent: guarded(grantProviderConsent),
      openHistoryForMessage: guarded(openHistoryForMessage),
      reset,
      ask,
      apply,
      discard,
    },
  }
}
