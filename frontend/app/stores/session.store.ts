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

export type SessionResumeReason =
  | 'pagehide'
  | 'visibility_hidden'
  | 'visibility_visible'
  | 'pageshow_persisted'
  | 'cross_tab_revoked'
  | 'cross_tab_logout'
  | 'manual_revalidate'

export type SessionResumeState =
  | 'idle'
  | 'suspended'
  | 'checking'
  | 'verified'
  | 'denied'
  | 'unavailable'

export interface SessionResumeCheckInput {
  readonly reason: SessionResumeReason
  readonly previousScope: F1ScopeDescriptor
  readonly policyEpoch: number | null
  readonly grantEpoch: number | null
  readonly mappingVersion: number | null
  readonly clientGeneration: number
  readonly expiresAt: number
  readonly signal: AbortSignal
}

export type SessionResumeCheckResult =
  | {
      readonly status: 'ok'
      readonly accountId: string
      readonly companyId: string | null
      readonly roleId: string | null
      readonly userId: string
      readonly email?: string
      readonly fullName?: string
      readonly sessionEpoch: number
      readonly policyEpoch?: number | null
      readonly grantEpoch?: number | null
      readonly mappingVersion?: number | null
      readonly clientGeneration?: number
      readonly expiresAt?: number
      readonly isNewAdmission?: boolean
    }
  | {
      readonly status: 'denied'
      readonly code: string
      readonly delivered?: boolean
      readonly safeEntry?: string | null
      readonly operatorNotice?: string | null
    }
  | {
      readonly status: 'unavailable'
      readonly code: string
      readonly delivered?: boolean
      readonly operatorNotice?: string | null
    }

export type SessionResumeVerifier = (
  input: SessionResumeCheckInput,
) => Promise<SessionResumeCheckResult>

export const SESSION_BROADCAST_CHANNEL = 'flexcrm.session.v1'
const MAX_PROCESSED_REVOCATION_IDS = 128

let activeResumeVerifier: SessionResumeVerifier | null = null
const protectedViewCleanups = new Set<() => void>()
const resumeAborts = new WeakMap<object, AbortController>()
const resumeSeqs = new WeakMap<object, number>()

export function registerSessionResumeVerifier(verifier: SessionResumeVerifier | null): void {
  activeResumeVerifier = verifier
}

export function getSessionResumeVerifier(): SessionResumeVerifier | null {
  return activeResumeVerifier
}

export function registerProtectedViewCleanup(cleanup: () => void): () => void {
  protectedViewCleanups.add(cleanup)
  return () => {
    protectedViewCleanups.delete(cleanup)
  }
}

function runProtectedViewCleanups(): void {
  for (const cleanup of protectedViewCleanups) {
    try {
      cleanup()
    } catch {
      // Cleanup errors must never block suspension or logout.
    }
  }
}

