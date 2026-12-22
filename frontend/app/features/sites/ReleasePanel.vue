<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useSessionStore } from '~/stores/session.store'
import {
  createSitesIdempotencyKey,
  extractHttpStatus,
  isAbortError,
  isSitesApiConfigured,
  isSitesApiUnavailableError,
  isValidUuid,
  sitesApiFetch,
  type SiteHttpError,
} from './sitesRequest'

export interface ReleasePageEntry {
  path: string
  pageId: string
  revisionNo: number
}

export interface ReleasePreviewDiff {
  siteId: string
  baseVersion: number
  activeReleaseId: string | null
  manifestDigest: string
  addedPaths: string[]
  changedPaths: string[]
  removedPaths: string[]
  mediaRefs: Array<{ nodeId: string; revisionId: string }>
  pageCount: number
}

export interface ReleaseHistoryEntry {
  releaseId: string
  previousReleaseId: string | null
  version: number
  releaseNo?: number
  reason: string
  draftPreserved: boolean
  timestamp: string
}

const props = withDefaults(defineProps<{
  siteId?: string
  siteVersion?: number
  hostname?: string
  activeReleaseId?: string | null
  draftRevisionNo?: number | null
  pages?: ReleasePageEntry[]
  availableReleases?: Array<{ releaseId: string; releaseNo?: number; createdAt?: string }>
  storeBinding?: Record<string, unknown> | null
  readonly?: boolean
  forbidden?: boolean
}>(), {
  siteId: '',
  siteVersion: 1,
  hostname: '',
  activeReleaseId: null,
  draftRevisionNo: null,
  pages: () => [],
  availableReleases: () => [],
  storeBinding: null,
  readonly: false,
  forbidden: false,
})

const emit = defineEmits<{
  (e: 'published', payload: { operationId: string; releaseId: string; statusUrl: string; releaseNo?: number; status?: string }): void
  (e: 'activated', payload: { releaseId: string; version: number; previousReleaseId?: string | null; reason?: string; releaseNo?: number }): void
  (e: 'forbidden'): void
}>()

const session = useSessionStore()

const expectedVersion = ref(props.siteVersion)
const currentActiveReleaseId = ref<string | null>(props.activeReleaseId)
const rollbackReleaseId = ref('')
const rollbackReason = ref('')
const previewDiff = ref<ReleasePreviewDiff | null>(null)
const rollbackHistory = ref<ReleaseHistoryEntry[]>([])

const publishConfirmOpen = ref(false)
const rollbackConfirmOpen = ref(false)
const publishTriggerRef = ref<HTMLButtonElement | null>(null)
const rollbackTriggerRef = ref<HTMLButtonElement | null>(null)

const busy = ref(false)
const previewLoading = ref(false)
const statusLoading = ref(false)
const localForbidden = ref(false)
const disconnected = ref(false)
const statusMessage = ref('')
const errorMessage = ref('')
const errorStatus = ref<number | null>(null)
const lastOperationId = ref('')
const lastOperationStatus = ref('')
const failedAction = ref<'publish' | 'activate' | null>(null)
const rollbackValidationError = ref('')

const pendingPublishIdempotencyKey = ref<string | null>(null)
const pendingActivateIdempotencyKey = ref<string | null>(null)

let scopeGeneration = 0
let activeAbort: AbortController | null = null

const scopeKey = computed(() => JSON.stringify(session.queryScope))
const isForbidden = computed(() => props.forbidden || localForbidden.value)
const controlsDisabled = computed(() => busy.value || props.readonly || isForbidden.value)

const canPreview = computed(() =>
  props.siteId.trim().length > 0 && props.pages.length > 0 && !controlsDisabled.value && !previewLoading.value,
)
const canPublish = computed(() =>
  props.siteId.trim().length > 0 && props.pages.length > 0 && !controlsDisabled.value,
)
const canRollback = computed(() =>
  props.siteId.trim().length > 0 &&
  rollbackReleaseId.value.trim().length > 0 &&
  rollbackReason.value.trim().length > 0 &&
  !controlsDisabled.value,
)
const nextVersionLabel = computed(() => expectedVersion.value + 1)

function nextAbortSignal(): AbortSignal {
  activeAbort?.abort()
  activeAbort = new AbortController()
  return activeAbort.signal
}

