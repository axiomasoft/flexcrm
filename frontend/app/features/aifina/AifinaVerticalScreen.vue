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

const status = shallowRef<ScreenStatus>('loading')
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
const hasBootstrapGrant = computed(() => {
  if (typeof props.accessGranted === 'boolean') return props.accessGranted
  if (!shell.bootstrap) return false
  return flattenSidebarItems(shell.bootstrap.navigation.sidebar).some(
    (item) => item.id === 'aifina_main_nav' || item.route === '/vertical/aifina',
  )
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

onMounted(() => {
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
          <a
            :href="safeStandaloneUrl"
            rel="noopener noreferrer"
            class="aifina-vertical__standalone-link"
            data-testid="aifina-standalone-entry"
          >
            Открыть самостоятельно без билета
          </a>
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

    <component
      :is="activeComponent"
      v-else-if="status === 'ready' && activeComponent && abortController"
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
  </FxSurface>
</template>

<style scoped>
.aifina-vertical {
  min-width: 0;
}
.aifina-vertical__standalone-link {
  color: var(--color-link);
  text-decoration: underline;
  font-size: var(--text-sm);
}
</style>
