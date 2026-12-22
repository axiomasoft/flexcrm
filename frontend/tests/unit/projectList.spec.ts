import { flushPromises, mount } from '@vue/test-utils'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '~/core/contracts/problem.contracts'
import type { ProjectListItem } from '~/features/projects/projectList'
import {
  buildProjectLinks,
  matchesProjectFilters,
  projectActivityMeta,
  projectCoverInitials,
  projectVisibilityLabel,
} from '~/features/projects/projectList'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'
import ProjectList from '~/features/projects/ProjectList.vue'

const mockCall = vi.fn()

vi.mock('~/core/api/clientSingleton', async (importOriginal) => {
  const actual = await importOriginal<typeof import('~/core/api/clientSingleton')>()
  return {
    ...actual,
    getApiClient: () => ({ call: mockCall }),
  }
})

const OWNER_ME = '01941234-aaaa-7000-8000-000000000001'
const OWNER_OTHER = '01941234-aaaa-7000-8000-000000000002'
const COMPANY_ID = '01941234-bbbb-7000-8000-000000000010'
const DRIVE_ID = '01941234-cccc-7000-8000-000000000020'
const CHAT_ID = '01941234-dddd-7000-8000-000000000030'
const FEED_GROUP_ID = '01941234-eeee-7000-8000-000000000040'

function makeProject(index: number, overrides: Partial<ProjectListItem> = {}): ProjectListItem {
  return {
    id: `01941234-ffff-7000-8000-${String(index).padStart(12, '0')}`,
    company_id: COMPANY_ID,
    code: `PRJ-${String(index).padStart(2, '0')}`,
    name: `Проект ${index}`,
    goal: `Цель проекта ${index}`,
    tags: ['m1'],
    owner_id: OWNER_ME,
    status: 'active',
    visibility: 'internal_company',
    provisioning_state: 'ready',
    fence_pending: false,
    resources: { drive: 'ready', chat: 'ready', feed: 'ready' },
    capabilities: ['tasks', 'chat', 'files', 'feed'],
    drive_id: DRIVE_ID,
    chat_space_id: CHAT_ID,
    feed_group_id: FEED_GROUP_ID,
    memberRefs: [
      { userId: OWNER_ME, role: 'project_owner' },
      { userId: OWNER_OTHER, role: 'project_member' },
    ],
    ...overrides,
  }
}

const sampleProjects: ProjectListItem[] = [
  makeProject(1, {
    name: 'Открытый проект Альфа',
    code: 'ALPHA',
    owner_id: OWNER_ME,
    visibility: 'internal_company',
    status: 'active',
    tags: ['crm', 'launch'],
    endsOn: '2026-12-31',
  }),
  makeProject(2, {
    name: 'Закрытая группа Бета',
    code: 'BETA',
    owner_id: OWNER_OTHER,
    visibility: 'private',
    status: 'active',
    tags: ['security'],
    fence_pending: true,
  }),
  makeProject(3, {
    name: 'Архивный проект Гамма',
    code: 'GAMMA',
    owner_id: OWNER_OTHER,
    visibility: 'private',
    status: 'archived',
    tags: ['legacy'],
  }),
  makeProject(4, {
    name: 'Архивный открытый Дельта',
    code: 'DELTA',
    owner_id: OWNER_ME,
    visibility: 'internal_company',
    status: 'archived',
    tags: ['archive'],
  }),
]

