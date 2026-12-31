import { cleanDrafts } from '~/core/drafts/storage'
import { clearAllDealReturnContexts } from '~/core/navigation/installedVerticals'
import type { F1ScopeDescriptor } from '~/core/navigation/verticals'
import { defineStore } from 'pinia'
import {
  clearServerQueryCache,
  contextSignal,
  getApiClient,
  getRuntimeConfigSnapshot,
} from '~/core/api/clientSingleton'
import { newIdempotencyKey } from '~/core/api/apiHelpers'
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
  readonly installationId: string | null
  readonly assignmentEpoch: number | null
  readonly policyEpoch: number | null
  readonly aifinaPolicyEpoch: number | null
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
      readonly installationId?: string | null
      readonly assignmentEpoch?: number | null
      readonly policyEpoch?: number | null
      readonly aifinaPolicyEpoch?: number | null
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

export interface C12ScopeTuple {
  readonly installationId: string | null
  readonly accountId: string | null
  readonly companyId: string | null
  readonly roleId: string | null
  readonly userId: string | null
  readonly assignmentEpoch: number | null
  readonly policyEpoch: number | null
  readonly aifinaPolicyEpoch: number | null
  readonly grantEpoch: number | null
  readonly mappingVersion: number | null
  readonly sessionEpoch: number
  readonly contextEpoch: number
  readonly clientGeneration: number
}

export interface ScopeSwitchTarget {
  readonly kind: 'company' | 'account' | 'role'
  readonly accountId: string | null
  readonly companyId: string | null
  readonly roleId: string | null
  readonly reason: 'switch'
}

export type ScopeSaveOutcome = 'saved' | 'cancelled' | 'failed' | 'unknown_outcome'

export type ScopeSwitchDecision =
  | { readonly decision: 'allow' }
  | { readonly decision: 'cancel'; readonly reason?: string }
  | {
      readonly decision: 'save'
      readonly save: () => Promise<ScopeSaveOutcome>
      readonly owner?: string
      readonly operationId?: string | null
    }
  | { readonly decision: 'discard'; readonly discard?: () => void }
  | {
      readonly decision: 'reconcile_unknown'
      readonly owner: string
      readonly operationId: string | null
    }

export type ScopeEditOwner = (
  target: ScopeSwitchTarget,
) => ScopeSwitchDecision | Promise<ScopeSwitchDecision>

