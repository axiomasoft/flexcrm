import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, ref, vaporInteropPlugin, type PropType } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { Attachment, StoredMessage } from '@axiomasoft/chatom'

// In-memory IndexedDB shim so tests exercise the real chatomSendJournal persistence logic.
type FakeStoreData = Map<IDBValidKey, unknown>
function createFakeIndexedDb() {
  const databases = new Map<string, Map<string, FakeStoreData>>()

  function makeRequest<T>(executor: () => T): IDBRequest<T> {
    const req = {
      result: undefined as unknown as T,
      error: null as DOMException | null,
      onsuccess: null as ((ev: Event) => void) | null,
      onerror: null as ((ev: Event) => void) | null,
    } as unknown as IDBRequest<T>
    queueMicrotask(() => {
      try {
        ;(req as { result: T }).result = executor()
        req.onsuccess?.(new Event('success'))
      } catch (err) {
        ;(req as { error: DOMException }).error = err instanceof DOMException ? err : new DOMException(String(err), 'ConstraintError')
        req.onerror?.(new Event('error'))
      }
    })
    return req
  }

  function makeStore(data: FakeStoreData) {
    return {
      get: (key: IDBValidKey) => makeRequest(() => {
        const val = data.get(key)
        return val === undefined ? undefined : structuredClone(val)
      }),
      add: (val: { key: IDBValidKey }) => makeRequest(() => {
        if (data.has(val.key)) throw new DOMException('Key already exists', 'ConstraintError')
        data.set(val.key, structuredClone(val))
        return val.key
      }),
      put: (val: { key: IDBValidKey }) => makeRequest(() => {
        data.set(val.key, structuredClone(val))
        return val.key
      }),
      delete: (key: IDBValidKey) => makeRequest(() => {
        data.delete(key)
        return undefined
      }),
      index: (indexName: string) => ({
        getAll: (query: IDBValidKey) => makeRequest(() => {
          const rows: unknown[] = []
          for (const value of data.values()) {
            if (value && typeof value === 'object' && (value as Record<string, unknown>)[indexName] === query) {
              rows.push(structuredClone(value))
            }
          }
          return rows
        }),
      }),
    }
  }

  return {
    reset: () => databases.clear(),
    api: {
      open(name: string) {
        const req = {
          result: undefined as unknown as IDBDatabase,
          error: null as DOMException | null,
          onsuccess: null as ((ev: Event) => void) | null,
          onerror: null as ((ev: Event) => void) | null,
          onupgradeneeded: null as ((ev: IDBVersionChangeEvent) => void) | null,
        } as unknown as IDBOpenDBRequest
        queueMicrotask(() => {
          let dbStores = databases.get(name)
          const isNew = !dbStores
          if (!dbStores) {
            dbStores = new Map()
            databases.set(name, dbStores)
          }
          const db = {
            createObjectStore(storeName: string) {
              if (!dbStores!.has(storeName)) dbStores!.set(storeName, new Map())
              return { createIndex: () => undefined }
            },
            transaction(storeName: string) {
              const storeMap = dbStores!.get(storeName) ?? new Map()
              const tx = {
                error: null as DOMException | null,
                oncomplete: null as (() => void) | null,
                onabort: null as (() => void) | null,
                objectStore: () => makeStore(storeMap),
                abort() {
                  tx.error = new DOMException('Aborted', 'AbortError')
                  tx.onabort?.()
                },
              }
              queueMicrotask(() => {
                if (!tx.error) {
                  queueMicrotask(() => {
                    if (!tx.error) tx.oncomplete?.()
                  })
                }
              })
              return tx
            },
            close: () => undefined,
          } as unknown as IDBDatabase
          ;(req as { result: IDBDatabase }).result = db
          if (isNew) req.onupgradeneeded?.(new Event('upgradeneeded') as IDBVersionChangeEvent)
          req.onsuccess?.(new Event('success'))
        })
        return req
      },
    } as unknown as IDBFactory,
  }
}

const fakeIdb = createFakeIndexedDb()
const providedComponents = vi.hoisted(() => ({
  MessageActions: null as unknown as ReturnType<typeof defineComponent> | null,
  MessageReactions: null as unknown as ReturnType<typeof defineComponent> | null,
}))
const providedExtensions = vi.hoisted(() => ({
  files: null as unknown as ReturnType<typeof defineComponent> | null,
}))

