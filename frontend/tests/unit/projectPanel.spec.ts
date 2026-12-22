import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { computed, createApp, defineComponent, h, nextTick, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter, type RouteLocationRaw } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '~/core/contracts/problem.contracts'
import type { SidebarEntry } from '~/core/contracts/shell.contracts'
import type { CellResult } from '~/core/api/cellTransport'
import {
  buildProjectLinks,
  canOpenProjectDrive,
  projectDriveStatusHint,
  resolveProjectRoutes,
} from '~/features/projects/projectList'
import ProjectList from '~/features/projects/ProjectList.vue'
import ProjectPanel from '~/features/projects/ProjectPanel.vue'
import { usePanelStackStore } from '~/stores/panelStack.store'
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
const OTHER_USER = '01941234-aaaa-7000-8000-000000000002'
const PROJECT_ID = '01941234-ffff-7000-8000-000000000001'
const PROJECT_2_ID = '01941234-ffff-7000-8000-000000000002'
const DRIVE_ID = '01941234-cccc-7000-8000-000000000020'
const CHAT_ID = '01941234-dddd-7000-8000-000000000030'
const FEED_GROUP_ID = '01941234-eeee-7000-8000-000000000040'
const OP_ID = '01941234-9999-7000-8000-000000000099'

function userUuid(index: number): string {
  return `01941234-aaaa-7000-8000-${String(index).padStart(12, '0')}`
}

function makeProject(overrides: Partial<Project> = {}): Project {
  return {
    id: PROJECT_ID,
    company_id: COMPANY_ID,
    code: 'ALPHA',
    name: 'Проект Альфа',
    goal: 'Запустить новый модуль продаж',
    description: 'Координируем задачи, файлы и обсуждения команды.',
    tags: ['crm', 'm1'],
    startsOn: '2026-01-10',
    endsOn: '2026-12-31',
    owner_id: OWNER_ME,
    switches: { tasks: true, drive: true, chat: true, feed: true, notifications: true },
    status: 'active',
    visibility: 'internal_company',
    version: 3,
    acl_epoch: 1,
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
      { userId: OTHER_USER, role: 'project_member' },
    ],
    ...overrides,
  }
}

function makeSidebar(feedRoute = '/feed/all', calendarRoute = '/work/calendar'): SidebarEntry[] {
  return [
    {
      id: 'feed',
      type: 'item',
      title: 'Лента',
      icon: 'newspaper',
      route: feedRoute,
    },
    {
      id: 'calendar',
      type: 'item',
      title: 'Календарь',
      icon: 'calendar',
      route: calendarRoute,
    },
  ]
}

function createStubLink(router: ReturnType<typeof createRouter>) {
  return defineComponent({
    name: 'NuxtLink',
    props: {
      to: { type: [String, Object], required: true },
    },
    setup(props, { slots, attrs }) {
      return () => {
        const resolved = router.resolve(props.to as RouteLocationRaw)
        const parentClick = attrs.onClick as ((event: MouseEvent) => void) | undefined
        return h(
          'a',
          {
            ...attrs,
            href: resolved.fullPath,
            onClick: (event: MouseEvent) => {
              event.preventDefault()
              if (Array.isArray(parentClick)) {
                parentClick.forEach((fn) => fn(event))
              } else {
                parentClick?.(event)
              }
              void router.push(props.to as RouteLocationRaw)
            },
          },
          slots.default?.(),
        )
      }
    },
  })
}

