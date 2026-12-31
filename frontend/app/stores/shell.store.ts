import { installedNavigation } from '~/core/navigation/installedVerticals'
import { defineStore } from 'pinia'
import { shallowRef } from 'vue'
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

export interface ScopedSearchHit {
  readonly key: string
  readonly kind: 'section' | 'page' | 'tab'
  readonly title: string
  readonly context: string
  readonly route: string
  readonly icon: string
}

export interface ScopedSearchResponse {
  readonly items: readonly ScopedSearchHit[]
  readonly totalCount: number
  readonly nextCursor: string | null
  readonly scopeKey: string
  readonly generation: number
  readonly policyEpoch?: number | null
}

export interface ScopedSearchQuery {
  readonly query: string
  readonly cursor: string | null
  readonly scopeKey: string
  readonly generation: number
  readonly policyEpoch: number | null
  readonly signal: AbortSignal
}

export type ScopedSearchProvider = (input: ScopedSearchQuery) => Promise<ScopedSearchResponse>
export type ScopedSearchTargetVerifier = (input: {
  readonly hit: ScopedSearchHit
  readonly scopeKey: string
  readonly generation: number
  readonly policyEpoch: number | null
  readonly signal: AbortSignal
}) => Promise<'allow' | 'deny' | 'unavailable'>

const activeScopedSearchProvider = shallowRef<ScopedSearchProvider | null>(null)
const activeSearchTargetVerifier = shallowRef<ScopedSearchTargetVerifier | null>(null)

export function registerScopedSearchProvider(provider: ScopedSearchProvider | null): void {
  activeScopedSearchProvider.value = provider
}

export function getScopedSearchProvider(): ScopedSearchProvider | null {
  return activeScopedSearchProvider.value
}

export function registerSearchTargetVerifier(verifier: ScopedSearchTargetVerifier | null): void {
  activeSearchTargetVerifier.value = verifier
}

export function getSearchTargetVerifier(): ScopedSearchTargetVerifier | null {
  return activeSearchTargetVerifier.value
}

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
    sidebarEntries(state): SidebarEntry[] {
      const session = useSessionStore()
      if (session.protectedViewHidden || session.isAccessExpired) return []
      return state.bootstrap?.navigation.sidebar ?? []
    },
    defaultRoute: (state): string =>
      state.bootstrap?.navigation.default_route ?? '/messenger/chats',
    tenantVars: (state): Readonly<Record<string, string>> | undefined =>
      state.bootstrap?.tenant.theme_patch?.vars,
    activeMatch(state): ActiveNavMatch | null {
      const session = useSessionStore()
      if (session.protectedViewHidden || session.isAccessExpired) return null
      return findActiveNavMatch(state.bootstrap?.navigation.sidebar ?? [], state.currentPath)
    },
    activeTopMenu(state): TopNavItem[] {
      const session = useSessionStore()
      if (session.protectedViewHidden || session.isAccessExpired) return []
      const match = findActiveNavMatch(state.bootstrap?.navigation.sidebar ?? [], state.currentPath)
      return match?.shortcuts ?? match?.section.top_menu ?? []
    },
    activeWorkspaceRail(state): WorkspaceRailConfig | null {
      const session = useSessionStore()
      if (session.protectedViewHidden || session.isAccessExpired) return null
      const match = findActiveNavMatch(state.bootstrap?.navigation.sidebar ?? [], state.currentPath)
      return match?.section.workspace_rail ?? null
    },
    activeBreadcrumbs(state): string[] {
      const session = useSessionStore()
      if (session.protectedViewHidden || session.isAccessExpired) return []
      const match = findActiveNavMatch(state.bootstrap?.navigation.sidebar ?? [], state.currentPath)
      return buildSectionBreadcrumbs(match)
    },
  },

  actions: {
    async selectWorkspace(accountId: string, companyId?: string) {
      const session = useSessionStore()
      if (session.cleanupPoisoned) {
        session.lastScopeSwitchStatus = 'denied'
        return false
      }
      session.lastScopeSwitchStatus = null
      if (accountId !== session.activeAccountId) {
        if (!session.accounts.some((account) => account.account_id === accountId)) return false
        const prevAccount = session.activeAccountId
        await session.switchAccount(accountId)
        if (session.activeAccountId !== accountId && prevAccount === session.activeAccountId) {
          return false
        }
        this.resetShell()
      }
      const initial = await this.fetchBootstrap()
      if (initial?.tenant.account_id !== accountId) return false
      if (!companyId || companyId === initial.context.company_id) return true
      if (!initial.context.companies.some((company) => company.company_id === companyId))
        return false
      const decision = await session.coordinateScopeSwitch({
        kind: 'company',
        accountId,
        companyId,
        roleId: initial.context.active_role_id,
        reason: 'switch',
      })
      if (decision !== 'allow') return false
      await this.fetchBootstrap(true, companyId)
      return true
    },

    async fetchBootstrap(force = false, companyId?: string): Promise<ShellBootstrap | null> {
      const session = useSessionStore()
      if (session.cleanupPoisoned) {
        this.resetShell()
        throw new Error('Требуется чистый вход после сбоя очистки.')
      }
      if (this.bootstrap && !force) return this.bootstrap
      const seq = ++bootstrapSeq
      this.loading = true
      const api = getApiClient()
      const epoch = session.contextEpoch
      const gen = session.clientGeneration
      try {
        const data = await api.fetchShellBootstrap(
          companyId ? { companyId, activeRoleId: null } : session.contextHeaders,
        )
        if (session.contextEpoch !== epoch || session.clientGeneration !== gen) {
          throw new Error('Рабочая область изменилась')
        }
        if (companyId) {
          if (
            data.context.company_id !== companyId ||
            data.tenant.account_id !== session.activeAccountId
          ) {
            throw new Error('Компания недоступна')
          }
          session.invalidateContext()
          this.resetShell()
          if (session.cleanupPoisoned) {
            throw new Error('Требуется чистый вход после сбоя очистки.')
          }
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
        if (companyId) {
          session.lastScopeSwitchStatus = 'switched'
        }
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
      const session = useSessionStore()
      if (session.protectedViewHidden || session.isAccessExpired) {
        return '/login'
      }
      const allowedIds = new Set(
        flattenSidebarItems(this.bootstrap?.navigation.sidebar ?? []).map((item) => item.id),
      )
      if (!allowedIds.has(entry.id)) {
        return this.defaultRoute
      }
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
