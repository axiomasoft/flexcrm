<script setup lang="ts">
import { computed } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import FxStatusDot from '~/components/ui/FxStatusDot.vue'

export interface SigningArtifactReceipt {
  id: string
  kind: string
  label: string
  digest?: string
}

export interface SigningArtifactHistoryEvent {
  id: string
  at: string
  label: string
  detail?: string
}

export interface SigningArtifactDetail {
  artifactId: string
  nodeId: string
  revisionKind: 'file' | 'document'
  revisionRef: string
  state: string
  hold: boolean
  capabilities: string[]
  issuedAt: string
  artifactDigest?: string
  envelopeRef?: string
  receipts?: SigningArtifactReceipt[]
  history?: SigningArtifactHistoryEvent[]
}

const STATE_LABELS: Record<string, string> = {
  sealed: 'Закреплено',
  held: 'На удержании',
}

const KIND_LABELS: Record<string, string> = {
  file: 'Файл',
  document: 'Документ',
}

const props = withDefaults(
  defineProps<{
    show: boolean
    artifact: SigningArtifactDetail | null
    busy?: boolean
    error?: string
    downloadNotice?: string
    verified?: boolean
    envelopeRef?: string
  }>(),
  {
    busy: false,
    error: '',
    downloadNotice: '',
    verified: false,
    envelopeRef: '',
  },
)

const emit = defineEmits<{
  close: []
  afterLeave: []
  download: [artifact: SigningArtifactDetail]
  verify: [artifact: SigningArtifactDetail]
}>()

const canVerify = computed(() => Boolean(props.artifact?.capabilities.includes('verify')))
const canDownload = computed(() => Boolean(props.artifact?.capabilities.includes('download')))
const hasDigest = computed(() => Boolean(canVerify.value && props.artifact?.artifactDigest?.trim()))
const hasConfirmingMaterials = computed(() =>
  Boolean(hasDigest.value || (props.artifact?.receipts && props.artifact.receipts.length > 0)),
)
const verificationState = computed<'verified' | 'unverified' | 'missing'>(() => {
  if (!hasConfirmingMaterials.value) return 'missing'
  if (props.verified && hasDigest.value) return 'verified'
  return 'unverified'
})
const verificationLabel = computed(() => {
  if (verificationState.value === 'verified') return 'Проверено'
  if (verificationState.value === 'unverified') return 'Не сверено'
  return 'Нет подтверждающих данных'
})
const stateLabel = computed(() => {
  const raw = props.artifact?.state ?? ''
  return STATE_LABELS[raw] ?? raw
})
const kindLabel = computed(() => {
  const raw = props.artifact?.revisionKind ?? ''
  return KIND_LABELS[raw] ?? raw
})
const effectiveEnvelopeRef = computed(() =>
  (props.artifact?.envelopeRef || props.envelopeRef || '').trim(),
)
const historyItems = computed<SigningArtifactHistoryEvent[]>(() => {
  if (!props.artifact) return []
  if (props.artifact.history && props.artifact.history.length > 0) {
    return props.artifact.history
  }
  const events: SigningArtifactHistoryEvent[] = [
    {
      id: `issued-${props.artifact.artifactId}`,
      at: props.artifact.issuedAt,
      label: 'Фиксация ревизии в сейфе',
      detail: `${kindLabel.value} · ${props.artifact.revisionRef}`,
    },
  ]
  if (props.artifact.hold) {
    events.push({
      id: `hold-${props.artifact.artifactId}`,
      at: props.artifact.issuedAt,
      label: 'Удержание активно',
      detail: 'Удаление и замена экземпляра заблокированы до снятия удержания.',
    })
  }
  return events
})
</script>

