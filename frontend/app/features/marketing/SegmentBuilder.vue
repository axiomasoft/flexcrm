<script setup lang="ts">
import { ref } from 'vue';

export interface SegmentCondition {
  field: string;
  op: 'eq' | 'neq' | 'in' | 'gte' | 'lte' | 'exists';
  value: string | number | boolean;
}

export interface SegmentRuleGroup {
  logic: 'AND' | 'OR';
  conditions: SegmentCondition[];
}

export interface EvaluationSummary {
  totalCandidates: number;
  eligibleCount: number;
  duplicateCount: number;
  excludedCount: number;
}

const ALLOWED_FIELDS = [
  'contact.owner_id',
  'contact.source_id',
  'contact.has_email',
  'contact.has_phone',
  'deal.owner_id',
  'deal.stage_id',
  'deal.amount_minor',
  'lead.owner_id',
  'lead.source_id',
] as const;

const name = ref('');
const mode = ref<'rules' | 'static'>('rules');
const rule = ref<SegmentRuleGroup>({
  logic: 'AND',
  conditions: [{ field: 'contact.has_email', op: 'eq', value: true }],
});
const channel = ref<'email' | 'sms' | 'messenger' | 'voice'>('email');
const purpose = ref('marketing_newsletter');
const summary = ref<EvaluationSummary | null>(null);
const previewDigest = ref<string | null>(null);

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'evaluate', payload: { name: string; mode: 'rules' | 'static'; rule: SegmentRuleGroup; channel: string; purpose: string }): void;
}>();

function addCondition(): void {
  if (rule.value.conditions.length >= 50) return;
  rule.value.conditions.push({ field: 'contact.has_email', op: 'eq', value: true });
}

function removeCondition(index: number): void {
  rule.value.conditions.splice(index, 1);
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    emit('close');
  }
}

function triggerEvaluate(): void {
  emit('evaluate', {
    name: name.value,
    mode: mode.value,
    rule: rule.value,
    channel: channel.value,
    purpose: purpose.value,
  });
}
</script>

<template>
  <section class="segment-builder" tabindex="-1" @keydown="onKeydown">
    <header class="segment-builder__header">
      <h2>Segment Builder</h2>
      <div class="segment-builder__mode">
        <label>
          <input v-model="mode" type="radio" value="rules" />
          Dynamic rules
        </label>
        <label>
          <input v-model="mode" type="radio" value="static" />
          Static list
        </label>
      </div>
    </header>

    <div class="segment-builder__fields">
      <label>
        Segment name
        <input v-model="name" type="text" maxlength="200" placeholder="Active email subscribers" />
      </label>

      <label>
        Channel
        <select v-model="channel">
          <option value="email">Email</option>
          <option value="sms">SMS</option>
          <option value="messenger">Messenger</option>
          <option value="voice">Voice</option>
        </select>
      </label>

      <label>
        Purpose
        <input v-model="purpose" type="text" maxlength="64" />
      </label>
    </div>

    <div v-if="mode === 'rules'" class="segment-builder__rules">
      <select v-model="rule.logic" aria-label="Rule logic">
        <option value="AND">AND</option>
        <option value="OR">OR</option>
      </select>

      <div v-for="(cond, idx) in rule.conditions" :key="idx" class="segment-builder__condition">
        <select v-model="cond.field" aria-label="Field">
          <option v-for="f in ALLOWED_FIELDS" :key="f" :value="f">{{ f }}</option>
        </select>
        <select v-model="cond.op" aria-label="Operator">
          <option value="eq">eq</option>
          <option value="neq">neq</option>
          <option value="gte">gte</option>
          <option value="lte">lte</option>
          <option value="exists">exists</option>
        </select>
        <input v-model="cond.value" type="text" aria-label="Value" />
        <button type="button" @click="removeCondition(idx)">Remove</button>
      </div>

      <button type="button" @click="addCondition">Add condition</button>
    </div>

    <footer class="segment-builder__actions">
      <button type="button" @click="triggerEvaluate">Preview eligibility (no send)</button>
    </footer>

    <div v-if="summary" class="segment-builder__summary" role="status">
      <span>Candidates: {{ summary.totalCandidates }}</span>
      <span>Eligible: {{ summary.eligibleCount }}</span>
      <span>Duplicates: {{ summary.duplicateCount }}</span>
      <span>Excluded: {{ summary.excludedCount }}</span>
      <code v-if="previewDigest">{{ previewDigest }}</code>
    </div>
  </section>
</template>
