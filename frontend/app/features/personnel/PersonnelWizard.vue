<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { getRuntimeConfigSnapshot } from '~/core/api/clientSingleton'
import {
  SIGNING_API_PREFIX,
  buildSigningContextHeaders,
  combineSigningSignals,
  createSigningIdempotencyKey,
  isSigningAbortError,
  isValidUuid,
} from '~/composables/requests/signingRequest'
import { useSessionStore } from '~/stores/session.store'

export interface PersonnelWizardSubmittedPayload {
  kind: 'batch' | 'draft'
  batchRef?: string
  caseRef?: string
  state?: string
  version?: number
}

const props = defineProps<{
  mode: 'company' | 'draft'
  draftCaseId?: string
  initialVersion?: number
}>()

const emit = defineEmits<{
  close: []
  submitted: [payload: PersonnelWizardSubmittedPayload]
}>()

const session = useSessionStore()

const legalEntityRef = ref('')
const templateRevision = ref('')
const effectiveAt = ref('2026-12-17')
const departmentIdsRaw = ref('')
const routeVersion = ref(1)
const dueAt = ref('')
const batchConfirmed = ref(false)
const draftNote = ref('')
const previewResult = ref<{ eligibleCount: number; snapshotRef: string } | null>(null)
const errorMessage = ref<string | null>(null)
const submitting = ref(false)
const forbidden = ref(false)

const batchIntent = ref<{ key: string; signature: string } | null>(null)
const draftIntent = ref<{ draftId: string; key: string; signature: string } | null>(null)

let scopeGeneration = 0
let activeAbort: AbortController | null = null
const initialScopeKey = JSON.stringify(session.queryScope)
const scopeKey = computed(() => JSON.stringify(session.queryScope))

function apiUrl(path: string): string {
  const baseUrl = getRuntimeConfigSnapshot().apiBaseUrl.replace(/\/+$/, '')
  return `${baseUrl}${path}`
}

function readXsrfCookie(): string | null {
  if (typeof document === 'undefined') return null
  const prefix = `${encodeURIComponent('XSRF-TOKEN')}=`
  for (const part of document.cookie.split(';')) {
    const trimmed = part.trim()
    if (trimmed.startsWith(prefix)) {
      return decodeURIComponent(trimmed.slice(prefix.length))
    }
  }
  return null
}

function parseDepartmentIds(): string[] {
  return departmentIdsRaw.value
    .split(',')
    .map((s) => s.trim())
    .filter(Boolean)
}

function invalidatePreview(): void {
  previewResult.value = null
  batchConfirmed.value = false
  batchIntent.value = null
}

function getBatchIdempotencyKey(signature: string): string {
  if (batchIntent.value && batchIntent.value.signature === signature) {
    return batchIntent.value.key
  }
  const key = createSigningIdempotencyKey('personnel-batch')
  batchIntent.value = { key, signature }
  return key
}

function getDraftRequestMeta(signature: string): { draftId: string; key: string } {
  if (draftIntent.value && draftIntent.value.signature === signature) {
    return { draftId: draftIntent.value.draftId, key: draftIntent.value.key }
  }
  const existingDraftId =
    props.draftCaseId && isValidUuid(props.draftCaseId)
      ? props.draftCaseId.trim().toLowerCase()
      : draftIntent.value?.draftId ?? createSigningIdempotencyKey('personnel-draft')
  const key = createSigningIdempotencyKey('personnel-draft-op')
  draftIntent.value = { draftId: existingDraftId, key, signature }
  return { draftId: existingDraftId, key }
}

async function parseWizardError(response: Response, fallback: string): Promise<string> {
  if (response.status === 401) {
    return 'Сессия истекла. Выполните вход снова.'
  }
  if (response.status === 403) {
    return 'Недостаточно прав для выполнения операции (403).'
  }

  let detail = ''
  try {
    const body = (await response.json()) as unknown
    if (body && typeof body === 'object' && !Array.isArray(body)) {
      const record = body as Record<string, unknown>
      if (typeof record.detail === 'string' && record.detail.trim()) {
        detail = record.detail.trim()
      } else if (typeof record.message === 'string' && record.message.trim()) {
        detail = record.message.trim()
      }
    }
  } catch {
    // Non-JSON response; use status-specific fallback.
  }

  if (response.status === 409) {
    return detail
      ? `Конфликт версии или ключа операции (409): ${detail}. Введённые данные сохранены.`
      : 'Конфликт версии, состояния или ключа операции (409). Введённые данные сохранены.'
  }
  if (response.status === 422) {
    return detail
      ? `Данные не прошли проверку (422): ${detail}. Введённые значения сохранены.`
      : 'Данные не прошли проверку (422). Введённые значения сохранены — исправьте поля и повторите.'
  }
  return fallback
}

function handleKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    activeAbort?.abort()
    emit('close')
  }
}

async function runPreview(): Promise<void> {
  errorMessage.value = null
  forbidden.value = false

  const orgRef = legalEntityRef.value.trim()
  const tplRef = templateRevision.value.trim()
  const deptIds = parseDepartmentIds()
  if (!isValidUuid(orgRef)) {
    errorMessage.value = 'Укажите корректный UUID юридического лица.'
    return
  }
  if (!isValidUuid(tplRef)) {
    errorMessage.value = 'Укажите корректный UUID ревизии шаблона.'
    return
  }
  if (!/^\d{4}-\d{2}-\d{2}$/.test(effectiveAt.value.trim())) {
    errorMessage.value = 'Укажите дату расчёта аудитории в формате ГГГГ-ММ-ДД.'
    return
  }
  if (deptIds.length === 0 || deptIds.length > 50 || deptIds.some((id) => !isValidUuid(id))) {
    errorMessage.value = 'Укажите от 1 до 50 корректных UUID подразделений через запятую.'
    return
  }
  if (!Number.isInteger(routeVersion.value) || routeVersion.value < 1) {
    errorMessage.value = 'Версия маршрута должна быть целым числом не меньше 1.'
    return
  }

  activeAbort?.abort()
  const controller = new AbortController()
  activeAbort = controller
  const gen = scopeGeneration
  submitting.value = true
  try {
    const payload: Record<string, unknown> = {
      legalEntityRef: orgRef,
      effectiveAt: effectiveAt.value.trim(),
      departmentIds: deptIds,
      templateRevision: tplRef,
      routeVersion: routeVersion.value,
    }
    if (dueAt.value.trim()) {
      payload.dueAt = dueAt.value.trim()
    }
    const extra: Record<string, string> = { 'Content-Type': 'application/json' }
    const xsrf = readXsrfCookie()
    if (xsrf) extra['X-XSRF-TOKEN'] = xsrf

    const response = await fetch(apiUrl(`${SIGNING_API_PREFIX}/personnel-cases/preview`), {
      method: 'POST',
      credentials: 'include',
      cache: 'no-store',
      redirect: 'error',
      headers: buildSigningContextHeaders(session, extra),
      signal: combineSigningSignals(session, controller.signal),
      body: JSON.stringify(payload),
    })
    if (gen !== scopeGeneration) return

    if (!response.ok) {
      if (response.status === 403) {
        forbidden.value = true
        previewResult.value = null
      }
      errorMessage.value = await parseWizardError(
        response,
        `Предпросмотр отклонён (${response.status}).`,
      )
      return
    }
    previewResult.value = (await response.json()) as { eligibleCount: number; snapshotRef: string }
    batchConfirmed.value = false
  } catch (err) {
    if (gen !== scopeGeneration || isSigningAbortError(err, controller.signal)) return
    errorMessage.value = 'Ошибка сети при предпросмотре аудитории. Введённые данные сохранены.'
  } finally {
    if (gen === scopeGeneration && activeAbort === controller) {
      submitting.value = false
    }
  }
}

