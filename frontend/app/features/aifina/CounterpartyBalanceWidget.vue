<script lang="ts">
import { registerProtectedViewCleanup } from '~/stores/session.store'

export const BALANCE_WIDGET_PLACEMENT_CODE = 'aifina_counterparty_balance_widget' as const
export const BALANCE_WIDGET_REQUIRED_CAPABILITY = 'aifina.ledger.read' as const
export const BALANCE_WIDGET_MIN_TARIFF_FEATURE = 'accounting.aifina_federation.enabled' as const
export const BALANCE_WIDGET_REQUIRED_APP_SLOT = 'app:accounting' as const
export const BALANCE_WIDGET_ENTITY_TYPE = 'sales.company' as const
export const BALANCE_WIDGET_TIMEOUT_MS = 1500 as const

export interface CounterpartyBreakdownItem {
  readonly invoiceId: string
  readonly number: string
  readonly currency: string
  readonly openMinor: string
  readonly settlementState: string
  readonly sourceTimeUtc: string
}

export interface CounterpartyCurrencyBalance {
  readonly currency: string
  readonly openMinor: string
  readonly sourceTimeUtc: string
  readonly stalenessSeconds: number
  readonly settlementVersion: string
  readonly invoiceCount: number
  readonly breakdownItems?: readonly CounterpartyBreakdownItem[]
}

export interface CounterpartyBalanceSnapshot {
  readonly counterpartyCompanyRef: string
  readonly companyId: string
  readonly accountId: string
  readonly roleId: string
  readonly policyEpoch: number | null
  readonly permissionsVersion: string
  readonly settlementVersion: string
  readonly asOfDate: string
  readonly sourceTimeUtc: string
  readonly balances: readonly CounterpartyCurrencyBalance[]
  readonly effectsCreated: 0
}

export interface CounterpartyBalanceGateState {
  readonly featureEnabled: boolean
  readonly placementEnabled: boolean
  readonly hasAppSeat: boolean
  readonly hasCapability: boolean
  readonly breakdownAllowed: boolean
  readonly permissionsVersion: string
  readonly disabledPlacementsByCompany?: Readonly<Record<string, readonly string[]>>
  readonly f1ReadOnlyProfile?: boolean
}

export interface CounterpartyBalanceReadRequest {
  readonly counterpartyCompanyRef: string
  readonly accountId: string
  readonly companyId: string
  readonly roleId: string
  readonly policyEpoch: number | null
  readonly permissionsVersion: string
  readonly asOfDate: string
  readonly timeoutMs: number
  readonly placementCode: typeof BALANCE_WIDGET_PLACEMENT_CODE
}

export interface CounterpartyBalanceReadPort {
  readBalance(
    request: CounterpartyBalanceReadRequest,
    signal: AbortSignal,
  ): Promise<CounterpartyBalanceSnapshot>
}

const persistedBalanceCache = new Map<string, CounterpartyBalanceSnapshot>()
let balanceCleanupRegistered = false

export function clearCounterpartyBalanceCache(): void {
  persistedBalanceCache.clear()
}

function ensureBalanceCleanupRegistered(): void {
  if (balanceCleanupRegistered) return
  balanceCleanupRegistered = true
  registerProtectedViewCleanup(() => {
    clearCounterpartyBalanceCache()
  })
}

export function formatBalanceMinor(minor: string | null | undefined, currency: string | null | undefined): string {
  if (!minor || !currency || !/^-?[0-9]+$/.test(minor) || !/^[A-Z]{3}$/.test(currency)) {
    return '—'
  }
  const value = BigInt(minor)
  const sign = value < 0n ? '−' : ''
  const abs = value < 0n ? -value : value
  const whole = abs / 100n
  const frac = (abs % 100n).toString().padStart(2, '0')
  return `${sign}${whole.toString()}.${frac} ${currency}`
}

/**
 * Sums breakdown items strictly within ONE currency using BigInt (zero float, zero cross-currency mixing).
 */
