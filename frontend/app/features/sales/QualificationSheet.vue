<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxInput from '~/components/ui/FxInput.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import { FxFlex, FxFormItem, FxTag, FxText } from '~/components/ui/controls'
import { useSessionStore } from '~/stores/session.store'
import ClientPicker, {
  createSalesApi,
  emptyClientPickerValue,
  extractSalesValidationDetails,
  formatMinorAmount,
  formatWaitTime,
  getSalesErrorMessage,
  isSalesAbortError,
  isSalesConflict,
  isSalesForbidden,
  isSalesNetworkError,
  isSalesUnprocessable,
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
  openExisting: [outcome: QualificationOutcome]
  openClient: [client: { entityType: 'contact' | 'company'; id: string }]
  refresh: []
}>()

const session = useSessionStore()
let sheetController = new AbortController()

const targetTitle = ref('')
const currentVersion = ref(1)
const clientValue = ref<ClientPickerValue>(emptyClientPickerValue())

const submitting = ref(false)
const refreshing = ref(false)
const errorMessage = ref<string | null>(null)
const validationDetails = ref<string[]>([])
const conflictMessage = ref<string | null>(null)
const forbiddenMessage = ref<string | null>(null)
const canRetrySameKey = ref(false)
const lastIdempotencyKey = ref<string | null>(null)
const outcome = ref<QualificationOutcome | null>(null)
const existingResult = ref<QualificationOutcome | null>(null)

// Held across retries for identical command bytes; cleared on payload/version change, 403/422, or 409 refresh.
let pendingCommand: { signature: string; key: string } | null = null

const resolvedApi = computed(() => props.api ?? createSalesApi({ signal: sheetController.signal }))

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

const alreadyConverted = computed(
  () => props.source?.status === 'converted' || existingResult.value !== null,
)

const isDirty = computed(() => {
  const source = props.source
  if (!source) return false
  if (targetTitle.value !== source.title) return true
  if (clientValue.value.contactId !== (source.contactId ?? null)) return true
  if (clientValue.value.companyId !== (source.companyId ?? null)) return true
  if (clientValue.value.contactMode === 'new' && clientValue.value.contactName.trim().length > 0) return true
  if (clientValue.value.companyMode === 'new' && clientValue.value.companyName.trim().length > 0) return true
  return false
})

const plannedLinks = computed<string[]>(() => {
  const source = props.source
  if (!source) return []
  const links: string[] = []
  const srcLabel = source.entity === 'request' ? 'Обращение' : 'Лид'
  const dstLabel = isDirectDeal.value ? 'Сделка' : 'Лид'
  const title = targetTitle.value.trim() || source.title
  links.push(`${srcLabel} → ${dstLabel}: «${title}»`)

  const hasContact =
    (clientValue.value.contactMode === 'existing' && Boolean(clientValue.value.contactId)) ||
    (clientValue.value.contactMode === 'new' && Boolean(clientValue.value.contactName.trim()))
  const hasCompany =
    (clientValue.value.companyMode === 'existing' && Boolean(clientValue.value.companyId)) ||
    (clientValue.value.companyMode === 'new' && Boolean(clientValue.value.companyName.trim()))

  if (clientValue.value.contactMode === 'existing' && clientValue.value.contactId) {
    links.push(`Контакт (существующий): ${clientValue.value.contactId.slice(0, 8)}`)
  } else if (clientValue.value.contactMode === 'new' && clientValue.value.contactName.trim()) {
    links.push(`Контакт (новый): ${clientValue.value.contactName.trim()}`)
  }

  if (clientValue.value.companyMode === 'existing' && clientValue.value.companyId) {
    links.push(`Клиентская компания (существующая): ${clientValue.value.companyId.slice(0, 8)}`)
  } else if (clientValue.value.companyMode === 'new' && clientValue.value.companyName.trim()) {
    links.push(`Клиентская компания (новая): ${clientValue.value.companyName.trim()}`)
  }

  if (hasContact && hasCompany) {
    links.push('Связь: Контакт ↔ Клиентская компания')
  }
  if (isDirectDeal.value && hasContact) {
    links.push('Связь: Сделка ↔ Контакт')
  }
  return links
})

