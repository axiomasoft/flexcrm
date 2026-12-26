import { cleanDrafts } from '~/core/drafts/storage'
import { clearAllDealReturnContexts, type F1ScopeDescriptor } from '~/core/navigation/verticals'
import { defineStore } from 'pinia'
import {
  clearServerQueryCache,
  contextSignal,
  getApiClient,
  getRuntimeConfigSnapshot,
} from '~/core/api/clientSingleton'
import { newIdempotencyKey } from '~/core/api/httpClient'
import { resolveTenantSubdomain } from '~/core/config/runtimeConfig'
import {
  type AccountSummary,
  type LoginRequest,
  type NormalizedIdentity,
  type SwitchAccountResponse,
  type TwoFactorChallengeRequest,
  normalizeMeIdentity,
} from '~/core/contracts/auth.contracts'
import { ApiError } from '~/core/contracts/problem.contracts'

interface ExpectedAccount {
  receipt: SwitchAccountResponse
  actor?: string
  company?: string | null
  expiresAt: number
}

const logouts = new WeakMap<object, Promise<void>>()
const refreshes = new WeakMap<object, Promise<string | null>>()
type RoleCommand = { key: string; pending?: Promise<void> }
const roleCommands = new WeakMap<object, Map<string, RoleCommand>>()
const scopeSwitchGuards = new WeakMap<object, Set<() => boolean>>()

function pickPreferredAccount(accounts: AccountSummary[]): AccountSummary | null {
  if (accounts.length === 0) return null
  if (typeof window !== 'undefined') {
    const slugHint = resolveTenantSubdomain(window.location.hostname, getRuntimeConfigSnapshot())
    if (slugHint) {
      const matched = accounts.find((a) => a.slug === slugHint)
      if (matched) return matched
    }
  }
  return accounts[0] ?? null
}

