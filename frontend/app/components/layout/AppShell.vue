<script lang="ts">
import type { ComputedRef, InjectionKey } from 'vue'
import { registerProtectedViewCleanup } from '~/stores/session.store'

export const INSTALL_DIAG_CONTRACT_VERSION = 'installation.diagnostics.v1' as const
export const INSTALL_DIAG_API_PATH = '/api/v1/admin/installations/aifina/diagnostics' as const
export const INSTALL_DIAG_ROUTE_PATH = '/admin/installations/aifina/diagnostics' as const
export const INSTALL_DIAG_SLOT = 'admin.installation.diagnostics' as const
export const INSTALL_DIAG_REQUIRED_ROLE = 'crm.installation_admin' as const
export const INSTALL_DIAG_REQUIRED_CAPABILITY = 'crm.installations.diagnose' as const
export const INSTALL_DIAG_APP_CODE = 'axiomasoft.aifina' as const
export const INSTALL_DIAG_APP_SLOT = 'app:accounting' as const
export const INSTALL_DIAG_ADMIN_RETURN_PARENT = '/admin/installations' as const
export const INSTALL_DIAG_EMPLOYEE_RETURN_PARENT = '/home' as const
export const INSTALL_DIAG_WORKSPACE_ROUTE_PREFIXES = Object.freeze([
  '/settings/aifina',
  '/settings/accounting',
] as const)
export const INSTALL_DIAG_WORKSPACE_PLACEMENT = 'aifina_settings_panel' as const
export const INSTALL_DIAG_ALLOWED_OPERATION = 'diagnose_installation' as const
export const INSTALL_DIAG_DEFAULT_OWNER_CONTACT = 'owner-ops@example.invalid' as const
export const INSTALL_DIAG_SUPPORTED_MANIFEST_VERSION = '2.0' as const
export const INSTALL_DIAG_SUPPORTED_ADAPTER_VERSION = 'v1' as const

export type InstallDiagOverallStatus =
  | 'ready_for_seat_assignment'
  | 'binding_missing'
  | 'binding_ambiguous'
  | 'mapping_unconfirmed'
  | 'owner_decision_pending'
  | 'degraded'

export type InstallDiagRecoveryAction =
  | 'none'
  | 'assign_seat_and_retry_workspace'
  | 'contact_owner'
  | 'verify_binding_and_retry'
  | 'upgrade_profile'
  | 'reload_after_admission'

export interface InstallDiagSuccessResponse {
  readonly contractVersion: 'installation.diagnostics.v1'
  readonly kind: 'installation_diagnostics'
  readonly entryPath: '/api/v1/admin/installations/aifina/diagnostics'
  readonly slot: 'admin.installation.diagnostics'
  readonly requiredRole: 'crm.installation_admin'
  readonly requiredCapability: 'crm.installations.diagnose'
  readonly requiresAppSeat: false
  readonly workspaceRequiresAppSeat: true
  readonly containsFinancialData: false
  readonly grantsWorkspaceAccess: false
  readonly grantsTransferRights: false
  readonly allowsRebind: false
  readonly effectsCount: 0
  readonly permissionsVersion: string
  readonly policyEpoch: number
  readonly returnParent: '/admin/installations'
  readonly overallStatus: InstallDiagOverallStatus
  readonly warnings: readonly string[]
  readonly recoveryAction: InstallDiagRecoveryAction
  readonly installation: {
    readonly installationId: string
    readonly appCode: 'axiomasoft.aifina'
    readonly environment: 'cloud' | 'on_prem' | 'staging' | 'local'
    readonly lifecycleState: 'active' | 'installing' | 'degraded' | 'disabled' | 'uninstalled'
    readonly manifestSchemaVersion: string
    readonly adapterVersion: string
    readonly bindingCount: number
    readonly mappingVersion: string | null
    readonly mappingConfirmed: boolean
    readonly assignmentEpoch: number | null
  }
  readonly seatPool: {
    readonly appSlot: 'app:accounting'
    readonly status: 'ready' | 'no_seat_assigned' | 'unknown' | 'inconsistent'
    readonly assignedSeatPresent: boolean
    readonly poolConsistent: boolean | null
  }
  readonly ownerDecision: {
    readonly status: 'confirmed' | 'pending' | 'refused'
    readonly ownerContact: string | null
    readonly decidedAtUtc: string | null
  }
  readonly observedAtUtc: string
}

export interface InstallDiagProblemResponse {
  readonly contractVersion: 'installation.diagnostics.v1'
  readonly kind: 'problem'
  readonly status: 403 | 404 | 409 | 422 | 503
  readonly code:
    | 'installation.diagnostics.access_denied'
    | 'installation.diagnostics.workspace_seat_required'
    | 'installation.diagnostics.payment_status_forbidden'
    | 'installation.diagnostics.financial_data_forbidden'
    | 'installation.diagnostics.pair_ambiguous'
    | 'installation.diagnostics.pair_missing'
    | 'installation.diagnostics.operation_unsupported'
    | 'installation.diagnostics.owner_decision_required'
  readonly detail: string
  readonly permissionsVersion: string
  readonly policyEpoch: number
  readonly returnParent: string
  readonly ownerContact: string | null
  readonly recoveryAction: InstallDiagRecoveryAction
  readonly workspaceRequiresAppSeat: true
  readonly containsFinancialData: false
  readonly effectsCount: 0
}

export type InstallDiagResponse = InstallDiagSuccessResponse | InstallDiagProblemResponse

export interface InstallDiagWorkspaceEntryResult {
  readonly authorized: boolean
  readonly status?: number
  readonly code?: string
  readonly detail?: string
  readonly permissionsVersion: string
  readonly policyEpoch: number
  readonly returnParent: string
  readonly ownerContact: string | null
  readonly recoveryAction: InstallDiagRecoveryAction
  readonly allowsRebind?: false
  readonly grantsTransferRights?: false
  readonly effectsCount: 0
}

export interface InstallationDiagnosticsAccessContext {
  readonly roles: readonly string[]
  readonly capabilities: readonly string[]
  readonly assignedAppSlots: readonly string[]
  readonly isAccountOwner?: boolean
  readonly ownerContact?: string | null
  readonly manifestSchemaVersion?: string | null
  readonly adapterVersion?: string | null
  readonly diagnosticsOperationPresent?: boolean
}

export interface InstallationDiagnosticsRequest {
  readonly companyId: string
  readonly policyEpoch: number
  readonly permissionsVersion: string
  readonly operation: string
  readonly signal: AbortSignal
}

export interface InstallationDiagnosticsPort {
  diagnose(request: InstallationDiagnosticsRequest): Promise<InstallDiagResponse>
  checkWorkspaceEntry(request: InstallationDiagnosticsRequest): Promise<InstallDiagWorkspaceEntryResult>
}

export const INSTALLATION_DIAGNOSTICS_PORT_KEY: InjectionKey<InstallationDiagnosticsPort | null> =
  Symbol('flexcrm:installation-diagnostics-port')

export const INSTALLATION_DIAGNOSTICS_ACCESS_KEY: InjectionKey<
  ComputedRef<InstallationDiagnosticsAccessContext | null> | InstallationDiagnosticsAccessContext | null
> = Symbol('flexcrm:installation-diagnostics-access')

const INSTALL_DIAG_FORBIDDEN_PAYMENT_OPS: ReadonlySet<string> = new Set([
  'payment_status',
  'get_payment_status',
  'check_payment',
  'invoices',
  'list_invoices',
  'balance',
  'get_balance',
  'counterparty_balance',
  'ledger',
  'ledger_entries',
  'reconciliation',
  'financial_session',
])

const INSTALL_DIAG_FORBIDDEN_KEYS: ReadonlySet<string> = new Set([
  'balanceminor',
  'balance_minor',
  'paidminor',
  'paid_minor',
  'dueminor',
  'due_minor',
  'totalgross',
  'total_gross',
  'paymentstatus',
  'payment_status',
  'invoices',
  'invoiceid',
  'invoice_id',
  'ledgerentries',
  'ledger_entries',
  'bankaccounts',
  'bank_accounts',
  'revenue',
  'amount',
  'orgid',
  'org_id',
  'token',
  'access_token',
  'refresh_token',
  'launch_token',
  'id_token',
  'secret',
  'client_secret',
  'webhook_secret',
  'password',
  'api_key',
  'apikey',
  'authorization',
  'cookie',
  'session_id',
])

export interface PersistedInstallDiagState {
  readonly lastOverallStatus: InstallDiagOverallStatus | null
  readonly lastRecoveryAction: InstallDiagRecoveryAction | null
  readonly lastErrorCode: string | null
  readonly lastOwnerContact: string | null
  readonly pendingOutcome: boolean
  readonly focusReturnTestId: string | null
}

const persistedInstallDiagByScope = new Map<string, PersistedInstallDiagState>()

registerProtectedViewCleanup(() => {
  persistedInstallDiagByScope.clear()
})

export function clearInstallationDiagnosticsState(): void {
  persistedInstallDiagByScope.clear()
}

export function findInstallDiagForbiddenKey(value: unknown, depth = 0): string | null {
  if (depth > 8 || value === null || typeof value !== 'object') return null
  if (Array.isArray(value)) {
    for (const item of value) {
      const hit = findInstallDiagForbiddenKey(item, depth + 1)
      if (hit) return hit
    }
    return null
  }
  for (const [k, v] of Object.entries(value as Record<string, unknown>)) {
    if (INSTALL_DIAG_FORBIDDEN_KEYS.has(k.trim().toLowerCase())) return k
    const nested = findInstallDiagForbiddenKey(v, depth + 1)
    if (nested) return nested
  }
  return null
}