export function sumCurrencyBreakdownMinor(
  items: readonly CounterpartyBreakdownItem[],
  currency: string,
): { readonly totalMinor: string; readonly currencyMismatch: boolean } {
  let sum = 0n
  let currencyMismatch = false
  for (const item of items) {
    if (item.currency !== currency) {
      currencyMismatch = true
      continue
    }
    if (!/^-?[0-9]+$/.test(item.openMinor)) continue
    sum += BigInt(item.openMinor)
  }
  return { totalMinor: sum.toString(), currencyMismatch }
}

/**
 * Rejects stale/unsafe deep-link parameters targeting the breakdown widget (`Z311`).
 */
export function sanitizeBalanceWidgetDeepLink(
  rawUrl: string | null | undefined,
  expectedCompanyId: string | null,
): { readonly allowed: boolean; readonly reason: string | null } {
  if (!rawUrl) return { allowed: true, reason: null }
  const trimmed = rawUrl.trim()
  if (!trimmed.startsWith('/') || trimmed.startsWith('//') || /^[a-z][a-z0-9+.-]*:/i.test(trimmed)) {
    return { allowed: false, reason: 'unsafe_scheme' }
  }
  if (trimmed.includes('..') || /%2f|%5c/i.test(trimmed)) {
    return { allowed: false, reason: 'path_traversal' }
  }
  const qIndex = trimmed.indexOf('?')
  if (qIndex < 0) return { allowed: true, reason: null }
  const params = new URLSearchParams(trimmed.slice(qIndex + 1))
  const companyParam = params.get('company')
  if (companyParam && expectedCompanyId && companyParam !== expectedCompanyId) {
    return { allowed: false, reason: 'company_mismatch' }
  }
  if (params.has('token') || params.has('ticket') || params.has('assertion')) {
    return { allowed: false, reason: 'forbidden_token_param' }
  }
  return { allowed: true, reason: null }
}

export function evaluateBalanceWidgetGate(
  gate: CounterpartyBalanceGateState,
  companyId: string | null,
): { allowed: true } | { allowed: false; reasonCode: string; detail: string } {
  if (gate.f1ReadOnlyProfile === true) {
    return {
      allowed: false,
      reasonCode: 'aifina.placement_closed_in_f1',
      detail: 'Виджет остатка закрыт в профиле F1 только для чтения.',
    }
  }
  if (!gate.featureEnabled) {
    return {
      allowed: false,
      reasonCode: 'entitlements.tariff_feature_disabled',
      detail: `Функция тарифа "${BALANCE_WIDGET_MIN_TARIFF_FEATURE}" отключена.`,
    }
  }
  if (!gate.hasAppSeat) {
    return {
      allowed: false,
      reasonCode: 'entitlements.app_seat_required',
      detail: `Требуется персональное место "${BALANCE_WIDGET_REQUIRED_APP_SLOT}".`,
    }
  }
  if (!gate.hasCapability) {
    return {
      allowed: false,
      reasonCode: 'access.missing_capability',
      detail: `У активной роли нет права "${BALANCE_WIDGET_REQUIRED_CAPABILITY}".`,
    }
  }
  const disabledForCompany = companyId ? gate.disabledPlacementsByCompany?.[companyId] ?? [] : []
  if (!gate.placementEnabled || disabledForCompany.includes(BALANCE_WIDGET_PLACEMENT_CODE)) {
    return {
      allowed: false,
      reasonCode: 'vertical_host.placement_disabled',
      detail: `Размещение "${BALANCE_WIDGET_PLACEMENT_CODE}" отключено для текущей компании.`,
    }
  }
  if (!companyId) {
    return {
      allowed: false,
      reasonCode: 'construction.active_company_required',
      detail: 'Требуется выбранная организация.',
    }
  }
  return { allowed: true }
}
</script>

<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { FxFlex, FxTag, FxText } from '~/components/ui/controls'
import { useSessionStore } from '~/stores/session.store'