function resetForScopeChange() {
  scopeGeneration += 1
  activeAbort?.abort()
  activeAbort = null
  expectedVersion.value = props.siteVersion
  currentActiveReleaseId.value = props.activeReleaseId
  rollbackReleaseId.value = ''
  rollbackReason.value = ''
  previewDiff.value = null
  rollbackHistory.value = []
  publishConfirmOpen.value = false
  rollbackConfirmOpen.value = false
  busy.value = false
  previewLoading.value = false
  statusLoading.value = false
  localForbidden.value = false
  disconnected.value = false
  statusMessage.value = ''
  errorMessage.value = ''
  errorStatus.value = null
  lastOperationId.value = ''
  lastOperationStatus.value = ''
  failedAction.value = null
  rollbackValidationError.value = ''
  pendingPublishIdempotencyKey.value = null
  pendingActivateIdempotencyKey.value = null
}

function applyForbiddenFailClosed(message: string) {
  activeAbort?.abort()
  activeAbort = null
  localForbidden.value = true
  publishConfirmOpen.value = false
  rollbackConfirmOpen.value = false
  previewDiff.value = null
  rollbackHistory.value = []
  currentActiveReleaseId.value = null
  lastOperationId.value = ''
  lastOperationStatus.value = ''
  pendingPublishIdempotencyKey.value = null
  pendingActivateIdempotencyKey.value = null
  failedAction.value = null
  statusMessage.value = ''
  errorStatus.value = 403
  errorMessage.value = message || 'Доступ к управлению выпусками сайта закрыт для текущей роли (403).'
  emit('forbidden')
}

function onRollbackInput() {
  pendingActivateIdempotencyKey.value = null
  rollbackValidationError.value = ''
  if (failedAction.value === 'activate') failedAction.value = null
}

function requestPublishConfirm() {
  if (!canPublish.value) return
  errorMessage.value = ''
  errorStatus.value = null
  rollbackConfirmOpen.value = false
  publishConfirmOpen.value = true
}

function closePublishConfirm() {
  publishConfirmOpen.value = false
  void nextTick(() => publishTriggerRef.value?.focus())
}

function requestRollbackConfirm() {
  if (!canRollback.value) return
  errorMessage.value = ''
  errorStatus.value = null
  rollbackValidationError.value = ''
  if (!isValidUuid(rollbackReleaseId.value)) {
    rollbackValidationError.value = 'Укажите валидный UUID предыдущего выпуска.'
    return
  }
  publishConfirmOpen.value = false
  rollbackConfirmOpen.value = true
}

function closeRollbackConfirm() {
  rollbackConfirmOpen.value = false
  void nextTick(() => rollbackTriggerRef.value?.focus())
}

function selectReleaseFromHistory(releaseId: string) {
  if (controlsDisabled.value) return
  rollbackReleaseId.value = releaseId
  onRollbackInput()
}

async function previewRelease() {
  if (!canPreview.value) return
  if (!isSitesApiConfigured()) {
    disconnected.value = true
    errorMessage.value = 'Сервис сайтов не подключён: предпросмотр изменений выпуска недоступен.'
    return
  }
  disconnected.value = false
  errorMessage.value = ''
  errorStatus.value = null
  previewLoading.value = true
  const gen = scopeGeneration
  const signal = nextAbortSignal()
  try {
    const data = await sitesApiFetch<{ releaseDiff?: ReleasePreviewDiff }>(
      session,
      `/api/v1/sites/${encodeURIComponent(props.siteId.trim())}/releases/preview`,
      {
        method: 'POST',
        signal,
        body: {
          baseVersion: expectedVersion.value,
          pageRevisions: props.pages,
          ...(props.storeBinding ? { storeBinding: props.storeBinding } : {}),
        },
        fallbackError: 'Не удалось рассчитать состав выпуска.',
      },
    )
    if (gen !== scopeGeneration) return
    if (data.releaseDiff) {
      previewDiff.value = data.releaseDiff
    }
  } catch (err) {
    if (gen !== scopeGeneration || isAbortError(err, signal)) return
    const statusCode = extractHttpStatus(err)
    errorStatus.value = statusCode
    if (statusCode === 403) {
      applyForbiddenFailClosed(
        err instanceof Error ? err.message : 'Доступ к управлению выпусками сайта закрыт для текущей роли (403).',
      )
      return
    }
    errorMessage.value = err instanceof Error ? err.message : 'Не удалось рассчитать состав выпуска.'
  } finally {
    if (gen === scopeGeneration) previewLoading.value = false
  }
}