function sanitizeInstallDiagReturnParent(raw: unknown, fallback: string): string {
  if (typeof raw !== 'string') return fallback
  const trimmed = raw.trim()
  if (!trimmed.startsWith('/') || trimmed.startsWith('//')) return fallback
  if (/[\u0000-\u001f\u007f\s\\?#]/.test(trimmed) || trimmed.includes('..') || /%2f|%5c/i.test(trimmed)) {
    return fallback
  }
  if (trimmed === INSTALL_DIAG_ADMIN_RETURN_PARENT || trimmed === INSTALL_DIAG_EMPLOYEE_RETURN_PARENT) {
    return trimmed
  }
  return fallback
}
</script>

<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { cleanDrafts } from '~/core/drafts/storage'
import { useDisplayDensity } from '~/composables/useDisplayDensity'
import { provideWorkspaceChanges } from '~/composables/useWorkspaceChanges'
import { readDealReturnContext, sanitizeReturnKey } from '~/core/navigation/verticals'
import { flattenSidebarItems } from '~/core/navigation/navTree'
import { computed, inject, isRef, nextTick, onBeforeUnmount, onMounted, provide, ref, shallowRef, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { FxDrawer, FxDrawerContent } from '~/components/ui/controls'
import FxButton from '~/components/ui/FxButton.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import {
  SESSION_BROADCAST_CHANNEL,
  useSessionStore,
  type SessionResumeReason,
} from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'
import ShellGlobalSearch from './ShellGlobalSearch.vue'
import ShellHeader from './ShellHeader.vue'
import ShellSidebar from './ShellSidebar.vue'

cleanDrafts()
provideWorkspaceChanges()
const router = useRouter()
const route = useRoute()
const history = router.options.history
const shell = useShellStore()
const session = useSessionStore()
const queryClient = useQueryClient()
const workspaceRef = ref<HTMLElement | null>(null)
const listRef = ref<HTMLElement | null>(null)
const safeEntryRef = ref<HTMLElement | null>(null)
let pendingReturnSeq = 0
let sessionChannel: BroadcastChannel | null = null
let themeObserver: MutationObserver | null = null
let f2AbortController: AbortController | null = null
const activeTheme = ref<'light' | 'dark'>('light')
const f2RejectionCode = shallowRef<string | null>(null)
const f2RejectedPath = shallowRef<string | null>(null)
const f2ReturnBackRef = ref<HTMLElement | null>(null)

const F2_NAV_CATALOG_VERSION = '1.0' as const
const F2_HISTORY_OWNER = 'flexcrm_host' as const
const F2_STANDALONE_ENTRY_PATH = '/app/accounting/invoices' as const
const F2_ENABLED_ROUTE_PREFIX = '/vertical/aifina' as const
const F2_ENABLED_PLACEMENT_ID = 'aifina_main_nav' as const
const F2_ALLOWED_LOCAL_ACTIONS = Object.freeze(['view', 'open', 'pdf'] as const)
const F2_PERIOD_RE = /^\d{4}-(0[1-9]|1[0-2])$/
const F2_UUIDV7_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/
const F2_FILTER_STORAGE_PREFIX = 'flexcrm.f2.nav_filter.'
const F2_SESSION_LINK_KEYS: ReadonlySet<string> = new Set([
  'token',
  'ticket',
  'assertion',
  'siblingtoken',
  'x-sibling-token',
  'x-axioma-sibling-token',
  'x-flex-sibling-token',
  'session_id',
  'sessionid',
  'sid',
  'jti',
  'returnto',
  'returnurl',
  'redirect',
  'next',
])
const F2_FORBIDDEN_ACTION_KEYS: ReadonlySet<string> = new Set([
  'action',
  'op',
  'command',
  'commands',
  'confirminvoice',
  'edit',
  'mutation',
  'mutations',
  'patch',
  'draft',
  'manualmemo',
  'ledger.manual_memo',
])

const ready = computed(
  () =>
    !!shell.bootstrap &&
    !!session.identity &&
    !session.protectedViewHidden &&
    !session.cleanupPoisoned &&
    !session.isAccessExpired &&
    shell.bootstrap.tenant.account_id === session.activeAccountId &&
    shell.bootstrap.context.company_id === session.activeCompanyId &&
    shell.bootstrap.context.active_role_id === session.activeRoleId &&
    shell.bootstrap.context.role_epoch === session.sessionEpoch,
)

const f2IsCurrentRoute = computed(() => {
  const normalized = route.path.replace(/\/+$/, '') || '/'
  return (
    normalized === F2_ENABLED_ROUTE_PREFIX ||
    normalized.startsWith(`${F2_ENABLED_ROUTE_PREFIX}/`)
  )
})

const f2MatchedSidebarGrants = computed(() => {
  if (!ready.value || !shell.bootstrap) return []
  return flattenSidebarItems(shell.bootstrap.navigation.sidebar).filter(
    (item) => item.id === F2_ENABLED_PLACEMENT_ID || item.route === F2_ENABLED_ROUTE_PREFIX,
  )
})

const f2PermissionsVersion = computed(() => {
  if (session.policyEpoch !== null) return `p${session.policyEpoch}`
  const roleEpoch = shell.bootstrap?.context.role_epoch
  if (typeof roleEpoch === 'number') return `r${roleEpoch}`
  return 'unknown'
})

const f2SafeBackPath = computed(() => {
  const rawDeal = typeof route.query.deal === 'string' ? route.query.deal : null
  if (rawDeal && F2_UUIDV7_RE.test(rawDeal)) return `/sales/deals/${rawDeal}`
  const fallback = shell.bootstrap?.navigation.default_route
  if (fallback && !fallback.startsWith(F2_ENABLED_ROUTE_PREFIX)) return fallback
  return '/sales/deals'
})

const f2FilterStorageKey = computed(() => {
  if (!session.activeAccountId || !session.activeCompanyId || !session.activeRoleId) return null
  return `${F2_FILTER_STORAGE_PREFIX}${encodeURIComponent(
    JSON.stringify([
      session.activeAccountId,
      session.activeCompanyId,
      session.activeRoleId,
      session.identity?.id ?? null,
    ]),
  )}`
})

function syncActiveTheme(): void {
  if (typeof document === 'undefined') return
  activeTheme.value = document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light'
}

function abortF2InFlight(): void {
  if (f2AbortController) {
    f2AbortController.abort()
    f2AbortController = null
  }
}

function ensureF2AbortController(): AbortController {
  if (!f2AbortController || f2AbortController.signal.aborted) {
    f2AbortController = new AbortController()
  }
  return f2AbortController
}

function saveF2AllowedFilter(filter: { period: string | null; direction: 'outgoing' }): boolean {
  const key = f2FilterStorageKey.value
  if (!key || typeof window === 'undefined') return false
  if (filter.period !== null && !F2_PERIOD_RE.test(filter.period)) return false
  if (filter.direction !== 'outgoing') return false
  try {
    window.sessionStorage.setItem(
      key,
      JSON.stringify({ period: filter.period, direction: 'outgoing', catalogVersion: F2_NAV_CATALOG_VERSION }),
    )
    return true
  } catch {
    return false
  }
}

function restoreF2AllowedFilter(): { period: string | null; direction: 'outgoing' } | null {
  const key = f2FilterStorageKey.value
  if (!key || !ready.value || typeof window === 'undefined') return null
  try {
    const raw = window.sessionStorage.getItem(key)
    if (!raw) return null
    const parsed = JSON.parse(raw) as Record<string, unknown>
    if (parsed.catalogVersion !== F2_NAV_CATALOG_VERSION || parsed.direction !== 'outgoing') return null
    const period = parsed.period === null ? null : typeof parsed.period === 'string' && F2_PERIOD_RE.test(parsed.period) ? parsed.period : undefined
    if (period === undefined) return null
    return { period, direction: 'outgoing' }
  } catch {
    return null
  }
}

function inspectF2RouteQuery(): {
  rejectionCode: string | null
  hasForbiddenKeys: boolean
  period: string | null
  direction: 'outgoing'
} {
  let rejectionCode: string | null = null
  let hasForbiddenKeys = false
  for (const key of Object.keys(route.query)) {
    const lower = key.toLowerCase()
    if (F2_SESSION_LINK_KEYS.has(lower)) {
      hasForbiddenKeys = true
      rejectionCode = 'f2.nav.external_session_link_forbidden'
    } else if (F2_FORBIDDEN_ACTION_KEYS.has(lower)) {
      hasForbiddenKeys = true
      rejectionCode = rejectionCode ?? 'f2.nav.action_forbidden'
    }
  }
  const rawSection = route.query.section
  if (typeof rawSection === 'string' && rawSection !== 'primary_docs') {
    rejectionCode = rejectionCode ?? 'f2.nav.pair_not_enabled'
  }
  const rawDirection = route.query.direction
  if (typeof rawDirection === 'string' && rawDirection !== 'outgoing') {
    rejectionCode = rejectionCode ?? 'f2.nav.pair_not_enabled'
  }
  const rawPeriod = typeof route.query.period === 'string' ? route.query.period : null
  const period = rawPeriod && F2_PERIOD_RE.test(rawPeriod) ? rawPeriod : null
  if (rawPeriod && !period) {
    rejectionCode = rejectionCode ?? 'f2.nav.pair_not_enabled'
  }
  return { rejectionCode, hasForbiddenKeys, period, direction: 'outgoing' }
}

const f2QueryAudit = computed(() =>
  f2IsCurrentRoute.value
    ? inspectF2RouteQuery()
    : { rejectionCode: null, hasForbiddenKeys: false, period: null, direction: 'outgoing' as const },
)

const f2ActiveRejection = computed(() => {
  if (!f2IsCurrentRoute.value) return null
  if (f2QueryAudit.value.rejectionCode) return f2QueryAudit.value.rejectionCode
  if (f2RejectedPath.value === route.path && f2RejectionCode.value) return f2RejectionCode.value
  return null
})

const f2NavState = computed<'authorized' | 'denied' | 'hidden' | 'none'>(() => {
  if (!f2IsCurrentRoute.value) return 'none'
  if (session.protectedViewHidden || session.isAccessExpired) return 'hidden'
  if (!ready.value) return 'hidden'
  if (f2ActiveRejection.value) return 'denied'
  if (f2MatchedSidebarGrants.value.length !== 1) return 'denied'
  return 'authorized'
})

const f2NavContext = computed(() => {
  const authorized = f2NavState.value === 'authorized'
  const activePeriod = authorized ? (f2QueryAudit.value.period ?? restoreF2AllowedFilter()?.period ?? null) : null
  return Object.freeze({
    catalogVersion: F2_NAV_CATALOG_VERSION,
    historyOwner: F2_HISTORY_OWNER,
    state: f2NavState.value,
    routeKey: authorized ? ('primary_docs' as const) : null,
    period: activePeriod,
    direction: authorized ? ('outgoing' as const) : null,
    theme: activeTheme.value,
    allowedLocalActions: authorized ? F2_ALLOWED_LOCAL_ACTIONS : ([] as readonly string[]),
    permissionsVersion: f2PermissionsVersion.value,
    backPath: f2SafeBackPath.value,
    standaloneEntryPath: F2_STANDALONE_ENTRY_PATH,
    errorCode:
      f2NavState.value === 'denied'
        ? (f2ActiveRejection.value ?? 'f2.nav.pair_not_enabled')
        : f2NavState.value === 'hidden'
          ? 'f2.nav.role_epoch_changed'
          : null,
    effectsCount: 0 as const,
    get signal(): AbortSignal | null {
      return f2AbortController?.signal ?? null
    },
    saveAllowedFilter: saveF2AllowedFilter,
    restoreAllowedFilter: restoreF2AllowedFilter,
  })
})

provide('flexcrm:f2-nav-context', f2NavContext)

function focusF2BackButton(): void {
  void nextTick().then(() => {
    const backBtn = f2ReturnBackRef.value as (HTMLElement | { $el?: unknown } | null)
    const targetEl = backBtn instanceof HTMLElement
      ? backBtn
      : backBtn?.$el instanceof HTMLElement
        ? backBtn.$el
        : workspaceRef.value?.querySelector<HTMLElement>('[data-testid="f2-nav-back-btn"]') ?? null
    targetEl?.focus({ preventScroll: true })
  })
}

watch(
  () => [f2IsCurrentRoute.value, route.fullPath, f2NavState.value] as const,
  ([isF2, , state], prev) => {
    const wasF2 = prev?.[0] ?? false
    if (!isF2) {
      if (wasF2) abortF2InFlight()
      f2RejectionCode.value = null
      f2RejectedPath.value = null
      return
    }
    if (f2QueryAudit.value.hasForbiddenKeys && f2QueryAudit.value.rejectionCode) {
      abortF2InFlight()
      f2RejectionCode.value = f2QueryAudit.value.rejectionCode
      f2RejectedPath.value = route.path
      const cleanQuery: Record<string, string | null | (string | null)[]> = {}
      for (const [key, val] of Object.entries(route.query)) {
        const lower = key.toLowerCase()
        if (F2_SESSION_LINK_KEYS.has(lower) || F2_FORBIDDEN_ACTION_KEYS.has(lower)) continue
        cleanQuery[key] = val as string | null | (string | null)[]
      }
      void router.replace({ path: route.path, query: cleanQuery, hash: route.hash })
      focusF2BackButton()
      return
    }
    if (state === 'authorized') {
      ensureF2AbortController()
      if (f2QueryAudit.value.period) {
        saveF2AllowedFilter({ period: f2QueryAudit.value.period, direction: 'outgoing' })
      }
    } else {
      abortF2InFlight()
      if (state === 'denied' && prev?.[2] !== 'denied') {
        focusF2BackButton()
      }
    }
  },
  { flush: 'sync', immediate: true },
)

watch(
  () => route.path,
  (nextPath, prevPath) => {
    if (nextPath !== prevPath) {
      f2RejectionCode.value = null
      f2RejectedPath.value = null
    }
  },
  { flush: 'sync' },
)

function handleF2BackFromRefusal(): void {
  f2RejectionCode.value = null
  f2RejectedPath.value = null
  void router.push(f2SafeBackPath.value)
}

// --- C70c: Pre-seat CRM installation diagnostics (installation.diagnostics.v1, Z310) ---
const installDiagPort = inject(INSTALLATION_DIAGNOSTICS_PORT_KEY, null)
const rawInstallDiagAccess = inject(INSTALLATION_DIAGNOSTICS_ACCESS_KEY, null)
const installDiagAccess = computed<InstallationDiagnosticsAccessContext | null>(() => {
  if (!rawInstallDiagAccess) return null
  return isRef(rawInstallDiagAccess) ? rawInstallDiagAccess.value : rawInstallDiagAccess
})

let installDiagAbort: AbortController | null = null
let installDiagSeq = 0
let installDiagWorkspaceAbort: AbortController | null = null
let installDiagWorkspaceSeq = 0

const installDiagPhase = shallowRef<'idle' | 'loading' | 'ready' | 'problem' | 'unavailable'>('idle')
const installDiagData = shallowRef<InstallDiagSuccessResponse | null>(null)
const installDiagProblem = shallowRef<InstallDiagProblemResponse | null>(null)
const installDiagQueryRejection = shallowRef<InstallDiagProblemResponse | null>(null)
const installDiagWorkspaceState = shallowRef<'none' | 'checking' | 'authorized' | 'denied' | 'unavailable'>('none')
const installDiagWorkspaceProblem = shallowRef<InstallDiagProblemResponse | null>(null)
const installDiagBackRef = ref<HTMLElement | null>(null)
const installDiagOpenRef = ref<HTMLElement | null>(null)

const installDiagIsRoute = computed(() => {
  const normalized = route.path.replace(/\/+$/, '') || '/'
  return normalized === INSTALL_DIAG_ROUTE_PATH
})

const installDiagIsWorkspaceTarget = computed(() => {
  const normalized = route.path.replace(/\/+$/, '') || '/'
  if (
    INSTALL_DIAG_WORKSPACE_ROUTE_PREFIXES.some(
      (prefix) => normalized === prefix || normalized.startsWith(`${prefix}/`),
    )
  ) {
    return true
  }
  const placement = route.query.placement
  return typeof placement === 'string' && placement === INSTALL_DIAG_WORKSPACE_PLACEMENT
})

const installDiagHasRoleAndCapability = computed(() => {
  const access = installDiagAccess.value
  if (!ready.value || !access) return false
  return (
    access.roles.includes(INSTALL_DIAG_REQUIRED_ROLE) &&
    access.capabilities.includes(INSTALL_DIAG_REQUIRED_CAPABILITY)
  )
})

const installDiagHasAppSeat = computed(() => {
  const access = installDiagAccess.value
  if (!ready.value || !access) return false
  return access.assignedAppSlots.includes(INSTALL_DIAG_APP_SLOT)
})

const installDiagOwnerContact = computed(() => {
  const raw = installDiagAccess.value?.ownerContact
  return typeof raw === 'string' && raw.trim() !== '' ? raw.trim() : INSTALL_DIAG_DEFAULT_OWNER_CONTACT
})

const installDiagPermissionsVersion = computed(() => {
  if (session.policyEpoch !== null) return `rv_${session.policyEpoch}`
  const roleEpoch = shell.bootstrap?.context.role_epoch
  if (typeof roleEpoch === 'number') return `p${roleEpoch}`
  return 'unknown'
})

const installDiagPolicyEpoch = computed(() => {
  if (typeof session.policyEpoch === 'number' && session.policyEpoch >= 1) return session.policyEpoch
  const roleEpoch = shell.bootstrap?.context.role_epoch
  if (typeof roleEpoch === 'number' && roleEpoch >= 1) return roleEpoch
  return 1
})

const installDiagScopeKey = computed(() => {
  if (!ready.value || !session.activeAccountId || !session.activeCompanyId || !session.activeRoleId) {
    return null
  }
  return JSON.stringify([
    session.activeAccountId,
    session.activeCompanyId,
    session.activeRoleId,
    session.identity?.id ?? null,
    installDiagPolicyEpoch.value,
  ])
})

const installDiagPersisted = computed<PersistedInstallDiagState | null>(() => {
  const key = installDiagScopeKey.value
  if (!key) return null
  return persistedInstallDiagByScope.get(key) ?? null
})

function saveInstallDiagPersisted(patch: Partial<PersistedInstallDiagState>): void {
  const key = installDiagScopeKey.value
  if (!key) return
  const prev = persistedInstallDiagByScope.get(key) ?? {
    lastOverallStatus: null,
    lastRecoveryAction: null,
    lastErrorCode: null,
    lastOwnerContact: null,
    pendingOutcome: false,
    focusReturnTestId: null,
  }
  persistedInstallDiagByScope.set(key, { ...prev, ...patch })
}

function clearInstallDiagLiveState(abortInFlight = true): void {
  if (abortInFlight && installDiagAbort) {
    installDiagAbort.abort()
    installDiagAbort = null
  }
  if (abortInFlight && installDiagWorkspaceAbort) {
    installDiagWorkspaceAbort.abort()
    installDiagWorkspaceAbort = null
  }
  installDiagSeq++
  installDiagWorkspaceSeq++
  installDiagPhase.value = 'idle'
  installDiagData.value = null
  installDiagProblem.value = null
  installDiagQueryRejection.value = null
  installDiagWorkspaceState.value = 'none'
  installDiagWorkspaceProblem.value = null
}

function makeInstallDiagProblem(input: {
  status: InstallDiagProblemResponse['status']
  code: InstallDiagProblemResponse['code']
  detail: string
  returnParent?: string
  ownerContact?: string | null
  recoveryAction?: InstallDiagRecoveryAction
}): InstallDiagProblemResponse {
  return {
    contractVersion: INSTALL_DIAG_CONTRACT_VERSION,
    kind: 'problem',
    status: input.status,
    code: input.code,
    detail: input.detail,
    permissionsVersion: installDiagPermissionsVersion.value,
    policyEpoch: installDiagPolicyEpoch.value,
    returnParent: input.returnParent ?? INSTALL_DIAG_ADMIN_RETURN_PARENT,
    ownerContact: input.ownerContact ?? installDiagOwnerContact.value,
    recoveryAction: input.recoveryAction ?? 'contact_owner',
    workspaceRequiresAppSeat: true,
    containsFinancialData: false,
    effectsCount: 0,
  }
}

function focusInstallDiagElement(testId: string): void {
  void nextTick().then(() => {
    const raw: unknown =
      testId === 'install-diag-back-btn'
        ? installDiagBackRef.value
        : testId === 'install-diag-open-btn'
          ? installDiagOpenRef.value
          : null
    let el: HTMLElement | null = null
    if (raw instanceof HTMLElement) {
      el = raw
    } else if (typeof raw === 'object' && raw !== null && '$el' in raw && (raw as { $el: unknown }).$el instanceof HTMLElement) {
      el = (raw as { $el: HTMLElement }).$el
    } else {
      el = document.querySelector<HTMLElement>(`[data-testid="${testId}"]`)
    }
    el?.focus({ preventScroll: true })
  })
}

function auditInstallDiagQuery(): {
  problem: InstallDiagProblemResponse | null
  cleanQuery: Record<string, string | null | (string | null)[]> | null
} {
  let problem: InstallDiagProblemResponse | null = null
  let needsClean = false
  const cleanQuery: Record<string, string | null | (string | null)[]> = {}

  for (const [rawKey, rawVal] of Object.entries(route.query)) {
    const lower = rawKey.toLowerCase()
    const valStr = typeof rawVal === 'string' ? rawVal.trim() : ''
    if (F2_SESSION_LINK_KEYS.has(lower)) {
      needsClean = true
      problem = problem ?? makeInstallDiagProblem({
        status: 403,
        code: 'installation.diagnostics.access_denied',
        detail: 'Session or redirect parameters are forbidden on installation diagnostics.',
        returnParent: installDiagHasRoleAndCapability.value
          ? INSTALL_DIAG_ADMIN_RETURN_PARENT
          : INSTALL_DIAG_EMPLOYEE_RETURN_PARENT,
      })
      continue
    }
    if (F2_FORBIDDEN_ACTION_KEYS.has(lower) || lower === 'targetorgid' || lower === 'orgid' || lower === 'org_id') {
      needsClean = true
      problem = problem ?? makeInstallDiagProblem({
        status: 403,
        code: 'installation.diagnostics.access_denied',
        detail: 'Pre-seat installation diagnostics is read-only and forbids rebinding or mutations.',
        returnParent: INSTALL_DIAG_ADMIN_RETURN_PARENT,
      })
      continue
    }
    if (lower === 'operation' || lower === 'op') {
      const normalizedOp = valStr.toLowerCase()
      if (normalizedOp && normalizedOp !== INSTALL_DIAG_ALLOWED_OPERATION) {
        needsClean = true
        const isPaymentOp = INSTALL_DIAG_FORBIDDEN_PAYMENT_OPS.has(normalizedOp)
        problem = problem ?? makeInstallDiagProblem({
          status: 403,
          code: isPaymentOp
            ? 'installation.diagnostics.payment_status_forbidden'
            : 'installation.diagnostics.access_denied',
          detail: isPaymentOp
            ? 'Payment status and financial queries are forbidden in pre-seat installation diagnostics.'
            : 'Unsupported or mutating operation rejected on installation diagnostics.',
          returnParent: INSTALL_DIAG_ADMIN_RETURN_PARENT,
          recoveryAction: isPaymentOp ? 'assign_seat_and_retry_workspace' : 'contact_owner',
        })
        continue
      }
    }
    if ((lower === 'companyid' || lower === 'company_id') && valStr !== '') {
      if (valStr !== session.activeCompanyId) {
        needsClean = true
        problem = problem ?? makeInstallDiagProblem({
          status: 403,
          code: 'installation.diagnostics.access_denied',
          detail: 'Foreign company diagnostics access is forbidden.',
          returnParent: INSTALL_DIAG_ADMIN_RETURN_PARENT,
        })
        continue
      }
    }
    cleanQuery[rawKey] = rawVal as string | null | (string | null)[]
  }

  return { problem, cleanQuery: needsClean ? cleanQuery : null }
}

function validateInstallDiagResponse(raw: unknown): InstallDiagResponse {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) {
    return makeInstallDiagProblem({
      status: 404,
      code: 'installation.diagnostics.operation_unsupported',
      detail: 'Installation diagnostics response is missing or malformed; contact installation owner.',
      recoveryAction: 'contact_owner',
    })
  }
  const obj = raw as Record<string, unknown>
  if (obj.kind === 'problem') {
    const status = [403, 404, 409, 422, 503].includes(Number(obj.status))
      ? (Number(obj.status) as InstallDiagProblemResponse['status'])
      : 403
    const allowedCodes = new Set<InstallDiagProblemResponse['code']>([
      'installation.diagnostics.access_denied',
      'installation.diagnostics.workspace_seat_required',
      'installation.diagnostics.payment_status_forbidden',
      'installation.diagnostics.financial_data_forbidden',
      'installation.diagnostics.pair_ambiguous',
      'installation.diagnostics.pair_missing',
      'installation.diagnostics.operation_unsupported',
      'installation.diagnostics.owner_decision_required',
    ])
    const code = allowedCodes.has(obj.code as InstallDiagProblemResponse['code'])
      ? (obj.code as InstallDiagProblemResponse['code'])
      : 'installation.diagnostics.access_denied'
    return makeInstallDiagProblem({
      status,
      code,
      detail: typeof obj.detail === 'string' && obj.detail.trim() !== ''
        ? obj.detail.trim()
        : 'Diagnostics request refused.',
      returnParent: sanitizeInstallDiagReturnParent(
        obj.returnParent,
        installDiagHasRoleAndCapability.value
          ? INSTALL_DIAG_ADMIN_RETURN_PARENT
          : INSTALL_DIAG_EMPLOYEE_RETURN_PARENT,
      ),
      ownerContact: typeof obj.ownerContact === 'string' && obj.ownerContact.trim() !== ''
        ? obj.ownerContact.trim()
        : installDiagOwnerContact.value,
      recoveryAction: typeof obj.recoveryAction === 'string'
        ? (obj.recoveryAction as InstallDiagRecoveryAction)
        : 'contact_owner',
    })
  }

  const forbiddenKey = findInstallDiagForbiddenKey(obj)
  if (forbiddenKey !== null) {
    return makeInstallDiagProblem({
      status: 403,
      code: 'installation.diagnostics.financial_data_forbidden',
      detail: `Forbidden financial or credential field "${forbiddenKey}" rejected.`,
      returnParent: INSTALL_DIAG_ADMIN_RETURN_PARENT,
      recoveryAction: 'contact_owner',
    })
  }

  if (
    obj.kind !== 'installation_diagnostics' ||
    obj.contractVersion !== INSTALL_DIAG_CONTRACT_VERSION ||
    obj.requiresAppSeat !== false ||
    obj.workspaceRequiresAppSeat !== true ||
    obj.containsFinancialData !== false ||
    obj.grantsWorkspaceAccess !== false ||
    obj.grantsTransferRights !== false ||
    obj.allowsRebind !== false ||
    obj.effectsCount !== 0
  ) {
    return makeInstallDiagProblem({
      status: 404,
      code: 'installation.diagnostics.operation_unsupported',
      detail: 'Installation diagnostics contract invariants violated; contact installation owner.',
      recoveryAction: 'contact_owner',
    })
  }

  const inst = obj.installation as Record<string, unknown> | undefined
  if (
    !inst ||
    typeof inst.manifestSchemaVersion !== 'string' ||
    inst.manifestSchemaVersion.trim() === '' ||
    typeof inst.adapterVersion !== 'string' ||
    inst.adapterVersion.trim() === ''
  ) {
    return makeInstallDiagProblem({
      status: 404,
      code: 'installation.diagnostics.operation_unsupported',
      detail: 'Manifest or adapter version missing; contact installation owner.',
      recoveryAction: 'contact_owner',
    })
  }

  if (inst.manifestSchemaVersion !== INSTALL_DIAG_SUPPORTED_MANIFEST_VERSION) {
    return makeInstallDiagProblem({
      status: 404,
      code: 'installation.diagnostics.operation_unsupported',
      detail: 'Unsupported legacy manifest profile; contact installation owner.',
      recoveryAction: 'contact_owner',
    })
  }

  return obj as unknown as InstallDiagSuccessResponse
}

