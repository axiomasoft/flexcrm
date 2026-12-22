import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, ref, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter, RouterLink } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import * as v from 'valibot'
import {
  ChannelDirectorySchema,
  DiscussionHttpError,
  MessageRowSchema,
  countUnreadConversations,
  describeMessengerError,
  filterMessengerItems,
  formatConversationSubtitle,
  formatConversationTime,
  getMessengerErrorStatus,
  isAccessDeniedError,
  sortMessengerItems,
  sumUnreadMessages,
  type MessengerListItem,
} from '~/features/messenger'
import MessengerScreen from '~/features/messenger/MessengerScreen.vue'
import { ApiError } from '~/core/contracts/problem.contracts'
import { WorkspaceSchema } from '~/core/contracts/workspace'
import { setApiRuntime } from '~/core/api/clientSingleton'
import type { ApiTransport } from '~/core/api/transport'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

const COMPANY_A = '01950000-0000-7000-8000-000000000001'
const COMPANY_B = '01950000-0000-7000-8000-000000000002'
const ACCOUNT_ID = '01950000-0000-7000-8000-000000000010'
const ROLE_ID = '01950000-0000-7000-8000-000000000020'
const USER_ID = '01950000-0000-7000-8000-000000000030'
const PROJECT_ID = '01950000-0000-7000-8000-000000000100'
const TASK_ID = '01950000-0000-7000-8000-000000000200'
const CHANNEL_1 = '01950000-0000-7000-8000-000000000301'
const CHANNEL_2 = '01950000-0000-7000-8000-000000000302'
const CHANNEL_B = '01950000-0000-7000-8000-000000000303'
const MESSAGE_ID = '01950000-0000-7000-8000-000000000401'

const mobileFlag = ref(false)
vi.mock('@vueuse/core', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@vueuse/core')>()
  return {
    ...actual,
    useMediaQuery: () => mobileFlag,
  }
})

const ConversationStub = defineComponent({
  name: 'Conversation',
  props: {
    id: { type: String, required: true },
    kind: { type: String, required: true },
    title: { type: String, default: '' },
  },
  emits: ['read', 'accessDenied'],
  setup(props, { emit }) {
    return () => h('div', {
      class: 'conversation-stub',
      'data-selected-id': props.id,
      'data-selected-kind': props.kind,
    }, [
      h('span', props.title),
      h('button', {
        type: 'button',
        'data-emit-read': 'true',
        onClick: () => emit('read', { kind: props.kind, id: props.id, messageId: MESSAGE_ID, position: 10 }),
      }, 'MarkRead'),
      h('button', {
        type: 'button',
        'data-emit-deny': 'true',
        onClick: () => emit('accessDenied', { kind: props.kind, id: props.id, status: 403 }),
      }, 'Deny'),
    ])
  },
})

function makeWorkspace(companyId: string, overrides: Partial<Record<string, unknown>> = {}) {
  return {
    actor: USER_ID,
    company: companyId,
    all_projects: true,
    chat_write: true,
    disk_write: true,
    task_submit: true,
    permissions: ['messenger.chats.read', 'messenger.channel.read', 'messenger.channel.create'],
    users: [{ id: USER_ID, name: 'Анна Соколова' }],
    projects: [
      {
        id: PROJECT_ID,
        title: companyId === COMPANY_A ? 'Проект Альфа' : 'Проект Бета',
        drive_id: null,
        owner_user_id: USER_ID,
        members: [USER_ID],
      },
    ],
    tasks: [
      {
        id: TASK_ID,
        title: companyId === COMPANY_A ? 'Задача по релизу' : 'Задача Бета',
        description: null,
        project_id: null,
        author_id: USER_ID,
        assignee_id: USER_ID,
        status: 'open',
        priority: 2,
        version: 1,
        requires_acceptance: false,
        due_at: null,
        created_at: '2026-12-22T10:00:00Z',
        updated_at: null,
      },
    ],
    departments: [{ id: '01950000-0000-7000-8000-000000000500', name: 'Продажи', parent_id: null, members: [USER_ID] }],
    roles: [{ id: ROLE_ID, name: 'Сотрудник', code: 'employee' }],
    assignments: [],
    ...overrides,
  }
}