function sanitizeSafeEntry(raw?: string | null): string {
  if (typeof raw !== 'string') return '/login'
  const trimmed = raw.trim()
  if (!trimmed || trimmed.startsWith('//') || /^[a-z][a-z0-9+.-]*:/i.test(trimmed)) {
    return '/login'
  }
  if (!trimmed.startsWith('/')) return '/login'
  if (/[\u0000-\u001f\u007f\s\\?#]/.test(trimmed) || trimmed.includes('..') || /%2f|%5c/i.test(trimmed)) {
    return '/login'
  }
  return trimmed
}

function publishSessionBroadcast(payload: {
  type: 'logout' | 'revoked'
  accountId: string | null
  userId: string | null
  delivered?: boolean
  eventId?: string
}): void {
  if (typeof BroadcastChannel === 'undefined') return
  try {
    const channel = new BroadcastChannel(SESSION_BROADCAST_CHANNEL)
    channel.postMessage({ ...payload, at: Date.now() })
    channel.close()
  } catch {
    // Embedded clients may disable BroadcastChannel. Resume revalidation remains authoritative.
  }
}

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
    clientGeneration: 0,
    policyEpoch: null as number | null,
    grantEpoch: null as number | null,
    mappingVersion: null as number | null,
    accessExpiresAt: 0,
    protectedViewHidden: false,
    resumeState: 'idle' as SessionResumeState,
    resumeErrorCode: null as string | null,
    resumeSafeEntry: null as string | null,
    resumeOperatorNotice: null as string | null,
    lastRecoveryDurationMs: null as number | null,
    lastAdmissionSeq: 0,
    processedRevocationEventIds: [] as string[],
    pendingMfa: false,
    hydrated: false,
    hydrating: false,
  }),

  getters: {
    isAuthenticated: (state) => state.identity !== null,
    isAccessExpired: (state): boolean => {
      const now = Date.now()
      if (state.accessExpiresAt > 0 && now >= state.accessExpiresAt) return true
      if (state.assertionExpiresAt > 0 && now >= state.assertionExpiresAt) return true
      return false
    },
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

    recordAdmissionMetadata(meta: {
      policyEpoch?: number | null
      grantEpoch?: number | null
      mappingVersion?: number | null
      clientGeneration?: number
      expiresAt?: number
    }): void {
      if (meta.policyEpoch !== undefined) this.policyEpoch = meta.policyEpoch
      if (meta.grantEpoch !== undefined) this.grantEpoch = meta.grantEpoch
      if (meta.mappingVersion !== undefined) this.mappingVersion = meta.mappingVersion
      if (meta.clientGeneration !== undefined) {
        this.clientGeneration = Math.max(this.clientGeneration, meta.clientGeneration)
      }
      if (meta.expiresAt !== undefined) this.accessExpiresAt = meta.expiresAt
      this.lastAdmissionSeq++
    },

    suspendProtectedView(reason: SessionResumeReason): void {
      resumeAborts.get(this)?.abort()
      resumeAborts.delete(this)
      this.protectedViewHidden = true
      this.resumeState = 'suspended'
      this.resumeErrorCode = null
      this.clientGeneration++
      if (reason !== 'pagehide' && reason !== 'visibility_hidden') {
        this.resumeSafeEntry = '/login'
      }
      this.invalidateContext()
      runProtectedViewCleanups()
    },

    handleCrossTabSignal(raw: unknown): 'ignored' | 'applied' {
      if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return 'ignored'
      const msg = raw as Record<string, unknown>
      if (msg.type !== 'logout' && msg.type !== 'revoked') return 'ignored'
      const signalAccountId = typeof msg.accountId === 'string' && msg.accountId ? msg.accountId : null
      const signalUserId = typeof msg.userId === 'string' && msg.userId ? msg.userId : null
      // Strictly isolate neighboring accounts.
      if (signalAccountId && this.activeAccountId && signalAccountId !== this.activeAccountId) {
        return 'ignored'
      }
      if (msg.type === 'logout' && signalUserId && this.identity?.id && signalUserId !== this.identity.id) {
        return 'ignored'
      }
      const eventId = typeof msg.eventId === 'string' && msg.eventId ? msg.eventId : null
      if (eventId && this.processedRevocationEventIds.includes(eventId)) {
        return 'ignored'
      }
      const signalAdmissionSeq =
        typeof msg.admissionSeq === 'number' && Number.isInteger(msg.admissionSeq) ? msg.admissionSeq : null
      if (signalAdmissionSeq !== null && signalAdmissionSeq < this.lastAdmissionSeq) {
        return 'ignored'
      }
      if (eventId) {
        this.processedRevocationEventIds = [
          ...this.processedRevocationEventIds.slice(-(MAX_PROCESSED_REVOCATION_IDS - 1)),
          eventId,
        ]
      }
      const delivered = typeof msg.delivered === 'boolean' ? msg.delivered : true
      const notice = !delivered
        ? 'Потеряна доставка события отзыва (delivered=false). Доступ закрыт до проверки на сервере.'
        : typeof msg.operatorNotice === 'string' && msg.operatorNotice.trim()
          ? msg.operatorNotice.trim()
          : null
      if (msg.type === 'logout') {
        this.resetLocalState()
        this.protectedViewHidden = true
        this.resumeState = 'denied'
        this.resumeErrorCode = 'session.logged_out_other_tab'
        this.resumeSafeEntry = '/login'
        this.resumeOperatorNotice = notice
        return 'applied'
      }
      this.suspendProtectedView('cross_tab_revoked')
      this.resumeState = delivered ? 'denied' : 'unavailable'
      this.resumeOperatorNotice = notice
      this.resumeErrorCode = typeof msg.code === 'string' ? msg.code : 'session.revoked_other_tab'
      this.resumeSafeEntry = '/login'
      return 'applied'
    },

    async revalidateAfterResume(options?: {
      reason?: SessionResumeReason
      refreshBootstrap?: () => Promise<unknown>
    }): Promise<'verified' | 'denied' | 'unavailable' | 'stale'> {
      const reason = options?.reason ?? 'pageshow_persisted'
      const startedAt = typeof performance !== 'undefined' ? performance.now() : Date.now()
      const finish = (outcome: 'verified' | 'denied' | 'unavailable' | 'stale') => {
        const now = typeof performance !== 'undefined' ? performance.now() : Date.now()
        this.lastRecoveryDurationMs = Math.max(0, Math.round(now - startedAt))
        return outcome
      }

      if (!this.protectedViewHidden) {
        this.suspendProtectedView(reason)
      }

      const previousScope = this.f1ScopeDescriptor
      const previousPolicyEpoch = this.policyEpoch
      const previousGrantEpoch = this.grantEpoch
      const previousMappingVersion = this.mappingVersion
      const previousExpiresAt = this.accessExpiresAt
      const expectedGen = this.clientGeneration
      const expectedEpoch = this.contextEpoch

      const seq = (resumeSeqs.get(this) ?? 0) + 1
      resumeSeqs.set(this, seq)
      resumeAborts.get(this)?.abort()
      const controller = new AbortController()
      resumeAborts.set(this, controller)
      this.resumeState = 'checking'

      const isCurrent = () =>
        resumeSeqs.get(this) === seq &&
        !controller.signal.aborted &&
        this.contextEpoch === expectedEpoch &&
        !logouts.has(this)

      const failClosed = (
        state: 'denied' | 'unavailable',
        code: string,
        opts?: { delivered?: boolean; safeEntry?: string | null; operatorNotice?: string | null },
      ) => {
        const operatorNotice =
          opts?.operatorNotice ??
          (opts?.delivered === false
            ? 'Потеряна доставка события отзыва (delivered=false). Доступ закрыт до проверки на сервере.'
            : null)
        this.resetLocalState()
        this.protectedViewHidden = true
        this.resumeState = state
        this.resumeErrorCode = code
        this.resumeSafeEntry = sanitizeSafeEntry(opts?.safeEntry)
        this.resumeOperatorNotice = operatorNotice
        return finish(state)
      }

      try {
        if (activeResumeVerifier) {
          const result = await activeResumeVerifier({
            reason,
            previousScope,
            policyEpoch: previousPolicyEpoch,
            grantEpoch: previousGrantEpoch,
            mappingVersion: previousMappingVersion,
            clientGeneration: expectedGen,
            expiresAt: previousExpiresAt,
            signal: controller.signal,
          })
          if (!isCurrent()) return finish('stale')
          if (result.status === 'unavailable') {
            return failClosed('unavailable', result.code, result)
          }
          if (result.status === 'denied') {
            return failClosed('denied', result.code, result)
          }
          if (result.expiresAt !== undefined && result.expiresAt > 0 && Date.now() >= result.expiresAt) {
            return failClosed('denied', 'session.access_expired')
          }
          if (
            result.clientGeneration !== undefined &&
            result.clientGeneration < expectedGen &&
            !result.isNewAdmission
          ) {
            return failClosed('denied', 'session.stale_generation')
          }
          if (
            !result.accountId ||
            !result.userId ||
            !Number.isInteger(result.sessionEpoch) ||
            result.sessionEpoch < 1
          ) {
            return failClosed('denied', 'session.invalid_resume_payload')
          }

          this.activeAccountId = result.accountId
          this.activeCompanyId = result.companyId
          this.activeRoleId = result.roleId
          this.sessionEpoch = result.sessionEpoch
          this.policyEpoch = result.policyEpoch ?? null
          this.grantEpoch = result.grantEpoch ?? null
          this.mappingVersion = result.mappingVersion ?? null
          this.accessExpiresAt = result.expiresAt ?? 0
          if (result.clientGeneration !== undefined) {
            this.clientGeneration = Math.max(this.clientGeneration, result.clientGeneration)
          }
          if (result.isNewAdmission) {
            this.lastAdmissionSeq++
          }
          if (this.identity) {
            this.identity = {
              ...this.identity,
              id: result.userId,
              email: result.email ?? this.identity.email,
              fullName: result.fullName ?? this.identity.fullName,
            }
          } else {
            this.identity = {
              id: result.userId,
              email: result.email ?? '',
              fullName: result.fullName ?? 'Пользователь',
              avatarUrl: null,
              locale: 'ru-RU',
              timezone: 'Europe/Moscow',
            }
          }
          this.invalidateContext()
          const verifiedEpoch = this.contextEpoch
          if (options?.refreshBootstrap) {
            const boot = await options.refreshBootstrap()
            if (resumeSeqs.get(this) !== seq || controller.signal.aborted || this.contextEpoch !== verifiedEpoch) {
              return finish('stale')
            }
            if (!boot) {
              return failClosed('unavailable', 'session.bootstrap_unavailable')
            }
          }
          this.protectedViewHidden = false
          this.resumeState = 'verified'
          this.resumeErrorCode = null
          this.resumeSafeEntry = null
          this.resumeOperatorNotice = null
          return finish('verified')
        }

        const api = getApiClient()
        const me = await api.fetchMe({
          companyId: previousScope.companyId,
          activeRoleId: previousScope.roleId,
          signal: controller.signal,
        })
        if (!isCurrent()) return finish('stale')
        const identity = normalizeMeIdentity(me)
        if (
          !me.account_id ||
          (previousScope.userId && identity.id !== previousScope.userId)
        ) {
          return failClosed('denied', 'session.identity_changed')
        }
        if (this.accessExpiresAt > 0 && Date.now() >= this.accessExpiresAt) {
          return failClosed('denied', 'session.access_expired')
        }
        if (this.assertionExpiresAt > 0 && Date.now() >= this.assertionExpiresAt) {
          this.assertion = null
          this.assertionExpiresAt = 0
        }
        this.identity = identity
        this.activeAccountId = me.account_id
        this.activeCompanyId = me.company_id
        this.activeRoleId = me.active_role_id
        this.sessionEpoch = me.session_epoch ?? 1
        this.invalidateContext()
        const verifiedEpoch = this.contextEpoch
        if (options?.refreshBootstrap) {
          const boot = await options.refreshBootstrap()
          if (resumeSeqs.get(this) !== seq || controller.signal.aborted || this.contextEpoch !== verifiedEpoch) {
            return finish('stale')
          }
          if (!boot) {
            return failClosed('unavailable', 'session.bootstrap_unavailable')
          }
        }
        this.protectedViewHidden = false
        this.resumeState = 'verified'
        this.resumeErrorCode = null
        this.resumeSafeEntry = null
        this.resumeOperatorNotice = null
        return finish('verified')
      } catch (err) {
        if (!isCurrent()) return finish('stale')
        if (err instanceof ApiError && (err.status === 401 || err.status === 403)) {
          return failClosed('denied', err.errorCode || 'session.unauthorized')
        }
        return failClosed('unavailable', 'session.network_unavailable')
      } finally {
        if (resumeAborts.get(this) === controller) resumeAborts.delete(this)
      }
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
      const accountId = this.activeAccountId
      const userId = this.identity?.id ?? null
      const api = getApiClient()
      const flight = Promise.resolve().then(() => api.logout())
      logouts.set(this, flight)
      publishSessionBroadcast({ type: 'logout', accountId, userId })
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
      runProtectedViewCleanups()
      this.identity = null
      this.accounts = []
      this.activeAccountId = null
      this.activeCompanyId = null
      this.activeRoleId = null
      this.assertion = null
      this.assertionExpiresAt = 0
      this.sessionEpoch = 0
      this.policyEpoch = null
      this.grantEpoch = null
      this.mappingVersion = null
      this.accessExpiresAt = 0
      this.pendingMfa = false
      this.hydrated = true
    },
  },
})
