<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxEmptyState from '~/components/ui/FxEmptyState.vue'
import { FxTag } from '~/components/ui/controls'
import AttributionTable, { type AttributionItem } from './AttributionTable.vue'
import {
  DEFAULT_ATTRIBUTION_WINDOW_DAYS,
  DELIVERY_STATE_ORDER,
  MARKETING_CHANNEL_LABELS,
  buildDeliveryReasonLabel,
  buildDeliveryStateLabel,
  buildDiagnosticLabel,
  buildExclusionReasonLabel,
  computeCampaignRecipientStats,
  computeStageConversionLabel,
  extractReportReconciliation,
  formatCurrencyAmounts,
  type CampaignAttributionDiagnostic,
  type CampaignDeliveryState,
  type CampaignReportFilters,
  type MarketingChannel,
  type SegmentEvaluationResult,
} from './marketingRequest'

export interface CampaignDeliveryItem {
  id: string
  recipientId: string
  attemptId: string | null
  state: CampaignDeliveryState
  reason: string | null
  checkedAt: string | null
}

export interface CampaignAttributionReport {
  attempts: number
  deliveries: number
  opens: number | null
  opensLabel?: string
  clicks: number
  uniqueRecipients: number
  requests: number
  deals: number
  revenueByCurrency?: Record<string, number>
  items: AttributionItem[]
  nextCursor?: string | null
  diagnostics?: CampaignAttributionDiagnostic[]
  filters?: {
    from?: string | null
    until?: string | null
    channel?: string | null
  }
}

const props = withDefaults(
  defineProps<{
    items: CampaignDeliveryItem[]
    summary: Record<string, number>
    attribution?: CampaignAttributionReport | null
    showAmounts?: boolean
    evaluation?: SegmentEvaluationResult | null
    campaignId?: string | null
    campaignName?: string
    apiConnected?: boolean
    demoMode?: boolean
    forbidden?: boolean
    loading?: boolean
    errorMessage?: string
    errorStatus?: number | null
    scopeKey?: string
    filters?: Partial<CampaignReportFilters>
    hasMoreDeliveries?: boolean
    hasMoreAttribution?: boolean
    deliveriesNextCursor?: string | null
    attributionNextCursor?: string | null
    attributionWindowDays?: number
    selectedState?: 'all' | CampaignDeliveryState
  }>(),
  {
    attribution: null,
    showAmounts: false,
    evaluation: null,
    campaignId: null,
    campaignName: '',
    apiConnected: true,
    demoMode: false,
    forbidden: false,
    loading: false,
    errorMessage: '',
    errorStatus: null,
    scopeKey: '',
    filters: undefined,
    hasMoreDeliveries: false,
    hasMoreAttribution: false,
    deliveriesNextCursor: null,
    attributionNextCursor: null,
    attributionWindowDays: DEFAULT_ATTRIBUTION_WINDOW_DAYS,
    selectedState: 'all',
  },
)

const emit = defineEmits<{
  retryFailed: [failedAttemptIds: string[]]
  retry: []
  filterChange: [filters: CampaignReportFilters]
  loadMoreDeliveries: [cursor: string]
  loadMoreAttribution: [cursor: string]
}>()

const fromFilter = ref(props.filters?.from ?? '')
const untilFilter = ref(props.filters?.until ?? '')
const channelFilter = ref<'all' | MarketingChannel>(props.filters?.channel ?? 'all')
const stateFilter = ref<'all' | CampaignDeliveryState>(props.selectedState)
const detailsExpanded = ref(true)
const retryNotice = ref('')

watch(
  () => props.filters,
  (next) => {
    if (!next) return
    if (next.from !== undefined) fromFilter.value = next.from
    if (next.until !== undefined) untilFilter.value = next.until
    if (next.channel !== undefined) channelFilter.value = next.channel
  },
  { deep: true },
)

watch(
  () => props.selectedState,
  (val) => {
    stateFilter.value = val
  },
)