function makeChannel(overrides: Partial<Record<string, unknown>> = {}) {
  return {
    id: CHANNEL_1,
    title: 'Команда разработки',
    channel_kind: 'team_private',
    is_frozen: false,
    acl_version: 1,
    last_message_at: '2026-12-22T12:30:00Z',
    last_message_seq: 10,
    unread_count: 3,
    ...overrides,
  }
}

function makeApiError(status: number, message: string) {
  return new ApiError({
    type: `https://flexcrm.test/problems/${status}`,
    title: message,
    status,
    detail: message,
    code: status === 403 ? 'forbidden' : 'unavailable',
  })
}

function createRuntimeEnv(options: {
  initialUrl?: string
  workspaceImpl?: (company: string, signal?: AbortSignal) => Promise<unknown>
  channelsImpl?: (company: string, after: string | null) => Promise<Response>
  badges?: { channel_id: string; unread: number }[]
  subjectChannels?: Record<string, string>
} = {}) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.activeAccountId = ACCOUNT_ID
  session.activeCompanyId = COMPANY_A
  session.activeRoleId = ROLE_ID
  session.assertion = 'test-assertion'
  session.assertionExpiresAt = Date.now() + 60_000
  session.identity = {
    id: USER_ID,
    email: 'anna@example.com',
    fullName: 'Анна Соколова',
    avatarUrl: null,
    locale: 'ru-RU',
    timezone: 'Europe/Moscow',
  }
  const shell = useShellStore()
  shell.bootstrap = null

  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  })
  const workspaceCalls: string[] = []
  const workspaceImpl = options.workspaceImpl ?? (async (company: string) => makeWorkspace(company))
  setApiRuntime({
    api: {
      workspace: async (ctx, _action, _data, signal) => {
        const company = ctx.companyId ?? COMPANY_A
        workspaceCalls.push(company)
        return workspaceImpl(company, signal)
      },
    } as Partial<ApiTransport> as ApiTransport,
    config: {
      ...DEFAULT_RUNTIME_CONFIG,
      apiMode: 'live',
      apiBaseUrl: window.location.origin,
    },
    queryClient,
  })

  const fetchCalls: string[] = []
  const channelsImpl = options.channelsImpl ?? (async (company: string) => Response.json({
    data: company === COMPANY_A
      ? [
          makeChannel(),
          makeChannel({
            id: CHANNEL_2,
            title: 'Объявления',
            channel_kind: 'announcement',
            is_frozen: true,
            last_message_at: '2026-12-20T09:00:00Z',
            last_message_seq: 4,
            unread_count: 0,
          }),
        ]
      : [
          makeChannel({
            id: CHANNEL_B,
            title: 'Канал компании Б',
            channel_kind: 'direct',
            last_message_at: '2026-12-22T14:00:00Z',
            last_message_seq: 2,
            unread_count: 1,
          }),
        ],
  }))

  vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init) => {
    const url = String(input)
    fetchCalls.push(url)
    if (url.endsWith('/api/v1/discussions/badges')) return Response.json({ items: options.badges ?? [] })
    if (url.endsWith('/api/v1/comms/discussions/resolve')) {
      const { subject } = JSON.parse(String(init?.body))
      const channelId = options.subjectChannels?.[subject.type + ':' + subject.id]
      return Response.json(channelId ? {
        mode: 'readonly', channelId, space: 'entity_discussions', capabilities: ['read'], accessEpoch: 1,
      } : { mode: 'disabled' })
    }
    if (new URL(url).pathname === '/api/v1/comms/channels') {
      const headers = new Headers(init?.headers)
      const company = headers.get('FlexCrm-Company-Id') ?? COMPANY_A
      return channelsImpl(company, new URL(url).searchParams.get('after'))
    }
    throw new Error(`Unexpected fetch: ${url}`)
  })

  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/messenger/chats', component: MessengerScreen },
      { path: '/messenger/tasks', component: MessengerScreen },
      { path: '/work/tasks', component: { template: '<div />' } },
    ],
  })

  return { pinia, session, queryClient, router, workspaceCalls, fetchCalls }
}

