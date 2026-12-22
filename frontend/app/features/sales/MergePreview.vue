<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { FxFlex, FxTag, FxText } from '~/components/ui/controls'
import { useSessionStore } from '~/stores/session.store'
import {
  createSalesApi,
  extractSalesValidationDetails,
  getSalesErrorMessage,
  isSalesAbortError,
  isSalesConflict,
  isSalesForbidden,
  isSalesNetworkError,
  isSalesUnprocessable,
  newSalesIdempotencyKey,
  type MergePreviewField,
  type MergePreviewResult,
  type SalesApi,
} from './ClientPicker.vue'

const FIELD_LABELS: Record<string, string> = {
  full_name: 'ФИО',
  first_name: 'Имя',
  last_name: 'Фамилия',
  middle_name: 'Отчество',
  primary_phone: 'Телефон',
  primary_email: 'Email',
  name: 'Название',
  entity_kind: 'Тип организации',
  inn: 'ИНН',
  kpp: 'КПП',
  ogrn: 'ОГРН',
  foreign_tax_id: 'Иностранный налоговый ID',
  country_iso2: 'Страна',
  domain_root: 'Домен',
  industry_code: 'Отрасль',
}

const props = withDefaults(
  defineProps<{
    entityType: 'contact' | 'company'
    survivorId: string
    victimId: string
    api?: SalesApi
    open?: boolean
  }>(),
  {
    api: undefined,
    open: true,
  },
)

const emit = defineEmits<{
  close: []
  merged: [payload: { entityType: 'contact' | 'company'; survivorId: string; victimId: string }]
}>()

const session = useSessionStore()
const resolvedApi = computed(() => props.api ?? createSalesApi())

let scopeController = new AbortController()
let previewSeq = 0
let mergeSeq = 0

const loading = ref(false)
const submitting = ref(false)
const error = ref<string | null>(null)
const validationDetails = ref<string[]>([])
const forbiddenMessage = ref<string | null>(null)
const conflictDetected = ref(false)
const canRetrySameKey = ref(false)
const preview = ref<MergePreviewResult | null>(null)
const selection = ref<Record<string, 'survivor' | 'victim'>>({})
const idempotencyKey = ref<string>(newSalesIdempotencyKey())

function fieldLabel(field: string): string {
  return FIELD_LABELS[field] ?? field
}

function chosenValue(item: MergePreviewField): string {
  const source = selection.value[item.field] ?? item.default_source
  const val = source === 'victim' ? item.victim_value : item.survivor_value
  return val ?? '—'
}

function resetScopeState(): void {
  scopeController.abort()
  scopeController = new AbortController()
  previewSeq++
  mergeSeq++
  loading.value = false
  submitting.value = false
  error.value = null
  validationDetails.value = []
  forbiddenMessage.value = null
  conflictDetected.value = false
  canRetrySameKey.value = false
  preview.value = null
  selection.value = {}
  idempotencyKey.value = newSalesIdempotencyKey()
}

async function loadPreview(): Promise<void> {
  if (!props.open || !props.survivorId || !props.victimId) return
  const seq = ++previewSeq
  const signal = scopeController.signal
  preview.value = null
  selection.value = {}
  loading.value = true
  error.value = null
  validationDetails.value = []
  forbiddenMessage.value = null
  conflictDetected.value = false
  canRetrySameKey.value = false
  try {
    const data = await resolvedApi.value.mergePreview(
      props.entityType,
      props.survivorId,
      props.victimId,
      signal,
    )
    if (seq !== previewSeq || signal.aborted) return
    if (data.entity_type !== props.entityType || data.survivor_id !== props.survivorId || data.victim_id !== props.victimId) {
      error.value = 'Предпросмотр не соответствует выбранной паре.'
      return
    }
    preview.value = data
    const nextSel: Record<string, 'survivor' | 'victim'> = {}
    for (const f of data.fields) {
      nextSel[f.field] = f.default_source
    }
    selection.value = nextSel
    idempotencyKey.value = newSalesIdempotencyKey()
  } catch (err) {
    if (seq !== previewSeq || signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      preview.value = null
      selection.value = {}
      forbiddenMessage.value = 'Недостаточно прав для предпросмотра слияния (403).'
      return
    }
    if (isSalesConflict(err)) {
      conflictDetected.value = true
      error.value = getSalesErrorMessage(err, 'Одна из записей уже объединена или изменилась (409).')
      return
    }
    if (isSalesUnprocessable(err)) {
      validationDetails.value = extractSalesValidationDetails(err)
    }
    error.value = getSalesErrorMessage(err, 'Не удалось подготовить предпросмотр слияния.')
  } finally {
    if (seq === previewSeq) loading.value = false
  }
}

