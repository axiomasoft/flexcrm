<script setup lang="ts">
import { ref } from 'vue';
import {
  SegmentBuilder,
  ConsentHistory,
  CampaignWizard,
  CampaignReport,
  type ConsentEvidenceItem,
  type CampaignDeliveryItem,
} from '~/features/marketing';

const historyItems = ref<ConsentEvidenceItem[]>([]);
const deliveryItems = ref<CampaignDeliveryItem[]>([]);
const deliverySummary = ref<Record<string, number>>({
  pending: 0,
  excluded: 0,
  accepted: 0,
  confirmed: 0,
  failed: 0,
  uncertain: 0,
});
</script>

<template>
  <main class="sales-marketing-page">
    <h1>Sales Marketing Segments, Consent &amp; Campaigns</h1>
    <SegmentBuilder />
    <ConsentHistory :items="historyItems" />
    <CampaignWizard />
    <CampaignReport :items="deliveryItems" :summary="deliverySummary" />
  </main>
</template>
