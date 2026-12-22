import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, ref, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter, RouterLink } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  CHANNEL_TYPE_OPTIONS,
  DiscussionHttpError,
  canChangeMemberRole,
  canRemoveMember,
  countOwners,
  describeChannelMutationError,
  filterDirectoryPeople,
  filterMembersList,
  getChannelAccessSummary,
  getMemberProtectionReason,
  hasDuplicateChannelTitle,
  type DiscussionMember,
} from '~/features/messenger'
import ChannelDetails from '~/features/messenger/ChannelDetails.vue'
import MessengerScreen from '~/features/messenger/MessengerScreen.vue'
import { setApiRuntime } from '~/core/api/clientSingleton'
import type { ApiTransport } from '~/core/api/transport'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

const COMPANY_ID = '01950000-0000-7000-8000-000000000001'
const ACCOUNT_ID = '01950000-0000-7000-8000-000000000010'
const ROLE_ID = '01950000-0000-7000-8000-000000000020'
const USER_ACTOR = '01950000-0000-7000-8000-000000000030'
const USER_ANNA = '01950000-0000-7000-8000-000000000031'
const USER_BORIS = '01950000-0000-7000-8000-000000000032'
const USER_DINA = '01950000-0000-7000-8000-000000000033'
const CHANNEL_DIRECT = '01950000-0000-7000-8000-000000000301'
const CHANNEL_GROUP = '01950000-0000-7000-8000-000000000302'
const CHANNEL_NEW = '01950000-0000-7000-8000-000000000399'

const DIRECTORY_USERS = [
  { id: USER_ACTOR, full_name: 'Вы (Текущий)', status: 'active' },
  { id: USER_ANNA, full_name: 'Анна Соколова', status: 'active' },
  { id: USER_BORIS, full_name: 'Борис Петров', status: 'active' },
  { id: USER_DINA, full_name: 'Дина Орлова', status: 'active' },
]

const mobileFlag = ref(false)
vi.mock('@vueuse/core', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@vueuse/core')>()
  return {
    ...actual,
    useMediaQuery: () => mobileFlag,
  }
})

vi.mock('~/components/ui/FxSheet.vue', () => ({
  default: defineComponent({
    name: 'FxSheet',
    props: {
      show: { type: Boolean, default: false },
      title: { type: String, default: '' },
      busy: { type: Boolean, default: false },
    },
    emits: ['close', 'after-leave'],
    setup(props, { slots, emit }) {
      return () => props.show
        ? h('div', { class: 'fx-sheet-stub', 'data-title': props.title, 'data-busy': String(props.busy) }, [
            h('button', {
              type: 'button',
              'data-sheet-close': 'true',
              onClick: () => { if (!props.busy) emit('close') },
            }, 'CloseSheet'),
            slots.default?.(),
            slots.footer?.(),
          ])
        : null
    },
  }),
}))

const ConversationStub = defineComponent({
  name: 'Conversation',
  props: {
    id: { type: String, required: true },
    kind: { type: String, required: true },
    channelKind: { type: String, default: null },
    title: { type: String, default: '' },
  },
  setup(props) {
    return () => h('div', {
      class: 'conversation-stub',
      'data-selected-id': props.id,
      'data-channel-kind': props.channelKind ?? '',
    }, props.title)
  },
})

function makeWorkspace(permissions = ['messenger.chats.read', 'messenger.channel.read', 'messenger.channel.create', 'messenger.channel.membership']) {
  return {
    actor: USER_ACTOR,
    company: COMPANY_ID,
    all_projects: true,
    chat_write: true,
    disk_write: true,
    task_submit: true,
    permissions,
    users: [{ id: USER_ACTOR, name: 'Вы (Текущий)' }],
    projects: [],
    tasks: [],
    departments: [],
    roles: [{ id: ROLE_ID, name: 'Сотрудник', code: 'employee' }],
    assignments: [],
  }
}

function createMemoryStorage(): Storage {
  const data = new Map<string, string>()
  return {
    get length() { return data.size },
    clear() { data.clear() },
    getItem(key: string) { return data.get(key) ?? null },
    key(index: number) { return [...data.keys()][index] ?? null },
    removeItem(key: string) { data.delete(key) },
    setItem(key: string, value: string) { data.set(key, String(value)) },
  }
}

let activePinia = createPinia()
let activeQueryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })

function setupRuntime(options: {
  permissions?: string[]
  users?: typeof DIRECTORY_USERS
  fetchImpl?: (url: string, init?: RequestInit) => Promise<Response>
} = {}) {
  const users = options.users ?? DIRECTORY_USERS
  const call = vi.fn(async (operation: string) => {
    if (operation === 'org.users.index') {
      return {
        data: users,
        meta: { has_more: false, next_cursor: null },
      }
    }
    throw new Error(`Unexpected operation: ${operation}`)
  })
  const api = {
    workspace: vi.fn(async () => makeWorkspace(options.permissions)),
    call: call as unknown as ApiTransport['call'],
  } as Partial<ApiTransport> as ApiTransport
  setApiRuntime({
    api,
    config: {
      ...DEFAULT_RUNTIME_CONFIG,
      apiMode: 'live',
      apiBaseUrl: window.location.origin,
      uiVersion: '1.0.0',
    },
    queryClient: activeQueryClient,
  })
  const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
    const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url
    if (options.fetchImpl) return options.fetchImpl(url, init)
    return new Response(JSON.stringify({ data: [] }), { status: 200, headers: { 'Content-Type': 'application/json' } })
  })
  vi.stubGlobal('fetch', fetchMock)
  return { call, fetchMock }
}

function seedSession() {
  const session = useSessionStore()
  session.activeAccountId = ACCOUNT_ID
  session.activeCompanyId = COMPANY_ID
  session.activeRoleId = ROLE_ID
  session.assertion = 'test-assertion'
  session.assertionExpiresAt = Date.now() + 60_000
  session.identity = {
    id: USER_ACTOR,
    email: 'actor@example.com',
    fullName: 'Вы (Текущий)',
    avatarUrl: null,
    locale: 'ru-RU',
    timezone: 'Europe/Moscow',
  }
  const shell = useShellStore()
  shell.bootstrap = null
  return { session, shell }
}

async function makeWrapper(component: unknown, props: Record<string, unknown>, initialRoute = '/messenger/chats') {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/messenger/chats', component: { render: () => h('div') } },
      { path: '/messenger/tasks', component: { render: () => h('div') } },
    ],
  })
  await router.push(initialRoute)
  await router.isReady()
  const Root = defineComponent({
    setup() {
      return () => h(NConfigProvider, null, {
        default: () => h(NMessageProvider, null, {
          default: () => h(component as ReturnType<typeof defineComponent>, props),
        }),
      })
    },
  })
  const wrapper = mount(Root, {
    global: {
      plugins: [vaporInteropPlugin, activePinia, [VueQueryPlugin, { queryClient: activeQueryClient }], router],
      stubs: {
        Conversation: ConversationStub,
        NuxtLink: RouterLink,
      },
    },
  })
  return { wrapper, router, queryClient: activeQueryClient }
}

function deferred<T>() {
  let resolve!: (value: T) => void
  let reject!: (reason?: unknown) => void
  const promise = new Promise<T>((res, rej) => {
    resolve = res
    reject = rej
  })
  return { promise, resolve, reject }
}

beforeEach(() => {
  mobileFlag.value = false
  const storage = createMemoryStorage()
  vi.stubGlobal('localStorage', storage)
  Object.defineProperty(window, 'localStorage', { value: storage, configurable: true })
  activePinia = createPinia()
  setActivePinia(activePinia)
  activeQueryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  seedSession()
})

