<script setup lang="ts">
import { computed, ref } from 'vue'
import {
  arePriorRequiredPartiesConfirmed,
  canPartyStartAttempt,
  formatAttemptStateLabel,
  formatEnvelopeStateLabel,
  formatPartyStateLabel,
  getCurrentActiveParty,
  isAttemptCancellable,
  isAttemptReconcilable,
  isAttemptUncertainOrConflict,
  resolveSafeVaultHref,
  sortPartiesByOrdinal,
} from './signingRequest'

export interface SigningQueueParty {
  partyId: string
  ordinal: number
  identityRef: string
  authorityRef: string
  required: boolean
  state: 'waiting' | 'ready' | 'confirmed' | 'refused' | 'expired'
  name?: string
  isTestParticipant?: boolean
  latestAttemptId?: string | null
  latestAttemptState?: string | null
}

export interface SigningQueueProps {
  envelopeRef: string
  envelopeState: string
  parties: SigningQueueParty[]
  refusalReason?: string | null
  vaultDeepLink?: string | null
  canRecreateVersion?: boolean
  viewMode?: 'list' | 'board'
  allowDragToSigned?: false
  documentTitle?: string
  revisionLabel?: string | null
  revisionDigest?: string | null
  revisionChanged?: boolean
  processDueAt?: string | null
  demoMode?: boolean
  busy?: boolean
  errorMessage?: string
  errorStatus?: number | null
  requirePartyConfirmation?: boolean
}

const props = withDefaults(defineProps<SigningQueueProps>(), {
  viewMode: 'list',
  allowDragToSigned: false,
  refusalReason: null,
  vaultDeepLink: null,
  canRecreateVersion: false,
  documentTitle: '',
  revisionLabel: null,
  revisionDigest: null,
  revisionChanged: false,
  processDueAt: null,
  demoMode: false,
  busy: false,
  errorMessage: '',
  errorStatus: null,
  requirePartyConfirmation: false,
})

const emit = defineEmits<{
  startAttempt: [partyId: string]
  reconcileAttempt: [payload: { partyId: string; attemptId: string }]
  cancelAttempt: [payload: { partyId: string; attemptId: string }]
  recreateVersion: []
  'update:viewMode': [mode: 'list' | 'board']
  openRegisterSettings: []
}>()

const stageDropWarning = ref('')
const confirmingPartyId = ref<string | null>(null)

const sortedParties = computed(() => sortPartiesByOrdinal(props.parties))
const activeParty = computed(() => getCurrentActiveParty(sortedParties.value, props.envelopeState))
const safeVaultLink = computed(() => resolveSafeVaultHref(props.vaultDeepLink, props.envelopeRef))

const confirmingParty = computed(() =>
  confirmingPartyId.value
    ? sortedParties.value.find((p) => p.partyId === confirmingPartyId.value) ?? null
    : null,
)

const boardColumns = computed(() => [
  { key: 'draft', label: 'Черновик' },
  { key: 'ready', label: 'Готово к отправке' },
  { key: 'pending', label: 'На подписании' },
  { key: 'complete', label: 'Подписано' },
  { key: 'refused', label: 'Отказ' },
  { key: 'expired', label: 'Истекло' },
])

function isPartyBlockedBySequence(party: SigningQueueParty): boolean {
  return party.state !== 'confirmed' && !arePriorRequiredPartiesConfirmed(sortedParties.value, party.ordinal)
}

function partyCanStart(party: SigningQueueParty): boolean {
  return canPartyStartAttempt(sortedParties.value, party, props.envelopeState, {
    revisionChanged: props.revisionChanged,
    busy: props.busy,
  })
}

function requestStartAttempt(party: SigningQueueParty): void {
  if (!partyCanStart(party)) {
    return
  }
  if (props.requirePartyConfirmation) {
    confirmingPartyId.value = party.partyId
    return
  }
  emit('startAttempt', party.partyId)
}

function confirmStartAttempt(): void {
  if (!confirmingParty.value) return
  const target = confirmingParty.value
  confirmingPartyId.value = null
  if (!partyCanStart(target)) return
  emit('startAttempt', target.partyId)
}

function cancelConfirmation(): void {
  confirmingPartyId.value = null
}

function onDropStage(targetStage: string): void {
  // Dragging into "Подписано" (complete) is strictly forbidden; status comes only from verified evidence.
  if (targetStage === 'complete') {
    stageDropWarning.value =
      'Перенос в статус «Подписано» вручную запрещён: завершение фиксируется только по подтверждённому доказательству подписи.'
    return
  }
  stageDropWarning.value = ''
}
</script>

