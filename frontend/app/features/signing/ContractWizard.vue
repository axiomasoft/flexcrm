<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'

export interface SigningPartyDraft {
  partyId: string
  ordinal: number
  name: string
  authorityRef: string
  required: boolean
}

export interface ContractWizardProps {
  open: boolean
  documentTitle: string
  counterpartyName: string
  legalEntityName: string
  requiredFieldsComplete: boolean
  parties: SigningPartyDraft[]
  profileRef: string
  profileVersion: number
  expectedVersion: number
}

const props = defineProps<ContractWizardProps>()
const emit = defineEmits<{
  close: []
  submit: [payload: { partyId: string; profileRef: string; profileVersion: number; expectedVersion: number; confirmed: boolean }]
}>()

const testDispatchConfirmed = ref(false)
const firstParty = computed(() => [...props.parties].sort((a, b) => a.ordinal - b.ordinal)[0] ?? null)
const canSubmit = computed(() =>
  props.requiredFieldsComplete && testDispatchConfirmed.value && firstParty.value !== null,
)

function handleKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape' && props.open) {
    emit('close')
  }
}

function submitDispatch() {
  if (!canSubmit.value || !firstParty.value) {
    return
  }
  emit('submit', {
    partyId: firstParty.value.partyId,
    profileRef: props.profileRef,
    profileVersion: props.profileVersion,
    expectedVersion: props.expectedVersion,
    confirmed: true,
  })
}

onMounted(() => window.addEventListener('keydown', handleKeydown))
onBeforeUnmount(() => window.removeEventListener('keydown', handleKeydown))
</script>

<template>
  <section
    v-if="open"
    role="dialog"
    aria-modal="true"
    aria-label="Мастер отправки договора на подпись"
    class="signing-wizard"
    data-testid="contract-wizard"
  >
    <header class="signing-wizard__header">
      <h2>{{ documentTitle }}</h2>
      <button type="button" data-testid="wizard-close" @click="emit('close')">Закрыть</button>
    </header>

    <dl class="signing-wizard__summary">
      <dt>Юридическое лицо</dt>
      <dd>{{ legalEntityName }}</dd>
      <dt>Контрагент</dt>
      <dd>{{ counterpartyName }}</dd>
      <dt>Обязательные поля</dt>
      <dd>{{ requiredFieldsComplete ? 'Заполнены' : 'Требуется заполнение' }}</dd>
    </dl>

    <ol class="signing-wizard__parties" data-testid="wizard-party-order">
      <li v-for="party in parties" :key="party.partyId">
        <span>#{{ party.ordinal }}</span>
        <strong>{{ party.name }}</strong>
        <span>({{ party.authorityRef }})</span>
      </li>
    </ol>

    <label class="signing-wizard__confirm">
      <input
        v-model="testDispatchConfirmed"
        type="checkbox"
        data-testid="wizard-test-confirm"
      >
      <span>Подтверждаю тестовую отправку через имитатор (без реального провайдера)</span>
    </label>

    <footer class="signing-wizard__actions">
      <button
        type="button"
        :disabled="!canSubmit"
        data-testid="wizard-submit"
        @click="submitDispatch"
      >
        Отправить первой стороне
      </button>
    </footer>
  </section>
</template>