watch(
  () => props.scopeKey,
  () => {
    fromFilter.value = props.filters?.from ?? ''
    untilFilter.value = props.filters?.until ?? ''
    channelFilter.value = props.filters?.channel ?? 'all'
    stateFilter.value = 'all'
    detailsExpanded.value = true
    retryNotice.value = ''
  },
)

watch(
  () => props.campaignId,
  () => {
    retryNotice.value = ''
  },
)

const isForbidden = computed(() => props.forbidden || props.errorStatus === 403)
const isBlocked = computed(() => isForbidden.value || !props.apiConnected)

const headerTagLabel = computed(() => {
  if (isForbidden.value) return 'Доступ запрещён (403)'
  if (!props.apiConnected) return 'API не подключён · нет данных'
  if (props.demoMode) return 'Демо · без реальной отправки'
  return 'Записанные факты доставки'
})

const headerTagType = computed<'error' | 'warning' | 'info'>(() => {
  if (isForbidden.value) return 'error'
  if (!props.apiConnected) return 'warning'
  return 'info'
})

const normalizedSummary = computed<Array<{ key: string; label: string; count: number; isUncertain: boolean; isFailed: boolean }>>(() => {
  const seen = new Set<string>()
  const rows: Array<{ key: string; label: string; count: number; isUncertain: boolean; isFailed: boolean }> = []

  for (const key of DELIVERY_STATE_ORDER) {
    if (key in props.summary) {
      seen.add(key)
      rows.push({
        key,
        label: buildDeliveryStateLabel(key),
        count: Number.isFinite(props.summary[key]) ? Number(props.summary[key]) : 0,
        isUncertain: key === 'uncertain',
        isFailed: key === 'failed',
      })
    }
  }
  for (const [key, value] of Object.entries(props.summary)) {
    if (seen.has(key)) continue
    rows.push({
      key,
      label: buildDeliveryStateLabel(key),
      count: Number.isFinite(value) ? Number(value) : 0,
      isUncertain: key === 'uncertain',
      isFailed: key === 'failed',
    })
  }
  return rows
})

const visibleItems = computed(() => {
  if (isBlocked.value) return []
  if (stateFilter.value === 'all') return props.items
  return props.items.filter((item) => item.state === stateFilter.value)
})

const failedRetryableIds = computed(() =>
  props.items
    .filter((item) => item.state === 'failed' && item.attemptId !== null)
    .map((item) => item.attemptId as string),
)

const uncertainCount = computed(() =>
  isBlocked.value ? 0 : props.items.filter((item) => item.state === 'uncertain').length,
)

const canRetryFailed = computed(
  () =>
    !props.demoMode &&
    !isForbidden.value &&
    props.apiConnected &&
    !props.loading &&
    failedRetryableIds.value.length > 0,
)

const segmentStats = computed(() => computeCampaignRecipientStats(props.evaluation))

const excludedByReason = computed(() => {
  if (!props.evaluation) return []
  const counts = new Map<string, number>()
  for (const item of props.evaluation.excluded) {
    const label = buildExclusionReasonLabel(item.reason, item.detail)
    counts.set(label, (counts.get(label) ?? 0) + 1)
  }
  return Array.from(counts.entries()).map(([label, count]) => ({ label, count }))
})

const reconciliation = computed(() =>
  extractReportReconciliation({
    items: props.items,
    summary: props.summary,
    isDeliveryPaginated: props.hasMoreDeliveries || Boolean(props.deliveriesNextCursor),
    attribution: props.attribution,
    isAttributionPaginated: props.hasMoreAttribution || Boolean(props.attributionNextCursor ?? props.attribution?.nextCursor),
  }),
)

const opensDisplay = computed(() => {
  if (!props.attribution) return 'нет данных'
  if (props.attribution.opens === null || props.attribution.opens === undefined) {
    return props.attribution.opensLabel ?? 'нет данных'
  }
  return props.attribution.opensLabel ?? String(props.attribution.opens)
})

