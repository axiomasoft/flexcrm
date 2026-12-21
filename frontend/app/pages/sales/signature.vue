<script setup lang="ts">
import { ref } from 'vue'
import { ContractWizard, SigningQueue } from '~/features/signing'
import type { SigningPartyDraft, SigningQueueParty } from '~/features/signing'

const wizardOpen = ref(false)
const envelopeRef = ref('00000000-0000-7000-8000-000000000020')
const envelopeState = ref('ready')
const refusalReason = ref<string | null>(null)
const vaultDeepLink = ref<string | null>('/files/signing/safe')

const draftParties = ref<SigningPartyDraft[]>([
  { partyId: '00000000-0000-7000-8000-000000000023', ordinal: 1, name: 'Представитель компании', authorityRef: 'company-rep', required: true },
  { partyId: '00000000-0000-7000-8000-000000000024', ordinal: 2, name: 'Контрагент', authorityRef: 'counterparty', required: true },
])

const queueParties = ref<SigningQueueParty[]>([
  { partyId: '00000000-0000-7000-8000-000000000023', ordinal: 1, identityRef: '00000000-0000-4000-8000-000000000003', authorityRef: 'company-rep', required: true, state: 'ready' },
  { partyId: '00000000-0000-7000-8000-000000000024', ordinal: 2, identityRef: '00000000-0000-4000-8000-000000000004', authorityRef: 'counterparty', required: true, state: 'waiting' },
])

function openWizard() {
  wizardOpen.value = true
}

function closeWizard() {
  wizardOpen.value = false
}

function handleWizardSubmit() {
  wizardOpen.value = false
  envelopeState.value = 'pending'
  if (queueParties.value[0]) {
    queueParties.value[0].latestAttemptState = 'verifying'
  }
}

function handleStartAttempt(partyId: string) {
  const party = queueParties.value.find((p) => p.partyId === partyId)
  if (party) {
    party.latestAttemptState = 'verifying'
  }
}

function handleRecreateVersion() {
  envelopeState.value = 'draft'
  refusalReason.value = null
}
</script>

<template>
  <main class="sales-signature-page" data-testid="sales-signature-page">
    <header>
      <h1>Подписание договоров</h1>
      <button type="button" data-testid="open-contract-wizard" @click="openWizard">
        Подготовить договор
      </button>
    </header>

    <ContractWizard
      :open="wizardOpen"
      document-title="Договор поставки №104"
      counterparty-name="ООО Контрагент"
      legal-entity-name="ООО Ромашка"
      :required-fields-complete="true"
      :parties="draftParties"
      profile-ref="00000000-0000-7000-8000-000000000044"
      :profile-version="1"
      :expected-version="1"
      @close="closeWizard"
      @submit="handleWizardSubmit"
    />

    <SigningQueue
      :envelope-ref="envelopeRef"
      :envelope-state="envelopeState"
      :parties="queueParties"
      :refusal-reason="refusalReason"
      :vault-deep-link="vaultDeepLink"
      :can-recreate-version="envelopeState === 'refused'"
      @start-attempt="handleStartAttempt"
      @recreate-version="handleRecreateVersion"
    />
  </main>
</template>
