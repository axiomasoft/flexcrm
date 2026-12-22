import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, ref, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter, type RouteLocationRaw } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { CellResult } from '~/core/api/cellTransport'
import { ApiError } from '~/core/contracts/problem.contracts'
import type { SidebarEntry } from '~/core/contracts/shell.contracts'
import {
  canRetryProjectProvisioning,
  formatProjectMutationError,
  formatProjectSpaceStatus,
  isProjectMember,
  projectFailedSpaces,
  projectVisibilityConsequence,
} from '~/features/projects/projectMembers'
import ProjectPanel from '~/features/projects/ProjectPanel.vue'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

type Project = CellResult<'projects.project.get'>['data']

const mockCall = vi.fn()

vi.mock('~/core/api/clientSingleton', async (importOriginal) => {
  const actual = await importOriginal<typeof import('~/core/api/clientSingleton')>()
  return {
    ...actual,
    getApiClient: () => ({ call: mockCall }),
  }
})

const ACCOUNT_ID = '01941234-0000-7000-8000-000000000001'
const COMPANY_ID = '01941234-bbbb-7000-8000-000000000010'
const ROLE_ID = '01941234-0000-7000-8000-000000000002'
const OWNER_ME = '01941234-aaaa-7000-8000-000000000001'
const MEMBER_IVAN = '01941234-aaaa-7000-8000-000000000002'
const CANDIDATE_ELENA = '01941234-aaaa-7000-8000-000000000003'
const PROJECT_ID = '01941234-ffff-7000-8000-000000000001'
const DRIVE_ID = '01941234-cccc-7000-8000-000000000020'
const CHAT_ID = '01941234-dddd-7000-8000-000000000030'
const FEED_GROUP_ID = '01941234-eeee-7000-8000-000000000040'
const OP_ID = '01941234-9999-7000-8000-000000000099'

const DEFAULT_USERS = [
  { id: OWNER_ME, full_name: 'Марина Соколова', status: 'active' },
  { id: MEMBER_IVAN, full_name: 'Иван Петров', status: 'active' },
  { id: CANDIDATE_ELENA, full_name: 'Елена Смирнова', status: 'active' },
]

function makeProject(overrides: Partial<Project> = {}): Project {
  return {
    id: PROJECT_ID,
    company_id: COMPANY_ID,
    code: 'ALPHA',
    name: 'Запуск CRM',
    goal: 'Перевести команду продаж в единый проект',
    description: 'Задачи, файлы и обсуждения команды.',
    tags: ['crm'],
    startsOn: '2026-01-10',
    endsOn: '2026-12-31',
    owner_id: OWNER_ME,
    switches: { tasks: true, drive: true, chat: true, feed: true, notifications: true },
    status: 'active',
    visibility: 'internal_company',
    version: 5,
    acl_epoch: 2,
    provisioning_state: 'ready',
    operation_id: OP_ID,
    fence_pending: false,
    resources: { drive: 'ready', chat: 'ready', feed: 'ready' },
    capabilities: ['tasks', 'chat', 'files', 'feed', 'manage', 'members'],
    drive_id: DRIVE_ID,
    chat_space_id: CHAT_ID,
    feed_group_id: FEED_GROUP_ID,
    memberRefs: [
      { userId: OWNER_ME, role: 'project_owner' },
      { userId: MEMBER_IVAN, role: 'project_member' },
    ],
    ...overrides,
  }
}

function makeSidebar(): SidebarEntry[] {
  return [
    { id: 'feed', type: 'item', title: 'Лента', icon: 'newspaper', route: '/feed/all' },
    { id: 'calendar', type: 'item', title: 'Календарь', icon: 'calendar', route: '/work/calendar' },
  ]
}

function createStubLink(router: ReturnType<typeof createRouter>) {
  return defineComponent({
    name: 'NuxtLink',
    props: { to: { type: [String, Object], required: true } },
    setup(props, { slots, attrs }) {
      return () => {
        const resolved = router.resolve(props.to as RouteLocationRaw)
        return h('a', { ...attrs, href: resolved.fullPath }, slots.default?.())
      }
    },
  })
}

