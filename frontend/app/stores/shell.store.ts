import { installedNavigation } from '~/core/navigation/verticals'
import { defineStore } from 'pinia'
import { getApiClient } from '~/core/api/clientSingleton'
import type {
  ShellBootstrap,
  SidebarEntry,
  TopNavItem,
  WorkspaceRailConfig,
} from '~/core/contracts/shell.contracts'
import {
  type ActiveNavMatch,
  buildSectionBreadcrumbs,
  collectDefaultExpandedGroupIds,
  findActiveNavMatch,
  flattenSidebarItems,
} from '~/core/navigation/navTree'
import { useSessionStore } from './session.store'

const SIDEBAR_COLLAPSED_KEY = 'flexcrm.shell.sidebar_collapsed'
const EXPANDED_GROUPS_KEY = 'flexcrm.shell.expanded_groups'

function readStorageBool(key: string, fallback: boolean): boolean {
  if (typeof window === 'undefined') return fallback
  const val = window.localStorage.getItem(key)
  if (val === 'true') return true
  if (val === 'false') return false
  return fallback
}

function readStorageArray(key: string): string[] | null {
  if (typeof window === 'undefined') return null
  try {
    const raw = window.localStorage.getItem(key)
    if (!raw) return null
    const parsed: unknown = JSON.parse(raw)
    return Array.isArray(parsed) ? parsed.filter((x): x is string => typeof x === 'string') : null
  } catch {
    return null
  }
}

let bootstrapSeq = 0

export const useShellStore = defineStore('shell', {
  state: () => ({
    bootstrap: null as ShellBootstrap | null,
    loading: false,
    currentPath: '/',
    sidebarCollapsed: readStorageBool(SIDEBAR_COLLAPSED_KEY, false),
    mobileDrawerOpen: false,
    expandedGroupIds: readStorageArray(EXPANDED_GROUPS_KEY) ?? ([] as string[]),
    groupsInitialized: readStorageArray(EXPANDED_GROUPS_KEY) !== null,
    lastRouteBySection: {} as Record<string, string>,
    globalSearchOpen: false,
  }),

  getters: {
    sidebarEntries: (state): SidebarEntry[] => state.bootstrap?.navigation.sidebar ?? [],
    defaultRoute: (state): string =>
      state.bootstrap?.navigation.default_route ?? '/messenger/chats',
    tenantVars: (state): Readonly<Record<string, string>> | undefined =>
      state.bootstrap?.tenant.theme_patch?.vars,
    activeMatch(state): ActiveNavMatch | null {
      return findActiveNavMatch(state.bootstrap?.navigation.sidebar ?? [], state.currentPath)
    },
    activeTopMenu(state): TopNavItem[] {
      const match = findActiveNavMatch(state.bootstrap?.navigation.sidebar ?? [], state.currentPath)
      return match?.shortcuts ?? match?.section.top_menu ?? []
    },
    activeWorkspaceRail(state): WorkspaceRailConfig | null {
      const match = findActiveNavMatch(state.bootstrap?.navigation.sidebar ?? [], state.currentPath)
      return match?.section.workspace_rail ?? null
    },
    activeBreadcrumbs(state): string[] {
      const match = findActiveNavMatch(state.bootstrap?.navigation.sidebar ?? [], state.currentPath)
      return buildSectionBreadcrumbs(match)
    },
  },

  actions: {
    async selectWorkspace(accountId: string, companyId?: string) {
      const session = useSessionStore()
      if (accountId !== session.activeAccountId) {
        if (!session.accounts.some((account) => account.account_id === accountId)) return false
        await session.switchAccount(accountId)
        this.resetShell()
      }
      const initial = await this.fetchBootstrap()
      if (initial?.tenant.account_id !== accountId) return false
      if (!companyId || companyId === initial.context.company_id) return true
      if (!initial.context.companies.some((company) => company.company_id === companyId))
        return false
      await this.fetchBootstrap(true, companyId)
      return true
    },

    async fetchBootstrap(force = false, companyId?: string): Promise<ShellBootstrap | null> {
      if (this.bootstrap && !force) return this.bootstrap
      const seq = ++bootstrapSeq
      this.loading = true
      const api = getApiClient()
      const session = useSessionStore()
      const epoch = session.contextEpoch
      try {
        const data = await api.fetchShellBootstrap(
          companyId ? { companyId, activeRoleId: null } : session.contextHeaders,
        )
        if (session.contextEpoch !== epoch) throw new Error('Рабочая область изменилась')
        if (companyId) {
          if (
            data.context.company_id !== companyId ||
            data.tenant.account_id !== session.activeAccountId
          ) {
            throw new Error('Компания недоступна')
          }
          session.invalidateContext()
          this.resetShell()
        }
        this.bootstrap = { ...data, navigation: installedNavigation(data.navigation) }
        const allowedSectionIds = new Set(
          flattenSidebarItems(this.bootstrap.navigation.sidebar).map((item) => item.id),
        )
        for (const sectionId of Object.keys(this.lastRouteBySection)) {
          if (!allowedSectionIds.has(sectionId)) {
            delete this.lastRouteBySection[sectionId]
          }
        }
        session.activeCompanyId = data.context.company_id
        session.activeRoleId = data.context.active_role_id
        session.sessionEpoch = data.context.role_epoch
        if (!this.groupsInitialized) {
          this.expandedGroupIds = collectDefaultExpandedGroupIds(this.bootstrap.navigation.sidebar)
          this.groupsInitialized = true
        }
        return this.bootstrap
      } finally {
        if (seq === bootstrapSeq) {
          this.loading = false
        }
      }
    },

    setCurrentPath(path: string): void {
      this.currentPath = path
      const match = this.activeMatch
      if (match) {
        this.lastRouteBySection[match.section.id] = path
        for (const gid of match.ancestorGroupIds) {
          if (!this.expandedGroupIds.includes(gid)) {
            this.expandedGroupIds = [...this.expandedGroupIds, gid]
          }
        }
      }
    },

    resolveSectionTarget(entry: SidebarEntry): string {
      if (entry.id && this.lastRouteBySection[entry.id]) {
        return this.lastRouteBySection[entry.id]!
      }
      return entry.route ?? '/'
    },

    toggleSidebar(): void {
      this.sidebarCollapsed = !this.sidebarCollapsed
      if (typeof window !== 'undefined') {
        window.localStorage.setItem(SIDEBAR_COLLAPSED_KEY, String(this.sidebarCollapsed))
      }
    },

    toggleGroup(groupId: string): void {
      if (this.expandedGroupIds.includes(groupId)) {
        this.expandedGroupIds = this.expandedGroupIds.filter((id) => id !== groupId)
      } else {
        this.expandedGroupIds = [...this.expandedGroupIds, groupId]
      }
      if (typeof window !== 'undefined') {
        window.localStorage.setItem(EXPANDED_GROUPS_KEY, JSON.stringify(this.expandedGroupIds))
      }
    },

    isGroupExpanded(groupId: string): boolean {
      return this.expandedGroupIds.includes(groupId)
    },

    setMobileDrawer(open: boolean): void {
      this.mobileDrawerOpen = open
    },

    setGlobalSearchOpen(open: boolean): void {
      this.globalSearchOpen = open
    },

    resetShell(): void {
      this.bootstrap = null
      this.lastRouteBySection = {}
      this.mobileDrawerOpen = false
      this.globalSearchOpen = false
    },
  },
})
