<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxEmptyState from '~/components/ui/FxEmptyState.vue'
import { FxTag } from '~/components/ui/controls'
import {
  MARKETING_CHANNEL_LABELS,
  buildChannelLabel,
  buildConsentActionLabel,
  type MarketingChannel,
} from './marketingRequest'

export interface ConsentEvidenceItem {
  id: string
  recipientId: string
  listId: string
  channel: MarketingChannel
  purpose: string
  policyVersion: string
  evidenceRef: string
  action: 'grant' | 'revoke'
  revision: number
  effectiveAt: string
  destinationKeyVersion: number
}

const props = withDefaults(
  defineProps<{
    items: ConsentEvidenceItem[]
    recipientId?: string
    listId?: string
    channel?: 'all' | MarketingChannel
    purpose?: string
    loading?: boolean
    forbidden?: boolean
    apiConnected?: boolean
    errorMessage?: string
    nextCursor?: string | null
  }>(),
  {
    recipientId: '',
    listId: '',
    channel: 'all',
    purpose: '',
    loading: false,
    forbidden: false,
    apiConnected: true,
    errorMessage: '',
    nextCursor: null,
  },
)

const emit = defineEmits<{
  (e: 'filterChange', payload: { channel: 'all' | MarketingChannel; purpose: string }): void
  (e: 'loadMore', cursor: string): void
  (e: 'retry'): void
  (e: 'close'): void
}>()

const selectedChannel = ref<'all' | MarketingChannel>(props.channel)
const purposeFilter = ref(props.purpose)

watch(
  () => props.channel,
  (val) => {
    selectedChannel.value = val
  },
)

watch(
  () => props.purpose,
  (val) => {
    purposeFilter.value = val
  },
)

const visibleItems = computed(() => {
  if (props.forbidden || !props.apiConnected) return []
  return props.items.filter((item) => {
    if (selectedChannel.value !== 'all' && item.channel !== selectedChannel.value) {
      return false
    }
    const q = purposeFilter.value.trim().toLowerCase()
    if (q && !item.purpose.toLowerCase().includes(q)) {
      return false
    }
    return true
  })
})

const channelOptions = computed(() => [
  { value: 'all' as const, label: 'Все каналы' },
  ...(Object.keys(MARKETING_CHANNEL_LABELS) as MarketingChannel[]).map((value) => ({
    value,
    label: MARKETING_CHANNEL_LABELS[value],
  })),
])

function applyFilter(): void {
  if (props.forbidden) return
  emit('filterChange', {
    channel: selectedChannel.value,
    purpose: purposeFilter.value.trim(),
  })
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    emit('close')
  }
}

function formatDate(value: string): string {
  const parsed = new Date(value)
  if (Number.isNaN(parsed.getTime())) return value
  return parsed.toLocaleString('ru-RU')
}
</script>

