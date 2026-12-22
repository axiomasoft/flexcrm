<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxEmptyState from '~/components/ui/FxEmptyState.vue'
import { FxTag } from '~/components/ui/controls'
import {
  DEFAULT_ATTRIBUTION_WINDOW_DAYS,
  buildChannelLabel,
  formatCurrencyAmounts,
  type MarketingChannel,
} from './marketingRequest'

export interface AttributionItem {
  requestId: string
  campaignRecipientId: string
  clickReceiptId: string
  attributedAt: string
  wonDeals: number
  amountByCurrency?: Record<string, number>
}

const props = withDefaults(
  defineProps<{
    items: AttributionItem[]
    showAmounts?: boolean
    forbidden?: boolean
    apiConnected?: boolean
    loading?: boolean
    errorMessage?: string
    attributionWindowDays?: number
    activeChannel?: 'all' | MarketingChannel
    activeFrom?: string
    activeUntil?: string
    nextCursor?: string | null
    totalRequests?: number | null
    totalDeals?: number | null
  }>(),
  {
    showAmounts: false,
    forbidden: false,
    apiConnected: true,
    loading: false,
    errorMessage: '',
    attributionWindowDays: DEFAULT_ATTRIBUTION_WINDOW_DAYS,
    activeChannel: 'all',
    activeFrom: '',
    activeUntil: '',
    nextCursor: null,
    totalRequests: null,
    totalDeals: null,
  },
)

const emit = defineEmits<{
  retry: []
  loadMore: [cursor: string]
}>()

const expandedRequestId = ref<string | null>(null)

watch(
  () => [props.activeChannel, props.activeFrom, props.activeUntil, props.forbidden],
  () => {
    expandedRequestId.value = null
  },
)

const wonDealsShownSum = computed(() =>
  props.items.reduce((acc, item) => acc + (Number.isFinite(item.wonDeals) ? item.wonDeals : 0), 0),
)

const channelContextLabel = computed(() =>
  props.activeChannel === 'all' ? 'Все каналы' : buildChannelLabel(props.activeChannel),
)

const periodContextLabel = computed(() => {
  if (!props.activeFrom && !props.activeUntil) return 'Весь доступный период'
  const from = props.activeFrom || 'начало'
  const until = props.activeUntil || 'сейчас'
  return `${from} — ${until}`
})

function formatDate(value: string): string {
  const parsed = new Date(value)
  if (Number.isNaN(parsed.getTime())) return value
  return parsed.toLocaleString('ru-RU')
}

function toggleDetails(requestId: string): void {
  expandedRequestId.value = expandedRequestId.value === requestId ? null : requestId
}
</script>

