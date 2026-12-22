<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useSessionStore } from '~/stores/session.store'
import {
  createIdempotencyKey,
  extractHttpStatus,
  inventoryApiFetch,
  isAbortError,
  parseNonNegativeInt,
} from './inventoryRequest'

export interface StockCountLine {
  lineNo: number
  variantId: string
  unit: string
  expectedOnHand: number
  counted: string
  isService?: boolean
}

export interface StockVariancePreview {
  inventoryRevision: string
  version?: number
  discrepancies: Array<{
    lineNo: number
    variantId: string
    unit?: string
    expectedOnHand: number
    counted: number
    delta: number
    reserved?: number
    available?: number
    affectedReserved?: number
    hasMovement?: boolean
    stockVersion?: number
  }>
}

type CountedStatus = 'empty' | 'zero' | 'positive' | 'invalid'

const props = withDefaults(defineProps<{
  storeId?: string
  channelId?: string
  documentId?: string
  version?: number
  lines?: StockCountLine[]
}>(), {
  storeId: '',
  channelId: '',
  documentId: '',
  version: 1,
  lines: () => [],
})

const emit = defineEmits<{
  (e: 'posted'): void
  (e: 'close'): void
}>()

const session = useSessionStore()
const scopeKey = computed(() => JSON.stringify(session.queryScope))

const draftLines = ref<StockCountLine[]>(props.lines.map((line) => ({ ...line })))
const currentVersion = ref<number>(props.version)
const preview = ref<StockVariancePreview | null>(null)
const previewSnapshot = ref<string | null>(null)
const loading = ref(false)
const error = ref('')
const errorStatus = ref<number | null>(null)
const notice = ref('')
const forbiddenLocked = ref(false)
const conflictRequiresRecheck = ref(false)
const uncertain = ref(false)
const mode = ref<'table' | 'sequential'>('table')
const activeStepIndex = ref(0)

const pendingPostKeys = new Map<string, string>()
let activeController: AbortController | null = null
let requestSeq = 0

const countableLines = computed(() => draftLines.value.filter((line) => !line.isService))
const serviceLines = computed(() => draftLines.value.filter((line) => line.isService))
const activeStepLine = computed(() => countableLines.value[activeStepIndex.value] ?? null)
const isForbidden = computed(() => forbiddenLocked.value || errorStatus.value === 403)

function snapshotLines(lines: StockCountLine[]): string {
  return JSON.stringify(
    lines
      .filter((line) => !line.isService)
      .map((line) => ({ lineNo: line.lineNo, variantId: line.variantId, counted: line.counted.trim() })),
  )
}

const isPreviewStale = computed(() => {
  if (!preview.value || previewSnapshot.value === null) return false
  return snapshotLines(draftLines.value) !== previewSnapshot.value
})

const canConfirmPost = computed(
  () =>
    !isForbidden.value &&
    !loading.value &&
    preview.value !== null &&
    !isPreviewStale.value &&
    !conflictRequiresRecheck.value,
)

function countedStatus(raw: string): CountedStatus {
  const trimmed = raw.trim()
  if (trimmed === '') return 'empty'
  const parsed = parseNonNegativeInt(trimmed)
  if (parsed === null) return 'invalid'
  return parsed === 0 ? 'zero' : 'positive'
}

function localDelta(line: StockCountLine): number | null {
  const parsed = parseNonNegativeInt(line.counted)
  if (parsed === null) return null
  return parsed - line.expectedOnHand
}

function formatDelta(delta: number | null): string {
  if (delta === null) return '—'
  if (delta > 0) return `+${delta}`
  return String(delta)
}

function abortActiveRequest(): void {
  activeController?.abort()
  activeController = null
}

function resetScopedState(reseedFromProps: boolean): void {
  abortActiveRequest()
  requestSeq += 1
  loading.value = false
  preview.value = null
  previewSnapshot.value = null
  error.value = ''
  errorStatus.value = null
  notice.value = ''
  forbiddenLocked.value = false
  conflictRequiresRecheck.value = false
  uncertain.value = false
  activeStepIndex.value = 0
  pendingPostKeys.clear()
  if (reseedFromProps) {
    draftLines.value = props.lines.map((line) => ({ ...line }))
    currentVersion.value = props.version
  } else {
    draftLines.value = []
  }
}

function lockForbidden(): void {
  abortActiveRequest()
  requestSeq += 1
  loading.value = false
  forbiddenLocked.value = true
  preview.value = null
  previewSnapshot.value = null
  draftLines.value = []
  notice.value = ''
  conflictRequiresRecheck.value = false
  uncertain.value = false
  pendingPostKeys.clear()
  errorStatus.value = 403
  error.value = 'Недостаточно прав для проведения инвентаризации в текущей роли.'
}

