<script setup lang="ts">
import {
  computed,
  markRaw,
  onBeforeUnmount,
  onMounted,
  ref,
  shallowRef,
  watch,
  type Component,
} from 'vue'
import { useRouter } from 'vue-router'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxSurface from '~/components/ui/FxSurface.vue'
import { FxFlex, FxText } from '~/components/ui/controls'
import { buildHostInvoiceLocation, type F1InvoiceOpenTarget } from '~/core/navigation/verticals'
import { flattenSidebarItems } from '~/core/navigation/navTree'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'
import {
  F1_ADAPTER_UNSUPPORTED_ERROR_CODE,
  F1_STANDALONE_ENTRY_PATH,
  F1_SUPPORTED_VERSIONS,
  createFailClosedF1Transport,
  getF1HostTransport,
  getF1ServerVersions,
  resolveSafeStandaloneEntryUrl,
  validateF1HostModule,
  validateF1HostVersions,
  type F1HostModuleShape,
  type F1HostVersionTuple,
  type F1ReadTransportPort,
} from './f1HostContract'
import {
  F1_ALLOWED_LIST_FALLBACK_ROUTE,
  createTransportBackedReadHandler,
  defaultF1ReadActionHost,
  type F1OrdinaryReadRequest,
  type F1OrdinaryReadResponse,
  type F1ReadActionHost,
  type F1ReadDispatchOptions,
} from './f1ReadActionReceiver'

const props = withDefaults(
  defineProps<{
    placementId?: 'aifina_main_nav' | 'aifina_deal_postings_tab'
    target?: F1InvoiceOpenTarget | null
    standaloneHref?: string
    serverVersions?: Partial<F1HostVersionTuple> | null
    loader?: () => Promise<F1HostModuleShape>
    transport?: F1ReadTransportPort | null
    readActionHost?: F1ReadActionHost
    theme?: 'light' | 'dark'
    density?: 'comfortable' | 'compact'
    accessGranted?: boolean
  }>(),
  {
    placementId: 'aifina_main_nav',
    target: null,
    standaloneHref: F1_STANDALONE_ENTRY_PATH,
    serverVersions: undefined,
    loader: undefined,
    transport: undefined,
    readActionHost: undefined,
    theme: undefined,
    density: undefined,
    accessGranted: undefined,
  },
)

const session = useSessionStore()
const shell = useShellStore()
const router = useRouter()

type ScreenStatus =
  | 'loading'
  | 'ready'
  | 'denied'
  | 'incompatible'
  | 'load_failed'
  | 'receiver_unavailable'

type LandingReadState = 'idle' | 'loading' | 'ready' | 'empty' | 'denied' | 'unavailable'

const status = shallowRef<ScreenStatus>('loading')
const landingReadState = shallowRef<LandingReadState>('idle')
const activeComponent = shallowRef<Component | null>(null)
const errorCode = shallowRef<string>(F1_ADAPTER_UNSUPPORTED_ERROR_CODE)
const errorMessage = shallowRef('')
const mismatchedKeys = shallowRef<readonly string[]>([])
const observedTheme = ref<'light' | 'dark'>('light')
const observedDensity = ref<'comfortable' | 'compact'>('comfortable')

let loadSeq = 0
let abortController: AbortController | null = null
let domObserver: MutationObserver | null = null
let lastTriggerEl: HTMLElement | null = null
let activeNodeGeneration = 1
let unregisterReadReceiver: (() => void) | null = null

const activeReadHost = computed<F1ReadActionHost>(
  () => props.readActionHost ?? defaultF1ReadActionHost,
)