async function runInstallationDiagnostics(options?: { clearQueryRejection?: boolean }): Promise<void> {
  if (!ready.value || !installDiagIsRoute.value) return
  if (options?.clearQueryRejection) {
    installDiagQueryRejection.value = null
  }
  if (installDiagAbort) {
    installDiagAbort.abort()
    installDiagAbort = null
  }
  const seq = ++installDiagSeq
  const scopeAtStart = installDiagScopeKey.value
  const access = installDiagAccess.value

  const audit = auditInstallDiagQuery()
  if (audit.cleanQuery) {
    if (audit.problem) {
      installDiagQueryRejection.value = audit.problem
    }
    void router.replace({ path: route.path, query: audit.cleanQuery, hash: route.hash })
  }

  const activeQueryProblem = audit.problem ?? installDiagQueryRejection.value
  if (activeQueryProblem) {
    installDiagData.value = null
    installDiagProblem.value = activeQueryProblem
    installDiagPhase.value = 'problem'
    saveInstallDiagPersisted({
      lastErrorCode: activeQueryProblem.code,
      lastOwnerContact: activeQueryProblem.ownerContact,
      lastRecoveryAction: activeQueryProblem.recoveryAction,
      focusReturnTestId: 'install-diag-back-btn',
    })
    focusInstallDiagElement('install-diag-back-btn')
    return
  }

  // Legacy profile or absent version fails closed with owner contact before calling adapter.
  if (
    access &&
    (access.diagnosticsOperationPresent === false ||
      (access.manifestSchemaVersion !== undefined &&
        (access.manifestSchemaVersion === null ||
          access.manifestSchemaVersion.trim() !== INSTALL_DIAG_SUPPORTED_MANIFEST_VERSION)) ||
      (access.adapterVersion !== undefined &&
        (access.adapterVersion === null || access.adapterVersion.trim() === '')))
  ) {
    const legacyProblem = makeInstallDiagProblem({
      status: 404,
      code: 'installation.diagnostics.operation_unsupported',
      detail: 'Pre-seat diagnostics operation or manifest version is absent; contact installation owner.',
      returnParent: INSTALL_DIAG_ADMIN_RETURN_PARENT,
      recoveryAction: 'contact_owner',
    })
    installDiagData.value = null
    installDiagProblem.value = legacyProblem
    installDiagPhase.value = 'problem'
    saveInstallDiagPersisted({
      lastErrorCode: legacyProblem.code,
      lastOwnerContact: legacyProblem.ownerContact,
      lastRecoveryAction: legacyProblem.recoveryAction,
      focusReturnTestId: 'install-diag-back-btn',
    })
    focusInstallDiagElement('install-diag-back-btn')
    return
  }

  if (!installDiagHasRoleAndCapability.value) {
    const denied = makeInstallDiagProblem({
      status: 403,
      code: 'installation.diagnostics.access_denied',
      detail: 'CRM installation diagnostics requires crm.installation_admin and crm.installations.diagnose.',
      returnParent: INSTALL_DIAG_EMPLOYEE_RETURN_PARENT,
      recoveryAction: 'contact_owner',
    })
    installDiagData.value = null
    installDiagProblem.value = denied
    installDiagPhase.value = 'problem'
    saveInstallDiagPersisted({
      lastErrorCode: denied.code,
      lastOwnerContact: denied.ownerContact,
      lastRecoveryAction: denied.recoveryAction,
      focusReturnTestId: 'install-diag-back-btn',
    })
    focusInstallDiagElement('install-diag-back-btn')
    return
  }

  if (!installDiagPort) {
    const absent = makeInstallDiagProblem({
      status: 404,
      code: 'installation.diagnostics.operation_unsupported',
      detail: 'Installation diagnostics endpoint is not configured; contact installation owner.',
      returnParent: INSTALL_DIAG_ADMIN_RETURN_PARENT,
      recoveryAction: 'contact_owner',
    })
    installDiagData.value = null
    installDiagProblem.value = absent
    installDiagPhase.value = 'problem'
    saveInstallDiagPersisted({
      lastErrorCode: absent.code,
      lastOwnerContact: absent.ownerContact,
      lastRecoveryAction: absent.recoveryAction,
      focusReturnTestId: 'install-diag-back-btn',
    })
    focusInstallDiagElement('install-diag-back-btn')
    return
  }

  const controller = new AbortController()
  installDiagAbort = controller
  installDiagData.value = null
  installDiagProblem.value = null
  installDiagPhase.value = 'loading'
  saveInstallDiagPersisted({ pendingOutcome: true })

  try {
    const raw = await installDiagPort.diagnose({
      companyId: session.activeCompanyId ?? '',
      policyEpoch: installDiagPolicyEpoch.value,
      permissionsVersion: installDiagPermissionsVersion.value,
      operation: INSTALL_DIAG_ALLOWED_OPERATION,
      signal: controller.signal,
    })
    if (
      seq !== installDiagSeq ||
      controller.signal.aborted ||
      !ready.value ||
      !installDiagIsRoute.value ||
      installDiagScopeKey.value !== scopeAtStart
    ) {
      return
    }
    const validated = validateInstallDiagResponse(raw)
    if (validated.kind === 'problem') {
      installDiagData.value = null
      installDiagProblem.value = validated
      installDiagPhase.value = validated.status === 503 ? 'unavailable' : 'problem'
      saveInstallDiagPersisted({
        lastErrorCode: validated.code,
        lastOwnerContact: validated.ownerContact,
        lastRecoveryAction: validated.recoveryAction,
        pendingOutcome: validated.status === 503,
        focusReturnTestId: 'install-diag-back-btn',
      })
      focusInstallDiagElement('install-diag-back-btn')
      return
    }
    installDiagData.value = validated
    installDiagProblem.value = null
    installDiagPhase.value = 'ready'
    saveInstallDiagPersisted({
      lastOverallStatus: validated.overallStatus,
      lastRecoveryAction: validated.recoveryAction,
      lastErrorCode: null,
      lastOwnerContact: validated.ownerDecision.ownerContact ?? installDiagOwnerContact.value,
      pendingOutcome: false,
      focusReturnTestId: 'install-diag-open-btn',
    })
  } catch {
    if (
      seq !== installDiagSeq ||
      controller.signal.aborted ||
      !ready.value ||
      !installDiagIsRoute.value ||
      installDiagScopeKey.value !== scopeAtStart
    ) {
      return
    }
    installDiagData.value = null
    installDiagProblem.value = makeInstallDiagProblem({
      status: 503,
      code: 'installation.diagnostics.owner_decision_required',
      detail: 'Installation diagnostics service is temporarily unavailable; contact installation owner.',
      returnParent: INSTALL_DIAG_ADMIN_RETURN_PARENT,
      recoveryAction: 'contact_owner',
    })
    installDiagPhase.value = 'unavailable'
    saveInstallDiagPersisted({
      lastErrorCode: 'installation.diagnostics.owner_decision_required',
      lastOwnerContact: installDiagOwnerContact.value,
      lastRecoveryAction: 'contact_owner',
      pendingOutcome: true,
      focusReturnTestId: 'install-diag-back-btn',
    })
    focusInstallDiagElement('install-diag-back-btn')
  } finally {
    if (installDiagAbort === controller) installDiagAbort = null
  }
}

