<script setup lang="ts">
export interface ConsentEvidenceItem {
  id: string;
  recipientId: string;
  listId: string;
  channel: 'email' | 'sms' | 'messenger' | 'voice';
  purpose: string;
  policyVersion: string;
  evidenceRef: string;
  action: 'grant' | 'revoke';
  revision: number;
  effectiveAt: string;
  destinationKeyVersion: number;
}

defineProps<{
  items: ConsentEvidenceItem[];
}>();
</script>

<template>
  <section class="consent-history">
    <h2>Consent Evidence History</h2>
    <p v-if="items.length === 0">No consent evidence recorded.</p>
    <table v-else>
      <thead>
        <tr>
          <th>Revision</th>
          <th>Action</th>
          <th>Channel</th>
          <th>Purpose</th>
          <th>Policy</th>
          <th>Effective At</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="item in items" :key="item.id">
          <td>{{ item.revision }}</td>
          <td>{{ item.action }}</td>
          <td>{{ item.channel }}</td>
          <td>{{ item.purpose }}</td>
          <td>{{ item.policyVersion }}</td>
          <td>{{ item.effectiveAt }}</td>
        </tr>
      </tbody>
    </table>
  </section>
</template>