async function setupEnv(options: {
  initialPath?: string
  sidebar?: SidebarEntry[]
  project?: Project
  projects?: Project[]
  users?: { id: string; full_name: string; status: string }[]
  getError?: unknown
} = {}) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.$patch({
    activeAccountId: ACCOUNT_ID,
    activeCompanyId: COMPANY_ID,
    activeRoleId: ROLE_ID,
    identity: {
      id: OWNER_ME,
      email: 'me@test.local',
      fullName: 'Марина Соколова',
    },
  })
  const shell = useShellStore()
  shell.$patch({
    bootstrap: {
      tenant: { id: ACCOUNT_ID, name: 'Test', active_company_id: COMPANY_ID },
      navigation: {
        default_route: '/work/projects',
        sidebar: options.sidebar ?? makeSidebar('/feed/all', '/work/calendar'),
      },
    } as typeof shell.$state.bootstrap,
  })

  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/work/projects', component: { render: () => h('div') } },
      { path: '/drive/files', component: { render: () => h('div', { 'data-route': 'drive' }) } },
      { path: '/work/tasks', component: { render: () => h('div', { 'data-route': 'tasks' }) } },
      { path: '/messenger/chats', component: { render: () => h('div', { 'data-route': 'chat' }) } },
      { path: '/feed/all', component: { render: () => h('div', { 'data-route': 'feed-all' }) } },
      { path: '/work/feed', component: { render: () => h('div', { 'data-route': 'work-feed' }) } },
      { path: '/work/calendar', component: { render: () => h('div', { 'data-route': 'calendar' }) } },
    ],
  })
  await router.push(options.initialPath ?? '/work/projects')
  await router.isReady()

  const hostApp = createApp({}).use(router).use(pinia)
  void hostApp

  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  })

  mockCall.mockImplementation(async (op: string, input?: Record<string, unknown>) => {
    if (op === 'projects.project.get') {
      if (options.getError) throw options.getError
      const found = options.projects?.find((p) => p.id === input?.id) ?? options.project ?? makeProject()
      return { data: found }
    }
    if (op === 'projects.project.list') {
      const projects = options.projects ?? [options.project ?? makeProject()]
      const start = input?.after ? projects.findIndex((p) => p.id === input.after) + 1 : 0
      return { data: projects.slice(start, start + 100) }
    }
    if (op === 'org.users.index') {
      const users = options.users ?? [
        { id: OWNER_ME, full_name: 'Марина Соколова', status: 'active' },
        { id: OTHER_USER, full_name: 'Иван Петров', status: 'active' },
      ]
      return { data: users, next_cursor: null }
    }
    return { data: [] }
  })

  return { pinia, session, shell, router, queryClient, panels: usePanelStackStore(pinia) }
}

async function mountPanel(
  env: Awaited<ReturnType<typeof setupEnv>>,
  props: { id?: string; show?: boolean } = {},
) {
  const onClose = vi.fn()
  const onAfterLeave = vi.fn()
  const NuxtLink = createStubLink(env.router)

  const wrapper = mount(defineComponent({
    setup() {
      return () => h(NConfigProvider, null, {
        default: () => h(NMessageProvider, null, {
          default: () => h(ProjectPanel, {
            id: props.id ?? PROJECT_ID,
            show: props.show ?? true,
            onClose,
            onAfterLeave,
          }),
        }),
      })
    },
  }), {
    attachTo: document.body,
    global: {
      plugins: [env.pinia, env.router, [VueQueryPlugin, { queryClient: env.queryClient }], vaporInteropPlugin],
      components: { NuxtLink },
    },
  })

  await flushPromises()
  await nextTick()
  return { wrapper, onClose, onAfterLeave }
}