async function submitBatch(): Promise<void> {
  if (!previewResult.value || !batchConfirmed.value) {
    return
  }
  errorMessage.value = null
  forbidden.value = false

  const orgRef = legalEntityRef.value.trim()
  const tplRef = templateRevision.value.trim()
  const payload: Record<string, unknown> = {
    snapshotRef: previewResult.value.snapshotRef,
    templateRevision: tplRef,
    routeVersion: routeVersion.value,
    legalEntityRef: orgRef,
    confirmed: true,
  }
  if (dueAt.value.trim()) {
    payload.dueAt = dueAt.value.trim()
  }

  activeAbort?.abort()
  const controller = new AbortController()
  activeAbort = controller
  const gen = scopeGeneration
  submitting.value = true
  try {
    const signature = JSON.stringify(payload)
    const extra: Record<string, string> = {
      'Content-Type': 'application/json',
      'Idempotency-Key': getBatchIdempotencyKey(signature),
    }
    const xsrf = readXsrfCookie()
    if (xsrf) extra['X-XSRF-TOKEN'] = xsrf

    const response = await fetch(apiUrl(`${SIGNING_API_PREFIX}/personnel-cases`), {
      method: 'POST',
      credentials: 'include',
      cache: 'no-store',
      redirect: 'error',
      headers: buildSigningContextHeaders(session, extra),
      signal: combineSigningSignals(session, controller.signal),
      body: JSON.stringify(payload),
    })
    if (gen !== scopeGeneration) return

    if (!response.ok) {
      if (response.status === 403) {
        forbidden.value = true
        previewResult.value = null
      }
      errorMessage.value = await parseWizardError(
        response,
        `Запуск группы отклонён (${response.status}).`,
      )
      return
    }
    const result = (await response.json()) as { batchRef?: string; state?: string }
    if (gen !== scopeGeneration) return
    batchIntent.value = null
    emit('submitted', {
      kind: 'batch',
      batchRef: result.batchRef,
      state: result.state,
    })
  } catch (err) {
    if (gen !== scopeGeneration || isSigningAbortError(err, controller.signal)) return
    errorMessage.value = 'Ошибка сети при запуске группы. Введённые данные сохранены.'
  } finally {
    if (gen === scopeGeneration && activeAbort === controller) {
      submitting.value = false
    }
  }
}

async function saveDraft(): Promise<void> {
  errorMessage.value = null
  forbidden.value = false

  const orgRef = legalEntityRef.value.trim()
  const tplRef = templateRevision.value.trim()
  if (!isValidUuid(orgRef)) {
    errorMessage.value = 'Укажите корректный UUID юридического лица.'
    return
  }
  if (!isValidUuid(tplRef)) {
    errorMessage.value = 'Укажите корректный UUID ревизии шаблона.'
    return
  }

  const payload: Record<string, unknown> = {
    legalEntityRef: orgRef,
    templateRevision: tplRef,
    fields: { note: draftNote.value },
  }
  if (typeof props.initialVersion === 'number' && props.initialVersion >= 0) {
    payload.expectedVersion = props.initialVersion
  }

  activeAbort?.abort()
  const controller = new AbortController()
  activeAbort = controller
  const gen = scopeGeneration
  submitting.value = true
  try {
    const signature = JSON.stringify([props.draftCaseId ?? '', payload])
    const { draftId, key } = getDraftRequestMeta(signature)
    const extra: Record<string, string> = {
      'Content-Type': 'application/json',
      'Idempotency-Key': key,
    }
    const xsrf = readXsrfCookie()
    if (xsrf) extra['X-XSRF-TOKEN'] = xsrf

    const response = await fetch(
      apiUrl(`${SIGNING_API_PREFIX}/personnel-drafts/${encodeURIComponent(draftId)}`),
      {
        method: 'PUT',
        credentials: 'include',
        cache: 'no-store',
        redirect: 'error',
        headers: buildSigningContextHeaders(session, extra),
        signal: combineSigningSignals(session, controller.signal),
        body: JSON.stringify(payload),
      },
    )
    if (gen !== scopeGeneration) return

    if (!response.ok) {
      if (response.status === 403) {
        forbidden.value = true
      }
      errorMessage.value = await parseWizardError(
        response,
        `Сохранение черновика отклонено (${response.status}).`,
      )
      return
    }
    const result = (await response.json()) as { caseRef?: string; state?: string; version?: number }
    if (gen !== scopeGeneration) return
    draftIntent.value = null
    emit('submitted', {
      kind: 'draft',
      caseRef: result.caseRef ?? draftId,
      state: result.state,
      version: result.version,
    })
  } catch (err) {
    if (gen !== scopeGeneration || isSigningAbortError(err, controller.signal)) return
    errorMessage.value = 'Ошибка сети при сохранении черновика. Введённые данные сохранены.'
  } finally {
    if (gen === scopeGeneration && activeAbort === controller) {
      submitting.value = false
    }
  }
}

watch(
  [legalEntityRef, templateRevision, effectiveAt, departmentIdsRaw, routeVersion, dueAt],
  () => {
    if (props.mode === 'company' && previewResult.value) {
      invalidatePreview()
    }
  },
)

watch(scopeKey, (nextScope) => {
  if (nextScope === initialScopeKey && scopeGeneration === 0) return
  activeAbort?.abort()
  activeAbort = null
  scopeGeneration += 1
  previewResult.value = null
  batchConfirmed.value = false
  batchIntent.value = null
  draftIntent.value = null
  errorMessage.value = null
  forbidden.value = false
  emit('close')
})

onMounted(() => {
  window.addEventListener('keydown', handleKeydown)
})