async function runInstallDiagWorkspaceEntryCheck(): Promise<void> {
  if (!ready.value || !installDiagIsWorkspaceTarget.value) {
    installDiagWorkspaceState.value = 'none'
    installDiagWorkspaceProblem.value = null
    return
  }
  if (installDiagWorkspaceAbort) {
    installDiagWorkspaceAbort.abort()
    installDiagWorkspaceAbort = null
  }
  const seq = ++installDiagWorkspaceSeq
  const scopeAtStart = installDiagScopeKey.value

  // Zero owner bypass: every version requires a personal app:accounting seat before opening the workspace panel.
  if (!installDiagHasAppSeat.value) {
    installDiagWorkspaceProblem.value = makeInstallDiagProblem({
      status: 403,
      code: 'installation.diagnostics.workspace_seat_required',
      detail: 'Workspace panel requires a personal app:accounting seat in every version (zero owner bypass).',
      returnParent: INSTALL_DIAG_ADMIN_RETURN_PARENT,
      recoveryAction: 'assign_seat_and_retry_workspace',
    })
    installDiagWorkspaceState.value = 'denied'
    saveInstallDiagPersisted({
      lastErrorCode: 'installation.diagnostics.workspace_seat_required',
      lastOwnerContact: installDiagOwnerContact.value,
      lastRecoveryAction: 'assign_seat_and_retry_workspace',
      focusReturnTestId: 'install-diag-back-btn',
    })
    focusInstallDiagElement('install-diag-back-btn')
    return
  }

  // Always perform a fresh server-side check when entering via the standard route (never reuse pre-seat diagnostics).
  if (!installDiagPort) {
    installDiagWorkspaceProblem.value = makeInstallDiagProblem({
      status: 404,
      code: 'installation.diagnostics.operation_unsupported',
      detail: 'Workspace admission verifier is unavailable; contact installation owner.',
      returnParent: INSTALL_DIAG_ADMIN_RETURN_PARENT,
      recoveryAction: 'contact_owner',
    })
    installDiagWorkspaceState.value = 'denied'
    focusInstallDiagElement('install-diag-back-btn')
    return
  }

  const controller = new AbortController()
  installDiagWorkspaceAbort = controller
  installDiagWorkspaceProblem.value = null
  installDiagWorkspaceState.value = 'checking'

  try {
    const result = await installDiagPort.checkWorkspaceEntry({
      companyId: session.activeCompanyId ?? '',
      policyEpoch: installDiagPolicyEpoch.value,
      permissionsVersion: installDiagPermissionsVersion.value,
      operation: 'enter_workspace_panel',
      signal: controller.signal,
    })
    if (
      seq !== installDiagWorkspaceSeq ||
      controller.signal.aborted ||
      !ready.value ||
      !installDiagIsWorkspaceTarget.value ||
      installDiagScopeKey.value !== scopeAtStart
    ) {
      return
    }
    if (result.authorized === true && result.effectsCount === 0) {
      installDiagWorkspaceProblem.value = null
      installDiagWorkspaceState.value = 'authorized'
      return
    }
    const status: InstallDiagProblemResponse['status'] = [403, 404, 409, 422, 503].includes(
      Number(result.status),
    )
      ? (Number(result.status) as InstallDiagProblemResponse['status'])
      : 403
    const allowedCodes = new Set<InstallDiagProblemResponse['code']>([
      'installation.diagnostics.access_denied',
      'installation.diagnostics.workspace_seat_required',
      'installation.diagnostics.payment_status_forbidden',
      'installation.diagnostics.financial_data_forbidden',
      'installation.diagnostics.pair_ambiguous',
      'installation.diagnostics.pair_missing',
      'installation.diagnostics.operation_unsupported',
      'installation.diagnostics.owner_decision_required',
    ])
    const code = allowedCodes.has(result.code as InstallDiagProblemResponse['code'])
      ? (result.code as InstallDiagProblemResponse['code'])
      : 'installation.diagnostics.access_denied'
    installDiagWorkspaceProblem.value = makeInstallDiagProblem({
      status,
      code,
      detail: result.detail?.trim() || 'Workspace panel admission refused.',
      returnParent: sanitizeInstallDiagReturnParent(result.returnParent, INSTALL_DIAG_ADMIN_RETURN_PARENT),
      ownerContact: result.ownerContact ?? installDiagOwnerContact.value,
      recoveryAction: result.recoveryAction,
    })
    installDiagWorkspaceState.value = status === 503 ? 'unavailable' : 'denied'
    saveInstallDiagPersisted({
      lastErrorCode: code,
      lastOwnerContact: installDiagWorkspaceProblem.value.ownerContact,
      lastRecoveryAction: result.recoveryAction,
      focusReturnTestId: 'install-diag-back-btn',
    })
    focusInstallDiagElement('install-diag-back-btn')
  } catch {
    if (
      seq !== installDiagWorkspaceSeq ||
      controller.signal.aborted ||
      !ready.value ||
      !installDiagIsWorkspaceTarget.value ||
      installDiagScopeKey.value !== scopeAtStart
    ) {
      return
    }
    installDiagWorkspaceProblem.value = makeInstallDiagProblem({
      status: 503,
      code: 'installation.diagnostics.owner_decision_required',
      detail: 'Workspace admission service is unavailable; retry after recovery.',
      returnParent: INSTALL_DIAG_ADMIN_RETURN_PARENT,
      recoveryAction: 'contact_owner',
    })
    installDiagWorkspaceState.value = 'unavailable'
    saveInstallDiagPersisted({
      lastErrorCode: 'installation.diagnostics.owner_decision_required',
      lastOwnerContact: installDiagOwnerContact.value,
      lastRecoveryAction: 'contact_owner',
      pendingOutcome: true,
      focusReturnTestId: 'install-diag-back-btn',
    })
    focusInstallDiagElement('install-diag-back-btn')
  } finally {
    if (installDiagWorkspaceAbort === controller) installDiagWorkspaceAbort = null
  }
}

