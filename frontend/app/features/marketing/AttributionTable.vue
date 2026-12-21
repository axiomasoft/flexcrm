<script setup lang="ts">
export interface AttributionItem {
  requestId: string;
  campaignRecipientId: string;
  clickReceiptId: string;
  attributedAt: string;
  wonDeals: number;
  amountByCurrency?: Record<string, number>;
}

const props = defineProps<{
  items: AttributionItem[];
  showAmounts?: boolean;
}>();

function formatAmounts(amounts?: Record<string, number>): string {
  if (!amounts) {
    return '—';
  }
  const entries = Object.entries(amounts);
  if (entries.length === 0) {
    return '0';
  }
  return entries.map(([currency, minor]) => `${(minor / 100).toFixed(2)} ${currency}`).join(', ');
}
</script>

<template>
  <section class="attribution-table" aria-label="Campaign Attribution Breakdown">
    <h3>Attributed Requests &amp; Won Deals</h3>
    <table>
      <thead>
        <tr>
          <th>Request</th>
          <th>Recipient</th>
          <th>Click Receipt</th>
          <th>Attributed At</th>
          <th>Won Deals</th>
          <th v-if="props.showAmounts">Revenue</th>
        </tr>
      </thead>
      <tbody>
        <tr v-if="props.items.length === 0">
          <td :colspan="props.showAmounts ? 6 : 5">No attributed requests in selected window.</td>
        </tr>
        <tr v-for="item in props.items" :key="item.requestId">
          <td>{{ item.requestId }}</td>
          <td>{{ item.campaignRecipientId }}</td>
          <td>{{ item.clickReceiptId }}</td>
          <td>{{ item.attributedAt }}</td>
          <td>{{ item.wonDeals }}</td>
          <td v-if="props.showAmounts">{{ formatAmounts(item.amountByCurrency) }}</td>
        </tr>
      </tbody>
    </table>
  </section>
</template>
