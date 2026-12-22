import type { RouteLocationRaw } from 'vue-router'
import type { CellResult } from '~/core/api/cellTransport'
import type { SidebarEntry } from '~/core/contracts/shell.contracts'

export type ProjectListItem = CellResult<'projects.project.list'>['data'][number]
export type ProjectStatusFilter = 'active' | 'own' | 'open' | 'private' | 'archived'
export type ProjectVisibilityFilter = 'all' | 'open' | 'private'
export type ProjectViewMode = 'list' | 'grid'

export const PROJECT_STATUS_VALUES: readonly ProjectStatusFilter[] = [
  'active',
  'own',
  'open',
  'private',
  'archived',
]

export const PROJECT_VISIBILITY_VALUES: readonly ProjectVisibilityFilter[] = [
  'all',
  'open',
  'private',
]

export const PROJECT_VISIBILITY_OPTIONS: readonly { label: string; value: ProjectVisibilityFilter }[] = [
  { label: 'Любой доступ', value: 'all' },
  { label: 'Открытые', value: 'open' },
  { label: 'Закрытые', value: 'private' },
]

export const PROJECT_VIEW_OPTIONS: readonly { id: ProjectViewMode; label: string; icon: string }[] = [
  { id: 'list', label: 'Таблица', icon: 'list' },
  { id: 'grid', label: 'Сетка', icon: 'grid' },
]

export function effectiveVisibility(
  status: ProjectStatusFilter,
  visibility: ProjectVisibilityFilter,
): ProjectVisibilityFilter {
  if (visibility !== 'all') return visibility
  if (status === 'open') return 'open'
  if (status === 'private') return 'private'
  return 'all'
}

export function matchesProjectFilters(
  project: ProjectListItem,
  options: {
    status: ProjectStatusFilter
    visibility: ProjectVisibilityFilter
    query: string
    identityId?: string | null
  },
): boolean {
  const { status, visibility, query, identityId } = options
  if (status === 'archived') {
    if (project.status !== 'archived') return false
  } else {
    if (project.status !== 'active') return false
  }
  if (status === 'own' && project.owner_id !== identityId) return false

  const resolvedVisibility = effectiveVisibility(status, visibility)
  if (resolvedVisibility === 'private' && project.visibility !== 'private') return false
  if (resolvedVisibility === 'open' && project.visibility === 'private') return false

  const normalizedQuery = query.trim().toLocaleLowerCase()
  if (!normalizedQuery) return true
  const haystack = [project.code, project.name, project.goal, ...(project.tags ?? [])]
    .filter(Boolean)
    .join(' ')
    .toLocaleLowerCase()
  return haystack.includes(normalizedQuery)
}

export function projectVisibilityLabel(project: Pick<ProjectListItem, 'visibility'>): string {
  if (project.visibility === 'private') return 'Закрытая группа'
  if (project.visibility === 'public_portal') return 'Публичный'
  return 'Открытый'
}

export function projectActivityMeta(project: ProjectListItem): {
  label: string
  type: 'default' | 'success' | 'warning' | 'info'
} {
  if (project.status === 'archived') {
    return { label: 'В архиве', type: 'default' }
  }
  if (project.fence_pending) {
    return { label: 'Изменение прав', type: 'warning' }
  }
  if (project.provisioning_state === 'degraded') {
    return { label: 'Требуется проверка', type: 'warning' }
  }
  if (project.provisioning_state === 'provisioning') {
    return { label: 'Подготовка', type: 'info' }
  }
  return { label: 'Активен', type: 'success' }
}

export function projectCoverInitials(project: Pick<ProjectListItem, 'name' | 'code'>): string {
  const source = (project.name || project.code || 'П').trim()
  const parts = source.split(/\s+/).filter(Boolean)
  if (parts.length >= 2) {
    return `${parts[0]![0] ?? ''}${parts[1]![0] ?? ''}`.toUpperCase()
  }
  return source.slice(0, 2).toUpperCase()
}