function isSameContext(
  capturedScope: string,
  capturedEpoch: number,
  capturedDocId: string,
  capturedStoreId: string,
  capturedChannelId: string,
): boolean {
  return (
    scopeKey.value === capturedScope &&
    session.contextEpoch === capturedEpoch &&
    props.documentId === capturedDocId &&
    props.storeId === capturedStoreId &&
    props.channelId === capturedChannelId
  )
}

watch(
  scopeKey,
  () => {
    resetScopedState(false)
  },
  { flush: 'sync' },
)

watch(
  () => [props.documentId, props.storeId, props.channelId],
  () => {
    resetScopedState(true)
  },
  { flush: 'sync' },
)

watch(
  () => props.lines,
  (next) => {
    if (forbiddenLocked.value) return
    draftLines.value = next.map((line) => ({ ...line }))
    if (activeStepIndex.value >= countableLines.value.length) {
      activeStepIndex.value = Math.max(0, countableLines.value.length - 1)
    }
    preview.value = null
    previewSnapshot.value = null
  },
  { deep: true },
)

watch(
  () => props.version,
  (next) => {
    currentVersion.value = next
  },
)

function getOrCreatePostKey(fingerprint: string): string {
  const existing = pendingPostKeys.get(fingerprint)
  if (existing) return existing
  const created = createIdempotencyKey('count')
  pendingPostKeys.set(fingerprint, created)
  return created
}

async function previewVariance(): Promise<void> {
  if (isForbidden.value || loading.value) return
  error.value = ''
  errorStatus.value = null
  notice.value = ''
  uncertain.value = false

  if (!countableLines.value.length) {
    error.value = 'Нет товарных позиций для пересчёта.'
    return
  }

  if (countableLines.value.some((line) => parseNonNegativeInt(line.counted) === null)) {
    error.value = 'Укажите фактическое целое количество (0 отличается от пустого поля)'
    return
  }

  const capturedScope = scopeKey.value
  const capturedEpoch = session.contextEpoch
  const capturedDocId = props.documentId
  const capturedStoreId = props.storeId
  const capturedChannelId = props.channelId
  const countedSnapshot = snapshotLines(draftLines.value)

  abortActiveRequest()
  const controller = new AbortController()
  activeController = controller
  const seq = ++requestSeq
  loading.value = true

  try {
    const result = await inventoryApiFetch<StockVariancePreview>(
      session,
      `/api/v1/commerce/stock-documents/${props.documentId}/preview-variance`,
      {
        method: 'POST',
        query: { store_id: props.storeId, channel_id: props.channelId },
        signal: controller.signal,
        body: {
          expectedVersion: currentVersion.value,
          lines: countableLines.value.map((line) => ({
            lineNo: line.lineNo,
            variantId: line.variantId,
            counted: parseNonNegativeInt(line.counted)!,
          })),
        },
        fallbackError: 'Не удалось рассчитать расхождения',
      },
    )

    if (
      seq !== requestSeq ||
      !isSameContext(capturedScope, capturedEpoch, capturedDocId, capturedStoreId, capturedChannelId)
    ) {
      return
    }

    preview.value = result
    previewSnapshot.value = countedSnapshot
    if (typeof result.version === 'number' && Number.isInteger(result.version) && result.version > 0) {
      currentVersion.value = result.version
    }
    conflictRequiresRecheck.value = false
    notice.value = 'Расхождения рассчитаны. Проверьте отклонения и подтвердите проведение.'
  } catch (err) {
    if (
      isAbortError(err, controller.signal) ||
      seq !== requestSeq ||
      !isSameContext(capturedScope, capturedEpoch, capturedDocId, capturedStoreId, capturedChannelId)
    ) {
      return
    }

    const status = extractHttpStatus(err)
    if (status === 403) {
      lockForbidden()
      return
    }

    errorStatus.value = status
    if (status === 409) {
      conflictRequiresRecheck.value = true
      error.value =
        err instanceof Error && err.message
          ? err.message
          : 'Конфликт версии документа или остатков. Обновите сверку.'
    } else if (status === 422) {
      error.value = err instanceof Error && err.message ? err.message : 'Проверьте введённые фактические остатки.'
    } else if (status === null) {
      error.value = 'Сетевая ошибка при расчёте расхождений. Введённые данные сохранены — повторите попытку.'
    } else {
      error.value = err instanceof Error && err.message ? err.message : 'Не удалось рассчитать расхождения'
    }
  } finally {
    if (activeController === controller) activeController = null
    if (seq === requestSeq) loading.value = false
  }
}