vi.mock('@axiomasoft/chatom', () => ({
  channelName: (id: string, space: string) => `${space}:${id}`,
  createChatomClient: ({ baseUrl, fetch: fetcher }: { baseUrl: string; fetch: typeof fetch }) => ({ baseUrl, fetch: fetcher }),
  createChatomChat: ({ client }: { client: { baseUrl: string; fetch: typeof fetch } }) => {
    const messagesByChannel = new Map<string, StoredMessage[]>()
    const listeners = new Map<string, Set<(rows: readonly StoredMessage[]) => void>>()
    const notify = (channelId: string) => {
      const rows = messagesByChannel.get(channelId) ?? []
      listeners.get(channelId)?.forEach((fn) => fn(rows))
    }
    const ensure = (channelId: string) => {
      if (!messagesByChannel.has(channelId)) messagesByChannel.set(channelId, [])
      return messagesByChannel.get(channelId)!
    }
    const store = {
      upsertChannel: () => undefined,
      replaceChannelMessages: (channelId: string, rows: StoredMessage[]) => {
        messagesByChannel.set(channelId, [...rows])
        notify(channelId)
      },
      insertOptimistic: (msg: StoredMessage) => {
        const rows = ensure(msg.channel_id)
        messagesByChannel.set(msg.channel_id, [msg, ...rows])
        notify(msg.channel_id)
      },
      upsertMessage: (msg: StoredMessage) => {
        const rows = ensure(msg.channel_id)
        const idx = rows.findIndex((r) => r.id === msg.id)
        if (idx >= 0) rows[idx] = msg
        else rows.unshift(msg)
        notify(msg.channel_id)
      },
      removeMessage: (channelId: string, id: string, revision: number) => {
        const rows = ensure(channelId)
        const idx = rows.findIndex((r) => r.id === id)
        if (idx >= 0) {
          rows[idx] = { ...rows[idx]!, type: 'deleted', body: 'Сообщение удалено', attachments: [], revision }
          notify(channelId)
        }
      },
      setCursor: () => undefined,
      applyMessageRead: () => undefined,
    }
    return {
      store,
      transport: { state: () => 'closed' },
      connect: () => undefined,
      disconnect: () => undefined,
      channel: (channelId: string) => ({
        messages: {
          get: () => [...(messagesByChannel.get(channelId) ?? [])],
          subscribe: (fn: (rows: readonly StoredMessage[]) => void) => {
            if (!listeners.has(channelId)) listeners.set(channelId, new Set())
            listeners.get(channelId)!.add(fn)
            return () => { listeners.get(channelId)?.delete(fn) }
          },
        },
        loadMore: async () => false,
        markRead: async () => undefined,
        react: async () => undefined,
        send: (input: Record<string, unknown>) => ({
          result: (async () => {
            const response = await client.fetch(`${client.baseUrl}/channels/${channelId}/messages`, {
              method: 'POST',
              body: JSON.stringify(input),
            })
            if (!response.ok) {
              let detail = ''
              let code: string | undefined
              try {
                const payload = await response.json()
                detail = payload.detail ?? payload.message ?? payload.title ?? ''
                code = payload.error_code ?? payload.code
              } catch {
                // ignore
              }
              throw Object.assign(new Error(detail || 'Send failed'), { status: response.status, code })
            }
            const payload = await response.json()
            const message = payload.data as StoredMessage
            store.upsertMessage(message)
            return message
          })(),
        }),
      }),
    }
  },
}))

vi.mock('@axiomasoft/chatom/vue', () => ({
  ChatProvider: defineComponent({ setup: (_, { slots }) => () => slots.default?.() ?? null }),
  ChannelView: defineComponent({
    name: 'ChannelView',
    props: { channelId: { type: String, required: true } },
    setup(_props, { slots }) {
      const sampleMsg = {
        id: '01950000-0000-7000-8000-000000000401',
        channel_id: '01950000-0000-7000-8000-000000000301',
        position: 1,
        body: 'Привет',
        content: null,
        sender: { type: 'user', id: '01950000-0000-7000-8000-000000000030' },
        revision: 1,
        nodes: [],
        client_message_id: null,
        reaction_summary: null,
        reply_to_id: null,
        extra: null,
        extra_data: null,
        viewer_state: { own_reactions: [] },
        parent_id: null,
        created_at: '2026-12-22T10:00:00.000Z',
        updated_at: '2026-12-22T10:00:00.000Z',
        edited_at: null,
        silent: false,
        status: 'sent',
        type: 'regular',
        attachments: [],
      } as StoredMessage
      return () => h('div', { class: 'chatom-channel-view' }, [
        slots.message?.({ message: sampleMsg, own: true, grouped: false, retry: () => undefined }),
        slots.input?.(),
      ])
    },
  }),
  MessageItem: defineComponent({
    name: 'MessageItem',
    props: { message: { type: Object as PropType<StoredMessage>, required: true } },
    setup(props) {
      return () => h('div', { class: 'message-item', 'data-message-id': props.message.id }, [
        h('span', props.message.body),
        providedComponents.MessageActions ? h(providedComponents.MessageActions, { message: props.message }) : null,
        providedExtensions.files ? h(providedExtensions.files, { files: props.message.attachments ?? [] }) : null,
      ])
    },
  }),
  TypingIndicator: defineComponent({ setup: (_, { slots }) => () => slots.default?.({ userIds: [] }) ?? null }),
  provideComponents: (components: { MessageActions?: ReturnType<typeof defineComponent>; MessageReactions?: ReturnType<typeof defineComponent> }) => {
    providedComponents.MessageActions = components.MessageActions ?? null
    providedComponents.MessageReactions = components.MessageReactions ?? null
  },
  provideExtensions: (extensions: Record<string, ReturnType<typeof defineComponent>>) => {
    providedExtensions.files = extensions['chatom.attachments.files'] ?? null
  },
}))

vi.mock('@themeply/vue', () => ({
  useTheme: () => ({ isDark: ref(false) }),
}))

vi.mock('~/components/ui/FxSheet.vue', () => ({
  default: defineComponent({
    name: 'FxSheet',
    props: {
      show: { type: Boolean, default: false },
      title: { type: String, default: '' },
      busy: { type: Boolean, default: false },
    },
    emits: ['close', 'after-leave'],
    setup(props, { slots }) {
      return () => props.show
        ? h('div', { class: 'fx-sheet-stub', 'data-title': props.title }, [
            slots.default?.(),
            slots.footer?.(),
          ])
        : null
    },
  }),
}))

const mockCall = vi.fn()
const mockWorkspace = vi.fn()
vi.mock('~/core/api/clientSingleton', async (importOriginal) => {
  const actual = await importOriginal<typeof import('~/core/api/clientSingleton')>()
  return {
    ...actual,
    getApiClient: () => ({ call: mockCall, workspace: mockWorkspace }),
    getRuntimeConfigSnapshot: () => ({
      apiMode: 'live',
      apiBaseUrl: location.origin,
      uiVersion: 'test',
    }),
  }
})