export interface ProjectQuickLink {
  key: 'tasks' | 'chat' | 'files' | 'feed' | 'calendar'
  label: string
  to: RouteLocationRaw
}

export function resolveProjectRoutes(entries: readonly SidebarEntry[]): {
  feedRoute?: string
  calendarRoute?: string
} {
  const routes = entries.flatMap((item) => [
    item.route,
    ...(item.children?.map((child) => child.route) ?? []),
    ...(item.top_menu?.map((tab) => tab.route) ?? []),
  ])
  return {
    feedRoute: routes.find((path) => path === '/feed' || path === '/work/feed' || path === '/feed/all'),
    calendarRoute: routes.find((path) => path === '/calendar' || path === '/work/calendar'),
  }
}

export function canOpenProjectDrive(
  project: Pick<
    ProjectListItem,
    'capabilities' | 'status' | 'fence_pending' | 'provisioning_state' | 'resources' | 'drive_id'
  >,
): boolean {
  return Boolean(
    project.capabilities?.includes('files') &&
      project.status === 'active' &&
      !project.fence_pending &&
      project.provisioning_state === 'ready' &&
      project.resources?.drive === 'ready' &&
      project.drive_id,
  )
}

export function projectDriveStatusHint(
  project: Pick<
    ProjectListItem,
    'capabilities' | 'status' | 'fence_pending' | 'provisioning_state' | 'resources' | 'drive_id'
  >,
): string {
  if (canOpenProjectDrive(project)) return ''
  if (project.status === 'archived') return 'Папка в архиве — запись закрыта'
  if (project.resources?.drive === 'provisioning' || project.provisioning_state === 'provisioning') {
    return 'Папка ещё создаётся'
  }
  if (!project.capabilities?.includes('files')) return 'Доступ к папке ограничен'
  if (project.fence_pending) return 'Проверяем доступ — переход временно закрыт'
  if (project.resources?.drive === 'degraded' || project.provisioning_state === 'degraded') {
    return 'Требуется проверка папки'
  }
  if (!project.drive_id || project.resources?.drive !== 'ready') {
    return 'Папка проекта ещё не создана'
  }
  return ''
}

export function buildProjectLinks(
  project: ProjectListItem,
  context: {
    accountId?: string | null
    companyId?: string | null
    feedRoute?: string
    calendarRoute?: string
  },
): ProjectQuickLink[] {
  const can = (capability: NonNullable<ProjectListItem['capabilities']>[number]) =>
    !!project.capabilities?.includes(capability)
  const scopeQuery = {
    workspace: context.accountId || undefined,
    company: context.companyId || undefined,
  }
  const links: ProjectQuickLink[] = []

  if (can('tasks')) {
    links.push({
      key: 'tasks',
      label: 'Задачи',
      to: { path: '/work/tasks', query: { ...scopeQuery, project: project.id } },
    })
  }
  if (can('chat') && project.chat_space_id) {
    links.push({
      key: 'chat',
      label: 'Чат проекта',
      to: { path: '/messenger/chats', query: { ...scopeQuery, kind: 'channel', chat: project.chat_space_id } },
    })
  }
  if (canOpenProjectDrive(project)) {
    links.push({
      key: 'files',
      label: 'Открыть папку',
      to: {
        path: '/drive/files',
        query: {
          ...scopeQuery,
          drive: project.drive_id,
        },
      },
    })
  }
  if (can('feed') && project.feed_group_id && context.feedRoute) {
    links.push({
      key: 'feed',
      label: 'Лента',
      to: { path: context.feedRoute, query: { ...scopeQuery, group: project.feed_group_id } },
    })
  }
  if (project.memberRefs && context.calendarRoute) {
    links.push({
      key: 'calendar',
      label: 'Календарь',
      to: { path: context.calendarRoute, query: { ...scopeQuery, project: project.id } },
    })
  }
  return links
}