async function mountPanel(options: {
  project?: Project
  actorId?: string
  users?: typeof DEFAULT_USERS
  search?: (query: string) => typeof DEFAULT_USERS
  onMutation?: (op: string, input: Record<string, unknown>, headers: Record<string, unknown>) => Promise<unknown>
} = {}) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  const actorId = options.actorId ?? OWNER_ME
  session.$patch({
    activeAccountId: ACCOUNT_ID,
    activeCompanyId: COMPANY_ID,
    activeRoleId: ROLE_ID,
    identity: { id: actorId, email: 'user@test.local', fullName: 'Тестовый Пользователь' },
  })
  const shell = useShellStore()
  shell.$patch({
    bootstrap: {
      tenant: { id: ACCOUNT_ID, name: 'Test', active_company_id: COMPANY_ID },
      navigation: { default_route: '/work/projects', sidebar: makeSidebar() },
    } as typeof shell.$state.bootstrap,
  })

  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/work/projects', component: { render: () => h('div') } },
      { path: '/drive/files', component: { render: () => h('div') } },
      { path: '/work/tasks', component: { render: () => h('div') } },
      { path: '/messenger/chats', component: { render: () => h('div') } },
      { path: '/feed/all', component: { render: () => h('div') } },
      { path: '/work/calendar', component: { render: () => h('div') } },
    ],
  })
  await router.push('/work/projects')
  await router.isReady()

  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  })

  const projectState = options.project ?? makeProject()
  mockCall.mockImplementation(async (op: string, input?: Record<string, unknown>, headers?: Record<string, unknown>) => {
    if (op === 'projects.project.get') return { data: { ...projectState } }
    if (op === 'org.users.index') return { data: options.search?.(String(input?.q)) ?? options.users ?? DEFAULT_USERS, next_cursor: null }
    if (options.onMutation && (op === 'projects.project.update' || op === 'projects.project.change_membership')) {
      return options.onMutation(op, input ?? {}, headers ?? {})
    }
    return { data: {} }
  })

  const panelKey = ref(0)
  const onClose = vi.fn()
  const onAfterLeave = vi.fn()
  const wrapper = mount(defineComponent({
    setup() {
      return () => h(NConfigProvider, null, {
        default: () => h(NMessageProvider, null, {
          default: () => h(ProjectPanel, {
            key: panelKey.value,
            id: projectState.id,
            show: true,
            onClose,
            onAfterLeave,
          }),
        }),
      })
    },
  }), {
    attachTo: document.body,
    global: {
      plugins: [pinia, router, [VueQueryPlugin, { queryClient }], vaporInteropPlugin],
      components: { NuxtLink: createStubLink(router) },
    },
  })

  await flushPromises()
  await nextTick()
  async function remount() {
    panelKey.value++
    await flushPromises()
    await nextTick()
  }
  return { wrapper, onClose, onAfterLeave, remount }
}

function findButtonByText(text: string, root: ParentNode = document.body): HTMLButtonElement | undefined {
  return Array.from(root.querySelectorAll<HTMLButtonElement>('button'))
    .find((btn) => btn.textContent?.trim() === text)
}

async function naiveClick(target: HTMLElement) {
  target.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }))
  target.focus()
  target.dispatchEvent(new MouseEvent('mouseup', { bubbles: true }))
  target.dispatchEvent(new MouseEvent('click', { bubbles: true }))
  await nextTick()
  await flushPromises()
}

async function openNaiveSelect(selector: string, wrapper?: ReturnType<typeof mount>) {
  const trigger = document.body.querySelector<HTMLElement>(`${selector} .n-base-selection`)
  expect(trigger, `select trigger not found for ${selector}`).not.toBeNull()
  await naiveClick(trigger!)
  if (wrapper && !document.body.querySelector('.n-base-select-menu')) {
    // In happy-dom, NModal's focus trap fires a synchronous blur during filterable
    // NSelect's focusSelectionInput(), immediately closing the menu before render.
    const nSel = wrapper.findComponent(selector).findComponent({ name: 'Select' })
    ;(nSel.props('onUpdateShow') as (v: boolean) => void)(true)
    await nextTick()
    await flushPromises()
  }
}

