<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { sortPartiesByOrdinal } from './signingRequest'

export interface SigningPartyDraft {
  partyId: string
  ordinal: number
  name: string
  authorityRef: string
  required: boolean
  isTestParticipant?: boolean
}

export interface ContractWizardSubmitPayload {
  partyId: string
  profileRef: string
  profileVersion: number
  expectedVersion: number
  confirmed: boolean
  documentTitle?: string
  counterpartyName?: string
  legalEntityName?: string
  revisionLabel?: string
  dueAt?: string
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
  revisionLabel?: string | null
  revisionDigest?: string | null
  dueAt?: string | null
  isDemo?: boolean
  busy?: boolean
  errorMessage?: string
  errorStatus?: number | null
  allowFieldEditing?: boolean
  initiatorEl?: HTMLElement | null
}

const props = withDefaults(defineProps<ContractWizardProps>(), {
  revisionLabel: null,
  revisionDigest: null,
  dueAt: null,
  isDemo: false,
  busy: false,
  errorMessage: '',
  errorStatus: null,
  allowFieldEditing: false,
  initiatorEl: null,
})

const emit = defineEmits<{
  close: []
  submit: [payload: ContractWizardSubmitPayload]
}>()

const testDispatchConfirmed = ref(false)
const revisionResetNotice = ref(false)

const draftDocumentTitle = ref(props.documentTitle)
const draftCounterpartyName = ref(props.counterpartyName)
const draftLegalEntityName = ref(props.legalEntityName)
const draftRevisionLabel = ref(props.revisionLabel ?? `v${props.expectedVersion}`)
const draftDueAt = ref(props.dueAt ?? '')

const orderedParties = computed(() => sortPartiesByOrdinal(props.parties))
const firstParty = computed(() => orderedParties.value[0] ?? null)

const effectiveDocumentTitle = computed(() =>
  props.allowFieldEditing ? draftDocumentTitle.value.trim() : props.documentTitle.trim(),
)
const effectiveCounterpartyName = computed(() =>
  props.allowFieldEditing ? draftCounterpartyName.value.trim() : props.counterpartyName.trim(),
)
const effectiveLegalEntityName = computed(() =>
  props.allowFieldEditing ? draftLegalEntityName.value.trim() : props.legalEntityName.trim(),
)
const effectiveRevisionLabel = computed(() =>
  props.allowFieldEditing
    ? draftRevisionLabel.value.trim() || `v${props.expectedVersion}`
    : props.revisionLabel?.trim() || `v${props.expectedVersion}`,
)
const effectiveDueAt = computed(() =>
  props.allowFieldEditing ? draftDueAt.value.trim() : (props.dueAt?.trim() ?? ''),
)

const fieldsComplete = computed(() => {
  if (!props.requiredFieldsComplete) return false
  if (!props.allowFieldEditing) return true
  return (
    effectiveDocumentTitle.value.length > 0 &&
    effectiveCounterpartyName.value.length > 0 &&
    effectiveLegalEntityName.value.length > 0
  )
})

const canSubmit = computed(() =>
  !props.busy &&
  fieldsComplete.value &&
  testDispatchConfirmed.value &&
  firstParty.value !== null,
)

// Changing document version, revision, digest, or profile requires fresh confirmation.
watch(
  () => [props.expectedVersion, props.revisionLabel, props.revisionDigest, props.profileRef, props.profileVersion],
  (_next, prev) => {
    if (!prev) return
    if (testDispatchConfirmed.value) {
      testDispatchConfirmed.value = false
      revisionResetNotice.value = true
    } else {
      revisionResetNotice.value = true
    }
  },
)

watch(
  () => [props.documentTitle, props.counterpartyName, props.legalEntityName, props.revisionLabel, props.dueAt],
  ([title, counterparty, entity, rev, due]) => {
    if (!props.errorMessage) {
      draftDocumentTitle.value = title ?? ''
      draftCounterpartyName.value = counterparty ?? ''
      draftLegalEntityName.value = entity ?? ''
      draftRevisionLabel.value = rev ?? `v${props.expectedVersion}`
      draftDueAt.value = due ?? ''
    }
  },
)

watch(
  () => props.open,
  (isOpen, wasOpen) => {
    if (isOpen) {
      revisionResetNotice.value = false
    } else if (wasOpen) {
      props.initiatorEl?.focus()
    }
  },
)

function closeWizard() {
  emit('close')
  props.initiatorEl?.focus()
}

function handleKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape' && props.open) {
    event.preventDefault()
    closeWizard()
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
    documentTitle: effectiveDocumentTitle.value,
    counterpartyName: effectiveCounterpartyName.value,
    legalEntityName: effectiveLegalEntityName.value,
    revisionLabel: effectiveRevisionLabel.value,
    dueAt: effectiveDueAt.value || undefined,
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
      <div>
        <span class="signing-wizard__eyebrow">
          {{ isDemo ? 'Демонстрационный конверт · имитатор' : 'Подготовка конверта · имитатор' }}
        </span>
        <h2>{{ effectiveDocumentTitle || 'Новый договор' }}</h2>
      </div>
      <button type="button" data-testid="wizard-close" @click="closeWizard">
        Закрыть
      </button>
    </header>

    <p v-if="isDemo" role="note" class="signing-wizard__notice" data-testid="wizard-demo-notice">
      Демо-режим: отправка не передаётся внешнему провайдеру. Тестовые участники помечены явно.
    </p>

    <p
      v-if="revisionResetNotice"
      role="status"
      class="signing-wizard__notice signing-wizard__notice--warn"
      data-testid="wizard-revision-reset-notice"
    >
      Версия документа или профиля изменилась — требуется новая проверка и повторное подтверждение перед отправкой.
    </p>

    <p
      v-if="errorMessage"
      role="alert"
      class="signing-wizard__error"
      data-testid="wizard-error-banner"
    >
      {{ errorMessage }}
      <span v-if="errorStatus === 409 || errorStatus === 422 || errorStatus === 0">
        Введённые поля сохранены.
      </span>
    </p>

    <div class="signing-wizard__grid">
      <div class="signing-wizard__step">
        <h4>1. Документ и юридическое лицо</h4>
        <dl v-if="!allowFieldEditing" class="signing-wizard__summary">
          <dt>Юридическое лицо</dt>
          <dd data-testid="wizard-legal-entity">{{ effectiveLegalEntityName }}</dd>
          <dt>Контрагент</dt>
          <dd data-testid="wizard-counterparty">{{ effectiveCounterpartyName }}</dd>
          <dt>Ревизия / версия</dt>
          <dd class="signing-wizard__mono" data-testid="wizard-revision">
            {{ effectiveRevisionLabel }} (v{{ expectedVersion }})
          </dd>
          <template v-if="revisionDigest">
            <dt>Контрольная сумма SHA-256</dt>
            <dd class="signing-wizard__mono" data-testid="wizard-digest">{{ revisionDigest }}</dd>
          </template>
          <template v-if="effectiveDueAt">
            <dt>Срок подписания</dt>
            <dd data-testid="wizard-due-at">{{ effectiveDueAt }}</dd>
          </template>
          <dt>Обязательные поля</dt>
          <dd>{{ fieldsComplete ? 'Заполнены' : 'Требуется заполнение' }}</dd>
        </dl>

        <div v-else class="signing-wizard__fields">
          <label>
            <span>Название договора</span>
            <input
              v-model="draftDocumentTitle"
              type="text"
              data-testid="wizard-input-title"
              placeholder="Договор поставки №..."
            >
          </label>
          <label>
            <span>Юридическое лицо</span>
            <input
              v-model="draftLegalEntityName"
              type="text"
              data-testid="wizard-input-legal-entity"
              placeholder="ООО Ромашка"
            >
          </label>
          <label>
            <span>Контрагент</span>
            <input
              v-model="draftCounterpartyName"
              type="text"
              data-testid="wizard-input-counterparty"
              placeholder="ООО Контрагент"
            >
          </label>
          <label>
            <span>Метка ревизии</span>
            <input
              v-model="draftRevisionLabel"
              type="text"
              data-testid="wizard-input-revision"
              placeholder="rev-1"
            >
          </label>
          <label>
            <span>Срок подписания</span>
            <input
              v-model="draftDueAt"
              type="date"
              data-testid="wizard-input-due-at"
            >
          </label>
          <p class="signing-wizard__hint">
            Обязательные поля: <strong>{{ fieldsComplete ? 'Заполнены' : 'Требуется заполнение' }}</strong>
            · Профиль v{{ profileVersion }}
          </p>
        </div>
      </div>

      <div class="signing-wizard__step">
        <h4>2. Последовательность сторон и полномочия</h4>
        <p class="signing-wizard__hint">
          Порядок строгий: следующая обязательная сторона открывается только после подтверждения предыдущей.
        </p>
        <ol class="signing-wizard__parties" data-testid="wizard-party-order">
          <li
            v-for="(party, idx) in orderedParties"
            :key="party.partyId"
            :class="{ 'signing-wizard__party--first': idx === 0 }"
            :data-testid="`wizard-party-${party.ordinal}`"
          >
            <span class="signing-wizard__ordinal">#{{ party.ordinal }}</span>
            <div class="signing-wizard__party-body">
              <strong>{{ party.name }}</strong>
              <span class="signing-wizard__meta">
                {{ party.authorityRef }} · {{ party.required ? 'Обязательная' : 'Необязательная' }}
              </span>
            </div>
            <span
              v-if="party.isTestParticipant || isDemo"
              class="signing-wizard__badge"
              :data-testid="`wizard-party-test-badge-${party.ordinal}`"
            >
              Тестовый участник
            </span>
          </li>
        </ol>
      </div>
    </div>

    <div class="signing-wizard__review" data-testid="wizard-review-summary">
      <strong>Проверка перед отправкой:</strong>
      <span>
        документ «{{ effectiveDocumentTitle || '—' }}»,
        ревизия {{ effectiveRevisionLabel }} (v{{ expectedVersion }}),
        первая сторона — {{ firstParty ? `${firstParty.name} (${firstParty.authorityRef})` : 'не выбрана' }}<template v-if="effectiveDueAt">, срок {{ effectiveDueAt }}</template>.
      </span>
    </div>

    <label class="signing-wizard__confirm">
      <input
        v-model="testDispatchConfirmed"
        type="checkbox"
        data-testid="wizard-test-confirm"
        @change="revisionResetNotice = false"
      >
      <span>Подтверждаю тестовую отправку через имитатор (без реального провайдера)</span>
    </label>

    <footer class="signing-wizard__actions">
      <button type="button" data-testid="wizard-cancel" @click="closeWizard">Отмена</button>
      <button
        type="button"
        class="signing-wizard__submit"
        :disabled="!canSubmit"
        data-testid="wizard-submit"
        @click="submitDispatch"
      >
        {{ busy ? 'Отправка…' : 'Отправить первой стороне' }}
      </button>
    </footer>
  </section>