async function mountMessenger(env: ReturnType<typeof createRuntimeEnv>, initialUrl = '/messenger/chats') {
  await env.router.push(initialUrl)
  await env.router.isReady()

  const Root = defineComponent({
    setup: () => () => h(NConfigProvider, null, {
      default: () => h(NMessageProvider, null, {
        default: () => h(MessengerScreen),
      }),
    }),
  })
  const wrapper = mount(Root, {
    attachTo: document.body,
    global: {
      plugins: [vaporInteropPlugin, env.pinia, env.router, [VueQueryPlugin, { queryClient: env.queryClient }]],
      stubs: {
        Conversation: ConversationStub,
        NuxtLink: RouterLink,
      },
    },
  })
  await flushPromises()
  return wrapper
}

function createMemoryStorage(): Storage {
  const data = new Map<string, string>()
  return {
    get length() { return data.size },
    clear: () => { data.clear() },
    getItem: (key: string) => data.get(key) ?? null,
    key: (index: number) => Array.from(data.keys())[index] ?? null,
    removeItem: (key: string) => { data.delete(key) },
    setItem: (key: string, value: string) => { data.set(key, String(value)) },
  }
}

beforeEach(() => {
  mobileFlag.value = false
  const storage = createMemoryStorage()
  vi.stubGlobal('localStorage', storage)
  Object.defineProperty(window, 'localStorage', { value: storage, configurable: true })
  vi.restoreAllMocks()
})