async function selectNaiveOption(selector: string, optionLabel: string, wrapper?: ReturnType<typeof mount>) {
  await openNaiveSelect(selector, wrapper)
  const option = Array.from(document.body.querySelectorAll<HTMLElement>('.n-base-select-option'))
    .find((el) => el.textContent?.trim() === optionLabel)
  expect(option, `option "${optionLabel}" not found`).not.toBeUndefined()
  await naiveClick(option!)
}

describe('UI-13 · projectMembers helpers', () => {
  it('detects members, failed spaces, and retry eligibility', () => {
    const project = makeProject({
      provisioning_state: 'degraded',
      resources: { drive: 'degraded', chat: 'ready', feed: 'degraded' },
    })
    expect(isProjectMember(project, MEMBER_IVAN)).toBe(true)
    expect(isProjectMember(project, CANDIDATE_ELENA)).toBe(false)
    expect(projectFailedSpaces(project)).toEqual(['drive', 'feed'])
    expect(canRetryProjectProvisioning(project, true)).toBe(true)
    expect(canRetryProjectProvisioning(project, false)).toBe(false)
    expect(canRetryProjectProvisioning(makeProject({ operation_id: null }), true)).toBe(false)
  })

  it('formats space statuses with clear labels and reasons', () => {
    const project = makeProject({
      provisioning_state: 'degraded',
      resources: { drive: 'ready', chat: 'provisioning', feed: 'degraded' },
    })
    expect(formatProjectSpaceStatus('drive', project)).toMatchObject({ label: 'Готово', type: 'success', reason: '' })
    expect(formatProjectSpaceStatus('chat', project).label).toBe('Подключается')
    expect(formatProjectSpaceStatus('feed', project).label).toBe('Сбой подключения')
    expect(formatProjectSpaceStatus('feed', project).reason).toContain('Не удалось подтвердить подключение')
  })

  it('explains visibility consequences cleanly', () => {
    expect(projectVisibilityConsequence('private')).toContain('закрытым')
    expect(projectVisibilityConsequence('internal_company')).toContain('открытым')
  })

  it('maps 403, 404, 409, 422, 503 fence_pending and network errors', () => {
    expect(formatProjectMutationError(new ApiError({ status: 403 })).clearPending).toBe(true)
    expect(formatProjectMutationError(new ApiError({ status: 404 })).needsRefresh).toBe(true)
    expect(formatProjectMutationError(new ApiError({ status: 409, error_code: 'projects.membership_changed' })).message)
      .toContain('Состав команды')
    expect(formatProjectMutationError(new ApiError({ status: 409, error_code: 'projects.invalid_owner' })).message)
      .toContain('Руководителя')
    expect(formatProjectMutationError(new ApiError({ status: 409, error_code: 'projects.operation_mismatch' })).message)
      .toContain('Операция подготовки')
    expect(formatProjectMutationError(new ApiError({ status: 409 })).message).toContain('Конфликт версий')
    expect(formatProjectMutationError(new ApiError({ status: 422, errors: { role: ['invalid'] } })).message)
      .toContain('role')
    expect(formatProjectMutationError(new ApiError({ status: 503, error_code: 'projects.fence_pending' })))
      .toMatchObject({ clearPending: false, needsRefresh: true })
    expect(formatProjectMutationError(new TypeError('Failed to fetch')))
      .toMatchObject({ clearPending: false, needsRefresh: false })
  })
})

