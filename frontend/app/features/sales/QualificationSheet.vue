<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxInput from '~/components/ui/FxInput.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import { FxFlex, FxFormItem, FxTag, FxText } from '~/components/ui/controls'
import ClientPicker, {
  createSalesApi,
  emptyClientPickerValue,
  formatMinorAmount,
  getSalesErrorMessage,
  isSalesConflict,
  isValidUuid,
  newSalesIdempotencyKey,
  type ClientPickerValue,
  type LeadMode,
  type QualificationOutcome,
  type QualificationPayload,
  type QualificationSource,
  type SalesApi,
} from './ClientPicker.vue'

const props = withDefaults(
  defineProps<{
    show: boolean
    source: QualificationSource | null
    leadMode: LeadMode
    api?: SalesApi
  }>(),
  {
    api: undefined,
  },
)

const emit = defineEmits<{
  close: []
  afterLeave: []
  converted: [outcome: QualificationOutcome]
  refresh: []
}>()

const targetTitle = ref('')
const currentVersion = ref(1)
const clientValue = ref<ClientPickerValue>(emptyClientPickerValue())

const submitting = ref(false)
const refreshing = ref(false)
const errorMessage = ref<string | null>(null)
const conflictMessage = ref<string | null>(null)
const canRetrySameKey = ref(false)
const lastIdempotencyKey = ref<string | null>(null)
const outcome = ref<QualificationOutcome | null>(null)

// Held across retries for identical command bytes; cleared on payload/version change or 409 refresh.
let pendingCommand: { signature: string; key: string } | null = null

const resolvedApi = computed(() => props.api ?? createSalesApi())

const isDirectDeal = computed(() => {
  if (!props.source) return true
  if (props.source.entity === 'lead') return true
  return props.leadMode !== 'enabled'
})

const qualificationPath = computed<'direct' | 'via_lead'>(() =>
  isDirectDeal.value ? 'direct' : 'via_lead',
)

const sheetTitle = computed(() => {
  if (!props.source) return 'Квалификация'
  if (props.source.entity === 'lead') return 'Конвертация лида в сделку'
  return isDirectDeal.value
    ? 'Квалификация обращения в сделку'
    : 'Квалификация обращения в лид'
})

const pathLabel = computed(() => {
  if (!props.source) return ''
  if (props.source.entity === 'lead') return 'Лид → Сделка'
  return isDirectDeal.value
    ? 'Обращение → Сделка (прямой путь)'
    : 'Обращение → Лид → Сделка'
})

const submitLabel = computed(() => {
  if (!props.source) return 'Квалифицировать'
  return isDirectDeal.value ? 'Создать сделку' : 'Создать лид'
})

const alreadyConverted = computed(() => props.source?.status === 'converted')

function resetFromSource(source: QualificationSource | null): void {
  pendingCommand = null
  lastIdempotencyKey.value = null
  canRetrySameKey.value = false
  errorMessage.value = null
  conflictMessage.value = null
  outcome.value = null
  if (!source) {
    targetTitle.value = ''
    currentVersion.value = 1
    clientValue.value = emptyClientPickerValue()
    return
  }
  targetTitle.value = source.title
  currentVersion.value = source.version
  clientValue.value = emptyClientPickerValue({
    contactId: source.contactId ?? null,
    contactName: source.requesterName ?? '',
    companyId: source.companyId ?? null,
    companyName: source.requesterCompanyName ?? '',
  })
}

watch(
  () => [props.show, props.source?.id, props.source?.entity] as const,
  ([isOpen]) => {
    if (isOpen) {
      resetFromSource(props.source)
    }
  },
  { immediate: true },
)

watch(
  () => props.source?.version,
  (nextVersion) => {
    if (typeof nextVersion === 'number' && props.show && !submitting.value) {
      currentVersion.value = nextVersion
    }
  },
)

