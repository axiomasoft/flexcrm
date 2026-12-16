import { cleanDrafts } from '~/core/drafts/storage'
import { defineStore } from 'pinia'
import {
  clearServerQueryCache,
  getApiClient,
  getRuntimeConfigSnapshot,
} from '~/core/api/clientSingleton'
import { resolveTenantSubdomain } from '~/core/config/runtimeConfig'
import {
  type AccountSummary,
  type LoginRequest,
  type NormalizedIdentity,
  type TwoFactorChallengeRequest,
  normalizeMeIdentity,
} from '~/core/contracts/auth.contracts'
import { ApiError } from '~/core/contracts/problem.contracts'

let pendingAssertionPromise: Promise<string | null> | null = null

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
      state.accounts.find((a) => a.account_id === state.activeAccountId) ??
      state.accounts[0] ??
      null,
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
    }),
  },

  actions: {
    invalidateContext(): void {
      clearServerQueryCache()
      this.contextEpoch++
      pendingAssertionPromise = null
    },

    async ensureAssertion(forceRefresh = false): Promise<string | null> {
      if (!forceRefresh && this.assertion && Date.now() < this.assertionExpiresAt - 5_000) {
        return this.assertion
      }
      if (!this.activeAccountId) {
        return null
      }
      if (!forceRefresh && pendingAssertionPromise) {
        return pendingAssertionPromise
      }

      const accountId = this.activeAccountId
      const epoch = this.contextEpoch
      pendingAssertionPromise = (async () => {
        try {
          // Central refreshes the account assertion. CRM validates the selected company independently.
          const res = await getApiClient().switchAccount(accountId)
          if (
            epoch !== this.contextEpoch ||
            accountId !== this.activeAccountId ||
            accountId !== res.account_id
          )
            return null
          this.activeCompanyId ??= res.company_id
          this.assertion = res.assertion ?? null
          this.assertionExpiresAt = Date.now() + res.expires_in * 1000
          return this.assertion
        } catch {
          if (epoch !== this.contextEpoch) return null
          this.assertion = null
          this.assertionExpiresAt = 0
          return null
        } finally {
          if (epoch === this.contextEpoch) pendingAssertionPromise = null
        }
      })()

      return pendingAssertionPromise
    },

    async hydrateSession(force = false): Promise<boolean> {
      if (this.hydrated && !force) return this.isAuthenticated
      if (this.hydrating) return this.isAuthenticated

      this.hydrating = true
      const api = getApiClient()
      try {
        const me = await api.fetchMe(this.contextHeaders)
        this.identity = normalizeMeIdentity(me)
        this.activeAccountId = me.account_id
        this.activeCompanyId = me.company_id
        this.activeRoleId = me.active_role_id
        this.sessionEpoch = me.session_epoch ?? 1
        try {
          const accRes = await api.fetchAccounts()
          this.accounts = accRes.accounts
        } catch {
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
        }

        this.hydrated = true
        return true
      } catch {
        this.resetLocalState()
        this.hydrated = true
        return false
      } finally {
        this.hydrating = false
      }
    },

    async login(
      payload: LoginRequest,
    ): Promise<{ requiresTwoFactor: boolean; accounts: AccountSummary[] }> {
      const api = getApiClient()
      try {
        const res = await api.login(payload)
        if (res.two_factor === true) {
          this.pendingMfa = true
          return { requiresTwoFactor: true, accounts: [] }
        }
        this.pendingMfa = false
        this.accounts = res.accounts
        const preferred = pickPreferredAccount(res.accounts)
        if (preferred) {
          const switched = await api.switchAccount(preferred.account_id, preferred.last_company_id)
          this.activeAccountId = switched.account_id
          this.activeCompanyId = switched.company_id
          this.assertion = switched.assertion ?? null
          this.assertionExpiresAt = Date.now() + switched.expires_in * 1000
        }
        await this.hydrateSession(true)
        return { requiresTwoFactor: false, accounts: res.accounts }
      } catch (err) {
        if (err instanceof ApiError && err.status === 409) {
          await this.hydrateSession(true)
          return { requiresTwoFactor: false, accounts: this.accounts }
        }
        throw err
      }
    },

    async verifyTwoFactor(
      payload: TwoFactorChallengeRequest,
    ): Promise<{ accounts: AccountSummary[] }> {
      const api = getApiClient()
      const res = await api.verifyTwoFactor(payload)
      if (res.two_factor === true) {
        return { accounts: [] }
      }
      this.pendingMfa = false
      this.accounts = res.accounts
      const preferred = pickPreferredAccount(res.accounts)
      if (preferred) {
        const switched = await api.switchAccount(preferred.account_id, preferred.last_company_id)
        this.activeAccountId = switched.account_id
        this.activeCompanyId = switched.company_id
        this.assertion = switched.assertion ?? null
        this.assertionExpiresAt = Date.now() + switched.expires_in * 1000
      }
      await this.hydrateSession(true)
      return { accounts: res.accounts }
    },

    async switchAccount(accountId: string, companyId?: string | null): Promise<void> {
      const api = getApiClient()
      const res = await api.switchAccount(accountId, companyId)
      this.invalidateContext()
      this.activeRoleId = null
      this.activeAccountId = res.account_id
      this.activeCompanyId = res.company_id
      this.assertion = res.assertion ?? null
      this.assertionExpiresAt = Date.now() + res.expires_in * 1000
      await this.hydrateSession(true)
    },

    async switchRole(companyId: string, roleId: string): Promise<void> {
      const api = getApiClient()
      const res = await api.switchRole(companyId, roleId, this.contextHeaders)
      this.invalidateContext()
      this.activeCompanyId = res.company_id
      this.activeRoleId = res.active_role_id
      this.sessionEpoch = res.session_epoch
    },

    async logout(): Promise<void> {
      const api = getApiClient()
      try {
        await api.logout()
      } finally {
        this.resetLocalState()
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