async function publishRelease() {
  if (!canPublish.value) return
  if (!isSitesApiConfigured()) {
    disconnected.value = true
    errorMessage.value = 'Сервис сайтов не подключён: публикация выпуска недоступна.'
    return
  }

  // Uses sitesApiFetch with idempotency-key, If-Match, tenant context headers and AbortSignal.
  const idempotencyKey = pendingPublishIdempotencyKey.value ?? createSitesIdempotencyKey('site-publish')
  pendingPublishIdempotencyKey.value = idempotencyKey

  disconnected.value = false
  busy.value = true
  errorMessage.value = ''
  errorStatus.value = null
  statusMessage.value = ''
  failedAction.value = null

  const gen = scopeGeneration
  const signal = nextAbortSignal()
  const siteId = props.siteId.trim()

  try {
    const data = await sitesApiFetch<{
      operation?: {
        operationId: string
        releaseId: string
        statusUrl: string
        releaseNo?: number
        status?: string
      }
    }>(
      session,
      `/api/v1/sites/${encodeURIComponent(siteId)}/releases`,
      {
        method: 'POST',
        idempotencyKey,
        ifMatch: `"${expectedVersion.value}"`,
        signal,
        body: {
          expectedVersion: expectedVersion.value,
          pageRevisions: props.pages,
          ...(props.storeBinding ? { storeBinding: props.storeBinding } : {}),
          confirmed: true,
        },
        fallbackError: 'Не удалось запустить публикацию выпуска.',
      },
    )
    if (gen !== scopeGeneration) return
    pendingPublishIdempotencyKey.value = null
    publishConfirmOpen.value = false
    if (data.operation) {
      lastOperationId.value = data.operation.operationId
      lastOperationStatus.value = data.operation.status ?? 'queued'
      statusMessage.value = `Публикация поставлена в очередь (${data.operation.operationId}).`
      emit('published', data.operation)
    }
  } catch (err) {
    if (gen !== scopeGeneration || isAbortError(err, signal)) return
    const statusCode = extractHttpStatus(err)
    errorStatus.value = statusCode
    if (statusCode === 403) {
      applyForbiddenFailClosed(
        err instanceof Error ? err.message : 'Доступ к публикации сайта закрыт для текущей роли (403).',
      )
      return
    }
    if (statusCode === 409) {
      pendingPublishIdempotencyKey.value = null
      const siteErr = err as SiteHttpError
      errorMessage.value = siteErr.currentVersion !== undefined
        ? `Конфликт версии сайта (текущая: ${siteErr.currentVersion}). Обновите состояние перед публикацией.`
        : 'Конфликт версии сайта. Обновите состояние перед публикацией.'
      return
    }
    if (statusCode === 422) {
      pendingPublishIdempotencyKey.value = null
      errorMessage.value = err instanceof Error && err.message
        ? err.message
        : 'Состав выпуска не прошёл проверку (422). Исправьте страницы и повторите.'
      return
    }
    if (isSitesApiUnavailableError(err) && !isSitesApiConfigured()) {
      disconnected.value = true
    }
    // Network / 5xx error: keep pendingPublishIdempotencyKey so retry is safe and deduplicated.
    failedAction.value = 'publish'
    errorMessage.value = err instanceof Error && err.message
      ? err.message
      : 'Ошибка сети при запуске публикации. Повторите попытку.'
  } finally {
    if (gen === scopeGeneration) busy.value = false
  }
}