async function mountProjectList(
  initialPath = '/work/projects',
  options: { projects?: ProjectListItem[]; users?: { id: string; full_name: string }[]; creationOff?: boolean } = {},
) {
  if (options.creationOff) {
    vi.stubEnv('VITE_FLEXCRM_PROJECT_CREATION', 'off')
  }

  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.$patch({
    activeAccountId: '01941234-0000-7000-8000-000000000001',
    activeCompanyId: COMPANY_ID,
    activeRoleId: '01941234-0000-7000-8000-000000000002',
    identity: {
      id: OWNER_ME,
      email: 'me@test.local',
      fullName: 'Марина Соколова',
    },
  })
  const shell = useShellStore()
  shell.$patch({
    bootstrap: {
      tenant: { account_id: '01941234-0000-7000-8000-000000000001', slug: 'demo', display_name: 'Demo' },
      context: { company_id: COMPANY_ID, active_role_id: '01941234-0000-7000-8000-000000000002', role_epoch: 1 },
      navigation: {
        default_route: '/work/projects',
        sidebar: [
          { id: 'feed', type: 'item', title: 'Лента', route: '/work/feed' },
          { id: 'calendar', type: 'item', title: 'Календарь', route: '/work/calendar' },
          { id: 'projects', type: 'item', title: 'Проекты', route: '/work/projects' },
        ],
      },
    } as any,
  })

  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/work/projects', component: defineComponent({ render: () => h('div') }) },
      { path: '/work/tasks', component: defineComponent({ render: () => h('div') }) },
      { path: '/work/feed', component: defineComponent({ render: () => h('div') }) },
      { path: '/work/calendar', component: defineComponent({ render: () => h('div') }) },
      { path: '/messenger/chats', component: defineComponent({ render: () => h('div') }) },
      { path: '/drive/files', component: defineComponent({ render: () => h('div') }) },
    ],
  })
  await router.push(initialPath)
  await router.isReady()

  const Root = defineComponent({
    setup() {
      return () => h(NConfigProvider, null, {
        default: () => h(NMessageProvider, null, {
          default: () => h('div', { class: 'fx-shell__workspace' }, [
            h('div', { 'data-workspace-list': '', tabindex: '-1' }, [
              h(ProjectList),
            ]),
          ]),
        }),
      })
    },
  })

  const wrapper = mount(Root, {
    attachTo: document.body,
    global: {
      plugins: [pinia, router, vaporInteropPlugin],
      stubs: { ProjectWizard: true },
    },
  })
  await flushPromises()
  await nextTick()
  const panels = usePanelStackStore()
  return { wrapper, router, panels, session }
}

describe('UI-10 · projectList helpers', () => {
  it('filters active, own, open, private and archived scopes distinctly', () => {
    const [openActive, privateActive, privateArchived, openArchived] = sampleProjects
    expect(matchesProjectFilters(openActive!, { status: 'active', visibility: 'all', query: '', identityId: OWNER_ME })).toBe(true)
    expect(matchesProjectFilters(privateActive!, { status: 'active', visibility: 'all', query: '', identityId: OWNER_ME })).toBe(true)
    expect(matchesProjectFilters(privateArchived!, { status: 'active', visibility: 'all', query: '', identityId: OWNER_ME })).toBe(false)

    expect(matchesProjectFilters(openActive!, { status: 'own', visibility: 'all', query: '', identityId: OWNER_ME })).toBe(true)
    expect(matchesProjectFilters(privateActive!, { status: 'own', visibility: 'all', query: '', identityId: OWNER_ME })).toBe(false)

    expect(matchesProjectFilters(openActive!, { status: 'open', visibility: 'all', query: '', identityId: OWNER_ME })).toBe(true)
    expect(matchesProjectFilters(privateActive!, { status: 'open', visibility: 'all', query: '', identityId: OWNER_ME })).toBe(false)

    expect(matchesProjectFilters(privateActive!, { status: 'private', visibility: 'all', query: '', identityId: OWNER_ME })).toBe(true)
    expect(matchesProjectFilters(privateArchived!, { status: 'private', visibility: 'all', query: '', identityId: OWNER_ME })).toBe(false)

    expect(matchesProjectFilters(privateArchived!, { status: 'archived', visibility: 'all', query: '', identityId: OWNER_ME })).toBe(true)
    expect(matchesProjectFilters(openArchived!, { status: 'archived', visibility: 'private', query: '', identityId: OWNER_ME })).toBe(false)
    expect(matchesProjectFilters(privateArchived!, { status: 'archived', visibility: 'private', query: '', identityId: OWNER_ME })).toBe(true)
  })

  it('formats visibility, lifecycle status, cover initials and capability-gated quick links', () => {
    expect(projectVisibilityLabel({ visibility: 'private' })).toBe('Закрытая группа')
    expect(projectVisibilityLabel({ visibility: 'internal_company' })).toBe('Открытый')
    expect(projectVisibilityLabel({ visibility: 'public_portal' })).toBe('Публичный')

    expect(projectActivityMeta(sampleProjects[0]!)).toEqual({ label: 'Активен', type: 'success' })
    expect(projectActivityMeta(sampleProjects[1]!)).toEqual({ label: 'Изменение прав', type: 'warning' })
    expect(projectActivityMeta(sampleProjects[2]!)).toEqual({ label: 'В архиве', type: 'default' })
    expect(projectActivityMeta(makeProject(9, { provisioning_state: 'degraded' }))).toEqual({ label: 'Требуется проверка', type: 'warning' })
    expect(projectActivityMeta(makeProject(10, { provisioning_state: 'provisioning' }))).toEqual({ label: 'Подготовка', type: 'info' })

    expect(projectCoverInitials({ name: 'Открытый проект', code: 'OPEN' })).toBe('ОП')
    expect(projectCoverInitials({ name: 'CRM', code: 'CRM' })).toBe('CR')

    const links = buildProjectLinks(sampleProjects[0]!, {
      accountId: 'acc-1',
      companyId: COMPANY_ID,
      feedRoute: '/work/feed',
      calendarRoute: '/work/calendar',
    })
    expect(links.map((item) => item.key)).toEqual(['tasks', 'chat', 'files', 'feed', 'calendar'])

    const archivedLinks = buildProjectLinks(sampleProjects[2]!, {
      accountId: 'acc-1',
      companyId: COMPANY_ID,
      feedRoute: '/work/feed',
    })
    expect(archivedLinks.some((item) => item.key === 'files')).toBe(false)
  })
})