const props = withDefaults(
  defineProps<{
    companyTitle?: string
    counterpartyCompanyRef: string
    asOfDate?: string
    placementGate: CounterpartyBalanceGateState
    readPort: CounterpartyBalanceReadPort
    timeoutMs?: number
    nowMs?: () => number
    initialDeepLink?: string | null
    onReturnToCompany?: (counterpartyRef: string, reasonCode: string | null) => void
  }>(),
  {
    companyTitle: 'Компания',
    asOfDate: '2026-12-16',
    timeoutMs: BALANCE_WIDGET_TIMEOUT_MS,
    nowMs: () => Date.now(),
    initialDeepLink: null,
    onReturnToCompany: undefined,
  },
)

const session = useSessionStore()

type WidgetState = 'idle' | 'loading' | 'ready' | 'stale_delayed' | 'unavailable' | 'denied' | 'error'

const widgetState = shallowRef<WidgetState>('idle')
const snapshot = shallowRef<CounterpartyBalanceSnapshot | null>(null)
const expandedCurrency = ref<string | null>(null)
const delayMessage = shallowRef<string | null>(null)
const errorCode = shallowRef<string | null>(null)
const errorDetail = shallowRef<string | null>(null)
const errorHttpStatus = shallowRef<number | null>(null)
const activePermissionsVersion = ref<string>(props.placementGate.permissionsVersion)
const scrubbedNotice = ref(false)
const deepLinkRejectedReason = shallowRef<string | null>(null)

const companyHeadingRef = ref<HTMLElement | null>(null)
const expandButtonRefs = new Map<string, HTMLElement>()

let requestSeq = 0
let abortController: AbortController | null = null
let timeoutHandle: ReturnType<typeof setTimeout> | null = null
let activeScopeKey = ''
let unregisterCleanup: (() => void) | null = null

const currentScopeKey = computed(() =>
  JSON.stringify([
    session.activeAccountId,
    session.activeCompanyId,
    session.activeRoleId,
    session.policyEpoch,
    session.sessionEpoch,
    session.contextEpoch,
    props.counterpartyCompanyRef,
  ]),
)

const effectiveTimeoutMs = computed(() =>
  Math.min(BALANCE_WIDGET_TIMEOUT_MS, Math.max(1, props.timeoutMs)),
)

const visibleBalances = computed<readonly CounterpartyCurrencyBalance[]>(() => {
  if (widgetState.value === 'denied' || widgetState.value === 'unavailable' || widgetState.value === 'error') {
    return []
  }
  return snapshot.value?.balances ?? []
})

const expandedBalance = computed<CounterpartyCurrencyBalance | null>(() => {
  if (!props.placementGate.breakdownAllowed || !expandedCurrency.value) return null
  return visibleBalances.value.find((b) => b.currency === expandedCurrency.value) ?? null
})

const expandedBreakdownItems = computed<readonly CounterpartyBreakdownItem[]>(() => {
  if (!props.placementGate.breakdownAllowed || !expandedBalance.value) return []
  return (expandedBalance.value.breakdownItems ?? []).filter(
    (item) => item.currency === expandedBalance.value!.currency,
  )
})

const expandedSumCheck = computed(() => {
  if (!expandedBalance.value) return null
  return sumCurrencyBreakdownMinor(
    expandedBalance.value.breakdownItems ?? [],
    expandedBalance.value.currency,
  )
})

function computedAgeSeconds(sourceTimeUtc: string): number {
  const parsed = Date.parse(sourceTimeUtc)
  if (Number.isNaN(parsed)) return 0
  return Math.max(0, Math.floor((props.nowMs() - parsed) / 1000))
}

function currencyTooltip(bal: CounterpartyCurrencyBalance): string | undefined {
  if (widgetState.value === 'denied' || widgetState.value === 'unavailable' || widgetState.value === 'error') {
    return undefined
  }
  return `${bal.currency}: ${formatBalanceMinor(bal.openMinor, bal.currency)} · срез ${bal.settlementVersion} · ${bal.sourceTimeUtc}`
}

function setExpandButtonRef(currency: string, el: unknown): void {
  const domEl = el instanceof HTMLElement
    ? el
    : el && typeof el === 'object' && '$el' in el && (el as { $el?: unknown }).$el instanceof HTMLElement
      ? (el as { $el: HTMLElement }).$el
      : null
  if (domEl) {
    expandButtonRefs.set(currency, domEl)
  } else {
    expandButtonRefs.delete(currency)
  }
}

