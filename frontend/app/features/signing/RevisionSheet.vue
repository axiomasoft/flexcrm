<script setup lang="ts">
import { computed } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import FxStatusDot from '~/components/ui/FxStatusDot.vue'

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
}

const props = withDefaults(
  defineProps<{
    show: boolean
    artifact: SigningArtifactDetail | null
    busy?: boolean
    error?: string
    downloadNotice?: string
  }>(),
  {
    busy: false,
    error: '',
    downloadNotice: '',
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

    <div v-if="artifact" class="signing-revision" data-signing-revision-sheet>
      <div class="signing-revision__status">
        <FxStatusDot :status="artifact.hold ? 'busy' : 'online'" :label="artifact.hold ? 'Удержание активно' : artifact.state" />
        <span>{{ artifact.state }}</span>
        <span v-if="artifact.hold" class="signing-revision__hold" data-signing-hold>Удержание активно</span>
      </div>

      <dl class="signing-revision__meta">
        <div>
          <dt>Артефакт</dt>
          <dd data-signing-artifact-id>{{ artifact.artifactId }}</dd>
        </div>
        <div>
          <dt>Узел Files</dt>
          <dd>{{ artifact.nodeId }}</dd>
        </div>
        <div>
          <dt>Тип и ревизия</dt>
          <dd>{{ artifact.revisionKind }} · {{ artifact.revisionRef }}</dd>
        </div>
        <div>
          <dt>Дата фиксации</dt>
          <dd>{{ artifact.issuedAt }}</dd>
        </div>
        <div v-if="canVerify && artifact.artifactDigest">
          <dt>Контрольная сумма SHA-256</dt>
          <dd class="signing-revision__digest" data-signing-digest>{{ artifact.artifactDigest }}</dd>
        </div>
      </dl>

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
  gap: 16px;
}
.signing-revision__status {
  display: flex;
  align-items: center;
  gap: 8px;
  font-weight: 600;
}
.signing-revision__hold {
  margin-left: auto;
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 12px;
  background: var(--color-bg-subtle);
  border: 1px solid var(--color-border-strong);
}
.signing-revision__meta {
  display: grid;
  gap: 10px;
  margin: 0;
}
.signing-revision__meta dt {
  font-size: 12px;
  color: var(--color-text-muted);
}
.signing-revision__meta dd {
  margin: 2px 0 0;
  word-break: break-all;
  font-family: var(--font-mono, monospace);
  font-size: 13px;
}
.signing-revision__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  justify-content: flex-end;
}
</style>
