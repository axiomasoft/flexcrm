<script setup lang="ts">
import { computed, onMounted, onBeforeUnmount, ref } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import FxButton from '~/components/ui/FxButton.vue'

export interface AckReportPendingUser {
  user_id: string
  display_name?: string | null
  status?: string
  enrolled_at?: string | null
  reminder_count?: number
  next_reminder_at?: string | null
}

export interface AckReportData {
  post_id: string
  total_targets: number
  acknowledged_count: number
  pending_count: number
  exempt_count: number
  pending_users: AckReportPendingUser[]
  acknowledged_users?: AckReportPendingUser[]
  next_cursor?: string | null
}

const props = withDefaults(defineProps<{
  report: AckReportData | null
  loading?: boolean
  loadingMore?: boolean
  denied?: boolean
  error?: string | null
}>(), {
  loading: false,
  loadingMore: false,
  denied: false,
  error: null,
})

const emit = defineEmits<{
  (e: 'retry'): void
  (e: 'load-more'): void
  (e: 'close'): void
}>()

const mobile = ref(false)
function updateViewport() {
  mobile.value = window.innerWidth <= 768
}
onMounted(() => {
  updateViewport()
  window.addEventListener('resize', updateViewport)
})
onBeforeUnmount(() => window.removeEventListener('resize', updateViewport))

const activeFilter = ref<'pending' | 'all'>('pending')
const pendingUsers = computed(() => (Array.isArray(props.report?.pending_users) ? props.report.pending_users : []))
const acknowledgedUsers = computed(() =>
  Array.isArray(props.report?.acknowledged_users) ? props.report.acknowledged_users : [],
)

function formatStatusLabel(status?: string): string {
  switch (status) {
    case 'acknowledged':
      return 'Ознакомлен'
    case 'exempt_terminated':
    case 'exempt_transferred':
      return 'Исключён'
    case 'pending':
    case undefined:
    case '':
    default:
      return 'Ожидает'
  }
}

function handleLoadMore() {
  if (props.loadingMore || props.loading || props.denied) return
  emit('load-more')
}

function handleRetry() {
  if (props.loading || props.denied) return
  emit('retry')
}
</script>