function handleOpenInstallDiagnostics(): void {
  installDiagQueryRejection.value = null
  void router.push(INSTALL_DIAG_ROUTE_PATH)
}

function handleInstallDiagBack(target?: string): void {
  installDiagQueryRejection.value = null
  const safeTarget = sanitizeInstallDiagReturnParent(
    target,
    installDiagHasRoleAndCapability.value
      ? INSTALL_DIAG_ADMIN_RETURN_PARENT
      : INSTALL_DIAG_EMPLOYEE_RETURN_PARENT,
  )
  void router.push(safeTarget)
}

function handleInstallDiagRefresh(): void {
  void runInstallationDiagnostics({ clearQueryRejection: true })
}

function handleInstallDiagRetryWorkspace(): void {
  // Always re-enter via the standard route so fresh admission verification executes.
  void router.push('/settings/aifina')
}

watch(() => session.protectedViewHidden, (hidden) => {
  if (!hidden) return
  pendingReturnSeq++
  abortF2InFlight()
  clearInstallDiagLiveState(true)
  clearInstallationDiagnosticsState()
  shell.setMobileDrawer(false)
  shell.setGlobalSearchOpen(false)
  if (workspaceRef.value) {
    workspaceRef.value.scrollTop = 0
    workspaceRef.value.scrollLeft = 0
  }
}, { flush: 'sync' })
watch(() => session.cleanupPoisoned, (poisoned) => {
  if (!poisoned) return
  pendingReturnSeq++
  abortF2InFlight()
  clearInstallDiagLiveState(true)
  clearInstallationDiagnosticsState()
  shell.resetShell()
  if (workspaceRef.value) {
    workspaceRef.value.scrollTop = 0
    workspaceRef.value.scrollLeft = 0
  }
  void nextTick().then(() => {
    safeEntryRef.value?.focus({ preventScroll: true })
  })
}, { flush: 'sync' })
watch(
  () =>
    [
      session.queryScope,
      session.mappingVersion,
      session.clientGeneration,
      session.installationId,
      session.assignmentEpoch,
      session.policyEpoch,
      session.aifinaPolicyEpoch,
      session.grantEpoch,
    ] as const,
  ([, nextMapping], [previousScope, prevMapping]) => {
    pendingReturnSeq++
    abortF2InFlight()
    clearInstallDiagLiveState(true)
    void queryClient.cancelQueries({ queryKey: previousScope })
    if (prevMapping !== null && nextMapping !== prevMapping) {
      shell.setMobileDrawer(false)
      shell.setGlobalSearchOpen(false)
      return
    }
    shell.setMobileDrawer(false)
    shell.setGlobalSearchOpen(false)
    if (workspaceRef.value) {
      workspaceRef.value.scrollTop = 0
      workspaceRef.value.scrollLeft = 0
    }
  },
  { flush: 'sync' },
)