<template>
  <section class="signing-queue" data-testid="signing-queue">
    <header class="signing-queue__header">
      <div>
        <h3>Очередь подписания</h3>
        <div class="signing-queue__meta-line">
          <span class="signing-queue__state" data-testid="envelope-state">{{ props.envelopeState }}</span>
          <span class="signing-queue__state-label">{{ formatEnvelopeStateLabel(props.envelopeState) }}</span>
          <span v-if="props.revisionLabel" class="signing-queue__mono" data-testid="queue-revision">
            {{ props.revisionLabel }}
          </span>
          <span v-if="props.processDueAt" data-testid="queue-due-at">Срок: {{ props.processDueAt }}</span>
          <span v-if="props.demoMode" class="signing-queue__badge" data-testid="queue-demo-badge">
            Демо / имитатор
          </span>
        </div>
      </div>

      <div class="signing-queue__controls">
        <button
          type="button"
          data-testid="view-mode-list"
          :aria-pressed="props.viewMode === 'list'"
          @click="emit('update:viewMode', 'list')"
        >
          Список
        </button>
        <button
          type="button"
          data-testid="view-mode-board"
          :aria-pressed="props.viewMode === 'board'"
          @click="emit('update:viewMode', 'board')"
        >
          Доска
        </button>
        <button
          type="button"
          data-testid="open-register-settings"
          @click="emit('openRegisterSettings')"
        >
          Настройки колонок
        </button>
      </div>
    </header>

    <p v-if="props.revisionChanged" role="alert" class="signing-queue__alert signing-queue__alert--warn" data-testid="revision-changed-banner">
      Версия файла изменилась — требуется новая проверка и создание нового конверта перед отправкой попыток.
      <button
        v-if="props.canRecreateVersion"
        type="button"
        data-testid="recreate-version-btn"
        @click="emit('recreateVersion')"
      >
        Создать новую версию
      </button>
    </p>

    <p v-if="props.envelopeState === 'refused'" role="alert" class="signing-queue__alert signing-queue__alert--error" data-testid="refusal-banner">
      Подписание отклонено{{ props.refusalReason ? `: ${props.refusalReason}` : '' }}.
      <button
        v-if="props.canRecreateVersion"
        type="button"
        data-testid="recreate-version-btn"
        @click="emit('recreateVersion')"
      >
        Создать новую версию
      </button>
    </p>

    <p v-else-if="props.envelopeState === 'expired'" role="status" class="signing-queue__alert signing-queue__alert--warn" data-testid="expired-banner">
      Срок попытки подписания истёк. Создайте новый экземпляр для повторной отправки.
      <button
        v-if="props.canRecreateVersion"
        type="button"
        data-testid="recreate-version-btn"
        @click="emit('recreateVersion')"
      >
        Создать новую версию
      </button>
    </p>

    <p v-else-if="props.envelopeState === 'cancelled'" role="status" class="signing-queue__alert" data-testid="cancelled-banner">
      Конверт отменён. Новые попытки подписания заблокированы.
    </p>

    <p v-if="stageDropWarning" role="alert" class="signing-queue__alert signing-queue__alert--warn" data-testid="drop-complete-blocked">
      {{ stageDropWarning }}
    </p>

    <p v-if="props.errorMessage" role="alert" class="signing-queue__alert signing-queue__alert--error" data-testid="queue-error-banner">
      {{ props.errorMessage }}
      <span v-if="props.errorStatus === 409 || props.errorStatus === 422 || props.errorStatus === 0">
        Текущее состояние сохранено.
      </span>
    </p>

    <div
      v-if="confirmingParty"
      role="dialog"
      aria-label="Подтверждение действия стороны"
      class="signing-queue__confirm-panel"
      data-testid="party-confirm-panel"
    >
      <p>
        <strong>Подтвердите отправку попытки:</strong>
        сторона «{{ confirmingParty.name || confirmingParty.authorityRef }}» (шаг #{{ confirmingParty.ordinal }}),
        документ «{{ props.documentTitle || props.envelopeRef }}»<template v-if="props.revisionLabel">, ревизия {{ props.revisionLabel }}</template>.
      </p>
      <div class="signing-queue__confirm-actions">
        <button type="button" data-testid="party-confirm-cancel" @click="cancelConfirmation">Отмена</button>
        <button type="button" data-testid="party-confirm-submit" @click="confirmStartAttempt">
          Подтвердить отправку
        </button>
      </div>
    </div>

    <div v-if="props.viewMode === 'board'" class="signing-queue__board" data-testid="signing-queue-board">
      <div
        v-for="col in boardColumns"
        :key="col.key"
        class="signing-queue__board-col"
        :class="{ 'signing-queue__board-col--active': props.envelopeState === col.key }"
        :data-testid="`board-col-${col.key}`"
        @dragover.prevent
        @drop.prevent="onDropStage(col.key)"
      >
        <header class="signing-queue__board-title">
          <strong>{{ col.label }}</strong>
          <button
            v-if="col.key === 'complete'"
            type="button"
            class="signing-queue__hidden-drop-probe"
            data-testid="board-try-complete"
            @click="onDropStage('complete')"
          >
            Перенести сюда
          </button>
        </header>
        <div
          v-if="props.envelopeState === col.key"
          draggable="true"
          class="signing-queue__board-card"
          data-testid="board-active-card"
        >
          <strong>{{ props.documentTitle || props.envelopeRef }}</strong>
          <span>{{ formatEnvelopeStateLabel(props.envelopeState) }}</span>
          <span v-if="activeParty">Текущий: шаг #{{ activeParty.ordinal }} ({{ activeParty.authorityRef }})</span>
        </div>
        <p v-else class="signing-queue__board-empty">—</p>
      </div>
    </div>

    <ol class="signing-queue__list" data-testid="signing-queue-list">
      <li
        v-for="party in sortedParties"
        :key="party.partyId"
        class="signing-queue__row"
        :class="{
          'signing-queue__row--active': activeParty?.partyId === party.partyId,
          'signing-queue__row--blocked': isPartyBlockedBySequence(party),
        }"
        :data-testid="`party-row-${party.ordinal}`"
        :data-active-party="activeParty?.partyId === party.partyId ? 'true' : undefined"
      >
        <div class="signing-queue__row-info">
          <span class="signing-queue__ordinal">Шаг {{ party.ordinal }}</span>
          <strong>{{ party.name || party.authorityRef }}</strong>
          <span class="signing-queue__authority">{{ party.authorityRef }}</span>
          <span v-if="party.isTestParticipant || props.demoMode" class="signing-queue__badge">
            Тестовый участник
          </span>
          <span
            v-if="activeParty?.partyId === party.partyId"
            class="signing-queue__badge signing-queue__badge--active"
            :data-testid="`active-party-badge-${party.ordinal}`"
          >
            Текущий участник
          </span>
        </div>

        <div class="signing-queue__row-status">
          <strong :data-testid="`party-state-${party.ordinal}`">{{ party.state }}</strong>
          <span class="signing-queue__state-label">{{ formatPartyStateLabel(party.state) }}</span>
          <span
            v-if="party.latestAttemptState"
            class="signing-queue__attempt"
            :class="{ 'signing-queue__attempt--uncertain': isAttemptUncertainOrConflict(party.latestAttemptState) }"
            :data-testid="`attempt-state-${party.ordinal}`"
          >
            ({{ party.latestAttemptState }} — {{ formatAttemptStateLabel(party.latestAttemptState) }})
          </span>
        </div>

        <div class="signing-queue__row-actions">
          <button
            v-if="partyCanStart(party)"
            type="button"
            :data-testid="`start-attempt-${party.ordinal}`"
            @click="requestStartAttempt(party)"
          >
            Отправить попытку
          </button>
          <span
            v-else-if="isPartyBlockedBySequence(party)"
            class="signing-queue__sequence-lock"
            :data-testid="`sequence-lock-${party.ordinal}`"
          >
            Ожидает подтверждения предыдущей стороны
          </span>

          <button
            v-if="party.latestAttemptId && isAttemptReconcilable(party.latestAttemptState)"
            type="button"
            :disabled="props.busy"
            :data-testid="`reconcile-attempt-${party.ordinal}`"
            @click="emit('reconcileAttempt', { partyId: party.partyId, attemptId: party.latestAttemptId })"
          >
            Сверить результат
          </button>

          <button
            v-if="party.latestAttemptId && isAttemptCancellable(party.latestAttemptState)"
            type="button"
            :disabled="props.busy"
            :data-testid="`cancel-attempt-${party.ordinal}`"
            @click="emit('cancelAttempt', { partyId: party.partyId, attemptId: party.latestAttemptId })"
          >
            Отменить попытку
          </button>
        </div>
      </li>
    </ol>

    <footer
      v-if="props.envelopeState === 'complete' && safeVaultLink"
      class="signing-queue__footer"
      data-testid="vault-link-footer"
    >
      <a :href="safeVaultLink" data-testid="vault-deep-link">Открыть в сейфе</a>
    </footer>
  </section>