<template>
  <component
    :is="mobile ? FxSheet : 'div'"
    v-bind="mobile ? { show: true, title: 'Получатели', variant: 'panel' } : {}"
    @close="emit('close')"
  >
  <section class="fx-ack-report" data-feed-ack-report aria-label="Отчёт ознакомления">
    <div class="fx-ack-report__header">
      <strong class="fx-ack-report__title">Отчёт ознакомления</strong>
      <FxButton
        size="tiny"
        quaternary
        attr-type="button"
        data-feed-ack-report-close
        @click="emit('close')"
      >
        Закрыть
      </FxButton>
    </div>

    <p v-if="loading" class="fx-ack-report__note" data-feed-ack-report-loading>
      Загрузка отчёта ознакомления...
    </p>
    <p v-else-if="denied" class="fx-ack-report__note" data-feed-ack-report-denied>
      Отчёт ознакомления доступен только автору или ответственному.
    </p>
    <FxAlert
      v-else-if="error"
      type="error"
      :title="error"
      retry-label="Повторить"
      :retrying="loading"
      data-feed-ack-report-error
      @retry="handleRetry"
    />
    <p v-else-if="!report" class="fx-ack-report__note" data-feed-ack-report-denied>
      Отчёт ознакомления доступен только автору или ответственному.
    </p>
    <template v-else>
      <div class="fx-ack-report__summary" data-feed-ack-report-summary>
        <span data-feed-ack-total>Всего: {{ report.total_targets }}</span>
        <span data-feed-ack-done>Ознакомились: {{ report.acknowledged_count }}</span>
        <span data-feed-ack-pending>Ожидают: {{ report.pending_count }}</span>
        <span data-feed-ack-exempt>Исключены: {{ report.exempt_count }}</span>
      </div>

      <div class="fx-ack-report__filters" role="group" aria-label="Фильтр получателей">
        <FxButton
          size="tiny"
          :type="activeFilter === 'pending' ? 'primary' : 'default'"
          attr-type="button"
          data-feed-ack-report-filter="pending"
          @click="activeFilter = 'pending'"
        >
          Ожидают ({{ report.pending_count }})
        </FxButton>
        <FxButton
          size="tiny"
          :type="activeFilter === 'all' ? 'primary' : 'default'"
          attr-type="button"
          data-feed-ack-report-filter="all"
          @click="activeFilter = 'all'"
        >
          Все
        </FxButton>
      </div>

      <template v-if="activeFilter === 'pending'">
        <ul v-if="pendingUsers.length > 0" class="fx-ack-report__list" data-feed-ack-pending-list>
          <li
            v-for="user in pendingUsers"
            :key="user.user_id"
            class="fx-ack-report__item"
            :data-feed-ack-pending-user="user.user_id"
          >
            <span class="fx-ack-report__user">{{ user.display_name || user.user_id }}</span>
            <span class="fx-ack-report__meta">
              <span v-if="typeof user.reminder_count === 'number' && user.reminder_count > 0">
                Напоминаний: {{ user.reminder_count }} ·
              </span>
              {{ formatStatusLabel(user.status) }}
            </span>
          </li>
        </ul>
        <p v-else class="fx-ack-report__note" data-feed-ack-report-pending-empty>
          {{ report.pending_count === 0 ? 'Все получатели ознакомились.' : 'Список ожидающих в текущей выборке пуст.' }}
        </p>
      </template>

      <template v-else>
        <div
          v-if="acknowledgedUsers.length > 0"
          class="fx-ack-report__group"
          data-feed-ack-done-list
        >
          <span class="fx-ack-report__group-title">Ознакомились</span>
          <ul class="fx-ack-report__list">
            <li
              v-for="user in acknowledgedUsers"
              :key="`ack-${user.user_id}`"
              class="fx-ack-report__item"
            >
              <span class="fx-ack-report__user">{{ user.display_name || user.user_id }}</span>
              <span class="fx-ack-report__meta">{{ formatStatusLabel(user.status || 'acknowledged') }}</span>
            </li>
          </ul>
        </div>
        <div v-if="pendingUsers.length > 0" class="fx-ack-report__group">
          <span class="fx-ack-report__group-title">Ожидают</span>
          <ul class="fx-ack-report__list" data-feed-ack-pending-list>
            <li
              v-for="user in pendingUsers"
              :key="user.user_id"
              class="fx-ack-report__item"
              :data-feed-ack-pending-user="user.user_id"
            >
              <span class="fx-ack-report__user">{{ user.display_name || user.user_id }}</span>
              <span class="fx-ack-report__meta">{{ formatStatusLabel(user.status) }}</span>
            </li>
          </ul>
        </div>
        <p
          v-if="pendingUsers.length === 0 && acknowledgedUsers.length === 0"
          class="fx-ack-report__note"
        >
          Итого: {{ report.total_targets }}, ознакомились: {{ report.acknowledged_count }}, ожидают: {{ report.pending_count }}.
        </p>
      </template>

      <div v-if="report.next_cursor" class="fx-ack-report__more">
        <FxButton
          size="tiny"
          secondary
          attr-type="button"
          :loading="loadingMore"
          :disabled="loadingMore || loading"
          data-feed-ack-report-more
          @click="handleLoadMore"
        >
          Загрузить ещё
        </FxButton>
      </div>
    </template>
  </section>
  </component>
</template>

<style scoped>
.fx-ack-report {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding: 10px 12px;
  border-radius: 8px;
  border: 1px solid var(--fx-border, #e2e8f0);
  background: var(--fx-surface-subtle, #f8fafc);
  font-size: 13px;
}
.fx-ack-report__header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 8px;
}
.fx-ack-report__title {
  font-size: 13px;
  font-weight: 600;
}
.fx-ack-report__summary {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  font-weight: 500;
}
.fx-ack-report__filters {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.fx-ack-report__group {
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.fx-ack-report__group-title {
  font-size: 12px;
  font-weight: 600;
  color: var(--fx-text-muted, #475569);
}
.fx-ack-report__list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.fx-ack-report__item {
  display: flex;
  justify-content: space-between;
  gap: 8px;
}
.fx-ack-report__user {
  min-width: 0;
  overflow-wrap: anywhere;
}
.fx-ack-report__meta {
  flex-shrink: 0;
  color: var(--fx-text-muted, #64748b);
  font-size: 12px;
}
.fx-ack-report__note {
  margin: 0;
  color: var(--fx-text-muted, #64748b);
}
.fx-ack-report__more {
  display: flex;
  justify-content: flex-start;
}
@media (max-width: 767px) {
  .fx-ack-report {
    padding: 12px;
    border-radius: 12px;
    box-shadow: 0 -2px 12px rgba(15, 23, 42, 0.08);
  }
  .fx-ack-report__filters :deep(button),
  .fx-ack-report__more :deep(button) {
    min-height: 44px;
  }
}
</style>