async function confirmMerge(): Promise<void> {
  if (!props.open || !preview.value || submitting.value || loading.value || forbiddenMessage.value || conflictDetected.value) return
  if (preview.value.survivor_id !== props.survivorId || preview.value.victim_id !== props.victimId) return
  const seq = ++mergeSeq
  const signal = scopeController.signal
  submitting.value = true
  error.value = null
  validationDetails.value = []
  conflictDetected.value = false
  canRetrySameKey.value = false
  try {
    await resolvedApi.value.mergeEntities(
      props.entityType,
      {
        survivor_id: preview.value.survivor_id,
        victim_id: preview.value.victim_id,
        expected_versions: preview.value.expected_versions,
        selection: selection.value,
      },
      idempotencyKey.value,
      signal,
    )
    if (seq !== mergeSeq || signal.aborted) return
    emit('merged', {
      entityType: props.entityType,
      survivorId: preview.value.survivor_id,
      victimId: preview.value.victim_id,
    })
  } catch (err) {
    if (seq !== mergeSeq || signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      preview.value = null
      selection.value = {}
      forbiddenMessage.value = 'Недостаточно прав для выполнения слияния (403).'
      return
    }
    if (isSalesConflict(err)) {
      conflictDetected.value = true
      error.value = 'Одна из записей изменилась. Обновите предпросмотр перед повторным подтверждением.'
      return
    }
    if (isSalesUnprocessable(err)) {
      validationDetails.value = extractSalesValidationDetails(err)
      error.value = getSalesErrorMessage(err, 'Проверьте выбранные значения для слияния.')
      return
    }
    if (isSalesNetworkError(err)) {
      canRetrySameKey.value = true
      error.value = getSalesErrorMessage(err, 'Нет соединения с сервером.')
      return
    }
    error.value = getSalesErrorMessage(err, 'Не удалось выполнить слияние.')
  } finally {
    if (seq === mergeSeq) submitting.value = false
  }
}

function cancel() {
  if (submitting.value) return
  resetScopeState()
  emit('close')
}

function handleKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape' && props.open) {
    cancel()
  }
}

watch(
  () => JSON.stringify(session.queryScope),
  async () => {
    resetScopeState()
    await nextTick()
    if (props.open && props.survivorId && props.victimId) void loadPreview()
  },
)

watch(
  () => [props.entityType, props.survivorId, props.victimId, props.open] as const,
  ([, s, v, isOpen]) => {
    resetScopeState()
    if (isOpen && s && v && s !== v) void loadPreview()
  },
  { immediate: true },
)

onMounted(() => {
  if (typeof window !== 'undefined') window.addEventListener('keydown', handleKeydown)
})

onBeforeUnmount(() => {
  scopeController.abort()
  if (typeof window !== 'undefined') window.removeEventListener('keydown', handleKeydown)
})
</script>