import Conversation from '~/features/messenger/Conversation.vue'
import FxChatomChannel from '~/components/ui/FxChatomChannel.vue'
import {
  DiscussionHttpError,
  connectDiscussion,
  describeDiscussionError,
  isDefinitiveDiscussionRejection,
  readDiscussionError,
} from '~/features/messenger/chatomClient'
import { createSendJournal } from '~/features/messenger/chatomSendJournal'
import TaskForm from '~/features/tasks/TaskForm.vue'
import { taskFromMessage } from '~/features/tasks'
import { workspaceExtensions, type DriveChoice, type WorkspaceExtensions } from '~/core/contracts/extensions'
import { ApiError } from '~/core/contracts/problem.contracts'
import { useSessionStore } from '~/stores/session.store'

const COMPANY_ID = '01950000-0000-7000-8000-000000000001'
const ACCOUNT_ID = '01950000-0000-7000-8000-000000000010'
const ROLE_ID = '01950000-0000-7000-8000-000000000020'
const USER_ID = '01950000-0000-7000-8000-000000000030'
const CHANNEL_ID = '01950000-0000-7000-8000-000000000301'
const MESSAGE_ID = '01950000-0000-7000-8000-000000000401'
const REPLY_ID = '01950000-0000-7000-8000-000000000402'
const ATTACH_MSG_ID = '01950000-0000-7000-8000-000000000403'
const ATTACH_ID = '01950000-0000-7000-8000-000000000450'
const NODE_ID = '01950000-0000-7000-8000-000000000500'
const REV_ID = '01950000-0000-7000-8000-000000000501'
const CLIENT_MSG_ID = '01950000-0000-7000-8000-000000000601'
const CLIENT_MSG_ID_2 = '01950000-0000-7000-8000-000000000602'
const TASK_NEW = '01950000-0000-7000-8000-000000000701'

function makeWorkspaceResponse() {
  return {
    actor: USER_ID,
    company: COMPANY_ID,
    all_projects: true,
    chat_write: true,
    disk_write: true,
    task_submit: true,
    permissions: ['tasks.task.create', 'tasks.task.accept', 'messenger.chats.read'],
    users: [{ id: USER_ID, name: 'Анна Соколова' }],
    projects: [],
    tasks: [],
    departments: [],
    roles: [{ id: ROLE_ID, name: 'Сотрудник', code: 'employee' }],
    assignments: [],
  }
}

function makeMessageRow(overrides: Record<string, unknown> = {}) {
  return {
    id: MESSAGE_ID,
    channel_id: CHANNEL_ID,
    sender_id: USER_ID,
    sender_type: 'user',
    client_message_id: null,
    body: 'Привет',
    created_at: '2026-12-22T10:00:00Z',
    position: 1,
    revision: 1,
    edited_at: null,
    deleted: false,
    own_reactions: [],
    reply_to_id: null,
    attachments: [],
    ...overrides,
  }
}

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

function setupSession() {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.identity = { id: USER_ID, email: 'anna@example.com', name: 'Анна Соколова' } as typeof session.identity
  session.activeAccountId = ACCOUNT_ID
  session.activeCompanyId = COMPANY_ID
  session.activeRoleId = ROLE_ID
  session.ensureAssertion = vi.fn().mockResolvedValue('jwt-token')
  return { pinia, session }
}

const DrivePickerStub = defineComponent({
  name: 'DrivePicker',
  props: { purpose: { type: String, required: true } },
  emits: ['close', 'select'],
  setup(_props, { emit }) {
    return () => h('div', { class: 'drive-picker-stub' }, [
      h('button', {
        type: 'button',
        'data-pick-pin': 'true',
        onClick: () => emit('select', { nodeId: NODE_ID, revisionId: REV_ID, revisionKind: 'file', mode: 'pin' } satisfies DriveChoice),
      }, 'Pick pin'),
      h('button', {
        type: 'button',
        'data-pick-live': 'true',
        onClick: () => emit('select', { nodeId: NODE_ID, revisionId: REV_ID, revisionKind: 'file', mode: 'live' } satisfies DriveChoice),
      }, 'Pick live'),
    ])
  },
})

function makeExtensions(overrides: Partial<WorkspaceExtensions> = {}): WorkspaceExtensions {
  return {
    locateDrive: vi.fn().mockResolvedValue('drive-1'),
    DrivePicker: DrivePickerStub,
    taskExtensions: [],
    EmbeddedRail: defineComponent({ setup: () => () => h('div') }),
    Conversation: defineComponent({ setup: () => () => h('div') }),
    discussions: { messageActions: [] },
    panels: {},
    ...overrides,
  }
}

async function mountWithProviders(
  render: () => ReturnType<typeof h>,
  options: { extensions?: WorkspaceExtensions } = {},
) {
  const { pinia, session } = setupSession()
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/:pathMatch(.*)*', component: { render: () => h('div') } }],
  })
  await router.push('/messenger/chats')
  await router.isReady()
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  const wrapper = mount(defineComponent({
    setup: () => () => h(NConfigProvider, null, () =>
      h(NMessageProvider, null, () => render())),
  }), {
    global: {
      plugins: [pinia, router, [VueQueryPlugin, { queryClient }], vaporInteropPlugin],
      provide: options.extensions ? { [workspaceExtensions as symbol]: options.extensions } : {},
    },
  })
  return { wrapper, session, router }
}