<template>
  <section
    class="attribution-table"
    aria-label="Детализация атрибуции кампании"
    :data-state="forbidden ? 'forbidden' : !apiConnected ? 'disconnected' : errorMessage ? 'error' : loading ? 'loading' : 'ready'"
  >
    <div class="attribution-table__head">
      <div>
        <h3>Атрибутированные заявки и сделки (Attributed Requests)</h3>
        <p class="attribution-table__meta">
          Окно атрибуции: <strong>{{ attributionWindowDays }} дн.</strong> ·
          Канал: <strong>{{ channelContextLabel }}</strong> ·
          Период: <strong>{{ periodContextLabel }}</strong>
        </p>
      </div>
      <div v-if="!forbidden && apiConnected && !errorMessage" class="attribution-table__tags">
        <FxTag size="small" :bordered="false">
          Строк: {{ items.length }}<template v-if="totalRequests !== null"> / {{ totalRequests }}</template>
        </FxTag>
        <FxTag size="small" :bordered="false">
          Сделок в строках: {{ wonDealsShownSum }}<template v-if="totalDeals !== null"> / {{ totalDeals }}</template>
        </FxTag>
      </div>
    </div>

    <FxEmptyState
      v-if="forbidden"
      variant="forbidden"
      title="Доступ к атрибуции запрещён"
      description="Сервер вернул 403. Список заявок, сделок и выручки скрыт."
    />

    <FxAlert
      v-else-if="!apiConnected"
      type="warning"
      title="Нет данных об атрибуции"
    >
      API маркетинга не подключён. Отсутствие строк не означает нулевые продажи.
    </FxAlert>

    <FxAlert
      v-else-if="errorMessage"
      type="error"
      title="Не удалось загрузить детализацию атрибуции"
    >
      <div class="attribution-table__error">
        <span>{{ errorMessage }}</span>
        <FxButton size="small" secondary :disabled="loading" @click="emit('retry')">
          Повторить
        </FxButton>
      </div>
    </FxAlert>

    <template v-else>
      <div class="attribution-table__desktop">
        <table>
          <thead>
            <tr>
              <th>Заявка</th>
              <th>Получатель</th>
              <th>Квитанция клика</th>
              <th>Дата атрибуции</th>
              <th>Выигранных сделок</th>
              <th v-if="showAmounts">Выручка</th>
              <th class="attribution-table__actions-col">Детали</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="loading && items.length === 0">
              <td :colspan="showAmounts ? 7 : 6" class="attribution-table__empty">
                Загрузка атрибутированных заявок…
              </td>
            </tr>
            <tr v-else-if="items.length === 0">
              <td :colspan="showAmounts ? 7 : 6" class="attribution-table__empty">
                В выбранном периоде и окне атрибуции подтверждённых заявок не найдено.
              </td>
            </tr>
            <template v-for="item in items" :key="item.requestId">
              <tr>
                <td><code>{{ item.requestId }}</code></td>
                <td><code>{{ item.campaignRecipientId }}</code></td>
                <td><code>{{ item.clickReceiptId }}</code></td>
                <td>{{ formatDate(item.attributedAt) }}</td>
                <td>{{ item.wonDeals }}</td>
                <td v-if="showAmounts">{{ formatCurrencyAmounts(item.amountByCurrency) }}</td>
                <td class="attribution-table__actions-col">
                  <FxButton size="small" quaternary @click="toggleDetails(item.requestId)">
                    {{ expandedRequestId === item.requestId ? 'Скрыть' : 'Подробнее' }}
                  </FxButton>
                </td>
              </tr>
              <tr v-if="expandedRequestId === item.requestId" class="attribution-table__detail-row">
                <td :colspan="showAmounts ? 7 : 6">
                  <dl class="attribution-table__detail-grid">
                    <div>
                      <dt>Заявка</dt>
                      <dd><code>{{ item.requestId }}</code></dd>
                    </div>
                    <div>
                      <dt>Квитанция перехода</dt>
                      <dd><code>{{ item.clickReceiptId }}</code></dd>
                    </div>
                    <div>
                      <dt>Период отчёта</dt>
                      <dd>{{ periodContextLabel }}</dd>
                    </div>
                    <div>
                      <dt>Канал</dt>
                      <dd>{{ channelContextLabel }}</dd>
                    </div>
                    <div>
                      <dt>Выигранных сделок</dt>
                      <dd>{{ item.wonDeals }}</dd>
                    </div>
                    <div v-if="showAmounts">
                      <dt>Подтверждённая выручка</dt>
                      <dd>{{ formatCurrencyAmounts(item.amountByCurrency) }}</dd>
                    </div>
                  </dl>
                </td>
              </tr>
            </template>
          </tbody>
        </table>
      </div>

      <div class="attribution-table__mobile" aria-label="Список атрибутированных заявок">
        <p v-if="loading && items.length === 0" class="attribution-table__empty">
          Загрузка атрибутированных заявок…
        </p>
        <p v-else-if="items.length === 0" class="attribution-table__empty">
          В выбранном периоде и окне атрибуции подтверждённых заявок не найдено.
        </p>
        <article
          v-for="item in items"
          :key="`m-${item.requestId}`"
          class="attribution-table__card"
        >
          <div class="attribution-table__card-head">
            <span class="attribution-table__card-label">Заявка</span>
            <code>{{ item.requestId }}</code>
          </div>
          <dl class="attribution-table__card-grid">
            <div><dt>Получатель</dt><dd><code>{{ item.campaignRecipientId }}</code></dd></div>
            <div><dt>Квитанция</dt><dd><code>{{ item.clickReceiptId }}</code></dd></div>
            <div><dt>Дата</dt><dd>{{ formatDate(item.attributedAt) }}</dd></div>
            <div><dt>Сделок</dt><dd>{{ item.wonDeals }}</dd></div>
            <div v-if="showAmounts"><dt>Выручка</dt><dd>{{ formatCurrencyAmounts(item.amountByCurrency) }}</dd></div>
          </dl>
          <p class="attribution-table__card-context">
            {{ channelContextLabel }} · {{ periodContextLabel }}
          </p>
        </article>
      </div>

      <div v-if="nextCursor" class="attribution-table__pager">
        <FxButton
          size="small"
          secondary
          :disabled="loading"
          @click="emit('loadMore', nextCursor)"
        >
          Загрузить ещё заявки
        </FxButton>
      </div>
    </template>
  </section>
</template>

<style scoped lang="scss">
.attribution-table {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
  min-width: 0;
}

.attribution-table__head {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--spacing-xs);

  h3 {
    margin: 0;
    font-size: var(--text-sm, 14px);
    color: var(--color-text);
  }
}

.attribution-table__meta {
  margin: 2px 0 0;
  font-size: var(--text-xs, 12px);
  color: var(--color-text-muted);
}

.attribution-table__tags {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-xs);
}

.attribution-table__error {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-xs);
}

.attribution-table__desktop {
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

.attribution-table__actions-col {
  width: 1%;
  white-space: nowrap;
}

.attribution-table__detail-row td {
  background: var(--color-surface-muted, var(--color-surface));
}

.attribution-table__detail-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
  gap: var(--spacing-xs) var(--spacing-md);
  margin: 0;

  dt {
    font-size: 11px;
    color: var(--color-text-muted);
  }

  dd {
    margin: 2px 0 0;
    color: var(--color-text);
  }
}

.attribution-table__empty {
  margin: 0;
  padding: var(--spacing-md);
  text-align: center;
  font-size: var(--text-xs, 12px);
  color: var(--color-text-muted);
}

.attribution-table__mobile {
  display: none;
  flex-direction: column;
  gap: var(--spacing-xs);
}

.attribution-table__card {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
  padding: var(--spacing-sm);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-surface);
}

.attribution-table__card-head {
  display: flex;
  flex-direction: column;
  gap: 2px;

  code {
    font-size: 11px;
    word-break: break-all;
  }
}

.attribution-table__card-label {
  font-size: 11px;
  color: var(--color-text-muted);
}

.attribution-table__card-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--spacing-xs);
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

.attribution-table__card-context {
  margin: 0;
  font-size: 11px;
  color: var(--color-text-muted);
}

.attribution-table__pager {
  display: flex;
  justify-content: flex-start;
}

@include fx-respond-below($bp-mobile) {
  .attribution-table__desktop {
    display: none;
  }

  .attribution-table__mobile {
    display: flex;
  }
}
</style>