const safeStandaloneUrl = computed(() => resolveSafeStandaloneEntryUrl(props.standaloneHref))
const resolvedTheme = computed(() => props.theme ?? observedTheme.value)
const resolvedDensity = computed(() => props.density ?? observedDensity.value)
const resolvedLocale = computed(() => shell.bootstrap?.context.locale ?? 'ru')
const bootstrapMatchesSession = computed(() => {
  const b = shell.bootstrap
  if (!b) return false
  return (
    b.tenant.account_id === session.activeAccountId &&
    b.context.company_id === session.activeCompanyId &&
    b.context.active_role_id === session.activeRoleId &&
    b.context.role_epoch === session.sessionEpoch
  )
})
const hasBootstrapGrant = computed(() => {
  if (typeof props.accessGranted === 'boolean') return props.accessGranted
  if (!bootstrapMatchesSession.value || !shell.bootstrap) return false
  return flattenSidebarItems(shell.bootstrap.navigation.sidebar).some(
    (item) => item.id === 'aifina_main_nav' || item.route === '/vertical/aifina',
  )
})
const hasExplicitTransport = computed(() => props.transport != null || getF1HostTransport() != null)
const landingBreadcrumbs = computed(() => {
  const crumbs = shell.activeBreadcrumbs.filter((c) => c && c.trim() && c !== 'FlexCRM')
  return crumbs.length > 0 ? crumbs : ['Бухгалтерия']
})
const activeRoleLabel = computed(() =>
  bootstrapMatchesSession.value ? (shell.bootstrap?.context.active_role_name ?? '') : '',
)
const resolvedAllowedFallbackRoute = computed(() => {
  const entries = shell.bootstrap ? flattenSidebarItems(shell.bootstrap.navigation.sidebar) : []
  const firstNonAifina = entries.find(
    (item) => item.route && item.id !== 'aifina_main_nav' && !item.route.startsWith('/vertical/aifina'),
  )
  if (firstNonAifina?.route) return firstNonAifina.route
  if (shell.defaultRoute && !shell.defaultRoute.startsWith('/vertical/aifina')) return shell.defaultRoute
  return F1_ALLOWED_LIST_FALLBACK_ROUTE
})
const resolvedGeneration = computed(() =>
  Math.max(1, Number.isSafeInteger(session.contextEpoch) ? session.contextEpoch + 1 : activeNodeGeneration),
)
const resolvedTransport = computed<F1ReadTransportPort>(
  () => props.transport ?? getF1HostTransport() ?? createFailClosedF1Transport(),
)
const nodeId = computed(() => `aifina-vertical-${props.placementId}`)

function syncDomPreferences(): void {
  if (typeof document === 'undefined') return
  const themeAttr = document.documentElement.getAttribute('data-theme')
  observedTheme.value = themeAttr === 'dark' ? 'dark' : 'light'
  const densityEl = document.querySelector('[data-display-density]')
  observedDensity.value =
    densityEl?.getAttribute('data-display-density') === 'compact' ? 'compact' : 'comfortable'
}

function unregisterReceiver(): void {
  if (unregisterReadReceiver) {
    unregisterReadReceiver()
    unregisterReadReceiver = null
  }
}

function registerReceiver(scopeSnapshot: string, generation: number): void {
  unregisterReceiver()
  const handler = createTransportBackedReadHandler(resolvedTransport.value)
  unregisterReadReceiver = activeReadHost.value.register(handler, {
    scopeKey: scopeSnapshot,
    generation,
  })
}

function abortActive(): void {
  unregisterReceiver()
  if (abortController) {
    abortController.abort()
    abortController = null
  }
}

function clearView(): void {
  activeComponent.value = null
  mismatchedKeys.value = []
  landingReadState.value = 'idle'
}

function showFailure(
  nextStatus: 'denied' | 'incompatible' | 'load_failed' | 'receiver_unavailable',
  code: string,
  message: string,
  keys: readonly string[] = [],
): void {
  clearView()
  errorCode.value = code
  errorMessage.value = message
  mismatchedKeys.value = keys
  status.value = nextStatus
}

function returnToAllowedList(): void {
  restoreHostFocus()
  void router.push(F1_ALLOWED_LIST_FALLBACK_ROUTE)
}

function restoreAllowedNavFocus(): void {
  if (typeof document === 'undefined') return
  const altNav = document.querySelector<HTMLElement>(
    '[data-sidebar-item]:not([data-sidebar-item="aifina_main_nav"])',
  )
  if (altNav && altNav.isConnected) {
    altNav.focus({ preventScroll: true })
    return
  }
  const list = document.querySelector<HTMLElement>('[data-workspace-list]')
  list?.focus({ preventScroll: true })
}