<template>
  <section
    class="consent-history"
    tabindex="-1"
    aria-label="История согласий"
    :data-state="forbidden ? 'forbidden' : !apiConnected ? 'disconnected' : loading ? 'loading' : errorMessage ? 'error' : 'ready'"
    @keydown="onKeydown"
  >
    <header class="consent-history__header">
      <div>
        <h2>История согласий</h2>
        <p class="consent-history__subtitle">
          Журнал выдачи и отзыва согласий по каналу, цели и версии политики (без подтверждённого согласия отправка запрещена).
        </p>
      </div>
      <div v-if="recipientId && !forbidden" class="consent-history__context">
        <span>Получатель: <code>{{ recipientId }}</code></span>
        <span v-if="listId">Список: <code>{{ listId }}</code></span>
      </div>
    </header>

    <div v-if="!forbidden && apiConnected" class="consent-history__filters">
      <label class="consent-history__filter">
        <span>Канал</span>
        <select v-model="selectedChannel" @change="applyFilter">
          <option v-for="opt in channelOptions" :key="opt.value" :value="opt.value">
            {{ opt.label }}
          </option>
        </select>
      </label>

      <label class="consent-history__filter">
        <span>Цель</span>
        <input
          v-model="purposeFilter"
          type="text"
          maxlength="64"
          placeholder="marketing_newsletter"
          @change="applyFilter"
        />
      </label>

      <FxButton size="small" secondary :disabled="loading" @click="applyFilter">
        Применить
      </FxButton>
    </div>

    <FxEmptyState
      v-if="forbidden"
      variant="forbidden"
      title="Доступ к истории согласий запрещён"
      description="Сервер отклонил запрос с кодом 403. Журнал скрыт до получения прав или смены роли."
    />

    <FxAlert
      v-else-if="!apiConnected"
      type="warning"
      title="Сервис согласий не подключён"
    >
      История доказательств согласий недоступна без подключённого API. Наличие права на рассылку не подтверждено.
    </FxAlert>

    <FxAlert
      v-else-if="errorMessage"
      type="error"
      retry-label="Повторить"
      @retry="emit('retry')"
    >
      {{ errorMessage }}
    </FxAlert>

    <div v-else-if="loading" class="consent-history__loading" role="status">
      Загрузка истории согласий…
    </div>

    <FxEmptyState
      v-else-if="visibleItems.length === 0"
      icon="shield"
      title="Доказательств согласия не найдено"
      description="Записи о выдаче или отзыве согласия для выбранных параметров отсутствуют. Без подтверждённого согласия отправка запрещена."
    />

    <template v-else>
      <div class="consent-history__table-wrap">
        <table class="consent-history__table">
          <thead>
            <tr>
              <th>Ревизия</th>
              <th>Действие</th>
              <th>Канал</th>
              <th>Цель</th>
              <th>Версия политики</th>
              <th>Основание</th>
              <th>Ключ адреса</th>
              <th>Дата вступления</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in visibleItems" :key="item.id">
              <td>{{ item.revision }}</td>
              <td>
                <FxTag
                  size="small"
                  :bordered="false"
                  :type="item.action === 'grant' ? 'success' : 'error'"
                >
                  {{ buildConsentActionLabel(item.action) }}
                </FxTag>
              </td>
              <td>{{ buildChannelLabel(item.channel) }}</td>
              <td><code>{{ item.purpose }}</code></td>
              <td>{{ item.policyVersion }}</td>
              <td><code class="consent-history__ref">{{ item.evidenceRef }}</code></td>
              <td>v{{ item.destinationKeyVersion }}</td>
              <td>{{ formatDate(item.effectiveAt) }}</td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-if="nextCursor" class="consent-history__footer">
        <FxButton size="small" secondary :disabled="loading" @click="emit('loadMore', nextCursor)">
          Загрузить ещё
        </FxButton>
      </div>
    </template>
  </section>
</template>

<style scoped lang="scss">
.consent-history {
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  background: var(--color-bg-elevated);
  padding: var(--spacing-md);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
  min-width: 0;
  outline: none;
}

.consent-history__header {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--spacing-xs);

  h2 {
    margin: 0;
    font-size: var(--text-lg, 18px);
    color: var(--color-text);
  }
}

.consent-history__subtitle {
  margin: var(--spacing-2xs) 0 0;
  font-size: var(--text-sm);
  color: var(--color-text-muted);
}

.consent-history__context {
  display: flex;
  flex-direction: column;
  gap: 2px;
  font-size: var(--text-xs, 12px);
  color: var(--color-text-muted);
  overflow-wrap: anywhere;

  code {
    color: var(--color-text);
  }
}

.consent-history__filters {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  gap: var(--spacing-xs);
}

.consent-history__filter {
  display: flex;
  flex-direction: column;
  gap: 2px;
  font-size: var(--text-xs, 12px);
  color: var(--color-text-muted);

  select,
  input {
    padding: var(--spacing-xs) var(--spacing-sm);
    border: 1px solid var(--color-border-strong);
    border-radius: var(--radius-md);
    background: var(--color-bg-elevated);
    color: var(--color-text);
    font-size: var(--text-sm);
  }
}

.consent-history__loading {
  padding: var(--spacing-md);
  text-align: center;
  font-size: var(--text-sm);
  color: var(--color-text-muted);
}

.consent-history__table-wrap {
  width: 100%;
  overflow-x: auto;
}

.consent-history__table {
  width: 100%;
  border-collapse: collapse;
  font-size: var(--text-sm);

  th,
  td {
    text-align: left;
    padding: var(--spacing-xs) var(--spacing-sm);
    border-bottom: 1px solid var(--color-border);
    vertical-align: top;
    color: var(--color-text);
  }

  th {
    font-size: var(--text-xs, 12px);
    color: var(--color-text-muted);
    font-weight: 600;
    white-space: nowrap;
  }
}

.consent-history__ref {
  font-size: var(--text-xs, 12px);
  overflow-wrap: anywhere;
}

.consent-history__footer {
  display: flex;
  justify-content: flex-end;
}

@include fx-respond-below($bp-mobile) {
  .consent-history__filters {
    flex-direction: column;
    align-items: stretch;
  }
}
</style>