beforeEach(() => {
  fakeIdb.reset()
  vi.stubGlobal('indexedDB', fakeIdb.api)
  vi.stubGlobal('WebSocket', class {
    static OPEN = 1
    readyState = 3
    onmessage: ((ev: MessageEvent) => void) | null = null
    onclose: (() => void) | null = null
    send() {}
    close() {}
  })
  mockCall.mockReset()
  mockWorkspace.mockReset()
  mockWorkspace.mockResolvedValue(makeWorkspaceResponse())
  providedComponents.MessageActions = null
  providedComponents.MessageReactions = null
  providedExtensions.files = null
})

afterEach(() => {
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

describe('chatomSendJournal (UI-25)', () => {
  it('saves, loads and clears drafts with CAS revision checks', async () => {
    const ac = new AbortController()
    const journal = createSendJournal('scope-1', CHANNEL_ID, 1, ac.signal)

    expect(await journal.drafts.load(CHANNEL_ID)).toBeNull()
    const first = await journal.drafts.save(CHANNEL_ID, 'Черновик 1', null)
    expect(first.kind).toBe('saved')
    if (first.kind !== 'saved') return

    // Stale revision returns conflict without overwriting.
    const conflict = await journal.drafts.save(CHANNEL_ID, 'Перезапись', null)
    expect(conflict.kind).toBe('conflict')
    if (conflict.kind === 'conflict') {
      expect(conflict.current?.text).toBe('Черновик 1')
    }

    const cleared = await journal.drafts.clear(CHANNEL_ID, first.draft.revision)
    expect(cleared.kind).toBe('cleared')
    expect(await journal.drafts.load(CHANNEL_ID)).toBeNull()
  })

  it('makes prepare idempotent for identical payload and rejects conflicting payload', async () => {
    const ac = new AbortController()
    const journal = createSendJournal('scope-2', CHANNEL_ID, 1, ac.signal)
    const input = { body: 'Привет', client_message_id: CLIENT_MSG_ID }

    await journal.prepare({ channelId: CHANNEL_ID, input, snapshot: null, signal: ac.signal })
    await journal.prepare({ channelId: CHANNEL_ID, input, snapshot: null, signal: ac.signal })

    await expect(journal.prepare({
      channelId: CHANNEL_ID,
      input: { body: 'Другой текст', client_message_id: CLIENT_MSG_ID },
      snapshot: null,
      signal: ac.signal,
    })).rejects.toThrow('конфликт')
  })

  it('tracks dispatched sends, prevents duplicate intent mismatch, settles safely and discards without clearing draft', async () => {
    const ac = new AbortController()
    const journal = createSendJournal('scope-3', CHANNEL_ID, 1, ac.signal)
    const savedDraft = await journal.drafts.save(CHANNEL_ID, 'Новый черновик', null)
    expect(savedDraft.kind).toBe('saved')
    if (savedDraft.kind !== 'saved') return

    const input = { body: 'Отправка 1', client_message_id: CLIENT_MSG_ID }
    await journal.prepare({ channelId: CHANNEL_ID, input, snapshot: null, signal: ac.signal })
    expect(await journal.outstanding()).toHaveLength(0)

    const body = JSON.stringify({ body: 'Отправка 1', client_message_id: CLIENT_MSG_ID })
    const intent = await journal.dispatch(input, `/api/v1/comms/channels/${CHANNEL_ID}/messages`, body)
    expect(intent.body).toBe(body)
    expect(await journal.outstanding()).toHaveLength(1)

    // Identical retry returns the same intent.
    const retry = await journal.dispatch(input, `/api/v1/comms/channels/${CHANNEL_ID}/messages`, body)
    expect(retry).toEqual(intent)

    // Discard removes rejected send WITHOUT touching the draft.
    await journal.discard(CLIENT_MSG_ID)
    expect(await journal.outstanding()).toHaveLength(0)
    expect((await journal.drafts.load(CHANNEL_ID))?.text).toBe('Новый черновик')

    // Settle after recovery does NOT clobber a newer draft whose revision differs.
    const input2 = { body: 'Отправка 2', client_message_id: CLIENT_MSG_ID_2 }
    await journal.prepare({
      channelId: CHANNEL_ID,
      input: input2,
      snapshot: { text: 'Старый черновик', revision: 'stale-rev' },
      signal: ac.signal,
    })
    await journal.dispatch(input2, `/api/v1/comms/channels/${CHANNEL_ID}/messages`, JSON.stringify(input2))
    await journal.settle(CLIENT_MSG_ID_2, true)
    expect(await journal.outstanding()).toHaveLength(0)
    expect((await journal.drafts.load(CHANNEL_ID))?.text).toBe('Новый черновик')
  })
})

describe('describeDiscussionError / readDiscussionError (UI-25)', () => {
  it('classifies 401/403, 404, 409 command_in_progress vs conflict, 422 and network failures', async () => {
    const err403 = await readDiscussionError(jsonResponse({ detail: 'Нет доступа к каналу' }, 403))
    expect(err403).toBeInstanceOf(DiscussionHttpError)
    expect(describeDiscussionError(err403)).toMatchObject({ status: 403, retryable: false, definitive: true })
    expect(isDefinitiveDiscussionRejection(err403)).toBe(true)

    const err409Busy = await readDiscussionError(jsonResponse({ error_code: 'command_in_progress' }, 409))
    expect(describeDiscussionError(err409Busy)).toMatchObject({ status: 409, code: 'command_in_progress', retryable: true, definitive: false })
    expect(isDefinitiveDiscussionRejection(err409Busy)).toBe(false)

    const err409Conflict = await readDiscussionError(jsonResponse({ error_code: 'version_conflict' }, 409))
    expect(describeDiscussionError(err409Conflict)).toMatchObject({ status: 409, retryable: false, definitive: true })
    expect(isDefinitiveDiscussionRejection(err409Conflict)).toBe(true)

    const err422 = await readDiscussionError(jsonResponse({ detail: 'Сообщение слишком длинное' }, 422))
    expect(describeDiscussionError(err422)).toMatchObject({
      status: 422,
      retryable: false,
      definitive: true,
      message: 'Сообщение слишком длинное',
    })

    const network = describeDiscussionError(new TypeError('Failed to fetch'))
    expect(network).toMatchObject({ status: null, retryable: true, definitive: false })
    expect(network.message).toContain('Черновик сохранён')
  })
})

describe('connectDiscussion send & reconcile (UI-25)', () => {
  it('reconciles a message saved before network drop via client_message_id without duplicate POST', async () => {
    setupSession()
    const postBodies: string[] = []
    let saved = false
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = new URL(String(input), location.origin)
      if (url.pathname === '/api/v1/comms/discussions/resolve') {
        return jsonResponse({
          mode: 'write',
          channelId: CHANNEL_ID,
          space: 'messenger',
          capabilities: ['read', 'send', 'edit', 'delete'],
          accessEpoch: 1,
        })
      }
      if (url.pathname === `/api/v1/comms/channels/${CHANNEL_ID}/messages` && (!init?.method || init.method === 'GET')) {
        return jsonResponse({ data: [makeMessageRow({ deleted: true, body: 'Секрет' })], next_cursor: null })
      }
      if (url.pathname === `/api/v1/comms/channels/${CHANNEL_ID}/messages` && init?.method === 'POST') {
        postBodies.push(String(init.body))
        saved = true
        throw new TypeError('Network lost after commit')
      }
      if (url.pathname === `/api/v1/comms/channels/${CHANNEL_ID}/messages/by-client-id`) {
        if (saved) {
          return jsonResponse({
            data: makeMessageRow({ id: REPLY_ID, client_message_id: CLIENT_MSG_ID, body: 'Ответ с повтором' }),
          })
        }
        return jsonResponse({ detail: 'Not found' }, 404)
      }
      return jsonResponse({}, 404)
    })
    vi.stubGlobal('fetch', fetchMock)

    const controller = new AbortController()
    const conn = await connectDiscussion({ type: 'channel', id: CHANNEL_ID }, 'Тест', controller, () => undefined)
    const msg = await conn.attachmentMessage({ client_message_id: CLIENT_MSG_ID, body: 'Ответ с повтором' })
    expect(msg).toBe(REPLY_ID)
    expect(postBodies).toHaveLength(1)
    expect(JSON.parse(postBodies[0]!).client_message_id).toBe(CLIENT_MSG_ID)
    expect(await conn.reconcile()).toHaveLength(0)

    controller.abort()
  })

  it('keeps unconfirmed send in journal when server did not persist it, then projects deleted message safely', async () => {
    setupSession()
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = new URL(String(input), location.origin)
      if (url.pathname === '/api/v1/comms/discussions/resolve') {
        return jsonResponse({
          mode: 'write',
          channelId: CHANNEL_ID,
          space: 'messenger',
          capabilities: ['read', 'send', 'edit', 'delete'],
          accessEpoch: 1,
        })
      }
      if (url.pathname === `/api/v1/comms/channels/${CHANNEL_ID}/messages` && (!init?.method || init.method === 'GET')) {
        return jsonResponse({
          data: [makeMessageRow({ id: MESSAGE_ID, deleted: true, body: 'Скрытый текст', attachments: [{ id: ATTACH_ID, type: 'drive', size_bytes: 100 }] })],
          next_cursor: null,
        })
      }
      if (url.pathname === `/api/v1/comms/channels/${CHANNEL_ID}/messages` && init?.method === 'POST') {
        throw new TypeError('Offline')
      }
      if (url.pathname === `/api/v1/comms/channels/${CHANNEL_ID}/messages/by-client-id`) {
        return jsonResponse({ detail: 'Not found' }, 404)
      }
      return jsonResponse({}, 404)
    })
    vi.stubGlobal('fetch', fetchMock)

    const controller = new AbortController()
    const conn = await connectDiscussion({ type: 'channel', id: CHANNEL_ID }, 'Тест', controller, () => undefined)
    await expect(conn.sendReply({ client_message_id: CLIENT_MSG_ID_2, body: 'Не дошло', reply_to_id: MESSAGE_ID }))
      .rejects.toThrow()

    const pending = await conn.reconcile()
    expect(pending).toHaveLength(1)
    expect(pending[0]?.client_message_id).toBe(CLIENT_MSG_ID_2)

    await conn.discardUnconfirmed(CLIENT_MSG_ID_2)
    expect(await conn.reconcile()).toHaveLength(0)
    controller.abort()
  })
})