function buildPayload(): QualificationPayload {
  const payload: QualificationPayload = { version: currentVersion.value }
  const title = targetTitle.value.trim()
  if (title) payload.title = title
  if (props.source?.pipelineId && isValidUuid(props.source.pipelineId)) {
    payload.pipeline_id = props.source.pipelineId
  }

  // Backend ConversionInput rejects sending both *_id and *_name simultaneously.
  if (clientValue.value.contactMode === 'existing' && clientValue.value.contactId) {
    payload.contact_id = clientValue.value.contactId
  } else if (clientValue.value.contactMode === 'new' && clientValue.value.contactName.trim()) {
    payload.contact_name = clientValue.value.contactName.trim()
  }

  if (clientValue.value.companyMode === 'existing' && clientValue.value.companyId) {
    payload.crm_company_id = clientValue.value.companyId
  } else if (clientValue.value.companyMode === 'new' && clientValue.value.companyName.trim()) {
    payload.company_name = clientValue.value.companyName.trim()
  }

  return payload
}

function getOrCreateCommandKey(signature: string, forceReuse: boolean): string {
  if (pendingCommand && (forceReuse || pendingCommand.signature === signature)) {
    return pendingCommand.key
  }
  const key = newSalesIdempotencyKey()
  pendingCommand = { signature, key }
  return key
}

async function rereadAfterConflict(source: QualificationSource): Promise<void> {
  refreshing.value = true
  try {
    if (source.entity === 'request') {
      const fresh = await resolvedApi.value.getRequest(source.id)
      currentVersion.value = fresh.version
      if (fresh.subject && !targetTitle.value.trim()) targetTitle.value = fresh.subject
    } else {
      const fresh = await resolvedApi.value.getLead(source.id)
      currentVersion.value = fresh.version
      if (fresh.title && !targetTitle.value.trim()) targetTitle.value = fresh.title
    }
  } catch {
    // Keep the conflict banner visible even if re-read fails; parent refresh will also run.
  } finally {
    refreshing.value = false
    emit('refresh')
  }
}

async function submit(forceReuse = false): Promise<void> {
  const source = props.source
  if (!source || submitting.value || outcome.value || alreadyConverted.value) return

  const payload = buildPayload()
  const signature = JSON.stringify({ entity: source.entity, id: source.id, payload })
  const key = getOrCreateCommandKey(signature, forceReuse)
  lastIdempotencyKey.value = key

  submitting.value = true
  errorMessage.value = null
  conflictMessage.value = null
  canRetrySameKey.value = false

  try {
    const receipt =
      source.entity === 'request'
        ? await resolvedApi.value.convertRequest(source.id, payload, key)
        : await resolvedApi.value.convertLead(source.id, payload, key)

    const result: QualificationOutcome = {
      entity_type: receipt.entity_type,
      entity_id: receipt.entity_id,
      source_version: receipt.source_version,
      path: receipt.entity_type === 'lead' ? 'via_lead' : 'direct',
    }
    currentVersion.value = receipt.source_version
    pendingCommand = null
    outcome.value = result
    emit('converted', result)
  } catch (err) {
    if (isSalesConflict(err)) {
      // Conflict invalidates the stale command so the user retries with refreshed version & new key.
      pendingCommand = null
      canRetrySameKey.value = false
      conflictMessage.value =
        err.errorCode === 'lead_mode_changed'
          ? 'Режим лидов изменился. Запись перечитана — проверьте новый путь квалификации и повторите.'
          : err.errorCode === 'request_already_converted' || err.errorCode === 'lead_already_converted'
            ? 'Запись уже была квалифицирована ранее. Данные обновлены.'
            : `${getSalesErrorMessage(err, 'Запись изменилась на сервере.')} Данные перечитаны — повторите отправку.`
      await rereadAfterConflict(source)
    } else {
      errorMessage.value = getSalesErrorMessage(err, 'Не удалось выполнить квалификацию. Повторите попытку.')
      canRetrySameKey.value = true
    }
  } finally {
    submitting.value = false
  }
}

function requestClose(): void {
  if (submitting.value) return
  emit('close')
}

function handleAfterLeave(): void {
  resetFromSource(null)
  emit('afterLeave')
}
</script>