function clearTimer(): void {
  if (timeoutHandle !== null) {
    clearTimeout(timeoutHandle)
    timeoutHandle = null
  }
}

function abortInFlight(): void {
  clearTimer()
  if (abortController) {
    abortController.abort()
    abortController = null
  }
}

function scrubAllDataAndTooltips(): void {
  requestSeq++
  abortInFlight()
  snapshot.value = null
  expandedCurrency.value = null
  delayMessage.value = null
  clearCounterpartyBalanceCache()
  scrubbedNotice.value = true
}

function restoreCompanyFocus(preferredCurrency?: string): void {
  void nextTick(() => {
    if (preferredCurrency) {
      const btn = expandButtonRefs.get(preferredCurrency)
      if (btn && btn.isConnected) {
        btn.focus({ preventScroll: true })
        return
      }
    }
    const heading = companyHeadingRef.value
    if (heading && heading.isConnected) {
      heading.focus({ preventScroll: true })
    }
  })
}

function openBreakdown(currency: string): void {
  if (!props.placementGate.breakdownAllowed || widgetState.value === 'denied') return
  expandedCurrency.value = currency
}

function closeBreakdown(): void {
  const prev = expandedCurrency.value
  expandedCurrency.value = null
  restoreCompanyFocus(prev ?? undefined)
}

function returnToCompany(): void {
  expandedCurrency.value = null
  restoreCompanyFocus()
  props.onReturnToCompany?.(props.counterpartyCompanyRef, errorCode.value)
}