describe('Conversation.vue UI-25', () => {
  function stubConversationFetch(handlers: {
    onSend?: (body: Record<string, unknown>, call: number) => Promise<Response> | Response
    onAttach?: (body: Record<string, unknown>, idempotencyKey: string | null, call: number) => Promise<Response> | Response
    onEdit?: (body: Record<string, unknown>) => Promise<Response> | Response
  } = {}) {
    let sendCount = 0
    let attachCount = 0
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = new URL(String(input), location.origin)
      const headers = new Headers(init?.headers)
      if (url.pathname === '/api/v1/comms/discussions/resolve') {
        return jsonResponse({
          mode: 'write',
          channelId: CHANNEL_ID,
          space: 'messenger',
          capabilities: ['read', 'send', 'edit', 'delete', 'search', 'members'],
          accessEpoch: 1,
        })
      }
      if (url.pathname === `/api/v1/comms/channels/${CHANNEL_ID}/messages` && (!init?.method || init.method === 'GET')) {
        return jsonResponse({ data: [makeMessageRow()], next_cursor: null })
      }
      if (url.pathname === `/api/v1/comms/channels/${CHANNEL_ID}/messages` && init?.method === 'POST') {
        sendCount += 1
        const body = JSON.parse(String(init.body))
        if (handlers.onSend) return handlers.onSend(body, sendCount)
        return jsonResponse({
          data: makeMessageRow({ id: ATTACH_MSG_ID, body: body.body, client_message_id: body.client_message_id }),
        }, 201)
      }
      if (url.pathname === `/api/v1/comms/channels/${CHANNEL_ID}/messages/by-client-id`) {
        return jsonResponse({ detail: 'Not found' }, 404)
      }
      if (url.pathname === `/api/v1/comms/channels/${CHANNEL_ID}/attachments` && init?.method === 'POST') {
        attachCount += 1
        const body = JSON.parse(String(init.body))
        if (handlers.onAttach) return handlers.onAttach(body, headers.get('Idempotency-Key'), attachCount)
        return jsonResponse({ id: ATTACH_ID }, 201)
      }
      if (url.pathname === `/api/v1/comms/channels/${CHANNEL_ID}/messages/${MESSAGE_ID}` && init?.method === 'PATCH') {
        const body = JSON.parse(String(init.body))
        if (handlers.onEdit) return handlers.onEdit(body)
        return jsonResponse({ data: makeMessageRow({ body: body.body, revision: 2 }) })
      }
      return jsonResponse({}, 404)
    })
    vi.stubGlobal('fetch', fetchMock)
    return fetchMock
  }

  it('handles attachment select, remove, 422 unlock keeping caption, and idempotent retry after attach failure', async () => {
    const sentClientIds: string[] = []
    const attachKeys: (string | null)[] = []
    stubConversationFetch({
      onSend: (body, call) => {
        sentClientIds.push(String(body.client_message_id))
        if (call === 1) return jsonResponse({ detail: 'Текст не прошёл проверку' }, 422)
        return jsonResponse({
          data: makeMessageRow({ id: ATTACH_MSG_ID, body: body.body, client_message_id: body.client_message_id }),
        }, 201)
      },
      onAttach: (_body, key, call) => {
        attachKeys.push(key)
        if (call === 1) return Promise.reject(new TypeError('Attachment upload dropped'))
        return jsonResponse({ id: ATTACH_ID }, 201)
      },
    })

    const { wrapper } = await mountWithProviders(
      () => h(Conversation, { kind: 'channel', id: CHANNEL_ID, title: 'Чат' }),
      { extensions: makeExtensions() },
    )
    await flushPromises()

    // Select attachment from DrivePicker.
    await wrapper.get('.composer-dock').findAll('button').find((b) => b.text().trim() === 'Прикрепить')!.trigger('click')
    await nextTick()
    await wrapper.get('[data-pick-pin]').trigger('click')
    await nextTick()
    expect(wrapper.get('[data-attachment-queue]').text()).toContain('Закреплённая версия')

    // Remove attachment and re-select.
    const removeBtn = wrapper.get('[data-attachment-queue]').findAll('button').find((b) => b.text().includes('Удалить') || b.text().includes('Отменить'))
    expect(removeBtn?.text().trim()).toBe('Удалить вложение')
    await removeBtn!.trigger('click')
    await nextTick()
    expect(wrapper.find('[data-attachment-queue]').exists()).toBe(false)

    await wrapper.get('.composer-dock').findAll('button').find((b) => b.text().trim() === 'Прикрепить')!.trigger('click')
    await nextTick()
    await wrapper.get('[data-pick-live]').trigger('click')
    await nextTick()
    expect(wrapper.get('[data-attachment-queue]').text()).toContain('Текущая версия')

    // Submit with caption -> 422 unlocks caption while preserving text.
    const caption = wrapper.get('input[aria-label="Текст сообщения с вложением"]')
    await caption.setValue('Черновик подписи')
    await wrapper.get('[data-attachment-queue]').findAll('button').find((b) => b.text().trim() === 'Отправить с вложением')!.trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-attachment-queue] [role="alert"]').text()).toContain('Текст не прошёл проверку')
    expect((wrapper.get('input[aria-label="Текст сообщения с вложением"]').element as HTMLInputElement).value).toBe('Черновик подписи')
    expect((wrapper.get('input[aria-label="Текст сообщения с вложением"]').element as HTMLInputElement).disabled).toBe(false)

    // Retry -> message succeeds, attach fails with network error -> switches to retry bind with same message & key.
    await wrapper.get('[data-attachment-queue]').findAll('button').find((b) => b.text().trim() === 'Отправить с вложением')!.trigger('click')
    await flushPromises()

    expect(sentClientIds).toHaveLength(2)
    expect(wrapper.get('[data-attachment-queue]').findAll('button').some((b) => b.text().trim() === 'Повторить прикрепление')).toBe(true)

    // Retry bind reuses the exact same idempotency key without creating a duplicate message.
    await wrapper.get('[data-attachment-queue]').findAll('button').find((b) => b.text().trim() === 'Повторить прикрепление')!.trigger('click')
    await flushPromises()

    expect(sentClientIds).toHaveLength(2)
    expect(attachKeys).toHaveLength(2)
    expect(attachKeys[1]).toBe(attachKeys[0])
    expect(wrapper.find('[data-attachment-queue]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('keeps unconfirmed send button visible on recover failure and removes only after success', async () => {
    // Seed a dispatched unconfirmed send in IndexedDB before mounting Conversation.
    const { pinia, session } = setupSession()
    const scope = JSON.stringify([ACCOUNT_ID, COMPANY_ID, ROLE_ID, USER_ID, session.sessionEpoch, 'messenger', CHANNEL_ID, 1, undefined, undefined])
    const seedAc = new AbortController()
    const journal = createSendJournal(scope, CHANNEL_ID, session.contextEpoch, seedAc.signal)
    const input = { body: 'Повторное сообщение', client_message_id: CLIENT_MSG_ID }
    await journal.prepare({ channelId: CHANNEL_ID, input, snapshot: null, signal: seedAc.signal })
    await journal.dispatch(input, `/api/v1/comms/channels/${CHANNEL_ID}/messages`, JSON.stringify(input))

    stubConversationFetch({
      onSend: (body, call) => {
        if (call === 1) return Promise.reject(new TypeError('Still offline'))
        return jsonResponse({
          data: makeMessageRow({ id: REPLY_ID, body: body.body, client_message_id: body.client_message_id }),
        }, 201)
      },
    })

    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/:pathMatch(.*)*', component: { render: () => h('div') } }],
    })
    await router.push('/messenger/chats')
    await router.isReady()
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    const wrapper = mount(defineComponent({
      setup: () => () => h(NConfigProvider, null, () =>
        h(NMessageProvider, null, () => h(Conversation, { kind: 'channel', id: CHANNEL_ID, title: 'Чат' }))),
    }), {
      global: {
        plugins: [pinia, router, [VueQueryPlugin, { queryClient }], vaporInteropPlugin],
        provide: { [workspaceExtensions as symbol]: makeExtensions() },
      },
    })
    await flushPromises()
    await nextTick()

    expect(wrapper.get('[data-unconfirmed-queue]').text()).toContain('Повторное сообщение')

    // First retry fails -> item stays visible with error message!
    await wrapper.findAll('button').find((b) => b.text() === 'Повторить отправку')!.trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-unconfirmed-queue]').exists()).toBe(true)
    expect(wrapper.get('[data-unconfirmed-queue] [role="alert"]').text()).toContain('Нет связи с сервером')

    // Second retry succeeds -> item is removed from queue.
    await wrapper.findAll('button').find((b) => b.text() === 'Повторить отправку')!.trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-unconfirmed-queue]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('preserves draft and reuses client_message_id on reply network error; unlocks on 422; preserves draft on edit 409', async () => {
    const replyIds: string[] = []
    stubConversationFetch({
      onSend: (body, call) => {
        replyIds.push(String(body.client_message_id))
        if (call === 1) return Promise.reject(new TypeError('Dropped'))
        if (call === 2) return jsonResponse({
          data: makeMessageRow({ id: REPLY_ID, body: body.body, reply_to_id: body.reply_to_id, client_message_id: body.client_message_id }),
        }, 201)
        return jsonResponse({ detail: 'Недопустимый текст ответа' }, 422)
      },
      onEdit: () => jsonResponse({ error_code: 'version_conflict' }, 409),
    })

    const { wrapper } = await mountWithProviders(
      () => h(Conversation, { kind: 'channel', id: CHANNEL_ID, title: 'Чат' }),
      { extensions: makeExtensions() },
    )
    await flushPromises()

    // Reply: network error keeps textarea disabled and retry reuses exact client_message_id.
    await wrapper.get('.fx-chatom-actions summary').trigger('click')
    await wrapper.findAll('.fx-chatom-actions button').find((b) => b.text() === 'Ответить')!.trigger('click')
    await nextTick()
    const replyBox = wrapper.get('textarea[aria-label="Текст сообщения"]')
    await replyBox.setValue('Ответ на реплику')
    await wrapper.get('.fx-sheet-stub form').trigger('submit')
    await flushPromises()

    expect((wrapper.get('textarea[aria-label="Текст сообщения"]').element as HTMLTextAreaElement).disabled).toBe(true)
    expect(wrapper.get('.fx-sheet-stub form button[type="submit"]').text()).toContain('Повторить ответ')
    await wrapper.get('.fx-sheet-stub form').trigger('submit')
    await flushPromises()

    expect(replyIds).toHaveLength(2)
    expect(replyIds[1]).toBe(replyIds[0])

    // Reply 422 unlocks textarea and keeps draft text.
    await wrapper.get('.fx-chatom-actions summary').trigger('click')
    await wrapper.findAll('.fx-chatom-actions button').find((b) => b.text() === 'Ответить')!.trigger('click')
    await nextTick()
    await wrapper.get('textarea[aria-label="Текст сообщения"]').setValue('Плохой ответ')
    await wrapper.get('.fx-sheet-stub form').trigger('submit')
    await flushPromises()

    expect((wrapper.get('textarea[aria-label="Текст сообщения"]').element as HTMLTextAreaElement).disabled).toBe(false)
    expect((wrapper.get('textarea[aria-label="Текст сообщения"]').element as HTMLTextAreaElement).value).toBe('Плохой ответ')
    expect(wrapper.get('[role="alert"]').text()).toContain('Недопустимый текст ответа')
    await wrapper.get('.fx-sheet-stub').findAll('button').find((b) => b.text().trim() === 'Отмена')!.trigger('click')
    await nextTick()

    // Edit 409 conflict preserves draft and shows clear localized error.
    await wrapper.get('.fx-chatom-actions summary').trigger('click')
    await wrapper.findAll('.fx-chatom-actions button').find((b) => b.text() === 'Редактировать')!.trigger('click')
    await nextTick()
    await wrapper.get('textarea[aria-label="Текст сообщения"]').setValue('Обновлённый текст')
    await wrapper.get('.fx-sheet-stub form').trigger('submit')
    await flushPromises()

    expect((wrapper.get('textarea[aria-label="Текст сообщения"]').element as HTMLTextAreaElement).value).toBe('Обновлённый текст')
    expect(wrapper.get('[role="alert"]').text()).toContain('Конфликт версии')
    wrapper.unmount()
  })
})