watch(
  () => [
    ready.value,
    installDiagIsRoute.value,
    installDiagScopeKey.value,
    route.fullPath,
    installDiagHasRoleAndCapability.value,
  ] as const,
  ([isReady, isDiag], prev) => {
    const scopeChanged = prev !== undefined && prev[2] !== installDiagScopeKey.value
    if (scopeChanged && prev[2]) {
      persistedInstallDiagByScope.delete(prev[2])
    }
    if (!isReady || !isDiag) {
      if (installDiagAbort) {
        installDiagAbort.abort()
        installDiagAbort = null
      }
      installDiagSeq++
      installDiagData.value = null
      installDiagProblem.value = null
      installDiagQueryRejection.value = null
      installDiagPhase.value = 'idle'
      return
    }
    void runInstallationDiagnostics()
  },
  { flush: 'sync', immediate: true },
)

watch(
  () => [
    ready.value,
    installDiagIsWorkspaceTarget.value,
    installDiagScopeKey.value,
    route.fullPath,
    installDiagHasAppSeat.value,
  ] as const,
  ([isReady, isWs]) => {
    if (!isReady || !isWs) {
      if (installDiagWorkspaceAbort) {
        installDiagWorkspaceAbort.abort()
        installDiagWorkspaceAbort = null
      }
      installDiagWorkspaceSeq++
      installDiagWorkspaceState.value = 'none'
      installDiagWorkspaceProblem.value = null
      return
    }
    void runInstallDiagWorkspaceEntryCheck()
  },
  { flush: 'sync', immediate: true },
)
const safeEntryHref = computed(() => session.resumeSafeEntry ?? '/login')
const safeEntryAriaLabel = computed(() => {
  if (session.resumeState === 'checking' || session.resumeState === 'suspended') {
    return 'Проверка доступа к рабочей области'
  }
  return 'Требуется повторная проверка доступа'
})

async function restoreScopedReturnPosition(): Promise<'row' | 'deal' | 'list' | 'none'> {
  if (!ready.value) return 'none'
  const rawReturnTo = route.query.returnTo ?? route.query.returnUrl
  const rawReturnKey = route.query.returnKey
  if (rawReturnTo !== undefined) {
    // Strip external/untrusted returnTo parameters without navigating to them.
    const nextQuery = { ...route.query }
    delete nextQuery.returnTo
    delete nextQuery.returnUrl
    await router.replace({ path: route.path, query: nextQuery, hash: route.hash })
    return 'none'
  }
  const cleanKey = sanitizeReturnKey(rawReturnKey)
  if (!cleanKey) {
    if (rawReturnKey !== undefined) {
      const nextQuery = { ...route.query }
      delete nextQuery.returnKey
      await router.replace({ path: route.path, query: nextQuery, hash: route.hash })
    }
    return 'none'
  }
  const seq = ++pendingReturnSeq
  const expectedEpoch = session.contextEpoch
  const expectedGen = session.clientGeneration
  const expectedAssignment = session.assignmentEpoch
  const ctx = readDealReturnContext(cleanKey, session.f1ScopeDescriptor, expectedEpoch)
  if (!ctx) return 'none'
  await nextTick()
  if (
    seq !== pendingReturnSeq ||
    session.contextEpoch !== expectedEpoch ||
    session.clientGeneration !== expectedGen ||
    session.assignmentEpoch !== expectedAssignment ||
    !ready.value
  ) {
    return 'none'
  }
  if (workspaceRef.value) {
    workspaceRef.value.scrollTop = ctx.scrollTop
    workspaceRef.value.scrollLeft = ctx.scrollLeft
  }
  const root = listRef.value
  if (!root) return 'none'
  const invoiceBtn = root.querySelector<HTMLElement>(
    `[data-f1-invoice-id="${CSS.escape(ctx.invoiceId)}"]`,
  )
  if (invoiceBtn) {
    invoiceBtn.focus({ preventScroll: true })
    return 'row'
  }
  const invoiceList = root.querySelector<HTMLElement>('[data-testid="deal-f1-invoices-list"]')
  if (invoiceList) {
    invoiceList.focus({ preventScroll: true })
    return 'list'
  }
  const dealEl = root.querySelector<HTMLElement>(
    `[data-f1-deal-id="${CSS.escape(ctx.dealUuid)}"]`,
  )
  if (dealEl) {
    dealEl.focus({ preventScroll: true })
    return 'deal'
  }
  root.focus({ preventScroll: true })
  return 'list'
}

let drawerTrigger: HTMLElement | null = null
let drawerNavigating = false

provide('flexcrm:drawer-navigate', handleDrawerNavigate)

async function handleDrawerNavigate(target: string) {
  drawerNavigating = true
  shell.setMobileDrawer(false)
  try {
    if (history.state.__fxMobileDrawer) {
      const { path, query, hash } = router.resolve(target)
      await router.replace({ path, query, hash, state: { __fxMobileDrawer: null } })
    } else {
      await router.push(target)
    }
  } finally {
    // A duplicate or cancelled navigation leaves the drawer entry in place.
    if (history.state.__fxMobileDrawer) router.back()
  }
}

watch(() => shell.mobileDrawerOpen, (open) => {
  if (typeof window === 'undefined') return
  if (open) {
    drawerNavigating = false
    const active = document.activeElement
    drawerTrigger = active instanceof HTMLElement && active !== document.body
      ? active
      : document.querySelector<HTMLElement>('[data-mobile-menu-trigger]')
    if (!history.state.__fxMobileDrawer) {
      history.push(history.location, { __fxMobileDrawer: true })
    }
  } else if (!drawerNavigating && history.state.__fxMobileDrawer) {
    router.back()
  }
})

async function handleDrawerAfterLeave() {
  if (shell.mobileDrawerOpen || drawerNavigating) {
    drawerNavigating = false
    return
  }
  const target = drawerTrigger
  drawerTrigger = null
  await nextTick()
  const trigger = target?.isConnected
    ? target
    : document.querySelector<HTMLElement>('[data-mobile-menu-trigger]')
  trigger?.focus()
}

async function handleResume(reason: SessionResumeReason): Promise<void> {
  const outcome = await session.revalidateAfterResume({
    reason,
    refreshBootstrap: () => shell.fetchBootstrap(true),
  })
  await nextTick()
  if (outcome === 'verified' && ready.value) {
    listRef.value?.focus({ preventScroll: true })
  } else if (outcome === 'denied' || outcome === 'unavailable') {
    shell.resetShell()
    safeEntryRef.value?.focus({ preventScroll: true })
  }
}