afterEach(() => {
  document.body.innerHTML = ''
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

describe('messengerChannels helpers', () => {
  it('describes publishing and history rules for channel types and subjects', () => {
    expect(CHANNEL_TYPE_OPTIONS.map((o) => o.id)).toEqual([
      'direct',
      'group_dm',
      'team_public',
      'team_private',
      'announcement',
    ])
    expect(getChannelAccessSummary('direct').label).toBe('Личный диалог')
    const publishing = CHANNEL_TYPE_OPTIONS.find(option => option.id === 'announcement')!.publishing
    expect(publishing).toContain('владелец и модератор')
    expect(getChannelAccessSummary('announcement').publishing).toBe(publishing)
    expect(getChannelAccessSummary('team_private').history).toContain('скрыта')
    expect(getChannelAccessSummary('project').label).toBe('Обсуждение проекта')
    expect(getChannelAccessSummary('unknown').label).toBe('Чат')
  })

  it('protects last owner, multiple owners, guests and self', () => {
    const soloOwner: DiscussionMember[] = [
      { user_id: USER_ACTOR, role: 'owner', history_visible: true },
      { user_id: USER_ANNA, role: 'moderator', history_visible: true },
      { user_id: USER_BORIS, role: 'participant', history_visible: false },
    ]
    expect(countOwners(soloOwner)).toBe(1)
    expect(getMemberProtectionReason(soloOwner[0]!, soloOwner, USER_ANNA)).toContain('Последний владелец')
    expect(canChangeMemberRole(soloOwner[0]!, { canManage: true, canChangeRole: true }, soloOwner, USER_ANNA)).toBe(false)
    expect(canRemoveMember(soloOwner[0]!, { canManage: true, canRemove: true, canChangeRole: true }, soloOwner, USER_ANNA)).toBe(false)

    // Self protection
    expect(getMemberProtectionReason(soloOwner[1]!, soloOwner, USER_ANNA)).toContain('Это вы')
    expect(canRemoveMember(soloOwner[1]!, { canManage: true, canRemove: true, canChangeRole: true }, soloOwner, USER_ANNA)).toBe(false)

    // Two owners
    const twoOwners: DiscussionMember[] = [
      { user_id: USER_ACTOR, role: 'owner', history_visible: true },
      { user_id: USER_ANNA, role: 'owner', history_visible: true },
      { user_id: USER_BORIS, role: 'guest', history_visible: false },
    ]
    expect(countOwners(twoOwners)).toBe(2)
    expect(getMemberProtectionReason(twoOwners[0]!, twoOwners, USER_DINA)).toBe('Владелец — нельзя исключить или понизить роль')
    expect(getMemberProtectionReason(twoOwners[2]!, twoOwners, USER_DINA)).toContain('Гость')

    // Moderator / participant rules
    expect(canChangeMemberRole(soloOwner[2]!, { canManage: true, canChangeRole: true }, soloOwner, USER_ACTOR)).toBe(true)
    expect(canRemoveMember(soloOwner[1]!, { canManage: true, canRemove: true, canChangeRole: false }, soloOwner, USER_ACTOR)).toBe(false)
    expect(canRemoveMember(soloOwner[1]!, { canManage: true, canRemove: true, canChangeRole: true }, soloOwner, USER_ACTOR)).toBe(true)
  })

  it('filters members and directory people and detects duplicate channel titles', () => {
    const names = new Map<string, string>([
      [USER_ACTOR, 'Иван Владелец'],
      [USER_ANNA, 'Анна Соколова'],
      [USER_BORIS, 'Борис Петров'],
    ])
    const members: DiscussionMember[] = [
      { user_id: USER_ACTOR, role: 'owner', history_visible: true },
      { user_id: USER_ANNA, role: 'moderator', history_visible: true },
      { user_id: USER_BORIS, role: 'participant', history_visible: false },
    ]
    expect(filterMembersList(members, names, 'модератор').map((m) => m.user_id)).toEqual([USER_ANNA])
    expect(filterMembersList(members, names, 'борис').map((m) => m.user_id)).toEqual([USER_BORIS])

    expect(filterDirectoryPeople(names, 'анн', new Set([USER_ACTOR])).map(([id]) => id)).toEqual([USER_ANNA])
    expect(filterDirectoryPeople(names, 'яяя', new Set([USER_ACTOR]), USER_BORIS).map(([id]) => id)).toEqual([USER_BORIS])

    const existing = [{ title: 'Команда продаж', channel_kind: 'group_dm' }]
    expect(hasDuplicateChannelTitle(existing, 'group_dm', '  команда продаж  ')).toBe(true)
    expect(hasDuplicateChannelTitle(existing, 'team_public', 'Команда продаж')).toBe(false)
    expect(hasDuplicateChannelTitle(existing, 'direct', 'Команда продаж')).toBe(false)
  })

  it('classifies HTTP and network errors for channel mutations', () => {
    expect(describeChannelMutationError(new DiscussionHttpError(403), 'create').definitive).toBe(true)
    expect(describeChannelMutationError(new DiscussionHttpError(403), 'create').message).toContain('сохранены')
    expect(describeChannelMutationError(new DiscussionHttpError(409), 'change_member').needsRefresh).toBe(true)
    expect(describeChannelMutationError(new DiscussionHttpError(409, 'command_in_progress'), 'change_member').retryable).toBe(true)
    expect(describeChannelMutationError(new DiscussionHttpError(422), 'create').message).toContain('Проверьте')
    expect(describeChannelMutationError(new TypeError('Failed to fetch'), 'create').retryable).toBe(true)
    expect(describeChannelMutationError(new DiscussionHttpError(422, 'invalid', 'Название слишком короткое'), 'create').message).toBe('Название слишком короткое')
    expect(describeChannelMutationError(new DiscussionHttpError(422, 'invalid', 'Unprocessable Content'), 'create').message).toContain('Проверьте')
  })
})

describe('ChannelDetails.vue', () => {
  it('renders access summary, protects last owner and self, filters members and confirms removal', async () => {
    setupRuntime()
    const roster: DiscussionMember[] = [
      { user_id: USER_ACTOR, role: 'owner', history_visible: true },
      { user_id: USER_ANNA, role: 'moderator', history_visible: true },
      { user_id: USER_BORIS, role: 'participant', history_visible: false },
    ]
    const listMembers = vi.fn(async () => [...roster])
    const changeMember = vi.fn(async () => undefined)
    const { wrapper } = await makeWrapper(ChannelDetails, {
      show: true,
      title: 'Проектная группа',
      channelKind: 'team_private',
      actorId: USER_ACTOR,
      canManage: true,
      canAdd: true,
      canRemove: true,
      canChangeRole: true,
      canList: true,
      files: [],
      listMembers,
      changeMember,
      download: vi.fn(async () => undefined),
    })
    await flushPromises()

    expect(wrapper.find('[data-channel-access-summary]').text()).toContain('Закрытый чат')
    expect(wrapper.find('[data-channel-notifications]').exists()).toBe(true)

    // Last owner row has protection note and no action buttons
    const ownerRow = wrapper.find(`[data-member-id="${USER_ACTOR}"]`)
    expect(ownerRow.text()).toContain('(вы)')
    expect(ownerRow.find('[data-member-protection]').text()).toContain('Последний владелец')
    expect(ownerRow.findAll('button')).toHaveLength(0)

    // Member with hidden history shows meta hint
    const borisRow = wrapper.find(`[data-member-id="${USER_BORIS}"]`)
    expect(borisRow.text()).toContain('История до входа скрыта')

    // Search filters members
    await wrapper.find('[data-member-search]').setValue('анна')
    expect(wrapper.findAll('.member-row')).toHaveLength(1)
    expect(wrapper.find('.member-row').attributes('data-member-id')).toBe(USER_ANNA)
    await wrapper.find('[data-member-search]').setValue('неизвестный')
    expect(wrapper.text()).toContain('Участники не найдены')
    await wrapper.find('[data-member-search]').setValue('')

    // Removal requires inline confirmation showing consequences
    const annaRow = wrapper.find(`[data-member-id="${USER_ANNA}"]`)
    const removeBtn = annaRow.findAll('button').find((b) => b.text().includes('Исключить'))!
    await removeBtn.trigger('click')
    expect(changeMember).not.toHaveBeenCalled()
    expect(wrapper.find('[data-remove-confirm]').text()).toContain('Доступ к переписке и файлам будет закрыт')

    // Cancel preserves member
    const cancelBtn = wrapper.find('[data-remove-confirm]').findAll('button').find((b) => b.text() === 'Отмена')!
    await cancelBtn.trigger('click')
    expect(wrapper.find('[data-remove-confirm]').exists()).toBe(false)
    expect(changeMember).not.toHaveBeenCalled()

    // Confirm removes member
    await removeBtn.trigger('click')
    const confirmBtn = wrapper.find('[data-remove-confirm]').findAll('button').find((b) => b.text().includes('Подтвердить исключение'))!
    await confirmBtn.trigger('click')
    await flushPromises()
    expect(changeMember).toHaveBeenCalledWith(USER_ANNA, null, false)
    expect(changeMember).toHaveBeenCalledTimes(1)
  })

  it('prevents duplicate adds and double-click mutations, and preserves form input on 403/409/422/network', async () => {
    setupRuntime()
    const roster: DiscussionMember[] = [
      { user_id: USER_ACTOR, role: 'owner', history_visible: true },
      { user_id: USER_ANNA, role: 'participant', history_visible: true },
    ]
    const listMembers = vi.fn(async () => [...roster])
    const pendingAdd = deferred<void>()
    const changeMember = vi.fn(() => pendingAdd.promise)

    const { wrapper } = await makeWrapper(ChannelDetails, {
      show: true,
      title: 'Группа',
      channelKind: 'group_dm',
      actorId: USER_ACTOR,
      canManage: true,
      canAdd: true,
      canRemove: true,
      canChangeRole: true,
      canList: true,
      files: [],
      listMembers,
      changeMember,
      download: vi.fn(async () => undefined),
    })
    await flushPromises()

    // Existing members (actor and Anna) are excluded from the add picker
    const optionValues = wrapper.find('[data-add-member-form] select').findAll('option').map((o) => o.attributes('value'))
    expect(optionValues).not.toContain(USER_ACTOR)
    expect(optionValues).not.toContain(USER_ANNA)
    expect(optionValues).toContain(USER_BORIS)
    expect(optionValues).toContain(USER_DINA)

    // Pick Boris via search, set moderator + historyVisible
    await wrapper.find('[data-add-member-search]').setValue('бор')
    const addSelects = wrapper.find('[data-add-member-form]').findAll('select')
    await addSelects[0]!.setValue(USER_BORIS)
    await addSelects[1]!.setValue('moderator')
    await wrapper.find('[data-add-member-form] input[type="checkbox"]').setValue(true)

    // Double submit while pending sends only one call
    await wrapper.find('[data-add-member-form]').trigger('submit')
    await wrapper.find('[data-add-member-form]').trigger('submit')
    expect(changeMember).toHaveBeenCalledTimes(1)
    expect(changeMember).toHaveBeenCalledWith(USER_BORIS, 'moderator', true)

    // Close is blocked while busy
    await wrapper.find('[data-sheet-close]').trigger('click')
    expect(wrapper.find('.fx-sheet-stub').attributes('data-busy')).toBe('true')

    // Reject with 409 -> input preserved and refresh button shown
    pendingAdd.reject(new DiscussionHttpError(409))
    await flushPromises()
    expect(wrapper.find('[role="alert"]').text()).toContain('Конфликт')
    expect((wrapper.find('[data-add-member-form]').findAll('select')[0]!.element as HTMLSelectElement).value).toBe(USER_BORIS)
    expect((wrapper.find('[data-add-member-form]').findAll('select')[1]!.element as HTMLSelectElement).value).toBe('moderator')
    expect((wrapper.find('[data-add-member-form] input[type="checkbox"]').element as HTMLInputElement).checked).toBe(true)

    // Reject with 403 -> input still preserved
    changeMember.mockRejectedValueOnce(new DiscussionHttpError(403))
    await wrapper.find('[data-add-member-form]').trigger('submit')
    await flushPromises()
    expect(wrapper.find('[role="alert"]').text()).toContain('Недостаточно прав')
    expect((wrapper.find('[data-add-member-form]').findAll('select')[0]!.element as HTMLSelectElement).value).toBe(USER_BORIS)

    // Reject with 422 -> input still preserved
    changeMember.mockRejectedValueOnce(new DiscussionHttpError(422))
    await wrapper.find('[data-add-member-form]').trigger('submit')
    await flushPromises()
    expect(wrapper.find('[role="alert"]').text()).toContain('Некорректные параметры')
    expect((wrapper.find('[data-add-member-form]').findAll('select')[0]!.element as HTMLSelectElement).value).toBe(USER_BORIS)

    // Reject with network error -> input still preserved
    changeMember.mockRejectedValueOnce(new TypeError('Network down'))
    await wrapper.find('[data-add-member-form]').trigger('submit')
    await flushPromises()
    expect(wrapper.find('[role="alert"]').text()).toContain('Нет связи с сервером')
    expect((wrapper.find('[data-add-member-form]').findAll('select')[0]!.element as HTMLSelectElement).value).toBe(USER_BORIS)

    // Mutation succeeds, but roster refresh fails -> add form is cleared (prevents duplicate re-add)
    changeMember.mockResolvedValueOnce(undefined)
    listMembers.mockRejectedValueOnce(new TypeError('Timeout'))
    await wrapper.find('[data-add-member-form]').trigger('submit')
    await flushPromises()
    expect(wrapper.find('[role="alert"]').text()).toContain('Изменение сохранено')
    expect((wrapper.find('[data-add-member-form]').findAll('select')[0]!.element as HTMLSelectElement).value).toBe('')
  })

  it('toggles moderator role for participant and prevents double-click', async () => {
    setupRuntime()
    const roster: DiscussionMember[] = [
      { user_id: USER_ACTOR, role: 'owner', history_visible: true },
      { user_id: USER_BORIS, role: 'participant', history_visible: true },
    ]
    const listMembers = vi.fn(async () => [...roster])
    const pendingRole = deferred<void>()
    const changeMember = vi.fn(() => pendingRole.promise)

    const { wrapper } = await makeWrapper(ChannelDetails, {
      show: true,
      title: 'Группа',
      channelKind: 'group_dm',
      actorId: USER_ACTOR,
      canManage: true,
      canAdd: false,
      canRemove: true,
      canChangeRole: true,
      canList: true,
      files: [],
      listMembers,
      changeMember,
      download: vi.fn(async () => undefined),
    })
    await flushPromises()

    const roleBtn = wrapper.find(`[data-member-id="${USER_BORIS}"]`).findAll('button')
      .find((b) => b.text().includes('Назначить модератором'))!
    await roleBtn.trigger('click')
    await roleBtn.trigger('click')
    expect(changeMember).toHaveBeenCalledTimes(1)
    expect(changeMember).toHaveBeenCalledWith(USER_BORIS, 'moderator', true)

    roster[1] = { user_id: USER_BORIS, role: 'moderator', history_visible: true }
    pendingRole.resolve()
    await flushPromises()
    expect(wrapper.find(`[data-member-id="${USER_BORIS}"]`).text()).toContain('Снять роль модератора')
  })
})

describe('MessengerScreen.vue create chat modal', () => {
  it('does not reveal a cached duplicate after directory access is revoked', async () => {
    let allowed = true
    setupRuntime({
      fetchImpl: async url => url.endsWith('/comms/channels') && allowed
        ? Response.json({ data: [{ id: CHANNEL_GROUP, title: 'Скрытый', channel_kind: 'group_dm' }] })
        : new Response('{}', { status: 403 }),
    })
    const { wrapper, queryClient } = await makeWrapper(MessengerScreen, {})
    await flushPromises()
    expect(wrapper.text()).toContain('Скрытый')
    allowed = false
    await queryClient.refetchQueries()
    await flushPromises()
    await wrapper.get('button[aria-label="Создать чат"]').trigger('click')
    await wrapper.get('.fx-sheet-stub select').setValue('group_dm')
    await wrapper.get('.fx-sheet-stub input:not([type="search"]):not([type="checkbox"])').setValue('Скрытый')
    expect(wrapper.find('[data-duplicate-title-warning]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('opens existing direct dialog without creating duplicate and keeps header channel kind label', async () => {
    const channelRows = [
      { id: CHANNEL_DIRECT, title: 'Анна Соколова', channel_kind: 'direct', is_frozen: false, unread_count: 0 },
      { id: CHANNEL_GROUP, title: 'Команда релиза', channel_kind: 'group_dm', is_frozen: false, unread_count: 0 },
    ]
    const { fetchMock } = setupRuntime({
      fetchImpl: async (url, init) => {
        if (url.endsWith('/api/v1/comms/channels') && (!init?.method || init.method === 'GET')) {
          return new Response(JSON.stringify({ data: channelRows }), { status: 200, headers: { 'Content-Type': 'application/json' } })
        }
        if (url.endsWith('/api/v1/comms/direct') && init?.method === 'POST') {
          return new Response(JSON.stringify({ data: { id: CHANNEL_DIRECT } }), { status: 200, headers: { 'Content-Type': 'application/json' } })
        }
        return new Response('{}', { status: 404 })
      },
    })

    const { wrapper, router } = await makeWrapper(MessengerScreen, {})
    await router.isReady()
    await flushPromises()

    await wrapper.find('button[aria-label="Создать чат"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-create-type-summary]').text()).toContain('без создания копии')
    expect(wrapper.find('[data-selected-count]').text()).toBe('Выбрано: 0')

    // Search recipient excludes self and keeps selection
    await wrapper.find('[data-recipient-search]').setValue('анна')
    const select = wrapper.find('.fx-sheet-stub select')
    const recipientSelect = wrapper.findAll('.fx-sheet-stub select')[1]!
    expect(recipientSelect.findAll('option').map((o) => o.attributes('value'))).not.toContain(USER_ACTOR)
    await recipientSelect.setValue(USER_ANNA)
    await wrapper.find('[data-recipient-search]').setValue('борис')
    expect((recipientSelect.element as HTMLSelectElement).value).toBe(USER_ANNA)
    expect(wrapper.find('[data-selected-count]').text()).toBe('Выбрано: 1')
    expect(select.exists()).toBe(true)

    await wrapper.find('[data-create-submit]').trigger('click')
    await flushPromises()

    const directCalls = fetchMock.mock.calls.filter(([u, init]) => String(u).endsWith('/api/v1/comms/direct') && init?.method === 'POST')
    expect(directCalls).toHaveLength(1)
    expect(router.currentRoute.value.query.chat).toBe(CHANNEL_DIRECT)
    expect(wrapper.find('header').text()).toContain('Личный диалог')
    expect(wrapper.find('.fx-sheet-stub').exists()).toBe(false)
  })

  it('prevents double-click on create, shows duplicate warning and preserves inputs on 403/409/422/network', async () => {
    const channelRows = [
      { id: CHANNEL_GROUP, title: 'Команда релиза', channel_kind: 'group_dm', is_frozen: false, unread_count: 0 },
    ]
    let createAttempt = 0
    const firstCreate = deferred<Response>()
    const { fetchMock } = setupRuntime({
      fetchImpl: async (url, init) => {
        if (url.endsWith('/api/v1/comms/channels') && (!init?.method || init.method === 'GET')) {
          return new Response(JSON.stringify({ data: channelRows }), { status: 200, headers: { 'Content-Type': 'application/json' } })
        }
        if (url.endsWith('/api/v1/comms/channels') && init?.method === 'POST') {
          createAttempt += 1
          if (createAttempt === 1) return firstCreate.promise
          if (createAttempt === 2) return new Response(JSON.stringify({ code: 'forbidden' }), { status: 403 })
          if (createAttempt === 3) return new Response(JSON.stringify({ code: 'conflict' }), { status: 409 })
          if (createAttempt === 4) return new Response(JSON.stringify({ code: 'validation_failed' }), { status: 422 })
          throw new TypeError('Offline')
        }
        return new Response('{}', { status: 404 })
      },
    })

    const { wrapper, router } = await makeWrapper(MessengerScreen, {})
    await router.isReady()
    await flushPromises()

    await wrapper.find('button[aria-label="Создать чат"]').trigger('click')
    await flushPromises()

    // Switch to group_dm
    await wrapper.find('.fx-sheet-stub select').setValue('group_dm')
    await flushPromises()

    // Enter duplicate title -> warning shown
    const titleInput = wrapper.find('.fx-sheet-stub input:not([type="search"]):not([type="checkbox"])')
    await titleInput.setValue('  команда релиза ')
    expect(wrapper.find('[data-duplicate-title-warning]').exists()).toBe(true)

    // Pick initial member
    await wrapper.find('[data-initial-member-search]').setValue('анна')
    const annaCheckbox = wrapper.find(`.fx-sheet-stub input[type="checkbox"][value="${USER_ANNA}"]`)
    await annaCheckbox.setValue(true)
    expect(wrapper.find('[data-selected-count]').text()).toBe('Выбрано участников: 1')

    // Double click sends only ONE POST
    await wrapper.find('[data-create-submit]').trigger('click')
    await wrapper.find('[data-create-submit]').trigger('click')
    expect(fetchMock.mock.calls.filter(([u, init]) => String(u).endsWith('/api/v1/comms/channels') && init?.method === 'POST')).toHaveLength(1)

    // First resolves with 500 -> preserves input
    firstCreate.resolve(new Response(JSON.stringify({}), { status: 500 }))
    await flushPromises()
    expect(wrapper.find('.fx-sheet-stub [role="alert"]').text()).toContain('Нет связи с сервером')
    expect((titleInput.element as HTMLInputElement).value).toBe('  команда релиза ')

    // 403 -> preserves input
    await wrapper.find('[data-create-submit]').trigger('click')
    await flushPromises()
    expect(wrapper.find('.fx-sheet-stub [role="alert"]').text()).toContain('Недостаточно прав')
    expect((titleInput.element as HTMLInputElement).value).toBe('  команда релиза ')

    // 409 -> preserves input
    await wrapper.find('[data-create-submit]').trigger('click')
    await flushPromises()
    expect(wrapper.find('.fx-sheet-stub [role="alert"]').text()).toContain('Конфликт')
    expect((titleInput.element as HTMLInputElement).value).toBe('  команда релиза ')

    // 422 -> preserves input
    await wrapper.find('[data-create-submit]').trigger('click')
    await flushPromises()
    expect(wrapper.find('.fx-sheet-stub [role="alert"]').text()).toContain('Проверьте')
    expect((titleInput.element as HTMLInputElement).value).toBe('  команда релиза ')

    // Network failure -> preserves input
    await wrapper.find('[data-create-submit]').trigger('click')
    await flushPromises()
    expect(wrapper.find('.fx-sheet-stub [role="alert"]').text()).toContain('Нет связи с сервером')
    expect((titleInput.element as HTMLInputElement).value).toBe('  команда релиза ')
    expect(wrapper.find('[data-selected-count]').text()).toBe('Выбрано участников: 1')
  })

  it('retries only failed initial members without creating a duplicate channel', async () => {
    let channelCreates = 0
    let borisAttempts = 0
    const { fetchMock } = setupRuntime({
      fetchImpl: async (url, init) => {
        if (url.endsWith('/api/v1/comms/channels') && (!init?.method || init.method === 'GET')) {
          return new Response(JSON.stringify({ data: [] }), { status: 200, headers: { 'Content-Type': 'application/json' } })
        }
        if (url.endsWith('/api/v1/comms/channels') && init?.method === 'POST') {
          channelCreates += 1
          return new Response(JSON.stringify({ data: { id: CHANNEL_NEW } }), { status: 201, headers: { 'Content-Type': 'application/json' } })
        }
        if (url.endsWith(`/api/v1/comms/channels/${CHANNEL_NEW}/members/${USER_ANNA}`) && init?.method === 'PUT') {
          return new Response(null, { status: 204 })
        }
        if (url.endsWith(`/api/v1/comms/channels/${CHANNEL_NEW}/members/${USER_BORIS}`) && init?.method === 'PUT') {
          borisAttempts += 1
          if (borisAttempts === 1) {
            return new Response(JSON.stringify({ code: 'conflict' }), { status: 409 })
          }
          return new Response(null, { status: 204 })
        }
        return new Response('{}', { status: 404 })
      },
    })

    const { wrapper, router } = await makeWrapper(MessengerScreen, {})
    await router.isReady()
    await flushPromises()

    await wrapper.find('button[aria-label="Создать чат"]').trigger('click')
    await flushPromises()

    await wrapper.find('.fx-sheet-stub select').setValue('team_private')
    await flushPromises()
    await wrapper.find('.fx-sheet-stub input:not([type="search"]):not([type="checkbox"])').setValue('Закрытый отдел')
    await wrapper.find(`.fx-sheet-stub input[type="checkbox"][value="${USER_ANNA}"]`).setValue(true)
    await wrapper.find(`.fx-sheet-stub input[type="checkbox"][value="${USER_BORIS}"]`).setValue(true)

    await wrapper.find('[data-create-submit]').trigger('click')
    await flushPromises()

    // Channel created once, Anna succeeded, Boris failed
    expect(channelCreates).toBe(1)
    expect(borisAttempts).toBe(1)
    expect(wrapper.find('.fx-sheet-stub [role="alert"]').text()).toContain('Чат создан, но не удалось добавить 1 уч.')
    expect(wrapper.find('[data-selected-count]').text()).toBe('Не добавлено: 1')
    expect(wrapper.find('[data-create-submit]').text()).toContain('Повторить добавление (1)')

    // Retry ONLY adds Boris — does NOT create another channel or re-add Anna
    await wrapper.find('[data-create-submit]').trigger('click')
    await flushPromises()

    expect(channelCreates).toBe(1)
    expect(borisAttempts).toBe(2)
    expect(fetchMock.mock.calls.filter(([u]) => String(u).includes(USER_ANNA))).toHaveLength(1)
    expect(router.currentRoute.value.query.chat).toBe(CHANNEL_NEW)
    expect(wrapper.find('.fx-sheet-stub').exists()).toBe(false)
  })
})