</template>

<style scoped>
.signing-queue {
  display: grid;
  gap: 12px;
  padding: 16px;
  border: 1px solid var(--color-border-subtle, #e2e8f0);
  border-radius: var(--radius-md, 8px);
  background: var(--color-bg-surface, #fff);
}
.signing-queue__header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-start;
  gap: 12px;
}
.signing-queue__header h3 {
  margin: 0;
  font-size: 16px;
}
.signing-queue__meta-line {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-top: 4px;
  font-size: 13px;
}
.signing-queue__state {
  font-family: var(--font-mono, monospace);
  font-weight: 600;
}
.signing-queue__state-label {
  color: var(--color-text-muted, #64748b);
}
.signing-queue__mono {
  font-family: var(--font-mono, monospace);
}
.signing-queue__controls {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.signing-queue__controls button[aria-pressed='true'] {
  font-weight: 700;
  border-color: var(--color-border-strong, #334155);
}
.signing-queue__alert {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin: 0;
  padding: 10px 12px;
  border-radius: 6px;
  font-size: 13px;
  background: var(--color-bg-subtle, #f1f5f9);
  border: 1px solid var(--color-border-subtle, #cbd5e1);
}
.signing-queue__alert--warn {
  background: #fef3c7;
  border-color: #f59e0b;
  color: #78350f;
}
.signing-queue__alert--error {
  background: #fee2e2;
  border-color: #ef4444;
  color: #7f1d1d;
}
.signing-queue__confirm-panel {
  display: grid;
  gap: 10px;
  padding: 12px;
  border-radius: 6px;
  border: 1px solid var(--color-border-strong, #64748b);
  background: var(--color-bg-subtle, #f8fafc);
  font-size: 13px;
}
.signing-queue__confirm-panel p {
  margin: 0;
}
.signing-queue__confirm-actions {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}
.signing-queue__board {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
  gap: 8px;
}
.signing-queue__board-col {
  display: grid;
  gap: 8px;
  align-content: start;
  padding: 8px;
  border-radius: 6px;
  border: 1px dashed var(--color-border-subtle, #cbd5e1);
  background: var(--color-bg-subtle, #f8fafc);
  font-size: 12px;
}
.signing-queue__board-col--active {
  border-style: solid;
  border-color: var(--color-border-strong, #334155);
}
.signing-queue__board-title {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 6px;
}
.signing-queue__hidden-drop-probe {
  font-size: 11px;
  padding: 2px 6px;
}
.signing-queue__board-card {
  display: grid;
  gap: 4px;
  padding: 8px;
  border-radius: 6px;
  border: 1px solid var(--color-border-strong, #94a3b8);
  background: var(--color-bg-surface, #fff);
}
.signing-queue__board-empty {
  margin: 0;
  color: var(--color-text-muted, #94a3b8);
}
.signing-queue__list {
  display: grid;
  gap: 8px;
  list-style: none;
  margin: 0;
  padding: 0;
}
.signing-queue__row {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 10px;
  padding: 10px 12px;
  border-radius: 6px;
  border: 1px solid var(--color-border-subtle, #e2e8f0);
}
.signing-queue__row--active {
  border-color: var(--color-border-strong, #334155);
  background: var(--color-bg-subtle, #f8fafc);
}
.signing-queue__row--blocked {
  opacity: 0.85;
}
.signing-queue__row-info,
.signing-queue__row-status,
.signing-queue__row-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  font-size: 13px;
}
.signing-queue__ordinal {
  font-weight: 700;
}
.signing-queue__authority {
  color: var(--color-text-muted, #64748b);
  font-size: 12px;
}
.signing-queue__attempt--uncertain {
  color: #92400e;
  font-weight: 600;
}
.signing-queue__sequence-lock {
  font-size: 12px;
  color: var(--color-text-muted, #64748b);
}
.signing-queue__badge {
  font-size: 11px;
  padding: 2px 6px;
  border-radius: 999px;
  background: #fef3c7;
  color: #92400e;
}
.signing-queue__badge--active {
  background: #dbeafe;
  color: #1e40af;
}
.signing-queue__footer {
  display: flex;
  justify-content: flex-end;
  padding-top: 8px;
  border-top: 1px solid var(--color-border-subtle, #e2e8f0);
}
</style>