describe('UI-12 · project route & drive helpers', () => {
  it('resolves /feed/all, /work/feed, /feed and calendar routes from sidebar entries', () => {
    expect(resolveProjectRoutes(makeSidebar('/feed/all', '/work/calendar'))).toEqual({
      feedRoute: '/feed/all',
      calendarRoute: '/work/calendar',
    })
    expect(resolveProjectRoutes([
      {
        id: 'group',
        type: 'group',
        title: 'Работа',
        children: [{ id: 'feed', type: 'item', title: 'Лента', route: '/work/feed' }],
      },
      {
        id: 'cal',
        type: 'item',
        title: 'Календарь',
        top_menu: [{ id: 'main', title: 'Сетка', route: '/calendar' }],
      },
    ])).toEqual({
      feedRoute: '/work/feed',
      calendarRoute: '/calendar',
    })
  })

  it('builds scoped links including workspace/company and /feed/all group query', () => {
    const links = buildProjectLinks(makeProject(), {
      accountId: ACCOUNT_ID,
      companyId: COMPANY_ID,
      feedRoute: '/feed/all',
      calendarRoute: '/work/calendar',
    })
    const byKey = new Map(links.map((l) => [l.key, l.to]))
    expect(byKey.get('files')).toEqual({
      path: '/drive/files',
      query: { workspace: ACCOUNT_ID, company: COMPANY_ID, drive: DRIVE_ID },
    })
    expect(byKey.get('tasks')).toEqual({
      path: '/work/tasks',
      query: { workspace: ACCOUNT_ID, company: COMPANY_ID, project: PROJECT_ID },
    })
    expect(byKey.get('chat')).toEqual({
      path: '/messenger/chats',
      query: { workspace: ACCOUNT_ID, company: COMPANY_ID, kind: 'channel', chat: CHAT_ID },
    })
    expect(byKey.get('feed')).toEqual({
      path: '/feed/all',
      query: { workspace: ACCOUNT_ID, company: COMPANY_ID, group: FEED_GROUP_ID },
    })
    expect(byKey.get('calendar')).toEqual({
      path: '/work/calendar',
      query: { workspace: ACCOUNT_ID, company: COMPANY_ID, project: PROJECT_ID },
    })
  })

  it('never allows opening drive when drive resource is missing, not ready, fenced, archived, or unauthorized', () => {
    const cases: { project: Project; hint: string }[] = [
      {
        project: makeProject({ status: 'archived' }),
        hint: 'Папка в архиве — запись закрыта',
      },
      {
        project: makeProject({ capabilities: ['tasks'] }),
        hint: 'Доступ к папке ограничен',
      },
      {
        project: makeProject({ fence_pending: true }),
        hint: 'Проверяем доступ — переход временно закрыт',
      },
      {
        project: makeProject({ provisioning_state: 'degraded', resources: { drive: 'degraded', chat: 'ready', feed: 'ready' }, drive_id: undefined }),
        hint: 'Требуется проверка папки',
      },
      {
        project: makeProject({
          provisioning_state: 'provisioning',
          resources: { drive: 'provisioning', chat: 'ready', feed: 'ready' },
          capabilities: ['tasks'],
          drive_id: undefined,
        }),
        hint: 'Папка ещё создаётся',
      },
      {
        project: makeProject({ drive_id: undefined }),
        hint: 'Папка проекта ещё не создана',
      },
    ]

    for (const item of cases) {
      expect(canOpenProjectDrive(item.project)).toBe(false)
      expect(projectDriveStatusHint(item.project)).toBe(item.hint)
      const links = buildProjectLinks(item.project, { accountId: ACCOUNT_ID, companyId: COMPANY_ID })
      expect(links.some((l) => l.key === 'files')).toBe(false)
    }
  })
})