function extractExistingOutcome(
  source: QualificationSource,
  record: { converted_deal_id?: string | null; converted_lead_id?: string | null; version: number },
): QualificationOutcome | null {
  if (record.converted_deal_id) {
    return {
      entity_type: 'deal',
      entity_id: record.converted_deal_id,
      source_version: record.version,
      path: 'direct',
    }
  }
  if (source.entity === 'request' && record.converted_lead_id) {
    return {
      entity_type: 'lead',
      entity_id: record.converted_lead_id,
      source_version: record.version,
      path: 'via_lead',
    }
  }
  return null
}

function resetController(): void {
  sheetController.abort()
  sheetController = new AbortController()
}

function resetFromSource(source: QualificationSource | null): void {
  resetController()
  pendingCommand = null
  lastIdempotencyKey.value = null
  canRetrySameKey.value = false
  errorMessage.value = null
  validationDetails.value = []
  conflictMessage.value = null
  forbiddenMessage.value = null
  outcome.value = null
  existingResult.value = null
  submitting.value = false
  refreshing.value = false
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
  if (source.status === 'converted') {
    existingResult.value = extractExistingOutcome(source, {
      converted_deal_id: source.convertedDealId,
      converted_lead_id: source.convertedLeadId,
      version: source.version,
    })
  }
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

watch(
  () => JSON.stringify(session.queryScope),
  () => {
    resetFromSource(null)
  },
)

onBeforeUnmount(() => {
  sheetController.abort()
})

function buildPayload(): QualificationPayload {
  const payload: QualificationPayload = { version: currentVersion.value }
  const title = targetTitle.value.trim()
  if (title) payload.title = title
  // The server selects the default pipeline for the destination entity.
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

function getOrCreateCommandKey(signature: string): string {
  if (pendingCommand?.signature === signature) {
    return pendingCommand.key
  }
  const key = newSalesIdempotencyKey()
  pendingCommand = { signature, key }
  return key
}

async function rereadAfterConflict(source: QualificationSource, signal: AbortSignal): Promise<void> {
  refreshing.value = true
  try {
    if (source.entity === 'request') {
      const fresh = await resolvedApi.value.getRequest(source.id, signal)
      if (signal.aborted) return
      currentVersion.value = fresh.version
      if (fresh.subject && !targetTitle.value.trim()) targetTitle.value = fresh.subject
      if (fresh.status === 'converted') {
        existingResult.value = extractExistingOutcome(source, fresh)
      }
    } else {
      const fresh = await resolvedApi.value.getLead(source.id, signal)
      if (signal.aborted) return
      currentVersion.value = fresh.version
      if (fresh.title && !targetTitle.value.trim()) targetTitle.value = fresh.title
      if (fresh.status === 'converted') {
        existingResult.value = extractExistingOutcome(source, fresh)
      }
    }
  } catch (err) {
    if (signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      existingResult.value = null
      forbiddenMessage.value = 'Доступ к записи отозван (403). Повторная операция заблокирована.'
      return
    }
    // Keep the conflict banner visible even if re-read fails; parent refresh will also run.
  } finally {
    if (!signal.aborted) {
      refreshing.value = false
      emit('refresh')
    }
  }
}

async function submit(): Promise<void> {
  const source = props.source
  if (!source || submitting.value || outcome.value || alreadyConverted.value || forbiddenMessage.value) return

  const signal = sheetController.signal
  const payload = buildPayload()
  const signature = JSON.stringify({ entity: source.entity, id: source.id, payload })
  const key = getOrCreateCommandKey(signature)
  lastIdempotencyKey.value = key

  submitting.value = true
  errorMessage.value = null
  validationDetails.value = []
  conflictMessage.value = null
  canRetrySameKey.value = false

  try {
    const receipt =
      source.entity === 'request'
        ? await resolvedApi.value.convertRequest(source.id, payload, key, signal)
        : await resolvedApi.value.convertLead(source.id, payload, key, signal)

    if (signal.aborted) return
    const result: QualificationOutcome = {
      entity_type: receipt.entity_type,
      entity_id: receipt.entity_id,
      source_version: receipt.source_version,
      path: receipt.entity_type === 'lead' ? 'via_lead' : 'direct',
      contactId: payload.contact_id,
      companyId: payload.crm_company_id,
    }
    currentVersion.value = receipt.source_version
    pendingCommand = null
    outcome.value = result
    emit('converted', result)
  } catch (err) {
    if (signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      // Fail closed: block further mutation and do not leak restricted server details.
      pendingCommand = null
      canRetrySameKey.value = false
      existingResult.value = null
      forbiddenMessage.value =
        'Недостаточно прав для квалификации этой записи (403). Действие заблокировано.'
      return
    }
    if (isSalesConflict(err)) {
      // Conflict invalidates the stale command so the user retries with refreshed version & new key.
      pendingCommand = null
      canRetrySameKey.value = false
      conflictMessage.value =
        err.errorCode === 'lead_mode_changed'
          ? 'Режим лидов изменился. Запись перечитана — проверьте новый путь квалификации и повторите.'
          : err.errorCode === 'request_already_converted' || err.errorCode === 'lead_already_converted'
            ? 'Запись уже была квалифицирована ранее. Показан существующий результат.'
            : `${getSalesErrorMessage(err, 'Запись изменилась на сервере.')} Данные перечитаны — повторите отправку.`
      await rereadAfterConflict(source, signal)
      return
    }
    if (isSalesUnprocessable(err)) {
      // Validation error: preserve all input so user can fix fields and submit again with a fresh key.
      pendingCommand = null
      canRetrySameKey.value = false
      validationDetails.value = extractSalesValidationDetails(err)
      errorMessage.value = getSalesErrorMessage(
        err,
        'Проверьте корректность введённых данных (422).',
      )
      return
    }
    errorMessage.value = getSalesErrorMessage(
      err,
      isSalesNetworkError(err)
        ? 'Нет соединения с сервером. Ввод сохранён — повторите попытку.'
        : 'Не удалось выполнить квалификацию. Повторите попытку.',
    )
    canRetrySameKey.value = true
  } finally {
    if (!signal.aborted) {
      submitting.value = false
    }
  }
}

function openExistingResult(result: QualificationOutcome): void {
  emit('openExisting', result)
}

function requestClose(): void {
  if (submitting.value) return
  emit('close')
}

function handleAfterLeave(): void {
  if (props.show) return
  resetFromSource(null)
  emit('afterLeave')
}
</script>

<template>
  <FxSheet
    :show="show"
    :title="sheetTitle"
    variant="panel"
    :mode="alreadyConverted || outcome || forbiddenMessage ? 'view' : 'edit'"
    :dirty="!outcome && !forbiddenMessage && isDirty"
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
      <div class="fx-qual-sheet__header" data-qualification-source-header>
        <FxButton
          size="tiny"
          secondary
          class="fx-qual-sheet__back"
          :disabled="submitting"
          data-qualification-back
          @click="requestClose"
        >
          ← К неразобранным
        </FxButton>
        <div class="fx-qual-sheet__meta">
          <FxTag
            size="small"
            :type="isDirectDeal ? 'success' : 'info'"
            data-qualification-path-badge
          >
            {{ pathLabel }}
          </FxTag>
          <FxText depth="3" data-qualification-version>Версия: v{{ currentVersion }}</FxText>
          <FxText v-if="source.intakeChannel" depth="3">Канал: {{ source.intakeChannel }}</FxText>
          <FxText v-if="source.createdAt" depth="3" data-qualification-wait>
            Ожидание: {{ formatWaitTime(source.createdAt) }}
          </FxText>
          <FxText
            v-if="source.estimatedAmountMinor !== undefined && source.estimatedAmountMinor !== null"
            depth="3"
          >
            Оценка: {{ formatMinorAmount(source.estimatedAmountMinor, source.currency) }}
          </FxText>
        </div>
      </div>

      <section
        v-if="!forbiddenMessage && (source.description || source.requesterName || source.requesterCompanyName || source.sourceRef || source.conversationRestricted)"
        class="fx-qual-sheet__history"
        aria-label="Контекст и история источника"
        data-qualification-history
      >
        <div class="fx-qual-sheet__section-title">Источник и контекст</div>
        <div v-if="source.requesterName || source.requesterCompanyName" class="fx-qual-sheet__history-row">
          <FxText depth="3">
            {{ [source.requesterName, source.requesterCompanyName].filter(Boolean).join(' · ') }}
          </FxText>
        </div>
        <p v-if="source.description" class="fx-qual-sheet__desc">{{ source.description }}</p>
        <div v-if="source.conversationRestricted" class="fx-qual-sheet__restricted" data-conversation-restricted>
          Связанный диалог скрыт политикой доступа (403) — фрагмент недоступен.
        </div>
        <div v-else-if="source.sourceRef" class="fx-qual-sheet__history-row" data-source-conversation-ref>
          <FxText depth="3">Связанный диалог: #{{ source.sourceRef.id.slice(0, 8) }}</FxText>
        </div>
      </section>

      <FxAlert
        v-if="!forbiddenMessage && !outcome && !alreadyConverted"
        type="info"
        data-qualification-outcome-choice
      >
        <template v-if="source.entity === 'request' && isDirectDeal">
          <span data-direct-path-hint>
            Активен режим <strong>{{ leadMode }}</strong>: исход квалификации —
            <strong>прямое создание сделки</strong>, минуя этап лида.
          </span>
        </template>
        <template v-else-if="source.entity === 'request'">
          Активен классический режим <strong>{{ leadMode }}</strong>: исход квалификации —
          <strong>создание лида</strong> с последующей конвертацией в сделку.
        </template>
        <template v-else>
          Исход квалификации: <strong>создание сделки</strong> из выбранного лида.
        </template>
      </FxAlert>

      <FxAlert v-if="forbiddenMessage" type="error" data-qualification-forbidden>
        {{ forbiddenMessage }}
      </FxAlert>

      <FxAlert
        v-if="outcome"
        type="success"
        data-qualification-success
        :data-converted-entity-type="outcome.entity_type"
        :data-converted-entity-id="outcome.entity_id"
      >
        <div class="fx-qual-sheet__result-row">
          <span>
            {{ outcome.entity_type === 'deal' ? 'Создана сделка' : 'Создан лид' }}:
            <code>{{ outcome.entity_id }}</code>
            (версия источника: v{{ outcome.source_version }}).
          </span>
          <FxButton
            size="tiny"
            type="primary"
            secondary
            data-open-created-result
            @click="openExistingResult(outcome)"
          >
            Открыть результат
          </FxButton>
        </div>
      </FxAlert>

      <FxAlert
        v-else-if="existingResult"
        type="warning"
        data-existing-result
        :data-existing-entity-type="existingResult.entity_type"
        :data-existing-entity-id="existingResult.entity_id"
      >
        <div class="fx-qual-sheet__result-row">
          <span>
            Запись уже конвертирована в
            {{ existingResult.entity_type === 'deal' ? 'сделку' : 'лид' }}
            <code>{{ existingResult.entity_id }}</code>.
          </span>
          <FxButton
            size="tiny"
            type="primary"
            secondary
            data-open-existing-result
            @click="openExistingResult(existingResult)"
          >
            Перейти к результату
          </FxButton>
        </div>
      </FxAlert>

      <FxAlert v-if="conflictMessage" type="warning" data-qualification-conflict>
        {{ conflictMessage }}
        <span v-if="refreshing"> Обновление данных…</span>
      </FxAlert>

      <FxAlert
        v-if="errorMessage"
        type="error"
        data-qualification-error
        :data-qualification-validation-error="validationDetails.length > 0 ? 'true' : undefined"
      >
        <div>{{ errorMessage }}</div>
        <ul v-if="validationDetails.length > 0" class="fx-qual-sheet__validation-list">
          <li v-for="(item, idx) in validationDetails" :key="idx">{{ item }}</li>
        </ul>
        <span v-if="canRetrySameKey && lastIdempotencyKey" class="fx-qual-sheet__key-note">
          Повтор без изменений использует прежний ключ. После правки будет создан новый ключ.
        </span>
      </FxAlert>

      <template v-if="!outcome && !existingResult">
        <FxFormItem
          :label="isDirectDeal ? 'Название сделки' : 'Название лида'"
          :show-feedback="false"
        >
          <FxInput
            v-model="targetTitle"
            placeholder="Введите название…"
            :disabled="submitting || alreadyConverted || Boolean(forbiddenMessage)"
            data-qualification-title
          />
        </FxFormItem>

        <ClientPicker
          v-model="clientValue"
          @open-client="emit('openClient', $event)"
          :api="resolvedApi"
          :disabled="submitting || alreadyConverted || Boolean(forbiddenMessage)"
          :active="show && !forbiddenMessage"
        />

        <section
          v-if="plannedLinks.length > 0 && !forbiddenMessage"
          class="fx-qual-sheet__links"
          aria-label="Создаваемые связи"
          data-qualification-planned-links
        >
          <div class="fx-qual-sheet__section-title">Предварительный список связей</div>
          <ul class="fx-qual-sheet__links-list">
            <li v-for="(link, idx) in plannedLinks" :key="idx">{{ link }}</li>
          </ul>
        </section>
      </template>

      <FxFlex justify="end" :size="8" class="fx-qual-sheet__footer">
        <FxButton :disabled="submitting" data-qualification-cancel @click="requestClose">
          {{ outcome ? 'Закрыть' : 'Отмена' }}
        </FxButton>
        <FxButton
          v-if="!outcome && !existingResult && !forbiddenMessage && canRetrySameKey"
          type="warning"
          secondary
          :loading="submitting"
          :disabled="alreadyConverted"
          data-qualification-retry
          @click="submit()"
        >
          Повторить
        </FxButton>
        <FxButton
          v-if="!outcome && !existingResult && !forbiddenMessage"
          type="primary"
          :loading="submitting"
          :disabled="alreadyConverted || refreshing"
          data-qualification-submit
          @click="submit()"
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

.fx-qual-sheet__header {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: var(--spacing-xs);
  padding-bottom: var(--spacing-xs);
  border-bottom: 1px solid var(--color-border);
}

.fx-qual-sheet__back {
  align-self: flex-start;
}

.fx-qual-sheet__meta {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--spacing-sm);
  font-size: 13px;
}

.fx-qual-sheet__history,
.fx-qual-sheet__links {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-2xs);
  padding: var(--spacing-xs) var(--spacing-sm);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-subtle);
  font-size: 13px;
}

.fx-qual-sheet__section-title {
  font-weight: 600;
  font-size: 12px;
  color: var(--color-text-muted);
  text-transform: uppercase;
  letter-spacing: 0.02em;
}

.fx-qual-sheet__desc {
  margin: 0;
  color: var(--color-text);
  white-space: pre-wrap;
}

.fx-qual-sheet__restricted {
  font-size: 12px;
  color: var(--color-status-warning, var(--color-text-muted));
  font-style: italic;
}

.fx-qual-sheet__links-list,
.fx-qual-sheet__validation-list {
  margin: 0;
  padding-left: 18px;
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.fx-qual-sheet__result-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: var(--spacing-xs);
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