async function refreshBalance(): Promise<void> {
  const scopeSnapshot = currentScopeKey.value
  const seq = ++requestSeq
  abortInFlight()
  errorCode.value = null
  errorDetail.value = null
  errorHttpStatus.value = null
  delayMessage.value = null
  activePermissionsVersion.value = props.placementGate.permissionsVersion

  const linkCheck = sanitizeBalanceWidgetDeepLink(props.initialDeepLink, session.activeCompanyId)
  if (!linkCheck.allowed) {
    deepLinkRejectedReason.value = linkCheck.reason
  } else {
    deepLinkRejectedReason.value = null
  }

  const gate = evaluateBalanceWidgetGate(props.placementGate, session.activeCompanyId)
  if (!gate.allowed) {
    scrubAllDataAndTooltips()
    errorCode.value = gate.reasonCode
    errorDetail.value = gate.detail
    errorHttpStatus.value = 403
    widgetState.value = 'denied'
    return
  }

  if (!session.activeAccountId || !session.activeCompanyId || !session.activeRoleId) {
    scrubAllDataAndTooltips()
    errorCode.value = 'construction.active_company_required'
    errorDetail.value = 'Не выбран контекст организации или роли.'
    errorHttpStatus.value = 403
    widgetState.value = 'denied'
    return
  }

  // Retain previous authorized slice strictly within the SAME verified scope so delay >1500ms never shows fake zero.
  const cached = persistedBalanceCache.get(scopeSnapshot) ?? null
  if (cached) {
    snapshot.value = cached
  } else {
    snapshot.value = null
  }

  scrubbedNotice.value = false
  widgetState.value = 'loading'
  const controller = new AbortController()
  abortController = controller
  const timeoutBudget = effectiveTimeoutMs.value

  timeoutHandle = setTimeout(() => {
    if (seq !== requestSeq || controller.signal.aborted) return
    controller.abort()
    errorHttpStatus.value = 504
    errorCode.value = 'vertical_host.sdui_timeout_exceeded'
    if (cached && evaluateBalanceWidgetGate(props.placementGate, session.activeCompanyId).allowed) {
      snapshot.value = cached
      delayMessage.value = `Задержка ответа превысила ${timeoutBudget} мс — показан прежний разрешённый срез с давностью.`
      widgetState.value = 'stale_delayed'
    } else {
      snapshot.value = null
      expandedCurrency.value = null
      errorDetail.value = `Ответ источника не получен за ${timeoutBudget} мс (недоступно, без ложного нуля).`
      widgetState.value = 'unavailable'
    }
  }, timeoutBudget)

  try {
    const res = await props.readPort.readBalance(
      {
        counterpartyCompanyRef: props.counterpartyCompanyRef,
        accountId: session.activeAccountId,
        companyId: session.activeCompanyId,
        roleId: session.activeRoleId,
        policyEpoch: session.policyEpoch,
        permissionsVersion: props.placementGate.permissionsVersion,
        asOfDate: props.asOfDate,
        timeoutMs: timeoutBudget,
        placementCode: BALANCE_WIDGET_PLACEMENT_CODE,
      },
      controller.signal,
    )
    clearTimer()

    if (seq !== requestSeq || controller.signal.aborted || currentScopeKey.value !== scopeSnapshot) {
      return
    }

    const postGate = evaluateBalanceWidgetGate(props.placementGate, session.activeCompanyId)
    if (!postGate.allowed) {
      scrubAllDataAndTooltips()
      errorCode.value = postGate.reasonCode
      errorDetail.value = postGate.detail
      errorHttpStatus.value = 403
      widgetState.value = 'denied'
      return
    }

    // Never accept a response belonging to another company or counterparty.
    if (res.companyId !== session.activeCompanyId || res.counterpartyCompanyRef !== props.counterpartyCompanyRef) {
      scrubAllDataAndTooltips()
      errorCode.value = 'vertical_host.sdui_scope_mismatch'
      errorDetail.value = 'Ответ остатка не соответствует активной компании.'
      errorHttpStatus.value = 409
      widgetState.value = 'error'
      return
    }

    activePermissionsVersion.value = res.permissionsVersion
    snapshot.value = res
    persistedBalanceCache.set(scopeSnapshot, res)
    if (!props.placementGate.breakdownAllowed) {
      expandedCurrency.value = null
    }
    widgetState.value = 'ready'
  } catch (err) {
    clearTimer()
    if (seq !== requestSeq || controller.signal.aborted || currentScopeKey.value !== scopeSnapshot) {
      return
    }
    const typed = err as { status?: number; code?: string; message?: string; permissionsVersion?: string } | null
    const status = typeof typed?.status === 'number' ? typed.status : 503
    const code = typeof typed?.code === 'string' && typed.code ? typed.code : 'vertical_host.sdui_unavailable'
    if (typeof typed?.permissionsVersion === 'string' && typed.permissionsVersion) {
      activePermissionsVersion.value = typed.permissionsVersion
    }
    errorHttpStatus.value = status
    errorCode.value = code
    if (status === 401 || status === 403) {
      scrubAllDataAndTooltips()
      errorDetail.value = typed?.message || 'Доступ к остатку контрагента отозван.'
      widgetState.value = 'denied'
      return
    }
    if (status === 504 && cached) {
      snapshot.value = cached
      delayMessage.value = `Задержка ответа превысила ${timeoutBudget} мс — показан прежний разрешённый срез с давностью.`
      widgetState.value = 'stale_delayed'
      return
    }
    snapshot.value = null
    expandedCurrency.value = null
    errorDetail.value = typed?.message || 'Источник остатка недоступен.'
    widgetState.value = status === 503 || status === 504 ? 'unavailable' : 'error'
  }
}

function handlePageShow(event: PageTransitionEvent): void {
  if (!event.persisted) return
  scrubAllDataAndTooltips()
  void refreshBalance()
}

watch(
  () => [
    currentScopeKey.value,
    props.placementGate.featureEnabled,
    props.placementGate.placementEnabled,
    props.placementGate.hasAppSeat,
    props.placementGate.hasCapability,
    props.placementGate.breakdownAllowed,
    props.placementGate.f1ReadOnlyProfile,
    props.placementGate.permissionsVersion,
    props.placementGate.disabledPlacementsByCompany,
    props.initialDeepLink,
  ],
  () => {
    if (!props.placementGate.breakdownAllowed && expandedCurrency.value !== null) {
      expandedCurrency.value = null
    }
    const nextScope = currentScopeKey.value
    if (activeScopeKey && activeScopeKey !== nextScope) {
      scrubAllDataAndTooltips()
    }
    activeScopeKey = nextScope
    void refreshBalance()
  },
  { deep: true },
)