async function checkOperationStatus() {
  if (!lastOperationId.value || !props.siteId.trim() || isForbidden.value || statusLoading.value) return
  if (!isSitesApiConfigured()) return
  statusLoading.value = true
  const gen = scopeGeneration
  const signal = nextAbortSignal()
  try {
    const data = await sitesApiFetch<{ operation?: { status?: string; releaseId?: string } }>(
      session,
      `/api/v1/sites/${encodeURIComponent(props.siteId.trim())}/release-operations/${encodeURIComponent(lastOperationId.value)}`,
      {
        signal,
        fallbackError: 'Не удалось получить статус публикации.',
      },
    )
    if (gen !== scopeGeneration) return
    if (data.operation?.status) {
      lastOperationStatus.value = data.operation.status
      statusMessage.value = `Статус публикации (${lastOperationId.value}): ${data.operation.status}.`
    }
  } catch (err) {
    if (gen !== scopeGeneration || isAbortError(err, signal)) return
    const statusCode = extractHttpStatus(err)
    errorStatus.value = statusCode
    if (statusCode === 403) {
      applyForbiddenFailClosed(
        err instanceof Error ? err.message : 'Доступ к статусу публикации закрыт (403).',
      )
      return
    }
    errorMessage.value = err instanceof Error ? err.message : 'Не удалось получить статус публикации.'
  } finally {
    if (gen === scopeGeneration) statusLoading.value = false
  }
}

async function activatePreviousRelease() {
  if (!canRollback.value) return
  const targetReleaseId = rollbackReleaseId.value.trim()
  const reason = rollbackReason.value.trim()
  if (!isValidUuid(targetReleaseId)) {
    rollbackValidationError.value = 'Укажите валидный UUID предыдущего выпуска.'
    return
  }
  if (!isSitesApiConfigured()) {
    disconnected.value = true
    errorMessage.value = 'Сервис сайтов не подключён: откат выпуска недоступен. Ввод сохранён.'
    return
  }

  // Uses sitesApiFetch with idempotency-key, If-Match, tenant context headers and AbortSignal.
  const idempotencyKey = pendingActivateIdempotencyKey.value ?? createSitesIdempotencyKey('site-activate')
  pendingActivateIdempotencyKey.value = idempotencyKey

  disconnected.value = false
  busy.value = true
  errorMessage.value = ''
  errorStatus.value = null
  statusMessage.value = ''
  failedAction.value = null
  rollbackValidationError.value = ''

  const gen = scopeGeneration
  const signal = nextAbortSignal()
  const siteId = props.siteId.trim()

  try {
    const data = await sitesApiFetch<{
      release?: {
        releaseId: string
        version: number
        previousReleaseId?: string | null
        releaseNo?: number
        reason?: string
      }
    }>(
      session,
      `/api/v1/sites/${encodeURIComponent(siteId)}/releases/${encodeURIComponent(targetReleaseId)}/activate`,
      {
        method: 'POST',
        idempotencyKey,
        ifMatch: `"${expectedVersion.value}"`,
        signal,
        body: {
          expectedVersion: expectedVersion.value,
          reason,
        },
        fallbackError: 'Не удалось выполнить откат выпуска. Введённые поля сохранены.',
      },
    )
    if (gen !== scopeGeneration) return
    pendingActivateIdempotencyKey.value = null
    rollbackConfirmOpen.value = false
    if (data.release) {
      const prevId = data.release.previousReleaseId ?? currentActiveReleaseId.value
      expectedVersion.value = data.release.version
      currentActiveReleaseId.value = data.release.releaseId
      rollbackHistory.value = [
        {
          releaseId: data.release.releaseId,
          previousReleaseId: prevId,
          version: data.release.version,
          releaseNo: data.release.releaseNo,
          reason: data.release.reason ?? reason,
          draftPreserved: true,
          timestamp: new Date().toISOString(),
        },
        ...rollbackHistory.value,
      ]
      rollbackReason.value = ''
      statusMessage.value = `Активирован выпуск ${data.release.releaseId}. Текущий черновик сохранён.`
      emit('activated', data.release)
    }
  } catch (err) {
    if (gen !== scopeGeneration || isAbortError(err, signal)) return
    const statusCode = extractHttpStatus(err)
    errorStatus.value = statusCode
    if (statusCode === 403) {
      applyForbiddenFailClosed(
        err instanceof Error ? err.message : 'Доступ к откату выпуска закрыт для текущей роли (403).',
      )
      return
    }
    if (statusCode === 409) {
      pendingActivateIdempotencyKey.value = null
      const siteErr = err as SiteHttpError
      errorMessage.value = siteErr.currentVersion !== undefined
        ? `Не удалось переключить выпуск: конфликт версии (текущая: ${siteErr.currentVersion}) или медиа-разрешений. Ввод сохранён.`
        : 'Не удалось переключить выпуск: конфликт версии или медиа-разрешений. Ввод сохранён.'
      return
    }
    if (statusCode === 422) {
      pendingActivateIdempotencyKey.value = null
      errorMessage.value = err instanceof Error && err.message
        ? err.message
        : 'Параметры отката не прошли проверку (422). Ввод сохранён.'
      return
    }
    if (isSitesApiUnavailableError(err) && !isSitesApiConfigured()) {
      disconnected.value = true
    }
    // Network / 5xx error: preserve input AND idempotency key for safe retry.
    failedAction.value = 'activate'
    errorMessage.value = err instanceof Error && err.message
      ? err.message
      : 'Ошибка сети при откате выпуска. Введённые поля сохранены.'
  } finally {
    if (gen === scopeGeneration) busy.value = false
  }
}

