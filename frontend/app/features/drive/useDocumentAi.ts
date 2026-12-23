import { computed, inject, onScopeDispose, ref, shallowRef, watch, type Ref } from 'vue'
import type { Editor } from '@tiptap/vue-3'
import { useOfficeChat, VaulterAiCommands, type ChatMessage, type ChatProviderOption, type ChatRule, type ChatSessionSummary, type OfficeChatClient } from '@vaulter/ai-vue'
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
      if (node.type?.name === 'heading' && node.textContent.trim()) {
        headings.push(node.textContent.trim().slice(0, 80))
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
  const aiApi = docCtx?.adapter && typeof (docCtx.adapter as { aiChat?: unknown }).aiChat === 'function'
    ? docCtx.adapter.aiChat(id)
    : null
  const persistent = Boolean(aiApi)
  const officeChat = aiApi
    ? useOfficeChat(aiApi as unknown as OfficeChatClient, {
        resourceIds: [id],
        workspaceId: id,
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
    if (!officeChat || !aiApi) return
    try {
      await Promise.all([
        officeChat.loadSessions({ state: officeChat.showArchived.value ? 'archived' : 'active' }),
        officeChat.loadProviders(),
      ])
    } catch (caught) {
      if (isDriveDenied(caught)) reset()
    }
  }

  async function switchSession(targetSessionId: string) {
    if (!officeChat) return
    error.value = ''
    proposal.value = undefined
    activeProposalMessageId.value = null
    const draftKey = targetSessionId || '__new__'
    await officeChat.switchSession(targetSessionId, false)
    prompt.value = officeChat.draftsByThread.value[draftKey] ?? ''
  }

  function startNewThread() {
    if (!officeChat) {
      localMessages.value = []
      return
    }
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
    await officeChat.archiveSession(officeChat.sessionId.value)
    await officeChat.loadSessions({ state: officeChat.showArchived.value ? 'archived' : 'active' })
  }

  async function unarchiveThread() {
    if (!officeChat?.sessionId.value) return
    await officeChat.unarchiveSession(officeChat.sessionId.value)
    officeChat.showArchived.value = false
    await officeChat.loadSessions({ state: 'active' })
  }

  async function deleteThread() {
    if (!officeChat?.sessionId.value || deletingThread.value) return
    deletingThread.value = true
    try {
      await officeChat.deleteSession(officeChat.sessionId.value)
      proposal.value = undefined
      activeProposalMessageId.value = null
      prompt.value = ''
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
    if (!docCtx?.openHistoryTarget) return
    await docCtx.openHistoryTarget({
      revisionId: line.applied_revision_id ?? undefined,
      blockId: line.applied_block_id ?? undefined,
    })
  }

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
    prompt.value = ''
    pending.value = true

    if (!officeChat || !aiApi) {
      localMessages.value.push({ id: `u-${Date.now()}`, user: true, text })
      if (!e.commands.aiTextPrompt(text)) pending.value = false
      return
    }

    abortController?.abort()
    abortController = new AbortController()
    const signal = abortController.signal
    const userMsgId = crypto.randomUUID()
    void (async () => {
      try {
        const sid = await officeChat.ensureSession()
        if (signal.aborted || !available.value) return
        // Optimistically push user turn into thread transcript
        officeChat.messages.value = [
          ...officeChat.messages.value,
          { message_id: userMsgId, role: 'user', run_id: null, content: text },
        ]
        const result = await aiApi.postChatMessage(sid, {
          messageId: userMsgId,
          content: text,
          selection: selectedText ? { excerpt: selectedText, block_id: blockId ?? undefined } : null,
          document_text: typeof e.getText === 'function' ? e.getText() : '',
          outline: readOutline(e),
        }) as { assistant: { message_id: string; role: 'assistant'; content: string; proposal?: Record<string, unknown> | null; usage?: Record<string, unknown> | null; provider?: string; model?: string } }
        if (signal.aborted || !available.value) return
        const asst = result.assistant
        officeChat.messages.value = [
          ...officeChat.messages.value,
          {
            message_id: asst.message_id,
            role: 'assistant',
            run_id: null,
            content: asst.content,
            proposal: asst.proposal ?? null,
            usage: (asst.usage as AiChatLine['usage']) ?? null,
            provider: asst.provider ?? null,
            model: asst.model ?? null,
          },
        ]
        if (asst.proposal && typeof asst.proposal === 'object') {
          const parsed = v.safeParse(Proposal, { ...asst.proposal, provider: asst.provider ?? 'local' })
          if (parsed.success) {
            proposal.value = parsed.output
            activeProposalMessageId.value = asst.message_id
          }
        }
        void officeChat.loadSessions({ state: 'active' }).catch(() => {})
      } catch (caught) {
        if (!signal.aborted) {
          if (isDriveDenied(caught)) {
            reset()
          } else {
            error.value = caught instanceof Error ? caught.message : 'Не удалось получить ответ Vaulter AI.'
            if (!prompt.value) prompt.value = lastPrompt
          }
        }
      } finally {
        if (!signal.aborted) pending.value = false
      }
    })()
  }

  function discard() {
    abortController?.abort()
    abortController = null
    const e = editor.value
    if (pending.value && !persistent) e?.commands.aiAbort()
    else if (!persistent) e?.commands.aiReject()
    const rejectId = activeProposalMessageId.value
    if (rejectId && officeChat) {
      void officeChat.rejectProposalLink(rejectId).catch(() => {})
    }
    pending.value = false
    proposal.value = undefined
    activeProposalMessageId.value = null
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
    const { from, to, blockId } = target
    let ok = false
    if (persistent) {
      if (result.tool === 'insert_text' || result.tool === 'replace_block') {
        ok = e
          .chain()
          .focus()
          .insertContentAt(from !== to ? { from, to } : from, result.text)
          .run()
      } else {
        const content = Array.from({ length: result.rows }, (_, row) => ({
          type: 'tableRow',
          content: Array.from({ length: result.columns }, (_, col) => ({
            type: row ? 'tableCell' : 'tableHeader',
            content: [{ type: 'paragraph', content: row ? [] : [{ type: 'text', text: result.headers[col] || 'Столбец ' + (col + 1) }] }],
          })),
        }))
        ok = e.chain().focus().insertContentAt({ from, to }, { type: 'table', content }).run()
      }
    } else if (result.tool === 'insert_text' || result.tool === 'replace_block') {
      ok = e.chain().focus().aiAccept().run()
    } else {
      const content = Array.from({ length: result.rows }, (_, row) => ({
        type: 'tableRow',
        content: Array.from({ length: result.columns }, (_, col) => ({
          type: row ? 'tableCell' : 'tableHeader',
          content: [{ type: 'paragraph', content: row ? [] : [{ type: 'text', text: result.headers[col] || 'Столбец ' + (col + 1) }] }],
        })),
      }))
      ok = e.chain().focus().aiReject().insertContentAt({ from, to }, { type: 'table', content }).run()
    }

    if (!ok) {
      error.value = 'Здесь вставка недоступна.'
      return
    }

    const msgId = activeProposalMessageId.value
    const resolvedBlock = blockId ?? result.block_id ?? readBlockId(e, from)
    if (persistent && msgId && officeChat) {
      const revId = docCtx?.current()?.revision.head.revisionId ?? 'pending'
      void officeChat.confirmProposalLink(msgId, {
        applied_revision_id: revId,
        applied_block_id: resolvedBlock,
        command_id: crypto.randomUUID(),
      }).then(() => docCtx?.refresh()).catch(() => {})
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
    abortController?.abort()
    abortController = null
    if (pending.value || proposal.value) discard()
    clearSelection()
    prompt.value = ''
    localMessages.value = []
    if (officeChat) {
      officeChat.resetAll()
      officeChat.messages.value = []
    }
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
      hasOlder,
      loadingOlder,
      deletingThread,
      captureSelection,
      clearSelection,
      syncDraft,
      loadThreadList,
      switchSession,
      startNewThread,
      renameThread,
      archiveThread,
      unarchiveThread,
      deleteThread,
      addRule,
      updateRule,
      deleteRule,
      loadOlder,
      selectProvider,
      grantProviderConsent,
      openHistoryForMessage,
      reset,
      ask,
      apply,
      discard,
    },
  }
}