const revenueVisible = computed(
  () => Boolean(!isForbidden.value && props.showAmounts && props.attribution?.revenueByCurrency !== undefined),
)

const deliveryRateLabel = computed(() =>
  props.attribution
    ? computeStageConversionLabel(props.attribution.deliveries, props.attribution.attempts)
    : 'нет данных',
)

const uniqueClickRateLabel = computed(() =>
  props.attribution
    ? computeStageConversionLabel(props.attribution.uniqueRecipients, props.attribution.deliveries)
    : 'нет данных',
)

const requestRateLabel = computed(() =>
  props.attribution
    ? computeStageConversionLabel(props.attribution.requests, props.attribution.uniqueRecipients)
    : 'нет данных',
)

const dealRateLabel = computed(() =>
  props.attribution
    ? computeStageConversionLabel(props.attribution.deals, props.attribution.requests)
    : 'нет данных',
)

const channelOptions = computed(() => [
  { value: 'all' as const, label: 'Все каналы' },
  ...(Object.keys(MARKETING_CHANNEL_LABELS) as MarketingChannel[]).map((value) => ({
    value,
    label: MARKETING_CHANNEL_LABELS[value],
  })),
])

const stateFilterOptions = computed(() => [
  { value: 'all' as const, label: 'Все состояния' },
  ...DELIVERY_STATE_ORDER.map((value) => ({
    value,
    label: buildDeliveryStateLabel(value),
  })),
])

const effectiveAttributionCursor = computed(
  () => props.attributionNextCursor ?? props.attribution?.nextCursor ?? null,
)

const hasRepeatedClicks = computed(
  () => Boolean(props.attribution && props.attribution.clicks > props.attribution.uniqueRecipients),
)

function stateTagType(state: CampaignDeliveryState): 'success' | 'error' | 'warning' | 'info' | 'default' {
  if (state === 'confirmed') return 'success'
  if (state === 'failed') return 'error'
  if (state === 'uncertain') return 'warning'
  if (state === 'accepted') return 'info'
  return 'default'
}

function formatDate(value: string | null): string {
  if (!value) return '—'
  const parsed = new Date(value)
  if (Number.isNaN(parsed.getTime())) return value
  return parsed.toLocaleString('ru-RU')
}

function onRetryFailed(): void {
  if (props.demoMode || isForbidden.value || !props.apiConnected) {
    return
  }
  const failedIds = failedRetryableIds.value
  if (failedIds.length === 0) {
    retryNotice.value = 'Нет подтверждённых отказов с попыткой для повтора.'
    return
  }
  retryNotice.value = `Запрошен повтор для ${failedIds.length} подтверждённых отказов.`
  emit('retryFailed', failedIds)
}

function applyFilters(): void {
  if (isForbidden.value || !props.apiConnected) return
  emit('filterChange', {
    from: fromFilter.value.trim(),
    until: untilFilter.value.trim(),
    channel: channelFilter.value,
    windowDays: props.attributionWindowDays,
  })
}

function resetFilters(): void {
  fromFilter.value = ''
  untilFilter.value = ''
  channelFilter.value = 'all'
  stateFilter.value = 'all'
  if (!isForbidden.value && props.apiConnected) {
    emit('filterChange', {
      from: '',
      until: '',
      channel: 'all',
      windowDays: props.attributionWindowDays,
    })
  }
}
</script>