function returnToAllowedNav(): void {
  restoreAllowedNavFocus()
  void router.push(resolvedAllowedFallbackRoute.value)
}

function isEmptyScreenPayload(data: unknown): boolean {
  if (data == null) return true
  if (Array.isArray(data)) return data.length === 0
  if (typeof data !== 'object') return false
  const rec = data as Record<string, unknown>
  if (Array.isArray(rec.rows)) return rec.rows.length === 0
  if (Array.isArray(rec.invoices)) return rec.invoices.length === 0
  if (Array.isArray(rec.items)) return rec.items.length === 0
  const nested = rec.data
  if (nested && typeof nested === 'object') {
    const inner = nested as Record<string, unknown>
    if (Array.isArray(inner.rows)) return inner.rows.length === 0
    if (Array.isArray(inner.invoices)) return inner.invoices.length === 0
    if (Array.isArray(inner.items)) return inner.items.length === 0
  }
  return false
}

async function runLandingScreenRead(
  seq: number,
  scopeSnapshot: string,
  generation: number,
  signal: AbortSignal,
): Promise<void> {
  landingReadState.value = 'loading'
  const res = await dispatchOrdinaryRead(
    {
      callId: `landing-screen-${generation}-${seq}`,
      generation,
      scopeKey: scopeSnapshot,
      receiver: 'form',
      operation: 'invoice.screen',
    },
    { signal },
  )
  if (seq !== loadSeq || currentScopeKey() !== scopeSnapshot || signal.aborted || !res) {
    return
  }
  if (res.status === 'ok') {
    landingReadState.value = isEmptyScreenPayload(res.data) ? 'empty' : 'ready'
    return
  }
  if (res.status === 'error' && (res.httpStatus === 401 || res.httpStatus === 403)) {
    showFailure(
      'denied',
      res.code || 'vertical_host.aifina_access_denied',
      res.message || 'В текущей организации или роли нет доступа к разделу бухгалтерии.',
      ['landing_read'],
    )
    return
  }
  if (
    res.status === 'receiver_unavailable' ||
    (res.status === 'error' && res.httpStatus === 503)
  ) {
    showFailure(
      'receiver_unavailable',
      'aifina.f1.receiver_unavailable',
      res.message,
      ['landing_read'],
    )
    return
  }
  if (res.status === 'cancelled') {
    return
  }
  landingReadState.value = 'unavailable'
}

async function dispatchOrdinaryRead(
  request: Omit<F1OrdinaryReadRequest, 'scopeKey' | 'generation' | 'receiver'> & {
    readonly scopeKey?: string
    readonly generation?: number
    readonly receiver?: string
  },
  options?: F1ReadDispatchOptions,
): Promise<F1OrdinaryReadResponse | null> {
  const fullRequest: F1OrdinaryReadRequest = {
    ...request,
    scopeKey: request.scopeKey ?? currentScopeKey(),
    generation: request.generation ?? activeNodeGeneration,
    receiver: request.receiver ?? 'form',
  }
  return activeReadHost.value.dispatch(fullRequest, {
    signal: options?.signal ?? abortController?.signal,
    onDeliver: options?.onDeliver,
    onReceiverUnavailable: (unavailable) => {
      options?.onReceiverUnavailable?.(unavailable)
      if (status.value === 'ready') {
        showFailure(
          'receiver_unavailable',
          'aifina.f1.receiver_unavailable',
          unavailable.message,
          ['receiver'],
        )
      }
    },
  })
}

defineExpose({
  dispatchOrdinaryRead,
  returnToAllowedList,
  returnToAllowedNav,
  landingReadState,
  activeReadHost,
})

function currentScopeKey(): string {
  return JSON.stringify([
    session.activeAccountId,
    session.activeCompanyId,
    session.activeRoleId,
    session.sessionEpoch,
    session.contextEpoch,
  ])
}