function handlePageHide(): void {
  session.suspendProtectedView('pagehide')
  shell.resetShell()
}

function handlePageShow(event: PageTransitionEvent): void {
  if (!event.persisted && !session.protectedViewHidden) return
  void handleResume('pageshow_persisted')
}

function handleVisibilityChange(): void {
  if (typeof document === 'undefined') return
  if (document.hidden) {
    session.suspendProtectedView('visibility_hidden')
    shell.resetShell()
  } else if (session.protectedViewHidden || session.isAccessExpired) {
    void handleResume('visibility_visible')
  }
}

const stopListening = history.listen(() => {
  const open = Boolean(history.state.__fxMobileDrawer)
  if (open !== shell.mobileDrawerOpen) shell.setMobileDrawer(open)
  if (route.query.returnKey !== undefined || route.query.returnTo !== undefined || route.query.returnUrl !== undefined) {
    void restoreScopedReturnPosition()
  }
})

onMounted(() => {
  if (typeof window !== 'undefined') {
    window.addEventListener('pagehide', handlePageHide)
    window.addEventListener('pageshow', handlePageShow)
  }
  if (typeof document !== 'undefined') {
    document.addEventListener('visibilitychange', handleVisibilityChange)
  }
  if (typeof BroadcastChannel !== 'undefined') {
    try {
      sessionChannel = new BroadcastChannel(SESSION_BROADCAST_CHANNEL)
      sessionChannel.onmessage = (event: MessageEvent) => {
        const applied = session.handleCrossTabSignal(event.data)
        if (applied !== 'applied') return
        cleanDrafts(session.identity?.id)
        abortF2InFlight()
        clearInstallDiagLiveState(true)
        clearInstallationDiagnosticsState()
        shell.resetShell()
        void nextTick().then(() => {
          safeEntryRef.value?.focus({ preventScroll: true })
        })
      }
    } catch {
      sessionChannel = null
    }
  }
  syncActiveTheme()
  if (typeof MutationObserver !== 'undefined' && typeof document !== 'undefined') {
    themeObserver = new MutationObserver(() => syncActiveTheme())
    themeObserver.observe(document.documentElement, {
      attributes: true,
      attributeFilter: ['data-theme'],
    })
  }
  if (session.isAccessExpired && (session.identity || shell.bootstrap)) {
    session.suspendProtectedView('visibility_visible')
    shell.resetShell()
    void handleResume('manual_revalidate')
  }
})

onBeforeUnmount(() => {
  stopListening()
  abortF2InFlight()
  clearInstallDiagLiveState(true)
  if (themeObserver) {
    themeObserver.disconnect()
    themeObserver = null
  }
  if (typeof window !== 'undefined') {
    window.removeEventListener('pagehide', handlePageHide)
    window.removeEventListener('pageshow', handlePageShow)
  }
  if (typeof document !== 'undefined') {
    document.removeEventListener('visibilitychange', handleVisibilityChange)
  }
  if (sessionChannel) {
    sessionChannel.onmessage = null
    sessionChannel.close()
    sessionChannel = null
  }
})

watch(
  () => [ready.value, route.fullPath] as const,
  ([isReady]) => {
    if (!isReady) return
    if (route.query.returnKey !== undefined || route.query.returnTo !== undefined || route.query.returnUrl !== undefined) {
      void restoreScopedReturnPosition()
    }
  },
)

defineExpose({
  restoreScopedReturnPosition,
  f2NavContext,
  runInstallationDiagnostics,
  runInstallDiagWorkspaceEntryCheck,
  installDiagPhase,
  installDiagData,
  installDiagProblem,
  installDiagWorkspaceState,
  installDiagWorkspaceProblem,
})

const { density, setDensity } = useDisplayDensity(() => {
  const { activeAccountId, activeCompanyId, activeRoleId, identity } = session
  if (
    !ready.value ||
    shell.loading ||
    !session.hydrated ||
    session.hydrating ||
    !activeAccountId ||
    !activeCompanyId ||
    !activeRoleId ||
    !identity?.id
  ) return null

  return {
    accountId: activeAccountId,
    companyId: activeCompanyId,
    userId: identity.id,
    roleId: activeRoleId,
  }
})

function toggleDensity() {
  setDensity(density.value === 'compact' ? 'comfortable' : 'compact')
}
</script>