describe('UI-13 · ProjectPanel members, restrictions, and recovery', () => {
  let confirmSpy: ReturnType<typeof vi.fn>
  let originalConfirm: PropertyDescriptor | undefined

  beforeEach(() => {
    mockCall.mockReset()
    const storage = new Map<string, string>()
    vi.stubGlobal('localStorage', {
      getItem: (key: string) => storage.get(key) ?? null,
      setItem: (key: string, value: string) => storage.set(key, value),
      removeItem: (key: string) => storage.delete(key),
    })
    originalConfirm = Object.getOwnPropertyDescriptor(window, 'confirm')
    confirmSpy = vi.fn(() => {
      throw new Error('window.confirm must not be called')
    })
    Object.defineProperty(window, 'confirm', {
      configurable: true,
      writable: true,
      value: confirmSpy,
    })
  })

  afterEach(() => {
    if (originalConfirm) {
      Object.defineProperty(window, 'confirm', originalConfirm)
    } else {
      delete (window as { confirm?: unknown }).confirm
    }
    vi.unstubAllGlobals()
    document.body.innerHTML = ''
  })

  it('invites a new member with selected role and excludes existing members/owner from choices', async () => {
    const mutations: { op: string; input: Record<string, unknown>; headers: Record<string, unknown> }[] = []
    const { wrapper } = await mountPanel({
      onMutation: async (op, input, headers) => {
        mutations.push({ op, input, headers })
        return { data: { user_id: CANDIDATE_ELENA, role: 'project_moderator', action: 'add', version: 6, acl_epoch: 3 } }
      },
    })
    try {
      // Open invite user select and check owner/existing member are excluded
      await openNaiveSelect('[data-invite-user]', wrapper)
      const optionTexts = Array.from(document.body.querySelectorAll<HTMLElement>('.n-base-select-option'))
        .map((el) => el.textContent?.trim())
      expect(optionTexts).toEqual(['Елена Смирнова'])
      Array.from(document.body.querySelectorAll<HTMLElement>('.n-base-select-option'))[0]!.click()
      await nextTick()

      await selectNaiveOption('[data-invite-role]', 'Модератор')

      const submitBtn = document.body.querySelector<HTMLButtonElement>('[data-invite-submit]')!
      expect(submitBtn.disabled).toBe(false)
      submitBtn.click()
      await flushPromises()
      await nextTick()

      expect(mutations).toHaveLength(1)
      expect(mutations[0]!.op).toBe('projects.project.change_membership')
      expect(mutations[0]!.input).toEqual({
        id: PROJECT_ID,
        userId: CANDIDATE_ELENA,
        action: 'add',
        role: 'project_moderator',
        expectedVersion: 5,
      })
      expect(typeof mutations[0]!.headers.idempotencyKey).toBe('string')
      expect(document.body.querySelector('[data-mutation-status]')?.textContent).toContain('Команда принята')
      expect(confirmSpy).not.toHaveBeenCalled()
    } finally {
      wrapper.unmount()
    }
  })

  it('prevents double submits and replays an uncertain invite across remount and command_busy', async () => {
    const project = makeProject()
    const attempts: { key: unknown; input: Record<string, unknown> }[] = []
    const { wrapper, remount } = await mountPanel({
      project,
      onMutation: async (_op, input, headers) => {
        attempts.push({ key: headers.idempotencyKey, input: { ...input } })
        if (attempts.length === 1) {
          project.version = 6
          throw new TypeError('Network lost')
        }
        if (attempts.length === 2) throw new ApiError({ status: 409, error_code: 'projects.command_busy' })
        return { data: { user_id: CANDIDATE_ELENA, role: 'project_member', action: 'add', version: 6, acl_epoch: 3 } }
      },
    })
    try {
      await selectNaiveOption('[data-invite-user]', 'Елена Смирнова', wrapper)
      const submitBtn = document.body.querySelector<HTMLButtonElement>('[data-invite-submit]')!
      // Rapid double-click must only dispatch one command
      submitBtn.click()
      submitBtn.click()
      await flushPromises()
      await nextTick()

      expect(attempts).toHaveLength(1)
      expect(document.body.querySelector('[data-mutation-error]')?.textContent).toContain('не получен')

      await remount()
      expect(document.body.textContent).toContain('Приглашение: Елена Смирнова')
      const retryBtn = document.body.querySelector<HTMLButtonElement>('[data-retry-command]')!
      retryBtn.click()
      await flushPromises()
      await nextTick()

      expect(document.body.querySelector('[data-mutation-error]')?.textContent).toContain('Повторите')
      document.body.querySelector<HTMLButtonElement>('[data-retry-command]')!.click()
      await flushPromises()
      expect(attempts[0]!.key).toBeTruthy()
      expect(attempts[0]!.input.expectedVersion).toBe(5)
      expect(attempts).toEqual([attempts[0], attempts[0], attempts[0]])
      expect(document.body.querySelector('[data-retry-command]')).toBeNull()
      expect(document.body.querySelector('[data-mutation-status]')?.textContent).toContain('Команда принята')
    } finally {
      wrapper.unmount()
    }
  })

  it('changes member role via dedicated sheet with employee name and no window.confirm', async () => {
    const mutations: Record<string, unknown>[] = []
    const { wrapper } = await mountPanel({
      onMutation: async (_op, input) => {
        mutations.push(input)
        return { data: { user_id: MEMBER_IVAN, role: 'project_moderator', action: 'upsert', version: 6, acl_epoch: 3 } }
      },
    })
    try {
      // Owner row must not have role/remove buttons
      expect(document.body.querySelector(`[data-member-role-action="${OWNER_ME}"]`)).toBeNull()
      expect(document.body.querySelector(`[data-member-remove="${OWNER_ME}"]`)).toBeNull()

      document.body.querySelector<HTMLButtonElement>(`[data-member-role-action="${MEMBER_IVAN}"]`)!.click()
      await nextTick()
      await flushPromises()

      expect(document.body.querySelector('[data-role-sheet-name]')?.textContent?.trim()).toBe('Иван Петров')
      // Confirm button disabled while role unchanged
      expect(document.body.querySelector<HTMLButtonElement>('[data-role-sheet-confirm]')!.disabled).toBe(true)

      await selectNaiveOption('[data-role-sheet-select]', 'Модератор')
      const saveBtn = document.body.querySelector<HTMLButtonElement>('[data-role-sheet-confirm]')!
      expect(saveBtn.disabled).toBe(false)
      saveBtn.click()
      await flushPromises()
      await nextTick()

      expect(mutations).toEqual([{
        id: PROJECT_ID,
        userId: MEMBER_IVAN,
        action: 'upsert',
        role: 'project_moderator',
        expectedVersion: 5,
      }])
      expect(confirmSpy).not.toHaveBeenCalled()
    } finally {
      wrapper.unmount()
    }
  })

  it.each(['removed', 'version', 'roster'])('invalidates an open role confirmation on refresh (%s)', async (change) => {
    const project = makeProject()
    const onMutation = vi.fn()
    const { wrapper } = await mountPanel({ project, onMutation })
    try {
      document.body.querySelector<HTMLButtonElement>(`[data-member-role-action="${MEMBER_IVAN}"]`)!.click()
      await flushPromises()
      await selectNaiveOption('[data-role-sheet-select]', 'Модератор')
      const confirm = document.body.querySelector<HTMLButtonElement>('[data-role-sheet-confirm]')!
      expect(confirm.disabled).toBe(false)

      if (change !== 'roster') project.version = 6
      if (change === 'removed') project.memberRefs = project.memberRefs!.filter((m) => m.userId !== MEMBER_IVAN)
      if (change === 'roster') project.memberRefs = [...project.memberRefs!, { userId: CANDIDATE_ELENA, role: 'project_member' }]
      findButtonByText('Обновить')!.click()
      await flushPromises()
      confirm.click()
      await flushPromises()
      expect(onMutation).not.toHaveBeenCalled()
      expect(document.body.querySelector('[data-mutation-error]')?.textContent).toContain('подтвердите действие заново')
      if (change === 'version') {
        document.body.querySelector<HTMLButtonElement>(`[data-member-role-action="${MEMBER_IVAN}"]`)!.click()
        await flushPromises()
        await selectNaiveOption('[data-role-sheet-select]', 'Модератор')
        document.body.querySelector<HTMLButtonElement>('[data-role-sheet-confirm]')!.click()
        await flushPromises()
        expect(onMutation.mock.calls[0]?.[1]).toMatchObject({ expectedVersion: 6, userId: MEMBER_IVAN })
      }
    } finally {
      wrapper.unmount()
    }
  })

  it('blocks removal when the directory does not identify a member', async () => {
    const onMutation = vi.fn()
    const { wrapper } = await mountPanel({ users: DEFAULT_USERS.slice(0, 1), onMutation })
    try {
      const remove = document.body.querySelector<HTMLButtonElement>(`[data-member-remove="${MEMBER_IVAN}"]`)!
      expect(remove.disabled).toBe(true)
      remove.click()
      await flushPromises()
      expect(document.body.querySelector('[data-remove-sheet-confirm]')).toBeNull()
      expect(onMutation).not.toHaveBeenCalled()
    } finally {
      wrapper.unmount()
    }
  })

  it('retains the member name when the candidate search no longer includes them', async () => {
    const search = vi.fn((q: string) => DEFAULT_USERS.filter((user) => user.full_name.includes(q)))
    const { wrapper } = await mountPanel({ search })
    try {
      wrapper.findComponent('[data-invite-user]').vm.$emit('search', 'Елена')
      await flushPromises()
      expect(search).toHaveBeenLastCalledWith('Елена')
      expect(document.body.querySelector(`[data-member-row="${MEMBER_IVAN}"]`)?.textContent).toContain('Иван Петров')
      document.body.querySelector<HTMLButtonElement>(`[data-member-remove="${MEMBER_IVAN}"]`)!.click()
      await flushPromises()
      expect(document.body.querySelector('[data-remove-sheet-name]')?.textContent).toBe('Иван Петров')
    } finally {
      wrapper.unmount()
    }
  })

  it('removes a member via confirmation sheet with employee name and no window.confirm', async () => {
    const mutations: Record<string, unknown>[] = []
    const { wrapper } = await mountPanel({
      onMutation: async (_op, input) => {
        mutations.push(input)
        return { data: { user_id: MEMBER_IVAN, role: 'project_member', action: 'remove', version: 6, acl_epoch: 3 } }
      },
    })
    try {
      document.body.querySelector<HTMLButtonElement>(`[data-member-remove="${MEMBER_IVAN}"]`)!.click()
      await nextTick()
      await flushPromises()

      expect(document.body.querySelector('[data-remove-sheet-name]')?.textContent?.trim()).toBe('Иван Петров')
      document.body.querySelector<HTMLButtonElement>('[data-remove-sheet-confirm]')!.click()
      await flushPromises()
      await nextTick()

      expect(mutations).toEqual([{
        id: PROJECT_ID,
        userId: MEMBER_IVAN,
        action: 'remove',
        role: 'project_member',
        expectedVersion: 5,
      }])
      expect(confirmSpy).not.toHaveBeenCalled()
    } finally {
      wrapper.unmount()
    }
  })

  it('restricts invited member and outsider views compared to owner', async () => {
    const memberEnv = await mountPanel({
      actorId: MEMBER_IVAN,
      project: makeProject({
        capabilities: ['tasks', 'chat', 'files', 'feed'],
      }),
    })
    try {
      expect(document.body.querySelector('[data-access-hint="readonly-member"]')).not.toBeNull()
      expect(document.body.querySelector('[data-section="project-invite"]')).toBeNull()
      expect(document.body.querySelector('[data-section="project-visibility"]')).toBeNull()
      expect(document.body.querySelector('[data-section="project-danger-zone"]')).toBeNull()
      expect(document.body.querySelector(`[data-member-role-action="${MEMBER_IVAN}"]`)).toBeNull()
      expect(document.body.querySelector(`[data-member-remove="${MEMBER_IVAN}"]`)).toBeNull()
    } finally {
      memberEnv.wrapper.unmount()
    }

    const outsiderEnv = await mountPanel({
      actorId: CANDIDATE_ELENA,
      project: makeProject({
        capabilities: ['join'],
        memberRefs: undefined,
      }),
    })
    try {
      expect(document.body.querySelector('[data-join-project]')).not.toBeNull()
      expect(document.body.querySelector('[data-team-state="restricted"]')).not.toBeNull()
      expect(document.body.querySelector('[data-section="project-invite"]')).toBeNull()
      expect(document.body.querySelector('[data-section="project-danger-zone"]')).toBeNull()
    } finally {
      outsiderEnv.wrapper.unmount()
    }
  })

  it('separates visibility confirmation and archive confirmation displaying project name', async () => {
    const mutations: Record<string, unknown>[] = []
    const { wrapper } = await mountPanel({
      onMutation: async (_op, input) => {
        mutations.push(input)
        return {}
      },
    })
    try {
      expect(document.body.querySelector('[data-section="project-visibility"]')).not.toBeNull()
      expect(document.body.querySelector('[data-section="project-danger-zone"]')).not.toBeNull()

      // Visibility change confirmation
      document.body.querySelector<HTMLButtonElement>('[data-visibility-toggle]')!.click()
      await nextTick()
      expect(document.body.querySelector('[data-confirm="visibility"]')?.textContent).toContain('закрытым')
      document.body.querySelector<HTMLButtonElement>('[data-visibility-confirm]')!.click()
      await flushPromises()
      await nextTick()

      // Archive confirmation must include project name and consequences
      document.body.querySelector<HTMLButtonElement>('[data-archive-trigger]')!.click()
      await nextTick()
      const archiveConfirm = document.body.querySelector('[data-confirm="archive"]')!
      expect(archiveConfirm.textContent).toContain('Запуск CRM')
      expect(archiveConfirm.textContent).toContain('только для чтения')
      document.body.querySelector<HTMLButtonElement>('[data-archive-confirm]')!.click()
      await flushPromises()
      await nextTick()

      expect(mutations).toEqual([
        { id: PROJECT_ID, expectedVersion: 5, visibility: 'private' },
        { id: PROJECT_ID, expectedVersion: 5, status: 'archived' },
      ])
      expect(confirmSpy).not.toHaveBeenCalled()
    } finally {
      wrapper.unmount()
    }
  })

  it('explains archived read-only state and unavailable API restore', async () => {
    const { wrapper } = await mountPanel({
      project: makeProject({
        status: 'archived',
        capabilities: ['tasks', 'chat'],
      }),
    })
    try {
      expect(document.body.querySelector('[data-project-state="archived"]')).not.toBeNull()
      expect(document.body.querySelector('[data-restore-unavailable]')?.textContent).toContain('не поддерживается API')
      expect(document.body.querySelector('[data-section="project-danger-zone"]')).toBeNull()
      expect(document.body.querySelector('[data-section="project-invite"]')).toBeNull()
    } finally {
      wrapper.unmount()
    }
  })

  it('reports degraded provisioning without inferring file permissions or selective retry', async () => {
    const { wrapper } = await mountPanel({
      project: makeProject({
        capabilities: ['manage', 'tasks'],
        provisioning_state: 'degraded',
        resources: { drive: 'degraded', chat: 'degraded', feed: 'degraded' },
        drive_id: undefined,
        chat_space_id: undefined,
        feed_group_id: undefined,
      }),
    })
    try {
      expect(document.body.textContent).not.toContain('Доступ к папке ограничен')
      expect(document.body.querySelector('[data-space-row="drive"]')?.textContent).toContain('Сбой подключения')
      expect(document.body.querySelector('[data-retry-scope]')?.textContent).toContain('общая операция')
      expect(document.body.textContent).not.toContain('только проблемные')
    } finally {
      wrapper.unmount()
    }
  })

  it('shows per-space provisioning state and retries the original operation', async () => {
    const mutations: Record<string, unknown>[] = []
    const { wrapper } = await mountPanel({
      project: makeProject({
        provisioning_state: 'degraded',
        resources: { drive: 'degraded', chat: 'ready', feed: 'provisioning' },
        drive_id: undefined,
      }),
      onMutation: async (_op, input) => {
        mutations.push(input)
        return {}
      },
    })
    try {
      expect(document.body.querySelector('[data-space-row="drive"]')?.textContent).toContain('Сбой подключения')
      expect(document.body.querySelector('[data-space-row="chat"]')?.textContent).toContain('Готово')
      expect(document.body.querySelector('[data-space-row="feed"]')?.textContent).toContain('Подключается')
      expect(document.body.querySelector('[data-retry-scope]')?.textContent).toContain('Диск')
      expect(document.body.querySelector('[data-retry-scope]')?.textContent).not.toContain('Общий чат')

      document.body.querySelector<HTMLButtonElement>('[data-retry-provisioning]')!.click()
      await flushPromises()
      await nextTick()

      expect(mutations).toEqual([{
        id: PROJECT_ID,
        expectedVersion: 5,
        retryOperationId: OP_ID,
      }])
    } finally {
      wrapper.unmount()
    }
  })

  it('blocks mutations with explanation when fence_pending is active', async () => {
    const { wrapper } = await mountPanel({
      project: makeProject({
        fence_pending: true,
        capabilities: ['tasks'],
      }),
    })
    try {
      expect(document.body.querySelector('[data-fence-lock]')?.textContent).toContain('заблокированы')
      expect(document.body.querySelector('[data-section="project-visibility"]')).toBeNull()
      expect(document.body.querySelector('[data-section="project-danger-zone"]')).toBeNull()
      expect(document.body.querySelector('[data-section="project-invite"]')).toBeNull()
      expect(document.body.querySelector('[data-retry-provisioning]')).toBeNull()
    } finally {
      wrapper.unmount()
    }
  })

  it.each([
    {
      label: '403',
      err: new ApiError({ status: 403, title: 'Forbidden' }),
      expectedText: 'Недостаточно прав',
      expectRetry: false,
      expectRefresh: false,
    },
    {
      label: '409',
      err: new ApiError({ status: 409, error_code: 'projects.membership_changed' }),
      expectedText: 'Состав команды уже изменился',
      expectRetry: false,
      expectRefresh: true,
    },
    {
      label: '422',
      err: new ApiError({ status: 422, errors: { userId: ['invalid'] } }),
      expectedText: 'userId',
      expectRetry: false,
      expectRefresh: false,
    },
    {
      label: '503 fence_pending',
      err: new ApiError({ status: 503, error_code: 'projects.fence_pending' }),
      expectedText: 'ещё подтверждается',
      expectRetry: true,
      expectRefresh: true,
    },
  ])('handles $label mutation error accurately', async ({ err, expectedText, expectRetry, expectRefresh }) => {
    const { wrapper } = await mountPanel({
      onMutation: async () => {
        throw err
      },
    })
    try {
      await selectNaiveOption('[data-invite-user]', 'Елена Смирнова', wrapper)
      document.body.querySelector<HTMLButtonElement>('[data-invite-submit]')!.click()
      await flushPromises()
      await nextTick()

      expect(document.body.querySelector('[data-mutation-error]')?.textContent).toContain(expectedText)
      expect(Boolean(document.body.querySelector('[data-retry-command]'))).toBe(expectRetry)
      expect(Boolean(document.body.querySelector('[data-error-refresh]'))).toBe(expectRefresh)
      if (expectRefresh) {
        expect(findButtonByText('Обновить данные')).toBeDefined()
      }
    } finally {
      wrapper.unmount()
    }
  })
})