export const useSessionStore = defineStore('session', {
  state: () => ({
    identity: null as NormalizedIdentity | null,
    accounts: [] as AccountSummary[],
    activeAccountId: null as string | null,
    activeCompanyId: null as string | null,
    activeRoleId: null as string | null,
    assertion: null as string | null,
    assertionExpiresAt: 0,
    sessionEpoch: 0,
    contextEpoch: 0,
    pendingMfa: false,
    hydrated: false,
    hydrating: false,
  }),

  getters: {
    isAuthenticated: (state) => state.identity !== null,
    activeAccount: (state) =>
      state.activeAccountId
        ? (state.accounts.find((a) => a.account_id === state.activeAccountId) ?? null)
        : null,
    queryScope: (state) =>
      [
        'ctx',
        state.activeCompanyId,
        state.activeRoleId,
        state.activeAccountId,
        state.identity?.id,
        state.sessionEpoch,
        state.contextEpoch,
      ] as const,
    contextHeaders: (state) => ({
      companyId: state.activeCompanyId,
      activeRoleId: state.activeRoleId,
      contextEpoch: state.contextEpoch,
      signal: contextSignal(),
    }),
    f1ScopeDescriptor: (state): F1ScopeDescriptor => ({
      accountId: state.activeAccountId,
      companyId: state.activeCompanyId,
      roleId: state.activeRoleId,
      userId: state.identity?.id ?? null,
      sessionEpoch: state.sessionEpoch,
    }),
  },

  actions: {
    registerScopeSwitchGuard(guard: () => boolean): () => void {
      let guards = scopeSwitchGuards.get(this)
      if (!guards) {
        guards = new Set()
        scopeSwitchGuards.set(this, guards)
      }
      guards.add(guard)
      return () => {
        guards?.delete(guard)
      }
    },

    canSwitchScope(): boolean {
      const guards = scopeSwitchGuards.get(this)
      if (!guards) return true
      for (const guard of guards) {
        if (!guard()) return false
      }
      return true
    },

    invalidateContext(): void {
      clearServerQueryCache()
      clearAllDealReturnContexts()
      this.contextEpoch++
      refreshes.delete(this)
      roleCommands.delete(this)
      this.hydrating = false
    },

    async ensureAssertion(forceRefresh = false): Promise<string | null> {
      if (logouts.has(this)) return null
      if (!forceRefresh && this.assertion && Date.now() < this.assertionExpiresAt - 5_000) {
        return this.assertion
      }
      if (!this.activeAccountId) {
        return null
      }
      const pending = refreshes.get(this)
      if (pending) return pending

      const accountId = this.activeAccountId
      const epoch = this.contextEpoch
      const refresh = (async () => {
        try {
          // Central refreshes the account assertion. CRM validates the selected company independently.
          const res = await getApiClient().switchAccount(accountId)
          if (
            epoch !== this.contextEpoch ||
            accountId !== this.activeAccountId ||
            accountId !== res.account_id
          )
            return null
          this.assertion = res.assertion ?? null
          this.assertionExpiresAt = Date.now() + res.expires_in * 1000
          return this.assertion
        } catch {
          if (epoch !== this.contextEpoch) return null
          this.assertion = null
          this.assertionExpiresAt = 0
          return null
        }
      })()
      refreshes.set(this, refresh)
      try {
        return await refresh
      } finally {
        if (refreshes.get(this) === refresh) refreshes.delete(this)
      }
    },

    async hydrateSession(force = false, expected?: ExpectedAccount): Promise<boolean> {
      if (logouts.has(this)) return false
      if (!expected && this.hydrated && !force) return this.isAuthenticated
      if (!expected && this.hydrating) return this.isAuthenticated

      const epoch = this.contextEpoch
      this.hydrating = true
      const api = getApiClient()
      try {
        const me = await api.fetchMe(this.contextHeaders)
        if (epoch !== this.contextEpoch) return false
        const identity = normalizeMeIdentity(me)
        if (expected) {
          if (
            !me.account_id || me.account_id !== expected.receipt.account_id ||
            (expected.actor && identity.id !== expected.actor) ||
            (expected.company && me.company_id !== expected.company)
          ) {
            throw new Error('Сессия не соответствует выбранному аккаунту.')
          }
          this.assertion = expected.receipt.assertion ?? null
          this.assertionExpiresAt = expected.expiresAt
        } else if (me.account_id !== this.activeAccountId || this.identity?.id !== identity.id) {
          this.assertion = null
          this.assertionExpiresAt = 0
        }
        this.identity = identity
        this.activeAccountId = me.account_id
        this.activeCompanyId = me.company_id
        this.activeRoleId = me.active_role_id
        this.sessionEpoch = me.session_epoch ?? 1
        try {
          const accRes = await api.fetchAccounts()
          if (epoch !== this.contextEpoch) return false
          this.accounts = accRes.accounts
        } catch {
          if (epoch !== this.contextEpoch) return false
          this.accounts = []
        }

        if (!this.activeAccountId && this.accounts.length > 0) {
          const preferred = pickPreferredAccount(this.accounts)
          if (preferred) {
            this.activeAccountId = preferred.account_id
            this.activeCompanyId = preferred.last_company_id
          }
        }

        if (api.mode === 'live' && this.activeAccountId && !this.assertion) {
          await this.ensureAssertion(false)
          if (epoch !== this.contextEpoch) return false
        }

        this.hydrated = true
        return true
      } catch {
        if (epoch !== this.contextEpoch) return false
        this.resetLocalState()
        this.hydrated = true
        return false
      } finally {
        if (epoch === this.contextEpoch) this.hydrating = false
      }
    },

    async login(
      payload: LoginRequest,
    ): Promise<{ requiresTwoFactor: boolean; accounts: AccountSummary[] }> {
      if (logouts.has(this)) await logouts.get(this)
      const api = getApiClient()
      const epoch = this.contextEpoch
      try {
        const res = await api.login(payload)
        if (epoch !== this.contextEpoch) throw new Error('Рабочая область изменилась')
        if (res.two_factor === true) {
          this.pendingMfa = true
          return { requiresTwoFactor: true, accounts: [] }
        }
        this.pendingMfa = false
        this.accounts = res.accounts
        const preferred = pickPreferredAccount(res.accounts)
        if (preferred) {
          await this.switchAccount(preferred.account_id, preferred.last_company_id, res.identity_id)
        } else if (!await this.hydrateSession(true)) {
          throw new Error('Не удалось подтвердить сессию.')
        }
        return { requiresTwoFactor: false, accounts: res.accounts }
      } catch (err) {
        if (epoch === this.contextEpoch && err instanceof ApiError && err.status === 409) {
          if (!await this.hydrateSession(true)) throw err
          return { requiresTwoFactor: false, accounts: this.accounts }
        }
        throw err
      }
    },

    async verifyTwoFactor(
      payload: TwoFactorChallengeRequest,
    ): Promise<{ accounts: AccountSummary[] }> {
      if (logouts.has(this)) await logouts.get(this)
      const api = getApiClient()
      const epoch = this.contextEpoch
      const res = await api.verifyTwoFactor(payload)
      if (epoch !== this.contextEpoch) throw new Error('Рабочая область изменилась')
      if (res.two_factor === true) {
        return { accounts: [] }
      }
      this.pendingMfa = false
      this.accounts = res.accounts
      const preferred = pickPreferredAccount(res.accounts)
      if (preferred) {
        await this.switchAccount(preferred.account_id, preferred.last_company_id, res.identity_id)
      } else if (!await this.hydrateSession(true)) {
        throw new Error('Не удалось подтвердить сессию.')
      }
      return { accounts: res.accounts }
    },

    async switchAccount(
      accountId: string, companyId?: string | null, expectedActor?: string,
    ): Promise<void> {
      if (logouts.has(this)) throw new Error('Выполняется выход из системы.')
      if (
        this.activeAccountId &&
        (accountId !== this.activeAccountId || (companyId && companyId !== this.activeCompanyId)) &&
        !this.canSwitchScope()
      ) {
        return
      }
      const api = getApiClient()
      const epoch = this.contextEpoch
      const actor = this.identity?.id ?? expectedActor
      const res = await api.switchAccount(accountId, companyId)
      if (epoch !== this.contextEpoch) throw new Error('Рабочая область изменилась')
      if (res.account_id !== accountId || (companyId && companyId !== res.company_id)) {
        this.resetLocalState()
        throw new Error('Аккаунт или компания недоступны.')
      }
      this.invalidateContext()
      this.activeRoleId = null
      this.activeAccountId = null
      this.activeCompanyId = null
      this.assertion = null
      this.assertionExpiresAt = 0
      const next = this.contextEpoch
      const confirmed = await this.hydrateSession(true, {
        receipt: res, actor, company: companyId, expiresAt: Date.now() + res.expires_in * 1000,
      })
      if (!confirmed || next !== this.contextEpoch) throw new Error('Не удалось подтвердить аккаунт.')
    },

    async switchRole(companyId: string, roleId: string): Promise<void> {
      if (logouts.has(this)) throw new Error('Выполняется выход из системы.')
      if (
        (companyId !== this.activeCompanyId || roleId !== this.activeRoleId) &&
        !this.canSwitchScope()
      ) {
        return
      }
      const api = getApiClient()
      const context = this.contextHeaders
      const commands = roleCommands.get(this) ?? new Map<string, RoleCommand>()
      roleCommands.set(this, commands)
      const target = JSON.stringify([context.companyId, context.activeRoleId, companyId, roleId])
      const command = commands.get(target) ?? { key: newIdempotencyKey() }
      if (command.pending) return command.pending
      commands.set(target, command)
      // An uncertain outcome may be retried under the same key until this scope retires.
      command.pending = api.switchRole(companyId, roleId, {
        ...context,
        idempotencyKey: command.key,
      }).then((res) => {
        if (this.contextEpoch !== context.contextEpoch || this.activeCompanyId !== context.companyId ||
            this.activeRoleId !== context.activeRoleId) {
          throw new Error('Рабочая область изменилась')
        }
        this.invalidateContext()
        this.activeCompanyId = res.company_id
        this.activeRoleId = res.active_role_id
        this.sessionEpoch = res.session_epoch
      }).finally(() => {
        delete command.pending
      })
      return command.pending
    },

    async logout(): Promise<void> {
      const pending = logouts.get(this)
      if (pending) return pending
      const api = getApiClient()
      const flight = Promise.resolve().then(() => api.logout())
      logouts.set(this, flight)
      this.resetLocalState()
      try {
        await flight
      } finally {
        if (logouts.get(this) === flight) logouts.delete(this)
      }
    },

    resetLocalState(): void {
      cleanDrafts(this.identity?.id)
      this.invalidateContext()
      this.identity = null
      this.accounts = []
      this.activeAccountId = null
      this.activeCompanyId = null
      this.activeRoleId = null
      this.assertion = null
      this.assertionExpiresAt = 0
      this.sessionEpoch = 0
      this.pendingMfa = false
      this.hydrated = true
    },
  },
})