<template>
  <FxSheet
    :show="show"
    :title="sheetTitle"
    :width="620"
    :busy="submitting"
    @close="requestClose"
    @after-leave="handleAfterLeave"
  >
    <div
      v-if="source"
      class="fx-qual-sheet"
      data-qualification-sheet
      :data-qualification-path="qualificationPath"
      :data-qualification-idempotency-key="lastIdempotencyKey ?? undefined"
    >
      <div class="fx-qual-sheet__meta">
        <FxTag
          size="small"
          :type="isDirectDeal ? 'success' : 'info'"
          data-qualification-path-badge
        >
          {{ pathLabel }}
        </FxTag>
        <FxText depth="3" data-qualification-version>Версия: v{{ currentVersion }}</FxText>
        <FxText
          v-if="source.estimatedAmountMinor !== undefined && source.estimatedAmountMinor !== null"
          depth="3"
        >
          Оценка: {{ formatMinorAmount(source.estimatedAmountMinor, source.currency) }}
        </FxText>
      </div>

      <FxAlert
        v-if="source.entity === 'request' && isDirectDeal"
        type="info"
        data-direct-path-hint
      >
        Активен режим <strong>{{ leadMode }}</strong>: обращение конвертируется напрямую в сделку, минуя этап лида.
      </FxAlert>

      <FxAlert
        v-if="outcome"
        type="success"
        data-qualification-success
        :data-converted-entity-type="outcome.entity_type"
        :data-converted-entity-id="outcome.entity_id"
      >
        {{ outcome.entity_type === 'deal' ? 'Создана сделка' : 'Создан лид' }}:
        <code>{{ outcome.entity_id }}</code>
        (версия источника: v{{ outcome.source_version }}).
      </FxAlert>

      <FxAlert v-if="conflictMessage" type="warning" data-qualification-conflict>
        {{ conflictMessage }}
        <span v-if="refreshing"> Обновление данных…</span>
      </FxAlert>

      <FxAlert v-if="errorMessage" type="error" data-qualification-error>
        {{ errorMessage }}
        <span v-if="lastIdempotencyKey" class="fx-qual-sheet__key-note">
          Ключ идемпотентности сохранён для безопасного повтора.
        </span>
      </FxAlert>

      <template v-if="!outcome">
        <FxFormItem
          :label="isDirectDeal ? 'Название сделки' : 'Название лида'"
          :show-feedback="false"
        >
          <FxInput
            v-model="targetTitle"
            placeholder="Введите название…"
            :disabled="submitting || alreadyConverted"
            data-qualification-title
          />
        </FxFormItem>

        <ClientPicker
          v-model="clientValue"
          :api="resolvedApi"
          :disabled="submitting || alreadyConverted"
          :active="show"
        />
      </template>

      <FxFlex justify="end" :size="8" class="fx-qual-sheet__footer">
        <FxButton :disabled="submitting" data-qualification-cancel @click="requestClose">
          {{ outcome ? 'Закрыть' : 'Отмена' }}
        </FxButton>
        <FxButton
          v-if="!outcome && canRetrySameKey"
          type="warning"
          secondary
          :loading="submitting"
          :disabled="alreadyConverted"
          data-qualification-retry
          @click="submit(true)"
        >
          Повторить с тем же ключом
        </FxButton>
        <FxButton
          v-if="!outcome"
          type="primary"
          :loading="submitting"
          :disabled="alreadyConverted || refreshing"
          data-qualification-submit
          @click="submit(false)"
        >
          {{ submitLabel }}
        </FxButton>
      </FxFlex>
    </div>
  </FxSheet>
</template>

<style scoped lang="scss">
.fx-qual-sheet {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.fx-qual-sheet__meta {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--spacing-sm);
  font-size: 13px;
}

.fx-qual-sheet__key-note {
  display: block;
  margin-top: 4px;
  font-size: 12px;
  opacity: 0.9;
}

.fx-qual-sheet__footer {
  padding-top: var(--spacing-xs);
  border-top: 1px solid var(--color-border);
}
</style>
