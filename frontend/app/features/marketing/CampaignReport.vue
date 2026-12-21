<script setup lang="ts">
export interface CampaignDeliveryItem {
  id: string;
  recipientId: string;
  attemptId: string | null;
  state: 'pending' | 'excluded' | 'accepted' | 'confirmed' | 'failed' | 'uncertain';
  reason: string | null;
  checkedAt: string | null;
}

const props = defineProps<{
  items: CampaignDeliveryItem[];
  summary: Record<string, number>;
}>();

const emit = defineEmits<{
  retryFailed: [failedAttemptIds: string[]];
}>();

function onRetryFailed(): void {
  const failedIds = props.items
    .filter((item) => item.state === 'failed' && item.attemptId !== null)
    .map((item) => item.attemptId as string);
  emit('retryFailed', failedIds);
}
</script>

<template>
  <section class="campaign-report" aria-label="Campaign Delivery Report">
    <h2>Delivery Outcomes</h2>
    <dl class="summary">
      <div v-for="(count, key) in props.summary" :key="key">
        <dt>{{ key }}</dt>
        <dd>{{ count }}</dd>
      </div>
    </dl>
    <button type="button" @click="onRetryFailed">Retry Confirmed Failed Only</button>
    <table>
      <thead>
        <tr>
          <th>Recipient</th>
          <th>Attempt</th>
          <th>State</th>
          <th>Reason</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="item in props.items" :key="item.id">
          <td>{{ item.recipientId }}</td>
          <td>{{ item.attemptId ?? '—' }}</td>
          <td>{{ item.state }}</td>
          <td>{{ item.reason ?? '—' }}</td>
        </tr>
      </tbody>
    </table>
  </section>
</template>