<template>
  <section
    class="campaign-report"
    aria-label="Отчёт кампании и аналитика продаж"
    :data-state="isForbidden ? 'forbidden' : !apiConnected ? 'disconnected' : loading ? 'loading' : errorMessage ? 'error' : 'ready'"
  >
    <header class="campaign-report__header">
      <div>
        <h2>Отчёт кампании и аналитика продаж</h2>
        <p class="campaign-report__subtitle">
          <template v-if="campaignName">Кампания: <strong>{{ campaignName }}</strong> · </template>
          Окно атрибуции: <strong>{{ attributionWindowDays }} дн.</strong>
          · Неизвестный исход и отсутствие данных не приравниваются к нулевым продажам.
        </p>
      </div>
      <div class="campaign-report__header-tags">
        <FxTag :type="headerTagType" size="small" :bordered="false">
          {{ headerTagLabel }}
        </FxTag>
      </div>
    </header>

    <FxEmptyState
      v-if="isForbidden"
      variant="forbidden"
      title="Доступ к отчёту кампании запрещён"
      description="Сервер отклонил запрос с кодом 403. Сводка, статусы доставки, состав сегмента, воронка и выручка скрыты."
    />

    <template v-else>
      <FxAlert
        v-if="!apiConnected"
        type="warning"
        title="API маркетинга не подключён — нет данных"
      >
        Отчёт доставки, подтверждённые переходы и атрибуция продаж недоступны без подключённого сервиса маркетинга.
        Это состояние означает отсутствие данных, а не нулевую доставку или нулевые продажи.
      </FxAlert>

      <FxAlert
        v-if="demoMode"
        type="info"
        title="Демо-режим: реальная рассылка отключена"
      >
        Отчёт показывает только записанные факты или данные имитатора. Повторная отправка отказов и живой транспорт заблокированы.
      </FxAlert>

      <FxAlert
        v-if="errorMessage"
        type="error"
        title="Ошибка загрузки отчёта кампании"
      >
        <div class="campaign-report__error">
          <span>{{ errorMessage }}</span>
          <FxButton size="small" secondary :disabled="loading" @click="emit('retry')">
            Повторить
          </FxButton>
        </div>
      </FxAlert>

      <div v-if="apiConnected" class="campaign-report__filters" aria-label="Фильтры периода и канала">
        <label class="campaign-report__field">
          <span>Период с</span>
          <input v-model="fromFilter" type="date" name="reportFrom" />
        </label>
        <label class="campaign-report__field">
          <span>Период по</span>
          <input v-model="untilFilter" type="date" name="reportUntil" />
        </label>
        <label class="campaign-report__field">
          <span>Канал / источник</span>
          <select v-model="channelFilter" name="reportChannel">
            <option v-for="opt in channelOptions" :key="opt.value" :value="opt.value">
              {{ opt.label }}
            </option>
          </select>
        </label>
        <label class="campaign-report__field">
          <span>Этап доставки</span>
          <select v-model="stateFilter" name="reportDeliveryState">
            <option v-for="opt in stateFilterOptions" :key="opt.value" :value="opt.value">
              {{ opt.label }}
            </option>
          </select>
        </label>
        <div class="campaign-report__filter-actions">
          <FxButton size="small" secondary :disabled="loading" @click="applyFilters">
            Применить
          </FxButton>
          <FxButton size="small" quaternary :disabled="loading" @click="resetFilters">
            Сбросить
          </FxButton>
        </div>
      </div>

      <section class="campaign-report__block" aria-label="Состав сегмента и исключения">
        <h3>Состав сегмента и причины исключений</h3>
        <template v-if="apiConnected && evaluation">
          <dl class="campaign-report__metrics">
            <div>
              <dt>Всего кандидатов</dt>
              <dd>{{ evaluation.summary.totalCandidates }}</dd>
            </div>
            <div>
              <dt>Доступны к отправке</dt>
              <dd>{{ segmentStats.eligibleCount }}</dd>
            </div>
            <div>
              <dt>Дубли адресов</dt>
              <dd>{{ segmentStats.duplicateCount }}</dd>
            </div>
            <div>
              <dt>Исключены</dt>
              <dd>{{ segmentStats.excludedCount }}</dd>
            </div>
            <div>
              <dt>Отозвано согласие</dt>
              <dd>{{ segmentStats.revokedCount }}</dd>
            </div>
            <div>
              <dt>Подавлено (отписка/жалоба)</dt>
              <dd>{{ segmentStats.suppressedCount }}</dd>
            </div>
            <div>
              <dt>Нет канала связи</dt>
              <dd>{{ segmentStats.missingChannelCount }}</dd>
            </div>
            <div>
              <dt>Нет согласия</dt>
              <dd>{{ segmentStats.noConsentCount }}</dd>
            </div>
          </dl>
          <ul v-if="excludedByReason.length > 0" class="campaign-report__reasons">
            <li v-for="entry in excludedByReason" :key="entry.label">
              <span>{{ entry.label }}</span>
              <strong>{{ entry.count }}</strong>
            </li>
          </ul>
        </template>
        <p v-else class="campaign-report__no-data">
          Состав сегмента не рассчитан (нет данных). Охват и число исключённых не вычисляются на клиенте без расчёта сервера.
        </p>
      </section>

      <section class="campaign-report__block" aria-label="Этапы отправки">
        <div class="campaign-report__block-head">
          <h3>Этапы отправки и причины ошибок</h3>
          <div class="campaign-report__retry-wrap">
            <button
              type="button"
              class="campaign-report__retry-btn"
              :disabled="!canRetryFailed"
              :title="demoMode ? 'В демо-режиме повторная отправка отключена' : 'Повторяются только подтверждённые отказы с ID попытки'"
              @click="onRetryFailed"
            >
              Повторить подтверждённые отказы (Retry Confirmed Failed Only)
            </button>
          </div>
        </div>

        <p v-if="retryNotice" class="campaign-report__notice">{{ retryNotice }}</p>
        <p v-if="demoMode" class="campaign-report__hint">
          В демо-режиме повторная отправка заблокирована.
        </p>
        <p v-if="uncertainCount > 0" class="campaign-report__uncertain-note">
          Обнаружены записи с неизвестным исходом ({{ uncertainCount }}): они не считаются доставленными и исключены из автоматического повтора до сверки с провайдером.
        </p>

        <dl v-if="apiConnected" class="campaign-report__metrics summary">
          <div
            v-for="entry in normalizedSummary"
            :key="entry.key"
            :class="{
              'is-uncertain': entry.isUncertain && entry.count > 0,
              'is-failed': entry.isFailed && entry.count > 0,
            }"
          >
            <dt>{{ entry.label }}</dt>
            <dd>{{ entry.count }}</dd>
          </div>
        </dl>
        <p v-else class="campaign-report__no-data">
          Сводка доставки недоступна (нет данных).
        </p>

        <FxAlert
          v-if="apiConnected && reconciliation.hasMismatch"
          type="warning"
          title="Требуется сверка итогов отчёта"
        >
          <ul class="campaign-report__warnings">
            <li v-for="warning in reconciliation.warnings" :key="warning">{{ warning }}</li>
          </ul>
        </FxAlert>

        <template v-if="apiConnected">
          <div class="campaign-report__desktop-table">
            <table>
              <thead>
                <tr>
                  <th>Получатель</th>
                  <th>Попытка</th>
                  <th>Состояние</th>
                  <th>Причина</th>
                  <th>Проверено</th>
                </tr>
              </thead>
              <tbody>
                <tr v-if="loading && visibleItems.length === 0">
                  <td colspan="5" class="campaign-report__empty">Загрузка статусов доставки…</td>
                </tr>
                <tr v-else-if="visibleItems.length === 0">
                  <td colspan="5" class="campaign-report__empty">
                    {{ stateFilter === 'all' ? 'Записей о доставке пока нет.' : 'Нет записей с выбранным состоянием.' }}
                  </td>
                </tr>
                <tr v-for="item in visibleItems" :key="item.id">
                  <td><code>{{ item.recipientId }}</code></td>
                  <td><code>{{ item.attemptId ?? '—' }}</code></td>
                  <td>
                    <FxTag :type="stateTagType(item.state)" size="small" :bordered="false">
                      {{ buildDeliveryStateLabel(item.state) }}
                    </FxTag>
                  </td>
                  <td>{{ buildDeliveryReasonLabel(item.reason) }}</td>
                  <td>{{ formatDate(item.checkedAt) }}</td>
                </tr>
              </tbody>
            </table>
          </div>

          <div class="campaign-report__mobile-list" aria-label="Этапы отправки (список)">
            <p v-if="loading && visibleItems.length === 0" class="campaign-report__empty">
              Загрузка статусов доставки…
            </p>
            <p v-else-if="visibleItems.length === 0" class="campaign-report__empty">
              {{ stateFilter === 'all' ? 'Записей о доставке пока нет.' : 'Нет записей с выбранным состоянием.' }}
            </p>
            <article v-for="item in visibleItems" :key="`m-${item.id}`" class="campaign-report__card">
              <div class="campaign-report__card-top">
                <FxTag :type="stateTagType(item.state)" size="small" :bordered="false">
                  {{ buildDeliveryStateLabel(item.state) }}
                </FxTag>
                <span class="campaign-report__card-date">{{ formatDate(item.checkedAt) }}</span>
              </div>
              <dl class="campaign-report__card-grid">
                <div><dt>Получатель</dt><dd><code>{{ item.recipientId }}</code></dd></div>
                <div><dt>Попытка</dt><dd><code>{{ item.attemptId ?? '—' }}</code></dd></div>
                <div><dt>Причина</dt><dd>{{ buildDeliveryReasonLabel(item.reason) }}</dd></div>
              </dl>
            </article>
          </div>

          <div v-if="deliveriesNextCursor" class="campaign-report__pager">
            <FxButton
              size="small"
              secondary
              :disabled="loading"
              @click="emit('loadMoreDeliveries', deliveriesNextCursor)"
            >
              Загрузить ещё доставки
            </FxButton>
          </div>
        </template>
      </section>

      <section v-if="attribution && apiConnected" class="campaign-report__block campaign-attribution" aria-label="Воронка атрибуции кампании">
        <div class="campaign-report__block-head">
          <div>
            <h3>Воронка атрибуции и конверсия</h3>
            <p class="campaign-report__hint">
              Повторный клик того же получателя увеличивает число кликов, но не число уникальных перешедших.
              <template v-if="hasRepeatedClicks">
                Зафиксированы повторные клики: {{ attribution.clicks - attribution.uniqueRecipients }}.
              </template>
            </p>
          </div>
          <FxButton size="small" quaternary @click="detailsExpanded = !detailsExpanded">
            {{ detailsExpanded ? 'Скрыть детали' : 'Показать детали' }}
          </FxButton>
        </div>

        <dl class="campaign-report__funnel funnel">
          <div>
            <dt>Попытки отправки</dt>
            <dd>{{ attribution.attempts }}</dd>
            <span class="campaign-report__rate">База расчёта</span>
          </div>
          <div>
            <dt>Доставлено</dt>
            <dd>{{ attribution.deliveries }}</dd>
            <span class="campaign-report__rate">{{ deliveryRateLabel }}</span>
          </div>
          <div>
            <dt>Открытия</dt>
            <dd>{{ opensDisplay }}</dd>
            <span class="campaign-report__rate">Учёт открытий отключён</span>
          </div>
          <div>
            <dt>Подтверждённые клики</dt>
            <dd>{{ attribution.clicks }}</dd>
            <span class="campaign-report__rate">Всего событий</span>
          </div>
          <div>
            <dt>Уникальные перешедшие (Unique Clicked Recipients)</dt>
            <dd>{{ attribution.uniqueRecipients }}</dd>
            <span class="campaign-report__rate">{{ uniqueClickRateLabel }} от доставленных</span>
          </div>
          <div>
            <dt>Атрибутированные заявки</dt>
            <dd>{{ attribution.requests }}</dd>
            <span class="campaign-report__rate">{{ requestRateLabel }} от уникальных</span>
          </div>
          <div>
            <dt>Выигранные сделки</dt>
            <dd>{{ attribution.deals }}</dd>
            <span class="campaign-report__rate">{{ dealRateLabel }} от заявок</span>
          </div>
          <div v-if="revenueVisible">
            <dt>Выручка по валютам</dt>
            <dd>{{ formatCurrencyAmounts(attribution.revenueByCurrency) }}</dd>
            <span class="campaign-report__rate">По подтверждённым сделкам</span>
          </div>
        </dl>

        <FxAlert
          v-if="attribution.diagnostics && attribution.diagnostics.length > 0"
          type="info"
          title="Диагностика атрибуции"
        >
          <ul class="campaign-report__warnings">
            <li v-for="(diag, idx) in attribution.diagnostics" :key="`${diag.code}-${idx}`">
              {{ buildDiagnosticLabel(diag) }}
            </li>
          </ul>
        </FxAlert>

        <AttributionTable
          v-if="detailsExpanded"
          :items="attribution.items"
          :show-amounts="revenueVisible"
          :forbidden="isForbidden"
          :api-connected="apiConnected"
          :loading="loading"
          :attribution-window-days="attributionWindowDays"
          :active-channel="channelFilter"
          :active-from="fromFilter"
          :active-until="untilFilter"
          :next-cursor="effectiveAttributionCursor"
          :total-requests="attribution.requests"
          :total-deals="attribution.deals"
          @retry="emit('retry')"
          @load-more="(cursor) => emit('loadMoreAttribution', cursor)"
        />
      </section>

      <section v-else-if="apiConnected" class="campaign-report__block campaign-attribution" aria-label="Воронка атрибуции кампании">
        <h3>Воронка атрибуции и конверсия</h3>
        <p class="campaign-report__no-data">
          Данные атрибуции ещё не загружены (нет данных). Отсутствие отчёта не означает нулевые переходы, заявки или продажи.
        </p>
      </section>
    </template>
  </section>
