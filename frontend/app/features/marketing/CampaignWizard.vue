<script setup lang="ts">
import { ref, computed } from 'vue';

export interface CampaignDraft {
  name: string;
  segmentId: string;
  segmentVersion: number;
  listId: string;
  channel: 'email' | 'sms' | 'messenger' | 'voice';
  purpose: string;
  templateRevisionId: string;
  scheduledAt: string;
}

const props = defineProps<{
  previewDigest?: string;
  remainingPending?: number;
}>();

const emit = defineEmits<{
  save: [draft: CampaignDraft];
  testSend: [fixtureId: string];
  start: [previewDigest: string];
  pause: [];
}>();

const draft = ref<CampaignDraft>({
  name: '',
  segmentId: '',
  segmentVersion: 1,
  listId: '',
  channel: 'email',
  purpose: 'marketing_newsletter',
  templateRevisionId: '',
  scheduledAt: '',
});

const fixtureId = ref('simulator-fixture-1');
const smsBlocked = computed(() => draft.value.channel === 'sms');
const canStart = computed(() => draft.value.name.trim().length > 0 && draft.value.templateRevisionId.trim().length > 0 && !smsBlocked.value);

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    draft.value.name = '';
  }
}
</script>

<template>
  <section class="campaign-wizard" aria-label="Campaign Wizard" @keydown="onKeydown">
    <h2>Campaign Draft &amp; Dispatch</h2>
    <label>
      Name
      <input v-model="draft.name" type="text" placeholder="Spring Promo" />
    </label>
    <label>
      Channel
      <select v-model="draft.channel">
        <option value="email">Email (Simulator)</option>
        <option value="sms">SMS (Preview Only)</option>
        <option value="messenger">Messenger (Simulator)</option>
        <option value="voice">Voice (Simulator)</option>
      </select>
    </label>
    <p v-if="smsBlocked" role="alert">Live SMS transport is closed; only local simulator preview is permitted.</p>
    <label>
      Template Revision ID
      <input v-model="draft.templateRevisionId" type="text" placeholder="UUID" />
    </label>
    <p v-if="props.previewDigest">Preview Digest: <code>{{ props.previewDigest }}</code></p>
    <p v-if="props.remainingPending !== undefined">Remaining Pending: {{ props.remainingPending }}</p>
    <div class="actions">
      <button type="button" @click="emit('save', draft)">Save Draft</button>
      <button type="button" @click="emit('testSend', fixtureId)">Test on Simulator</button>
      <button type="button" :disabled="!canStart" @click="emit('start', props.previewDigest ?? '')">Start Campaign</button>
      <button type="button" @click="emit('pause')">Pause</button>
    </div>
  </section>
</template>