async function confirmPost(): Promise<void> {
  if (!preview.value || isForbidden.value || loading.value || isPreviewStale.value || conflictRequiresRecheck.value) {
    return
  }

  error.value = ''
  errorStatus.value = null
  notice.value = ''

  const capturedScope = scopeKey.value
  const capturedEpoch = session.contextEpoch
  const capturedDocId = props.documentId
  const capturedStoreId = props.storeId
  const capturedChannelId = props.channelId
  const body = {
    expectedVersion: currentVersion.value,
    inventoryRevision: preview.value.inventoryRevision,
    confirmVariance: true,
  }
  const fingerprint = JSON.stringify({
    scope: capturedScope,
    documentId: capturedDocId,
    storeId: capturedStoreId,
    channelId: capturedChannelId,
    body,
  })
  const idempotencyKey = getOrCreatePostKey(fingerprint)

  abortActiveRequest()
  const controller = new AbortController()
  activeController = controller
  const seq = ++requestSeq
  loading.value = true

  try {
    const res = await inventoryApiFetch<Record<string, unknown>>(
      session,
      `/api/v1/commerce/stock-documents/${props.documentId}/post`,
      {
        method: 'POST',
        query: { store_id: props.storeId, channel_id: props.channelId },
        idempotencyKey,
        signal: controller.signal,
        body,
        fallbackError: 'Конфликт остатков: обновите сверку перед проведением',
      },
    )

    if (
      seq !== requestSeq ||
      !isSameContext(capturedScope, capturedEpoch, capturedDocId, capturedStoreId, capturedChannelId)
    ) {
      return
    }

    if (res && res.state === 'uncertain') {
      uncertain.value = true
      error.value = 'Исход проведения не подтверждён. Выполните сверку перед повтором.'
      return
    }

    pendingPostKeys.delete(fingerprint)
    uncertain.value = false
    conflictRequiresRecheck.value = false
    emit('posted')
  } catch (err) {
    if (
      isAbortError(err, controller.signal) ||
      seq !== requestSeq ||
      !isSameContext(capturedScope, capturedEpoch, capturedDocId, capturedStoreId, capturedChannelId)
    ) {
      return
    }

    const status = extractHttpStatus(err)
    if (status === 403) {
      lockForbidden()
      return
    }

    errorStatus.value = status
    if (status === 409) {
      conflictRequiresRecheck.value = true
      error.value =
        'Конфликт остатков: зафиксировано параллельное движение. Выполните повторную сверку перед проведением.'
    } else if (status === 422) {
      error.value = err instanceof Error && err.message ? err.message : 'Проверьте данные инвентаризации.'
    } else if (status === null) {
      error.value = 'Сетевая ошибка при проведении. Введённые данные и ключ операции сохранены — повторите попытку.'
    } else {
      error.value = err instanceof Error && err.message ? err.message : 'Конфликт остатков: обновите сверку перед проведением'
    }
  } finally {
    if (activeController === controller) activeController = null
    if (seq === requestSeq) loading.value = false
  }
}

function goPrevStep(): void {
  if (activeStepIndex.value > 0) activeStepIndex.value -= 1
}

function goNextStep(): void {
  if (activeStepIndex.value < countableLines.value.length - 1) activeStepIndex.value += 1
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    emit('close')
  }
}

onBeforeUnmount(() => {
  abortActiveRequest()
})

defineExpose({
  draftLines,
  countableLines,
  serviceLines,
  preview,
  isPreviewStale,
  conflictRequiresRecheck,
  forbiddenLocked,
  previewVariance,
  confirmPost,
})
</script>