</template>

<style scoped lang="scss">
.campaign-report {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
  min-width: 0;
  padding: var(--spacing-md);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-surface);
}

.campaign-report__header {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--spacing-xs);

  h2 {
    margin: 0;
    font-size: var(--text-base);
    color: var(--color-text);
  }
}

.campaign-report__subtitle {
  margin: 2px 0 0;
  font-size: var(--text-xs, 12px);
  color: var(--color-text-muted);
}

.campaign-report__header-tags {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-xs);
}

.campaign-report__error {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-xs);
}

.campaign-report__filters {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  gap: var(--spacing-sm);
  padding: var(--spacing-sm);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-surface-muted, var(--color-surface));
}

.campaign-report__field {
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: var(--text-xs, 12px);
  color: var(--color-text-muted);

  input,
  select {
    min-width: 150px;
    padding: 6px 8px;
    border: 1px solid var(--color-border);
    border-radius: var(--radius-sm, 6px);
    background: var(--color-surface);
    color: var(--color-text);
    font-size: var(--text-xs, 12px);
  }
}

.campaign-report__filter-actions {
  display: flex;
  gap: var(--spacing-xs);
}

.campaign-report__block {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
  padding-top: var(--spacing-sm);
  border-top: 1px solid var(--color-border);

  h3 {
    margin: 0;
    font-size: var(--text-sm, 14px);
    color: var(--color-text);
  }
}