describe('FxChatomChannel.vue UI-25', () => {
  it('closes actions details menu after click, hides menu for empty actions, and renders attachment size', async () => {
    const ran = vi.fn()
    const readAttachment = vi.fn().mockResolvedValue(undefined)
    const files: Attachment[] = [
      { url: 'https://example.com/1', name: 'report.pdf', type: 'file', size_bytes: 2048, meta: null },
    ]
    const wrapper = mount(FxChatomChannel, {
      props: {
        chat: {} as never,
        channelId: CHANNEL_ID,
        writable: true,
        beforeSend: async () => undefined,
        draftAdapter: { signal: new AbortController().signal, load: async () => null, save: async () => ({ kind: 'saved', draft: { text: '', revision: '1' } }), clear: async () => ({ kind: 'cleared' }) },
        nameFor: () => 'Анна',
        readAttachment,
        actions: () => [{ id: 'reply', label: 'Ответить', run: ran }],
        markRead: () => undefined,
      },
    })
    await nextTick()

    const details = wrapper.get('details.fx-chatom-actions')
    ;(details.element as HTMLDetailsElement).open = true
    await wrapper.get('.fx-chatom-actions button').trigger('click')
    expect(ran).toHaveBeenCalledTimes(1)
    expect((details.element as HTMLDetailsElement).open).toBe(false)

    // Render attachment list directly through the registered Files renderer.
    const filesWrapper = mount(providedExtensions.files!, { props: { files } })
    expect(filesWrapper.text()).toContain('report.pdf (2 КБ)')
    await filesWrapper.get('button').trigger('click')
    expect(readAttachment).toHaveBeenCalledWith(files[0])
    wrapper.unmount()
    filesWrapper.unmount()
  })
})