<template>
  <section aria-label="Сверка остатков" tabindex="-1" class="stock-count" @keydown="onKeydown">
    <header class="stock-count__header">
      <h2>Инвентаризация</h2>
      <div class="stock-count__actions">
        <button
          v-if="!isForbidden && countableLines.length"
          type="button"
          :aria-pressed="mode === 'table'"
          @click="mode = 'table'"
        >
          Таблица
        </button>
        <button
          v-if="!isForbidden && countableLines.length"
          type="button"
          :aria-pressed="mode === 'sequential'"
          @click="mode = 'sequential'"
        >
          По одной позиции
        </button>
        <button type="button" @click="emit('close')">Закрыть</button>
      </div>
    </header>

    <p v-if="error" role="alert" class="stock-count__alert">{{ error }}</p>
    <p v-if="notice && !isForbidden" role="status" class="stock-count__notice">{{ notice }}</p>
    <p v-if="isPreviewStale && !isForbidden" role="status" class="stock-count__warning">
      Фактические значения изменены после расчёта. Рассчитайте расхождение заново перед проведением.
    </p>
    <p v-if="conflictRequiresRecheck && !isForbidden" role="status" class="stock-count__warning">
      Требуется повторная сверка после параллельного движения.
    </p>
    <p v-if="uncertain && !isForbidden" role="status" class="stock-count__warning">
      Проведение требует проверки статуса (state: uncertain). Повтор с тем же ключом не создаст дубль.
    </p>

    <template v-if="!isForbidden">
      <p v-if="serviceLines.length" class="stock-count__note">
        Услуги исключены из пересчёта: {{ serviceLines.length }}
      </p>

      <table v-if="mode === 'table'">
        <thead>
          <tr>
            <th>Позиция</th>
            <th>Ед.</th>
            <th>Учётный остаток</th>
            <th>Факт</th>
            <th>Отклонение</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="line in countableLines" :key="line.lineNo">
            <td>{{ line.variantId }}</td>
            <td>{{ line.unit }}</td>
            <td>{{ line.expectedOnHand }}</td>
            <td>
              <input
                v-model="line.counted"
                type="text"
                inputmode="numeric"
                :disabled="loading"
                :aria-label="`Факт по строке ${line.lineNo}`"
                placeholder="Не заполнено"
              >
              <span v-if="countedStatus(line.counted) === 'empty'" class="stock-count__state">Не заполнено</span>
              <span v-else-if="countedStatus(line.counted) === 'zero'" class="stock-count__state">Ноль (0)</span>
              <span v-else-if="countedStatus(line.counted) === 'invalid'" class="stock-count__alert">
                Только целое ≥ 0
              </span>
            </td>
            <td>{{ formatDelta(localDelta(line)) }}</td>
          </tr>
          <tr v-if="!countableLines.length">
            <td colspan="5">Нет товарных позиций для пересчёта</td>
          </tr>
        </tbody>
      </table>

      <div v-else-if="activeStepLine" class="stock-count__sequential" aria-label="Последовательный пересчёт">
        <p>Позиция {{ activeStepIndex + 1 }} из {{ countableLines.length }}</p>
        <p><strong>{{ activeStepLine.variantId }}</strong> ({{ activeStepLine.unit }})</p>
        <p>Учётный остаток: {{ activeStepLine.expectedOnHand }}</p>
        <label>
          Факт
          <input
            v-model="activeStepLine.counted"
            type="text"
            inputmode="numeric"
            :disabled="loading"
            :aria-label="`Факт по строке ${activeStepLine.lineNo}`"
            placeholder="Не заполнено"
          >
        </label>
        <p v-if="countedStatus(activeStepLine.counted) === 'empty'" class="stock-count__state">Не заполнено</p>
        <p v-else-if="countedStatus(activeStepLine.counted) === 'zero'" class="stock-count__state">Ноль (0)</p>
        <p v-else-if="countedStatus(activeStepLine.counted) === 'invalid'" class="stock-count__alert">
          Только целое ≥ 0
        </p>
        <p>Отклонение: {{ formatDelta(localDelta(activeStepLine)) }}</p>
        <div class="stock-count__actions">
          <button type="button" :disabled="activeStepIndex === 0" @click="goPrevStep">Назад</button>
          <button type="button" :disabled="activeStepIndex >= countableLines.length - 1" @click="goNextStep">
            Далее
          </button>
        </div>
      </div>

      <div class="stock-count__actions">
        <button type="button" :disabled="loading" @click="previewVariance">Рассчитать расхождение</button>
        <button v-if="preview" type="button" :disabled="!canConfirmPost" @click="confirmPost">
          Подтвердить и провести
        </button>
      </div>

      <ul v-if="preview" aria-label="Сводка расхождений">
        <li v-for="item in preview.discrepancies" :key="item.lineNo">
          {{ item.variantId }}: учёт {{ item.expectedOnHand }}, факт {{ item.counted }}, дельта {{ formatDelta(item.delta) }}
          <span v-if="(item.affectedReserved ?? 0) > 0"> (затронуто резервов: {{ item.affectedReserved }})</span>
        </li>
      </ul>
    </template>
  </section>
</template>

<style scoped>
.stock-count {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.stock-count__header,
.stock-count__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.stock-count__header {
  justify-content: space-between;
}

.stock-count__alert {
  color: #b42318;
  margin: 0;
}

.stock-count__warning {
  color: #b54708;
  margin: 0;
}

.stock-count__notice {
  color: #067647;
  margin: 0;
}

.stock-count__note,
.stock-count__state {
  margin-left: 6px;
  font-size: 0.85em;
  opacity: 0.8;
}

.stock-count__sequential {
  display: flex;
  flex-direction: column;
  gap: 8px;
}
</style>