watch(() => props.siteVersion, (next) => {
  expectedVersion.value = next
})

watch(() => props.activeReleaseId, (next) => {
  currentActiveReleaseId.value = next
})

watch(() => props.forbidden, (next) => {
  if (next) {
    activeAbort?.abort()
    localForbidden.value = true
    publishConfirmOpen.value = false
    rollbackConfirmOpen.value = false
  }
})

watch(scopeKey, () => {
  resetForScopeChange()
})

onBeforeUnmount(() => {
  activeAbort?.abort()
})
</script>

<template>
  <section class="release-panel" aria-label="Управление выпусками сайта">
    <header class="release-header">
      <h2>Выпуски сайта</h2>
      <span class="release-version-meta">
        Версия сайта: v{{ expectedVersion }} → следующая: v{{ nextVersionLabel }}
      </span>
    </header>

    <div
      v-if="isForbidden"
      class="release-alert release-alert--forbidden"
      role="alert"
      data-testid="release-panel-forbidden"
    >
      <strong>Доступ к выпускам запрещён (403)</strong>
      <p>{{ errorMessage || 'Недостаточно прав для публикации или отката сайта.' }}</p>
    </div>

    <div v-if="disconnected && !isForbidden" class="release-banner" role="status" data-testid="release-panel-disconnected">
      {{ errorMessage || 'Сервис сайтов не подключён: публикация и откат недоступны.' }}
    </div>

    <template v-if="!isForbidden">
      <div class="release-summary">
        <p v-if="hostname">Домен: <strong>{{ hostname }}</strong></p>
        <p v-if="currentActiveReleaseId" data-testid="active-release-id">
          Активный выпуск: <code>{{ currentActiveReleaseId }}</code>
        </p>
        <p v-else>Сайт ещё не опубликован.</p>
        <p v-if="draftRevisionNo !== null" class="release-draft-note">
          Текущий черновик страницы: ревизия №{{ draftRevisionNo }} (сохраняется при откате).
        </p>
        <p class="release-forms-note">В выпуск включаются только формы, закреплённые за выбранными ревизиями страниц.</p>
      </div>

      <div class="release-actions">
        <button
          type="button"
          class="release-btn"
          :disabled="!canPreview"
          data-testid="release-preview-btn"
          @click="previewRelease"
        >
          {{ previewLoading ? 'Расчёт состава…' : 'Проверить состав выпуска' }}
        </button>
        <button
          ref="publishTriggerRef"
          type="button"
          class="release-btn release-btn--primary"
          :disabled="!canPublish"
          data-testid="release-publish-btn"
          @click="requestPublishConfirm"
        >
          {{ busy ? 'Выполнение…' : 'Опубликовать выпуск' }}
        </button>
        <button
          v-if="lastOperationId"
          type="button"
          class="release-btn"
          :disabled="statusLoading"
          data-testid="release-status-btn"
          @click="checkOperationStatus"
        >
          {{ statusLoading ? 'Проверка…' : 'Проверить статус' }}
        </button>
      </div>

      <div v-if="previewDiff" class="release-diff" data-testid="release-diff">
        <h3>Состав изменений (база v{{ previewDiff.baseVersion }})</h3>
        <ul>
          <li>Страниц в выпуске: {{ previewDiff.pageCount }}</li>
          <li>Добавленные адреса: {{ previewDiff.addedPaths.length ? previewDiff.addedPaths.join(', ') : 'нет' }}</li>
          <li>Изменённые адреса: {{ previewDiff.changedPaths.length ? previewDiff.changedPaths.join(', ') : 'нет' }}</li>
          <li>Удаляемые адреса: {{ previewDiff.removedPaths.length ? previewDiff.removedPaths.join(', ') : 'нет' }}</li>
          <li>Медиафайлов: {{ previewDiff.mediaRefs.length }}</li>
          <li>Digest манифеста: <code>{{ previewDiff.manifestDigest }}</code></li>
        </ul>
      </div>

      <div
        v-if="publishConfirmOpen"
        class="release-confirm"
        role="dialog"
        aria-modal="false"
        aria-label="Подтверждение публикации выпуска"
        data-testid="release-publish-confirm"
        @keydown.esc.stop="closePublishConfirm"
      >
        <h3>Подтвердить публикацию</h3>
        <p>
          Будет опубликован выпуск
          <strong v-if="hostname">на домене {{ hostname }}</strong>
          (версия сайта v{{ expectedVersion }} → v{{ nextVersionLabel }}, страниц: {{ pages.length }}).
        </p>
        <div class="release-confirm-actions">
          <button
            type="button"
            class="release-btn release-btn--primary"
            :disabled="busy"
            data-testid="release-publish-confirm-btn"
            @click="publishRelease"
          >
            {{ busy ? 'Публикация…' : 'Подтвердить публикацию' }}
          </button>
          <button type="button" class="release-btn" :disabled="busy" @click="closePublishConfirm">
            Отмена
          </button>
        </div>
      </div>

      <fieldset class="rollback-controls">
        <legend>Откат на предыдущий выпуск</legend>
        <div v-if="availableReleases.length > 0" class="release-quick-picks">
          <button
            v-for="item in availableReleases"
            :key="item.releaseId"
            type="button"
            class="release-btn"
            :disabled="controlsDisabled"
            @click="selectReleaseFromHistory(item.releaseId)"
          >
            {{ item.releaseNo ? `Выпуск №${item.releaseNo}` : item.releaseId.slice(0, 8) }}
          </button>
        </div>
        <input
          v-model="rollbackReleaseId"
          aria-label="ID предыдущего выпуска"
          placeholder="UUID готового выпуска"
          :aria-invalid="Boolean(rollbackValidationError) ? 'true' : undefined"
          :class="{ 'is-invalid': Boolean(rollbackValidationError) }"
          :disabled="controlsDisabled"
          @input="onRollbackInput"
        />
        <input
          v-model="rollbackReason"
          aria-label="Причина отката"
          placeholder="Причина отката"
          :disabled="controlsDisabled"
          @input="onRollbackInput"
        />
        <p v-if="rollbackValidationError" class="field-error" data-testid="rollback-validation-error">
          {{ rollbackValidationError }}
        </p>
        <button
          ref="rollbackTriggerRef"
          type="button"
          class="release-btn"
          :disabled="!canRollback"
          data-testid="release-rollback-btn"
          @click="requestRollbackConfirm"
        >
          Вернуть выпуск
        </button>
      </fieldset>

      <div
        v-if="rollbackConfirmOpen"
        class="release-confirm"
        role="dialog"
        aria-modal="false"
        aria-label="Подтверждение отката выпуска"
        data-testid="release-rollback-confirm"
        @keydown.esc.stop="closeRollbackConfirm"
      >
        <h3>Подтвердить откат</h3>
        <p>
          <span v-if="hostname">Домен: <strong>{{ hostname }}</strong>. </span>
          Активный выпуск переключится с <code>{{ currentActiveReleaseId || 'нет' }}</code> на
          <code>{{ rollbackReleaseId.trim() }}</code>.
          Причина: {{ rollbackReason.trim() }}.
        </p>
        <p class="release-draft-note">Новый черновик страницы останется сохранённым.</p>
        <div class="release-confirm-actions">
          <button
            type="button"
            class="release-btn release-btn--primary"
            :disabled="busy"
            data-testid="release-rollback-confirm-btn"
            @click="activatePreviousRelease"
          >
            {{ busy ? 'Выполнение отката…' : 'Подтвердить откат' }}
          </button>
          <button type="button" class="release-btn" :disabled="busy" @click="closeRollbackConfirm">
            Отмена
          </button>
        </div>
      </div>

      <div v-if="rollbackHistory.length > 0" class="rollback-history" data-testid="rollback-history">
        <h3>История откатов</h3>
        <ul>
          <li v-for="(entry, idx) in rollbackHistory" :key="`${entry.releaseId}-${entry.version}-${idx}`">
            <code>{{ entry.previousReleaseId || '—' }}</code> → <code>{{ entry.releaseId }}</code>
            (v{{ entry.version }}) — {{ entry.reason }}.
            <span v-if="entry.draftPreserved">Черновик сохранён.</span>
          </li>
        </ul>
      </div>

      <div v-if="failedAction" class="release-retry">
        <button
          v-if="failedAction === 'publish'"
          type="button"
          class="release-btn"
          :disabled="!canPublish"
          data-testid="release-retry-publish"
          @click="publishRelease"
        >
          Повторить публикацию
        </button>
        <button
          v-if="failedAction === 'activate'"
          type="button"
          class="release-btn"
          :disabled="!canRollback"
          data-testid="release-retry-rollback"
          @click="activatePreviousRelease"
        >
          Повторить откат
        </button>
      </div>

      <p v-if="lastOperationId && lastOperationStatus" class="release-operation-meta" data-testid="release-operation-status">
        Операция <code>{{ lastOperationId }}</code>: {{ lastOperationStatus }}
      </p>
      <p v-if="statusMessage" role="status" class="release-status">{{ statusMessage }}</p>
      <p v-if="errorMessage && !disconnected" role="alert" class="release-alert" data-testid="release-panel-error">{{ errorMessage }}</p>
    </template>
  </section>