function restoreHostFocus(): void {
  if (typeof document === 'undefined') return
  if (lastTriggerEl && lastTriggerEl.isConnected) {
    lastTriggerEl.focus({ preventScroll: true })
    return
  }
  const navLink = document.querySelector<HTMLElement>('[data-sidebar-item="aifina_main_nav"], a[href="/vertical/aifina"]')
  if (navLink && navLink.isConnected) {
    navLink.focus({ preventScroll: true })
    return
  }
  const list = document.querySelector<HTMLElement>('[data-workspace-list]')
  list?.focus({ preventScroll: true })
}

const navigatorPort = {
  navigate(target: F1InvoiceOpenTarget) {
    const loc = buildHostInvoiceLocation(target, {
      accountId: session.activeAccountId,
      companyId: session.activeCompanyId,
    })
    void router.push(loc)
  },
  requestReturn() {
    restoreHostFocus()
    void router.back()
  },
  focusReturn() {
    restoreHostFocus()
  },
}

function checkUnsavedChanges(): boolean {
  return false
}

async function defaultLoadModule(): Promise<F1HostModuleShape> {
  return import('@aifina/f1-host')
}

async function loadVertical(): Promise<void> {
  const seq = ++loadSeq
  const scopeSnapshot = currentScopeKey()
  abortActive()
  clearView()
  status.value = 'loading'
  errorMessage.value = ''

  if (!hasBootstrapGrant.value) {
    showFailure(
      'denied',
      'vertical_host.aifina_access_denied',
      'В текущей организации или роли нет доступа к разделу бухгалтерии. Обратитесь к администратору.',
      ['bootstrap_grant'],
    )
    return
  }

  const serverTuple =
    props.serverVersions === undefined ? getF1ServerVersions() : props.serverVersions
  if (serverTuple !== null) {
    const serverCheck = validateF1HostVersions(serverTuple, F1_SUPPORTED_VERSIONS)
    if (!serverCheck.compatible) {
      showFailure('incompatible', serverCheck.errorCode, serverCheck.message, serverCheck.mismatchedKeys)
      return
    }
  }

  const controller = new AbortController()
  abortController = controller
  activeNodeGeneration = resolvedGeneration.value

  try {
    const loadFn = props.loader ?? defaultLoadModule
    const mod = await loadFn()
    if (seq !== loadSeq || currentScopeKey() !== scopeSnapshot || controller.signal.aborted) {
      return
    }
    if (!hasBootstrapGrant.value) {
      showFailure(
        'denied',
        'vertical_host.aifina_access_denied',
        'В текущей организации или роли нет доступа к разделу бухгалтерии. Обратитесь к администратору.',
        ['bootstrap_grant'],
      )
      return
    }
    const validation = validateF1HostModule(mod, F1_SUPPORTED_VERSIONS)
    if (!validation.compatible) {
      showFailure('incompatible', validation.errorCode, validation.message, validation.mismatchedKeys)
      return
    }
    activeComponent.value = markRaw(validation.component)
    registerReceiver(scopeSnapshot, activeNodeGeneration)
    status.value = 'ready'
    if (props.placementId === 'aifina_main_nav' && hasExplicitTransport.value) {
      void runLandingScreenRead(seq, scopeSnapshot, activeNodeGeneration, controller.signal)
    }
  } catch {
    if (seq !== loadSeq || currentScopeKey() !== scopeSnapshot || controller.signal.aborted) {
      return
    }
    showFailure(
      'load_failed',
      'aifina.f1.component_load_failed',
      'Не удалось загрузить компонент бухгалтерии. Повторите попытку позже или откройте бухгалтерию самостоятельно.',
      ['module_load'],
    )
  }
}

watch(
  () => [
    session.activeAccountId,
    session.activeCompanyId,
    session.activeRoleId,
    session.sessionEpoch,
    session.contextEpoch,
    hasBootstrapGrant.value,
  ],
  () => {
    void loadVertical()
  },
)

function handlePageShow(event: PageTransitionEvent): void {
  if (!event.persisted) return
  loadSeq++
  abortActive()
  clearView()
  status.value = 'loading'
  void loadVertical()
}

