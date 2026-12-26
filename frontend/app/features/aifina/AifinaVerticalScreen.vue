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

const props = withDefaults(
  defineProps<{
    placementId?: 'aifina_main_nav' | 'aifina_deal_postings_tab'
    target?: F1InvoiceOpenTarget | null
    standaloneHref?: string
    serverVersions?: Partial<F1HostVersionTuple> | null
    loader?: () => Promise<F1HostModuleShape>
    transport?: F1ReadTransportPort | null
    theme?: 'light' | 'dark'
    density?: 'comfortable' | 'compact'
  }>(),
  {
    placementId: 'aifina_main_nav',
    target: null,
    standaloneHref: F1_STANDALONE_ENTRY_PATH,
    serverVersions: undefined,
    loader: undefined,
    transport: undefined,
    theme: undefined,
    density: undefined,
  },
)

const session = useSessionStore()
const shell = useShellStore()
const router = useRouter()

type ScreenStatus = 'loading' | 'ready' | 'incompatible'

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
let activeNodeGeneration = 1

const safeStandaloneUrl = computed(() => resolveSafeStandaloneEntryUrl(props.standaloneHref))
const resolvedTheme = computed(() => props.theme ?? observedTheme.value)
const resolvedDensity = computed(() => props.density ?? observedDensity.value)
const resolvedLocale = computed(() => shell.bootstrap?.context.locale ?? 'ru')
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

function abortActive(): void {
  if (abortController) {
    abortController.abort()
    abortController = null
  }
}

function clearView(): void {
  activeComponent.value = null
  mismatchedKeys.value = []
}

function showIncompatible(code: string, message: string, keys: readonly string[]): void {
  clearView()
  errorCode.value = code
  errorMessage.value = message
  mismatchedKeys.value = keys
  status.value = 'incompatible'
}

function currentScopeKey(): string {
  return JSON.stringify([
    session.activeAccountId,
    session.activeCompanyId,
    session.activeRoleId,
    session.sessionEpoch,
    session.contextEpoch,
  ])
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
    void router.back()
  },
  focusReturn() {
    if (typeof document === 'undefined') return
    const list = document.querySelector<HTMLElement>('[data-workspace-list]')
    list?.focus({ preventScroll: true })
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

  const serverTuple =
    props.serverVersions === undefined ? getF1ServerVersions() : props.serverVersions
  if (serverTuple !== null) {
    const serverCheck = validateF1HostVersions(serverTuple, F1_SUPPORTED_VERSIONS)
    if (!serverCheck.compatible) {
      showIncompatible(serverCheck.errorCode, serverCheck.message, serverCheck.mismatchedKeys)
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
    const validation = validateF1HostModule(mod, F1_SUPPORTED_VERSIONS)
    if (!validation.compatible) {
      showIncompatible(validation.errorCode, validation.message, validation.mismatchedKeys)
      return
    }
    activeComponent.value = markRaw(validation.component)
    status.value = 'ready'
  } catch {
    if (seq !== loadSeq || currentScopeKey() !== scopeSnapshot || controller.signal.aborted) {
      return
    }
    showIncompatible(
      F1_ADAPTER_UNSUPPORTED_ERROR_CODE,
      'Не удалось загрузить совместимую версию модуля бухгалтерии. Встроенный раздел временно закрыт.',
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
  ],
  () => {
    void loadVertical()
  },
)

onMounted(() => {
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
    <template v-if="status === 'incompatible'">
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