</template>

<style scoped>
.release-panel {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-md, 8px);
  padding: 0.85rem;
  background: var(--color-surface, #ffffff);
}

.release-header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 0.5rem;
}

.release-header h2 {
  margin: 0;
  font-size: var(--text-base, 1rem);
}

.release-version-meta,
.release-draft-note,
.release-forms-note,
.release-operation-meta {
  margin: 0;
  font-size: var(--text-xs, 0.75rem);
  color: var(--color-text-muted, #59636e);
}

.release-summary p {
  margin: 0.2rem 0;
}

.release-actions,
.release-confirm-actions,
.release-quick-picks {
  display: flex;
  flex-wrap: wrap;
  gap: 0.45rem;
  align-items: center;
}

.release-diff,
.release-confirm,
.rollback-history {
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  padding: 0.65rem;
  background: var(--color-surface-muted, #f6f8fa);
}

.release-diff h3,
.release-confirm h3,
.rollback-history h3 {
  margin: 0 0 0.35rem;
  font-size: var(--text-sm, 0.875rem);
}

.release-diff ul,
.rollback-history ul {
  margin: 0;
  padding-left: 1.1rem;
  font-size: var(--text-xs, 0.75rem);
}

.rollback-controls {
  display: flex;
  flex-direction: column;
  gap: 0.45rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  padding: 0.65rem;
}

.is-invalid {
  border-color: var(--color-error, #cf222e);
}

.field-error,
.release-alert {
  margin: 0;
  color: var(--color-error, #cf222e);
  font-size: var(--text-xs, 0.75rem);
}

.release-banner {
  border: 1px solid var(--color-warning, #d4a72c);
  background: var(--color-warning-subtle, #fff8c5);
  border-radius: var(--radius-sm, 6px);
  padding: 0.5rem 0.65rem;
  font-size: var(--text-xs, 0.75rem);
}

.release-status {
  margin: 0;
  color: #116329;
  font-size: var(--text-xs, 0.75rem);
}

.release-btn {
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  padding: 0.35rem 0.65rem;
  background: var(--color-surface, #ffffff);
  cursor: pointer;
}

.release-btn--primary {
  font-weight: 600;
  border-color: var(--color-text, #0969da);
}

.release-btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}
</style>