describe('UI-12 · ProjectPanel component', () => {
  beforeEach(() => {
    mockCall.mockReset()
    const storage = new Map<string, string>()
    vi.stubGlobal('navigator', {
      clipboard: { writeText: vi.fn().mockResolvedValue(undefined) },
    })
    vi.stubGlobal('localStorage', {
      getItem: (key: string) => storage.get(key) ?? null,
      setItem: (key: string, value: string) => storage.set(key, value),
      removeItem: (key: string) => storage.delete(key),
    })
  })

  afterEach(() => {
    document.body.innerHTML = ''
    vi.unstubAllGlobals()
  })

  it.each(['list', 'grid'])('returns from Drive to project 101 with filters, scroll and focus in %s view', async (mode) => {
    const firstPage = Array.from({ length: 100 }, (_, i) => makeProject({
      id: `01941234-ffff-7000-8000-${String(i + 2).padStart(12, '0')}`,
      code: `BETA-${i}`,
      name: `Проект Бета ${i}`,
    }))
    const filters = { status: 'open', q: 'альфа', mode }
    const item = mode === 'grid' ? '[data-project-card]' : '[data-project-row]'
    const env = await setupEnv({
      initialPath: `/work/projects?status=open&q=альфа&mode=${mode}`,
      projects: [...firstPage, makeProject()],
    })
    const NuxtLink = createStubLink(env.router)

    const shell = mount(defineComponent({
      setup() {
        const activePanel = computed(() => env.panels.stack[0])
        return () => h(NConfigProvider, null, {
          default: () => h(NMessageProvider, null, {
            default: () => h('div', { class: 'fx-shell__workspace' }, [
              h('div', { 'data-workspace-list': '', tabindex: -1 }, [
                env.router.currentRoute.value.path === '/work/projects'
                  ? h(ProjectList)
                  : h('div', { 'data-route-view': env.router.currentRoute.value.path }),
              ]),
              activePanel.value?.kind === 'project'
                ? h(ProjectPanel, {
                    id: activePanel.value.id,
                    show: true,
                    onClose: () => { void env.panels.requestClose() },
                    onAfterLeave: () => {
                      env.panels.restoreFocus(activePanel.value!, 0)
                    },
                  })
                : null,
            ]),
          }),
        })
      },
    }), {
      attachTo: document.body,
      global: {
        plugins: [env.pinia, env.router, [VueQueryPlugin, { queryClient: env.queryClient }], vaporInteropPlugin],
        components: { NuxtLink },
      },
    })

    try {
      await flushPromises()
      await nextTick()

      const scroller = shell.element as HTMLElement
      expect(shell.find(item).exists()).toBe(false)
      await shell.findAll('button').find((b) => b.text() === 'Показать ещё')!.trigger('click')
      await flushPromises()
      expect(shell.findAll(item)).toHaveLength(1)
      scroller.scrollTop = 240

      // Action 1: open project from the filtered list row
      const trigger = shell.find(`[data-panel-trigger="project:${PROJECT_ID}:title"]`).element as HTMLElement
      trigger.focus()
      trigger.click()
      await flushPromises()
      await nextTick()

      expect(env.router.currentRoute.value.path).toBe('/work/projects')
      expect(env.router.currentRoute.value.query).toEqual({
        ...filters,
        project: PROJECT_ID,
      })

      // Action 2: click the Drive folder link directly in ProjectPanel
      const driveLink = document.body.querySelector<HTMLAnchorElement>('[data-project-tab="files"]')
      expect(driveLink).not.toBeNull()
      expect(driveLink!.textContent?.trim()).toBe('Открыть папку')
      expect(driveLink!.getAttribute('href')).toContain('/drive/files')
      expect(driveLink!.getAttribute('href')).toContain(`workspace=${ACCOUNT_ID}`)
      expect(driveLink!.getAttribute('href')).toContain(`company=${COMPANY_ID}`)
      expect(driveLink!.getAttribute('href')).toContain(`drive=${DRIVE_ID}`)

      driveLink!.click()
      await flushPromises()
      await nextTick()

      expect(env.router.currentRoute.value.path).toBe('/drive/files')
      expect(shell.findComponent(ProjectList).exists()).toBe(false)
      expect(env.router.currentRoute.value.query).toEqual({
        workspace: ACCOUNT_ID,
        company: COMPANY_ID,
        drive: DRIVE_ID,
      })

      // Return from Drive back to the project overview
      env.router.back()
      await flushPromises()
      await nextTick()

      expect(env.router.currentRoute.value.path).toBe('/work/projects')
      expect(env.router.currentRoute.value.query).toEqual({
        ...filters,
        project: PROJECT_ID,
      })
      expect(shell.findAll(item)).toHaveLength(1)
      expect(shell.get('[data-scope-note]').text()).toContain('Показано 1 из 101')
      const restoredDriveTab = document.body.querySelector<HTMLAnchorElement>('[data-project-tab="files"]')
      expect(restoredDriveTab?.getAttribute('aria-current')).toBe('page')

      // Close overview panel and verify filter, scroll, and focus return to the row trigger
      const backBtn = Array.from(document.body.querySelectorAll<HTMLButtonElement>('button'))
        .find((btn) => btn.textContent?.trim() === 'К списку')
      expect(backBtn).toBeDefined()
      backBtn!.click()
      await flushPromises()
      await nextTick()

      expect(env.router.currentRoute.value.query).toEqual(filters)
      env.panels.restoreFocus({ kind: 'project', id: PROJECT_ID }, 0)
      await nextTick()

      expect(scroller.scrollTop).toBe(240)
      expect(document.activeElement?.getAttribute('data-panel-trigger')).toBe(`project:${PROJECT_ID}:title`)
    } finally {
      shell.unmount()
    }
  })

  it('passes /feed/all group query and keeps rare tabs in mobile overflow unless active', async () => {
    const env = await setupEnv({
      sidebar: makeSidebar('/feed/all', '/work/calendar'),
      project: makeProject(),
    })
    const { wrapper } = await mountPanel(env)
    try {
      const feedLink = document.body.querySelector<HTMLAnchorElement>('[data-project-tab="feed"]')
      expect(feedLink).not.toBeNull()
      expect(feedLink!.getAttribute('href')).toBe(
        `/feed/all?workspace=${ACCOUNT_ID}&company=${COMPANY_ID}&group=${FEED_GROUP_ID}`,
      )

      const calLink = document.body.querySelector<HTMLAnchorElement>('[data-project-tab="calendar"]')
      expect(calLink?.getAttribute('href')).toBe(
        `/work/calendar?workspace=${ACCOUNT_ID}&company=${COMPANY_ID}&project=${PROJECT_ID}`,
      )

      // Initially mobile bar hides feed/calendar into "Ещё"
      expect(document.body.querySelector('[data-project-tab-mobile="files"]')).not.toBeNull()
      expect(document.body.querySelector('[data-project-tab-mobile="tasks"]')).not.toBeNull()
      expect(document.body.querySelector('[data-project-tab-mobile="chat"]')).not.toBeNull()
      expect(document.body.querySelector('[data-project-tab-mobile="feed"]')).toBeNull()
      expect(document.body.querySelector('[data-project-tabs-more]')).not.toBeNull()

      // Selecting feed remembers it so it stays visible in mobile bar
      feedLink!.click()
      await flushPromises()
      await nextTick()
      expect(env.router.currentRoute.value.path).toBe('/feed/all')
      expect(env.router.currentRoute.value.query.group).toBe(FEED_GROUP_ID)

      // Re-mount panel after returning from /feed/all
      wrapper.unmount()
      const remounted = await mountPanel(env)
      try {
        expect(document.body.querySelector('[data-project-tab="feed"]')?.getAttribute('aria-current')).toBe('page')
        expect(document.body.querySelector('[data-project-tab-mobile="feed"]')).not.toBeNull()
      } finally {
        remounted.wrapper.unmount()
      }
    } finally {
      wrapper.unmount()
    }
  })

  it('handles empty project state cleanly', async () => {
    const emptyProject = makeProject({
      id: PROJECT_2_ID,
      goal: null,
      description: null,
      startsOn: null,
      endsOn: null,
      tags: [],
      memberRefs: [],
      resources: undefined,
      drive_id: undefined,
      chat_space_id: undefined,
      feed_group_id: undefined,
      switches: undefined,
    })
    const env = await setupEnv({ project: emptyProject })
    const { wrapper } = await mountPanel(env, { id: PROJECT_2_ID })
    try {
      expect(document.body.querySelector('[data-empty-overview]')).not.toBeNull()
      expect(document.body.querySelector('[data-empty-resources]')).not.toBeNull()
      expect(document.body.querySelector('[data-team-state="empty"]')).not.toBeNull()
      expect(document.body.querySelector('[data-project-tab="files"]')).toBeNull()
      expect(document.body.querySelector('[data-section="project-notifications"]')?.textContent).toContain('По умолчанию')
    } finally {
      wrapper.unmount()
    }
  })

  it('renders a 40-person team with bounded preview, expand/collapse toggle, and local filter', async () => {
    const users = Array.from({ length: 40 }, (_, idx) => ({
      id: userUuid(idx + 1),
      full_name: `Участник ${String(idx + 1).padStart(2, '0')}`,
      status: 'active',
    }))
    const members = users.map((u, idx) => ({
      userId: u.id,
      role: (idx === 0 ? 'project_owner' : idx === 1 ? 'project_moderator' : 'project_member') as Project['memberRefs'] extends (infer T)[] | undefined ? T extends { role: infer R } ? R : never : never,
    }))
    const bigProject = makeProject({
      id: '01941234-ffff-7000-8000-000000000040',
      owner_id: users[0]!.id,
      memberRefs: members,
    })
    const env = await setupEnv({ project: bigProject, users })
    const { wrapper } = await mountPanel(env, { id: bigProject.id })
    try {
      expect(document.body.querySelector('[data-team-count]')?.textContent?.trim()).toBe('40')
      expect(document.body.querySelectorAll('[data-member-row]').length).toBe(12)

      const toggle = document.body.querySelector<HTMLButtonElement>('[data-team-toggle]')
      expect(toggle?.textContent?.trim()).toBe('Показать всех (40)')
      toggle!.click()
      await nextTick()
      expect(document.body.querySelectorAll('[data-member-row]').length).toBe(40)
      expect(toggle!.textContent?.trim()).toBe('Свернуть список')

      toggle!.click()
      await nextTick()
      expect(document.body.querySelectorAll('[data-member-row]').length).toBe(12)

      const filterInput = document.body.querySelector<HTMLInputElement>('[data-member-filter] input')
      expect(filterInput).not.toBeNull()
      filterInput!.value = 'Участник 37'
      filterInput!.dispatchEvent(new Event('input', { bubbles: true }))
      await nextTick()

      const rows = document.body.querySelectorAll('[data-member-row]')
      expect(rows.length).toBe(1)
      expect(rows[0]?.textContent).toContain('Участник 37')
    } finally {
      wrapper.unmount()
    }
  })

  it('displays long project title with full title attribute and handles 2-line clamp class', async () => {
    const longName = 'Очень длинное название проекта по внедрению единой платформы управления клиентами, задачами, документами и корпоративным диском для распределённых филиалов 2026'
    const env = await setupEnv({
      project: makeProject({
        id: '01941234-ffff-7000-8000-000000000050',
        name: longName,
      }),
    })
    const { wrapper } = await mountPanel(env, { id: '01941234-ffff-7000-8000-000000000050' })
    try {
      const titleEl = document.body.querySelector<HTMLElement>('.project-title')
      expect(titleEl).not.toBeNull()
      expect(titleEl!.textContent?.trim()).toBe(longName)
      expect(titleEl!.getAttribute('title')).toBe(longName)
      expect(document.body.querySelector('.project-sheet')?.getAttribute('aria-label')).toBe(longName)
    } finally {
      wrapper.unmount()
    }
  })

  it('handles archived project read-only mode without drive link or mutation controls', async () => {
    const env = await setupEnv({
      project: makeProject({
        id: '01941234-ffff-7000-8000-000000000060',
        status: 'archived',
        switches: { tasks: true, drive: true, chat: true, feed: true, notifications: false },
      }),
    })
    const { wrapper } = await mountPanel(env, { id: '01941234-ffff-7000-8000-000000000060' })
    try {
      expect(document.body.querySelector('[data-project-state="archived"]')?.textContent).toContain('только для чтения')
      expect(document.body.querySelector('[data-project-tab="files"]')).toBeNull()
      expect(document.body.querySelector('[data-drive-status="unavailable"]')?.textContent).toContain('архиве')
      expect(document.body.querySelector('[data-section="project-notifications"]')?.textContent).toContain('Выключены')
      const buttons = Array.from(document.body.querySelectorAll('button')).map((b) => b.textContent?.trim())
      expect(buttons).not.toContain('В архив')
      expect(buttons).not.toContain('Открыть для компании')
      expect(buttons).not.toContain('Оставить доступ участникам')
    } finally {
      wrapper.unmount()
    }
  })

  it('hides foreign data on 403 error and restricted project access without querying directory', async () => {
    const forbiddenEnv = await setupEnv({
      getError: new ApiError({ type: 'about:blank', title: 'Forbidden', status: 403 }),
    })
    const forbidden = await mountPanel(forbiddenEnv, { id: '01941234-ffff-7000-8000-000000000070' })
    try {
      expect(document.body.querySelector('[data-project-state="restricted"]')?.textContent).toContain('Чужие данные скрыты')
      expect(mockCall.mock.calls.some(([op]) => op === 'org.users.index')).toBe(false)
    } finally {
      forbidden.wrapper.unmount()
    }

    mockCall.mockReset()
    const restrictedEnv = await setupEnv({
      project: makeProject({
        id: '01941234-ffff-7000-8000-000000000071',
        capabilities: [],
        memberRefs: undefined,
        drive_id: DRIVE_ID,
        chat_space_id: CHAT_ID,
        feed_group_id: FEED_GROUP_ID,
      }),
    })
    const restricted = await mountPanel(restrictedEnv, { id: '01941234-ffff-7000-8000-000000000071' })
    try {
      expect(document.body.querySelector('[data-access-notice="restricted"]')).not.toBeNull()
      expect(document.body.querySelector('[data-team-state="restricted"]')).not.toBeNull()
      expect(document.body.querySelector('[data-project-tab="files"]')).toBeNull()
      expect(document.body.querySelector('[data-project-tab="chat"]')).toBeNull()
      expect(document.body.querySelector('[data-project-tab="feed"]')).toBeNull()
      expect(document.body.textContent).not.toContain(`ID диска ${DRIVE_ID}`)
      expect(mockCall.mock.calls.some(([op]) => op === 'org.users.index')).toBe(false)
    } finally {
      restricted.wrapper.unmount()
    }
  })

  it('does not link general Drive when resources.drive is not ready and preserves retry for degraded provisioning', async () => {
    const env = await setupEnv({
      project: makeProject({
        id: '01941234-ffff-7000-8000-000000000080',
        provisioning_state: 'degraded',
        resources: { drive: 'degraded', chat: 'ready', feed: 'provisioning' },
        drive_id: undefined,
      }),
    })
    const { wrapper } = await mountPanel(env, { id: '01941234-ffff-7000-8000-000000000080' })
    try {
      expect(document.body.querySelector('[data-project-tab="files"]')).toBeNull()
      expect(document.body.querySelector('[data-drive-status="unavailable"]')?.textContent).toContain('Требуется проверка папки')
      expect(document.body.textContent).not.toContain('ID диска ')
      const buttons = Array.from(document.body.querySelectorAll('button')).map((b) => b.textContent?.trim())
      expect(buttons).toContain('Повторить подготовку')
    } finally {
      wrapper.unmount()
    }
  })
})