<template>
  <div class="fx-shell" :data-display-density="density">
    <div class="fx-shell__desktop-sidebar">
      <ShellSidebar v-if="ready" />
    </div>

    <FxDrawer
      :show="ready && shell.mobileDrawerOpen"
      placement="left"
      :width="268"
      @update:show="shell.setMobileDrawer($event)"
      @after-leave="handleDrawerAfterLeave"
    >
      <FxDrawerContent :body-content-style="{ padding: '0', height: '100%' }">
        <div class="fx-shell__drawer">
          <div class="fx-shell__drawer-sidebar">
            <ShellSidebar v-if="ready" in-drawer @navigate="handleDrawerNavigate" />
          </div>
          <div v-if="ready" class="fx-shell__drawer-density">
            <FxButton
              text
              :aria-pressed="density === 'compact'"
              @click="toggleDensity"
            >
              <FxIcon name="list" />
              Компактные строки
            </FxButton>
          </div>
        </div>
      </FxDrawerContent>
    </FxDrawer>

    <div class="fx-shell__main">
      <div class="fx-shell__header">
        <ShellHeader :ready="ready">
          <template v-if="ready" #utility>
            <FxButton
              v-if="installDiagHasRoleAndCapability"
              ref="installDiagOpenRef"
              text
              data-testid="install-diag-open-btn"
              :data-install-diag-slot="INSTALL_DIAG_SLOT"
              :data-install-diag-effects-count="'0'"
              aria-label="Диагностика установки"
              title="Диагностика установки"
              @click="handleOpenInstallDiagnostics"
            >
              Диагностика установки
            </FxButton>
            <FxButton
              text
              class="fx-shell__density-btn"
              aria-label="Компактные строки"
              title="Компактные строки"
              :aria-pressed="density === 'compact'"
              @click="toggleDensity"
            >
              <FxIcon name="list" :size="18" />
            </FxButton>
          </template>
        </ShellHeader>
      </div>

      <main
        ref="workspaceRef"
        class="fx-shell__workspace"
        :data-f2-history-owner="f2IsCurrentRoute ? F2_HISTORY_OWNER : undefined"
        :data-f2-nav-state="f2IsCurrentRoute ? f2NavState : undefined"
        :data-f2-permissions-version="f2IsCurrentRoute ? f2PermissionsVersion : undefined"
        :data-f2-effects-count="f2IsCurrentRoute ? '0' : undefined"
      >
        <div
          v-if="ready && installDiagIsRoute"
          data-testid="install-diag-panel"
          :data-install-diag-contract="INSTALL_DIAG_CONTRACT_VERSION"
          :data-install-diag-phase="installDiagPhase"
          :data-install-diag-permissions-version="installDiagPermissionsVersion"
          :data-install-diag-policy-epoch="installDiagPolicyEpoch"
          data-install-diag-grants-workspace-access="false"
          data-install-diag-contains-financial-data="false"
          data-install-diag-effects-count="0"
          class="fx-shell__safe-entry"
        >
          <p v-if="installDiagPhase === 'loading'" data-testid="install-diag-loading">
            Выполняется проверка установки…
          </p>
          <div
            v-else-if="installDiagPhase === 'ready' && installDiagData"
            data-testid="install-diag-details"
            :data-install-diag-overall-status="installDiagData.overallStatus"
            :data-install-diag-recovery-action="installDiagData.recoveryAction"
            :data-install-diag-binding-count="installDiagData.installation.bindingCount"
            :data-install-diag-seat-assigned="String(installDiagData.seatPool.assignedSeatPresent)"
            data-install-diag-workspace-requires-seat="true"
            data-install-diag-contains-financial-data="false"
            data-install-diag-allows-rebind="false"
            data-install-diag-effects-count="0"
          >
            <h2 data-testid="install-diag-title">Диагностика установки бухгалтерии</h2>
            <p data-testid="install-diag-status">
              Статус: {{ installDiagData.overallStatus }} · привязок: {{ installDiagData.installation.bindingCount }}
            </p>
            <p data-testid="install-diag-versions">
              Версия манифеста: {{ installDiagData.installation.manifestSchemaVersion }} · адаптер: {{ installDiagData.installation.adapterVersion }}
            </p>
            <p data-testid="install-diag-seat">
              Личное место {{ installDiagData.seatPool.appSlot }}: {{ installDiagData.seatPool.status }}
              (назначено: {{ installDiagData.seatPool.assignedSeatPresent ? 'да' : 'нет' }})
            </p>
            <p data-testid="install-diag-mapping">
              Сопоставление: {{ installDiagData.installation.mappingVersion ?? 'не задано' }}
              (подтверждено: {{ installDiagData.installation.mappingConfirmed ? 'да' : 'нет' }})
            </p>
            <p data-testid="install-diag-owner-decision">
              Решение владельца: {{ installDiagData.ownerDecision.status }}
              <span v-if="installDiagData.ownerDecision.ownerContact" data-testid="install-diag-owner-contact">
                · контакт: {{ installDiagData.ownerDecision.ownerContact }}
              </span>
            </p>
            <p v-if="installDiagData.warnings.length > 0" data-testid="install-diag-warnings">
              Предупреждения: {{ installDiagData.warnings.join(', ') }}
            </p>
            <p data-testid="install-diag-no-workspace-bypass">
              Рабочая панель требует личное место app:accounting при любой версии. Финансовые данные не загружаются.
            </p>
            <div class="fx-shell__safe-entry-actions">
              <FxButton data-testid="install-diag-refresh-btn" @click="handleInstallDiagRefresh">
                Обновить диагностику
              </FxButton>
              <FxButton
                v-if="installDiagData.overallStatus === 'ready_for_seat_assignment' && installDiagData.seatPool.assignedSeatPresent"
                data-testid="install-diag-retry-workspace-btn"
                @click="handleInstallDiagRetryWorkspace"
              >
                Войти через штатный маршрут
              </FxButton>
              <FxButton
                ref="installDiagBackRef"
                data-testid="install-diag-back-btn"
                @click="handleInstallDiagBack(installDiagData.returnParent)"
              >
                Назад
              </FxButton>
            </div>
          </div>
          <div
            v-else-if="installDiagProblem"
            role="alert"
            data-testid="install-diag-problem"
            :data-install-diag-error-code="installDiagProblem.code"
            :data-install-diag-http-status="installDiagProblem.status"
            :data-install-diag-permissions-version="installDiagProblem.permissionsVersion"
            :data-install-diag-return-parent="installDiagProblem.returnParent"
            :data-install-diag-recovery-action="installDiagProblem.recoveryAction"
            data-install-diag-workspace-requires-seat="true"
            data-install-diag-contains-financial-data="false"
            data-install-diag-effects-count="0"
          >
            <p data-testid="install-diag-problem-detail">{{ installDiagProblem.detail }}</p>
            <p v-if="installDiagProblem.ownerContact" data-testid="install-diag-owner-contact">
              Контакт владельца установки: {{ installDiagProblem.ownerContact }}
            </p>
            <p
              v-if="installDiagPersisted?.pendingOutcome"
              data-testid="install-diag-pending-outcome"
            >
              Состояние проверки не подтверждено; требуется повторная сверка.
            </p>
            <div class="fx-shell__safe-entry-actions">
              <FxButton
                v-if="installDiagPhase === 'unavailable' && installDiagHasRoleAndCapability"
                data-testid="install-diag-retry-btn"
                @click="handleInstallDiagRefresh"
              >
                Повторить диагностику
              </FxButton>
              <FxButton
                ref="installDiagBackRef"
                data-testid="install-diag-back-btn"
                @click="handleInstallDiagBack(installDiagProblem.returnParent)"
              >
                Назад
              </FxButton>
            </div>
          </div>
        </div>
        <div
          v-else-if="ready && installDiagIsWorkspaceTarget && installDiagWorkspaceState !== 'authorized'"
          role="alert"
          data-testid="install-diag-workspace-denied"
          :data-install-diag-workspace-state="installDiagWorkspaceState"
          :data-install-diag-error-code="installDiagWorkspaceProblem?.code ?? ''"
          :data-install-diag-http-status="installDiagWorkspaceProblem?.status ?? ''"
          :data-install-diag-permissions-version="installDiagWorkspaceProblem?.permissionsVersion ?? installDiagPermissionsVersion"
          :data-install-diag-return-parent="installDiagWorkspaceProblem?.returnParent ?? INSTALL_DIAG_ADMIN_RETURN_PARENT"
          data-install-diag-workspace-requires-seat="true"
          data-install-diag-contains-financial-data="false"
          data-install-diag-effects-count="0"
          class="fx-shell__safe-entry"
        >
          <p v-if="installDiagWorkspaceState === 'checking'" data-testid="install-diag-workspace-checking">
            Выполняется свежая проверка допуска к рабочей панели…
          </p>
          <template v-else-if="installDiagWorkspaceProblem">
            <p data-testid="install-diag-workspace-problem-detail">
              {{ installDiagWorkspaceProblem.detail }}
            </p>
            <p
              v-if="installDiagWorkspaceProblem.ownerContact"
              data-testid="install-diag-workspace-owner-contact"
            >
              Контакт владельца установки: {{ installDiagWorkspaceProblem.ownerContact }}
            </p>
            <div class="fx-shell__safe-entry-actions">
              <FxButton
                v-if="installDiagHasRoleAndCapability"
                data-testid="install-diag-workspace-open-diag-btn"
                @click="handleOpenInstallDiagnostics"
              >
                Открыть диагностику установки
              </FxButton>
              <FxButton
                v-if="installDiagWorkspaceState === 'unavailable'"
                data-testid="install-diag-workspace-retry-btn"
                @click="runInstallDiagWorkspaceEntryCheck"
              >
                Повторить проверку
              </FxButton>
              <FxButton
                ref="installDiagBackRef"
                data-testid="install-diag-back-btn"
                @click="handleInstallDiagBack(installDiagWorkspaceProblem.returnParent)"
              >
                Назад
              </FxButton>
            </div>
          </template>
        </div>
        <div
          v-else-if="ready && f2IsCurrentRoute && f2NavState === 'denied'"
          role="alert"
          data-testid="f2-nav-denied"
          :data-f2-error-code="f2NavContext.errorCode ?? 'f2.nav.pair_not_enabled'"
          :data-f2-permissions-version="f2PermissionsVersion"
          :data-f2-back-path="f2SafeBackPath"
          data-f2-effects-count="0"
          class="fx-shell__safe-entry"
        >
          <p data-testid="f2-nav-denied-message">
            Запрошенный раздел, действие или ссылка отклонены политикой каталога чтений F2.
          </p>
          <div class="fx-shell__safe-entry-actions">
            <FxButton
              ref="f2ReturnBackRef"
              data-testid="f2-nav-back-btn"
              @click="handleF2BackFromRefusal"
            >
              Вернуться
            </FxButton>
            <a :href="F2_STANDALONE_ENTRY_PATH" data-testid="f2-standalone-link">
              Открыть бухгалтерию самостоятельно
            </a>
          </div>
        </div>
        <div v-else-if="ready" :key="JSON.stringify(session.queryScope)" style="height: 100%">
          <div ref="listRef" data-workspace-list tabindex="-1" style="height: 100%"><slot /></div>
          <WorkspacePanelHost />
        </div>
        <div
          v-else-if="session.protectedViewHidden"
          ref="safeEntryRef"
          tabindex="-1"
          role="region"
          :aria-label="safeEntryAriaLabel"
          data-testid="shell-safe-entry"
          :data-f2-permissions-version="f2IsCurrentRoute ? f2PermissionsVersion : undefined"
          :data-f2-back-path="f2IsCurrentRoute ? f2SafeBackPath : undefined"
          :data-f2-effects-count="f2IsCurrentRoute ? '0' : undefined"
          class="fx-shell__safe-entry"
        >
          <p v-if="session.resumeState === 'checking' || session.resumeState === 'suspended'">
            Выполняется повторная проверка доступа…
          </p>
          <template v-else>
            <p data-testid="shell-safe-entry-message">
              {{
                session.resumeState === 'unavailable'
                  ? 'Не удалось подтвердить доступ. Рабочая область скрыта.'
                  : 'Сеанс или права изменились. Рабочая область скрыта.'
              }}
            </p>
            <p v-if="session.resumeOperatorNotice" role="alert" data-testid="shell-operator-notice">
              {{ session.resumeOperatorNotice }}
            </p>
            <div class="fx-shell__safe-entry-actions">
              <FxButton
                v-if="session.resumeState === 'unavailable'"
                data-testid="shell-resume-retry"
                @click="handleResume('manual_revalidate')"
              >
                Повторить проверку
              </FxButton>
              <a
                v-if="f2IsCurrentRoute"
                :href="F2_STANDALONE_ENTRY_PATH"
                data-testid="f2-safe-standalone-link"
              >
                Открыть бухгалтерию самостоятельно
              </a>
              <a :href="safeEntryHref" data-testid="shell-safe-login-link">Войти заново</a>
            </div>
          </template>
        </div>
      </main>
    </div>

    <ShellGlobalSearch v-if="ready" />
  </div>
</template>

<style lang="scss" src="~/assets/styles/_workspace.scss"></style>

<style scoped lang="scss">
.fx-shell {
  display: flex;
  width: 100%;
  height: 100dvh;
  overflow: hidden;
  isolation: isolate;
  position: relative;
  background: var(--color-shell-backdrop);

  &::before, &::after {
    content: '';
    position: absolute;
    inset: 0;
    z-index: -1;
    pointer-events: none;
  }
  &::before {
    background: url('~/assets/wave.webp') center / cover no-repeat;
    filter: hue-rotate(calc(var(--layout-wallpaper-hue) * 1deg));
  }
  &::after {
    background: linear-gradient(var(--color-shell-header-bg), transparent 55%), var(--color-shell-shade);
  }

  &__desktop-sidebar {
    height: 100%;
    flex-shrink: 0;

    @include fx-respond-below($bp-mobile) {
      display: none;
    }
  }

  &__main {
    flex: 1;
    min-width: 0;
    min-height: 0;
    display: flex;
    flex-direction: column;
  }

  &__header {
    flex-shrink: 0;
  }

  &__density-btn {
    @include fx-focus-ring;
    @include fx-interactive-item;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 34px;
    height: 34px;
    border: 0;
    border-radius: var(--radius-md);
    background: transparent;
    color: var(--color-text-muted);
    cursor: pointer;

    &:hover {
      background: var(--color-shell-sidebar-hover);
      color: var(--color-text);
    }

    &[aria-pressed='true'] {
      background: var(--color-shell-sidebar-active);
      color: var(--color-link);
    }

    @include fx-respond-below($bp-mobile) {
      display: none;
    }
  }

  &__drawer {
    display: flex;
    flex-direction: column;
    height: 100%;
  }

  &__drawer-sidebar {
    flex: 1;
    min-height: 0;
  }

  &__drawer-density {
    padding: var(--spacing-2xs) var(--spacing-sm);
    border-block-start: 1px solid var(--color-border);
    background: var(--color-shell-backdrop);

    button {
      @include fx-focus-ring;
      gap: var(--spacing-xs);
      min-height: var(--layout-touch-target);
      padding-inline: var(--spacing-xs);
      border-radius: var(--radius-md);
      color: var(--color-text-muted);
    }

    button[aria-pressed='true'] {
      background: var(--color-shell-sidebar-active);
      color: var(--color-link);
    }
  }

  &__workspace {
    flex: 1;
    min-height: 0;
    overflow: auto;
    padding: 14px;
    background: var(--color-bg-page);
    &:has(.drive-browser) {
      background: transparent;
      padding: clamp(14px, 1.65vw, 32px);
    }
    @include fx-scrollbar;

    @include fx-respond-below($bp-mobile) {
      &, &:has(.drive-browser) { padding: 10px; }
    }
  }
}
</style>
