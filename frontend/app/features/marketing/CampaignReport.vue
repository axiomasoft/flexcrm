<script setup lang="ts">
import AttributionTable, { type AttributionItem } from './AttributionTable.vue';

export interface CampaignDeliveryItem {
  id: string;
  recipientId: string;
  attemptId: string | null;
  state: 'pending' | 'excluded' | 'accepted' | 'confirmed' | 'failed' | 'uncertain';
  reason: string | null;
  checkedAt: string | null;
}

export interface CampaignAttributionReport {
  attempts: number;
  deliveries: number;
  opens: number | null;
  opensLabel?: string;
  clicks: number;
  uniqueRecipients: number;
  requests: number;
  deals: number;
  revenueByCurrency?: Record<string, number>;
  items: AttributionItem[];
}

const props = defineProps<{
  items: CampaignDeliveryItem[];
  summary: Record<string, number>;
  attribution?: CampaignAttributionReport | null;
  showAmounts?: boolean;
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

    <section v-if="props.attribution" class="campaign-attribution" aria-label="Campaign Attribution Funnel">
      <h2>Attribution Funnel</h2>
      <dl class="funnel">
        <div><dt>Attempts</dt><dd>{{ props.attribution.attempts }}</dd></div>
        <div><dt>Deliveries</dt><dd>{{ props.attribution.deliveries }}</dd></div>
        <div><dt>Opens</dt><dd>{{ props.attribution.opensLabel ?? 'нет данных' }}</dd></div>
        <div><dt>Confirmed Clicks</dt><dd>{{ props.attribution.clicks }}</dd></div>
        <div><dt>Unique Clicked Recipients</dt><dd>{{ props.attribution.uniqueRecipients }}</dd></div>
        <div><dt>Attributed Requests</dt><dd>{{ props.attribution.requests }}</dd></div>
        <div><dt>Won Deals</dt><dd>{{ props.attribution.deals }}</dd></div>
      </dl>
      <AttributionTable
        :items="props.attribution.items"
        :show-amounts="Boolean(props.showAmounts && props.attribution.revenueByCurrency !== undefined)"
      />
    </section>
  </section>
</template>