</template>

<style scoped>
.signing-wizard {
  display: grid;
  gap: 14px;
  padding: 18px;
  border: 1px solid var(--color-border-strong, #cbd5e1);
  border-radius: var(--radius-md, 8px);
  background: var(--color-bg-surface, #fff);
}
.signing-wizard__header {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 12px;
}
.signing-wizard__header h2 {
  margin: 2px 0 0;
  font-size: 18px;
}
.signing-wizard__eyebrow {
  font-size: 12px;
  color: var(--color-text-muted, #64748b);
}
.signing-wizard__notice {
  margin: 0;
  padding: 8px 12px;
  border-radius: 6px;
  font-size: 13px;
  background: var(--color-bg-subtle, #f1f5f9);
  border: 1px solid var(--color-border-subtle, #cbd5e1);
}
.signing-wizard__notice--warn {
  background: #fef3c7;
  border-color: #f59e0b;
  color: #78350f;
}
.signing-wizard__error {
  margin: 0;
  padding: 10px 12px;
  border-radius: 6px;
  font-size: 13px;
  background: #fee2e2;
  border: 1px solid #ef4444;
  color: #7f1d1d;
}
.signing-wizard__grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
  gap: 16px;
}
.signing-wizard__step {
  display: grid;
  gap: 10px;
  align-content: start;
}
.signing-wizard__step h4 {
  margin: 0;
  font-size: 14px;
}
.signing-wizard__summary {
  display: grid;
  grid-template-columns: minmax(120px, auto) 1fr;
  gap: 6px 12px;
  margin: 0;
  font-size: 13px;
}
.signing-wizard__summary dt {
  color: var(--color-text-muted, #64748b);
}
.signing-wizard__summary dd {
  margin: 0;
  word-break: break-word;
}
.signing-wizard__fields {
  display: grid;
  gap: 8px;
}
.signing-wizard__fields label {
  display: grid;
  gap: 4px;
  font-size: 13px;
}
.signing-wizard__fields input {
  padding: 6px 10px;
  border: 1px solid var(--color-border-strong, #cbd5e1);
  border-radius: 6px;
  font: inherit;
}
.signing-wizard__hint {
  margin: 0;
  font-size: 12px;
  color: var(--color-text-muted, #64748b);
}
.signing-wizard__mono {
  font-family: var(--font-mono, monospace);
  word-break: break-all;
}
.signing-wizard__parties {
  display: grid;
  gap: 8px;
  list-style: none;
  margin: 0;
  padding: 0;
}
.signing-wizard__parties li {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 8px 10px;
  border-radius: 6px;
  border: 1px solid var(--color-border-subtle, #e2e8f0);
}
.signing-wizard__party--first {
  border-color: var(--color-border-strong, #64748b);
  background: var(--color-bg-subtle, #f8fafc);
}
.signing-wizard__ordinal {
  font-weight: 700;
  font-size: 13px;
}
.signing-wizard__party-body {
  display: grid;
  gap: 2px;
  flex: 1;
  font-size: 13px;
}
.signing-wizard__meta {
  font-size: 12px;
  color: var(--color-text-muted, #64748b);
}
.signing-wizard__badge {
  font-size: 11px;
  padding: 2px 6px;
  border-radius: 999px;
  background: #fef3c7;
  color: #92400e;
  white-space: nowrap;
}
.signing-wizard__review {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  padding: 10px 12px;
  border-radius: 6px;
  background: var(--color-bg-subtle, #f8fafc);
  font-size: 13px;
}
.signing-wizard__confirm {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  font-size: 13px;
  cursor: pointer;
}
.signing-wizard__actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 8px;
}
.signing-wizard__submit {
  font-weight: 600;
}
</style>