afterEach(() => {
  document.body.innerHTML = ''
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

describe('Valibot nullable schema safety (live blocker regression)', () => {
  it('parses ChannelDirectorySchema when nullable string/number/boolean fields are null or omitted', () => {
    const parsed = v.parse(ChannelDirectorySchema, {
      data: [
        {
          id: CHANNEL_1,
          title: null,
          channel_kind: null,
          is_frozen: null,
          acl_version: null,
          last_message_at: null,
          last_message_seq: null,
          unread_count: null,
        },
        {
          id: CHANNEL_2,
        },
      ],
    })
    expect(parsed.data).toHaveLength(2)
    expect(parsed.data[0]).toEqual({
      id: CHANNEL_1,
      title: null,
      channel_kind: null,
      is_frozen: false,
      acl_version: 1,
      last_message_at: null,
      last_message_seq: 0,
      unread_count: 0,
    })
    expect(parsed.data[1]).toMatchObject({
      id: CHANNEL_2,
      title: null,
      channel_kind: null,
      unread_count: 0,
    })
  })

  it('parses MessageRowSchema with null body, sender_type, reactions and attachments', () => {
    const parsed = v.parse(
      v.array(MessageRowSchema),
      [
        {
          id: MESSAGE_ID,
          channel_id: CHANNEL_1,
          sender_id: USER_ID,
          sender_type: null,
          client_message_id: null,
          body: null,
          created_at: '2026-12-22T12:00:00Z',
          position: 1,
          revision: null,
          edited_at: null,
          deleted: null,
          own_reactions: null,
          reply_to_id: null,
          reaction_summary: null,
          attachments: null,
        },
        {
          id: '01950000-0000-7000-8000-000000000402',
          channel_id: CHANNEL_1,
          sender_id: USER_ID,
          created_at: '2026-12-22T12:01:00Z',
          position: 2,
        },
      ],
    )
    expect(parsed[0].body).toBe('')
    expect(parsed[0].sender_type).toBe('user')
    expect(parsed[0].own_reactions).toEqual([])
    expect(parsed[0].attachments).toEqual([])
    // Default factories must not share array references.
    parsed[0].own_reactions.push('👍')
    expect(parsed[1].own_reactions).toEqual([])
  })

  it('parses WorkspaceSchema with null drive_id, description, project_id, due_at, updated_at, parent_id', () => {
    const parsed = v.parse(WorkspaceSchema, makeWorkspace(COMPANY_A))
    expect(parsed.projects[0].drive_id).toBeNull()
    expect(parsed.tasks[0].description).toBeNull()
    expect(parsed.tasks[0].project_id).toBeNull()
    expect(parsed.tasks[0].due_at).toBeNull()
    expect(parsed.tasks[0].updated_at).toBeNull()
    expect(parsed.departments[0].parent_id).toBeNull()
  })
})

describe('messengerList helpers', () => {
  const items: MessengerListItem[] = [
    { id: 'c', kind: 'company', title: 'Общий чат', unreadCount: 0 },
    { id: 'p', kind: 'project', title: 'Проект Альфа', unreadCount: 0 },
    { id: 't', kind: 'task', title: 'Задача по релизу', unreadCount: 0 },
    {
      id: 'ch1',
      kind: 'channel',
      title: 'Старый чат',
      channelKind: 'group_dm',
      lastMessageAt: '2026-12-20 09:00:00+00',
      unreadCount: 0,
    },
    {
      id: 'ch2',
      kind: 'channel',
      title: 'Свежий диалог',
      channelKind: 'direct',
      lastMessageAt: '2026-12-22T12:30:00Z',
      unreadCount: 4,
    },
    {
      id: 'ch3',
      kind: 'channel',
      title: 'Объявления',
      channelKind: 'announcement',
      isFrozen: true,
      lastMessageAt: '2026-12-21T10:00:00Z',
      unreadCount: 1,
    },
  ]

  it('formats subtitles and timestamps safely', () => {
    expect(formatConversationSubtitle({ kind: 'channel', channelKind: 'direct' })).toBe('Личный диалог')
    expect(formatConversationSubtitle({ kind: 'channel', channelKind: 'announcement', isFrozen: true }))
      .toBe('Канал объявлений · Только чтение')
    expect(formatConversationSubtitle({ kind: 'channel', channelKind: null })).toBe('Чат')
    expect(formatConversationSubtitle({ kind: 'task' })).toBe('Задача')

    const now = new Date('2026-12-22T15:00:00Z')
    expect(formatConversationTime('2026-12-22T12:30:00Z', now)).toMatch(/\d{2}:\d{2}/)
    expect(formatConversationTime('2026-12-20 09:00:00', now)).toMatch(/20/)
    expect(formatConversationTime('2024-03-05T09:00:00Z', now)).toMatch(/2024/)
    expect(formatConversationTime(null, now)).toBe('')
    expect(formatConversationTime('not-a-date', now)).toBe('')
  })

  it('filters by category, unreadOnly, tasksOnly, search and sorts newest first', () => {
    expect(sortMessengerItems(items).slice(0, 3).map((i) => i.id)).toEqual(['ch2', 'ch3', 'ch1'])
    expect(filterMessengerItems(items, { search: '', category: 'projects', unreadOnly: false, tasksOnly: false })
      .map((i) => i.id)).toEqual(['p'])
    expect(filterMessengerItems(items, { search: '', category: 'channels', unreadOnly: false, tasksOnly: false })
      .map((i) => i.id)).toEqual(['ch2', 'ch3', 'ch1', 'c'])
    expect(filterMessengerItems(items, { search: '', category: 'all', unreadOnly: true, tasksOnly: false })
      .map((i) => i.id)).toEqual(['ch2', 'ch3'])
    expect(filterMessengerItems(items, { search: 'объявлен', category: 'all', unreadOnly: false, tasksOnly: false })
      .map((i) => i.id)).toEqual(['ch3'])
    expect(filterMessengerItems(items, { search: 'личный', category: 'all', unreadOnly: false, tasksOnly: false })
      .map((i) => i.id)).toEqual(['ch2'])
    expect(filterMessengerItems(items, { search: '', category: 'projects', unreadOnly: false, tasksOnly: true })
      .map((i) => i.id)).toEqual(['t'])
    expect(sumUnreadMessages(items)).toBe(5)
    expect(countUnreadConversations(items)).toBe(2)
  })

  it('classifies HTTP access errors vs transient errors', () => {
    expect(getMessengerErrorStatus(new DiscussionHttpError(403))).toBe(403)
    expect(getMessengerErrorStatus(makeApiError(401, 'Unauthorized'))).toBe(401)
    expect(getMessengerErrorStatus(new Error('Boom'))).toBeNull()
    expect(isAccessDeniedError(new DiscussionHttpError(403))).toBe(true)
    expect(isAccessDeniedError(makeApiError(503, 'Down'))).toBe(false)
    expect(describeMessengerError(new DiscussionHttpError(403), 'channels')).toBe('Доступ к чатам запрещён')
    expect(describeMessengerError(makeApiError(403, 'Forbidden'), 'subjects')).toBe('Доступ к беседам запрещён')
  })
})

describe('MessengerScreen UI-24', () => {
  it('keeps the same implicit selection when read removes A from two unread channels', async () => {
    const env = createRuntimeEnv({ channelsImpl: async () => Response.json({ data: [
      makeChannel(), makeChannel({ id: CHANNEL_2, last_message_at: null, title: 'Вторая' }),
    ] }) })
    const wrapper = await mountMessenger(env)
    await wrapper.get('[data-filter="unread"]').trigger('click')
    expect(wrapper.findAll('.thread')).toHaveLength(2)
    await wrapper.get('[data-emit-read]').trigger('click')
    await flushPromises()
    expect(wrapper.findAll('.thread')).toHaveLength(1)
    expect(wrapper.get('.thread').attributes('data-chat-id')).toBe(CHANNEL_2)
    expect(wrapper.get('.conversation-stub').attributes('data-selected-id')).toBe(CHANNEL_1)
    wrapper.unmount()
  })

  it('does not clear position 11 when the acknowledgement for 10 arrives after a refresh', async () => {
    let seq = 10
    const env = createRuntimeEnv({ channelsImpl: async () => Response.json({
      data: [makeChannel({ last_message_seq: seq, unread_count: 1 })],
    }) })
    const wrapper = await mountMessenger(env)
    seq = 11
    await env.queryClient.refetchQueries()
    await wrapper.get('[data-emit-read]').trigger('click')
    await flushPromises()
    expect(wrapper.get('.thread .fx-counter').text()).toBe('1')
    wrapper.unmount()
    env.queryClient.clear()
    const reopened = await mountMessenger(env)
    expect(reopened.get('.thread .fx-counter').text()).toBe('1')
    reopened.unmount()
  })

  it('matches current task and company badge IDs without provisioning more channels', async () => {
    const env = createRuntimeEnv({ badges: [
      { channel_id: TASK_ID, unread: 4 }, { channel_id: COMPANY_A, unread: 2 },
    ] })
    const wrapper = await mountMessenger(env)
    expect(wrapper.get(`[data-chat-id="${TASK_ID}"] .fx-counter`).text()).toBe('4')
    expect(wrapper.get(`[data-chat-id="${COMPANY_A}"] .fx-counter`).text()).toBe('2')
    expect(env.fetchCalls.some(url => url.endsWith('/resolve'))).toBe(false)
    wrapper.unmount()
  })

  it('finds the 51st channel and joins unread badges by authorized channel, including project spaces once', async () => {
    const page = Array.from({ length: 50 }, (_, i) => makeChannel({
      id: '01950000-0000-7000-8000-' + String(i + 100).padStart(12, '0'), unread_count: 0,
    }))
    const env = createRuntimeEnv({
      workspaceImpl: async company => {
        const workspace = makeWorkspace(company)
        return { ...workspace, projects: [{ ...workspace.projects[0], chat_space_id: page[0]!.id }] }
      },
      channelsImpl: async (_, after) => {
        if (after) {
          expect(after).toBe(page[49]!.id)
          return Response.json({ data: [makeChannel({ title: 'Пятьдесят первый' })] })
        }
        return Response.json({ data: [{ ...page[0], unread_count: 2 }, ...page.slice(1)] })
      },
      badges: [{ channel_id: CHANNEL_B, unread: 7 }, { channel_id: CHANNEL_2, unread: 1 }],
      subjectChannels: { ['task:' + TASK_ID]: CHANNEL_B, ['tenant_company:' + COMPANY_A]: CHANNEL_2 },
    })
    const wrapper = await mountMessenger(env)
    expect(wrapper.get(`[data-chat-id="${TASK_ID}"] .fx-counter`).text()).toBe('7')
    expect(wrapper.get(`[data-chat-id="${COMPANY_A}"] .fx-counter`).text()).toBe('1')
    expect(wrapper.get(`[data-chat-id="${PROJECT_ID}"] .fx-counter`).text()).toBe('2')
    expect(wrapper.get('.list-heading .fx-counter').text()).toBe('13')
    await wrapper.get(`[data-chat-id="${PROJECT_ID}"]`).trigger('click')
    await flushPromises()
    expect(wrapper.get('.conversation-stub').attributes('data-selected-id')).toBe(page[0]!.id)
    expect(wrapper.get('.conversation-stub').attributes('data-selected-kind')).toBe('channel')
    await wrapper.get('input[aria-label="Поиск бесед"]').setValue('пятьдесят')
    await flushPromises()
    expect(wrapper.findAll('.thread')).toHaveLength(1)
    expect(wrapper.get('.thread').text()).toContain('Пятьдесят первый')
    wrapper.unmount()
  })

  it('renders unified list with timestamps, subtitles, unread counters, search, category and unread filters', async () => {
    const env = createRuntimeEnv()
    const wrapper = await mountMessenger(env)

    // Total unread counter (3) shown in heading and 1 unread conversation on filter chip.
    expect(wrapper.find('.list-heading').text()).toContain('Мессенджер')
    expect(wrapper.find('.list-heading .fx-counter').text()).toBe('3')
    expect(wrapper.find('[data-filter="unread"] .fx-counter').text()).toBe('1')

    // All 5 entries rendered (company, project, task, 2 channels).
    expect(wrapper.findAll('.thread')).toHaveLength(5)
    expect(wrapper.find(`[data-chat-id="${CHANNEL_1}"] .stamp`).exists()).toBe(true)
    expect(wrapper.find(`[data-chat-id="${CHANNEL_2}"] .line`).text()).toContain('Только чтение')

    // Filter to unread only.
    await wrapper.find('[data-filter="unread"]').trigger('click')
    await flushPromises()
    expect(wrapper.findAll('.thread')).toHaveLength(1)
    expect(wrapper.find(`[data-chat-id="${CHANNEL_1}"]`).exists()).toBe(true)

    // Category filter with no unread items shows unread empty state + reset button.
    const projectsChip = wrapper.findAll('.filter-chip').find((btn) => btn.text().trim() === 'Проекты')
    expect(projectsChip).toBeTruthy()
    await projectsChip!.trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-empty-state]').text()).toContain('Нет непрочитанных бесед')
    await wrapper.find('[data-empty-state] button').trigger('click')
    await flushPromises()
    expect(wrapper.findAll('.thread')).toHaveLength(5)

    // Search filters list and persists ?q= in URL; clearing restores items.
    const input = wrapper.find('input[aria-label="Поиск бесед"]')
    await input.setValue('несуществующий')
    await flushPromises()
    expect(env.router.currentRoute.value.query.q).toBe('несуществующий')
    expect(wrapper.find('[data-empty-state]').text()).toContain('Ничего не найдено')
    await wrapper.find('[data-empty-state] button').trigger('click')
    await flushPromises()
    expect(env.router.currentRoute.value.query.q).toBeUndefined()
    expect(wrapper.findAll('.thread')).toHaveLength(5)
  })

  it('resets channel unread counter immediately when Conversation emits read and refetches channels', async () => {
    let channelReads = 0
    const env = createRuntimeEnv({
      channelsImpl: async () => {
        channelReads += 1
        return Response.json({
          data: [makeChannel({ unread_count: channelReads === 1 ? 3 : 0 })],
        })
      },
    })
    const wrapper = await mountMessenger(env, `/messenger/chats?kind=channel&chat=${CHANNEL_1}`)

    expect(wrapper.find(`[data-chat-id="${CHANNEL_1}"] .fx-counter`).text()).toBe('3')
    await wrapper.find('[data-emit-read]').trigger('click')
    await flushPromises()

    expect(channelReads).toBeGreaterThanOrEqual(2)
    expect(wrapper.find(`[data-chat-id="${CHANNEL_1}"] .fx-counter`).exists()).toBe(false)
    expect(wrapper.find('.list-heading .fx-counter').exists()).toBe(false)
  })

  it('shows local retry button on transient 503 error and recovers when clicked', async () => {
    let channelAttempt = 0
    const env = createRuntimeEnv({
      channelsImpl: async () => {
        channelAttempt += 1
        if (channelAttempt === 1) return Response.json({ detail: 'Unavailable' }, { status: 503 })
        return Response.json({ data: [makeChannel()] })
      },
    })
    const wrapper = await mountMessenger(env)

    const alertBlock = wrapper.find('[data-error-source="channels"]')
    expect(alertBlock.exists()).toBe(true)
    const retryBtn = alertBlock.find('button')
    expect(retryBtn.exists()).toBe(true)
    expect(retryBtn.text()).toContain('Повторить')

    await retryBtn.trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-error-source="channels"]').exists()).toBe(false)
    expect(wrapper.find(`[data-chat-id="${CHANNEL_1}"]`).exists()).toBe(true)
  })

  it('fails closed on 403 for channels and subjects without retry button', async () => {
    const env = createRuntimeEnv({
      channelsImpl: async () => Response.json({ detail: 'Forbidden' }, { status: 403 }),
    })
    const wrapper = await mountMessenger(env, `/messenger/chats?kind=channel&chat=${CHANNEL_1}`)

    const chError = wrapper.find('[data-error-source="channels"]')
    expect(chError.text()).toContain('Доступ к чатам запрещён')
    expect(chError.find('button').exists()).toBe(false)
    expect(wrapper.find(`[data-chat-id="${CHANNEL_1}"]`).exists()).toBe(false)
    expect(wrapper.find('.conversation-stub').exists()).toBe(false)
    expect(wrapper.find('[data-unavailable-pane]').text()).toContain('Доступ к беседе запрещён')

    // Subjects 403 fail-closed
    const envSubjects = createRuntimeEnv({
      workspaceImpl: async () => {
        throw makeApiError(403, 'Forbidden')
      },
    })
    const wrapperSubjects = await mountMessenger(envSubjects, `/messenger/chats?chat=${TASK_ID}`)
    const subError = wrapperSubjects.find('[data-error-source="subjects"]')
    expect(subError.text()).toContain('Доступ к беседам запрещён')
    expect(subError.find('button').exists()).toBe(false)
    expect(wrapperSubjects.find('button[aria-label="Создать чат"]').exists()).toBe(false)
    expect(wrapperSubjects.find('.conversation-stub').exists()).toBe(false)
    expect(wrapperSubjects.find('[data-unavailable-pane]').text()).toContain('Доступ к беседе запрещён')
  })

  it('hides cached channel entry when Conversation emits accessDenied', async () => {
    const env = createRuntimeEnv()
    const wrapper = await mountMessenger(env, `/messenger/chats?kind=channel&chat=${CHANNEL_1}`)

    expect(wrapper.find(`[data-chat-id="${CHANNEL_1}"]`).exists()).toBe(true)
    expect(wrapper.find('.conversation-stub').exists()).toBe(true)

    await wrapper.find('[data-emit-deny]').trigger('click')
    await flushPromises()

    expect(wrapper.find(`[data-chat-id="${CHANNEL_1}"]`).exists()).toBe(false)
    expect(wrapper.find('.conversation-stub').exists()).toBe(false)
    expect(wrapper.find('[data-unavailable-pane]').text()).toContain('Доступ к беседе запрещён')
  })

  it('isolates cached lists and resets filters when queryScope changes', async () => {
    const env = createRuntimeEnv()
    const wrapper = await mountMessenger(env)

    expect(wrapper.find(`[data-chat-id="${CHANNEL_1}"]`).exists()).toBe(true)
    await wrapper.find('[data-filter="unread"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-filter="unread"]').attributes('aria-pressed')).toBe('true')

    // Switch company -> changes queryScope.
    env.session.activeCompanyId = COMPANY_B
    env.session.contextEpoch += 1
    await nextTick()
    await flushPromises()

    expect(wrapper.find('[data-filter="unread"]').attributes('aria-pressed')).toBe('false')
    expect(wrapper.find(`[data-chat-id="${CHANNEL_1}"]`).exists()).toBe(false)
    expect(wrapper.find(`[data-chat-id="${CHANNEL_B}"]`).exists()).toBe(true)
    expect(wrapper.text()).toContain('Проект Бета')
    expect(wrapper.text()).not.toContain('Проект Альфа')
  })

  it('preserves search text when navigating back from a chat on mobile', async () => {
    mobileFlag.value = true
    const env = createRuntimeEnv()
    const wrapper = await mountMessenger(env, '/messenger/chats?q=Команда')

    await wrapper.find(`[data-chat-id="${CHANNEL_1}"]`).trigger('click')
    await flushPromises()
    expect(env.router.currentRoute.value.query.chat).toBe(CHANNEL_1)
    expect(env.router.currentRoute.value.query.q).toBe('Команда')

    await wrapper.find('button[aria-label="К списку"]').trigger('click')
    await flushPromises()
    expect(env.router.currentRoute.value.query.chat).toBeUndefined()
    expect(env.router.currentRoute.value.query.q).toBe('Команда')
  })

  it('handles nullable channel fields end-to-end via discussionOwner().channels()', async () => {
    const env = createRuntimeEnv({
      channelsImpl: async () => Response.json({
        data: [
          {
            id: CHANNEL_1,
            title: null,
            channel_kind: null,
            is_frozen: null,
            acl_version: null,
            last_message_at: null,
            last_message_seq: null,
            unread_count: null,
          },
        ],
      }),
    })
    const wrapper = await mountMessenger(env)

    expect(wrapper.find('[data-error-source="channels"]').exists()).toBe(false)
    const row = wrapper.find(`[data-chat-id="${CHANNEL_1}"]`)
    expect(row.exists()).toBe(true)
    expect(row.text()).toContain('Беседа')
    expect(row.find('.fx-counter').exists()).toBe(false)
  })

  it('shows only tasks in /messenger/tasks and shows subjects 503 retry without hiding channels', async () => {
    const tasksEnv = createRuntimeEnv()
    const tasksWrapper = await mountMessenger(tasksEnv, '/messenger/tasks')
    expect(tasksWrapper.findAll('.thread')).toHaveLength(1)
    expect(tasksWrapper.find(`[data-chat-id="${TASK_ID}"]`).exists()).toBe(true)
    expect(tasksWrapper.find(`[data-chat-id="${CHANNEL_1}"]`).exists()).toBe(false)
    expect(tasksWrapper.find('button[aria-label="Создать чат"]').exists()).toBe(false)

    let subAttempt = 0
    const retryEnv = createRuntimeEnv({
      workspaceImpl: async (company) => {
        subAttempt += 1
        if (subAttempt === 1) throw makeApiError(503, 'Сервис временно недоступен')
        return makeWorkspace(company)
      },
    })
    const retryWrapper = await mountMessenger(retryEnv)
    expect(retryWrapper.find('[data-error-source="subjects"]').text()).toContain('Сервис временно недоступен')
    expect(retryWrapper.find(`[data-chat-id="${CHANNEL_1}"]`).exists()).toBe(true)

    await retryWrapper.find('[data-error-source="subjects"] button').trigger('click')
    await flushPromises()
    expect(retryWrapper.find('[data-error-source="subjects"]').exists()).toBe(false)
    expect(retryWrapper.find(`[data-chat-id="${TASK_ID}"]`).exists()).toBe(true)
  })
})