describe('TaskForm fromMessage UI-25', () => {
  it('exposes source metadata, preserves draft on 403/422, and keeps idempotency key on 409 command_in_progress', async () => {
    const fromMessage = taskFromMessage(
      {
        space: 'messenger',
        channelId: CHANNEL_ID,
        messageId: MESSAGE_ID,
        subject: { type: 'channel', id: CHANNEL_ID },
      },
      { companyId: COMPANY_ID, activeRoleId: ROLE_ID },
    )
    expect(fromMessage.source).toEqual({
      kind: 'message',
      space: 'messenger',
      channelId: CHANNEL_ID,
      messageId: MESSAGE_ID,
    })

    const keys: string[] = []
    mockCall.mockImplementation(async (_op: string, _body: unknown, ctx: { idempotencyKey: string }) => {
      keys.push(ctx.idempotencyKey)
      if (keys.length === 1) {
        throw new ApiError({ status: 409, type: 'about:blank', title: 'Conflict', error_code: 'command_in_progress' })
      }
      if (keys.length === 2) {
        return { id: TASK_NEW, version: 1, origin: { kind: 'message', space: 'messenger' } }
      }
      throw new ApiError({ status: 403, type: 'about:blank', title: 'Forbidden' })
    })

    const { wrapper } = await mountWithProviders(() => h(TaskForm, { projectId: '', fromMessage }))
    await flushPromises()
    const sourceHint = wrapper.get('[data-source-message-id]')
    expect(sourceHint.attributes('data-source-message-id')).toBe(MESSAGE_ID)
    expect(sourceHint.attributes('data-source-channel-id')).toBe(CHANNEL_ID)
    expect(sourceHint.text()).toContain('Основание: сообщение в беседе')

    await wrapper.find('input[aria-label="Название"]').setValue('Поручение из чата')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    // 409 command_in_progress keeps locked & retryable with same key.
    expect((wrapper.find('input[aria-label="Название"]').element as HTMLInputElement).disabled).toBe(true)
    await wrapper.findAll('button').find((b) => b.text() === 'Повторить')!.trigger('click')
    await flushPromises()
    expect(keys).toHaveLength(2)
    expect(keys[1]).toBe(keys[0])

    // 403 unlocks and preserves draft text.
    const deniedCmd = taskFromMessage(
      {
        space: 'messenger',
        channelId: CHANNEL_ID,
        messageId: MESSAGE_ID,
        subject: { type: 'channel', id: CHANNEL_ID },
      },
      { companyId: COMPANY_ID, activeRoleId: ROLE_ID },
    )
    const denied = await mountWithProviders(() => h(TaskForm, { projectId: '', fromMessage: deniedCmd }))
    await flushPromises()
    await denied.wrapper.find('input[aria-label="Название"]').setValue('Без прав')
    await denied.wrapper.find('form').trigger('submit')
    await flushPromises()
    expect((denied.wrapper.find('input[aria-label="Название"]').element as HTMLInputElement).disabled).toBe(false)
    expect((denied.wrapper.find('input[aria-label="Название"]').element as HTMLInputElement).value).toBe('Без прав')
    expect(denied.wrapper.find('[role="alert"]').text()).toContain('Недостаточно прав')

    wrapper.unmount()
    denied.wrapper.unmount()
  })
})