.campaign-report__block-head {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--spacing-xs);
}

.campaign-report__retry-btn {
  padding: 6px 12px;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm, 6px);
  background: var(--color-surface);
  color: var(--color-text);
  font-size: var(--text-xs, 12px);
  cursor: pointer;

  &:disabled {
    opacity: 0.55;
    cursor: not-allowed;
  }
}

.campaign-report__hint,
.campaign-report__notice,
.campaign-report__no-data {
  margin: 0;
  font-size: var(--text-xs, 12px);
  color: var(--color-text-muted);
}

.campaign-report__uncertain-note {
  margin: 0;
  padding: 8px 10px;
  border-radius: var(--radius-sm, 6px);
  background: var(--color-warning-subtle, rgba(245, 158, 11, 0.12));
  color: var(--color-text);
  font-size: var(--text-xs, 12px);
}

.campaign-report__metrics,
.campaign-report__funnel {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
  gap: var(--spacing-xs);
  margin: 0;

  > div {
    display: flex;
    flex-direction: column;
    gap: 2px;
    padding: 8px 10px;
    border: 1px solid var(--color-border);
    border-radius: var(--radius-sm, 6px);
    background: var(--color-surface-muted, var(--color-surface));
  }

  > div.is-uncertain {
    border-color: var(--color-warning, #d97706);
  }

  > div.is-failed {
    border-color: var(--color-error, #dc2626);
  }

  dt {
    font-size: 11px;
    color: var(--color-text-muted);
  }

  dd {
    margin: 0;
    font-size: var(--text-base);
    font-weight: 600;
    color: var(--color-text);
  }
}

.campaign-report__rate {
  font-size: 11px;
  color: var(--color-text-muted);
}

.campaign-report__reasons {
  display: flex;
  flex-direction: column;
  gap: 4px;
  margin: 0;
  padding: 0;
  list-style: none;
  font-size: var(--text-xs, 12px);

  li {
    display: flex;
    justify-content: space-between;
    padding: 4px 8px;
    border-bottom: 1px solid var(--color-border);
  }
}

.campaign-report__warnings {
  margin: 0;
  padding-left: 18px;
  font-size: var(--text-xs, 12px);
}

.campaign-report__desktop-table {
  overflow-x: auto;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);

  table {
    width: 100%;
    border-collapse: collapse;
    font-size: var(--text-xs, 12px);
  }

  th,
  td {
    padding: 8px 10px;
    border-bottom: 1px solid var(--color-border);
    text-align: left;
    vertical-align: top;
  }

  th {
    font-weight: 600;
    color: var(--color-text-muted);
    background: var(--color-surface-muted, var(--color-surface));
    white-space: nowrap;
  }

  tbody tr:last-child td {
    border-bottom: none;
  }

  code {
    font-size: 11px;
    word-break: break-all;
  }
}

.campaign-report__empty {
  margin: 0;
  padding: var(--spacing-md);
  text-align: center;
  font-size: var(--text-xs, 12px);
  color: var(--color-text-muted);
}

.campaign-report__mobile-list {
  display: none;
  flex-direction: column;
  gap: var(--spacing-xs);
}

.campaign-report__card {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
  padding: var(--spacing-sm);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-surface);
}

.campaign-report__card-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-xs);
}

.campaign-report__card-date {
  font-size: 11px;
  color: var(--color-text-muted);
}

.campaign-report__card-grid {
  display: grid;
  grid-template-columns: 1fr;
  gap: 4px;
  margin: 0;
  font-size: var(--text-xs, 12px);

  dt {
    font-size: 11px;
    color: var(--color-text-muted);
  }

  dd {
    margin: 0;
    word-break: break-all;
  }
}

.campaign-report__pager {
  display: flex;
  justify-content: flex-start;
}

@include fx-respond-below($bp-mobile) {
  .campaign-report {
    padding: var(--spacing-sm);
  }

  .campaign-report__filters {
    flex-direction: column;
    align-items: stretch;
  }

  .campaign-report__field input,
  .campaign-report__field select {
    min-width: 0;
    width: 100%;
  }

  .campaign-report__desktop-table {
    display: none;
  }

  .campaign-report__mobile-list {
    display: flex;
  }

  .campaign-report__funnel {
    grid-template-columns: 1fr;
  }
}
</style>
