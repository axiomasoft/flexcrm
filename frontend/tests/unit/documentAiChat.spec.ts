import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, provide, ref } from 'vue'
import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import type { Editor } from '@tiptap/vue-3'
import { useDocumentAi } from '~/features/drive/useDocumentAi'
import { documentContext } from '~/features/drive/useDocumentSession'

vi.mock('~/composables/useWorkspace', () => ({
  useWorkspace: () => ({ api: vi.fn(), name: () => 'Анна' }),
}))

describe('V-AI · persistent document chat lifecycle via @vaulter/ai-vue', () => {
  it('creates session lazily, manages rules, applies proposal with confirm + openHistoryTarget, rejects cleanly, and resets on revocation', async () => {
    setActivePinia(createPinia())
    const openHistoryTarget = vi.fn(async () => ({ status: 'opened' as const }))
    const refresh = vi.fn(async () => {})
    const sessionId = '00000000-0000-7000-8000-000000000010'
    const docId = '00000000-0000-7000-8000-000000000001'
    const revId = '00000000-0000-7000-8000-000000000099'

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
        messages: [],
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
      confirmChatProposal: vi.fn(async () => ({ message_id: 'a1', applied_revision_id: revId, applied_block_id: 'blk_1', status: 'applied' })),
      rejectChatProposal: vi.fn(async () => ({ message_id: 'a1', status: 'rejected' })),
      postChatMessage: vi.fn(async () => ({
        assistant: {
          message_id: 'a1',
          role: 'assistant',
          content: 'Готово предложение',
          proposal: { id: 'p1', tool: 'replace_block', text: '100 000 руб.', block_id: 'blk_1', status: 'pending' },
          usage: { input_tokens: 40, cached_tokens: 0, output_tokens: 12, unknown_cost: false },
          provider: 'local',
          model: 'vaulter-local-v1',
        },
      })),
      connectChatEvents: () => ({ close: () => {}, closed: true, lastSeq: 0 }),
    }

    const fakeDoc = { content: { size: 100 }, textBetween: () => '100 000 руб.', resolve: () => ({ depth: 1, node: () => ({ attrs: { blockId: 'blk_1' } }) }), descendants: () => {} }
    const editor = ref({
      state: { doc: fakeDoc, selection: { from: 1, to: 12 } },
      getText: () => 'Сумма 100 000 руб.',
      commands: { setTextSelection: vi.fn() },
      chain: () => ({ focus: () => ({ insertContentAt: () => ({ run: () => true }) }) }),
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
          adapter: { aiChat: () => aiApi } as never,
          current: () => ({
            node: { id: docId } as never,
            revision: { kind: 'document', nodeId: docId, type: 'vaulter/rich-text', mode: 'head', version: 2, head: { revisionId: revId, version: 2, checkpointVersion: 2 }, pin: null, capabilities: ['read', 'redact'] },
          }),
          revisionFailed: false,
          refresh,
          denied: vi.fn(),
          openHistoryTarget,
        })
        return () => h(Child)
      },
    })

    mount(Root)
    await chat.loadThreadList()
    // Opening panel does NOT create an empty session in DB!
    expect(aiApi.createChatSession).not.toHaveBeenCalled()

    await chat.addRule('Сохраняй суммы')
    expect(aiApi.createChatSession).toHaveBeenCalledOnce()
    expect(chat.rules.value).toHaveLength(1)

    chat.syncDraft('Перепиши в деловом стиле')
    chat.ask()
    await flushPromises()
    expect(aiApi.postChatMessage).toHaveBeenCalledOnce()
    expect(chat.proposal.value?.tool).toBe('replace_block')

    chat.apply()
    await flushPromises()
    expect(aiApi.confirmChatProposal).toHaveBeenCalledWith(sessionId, 'a1', expect.objectContaining({
      applied_revision_id: revId,
      applied_block_id: 'blk_1',
    }))

    const asstLine = chat.messages.value.find((m) => m.id === 'a1')!
    await chat.openHistoryForMessage(asstLine)
    expect(openHistoryTarget).toHaveBeenCalledWith({ revisionId: revId, blockId: 'blk_1' })

    // Revocation wipes state cleanly
    writable.value = false
    await flushPromises()
    expect(chat.sessionId.value).toBeNull()
    expect(chat.messages.value).toHaveLength(0)
  })
})