<template>
  <section
    v-if="open"
    class="fx-merge-preview"
    role="dialog"
    aria-label="Подтверждение слияния дублей"
    data-merge-preview
  >
    <FxFlex justify="space-between" align="center" :size="8" class="fx-merge-preview__header">
      <FxText strong>Слияние дублей ({{ entityType === 'contact' ? 'Контакты' : 'Контрагенты' }})</FxText>
      <FxButton size="small" quaternary data-merge-cancel :disabled="submitting" @click="cancel">Отмена</FxButton>
    </FxFlex>

    <FxAlert v-if="forbiddenMessage" type="error" data-merge-forbidden>
      {{ forbiddenMessage }}
    </FxAlert>

    <FxAlert
      v-if="error"
      :type="conflictDetected ? 'warning' : 'error'"
      data-merge-error
    >
      <div>{{ error }}</div>
      <ul v-if="validationDetails.length > 0" class="fx-merge-preview__validation-list" data-merge-validation>
        <li v-for="(item, idx) in validationDetails" :key="idx">{{ item }}</li>
      </ul>
    </FxAlert>

    <FxButton v-if="!preview && error && !loading" data-merge-refresh @click="loadPreview">
      Обновить предпросмотр
    </FxButton>
    <div v-if="loading && !preview" class="fx-merge-preview__loading" data-merge-loading>
      <FxText depth="3">Подготовка предпросмотра слияния…</FxText>
    </div>

    <div v-if="preview && !forbiddenMessage" class="fx-merge-preview__body">
      <table class="fx-merge-preview__table">
        <thead>
          <tr>
            <th>Поле</th>
            <th>Основная запись</th>
            <th>Дубликат</th>
            <th>Итоговое значение</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="item in preview.fields" :key="item.field" :data-merge-field-row="item.field">
            <td class="fx-merge-preview__field-name" data-label="Поле">{{ fieldLabel(item.field) }}</td>
            <td data-label="Основная запись">
              <label class="fx-merge-preview__choice">
                <input
                  v-model="selection[item.field]"
                  type="radio"
                  :name="`merge-field-${item.field}`"
                  value="survivor"
                  :data-merge-radio="`${item.field}:survivor`"
                />
                <span>{{ item.survivor_value ?? '—' }}</span>
              </label>
            </td>
            <td data-label="Дубликат">
              <label class="fx-merge-preview__choice">
                <input
                  v-model="selection[item.field]"
                  type="radio"
                  :name="`merge-field-${item.field}`"
                  value="victim"
                  :data-merge-radio="`${item.field}:victim`"
                />
                <span>{{ item.victim_value ?? '—' }}</span>
              </label>
            </td>
            <td class="fx-merge-preview__result" data-label="Итоговое значение" :data-merge-result="item.field">
              <FxTag size="small" :type="selection[item.field] === 'victim' ? 'warning' : 'info'">
                {{ chosenValue(item) }}
              </FxTag>
            </td>
          </tr>
        </tbody>
      </table>

      <div class="fx-merge-preview__links" data-merge-links-summary>
        <FxText depth="3">
          Переносимые связи: контакты/компании — {{ preview.transferable_links.contact_company_links ?? 0 }},
          сделки — {{ preview.transferable_links.deals ?? 0 }},
          реквизиты — {{ preview.transferable_links.requisites ?? 0 }}.
        </FxText>
      </div>

      <FxFlex :size="8" justify="end" wrap>
        <FxButton
          v-if="conflictDetected"
          size="small"
          secondary
          data-merge-refresh
          @click="loadPreview"
        >
          Обновить предпросмотр
        </FxButton>
        <FxButton
          v-if="canRetrySameKey"
          size="small"
          type="warning"
          secondary
          :loading="submitting"
          data-merge-retry
          @click="confirmMerge"
        >
          Повторить с тем же ключом
        </FxButton>
        <FxButton
          size="small"
          type="primary"
          :disabled="submitting || loading || conflictDetected"
          :loading="submitting"
          data-merge-confirm
          @click="confirmMerge"
        >
          Подтвердить слияние
        </FxButton>
      </FxFlex>
    </div>
  </section>
</template>

<style scoped lang="scss">
.fx-merge-preview {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
  padding: var(--spacing-md);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-elevated);
}

.fx-merge-preview__header {
  border-bottom: 1px solid var(--color-border);
  padding-bottom: var(--spacing-xs);
}

.fx-merge-preview__body {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.fx-merge-preview__table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;

  th,
  td {
    border-bottom: 1px solid var(--color-border);
    padding: var(--spacing-xs) var(--spacing-sm);
    text-align: left;
    vertical-align: top;
  }

  th {
    color: var(--color-text-muted);
    font-weight: 500;
  }
}

.fx-merge-preview__field-name {
  font-weight: 600;
}

.fx-merge-preview__choice {
  display: inline-flex;
  align-items: center;
  gap: var(--spacing-xs);
  cursor: pointer;
}

.fx-merge-preview__links {
  padding: var(--spacing-xs) var(--spacing-sm);
  border-radius: var(--radius-sm);
  background: var(--color-bg-subtle);
  font-size: 12px;
}

.fx-merge-preview__validation-list {
  margin: var(--spacing-2xs) 0 0;
  padding-left: 18px;
  font-size: 12px;
}

.fx-merge-preview__loading {
  padding: var(--spacing-sm) 0;
}

@media (max-width: 640px) {
  .fx-merge-preview__table,
  .fx-merge-preview__table thead,
  .fx-merge-preview__table tbody,
  .fx-merge-preview__table tr,
  .fx-merge-preview__table td {
    display: block;
    width: 100%;
  }

  .fx-merge-preview__table thead {
    display: none;
  }

  .fx-merge-preview__table tr {
    border: 1px solid var(--color-border);
    border-radius: var(--radius-sm);
    margin-bottom: var(--spacing-xs);
    padding: var(--spacing-xs);
  }

  .fx-merge-preview__table td {
    border-bottom: none;
    padding: var(--spacing-2xs) 0;
  }

  .fx-merge-preview__table td::before {
    content: attr(data-label) ': ';
    font-weight: 600;
    color: var(--color-text-muted);
  }
}
</style>
