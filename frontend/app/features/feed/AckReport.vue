<script setup lang="ts">
export interface AckReportPendingUser {
  user_id: string
  status: string
  enrolled_at?: string
}

export interface AckReportData {
  post_id: string
  total_targets: number
  acknowledged_count: number
  pending_count: number
  exempt_count: number
  pending_users: AckReportPendingUser[]
  next_cursor?: string | null
}

defineProps<{
  report: AckReportData | null
  loading?: boolean
  denied?: boolean
}>()
</script>

<template>
  <section class="fx-ack-report" data-feed-ack-report>
    <p v-if="loading" class="fx-ack-report__note" data-feed-ack-report-loading>
      Загрузка отчёта ознакомления...
    </p>
    <p v-else-if="denied || !report" class="fx-ack-report__note" data-feed-ack-report-denied>
      Отчёт ознакомления доступен только автору или ответственному.
    </p>
    <template v-else>
      <div class="fx-ack-report__summary" data-feed-ack-report-summary>
        <span data-feed-ack-total>Всего: {{ report.total_targets }}</span>
        <span data-feed-ack-done>Ознакомились: {{ report.acknowledged_count }}</span>
        <span data-feed-ack-pending>Ожидают: {{ report.pending_count }}</span>
        <span data-feed-ack-exempt>Исключены: {{ report.exempt_count }}</span>
      </div>
      <ul v-if="report.pending_users.length > 0" class="fx-ack-report__list" data-feed-ack-pending-list>
        <li
          v-for="user in report.pending_users"
          :key="user.user_id"
          class="fx-ack-report__item"
          :data-feed-ack-pending-user="user.user_id"
        >
          <span>{{ user.user_id }}</span>
          <span>{{ user.status }}</span>
        </li>
      </ul>
    </template>
  </section>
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
.fx-ack-report__summary {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  font-weight: 500;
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
.fx-ack-report__note {
  margin: 0;
  color: var(--fx-text-muted, #64748b);
}
</style>
