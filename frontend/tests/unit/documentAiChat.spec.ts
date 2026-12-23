import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, provide, ref } from 'vue'
import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import type { Editor } from '@tiptap/vue-3'
import { useDocumentAi } from '~/features/drive/useDocumentAi'
import { documentContext } from '~/features/drive/useDocumentSession'

const ydoc = vi.hoisted(() => ({ on: vi.fn(), off: vi.fn() }))
vi.mock('@tiptap/y-tiptap', async importOriginal => ({
  ...await importOriginal<typeof import('@tiptap/y-tiptap')>(),
  ySyncPluginKey: { getState: () => ({ doc: ydoc }) },
}))

vi.mock('~/composables/useWorkspace', () => ({
  useWorkspace: () => ({ api: vi.fn(), name: () => 'Анна' }),
}))

describe('V-AI · persistent document chat lifecycle via @vaulter/ai-vue', () => {
  it('creates session lazily, manages rules, applies proposal with confirm + openHistoryTarget, rejects cleanly, and resets on revocation', async () => {
    setActivePinia(createPinia())
    const lifecycle = new AbortController()
    const openHistoryTarget = vi.fn(async () => ({ status: 'opened' as const }))
    const refresh = vi.fn(async () => {})
    const sessionId = '00000000-0000-7000-8000-000000000010'
    const docId = '00000000-0000-7000-8000-000000000001'
    const revId = '00000000-0000-7000-8000-000000000099'

    let linked = false
    const proposal = { id: 'p1', tool: 'replace_block', text: '<b>100 000 руб.</b>', expected: '100 000 руб.', block_id: 'blk_1', status: 'pending' }
    const aiApi = {
      createChatSession: vi.fn(async () => ({
        session_id: sessionId,
        state: 'active',
        profile_revision: 'v1',
        last_seq: 0,
        title: 'Новый диалог',
        provider: { configured: true, connection: 'local', driver: 'local', model: 'vaulter-local-v1', hint: null },
        runs: [],
        tool_calls: [],
        messages: [],
        rules: [],
        summary: null,
      })),
      getChatSession: vi.fn(async () => ({
        session_id: sessionId,
        state: 'active',
        profile_revision: 'v1',
        last_seq: 2,
        title: 'Новый диалог',
        provider: { configured: true, connection: 'local', driver: 'local', model: 'vaulter-local-v1', hint: null },
        runs: [],
        tool_calls: [],
        messages: [{ message_id: 'a1', role: 'assistant', content: 'Готово предложение',
          proposal: { ...proposal, status: linked ? 'applied' : 'pending' },
          applied_revision_id: linked ? revId : null, applied_block_id: linked ? 'blk_1' : null,
        }],
        rules: [],
        summary: null,
      })),
      listChatSessions: vi.fn(async () => ({ sessions: [], next_cursor: null })),
      listChatProviders: vi.fn(async () => ({ providers: [{ id: 'local', label: 'Локальный', model: 'vaulter-local-v1', external: false, available: true }] })),
      updateChatSession: vi.fn(async (_id: string, input: { title?: string }) => ({
        session_id: sessionId, state: 'active', profile_revision: 'v1', last_seq: 2, title: input.title ?? 'Новый диалог',
        provider: { configured: true, connection: 'local', driver: 'local', model: 'vaulter-local-v1', hint: null },
        runs: [], tool_calls: [], messages: [], rules: [], summary: null,
      })),
      archiveChatSession: vi.fn(async () => ({ session_id: sessionId, state: 'archived' })),
      unarchiveChatSession: vi.fn(async () => ({ session_id: sessionId, state: 'active' })),
      deleteChatSession: vi.fn(async () => ({ session_id: sessionId, state: 'deleted' })),
      addChatRule: vi.fn(async (_sid: string, body: string) => ({ rule_id: 'r1', body, pinned: true })),
      updateChatRule: vi.fn(async () => ({ rule_id: 'r1', body: 'Сохраняй суммы', pinned: false })),
      deleteChatRule: vi.fn(async () => undefined),
      linkUpdate: vi.fn(async () => { linked = true }),
      rejectChatProposal: vi.fn(async () => ({ message_id: 'a1', status: 'rejected' })),
      postDocumentTurn: vi.fn(async (session_id: string, input: { messageId: string }) => ({
        session_id, user_message_id: input.messageId,
        assistant: {
          message_id: 'a1',
          role: 'assistant',
          content: 'Готово предложение',
          proposal,
          usage: { input_tokens: 40, cached_tokens: 0, output_tokens: 12, unknown_cost: false },
          provider: 'local',
          model: 'vaulter-local-v1',
        },
      })),
      connectChatEvents: () => ({ close: () => {}, closed: true, lastSeq: 0 }),
    }

    const fakeDoc = { content: { size: 100 }, textBetween: () => '100 000 руб.', resolve: () => ({ depth: 1, node: () => ({ attrs: { blockId: 'blk_1' } }) }), descendants: () => {} }
    const insertContentAt = vi.fn(() => ({ run: () => {
      ydoc.on.mock.calls.at(-1)?.[1](new Uint8Array([1, 2, 3]), null, ydoc, { local: true })
      return true
    } }))
    const editor = ref({
      state: { doc: fakeDoc, selection: { from: 1, to: 12 } },
      getText: () => 'Сумма 100 000 руб.',
      commands: { setTextSelection: vi.fn() },
      chain: () => ({ focus: () => ({ insertContentAt }) }),
    } as unknown as Editor)
    const writable = ref(true)
    let chat!: ReturnType<typeof useDocumentAi>['state']

    const Child = defineComponent({
      setup() {
        chat = useDocumentAi(docId, editor, writable).state
        return () => h('div')
      },
    })
    const Root = defineComponent({
      setup() {
        provide(documentContext, {
          adapter: { aiChat: () => aiApi, signal: lifecycle.signal } as never,
          current: () => ({
            node: { id: docId } as never,
            revision: { kind: 'document', nodeId: docId, type: 'vaulter/rich-text', mode: 'head', version: 2, head: { revisionId: null, version: 2, checkpointVersion: 2 }, pin: null, capabilities: ['read', 'redact'] },
          }),
          revisionFailed: false,
          refresh,
          denied: vi.fn(),
          openHistoryTarget,
        })
        return () => h(Child)
      },
    })

    const wrapper = mount(Root)
    await chat.loadThreadList()
    // Opening panel does NOT create an empty session in DB!
    expect(aiApi.createChatSession).not.toHaveBeenCalled()

    await chat.addRule('Сохраняй суммы')
    expect(aiApi.createChatSession).toHaveBeenCalledOnce()
    expect(chat.rules.value).toHaveLength(1)

    chat.syncDraft('Перепиши в деловом стиле')
    chat.ask()
    await flushPromises()
    expect(aiApi.postDocumentTurn).toHaveBeenCalledOnce()
    expect(chat.proposal.value?.tool).toBe('replace_block')

    chat.apply()
    chat.apply()
    await flushPromises()
    expect(insertContentAt).toHaveBeenCalledOnce()
    expect(insertContentAt).toHaveBeenCalledWith({ from: 1, to: 12 }, { type: 'text', text: proposal.text })
    expect(ydoc.off).toHaveBeenCalledWith('update', ydoc.on.mock.calls[0]?.[1])
    expect(aiApi.linkUpdate).toHaveBeenCalledWith(sessionId, 'a1',
      '039058c6f2c0cb492c533b0a4d14ef77cc0f78abccced5287d84a1a2011cfb81', expect.any(AbortSignal))

    const asstLine = chat.messages.value.find((m) => m.id === 'a1')!
    await chat.openHistoryForMessage(asstLine)
    expect(openHistoryTarget).toHaveBeenCalledWith({ revisionId: revId, blockId: 'blk_1' })

    linked = false
    proposal.expected = 'Другой фрагмент'
    chat.syncDraft('Повтори')
    chat.ask()
    await flushPromises()
    expect(chat.proposal.value?.tool).toBe('replace_block')
    chat.apply()
    expect(chat.error.value).toContain('Документ изменился')
    expect(insertContentAt).toHaveBeenCalledOnce()
    expect(aiApi.linkUpdate).toHaveBeenCalledOnce()

    chat.syncDraft('Личный черновик')
    lifecycle.abort()
    expect(chat.prompt.value).toBe('')
    expect(chat.rules.value).toEqual([])
    expect(chat.providers.value).toEqual([])
    expect(chat.sessions.value).toEqual([])
    expect(aiApi.rejectChatProposal).not.toHaveBeenCalled()

    // Revocation wipes state cleanly
    writable.value = false
    await flushPromises()
    expect(chat.sessionId.value).toBeNull()
    expect(chat.messages.value).toHaveLength(0)
    wrapper.unmount()
  })
})