<template>
  <FxSheet
    :show="show"
    title="Закреплённая ревизия"
    :width="560"
    :busy="busy"
    @close="emit('close')"
    @after-leave="emit('afterLeave')"
  >
    <FxAlert v-if="error" type="error">{{ error }}</FxAlert>
    <FxAlert v-if="downloadNotice" type="info">{{ downloadNotice }}</FxAlert>

    <p v-if="busy && !artifact" class="signing-revision__loading" role="status">
      Загрузка сведений о ревизии…
    </p>

    <div v-if="artifact" class="signing-revision" data-signing-revision-sheet>
      <div class="signing-revision__hero">
        <div class="signing-revision__status">
          <FxStatusDot
            :status="artifact.hold ? 'busy' : verificationState === 'verified' ? 'online' : 'offline'"
            :label="artifact.hold ? 'Удержание активно' : stateLabel"
          />
          <span>{{ stateLabel }}</span>
          <span v-if="artifact.hold" class="signing-revision__badge signing-revision__hold" data-signing-hold>
            Удержание активно
          </span>
        </div>
        <div
          class="signing-revision__verification"
          :class="`signing-revision__verification--${verificationState}`"
          data-signing-verification-status
          :data-verification-state="verificationState"
        >
          {{ verificationLabel }}
        </div>
      </div>

      <dl class="signing-revision__primary">
        <div>
          <dt>Артефакт</dt>
          <dd data-signing-artifact-id>{{ artifact.artifactId }}</dd>
        </div>
      </dl>

      <details open class="signing-revision__section" data-signing-details>
        <summary>Сведения о ревизии</summary>
        <dl class="signing-revision__meta">
          <div>
            <dt>Узел Files</dt>
            <dd>{{ artifact.nodeId }}</dd>
          </div>
          <div>
            <dt>Тип и ревизия</dt>
            <dd>{{ kindLabel }} ({{ artifact.revisionKind }}) · {{ artifact.revisionRef }}</dd>
          </div>
          <div v-if="effectiveEnvelopeRef">
            <dt>Конверт подписания</dt>
            <dd data-signing-envelope-ref>{{ effectiveEnvelopeRef }}</dd>
          </div>
          <div>
            <dt>Дата фиксации</dt>
            <dd>{{ artifact.issuedAt }}</dd>
          </div>
        </dl>
      </details>

      <details
        :open="hasConfirmingMaterials ? true : undefined"
        class="signing-revision__section"
        data-signing-materials
      >
        <summary>Подтверждающие материалы и квитанции</summary>
        <div v-if="hasConfirmingMaterials" class="signing-revision__materials">
          <dl v-if="hasDigest" class="signing-revision__meta">
            <div>
              <dt>Контрольная сумма SHA-256</dt>
              <dd class="signing-revision__digest" data-signing-digest>{{ artifact.artifactDigest }}</dd>
            </div>
          </dl>
          <ul v-if="artifact.receipts && artifact.receipts.length > 0" class="signing-revision__list">
            <li v-for="receipt in artifact.receipts" :key="receipt.id">
              <strong>{{ receipt.label }}</strong>
              <span class="signing-revision__list-meta">{{ receipt.kind }}</span>
              <div v-if="receipt.digest" class="signing-revision__digest">{{ receipt.digest }}</div>
            </li>
          </ul>
        </div>
        <p v-else class="signing-revision__empty-note" data-signing-no-materials>
          Подтверждающие данные (контрольная сумма, сертификат или квитанция) недоступны для текущей роли или ещё не зафиксированы.
        </p>
      </details>

      <details class="signing-revision__section" data-signing-history>
        <summary>История ревизии</summary>
        <ul class="signing-revision__list">
          <li v-for="entry in historyItems" :key="entry.id">
            <strong>{{ entry.label }}</strong>
            <span class="signing-revision__list-meta">{{ entry.at }}</span>
            <div v-if="entry.detail" class="signing-revision__list-detail">{{ entry.detail }}</div>
          </li>
        </ul>
      </details>

      <div class="signing-revision__actions">
        <FxButton
          v-if="canVerify"
          secondary
          :disabled="busy"
          data-signing-action="verify"
          @click="emit('verify', artifact)"
        >
          Проверить целостность
        </FxButton>
        <FxButton
          v-if="canDownload"
          type="primary"
          :loading="busy"
          :disabled="busy"
          data-signing-action="download"
          @click="emit('download', artifact)"
        >
          Скачать копию
        </FxButton>
      </div>
    </div>
  </FxSheet>
</template>

<style scoped>
.signing-revision {
  display: grid;
  gap: 14px;
}
.signing-revision__loading {
  margin: 0;
  font-size: 13px;
  color: var(--color-text-muted);
}
.signing-revision__hero {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}
.signing-revision__status {
  display: flex;
  align-items: center;
  gap: 8px;
  font-weight: 600;
}
.signing-revision__badge,
.signing-revision__verification {
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 500;
  background: var(--color-bg-subtle);
  border: 1px solid var(--color-border-strong);
}
.signing-revision__verification--verified {
  border-color: var(--color-status-success, var(--color-border-strong));
}
.signing-revision__verification--missing {
  color: var(--color-text-muted);
}
.signing-revision__primary,
.signing-revision__meta {
  display: grid;
  gap: 10px;
  margin: 0;
}
.signing-revision__primary dt,
.signing-revision__meta dt {
  font-size: 12px;
  color: var(--color-text-muted);
}
.signing-revision__primary dd,
.signing-revision__meta dd {
  margin: 2px 0 0;
  word-break: break-all;
  font-family: var(--font-mono, monospace);
  font-size: 13px;
}
.signing-revision__section {
  border: 1px solid var(--color-border-subtle);
  border-radius: var(--radius-md, 6px);
  padding: 8px 12px;
}
.signing-revision__section > summary {
  cursor: pointer;
  font-size: 13px;
  font-weight: 600;
  list-style-position: inside;
}
.signing-revision__section[open] > summary {
  margin-bottom: 10px;
}
.signing-revision__materials {
  display: grid;
  gap: 10px;
}
.signing-revision__list {
  display: grid;
  gap: 8px;
  margin: 0;
  padding: 0;
  list-style: none;
  font-size: 13px;
}
.signing-revision__list-meta {
  margin-left: 8px;
  font-size: 12px;
  color: var(--color-text-muted);
}
.signing-revision__list-detail {
  margin-top: 2px;
  font-size: 12px;
  color: var(--color-text-muted);
  word-break: break-all;
}
.signing-revision__empty-note {
  margin: 0;
  font-size: 13px;
  color: var(--color-text-muted);
}
.signing-revision__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  justify-content: flex-end;
}
</style>
