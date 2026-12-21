<script setup lang="ts">
import { ref } from 'vue';
import { SegmentBuilder, ConsentHistory, type ConsentEvidenceItem } from '~/features/marketing';

const historyItems = ref<ConsentEvidenceItem[]>([]);
</script>

<template>
  <main class="sales-marketing-page">
    <h1>Sales Marketing Segments &amp; Consent</h1>
    <SegmentBuilder />
    <ConsentHistory :items="historyItems" />
  </main>
</template>