onMounted(() => {
  ensureBalanceCleanupRegistered()
  unregisterCleanup = registerProtectedViewCleanup(() => {
    scrubAllDataAndTooltips()
    widgetState.value = 'denied'
  })
  activeScopeKey = currentScopeKey.value
  if (typeof window !== 'undefined') {
    window.addEventListener('pageshow', handlePageShow)
  }
  void refreshBalance()
})

onBeforeUnmount(() => {
  requestSeq++
  abortInFlight()
  snapshot.value = null
  expandedCurrency.value = null
  if (unregisterCleanup) {
    unregisterCleanup()
    unregisterCleanup = null
  }
  if (typeof window !== 'undefined') {
    window.removeEventListener('pageshow', handlePageShow)
  }
})

defineExpose({
  refreshBalance,
  openBreakdown,
  closeBreakdown,
  returnToCompany,
  widgetState,
  expandedCurrency,
  scrubbedNotice,
  deepLinkRejectedReason,
  activePermissionsVersion,
})
</script>

<template>
  <section
    class="balance-widget"
    data-testid="counterparty-balance-widget"
    :data-placement-code="BALANCE_WIDGET_PLACEMENT_CODE"
    :data-widget-state="widgetState"
    :data-effects-created="0"
  >
    <FxFlex justify="space-between" align="center" wrap gap="xs">
      <h4
        ref="companyHeadingRef"
        tabindex="-1"
        class="balance-widget__title"
        data-testid="balance-company-heading"
      >
        {{ companyTitle }} · Расчёты
      </h4>
      <FxButton
        size="tiny"
        secondary
        data-testid="balance-refresh-btn"
        @click="refreshBalance"
      >
        Обновить
      </FxButton>
    </FxFlex>

    <FxAlert
      v-if="deepLinkRejectedReason"
      type="warning"
      title="Старая ссылка отклонена"
      data-testid="balance-stale-link-warning"
      :data-reason="deepLinkRejectedReason"
    >
      <FxText size="xs">Параметры ссылки не соответствуют текущему контексту и не применены.</FxText>
    </FxAlert>

    <FxAlert
      v-if="widgetState === 'denied'"
      type="warning"
      title="Остаток контрагента скрыт"
      data-testid="balance-widget-denied"
      :data-error-code="errorCode ?? ''"
      :data-permissions-version="activePermissionsVersion"
      :data-return-ref="counterpartyCompanyRef"
      data-effects-created="0"
    >
      <FxFlex direction="column" gap="xs">
        <FxText size="xs">{{ errorDetail }}</FxText>
        <FxText size="xs" muted>
          Код: {{ errorCode }} · Версия прав: {{ activePermissionsVersion }} · Эффектов: 0
        </FxText>
        <FxText v-if="scrubbedNotice" size="xs" muted data-testid="balance-scrubbed-notice">
          Прежний остаток, расшифровка и подсказки очищены.
        </FxText>
        <FxButton size="tiny" secondary data-testid="balance-return-company-btn" @click="returnToCompany">
          Вернуться в компанию
        </FxButton>
      </FxFlex>
    </FxAlert>

    <FxAlert
      v-else-if="widgetState === 'unavailable' || widgetState === 'error'"
      type="error"
      title="Источник остатка недоступен"
      data-testid="balance-widget-unavailable"
      :data-error-code="errorCode ?? ''"
      :data-http-status="errorHttpStatus ?? ''"
      :data-permissions-version="activePermissionsVersion"
      data-effects-created="0"
    >
      <FxFlex direction="column" gap="xs">
        <FxText size="xs">{{ errorDetail }}</FxText>
        <FxText size="xs" muted>
          Код: {{ errorCode }} · HTTP: {{ errorHttpStatus }} · Версия прав: {{ activePermissionsVersion }} · Эффектов: 0
        </FxText>
        <FxButton size="tiny" secondary data-testid="balance-return-company-btn" @click="returnToCompany">
          Вернуться в компанию
        </FxButton>
      </FxFlex>
    </FxAlert>

    <div v-else-if="visibleBalances.length > 0" class="balance-widget__content" data-testid="balance-content">
      <FxAlert
        v-if="widgetState === 'stale_delayed' && delayMessage"
        type="warning"
        title="Показан прежний разрешённый срез"
        data-testid="balance-delayed-banner"
      >
        <FxText size="xs">{{ delayMessage }}</FxText>
      </FxAlert>

      <FxText size="xs" muted data-testid="balance-source-meta">
        Срез {{ snapshot?.settlementVersion }} за {{ snapshot?.asOfDate }} ·
        Время источника: {{ snapshot?.sourceTimeUtc }}
      </FxText>

      <div
        v-for="bal in visibleBalances"
        :key="bal.currency"
        class="balance-widget__currency-row"
        :data-testid="`balance-row-${bal.currency}`"
        :data-currency="bal.currency"
        :data-open-minor="bal.openMinor"
        :title="currencyTooltip(bal)"
      >
        <FxFlex justify="space-between" align="center" gap="xs" wrap>
          <FxFlex gap="xs" align="center">
            <FxText size="sm" weight="medium" :data-testid="`balance-amount-${bal.currency}`">
              {{ formatBalanceMinor(bal.openMinor, bal.currency) }}
            </FxText>
            <FxTag size="small" type="info" :data-testid="`balance-age-${bal.currency}`">
              Давность: {{ Math.max(bal.stalenessSeconds, computedAgeSeconds(bal.sourceTimeUtc)) }} с
            </FxTag>
          </FxFlex>
          <FxButton
            v-if="placementGate.breakdownAllowed"
            :ref="(el: unknown) => setExpandButtonRef(bal.currency, el)"
            size="tiny"
            secondary
            :data-testid="`balance-expand-btn-${bal.currency}`"
            @click="openBreakdown(bal.currency)"
          >
            Из чего сложился остаток
          </FxButton>
        </FxFlex>
      </div>

      <div
        v-if="expandedBalance && placementGate.breakdownAllowed"
        class="balance-widget__breakdown"
        data-testid="balance-breakdown-panel"
        :data-currency="expandedBalance.currency"
      >
        <FxFlex justify="space-between" align="center" gap="xs">
          <FxText size="xs" weight="medium">
            Состав остатка ({{ expandedBalance.currency }}) · {{ expandedBalance.sourceTimeUtc }}
          </FxText>
          <FxButton
            size="tiny"
            secondary
            data-testid="balance-breakdown-close-btn"
            @click="closeBreakdown"
          >
            Назад к компании
          </FxButton>
        </FxFlex>
        <div
          v-for="item in expandedBreakdownItems"
          :key="item.invoiceId"
          class="balance-widget__breakdown-item"
          :data-testid="`balance-breakdown-item-${item.invoiceId}`"
        >
          <FxText size="xs">
            Счёт №{{ item.number }} · {{ formatBalanceMinor(item.openMinor, item.currency) }} · {{ item.settlementState }}
          </FxText>
        </div>
        <FxText v-if="expandedSumCheck" size="xs" muted data-testid="balance-breakdown-sum">
          Итого ({{ expandedBalance.currency }}): {{ formatBalanceMinor(expandedSumCheck.totalMinor, expandedBalance.currency) }}
        </FxText>
      </div>
    </div>

    <FxText v-else-if="widgetState === 'loading'" size="xs" muted data-testid="balance-loading">
      Загрузка остатка…
    </FxText>
  </section>
</template>

<style scoped>
.balance-widget {
  display: flex;
  flex-direction: column;
  gap: 8px;
  min-width: 0;
}
.balance-widget__title {
  margin: 0;
  font-size: var(--text-sm);
  font-weight: 600;
}
.balance-widget__title:focus {
  outline: 2px solid var(--color-focus);
  outline-offset: 2px;
}
.balance-widget__content,
.balance-widget__breakdown {
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.balance-widget__currency-row {
  padding: 6px 8px;
  border: 1px solid var(--color-border);
  border-radius: 6px;
}
.balance-widget__breakdown {
  padding: 8px;
  border: 1px dashed var(--color-border);
  border-radius: 6px;
}
</style>