export interface PendingReconciliationRef {
  readonly owner: string
  readonly operationId: string | null
  readonly fromCompanyId: string | null
  readonly fromAccountId: string | null
  readonly recordedAt: number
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

function runProtectedViewCleanups(): { ok: boolean; errorCount: number } {
  // Run in reverse (LIFO) order so nested contexts tear down before parents.
  const cleanups = Array.from(protectedViewCleanups).reverse()
  let errorCount = 0
  for (const cleanup of cleanups) {
    try {
      cleanup()
    } catch {
      errorCount++
    }
  }
  return { ok: errorCount === 0, errorCount }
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
const scopeEditOwners = new WeakMap<object, Set<ScopeEditOwner>>()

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
    installationId: null as string | null,
    assignmentEpoch: null as number | null,
    policyEpoch: null as number | null,
    aifinaPolicyEpoch: null as number | null,
    grantEpoch: null as number | null,
    mappingVersion: null as number | null,
    accessExpiresAt: 0,
    protectedViewHidden: false,
    cleanupPoisoned: false,
    lastCleanupErrorCode: null as string | null,
    lastScopeSwitchStatus: null as
      | 'switched'
      | 'cancelled'
      | 'unknown_outcome'
      | 'revoked'
      | 'denied'
      | null,
    lastScopeCommandsSent: 0,
    pendingReconciliationRef: null as PendingReconciliationRef | null,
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
      clientGeneration: state.clientGeneration,
      signal: contextSignal(),
    }),
    f1ScopeDescriptor: (state): F1ScopeDescriptor => ({
      accountId: state.activeAccountId,
      companyId: state.activeCompanyId,
      roleId: state.activeRoleId,
      userId: state.identity?.id ?? null,
      sessionEpoch: state.sessionEpoch,
    }),
    c12ScopeTuple: (state): C12ScopeTuple => ({
      installationId: state.installationId,
      accountId: state.activeAccountId,
      companyId: state.activeCompanyId,
      roleId: state.activeRoleId,
      userId: state.identity?.id ?? null,
      assignmentEpoch: state.assignmentEpoch,
      policyEpoch: state.policyEpoch,
      aifinaPolicyEpoch: state.aifinaPolicyEpoch,
      grantEpoch: state.grantEpoch,
      mappingVersion: state.mappingVersion,
      sessionEpoch: state.sessionEpoch,
      contextEpoch: state.contextEpoch,
      clientGeneration: state.clientGeneration,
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

    registerScopeEditOwner(owner: ScopeEditOwner): () => void {
      let owners = scopeEditOwners.get(this)
      if (!owners) {
        owners = new Set()
        scopeEditOwners.set(this, owners)
      }
      owners.add(owner)
      return () => {
        owners?.delete(owner)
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

    hasScopeEditOwners(): boolean {
      return (scopeEditOwners.get(this)?.size ?? 0) > 0
    },

    async coordinateScopeSwitch(
      target: ScopeSwitchTarget,
    ): Promise<'allow' | 'cancel' | 'unknown_outcome'> {
      this.lastScopeCommandsSent = 0
      if (this.cleanupPoisoned) {
        this.lastScopeSwitchStatus = 'denied'
        return 'cancel'
      }
      if (!this.canSwitchScope()) {
        this.lastScopeSwitchStatus = 'cancelled'
        return 'cancel'
      }
      const owners = scopeEditOwners.get(this)
      if (!owners || owners.size === 0) return 'allow'
      for (const owner of Array.from(owners)) {
        const result = await owner(target)
        if (result.decision === 'allow') continue
        if (result.decision === 'cancel') {
          this.lastScopeSwitchStatus = 'cancelled'
          return 'cancel'
        }
        if (result.decision === 'discard') {
          result.discard?.()
          continue
        }
        if (result.decision === 'reconcile_unknown') {
          this.pendingReconciliationRef = Object.freeze({
            owner: result.owner,
            operationId: result.operationId,
            fromCompanyId: this.activeCompanyId,
            fromAccountId: this.activeAccountId,
            recordedAt: Date.now(),
          })
          this.lastScopeSwitchStatus = 'unknown_outcome'
          return 'unknown_outcome'
        }
        if (result.decision === 'save') {
          const outcome = await result.save()
          if (outcome === 'saved') continue
          if (outcome === 'unknown_outcome') {
            this.pendingReconciliationRef = Object.freeze({
              owner: result.owner ?? 'crm_edit_owner',
              operationId: result.operationId ?? null,
              fromCompanyId: this.activeCompanyId,
              fromAccountId: this.activeAccountId,
              recordedAt: Date.now(),
            })
            this.lastScopeSwitchStatus = 'unknown_outcome'
            return 'unknown_outcome'
          }
          this.lastScopeSwitchStatus = 'cancelled'
          return 'cancel'
        }
      }
      return 'allow'
    },

    isScopeResponseCurrent(
      expected: Partial<C12ScopeTuple> & { readonly cursorAssignmentEpoch?: number | null },
    ): boolean {
      if (this.cleanupPoisoned || this.protectedViewHidden) return false
      const cur = this.c12ScopeTuple
      if (expected.installationId !== undefined && expected.installationId !== cur.installationId) {
        return false
      }
      if (expected.accountId !== undefined && expected.accountId !== cur.accountId) return false
      if (expected.companyId !== undefined && expected.companyId !== cur.companyId) return false
      if (expected.roleId !== undefined && expected.roleId !== cur.roleId) return false
      if (expected.userId !== undefined && expected.userId !== cur.userId) return false
      if (expected.assignmentEpoch !== undefined && expected.assignmentEpoch !== cur.assignmentEpoch) {
        return false
      }
      if (
        expected.cursorAssignmentEpoch !== undefined &&
        expected.cursorAssignmentEpoch !== null &&
        expected.cursorAssignmentEpoch !== cur.assignmentEpoch
      ) {
        return false
      }
      if (expected.policyEpoch !== undefined && expected.policyEpoch !== cur.policyEpoch) {
        return false
      }
      if (
        expected.aifinaPolicyEpoch !== undefined &&
        expected.aifinaPolicyEpoch !== cur.aifinaPolicyEpoch
      ) {
        return false
      }
      if (expected.grantEpoch !== undefined && expected.grantEpoch !== cur.grantEpoch) return false
      if (expected.mappingVersion !== undefined && expected.mappingVersion !== cur.mappingVersion) {
        return false
      }
      if (expected.sessionEpoch !== undefined && expected.sessionEpoch !== cur.sessionEpoch) {
        return false
      }
      if (expected.contextEpoch !== undefined && expected.contextEpoch !== cur.contextEpoch) {
        return false
      }
      if (
        expected.clientGeneration !== undefined &&
        expected.clientGeneration !== cur.clientGeneration
      ) {
        return false
      }
      return true
    },

    poisonOnCleanupFailure(): void {
      this.cleanupPoisoned = true
      this.lastCleanupErrorCode = 'session.cleanup_failed'
      this.protectedViewHidden = true
      this.resumeState = 'denied'
      this.resumeErrorCode = 'session.cleanup_failed'
      this.resumeSafeEntry = '/login'
      this.resumeOperatorNotice =
        'Сбой очистки состояния предыдущей области. Компонент закрыт до чистого входа.'
      this.lastScopeSwitchStatus = 'denied'
    },

    invalidateContext(): void {
      clearServerQueryCache()
      clearAllDealReturnContexts()
      this.contextEpoch++
      this.clientGeneration++
      refreshes.delete(this)
      roleCommands.delete(this)
      this.hydrating = false
      const cleanupResult = runProtectedViewCleanups()
      if (!cleanupResult.ok) {
        this.poisonOnCleanupFailure()
      }
    },

    recordAdmissionMetadata(meta: {
      installationId?: string | null
      assignmentEpoch?: number | null
      policyEpoch?: number | null
      aifinaPolicyEpoch?: number | null
      grantEpoch?: number | null
      mappingVersion?: number | null
      clientGeneration?: number
      expiresAt?: number
    }): void {
      const dimensionChanged =
        (meta.installationId !== undefined &&
          this.installationId !== null &&
          meta.installationId !== this.installationId) ||
        (meta.assignmentEpoch !== undefined &&
          this.assignmentEpoch !== null &&
          meta.assignmentEpoch !== this.assignmentEpoch) ||
        (meta.policyEpoch !== undefined &&
          this.policyEpoch !== null &&
          meta.policyEpoch !== this.policyEpoch) ||
        (meta.aifinaPolicyEpoch !== undefined &&
          this.aifinaPolicyEpoch !== null &&
          meta.aifinaPolicyEpoch !== this.aifinaPolicyEpoch) ||
        (meta.grantEpoch !== undefined &&
          this.grantEpoch !== null &&
          meta.grantEpoch !== this.grantEpoch) ||
        (meta.mappingVersion !== undefined &&
          this.mappingVersion !== null &&
          meta.mappingVersion !== this.mappingVersion)
      if (meta.installationId !== undefined) this.installationId = meta.installationId
      if (meta.assignmentEpoch !== undefined) this.assignmentEpoch = meta.assignmentEpoch
      if (meta.policyEpoch !== undefined) this.policyEpoch = meta.policyEpoch
      if (meta.aifinaPolicyEpoch !== undefined) this.aifinaPolicyEpoch = meta.aifinaPolicyEpoch
      if (meta.grantEpoch !== undefined) this.grantEpoch = meta.grantEpoch
      if (meta.mappingVersion !== undefined) this.mappingVersion = meta.mappingVersion
      if (meta.clientGeneration !== undefined) {
        this.clientGeneration = Math.max(this.clientGeneration, meta.clientGeneration)
      }
      if (meta.expiresAt !== undefined) this.accessExpiresAt = meta.expiresAt
      this.lastAdmissionSeq++
      if (dimensionChanged) {
        this.invalidateContext()
      }
    },

    forceRevokeScope(options?: {
      code?: string
      notice?: string | null
      safeEntry?: string | null
      broadcast?: boolean
    }): void {
      // W07 forced revocation: NEVER invokes scopeSwitchGuards or scopeEditOwners.
      const accountId = this.activeAccountId
      const userId = this.identity?.id ?? null
      resumeAborts.get(this)?.abort()
      resumeAborts.delete(this)
      this.lastScopeCommandsSent = 0
      this.resetLocalState()
      this.protectedViewHidden = true
      this.resumeState = 'denied'
      this.resumeErrorCode = options?.code ?? 'session.forced_revoke'
      this.resumeSafeEntry = sanitizeSafeEntry(options?.safeEntry)
      if (options?.notice !== undefined && !this.cleanupPoisoned) {
        this.resumeOperatorNotice = options.notice
      }
      this.lastScopeSwitchStatus = 'revoked'
      if (options?.broadcast) {
        publishSessionBroadcast({ type: 'revoked', accountId, userId })
      }
    },

    suspendProtectedView(reason: SessionResumeReason): void {
      resumeAborts.get(this)?.abort()
      resumeAborts.delete(this)
      this.protectedViewHidden = true
      this.resumeState = 'suspended'
      this.resumeErrorCode = null
      if (reason !== 'pagehide' && reason !== 'visibility_hidden') {
        this.resumeSafeEntry = '/login'
      }
      this.invalidateContext()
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

      if (this.cleanupPoisoned) {
        this.protectedViewHidden = true
        this.resumeState = 'denied'
        this.resumeErrorCode = this.lastCleanupErrorCode ?? 'session.cleanup_failed'
        this.resumeSafeEntry = '/login'
        return finish('denied')
      }

      if (!this.protectedViewHidden) {
        this.suspendProtectedView(reason)
        if (this.cleanupPoisoned) {
          return finish('denied')
        }
      }

      const previousScope = this.f1ScopeDescriptor
      const previousInstallationId = this.installationId
      const previousAssignmentEpoch = this.assignmentEpoch
      const previousPolicyEpoch = this.policyEpoch
      const previousAifinaPolicyEpoch = this.aifinaPolicyEpoch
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
            installationId: previousInstallationId,
            assignmentEpoch: previousAssignmentEpoch,
            policyEpoch: previousPolicyEpoch,
            aifinaPolicyEpoch: previousAifinaPolicyEpoch,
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
          this.installationId = result.installationId ?? null
          this.assignmentEpoch = result.assignmentEpoch ?? null
          this.policyEpoch = result.policyEpoch ?? null
          this.aifinaPolicyEpoch = result.aifinaPolicyEpoch ?? null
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
          if (this.cleanupPoisoned) {
            return finish('denied')
          }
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
        if (this.cleanupPoisoned) {
          return finish('denied')
        }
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
      if (this.cleanupPoisoned) throw new Error('Требуется чистый вход после сбоя очистки.')
      if (logouts.has(this)) throw new Error('Выполняется выход из системы.')
      this.lastScopeCommandsSent = 0
      if (
        this.activeAccountId &&
        (accountId !== this.activeAccountId || (companyId && companyId !== this.activeCompanyId))
      ) {
        if (this.hasScopeEditOwners()) {
          const decision = await this.coordinateScopeSwitch({
            kind: companyId && companyId !== this.activeCompanyId ? 'company' : 'account',
            accountId,
            companyId: companyId ?? null,
            roleId: null,
            reason: 'switch',
          })
          if (decision !== 'allow') return
        } else if (!this.canSwitchScope()) {
          this.lastScopeSwitchStatus = 'cancelled'
          return
        }
      }
      const api = getApiClient()
      const epoch = this.contextEpoch
      const gen = this.clientGeneration
      const actor = this.identity?.id ?? expectedActor
      const res = await api.switchAccount(accountId, companyId)
      if (epoch !== this.contextEpoch || gen !== this.clientGeneration) {
        throw new Error('Рабочая область изменилась')
      }
      if (res.account_id !== accountId || (companyId && companyId !== res.company_id)) {
        this.resetLocalState()
        throw new Error('Аккаунт или компания недоступны.')
      }
      this.invalidateContext()
      if (this.cleanupPoisoned) {
        throw new Error('Требуется чистый вход после сбоя очистки.')
      }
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
      this.lastScopeSwitchStatus = 'switched'
    },

    async switchRole(companyId: string, roleId: string): Promise<void> {
      if (this.cleanupPoisoned) throw new Error('Требуется чистый вход после сбоя очистки.')
      if (logouts.has(this)) throw new Error('Выполняется выход из системы.')
      this.lastScopeCommandsSent = 0
      if (companyId !== this.activeCompanyId || roleId !== this.activeRoleId) {
        if (this.hasScopeEditOwners()) {
          const decision = await this.coordinateScopeSwitch({
            kind: 'role',
            accountId: this.activeAccountId,
            companyId,
            roleId,
            reason: 'switch',
          })
          if (decision !== 'allow') return
        } else if (!this.canSwitchScope()) {
          this.lastScopeSwitchStatus = 'cancelled'
          return
        }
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
        if (
          this.contextEpoch !== context.contextEpoch ||
          this.clientGeneration !== context.clientGeneration ||
          this.activeCompanyId !== context.companyId ||
          this.activeRoleId !== context.activeRoleId
        ) {
          throw new Error('Рабочая область изменилась')
        }
        this.invalidateContext()
        if (this.cleanupPoisoned) {
          throw new Error('Требуется чистый вход после сбоя очистки.')
        }
        this.activeCompanyId = res.company_id
        this.activeRoleId = res.active_role_id
        this.sessionEpoch = res.session_epoch
        this.lastScopeSwitchStatus = 'switched'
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

    resetLocalState(options?: { clearPoison?: boolean }): void {
      cleanDrafts(this.identity?.id)
      this.invalidateContext()
      if (options?.clearPoison && this.cleanupPoisoned) {
        const retry = runProtectedViewCleanups()
        if (retry.ok) {
          this.cleanupPoisoned = false
          this.lastCleanupErrorCode = null
          this.resumeErrorCode = null
          this.resumeOperatorNotice = null
          this.protectedViewHidden = false
          this.resumeState = 'idle'
        }
      }
      this.identity = null
      this.accounts = []
      this.activeAccountId = null
      this.activeCompanyId = null
      this.activeRoleId = null
      this.assertion = null
      this.assertionExpiresAt = 0
      this.sessionEpoch = 0
      this.installationId = null
      this.assignmentEpoch = null
      this.policyEpoch = null
      this.aifinaPolicyEpoch = null
      this.grantEpoch = null
      this.mappingVersion = null
      this.accessExpiresAt = 0
      this.pendingMfa = false
      this.hydrated = true
    },
  },
})