describe('UI-10 · ProjectList component', () => {
  beforeEach(() => {
    vi.unstubAllEnvs()
    const storage = new Map<string, string>()
    vi.stubGlobal('localStorage', {
      getItem: (key: string) => storage.get(key) ?? null,
      setItem: (key: string, value: string) => { storage.set(key, String(value)) },
      removeItem: (key: string) => { storage.delete(key) },
      clear: () => { storage.clear() },
      key: (index: number) => [...storage.keys()][index] ?? null,
      get length() { return storage.size },
    })
    mockCall.mockReset().mockImplementation(async (operation: string) => {
      if (operation === 'projects.project.list') {
        return { data: sampleProjects }
      }
      if (operation === 'org.users.index') {
        return {
          data: [
            { id: OWNER_ME, full_name: 'Марина Соколова' },
            { id: OWNER_OTHER, full_name: 'Борис Иванов' },
          ],
          meta: { next_cursor: null, prev_cursor: null, has_more: false, limit: 100 },
        }
      }
      throw new Error(`Unexpected operation: ${operation}`)
    })
  })

  afterEach(() => {
    vi.unstubAllEnvs()
    vi.unstubAllGlobals()
    document.body.innerHTML = ''
  })

  it('renders unified header, single-row filters, view bar, owner/members/access/lifecycle columns and honest scope note', async () => {
    const { wrapper } = await mountProjectList()
    try {
      expect(wrapper.get('h1').text()).toBe('Проекты')
      expect(wrapper.findAll('button').some((b) => b.text() === 'Создать проект')).toBe(true)

      // Unified toolbar controls
      expect(wrapper.find('[data-filter-btn="active"]').attributes('aria-pressed')).toBe('true')
      expect(wrapper.find('[data-filter-btn="own"]').attributes('aria-pressed')).toBe('false')
      expect(wrapper.find('[data-filter-select="visibility"]').exists()).toBe(true)
      expect(wrapper.find('[data-filter-btn="archived"]').attributes('aria-pressed')).toBe('false')
      expect(wrapper.find('[data-filter-btn="reset"]').exists()).toBe(false)

      const viewBar = wrapper.find('[role="radiogroup"]')
      expect(viewBar.exists()).toBe(true)
      expect(wrapper.findAll('[data-view-id]').map((el) => el.attributes('data-view-id'))).toEqual(['list', 'grid'])

      // Active projects shown (2 of 4; archived hidden by default)
      const rows = wrapper.findAll('[data-project-row]')
      expect(rows).toHaveLength(2)
      expect(wrapper.get('[data-scope-note]').text()).toContain('Показано 2 из 4 · поиск по всем загруженным проектам')

      // Owner names resolved, access distinct from archive, no fabricated task counters
      expect(rows[0]!.text()).toContain('Открытый проект Альфа')
      expect(rows[0]!.text()).toContain('Вы')
      expect(rows[0]!.text()).toContain('Участники · 2')
      expect(rows[0]!.text()).toContain('Открытый')
      expect(rows[0]!.text()).toContain('Активен')
      expect(rows[0]!.text()).toContain('Срок до 2026-12-31')

      expect(rows[1]!.text()).toContain('Закрытая группа Бета')
      expect(rows[1]!.text()).toContain('Борис Иванов')
      expect(rows[1]!.text()).toContain('Закрытая группа')
      expect(rows[1]!.text()).toContain('Изменение прав')

      // Avatars are guarded so tapping them cannot trigger menus or row navigation
      const avatarGuard = rows[1]!.get('.projects-avatar-guard')
      await avatarGuard.trigger('click')
      expect(wrapper.find('.n-dropdown-menu').exists()).toBe(false)
    } finally {
      wrapper.unmount()
    }
  })

  it('supports all five legacy status values, q search, reset and keeps archive distinct from private', async () => {
    const { wrapper, router } = await mountProjectList('/work/projects?status=private')
    try {
      expect(wrapper.findAll('[data-project-row]')).toHaveLength(1)
      expect(wrapper.get('[data-project-row]').text()).toContain('Закрытая группа Бета')
      expect(wrapper.find('[data-filter-btn="reset"]').exists()).toBe(true)

      await router.replace({ query: { status: 'open' } })
      await nextTick()
      expect(wrapper.findAll('[data-project-row]')).toHaveLength(1)
      expect(wrapper.get('[data-project-row]').text()).toContain('Открытый проект Альфа')

      await router.replace({ query: { status: 'own' } })
      await nextTick()
      expect(wrapper.findAll('[data-project-row]')).toHaveLength(1)
      expect(wrapper.get('[data-project-row]').text()).toContain('Открытый проект Альфа')

      await router.replace({ query: { status: 'archived' } })
      await nextTick()
      const archivedRows = wrapper.findAll('[data-project-row]')
      expect(archivedRows).toHaveLength(2)
      expect(archivedRows[0]!.text()).toContain('Архивный проект Гамма')
      expect(archivedRows[0]!.text()).toContain('Закрытая группа')
      expect(archivedRows[0]!.text()).toContain('В архиве')
      expect(archivedRows[1]!.text()).toContain('Архивный открытый Дельта')
      expect(archivedRows[1]!.text()).toContain('Открытый')
      expect(archivedRows[1]!.text()).toContain('В архиве')

      await router.replace({ query: { status: 'active', q: 'BETA' } })
      await new Promise((resolve) => setTimeout(resolve, 300))
      await nextTick()
      expect(wrapper.findAll('[data-project-row]')).toHaveLength(1)
      expect(wrapper.get('[data-project-row]').text()).toContain('Закрытая группа Бета')

      await wrapper.get('[data-filter-btn="reset"]').trigger('click')
      await flushPromises()
      await nextTick()
      expect(router.currentRoute.value.query.status).toBeUndefined()
      expect(router.currentRoute.value.query.q).toBeUndefined()
      expect(wrapper.findAll('[data-project-row]')).toHaveLength(2)

      // Visibility select sets canonical ?status=private in default scope
      const visibilitySelect = wrapper.findComponent({ name: 'FxSelect' })
      visibilitySelect.vm.$emit('update:value', 'private')
      await flushPromises()
      await nextTick()
      expect(router.currentRoute.value.query.status).toBe('private')
      expect(router.currentRoute.value.query.visibility).toBeUndefined()

      // Combining Archive toggle + Visibility select keeps both distinct
      await wrapper.get('[data-filter-btn="archived"]').trigger('click')
      await flushPromises()
      visibilitySelect.vm.$emit('update:value', 'private')
      await flushPromises()
      await nextTick()
      expect(router.currentRoute.value.query.status).toBe('archived')
      expect(router.currentRoute.value.query.visibility).toBe('private')
      expect(wrapper.findAll('[data-project-row]')).toHaveLength(1)
      expect(wrapper.get('[data-project-row]').text()).toContain('Архивный проект Гамма')
    } finally {
      wrapper.unmount()
    }
  })

  it('switches to compact grid view while preserving URL filters', async () => {
    const { wrapper, router } = await mountProjectList('/work/projects?status=archived')
    try {
      const gridRadio = wrapper.find('[data-view-id="grid"] input[type="radio"]')
      await gridRadio.setValue(true)
      await flushPromises()
      await nextTick()
      expect(router.currentRoute.value.query.mode).toBe('grid')
      expect(router.currentRoute.value.query.status).toBe('archived')
      expect(wrapper.find('[data-view="grid"]').exists()).toBe(true)
      expect(wrapper.findAll('[data-project-card]')).toHaveLength(2)
    } finally {
      wrapper.unmount()
    }
  })

  it('explains partial client-side search when 100 items are returned and loads next page', async () => {
    const firstPage = Array.from({ length: 100 }, (_, i) => makeProject(i + 1))
    const secondPage = [makeProject(101, { name: 'Проект со второй страницы' })]
    mockCall.mockImplementation(async (operation: string, input: { after?: string }) => {
      if (operation === 'projects.project.list') {
        return { data: input.after ? secondPage : firstPage }
      }
      if (operation === 'org.users.index') {
        return { data: [], meta: { next_cursor: null, prev_cursor: null, has_more: false, limit: 100 } }
      }
      throw new Error(`Unexpected operation: ${operation}`)
    })

    const { wrapper } = await mountProjectList()
    try {
      expect(wrapper.findAll('[data-project-row]')).toHaveLength(100)
      expect(wrapper.get('[data-scope-note]').text()).toContain('загруженной части')
      const moreButton = wrapper.findAll('button').find((b) => b.text() === 'Показать ещё')
      expect(moreButton).toBeTruthy()

      await moreButton!.trigger('click')
      await flushPromises()
      await nextTick()
      expect(wrapper.findAll('[data-project-row]')).toHaveLength(101)
      expect(wrapper.get('[data-scope-note]').text()).toContain('всем загруженным проектам')
    } finally {
      wrapper.unmount()
    }
  })

  it('preserves filter, scroll position and focus across opening and closing a project without wiping rows', async () => {
    const { wrapper, router, panels } = await mountProjectList('/work/projects?status=private&mode=grid')
    try {
      const workspace = wrapper.get('.fx-shell__workspace').element as HTMLElement
      workspace.scrollTop = 240
      const targetId = sampleProjects[1]!.id
      const trigger = wrapper.get(`[data-panel-trigger="project:${targetId}:title"]`)
      ;(trigger.element as HTMLElement).focus()

      await trigger.trigger('click')
      await flushPromises()
      await nextTick()

      expect(router.currentRoute.value.query.project).toBe(targetId)
      expect(router.currentRoute.value.query.status).toBe('private')
      expect(router.currentRoute.value.query.mode).toBe('grid')

      // Simulate scrolling shifted while sheet was open, then close sheet
      workspace.scrollTop = 0
      let resolveRefresh!: (value: { data: ProjectListItem[] }) => void
      mockCall.mockImplementationOnce(() => new Promise((resolve) => { resolveRefresh = resolve }))

      await router.replace({ query: { status: 'private', mode: 'grid' } })
      await nextTick()

      // Existing card MUST stay mounted while soft refresh is in flight
      expect(wrapper.findAll('[data-project-card]')).toHaveLength(1)
      expect(wrapper.get('.fx-surface').attributes('data-refreshing')).toBe('true')

      panels.restoreFocus({ kind: 'project', id: targetId }, 0)
      expect(document.activeElement).toBe(trigger.element)
      expect(workspace.scrollTop).toBe(240)

      resolveRefresh({ data: sampleProjects })
      await flushPromises()
      await nextTick()
      expect(wrapper.get('.fx-surface').attributes('data-refreshing')).toBeUndefined()
    } finally {
      wrapper.unmount()
    }
  })

  it('hides create button in both header and empty state when creation is disabled', async () => {
    mockCall.mockImplementation(async (operation: string) => {
      if (operation === 'projects.project.list') return { data: [] }
      if (operation === 'org.users.index') return { data: [], meta: { next_cursor: null, prev_cursor: null, has_more: false, limit: 100 } }
      throw new Error(`Unexpected operation: ${operation}`)
    })

    const { wrapper } = await mountProjectList('/work/projects', { creationOff: true })
    try {
      expect(wrapper.findAll('button').some((b) => b.text().includes('Создать проект'))).toBe(false)
      expect(wrapper.text()).toContain('Проектов пока нет')
    } finally {
      wrapper.unmount()
    }
  })

  it.each(['refresh', 'more'])('clears loaded projects and the cursor on 403 during %s', async (kind) => {
    const firstPage = Array.from({ length: 100 }, (_, i) => makeProject(i + 1))
    mockCall.mockResolvedValueOnce({ data: firstPage })
    const { wrapper, panels } = await mountProjectList('/work/projects?q=PRJ-01')
    try {
      expect(wrapper.findAll('[data-project-row]')).toHaveLength(1)
      expect(wrapper.find('[data-project-menu]').exists()).toBe(true)
      const more = wrapper.findAll('button').find((b) => b.text() === 'Показать ещё')!
      expect(more).toBeDefined()
      mockCall.mockRejectedValueOnce(new ApiError({ status: 403, type: 'about:blank', title: 'Forbidden' }))
      if (kind === 'refresh') {
        await wrapper.get('[data-panel-trigger$=":title"]').trigger('click')
        await flushPromises()
        await panels.requestClose()
      } else {
        await more.trigger('click')
      }
      await flushPromises()
      expect(wrapper.find('[data-variant="forbidden"]').exists()).toBe(true)
      expect(wrapper.find('[data-project-row], [data-project-menu], [data-scope-note]').exists()).toBe(false)
      expect(wrapper.text()).not.toContain('Показать ещё')
      expect(wrapper.text()).not.toContain('Создать проект')
    } finally {
      wrapper.unmount()
    }
  })

  it('shows forbidden state without create button on 403 and supports retry on transient errors', async () => {
    mockCall.mockRejectedValueOnce(new ApiError({ status: 403, type: 'about:blank', title: 'Forbidden' }))
    const forbidden = await mountProjectList()
    try {
      expect(forbidden.wrapper.find('[data-variant="forbidden"]').exists()).toBe(true)
      expect(forbidden.wrapper.findAll('button').some((b) => b.text().includes('Создать проект'))).toBe(false)
    } finally {
      forbidden.wrapper.unmount()
    }

    mockCall.mockReset()
      .mockRejectedValueOnce(new Error('network'))
      .mockImplementation(async (operation: string) => {
        if (operation === 'projects.project.list') return { data: sampleProjects }
        return { data: [], meta: { next_cursor: null, prev_cursor: null, has_more: false, limit: 100 } }
      })

    const retryCase = await mountProjectList()
    try {
      expect(retryCase.wrapper.find('[role="alert"]').text()).toContain('Не удалось получить список проектов.')
      await retryCase.wrapper.findAll('button').find((b) => b.text() === 'Обновить список')!.trigger('click')
      await flushPromises()
      await nextTick()
      expect(retryCase.wrapper.findAll('[data-project-row]')).toHaveLength(2)
    } finally {
      retryCase.wrapper.unmount()
    }
  })

  it('handles directory unavailability gracefully without blocking the project list', async () => {
    mockCall.mockImplementation(async (operation: string) => {
      if (operation === 'projects.project.list') return { data: sampleProjects }
      if (operation === 'org.users.index') throw new Error('directory down')
      throw new Error(`Unexpected operation: ${operation}`)
    })

    const { wrapper } = await mountProjectList()
    try {
      const rows = wrapper.findAll('[data-project-row]')
      expect(rows).toHaveLength(2)
      expect(rows[1]!.text()).toContain('Руководитель')
    } finally {
      wrapper.unmount()
    }
  })
})