onBeforeUnmount(() => {
  activeAbort?.abort()
  activeAbort = null
  window.removeEventListener('keydown', handleKeydown)
})
</script>

<template>
  <div
    role="dialog"
    aria-modal="true"
    aria-labelledby="personnel-wizard-title"
    data-personnel-wizard
    class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
  >
    <div class="w-full max-w-lg space-y-4 rounded bg-white p-5 shadow-lg">
      <header class="flex items-center justify-between">
        <h2 id="personnel-wizard-title" class="text-lg font-semibold">
          {{ props.mode === 'company' ? 'Подготовка кадровой группы' : 'Личный черновик сотрудника' }}
        </h2>
        <button
          type="button"
          data-personnel-wizard-close
          class="px-2 py-1 text-sm"
          @click="emit('close')"
        >
          Закрыть
        </button>
      </header>

      <div class="space-y-3">
        <label class="block text-sm">
          Юридическое лицо (UUID)
          <input
            v-model="legalEntityRef"
            data-personnel-legal-entity
            type="text"
            class="mt-1 w-full rounded border px-2 py-1 font-mono"
          />
        </label>

        <label class="block text-sm">
          Ревизия шаблона (UUID)
          <input
            v-model="templateRevision"
            data-personnel-template-revision
            type="text"
            class="mt-1 w-full rounded border px-2 py-1 font-mono"
          />
        </label>

        <template v-if="props.mode === 'company'">
          <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <label class="block text-sm">
              Дата расчёта аудитории
              <input
                v-model="effectiveAt"
                data-personnel-effective-at
                type="date"
                class="mt-1 w-full rounded border px-2 py-1"
              />
            </label>
            <label class="block text-sm">
              Срок процесса (опционально)
              <input
                v-model="dueAt"
                data-personnel-due-at
                type="date"
                class="mt-1 w-full rounded border px-2 py-1"
              />
            </label>
          </div>
          <label class="block text-sm">
            Версия маршрута
            <input
              v-model.number="routeVersion"
              data-personnel-route-version
              type="number"
              min="1"
              step="1"
              class="mt-1 w-full rounded border px-2 py-1"
            />
          </label>
          <label class="block text-sm">
            Подразделения (UUID через запятую)
            <input
              v-model="departmentIdsRaw"
              data-personnel-department-ids
              type="text"
              class="mt-1 w-full rounded border px-2 py-1 font-mono"
            />
          </label>
          <div v-if="previewResult" data-personnel-preview-result class="space-y-2 rounded border p-2 text-sm">
            <p>Сотрудников в снимке: {{ previewResult.eligibleCount }}</p>
            <p class="font-mono text-xs opacity-75">Снимок: {{ previewResult.snapshotRef }}</p>
            <label class="flex items-center gap-2 text-xs">
              <input v-model="batchConfirmed" data-personnel-confirm-batch type="checkbox" />
              <span>Подтверждаю запуск подготовки отдельных экземпляров для группы</span>
            </label>
          </div>
        </template>

        <template v-else>
          <label class="block text-sm">
            Комментарий к заявлению
            <textarea
              v-model="draftNote"
              data-personnel-draft-note
              rows="3"
              class="mt-1 w-full rounded border px-2 py-1"
            />
          </label>
        </template>
      </div>

      <p v-if="errorMessage" role="alert" data-personnel-wizard-error class="text-sm text-red-600">
        {{ errorMessage }}
      </p>

      <footer class="flex flex-wrap justify-end gap-2">
        <button type="button" class="rounded border px-3 py-1.5 text-sm" @click="emit('close')">
          Отмена
        </button>
        <template v-if="props.mode === 'company'">
          <button
            type="button"
            data-personnel-preview-submit
            :disabled="submitting"
            class="rounded border px-3 py-1.5 text-sm"
            @click="void runPreview()"
          >
            Рассчитать аудиторию
          </button>
          <button
            type="button"
            data-personnel-batch-submit
            :disabled="submitting || !previewResult || !batchConfirmed || forbidden"
            class="rounded border px-3 py-1.5 text-sm font-medium"
            @click="void submitBatch()"
          >
            Запустить подготовку
          </button>
        </template>
        <template v-else>
          <button
            type="button"
            data-personnel-draft-save
            :disabled="submitting"
            class="rounded border px-3 py-1.5 text-sm font-medium"
            @click="void saveDraft()"
          >
            Сохранить черновик
          </button>
        </template>
      </footer>
    </div>
  </div>
</template>