onMounted(() => {
  if (typeof window !== 'undefined') {
    window.addEventListener('pageshow', handlePageShow)
  }
  if (typeof document !== 'undefined' && document.activeElement instanceof HTMLElement && document.activeElement !== document.body) {
    lastTriggerEl = document.activeElement
  }
  syncDomPreferences()
  if (typeof MutationObserver !== 'undefined' && typeof document !== 'undefined') {
    domObserver = new MutationObserver(() => syncDomPreferences())
    domObserver.observe(document.documentElement, {
      attributes: true,
      attributeFilter: ['data-theme'],
    })
    const densityRoot = document.querySelector('[data-display-density]')
    if (densityRoot) {
      domObserver.observe(densityRoot, {
        attributes: true,
        attributeFilter: ['data-display-density'],
      })
    }
  }
  void loadVertical()
})

onBeforeUnmount(() => {
  loadSeq++
  abortActive()
  clearView()
  if (typeof window !== 'undefined') {
    window.removeEventListener('pageshow', handlePageShow)
  }
  if (domObserver) {
    domObserver.disconnect()
    domObserver = null
  }
  lastTriggerEl = null
})
</script>

<template>
  <FxSurface
    class="aifina-vertical"
    :state="status === 'loading' ? 'pending' : 'ready'"
    pending-label="Загрузка раздела бухгалтерии…"
    data-testid="aifina-vertical-screen"
    :data-placement-id="placementId"
  >
    <template v-if="status === 'denied'">
      <FxAlert
        type="warning"
        title="Недостаточно прав для раздела бухгалтерии"
        data-testid="aifina-access-denied"
        :data-error-code="errorCode"
      >
        <FxFlex direction="column" gap="xs">
          <FxText size="sm">{{ errorMessage }}</FxText>
          <FxText size="xs" muted>
            Код: {{ errorCode }}. При необходимости самостоятельного входа используйте собственную учётную запись.
          </FxText>
          <FxText size="xs" muted data-testid="aifina-accountant-contact">
            Для получения доступа обратитесь к ответственному бухгалтеру или администратору организации.
          </FxText>
          <FxFlex gap="sm" align="center" wrap>
            <FxButton
              size="small"
              secondary
              data-testid="aifina-return-nav-btn"
              @click="returnToAllowedNav"
            >
              Перейти к доступному разделу
            </FxButton>
            <a
              :href="safeStandaloneUrl"
              rel="noopener noreferrer"
              class="aifina-vertical__standalone-link"
              data-testid="aifina-standalone-entry"
            >
              Открыть самостоятельно без билета
            </a>
          </FxFlex>
        </FxFlex>
      </FxAlert>
    </template>

    <template v-else-if="status === 'incompatible'">
      <FxAlert
        type="error"
        title="Раздел бухгалтерии временно недоступен"
        data-testid="aifina-incompatible-notice"
        :data-error-code="errorCode"
        :data-mismatched-keys="mismatchedKeys.join(',')"
      >
        <FxFlex direction="column" gap="xs">
          <FxText size="sm">{{ errorMessage }}</FxText>
          <FxText size="xs" muted>
            Код: {{ errorCode }}. Можно открыть бухгалтерию самостоятельно под собственным входом.
          </FxText>
          <FxFlex gap="sm" align="center" wrap>
            <a
              :href="safeStandaloneUrl"
              rel="noopener noreferrer"
              class="aifina-vertical__standalone-link"
              data-testid="aifina-standalone-entry"
            >
              Открыть самостоятельно без билета
            </a>
            <FxButton
              size="small"
              secondary
              data-testid="aifina-retry-btn"
              @click="loadVertical"
            >
              Повторить проверку
            </FxButton>
          </FxFlex>
        </FxFlex>
      </FxAlert>
    </template>

    <template v-else-if="status === 'load_failed'">
      <FxAlert
        type="error"
        title="Сбой загрузки раздела бухгалтерии"
        data-testid="aifina-load-failed"
        :data-error-code="errorCode"
      >
        <FxFlex direction="column" gap="xs">
          <FxText size="sm">{{ errorMessage }}</FxText>
          <FxText size="xs" muted>Код: {{ errorCode }}.</FxText>
          <FxFlex gap="sm" align="center" wrap>
            <FxButton
              size="small"
              secondary
              data-testid="aifina-retry-btn"
              @click="loadVertical"
            >
              Повторить загрузку
            </FxButton>
            <a
              :href="safeStandaloneUrl"
              rel="noopener noreferrer"
              class="aifina-vertical__standalone-link"
              data-testid="aifina-standalone-entry"
            >
              Открыть самостоятельно без билета
            </a>
          </FxFlex>
        </FxFlex>
      </FxAlert>
    </template>

    <template v-else-if="status === 'receiver_unavailable'">
      <FxAlert
        type="warning"
        title="Получатель чтения недоступен"
        data-testid="aifina-receiver-unavailable"
        :data-error-code="errorCode"
      >
        <FxFlex direction="column" gap="xs">
          <FxText size="sm">{{ errorMessage }}</FxText>
          <FxFlex gap="sm" align="center" wrap>
            <FxButton
              size="small"
              secondary
              data-testid="aifina-return-to-list-btn"
              @click="returnToAllowedList"
            >
              Вернуться к списку
            </FxButton>
            <FxButton
              size="small"
              secondary
              data-testid="aifina-retry-btn"
              @click="loadVertical"
            >
              Подключить снова
            </FxButton>
          </FxFlex>
        </FxFlex>
      </FxAlert>
    </template>

    <div
      v-else-if="status === 'ready' && activeComponent && abortController"
      class="aifina-vertical__ready"
    >
      <div
        v-if="placementId === 'aifina_main_nav'"
        class="aifina-vertical__context"
        data-testid="aifina-landing-context"
      >
        <nav aria-label="Путь раздела" class="aifina-vertical__breadcrumbs" data-testid="aifina-breadcrumbs">
          <span v-for="(crumb, idx) in landingBreadcrumbs" :key="`${idx}-${crumb}`">
            <span v-if="idx > 0" aria-hidden="true"> / </span>{{ crumb }}
          </span>
          <span v-if="activeRoleLabel" class="aifina-vertical__role" data-testid="aifina-landing-role">
            · {{ activeRoleLabel }}
          </span>
        </nav>
        <FxFlex
          v-if="!target"
          gap="sm"
          align="center"
          wrap
          class="aifina-vertical__empty-bar"
          data-testid="aifina-no-deal-choice"
        >
          <FxText v-if="landingReadState === 'empty'" size="xs" muted data-testid="aifina-landing-empty">
            Нет доступных документов. Выберите разрешённую сделку для просмотра счетов.
          </FxText>
          <FxText v-else size="xs" muted>
            Сделка не выбрана — выберите разрешённую сделку.
          </FxText>
          <FxButton
            size="tiny"
            secondary
            data-testid="aifina-choose-deal-btn"
            @click="returnToAllowedList"
          >
            Выбрать сделку
          </FxButton>
        </FxFlex>
      </div>
      <component
        :is="activeComponent"
        :versions="F1_SUPPORTED_VERSIONS"
        :server-issued-versions="F1_SUPPORTED_VERSIONS"
        :placement-id="placementId"
        :node-id="nodeId"
        :generation="resolvedGeneration"
        :target="target"
        :theme="resolvedTheme"
        :locale="resolvedLocale"
        :density="resolvedDensity"
        :navigator="navigatorPort"
        :transport="resolvedTransport"
        :signal="abortController.signal"
        :on-read-action="dispatchOrdinaryRead"
        :check-unsaved-changes="checkUnsavedChanges"
        :standalone-href="safeStandaloneUrl"
      />
    </div>
  </FxSurface>
</template>

<style scoped>
.aifina-vertical {
  min-width: 0;
}
.aifina-vertical__ready {
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.aifina-vertical__context {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  font-size: var(--text-xs);
  color: var(--color-text-muted);
}
.aifina-vertical__breadcrumbs {
  display: inline-flex;
  align-items: center;
  gap: 4px;
}
.aifina-vertical__role {
  color: var(--color-text);
}
.aifina-vertical__standalone-link {
  color: var(--color-link);
  text-decoration: underline;
  font-size: var(--text-sm);
}
</style>
