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
  resolveSafeVaultHref,
} from '~/composables/requests/signingRequest'
import { useSessionStore } from '~/stores/session.store'
import PersonnelWizard, { type PersonnelWizardSubmittedPayload } from './PersonnelWizard.vue'
import ProviderSettings from './ProviderSettings.vue'

export interface PersonnelCaseItem {
  id: string
  employeeId: string
  batchRef: string | null
  state: 'draft' | 'prepared' | 'approval' | 'signing' | 'complete' | 'refused' | 'cancelled'
  version: number
}

export interface PersonnelCaseDetail extends PersonnelCaseItem {
  instanceId: string | null
  draftRef: string | null
  availableActions: string[]
}

export interface PersonnelBatchSummary {
  batchRef: string
  operationId: string
  state: string
  version: number
  dueAt: string | null
  counts: Record<string, number>
}

const STATE_LABELS: Record<string, string> = {
  draft: 'Черновик',
  prepared: 'Подготовлено',
  approval: 'Согласование',
  signing: 'Подписание',
  complete: 'Завершено',
  refused: 'Отказ',
  cancelled: 'Отменено',
  running: 'Выполняется',
  cancel_requested: 'Остановка запрошена',
  confirmed_for_workflow: 'Подтверждено к запуску',
}

const BATCH_COUNT_LABELS: Array<{ key: string; label: string }> = [
  { key: 'prepared', label: 'Подготовлено' },
  { key: 'approval', label: 'Согласование' },
  { key: 'signing', label: 'Подписание' },
  { key: 'complete', label: 'Завершено' },
  { key: 'refused', label: 'Отказ' },
  { key: 'cancelled', label: 'Отменено' },
]

const session = useSessionStore()

const activeTab = ref<'own' | 'company'>('own')
const statusFilter = ref<string>('')
const batchFilter = ref<string>('')
const batchFilterError = ref<string | null>(null)
const items = ref<PersonnelCaseItem[]>([])
const loading = ref(false)
const forbidden = ref(false)
const errorMessage = ref<string | null>(null)
const noticeMessage = ref<string | null>(null)

const selectedCase = ref<PersonnelCaseDetail | null>(null)
const caseLoading = ref(false)
const caseBusy = ref(false)
const caseError = ref<string | null>(null)
const caseDecisionIntent = ref<{ key: string; signature: string } | null>(null)

const batchSummary = ref<PersonnelBatchSummary | null>(null)
const batchLoading = ref(false)
const batchStopping = ref(false)
const batchError = ref<string | null>(null)
const stopReason = ref('')
const stopConfirmed = ref(false)
const stopIntent = ref<{ key: string; signature: string } | null>(null)

const wizardOpen = ref(false)
const wizardMode = ref<'company' | 'draft'>('company')
const editingDraft = ref<{ caseId: string; version: number } | null>(null)
const providerSettingsOpen = ref(false)
const lastTriggerEl = ref<HTMLElement | null>(null)

let scopeGeneration = 0
let listAbort: AbortController | null = null
let caseAbort: AbortController | null = null
let batchAbort: AbortController | null = null
let actionAbort: AbortController | null = null

const personnelApiBase = `${SIGNING_API_PREFIX}/personnel-cases`
const batchApiBase = `${SIGNING_API_PREFIX}/personnel-batches`
const draftApiBase = `${SIGNING_API_PREFIX}/personnel-drafts`

const vaultHref = computed(() => resolveSafeVaultHref('/work/vault'))

const filteredItems = computed(() =>
  statusFilter.value === ''
    ? items.value
    : items.value.filter((item) => item.state === statusFilter.value),
)

const totalBatchCount = computed(() => {
  if (!batchSummary.value) return 0
  return Object.values(batchSummary.value.counts).reduce((sum, n) => sum + (Number.isFinite(n) ? n : 0), 0)
})

const canStopBatch = computed(() => {
  if (!batchSummary.value || batchStopping.value) return false
  if (batchSummary.value.state === 'cancel_requested') return false
  return stopConfirmed.value && stopReason.value.trim().length > 0 && stopReason.value.trim().length <= 512
})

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

function formatStateLabel(state: string): string {
  return STATE_LABELS[state] ?? state
}

function formatDueDate(raw: string | null): string {
  if (!raw) return 'Не задан'
  return raw.slice(0, 10)
}

function getIdempotencyKey(
  slot: typeof caseDecisionIntent,
  signature: string,
): string {
  if (slot.value && slot.value.signature === signature) {
    return slot.value.key
  }
  const key = createSigningIdempotencyKey('personnel')
  slot.value = { key, signature }
  return key
}

async function parseErrorMessage(
  response: Response,
  fallback: string,
): Promise<string> {
  if (response.status === 401) {
    return 'Сессия истекла. Выполните вход снова.'
  }
  if (response.status === 403) {
    return 'Доступ к кадровым документам закрыт для текущей роли (403).'
  }
  if (response.status === 404) {
    return 'Документ или группа не найдены либо недоступны для текущей роли.'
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
      ? `Конфликт версии или состояния (409): ${detail}. Введённые данные сохранены — обновите список перед повтором.`
      : 'Конфликт версии, состояния или ключа операции (409). Введённые данные сохранены — обновите данные перед повтором.'
  }
  if (response.status === 422) {
    return detail
      ? `Ошибка проверки данных (422): ${detail}. Введённые значения сохранены.`
      : 'Параметры запроса не прошли проверку (422). Введённые значения сохранены.'
  }
  return fallback
}

function abortInFlight(): void {
  listAbort?.abort()
  listAbort = null
  caseAbort?.abort()
  caseAbort = null
  batchAbort?.abort()
  batchAbort = null
  actionAbort?.abort()
  actionAbort = null
}

function clearForForbidden(message: string): void {
  forbidden.value = true
  items.value = []
  selectedCase.value = null
  caseError.value = null
  batchSummary.value = null
  batchError.value = null
  noticeMessage.value = null
  errorMessage.value = message
}

function resetStateForScopeChange(): void {
  abortInFlight()
  scopeGeneration += 1
  items.value = []
  loading.value = false
  forbidden.value = false
  errorMessage.value = null
  noticeMessage.value = null
  batchFilterError.value = null
  selectedCase.value = null
  caseLoading.value = false
  caseBusy.value = false
  caseError.value = null
  caseDecisionIntent.value = null
  batchSummary.value = null
  batchLoading.value = false
  batchStopping.value = false
  batchError.value = null
  stopReason.value = ''
  stopConfirmed.value = false
  stopIntent.value = null
  wizardOpen.value = false
  editingDraft.value = null
  providerSettingsOpen.value = false
  lastTriggerEl.value = null
}

async function loadCases(): Promise<void> {
  batchFilterError.value = null
  const scope = activeTab.value === 'own' ? 'own' : 'batch'
  const normalizedBatch = batchFilter.value.trim()
  if (scope === 'batch' && normalizedBatch !== '' && !isValidUuid(normalizedBatch)) {
    batchFilterError.value = 'Идентификатор группы должен быть корректным UUID.'
    return
  }

  listAbort?.abort()
  const controller = new AbortController()
  listAbort = controller
  const gen = scopeGeneration

  loading.value = true
  errorMessage.value = null
  forbidden.value = false
  try {
    const params = new URLSearchParams({ scope, limit: '25' })
    if (statusFilter.value !== '') {
      params.set('status', statusFilter.value)
    }
    if (scope === 'batch' && normalizedBatch !== '') {
      params.set('batchRef', normalizedBatch)
    }
    const response = await fetch(apiUrl(`${personnelApiBase}?${params.toString()}`), {
      credentials: 'include',
      cache: 'no-store',
      redirect: 'error',
      headers: buildSigningContextHeaders(session),
      signal: combineSigningSignals(session, controller.signal),
    })
    if (gen !== scopeGeneration) return

    if (!response.ok) {
      if (response.status === 403) {
        clearForForbidden('Доступ к кадровому реестру закрыт для текущей роли (403).')
        return
      }
      items.value = []
      selectedCase.value = null
      errorMessage.value = await parseErrorMessage(
        response,
        `Не удалось загрузить реестр (${response.status}).`,
      )
      return
    }
    const payload = (await response.json()) as { items?: PersonnelCaseItem[] }
    if (gen !== scopeGeneration) return
    items.value = Array.isArray(payload.items) ? payload.items : []
    if (selectedCase.value && !items.value.some((entry) => entry.id === selectedCase.value?.id)) {
      selectedCase.value = null
      caseError.value = null
    }
  } catch (err) {
    if (gen !== scopeGeneration || isSigningAbortError(err, controller.signal)) return
    items.value = []
    selectedCase.value = null
    errorMessage.value = 'Ошибка сети при загрузке кадровых дел. Параметры фильтра сохранены.'
  } finally {
    if (gen === scopeGeneration && listAbort === controller) {
      loading.value = false
    }
  }
}

async function selectCase(caseId: string): Promise<void> {
  if (forbidden.value) return
  caseAbort?.abort()
  const controller = new AbortController()
  caseAbort = controller
  const gen = scopeGeneration

  caseLoading.value = true
  caseError.value = null
  selectedCase.value = null
  try {
    const response = await fetch(apiUrl(`${personnelApiBase}/${encodeURIComponent(caseId)}`), {
      credentials: 'include',
      cache: 'no-store',
      redirect: 'error',
      headers: buildSigningContextHeaders(session),
      signal: combineSigningSignals(session, controller.signal),
    })
    if (gen !== scopeGeneration) return

    if (!response.ok) {
      if (response.status === 403) {
        clearForForbidden('Доступ к личному кадровому документу закрыт (403).')
        return
      }
      caseError.value = await parseErrorMessage(
        response,
        `Не удалось загрузить карточку дела (${response.status}).`,
      )
      return
    }

    const detail = (await response.json()) as PersonnelCaseDetail
    if (gen !== scopeGeneration) return
    selectedCase.value = detail
  } catch (err) {
    if (gen !== scopeGeneration || isSigningAbortError(err, controller.signal)) return
    caseError.value = 'Ошибка сети при загрузке карточки кадрового дела.'
  } finally {
    if (gen === scopeGeneration && caseAbort === controller) {
      caseLoading.value = false
    }
  }
}

async function decideDraft(decision: 'confirm' | 'cancel'): Promise<void> {
  const detail = selectedCase.value
  if (!detail || caseBusy.value) return
  const expectedAction = decision === 'confirm' ? 'confirm_draft' : 'cancel_draft'
  if (!detail.availableActions.includes(expectedAction)) return

  actionAbort?.abort()
  const controller = new AbortController()
  actionAbort = controller
  const gen = scopeGeneration

  caseBusy.value = true
  caseError.value = null
  noticeMessage.value = null
  try {
    const signature = JSON.stringify([detail.id, decision, detail.version])
    const extra: Record<string, string> = {
      'Content-Type': 'application/json',
      'Idempotency-Key': getIdempotencyKey(caseDecisionIntent, signature),
    }
    const xsrf = readXsrfCookie()
    if (xsrf) extra['X-XSRF-TOKEN'] = xsrf

    const response = await fetch(
      apiUrl(`${draftApiBase}/${encodeURIComponent(detail.id)}/decision`),
      {
        method: 'POST',
        credentials: 'include',
        cache: 'no-store',
        redirect: 'error',
        headers: buildSigningContextHeaders(session, extra),
        signal: combineSigningSignals(session, controller.signal),
        body: JSON.stringify({
          decision,
          expectedVersion: detail.version,
        }),
      },
    )
    if (gen !== scopeGeneration) return

    if (!response.ok) {
      if (response.status === 403) {
        clearForForbidden('Операция с личным черновиком отклонена (403).')
        return
      }
      caseError.value = await parseErrorMessage(
        response,
        `Не удалось выполнить решение по черновику (${response.status}).`,
      )
      return
    }

    const result = (await response.json()) as { caseRef?: string; state?: string; version?: number }
    if (gen !== scopeGeneration) return
    caseDecisionIntent.value = null
    noticeMessage.value =
      decision === 'cancel'
        ? `Черновик ${result.caseRef ?? detail.id} отменён.`
        : `Черновик ${result.caseRef ?? detail.id} подтверждён к запуску процесса (документ ещё не подписан).`
    await loadCases()
    if (gen === scopeGeneration && detail.id) {
      await selectCase(detail.id)
    }
  } catch (err) {
    if (gen !== scopeGeneration || isSigningAbortError(err, controller.signal)) return
    caseError.value = 'Ошибка сети при отправке решения по черновику. Повторите попытку.'
  } finally {
    if (gen === scopeGeneration && actionAbort === controller) {
      caseBusy.value = false
    }
  }
}

async function loadBatchSummary(targetBatchId?: string): Promise<void> {
  const candidate = (targetBatchId ?? batchFilter.value).trim()
  if (!isValidUuid(candidate)) {
    batchFilterError.value = 'Укажите корректный UUID группы для просмотра сводки.'
    return
  }

  batchFilterError.value = null
  batchAbort?.abort()
  const controller = new AbortController()
  batchAbort = controller
  const gen = scopeGeneration

  batchLoading.value = true
  batchError.value = null
  try {
    const response = await fetch(apiUrl(`${batchApiBase}/${encodeURIComponent(candidate)}`), {
      credentials: 'include',
      cache: 'no-store',
      redirect: 'error',
      headers: buildSigningContextHeaders(session),
      signal: combineSigningSignals(session, controller.signal),
    })
    if (gen !== scopeGeneration) return

    if (!response.ok) {
      batchSummary.value = null
      if (response.status === 403) {
        clearForForbidden('Доступ к сводке кадровой группы закрыт для текущей роли (403).')
        return
      }
      batchError.value = await parseErrorMessage(
        response,
        `Не удалось загрузить сводку группы (${response.status}).`,
      )
      return
    }

    const summary = (await response.json()) as PersonnelBatchSummary
    if (gen !== scopeGeneration) return
    batchSummary.value = summary
  } catch (err) {
    if (gen !== scopeGeneration || isSigningAbortError(err, controller.signal)) return
    batchSummary.value = null
    batchError.value = 'Ошибка сети при загрузке сводки группы. UUID фильтра сохранён.'
  } finally {
    if (gen === scopeGeneration && batchAbort === controller) {
      batchLoading.value = false
    }
  }
}

async function stopBatch(): Promise<void> {
  const summary = batchSummary.value
  if (!summary || !canStopBatch.value) return

  actionAbort?.abort()
  const controller = new AbortController()
  actionAbort = controller
  const gen = scopeGeneration

  const reason = stopReason.value.trim()
  batchStopping.value = true
  batchError.value = null
  noticeMessage.value = null
  try {
    const signature = JSON.stringify([summary.batchRef, summary.version, reason])
    const extra: Record<string, string> = {
      'Content-Type': 'application/json',
      'Idempotency-Key': getIdempotencyKey(stopIntent, signature),
    }
    const xsrf = readXsrfCookie()
    if (xsrf) extra['X-XSRF-TOKEN'] = xsrf

    const response = await fetch(
      apiUrl(`${batchApiBase}/${encodeURIComponent(summary.batchRef)}/stop`),
      {
        method: 'POST',
        credentials: 'include',
        cache: 'no-store',
        redirect: 'error',
        headers: buildSigningContextHeaders(session, extra),
        signal: combineSigningSignals(session, controller.signal),
        body: JSON.stringify({
          expectedVersion: summary.version,
          reason,
        }),
      },
    )
    if (gen !== scopeGeneration) return

    if (!response.ok) {
      if (response.status === 403) {
        clearForForbidden('Остановка группы запрещена для текущей роли (403).')
        return
      }
      batchError.value = await parseErrorMessage(
        response,
        `Не удалось остановить группу (${response.status}).`,
      )
      return
    }

    const result = (await response.json()) as { batchRef?: string; state?: string; version?: number }
    if (gen !== scopeGeneration) return
    stopIntent.value = null
    stopConfirmed.value = false
    stopReason.value = ''
    noticeMessage.value = `Остановка оставшихся элементов группы ${result.batchRef ?? summary.batchRef} запрошена. Уже полученные результаты сохраняются.`
    await loadBatchSummary(summary.batchRef)
  } catch (err) {
    if (gen !== scopeGeneration || isSigningAbortError(err, controller.signal)) return
    batchError.value = 'Ошибка сети при остановке группы. Причина остановки сохранена.'
  } finally {
    if (gen === scopeGeneration && actionAbort === controller) {
      batchStopping.value = false
    }
  }
}

function switchTab(tab: 'own' | 'company'): void {
  if (activeTab.value === tab && !forbidden.value) return
  caseAbort?.abort()
  caseAbort = null
  if (tab === 'own') {
    batchAbort?.abort()
    batchAbort = null
    batchSummary.value = null
    batchError.value = null
  }
  activeTab.value = tab
  selectedCase.value = null
  caseError.value = null
  batchFilterError.value = null
  void loadCases()
}

function openWizard(mode: 'company' | 'draft', event: Event, draft?: { caseId: string; version: number }): void {
  lastTriggerEl.value = event.currentTarget instanceof HTMLElement ? event.currentTarget : null
  wizardMode.value = mode
  editingDraft.value = mode === 'draft' && draft ? draft : null
  wizardOpen.value = true
}

function closeWizard(): void {
  wizardOpen.value = false
  editingDraft.value = null
  const trigger = lastTriggerEl.value
  lastTriggerEl.value = null
  if (trigger) {
    trigger.focus()
  }
}

function handleWizardSubmitted(payload?: PersonnelWizardSubmittedPayload): void {
  closeWizard()
  if (payload?.kind === 'batch' && payload.batchRef) {
    noticeMessage.value = `Подготовка группы ${payload.batchRef} поставлена в очередь.`
    activeTab.value = 'company'
    batchFilter.value = payload.batchRef
    void loadCases()
    void loadBatchSummary(payload.batchRef)
    return
  }
  if (payload?.kind === 'draft' && payload.caseRef) {
    noticeMessage.value = `Личный черновик ${payload.caseRef} сохранён (версия ${payload.version ?? 1}).`
  }
  void loadCases()
}

function openProviderSettings(event: Event): void {
  lastTriggerEl.value = event.currentTarget instanceof HTMLElement ? event.currentTarget : null
  providerSettingsOpen.value = true
}

function closeProviderSettings(): void {
  providerSettingsOpen.value = false
  const trigger = lastTriggerEl.value
  lastTriggerEl.value = null
  if (trigger) {
    trigger.focus()
  }
}

watch(scopeKey, () => {
  resetStateForScopeChange()
  void loadCases()
})

onMounted(() => {
  void loadCases()
})

onBeforeUnmount(() => {
  abortInFlight()
})
</script>

<template>
  <section data-personnel-inbox class="space-y-4 p-4">
    <header class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h1 class="text-xl font-semibold">Кадровые документы и группы</h1>
        <p class="text-sm opacity-75">
          Раздельный реестр личных дел сотрудника и пакетных отправок компании.
        </p>
      </div>
      <div class="flex flex-wrap gap-2">
        <a
          v-if="vaultHref"
          :href="vaultHref"
          data-personnel-vault-link
          class="rounded border px-3 py-1.5 text-sm"
        >
          Личный сейф
        </a>
        <button
          type="button"
          data-provider-settings-open
          class="rounded border px-3 py-1.5 text-sm"
          @click="openProviderSettings($event)"
        >
          Настройки провайдера
        </button>
        <button
          type="button"
          data-personnel-open="draft"
          class="rounded border px-3 py-1.5 text-sm"
          @click="openWizard('draft', $event)"
        >
          Личный черновик
        </button>
        <button
          type="button"
          data-personnel-open="company"
          class="rounded border px-3 py-1.5 text-sm font-medium"
          @click="openWizard('company', $event)"
        >
          Подготовить группу
        </button>
      </div>
    </header>

    <div class="flex flex-wrap items-center gap-3">
      <div role="tablist" aria-label="Разделы кадрового реестра" class="flex gap-2">
        <button
          type="button"
          role="tab"
          :aria-selected="activeTab === 'own'"
          data-personnel-tab="own"
          class="rounded border px-3 py-1 text-sm"
          :class="activeTab === 'own' ? 'font-semibold border-current' : 'opacity-80'"
          @click="switchTab('own')"
        >
          Личный реестр
        </button>
        <button
          type="button"
          role="tab"
          :aria-selected="activeTab === 'company'"
          data-personnel-tab="company"
          class="rounded border px-3 py-1 text-sm"
          :class="activeTab === 'company' ? 'font-semibold border-current' : 'opacity-80'"
          @click="switchTab('company')"
        >
          Очередь компании
        </button>
      </div>

      <label class="sr-only" for="personnel-status-filter">Фильтр по статусу</label>
      <select
        id="personnel-status-filter"
        v-model="statusFilter"
        data-personnel-status-filter
        class="rounded border px-2 py-1 text-sm"
        @change="void loadCases()"
      >
        <option value="">Все статусы</option>
        <option value="draft">Черновик</option>
        <option value="prepared">Подготовлено</option>
        <option value="approval">Согласование</option>
        <option value="signing">Подписание</option>
        <option value="complete">Завершено</option>
        <option value="refused">Отказ</option>
        <option value="cancelled">Отменено</option>
      </select>

      <template v-if="activeTab === 'company'">
        <label class="sr-only" for="personnel-batch-filter">UUID группы</label>
        <input
          id="personnel-batch-filter"
          v-model="batchFilter"
          data-personnel-batch-filter
          type="text"
          placeholder="UUID группы (опционально)"
          class="w-full max-w-xs rounded border px-2 py-1 text-sm font-mono"
        />
        <button
          type="button"
          data-personnel-batch-load
          class="rounded border px-3 py-1 text-sm"
          :disabled="batchLoading || loading"
          @click="void loadCases(); if (batchFilter.trim()) void loadBatchSummary()"
        >
          Показать группу
        </button>
      </template>
    </div>

    <p v-if="batchFilterError" role="alert" data-personnel-filter-error class="text-sm text-amber-700">
      {{ batchFilterError }}
    </p>
    <p v-if="noticeMessage" role="status" data-personnel-notice class="rounded border p-2 text-sm">
      {{ noticeMessage }}
    </p>
    <p v-if="errorMessage" role="alert" data-personnel-error class="text-sm text-red-600">
      {{ errorMessage }}
    </p>

    <section
      v-if="activeTab === 'company' && (batchSummary || batchLoading || batchError)"
      data-personnel-batch-summary
      class="space-y-3 rounded border p-3 text-sm"
    >
      <p v-if="batchLoading" class="opacity-75">Загрузка сводки группы...</p>
      <p v-if="batchError" role="alert" class="text-red-600">{{ batchError }}</p>
      <template v-if="!batchLoading && batchSummary">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div>
            <span class="font-semibold">Группа:</span>
            <span class="ml-1 font-mono">{{ batchSummary.batchRef }}</span>
          </div>
          <span>{{ formatStateLabel(batchSummary.state) }} · v{{ batchSummary.version }}</span>
        </div>
        <p class="opacity-80">
          Срок: {{ formatDueDate(batchSummary.dueAt) }} · Всего экземпляров: {{ totalBatchCount }}
        </p>
        <ul class="flex flex-wrap gap-2">
          <li
            v-for="entry in BATCH_COUNT_LABELS"
            :key="entry.key"
            class="rounded border px-2 py-0.5 text-xs"
          >
            {{ entry.label }}: {{ batchSummary.counts[entry.key] ?? 0 }}
          </li>
        </ul>

        <div v-if="batchSummary.state !== 'cancel_requested'" class="space-y-2 border-t pt-2">
          <p class="text-xs opacity-75">
            Остановка отменяет только оставшиеся неподготовленные элементы. Уже полученные результаты сохраняются.
          </p>
          <input
            v-model="stopReason"
            data-personnel-stop-reason
            type="text"
            maxlength="512"
            placeholder="Причина остановки оставшихся"
            class="w-full max-w-md rounded border px-2 py-1 text-sm"
          />
          <label class="flex items-center gap-2 text-xs">
            <input v-model="stopConfirmed" data-personnel-stop-confirm type="checkbox" />
            <span>Подтверждаю остановку оставшихся элементов группы</span>
          </label>
          <button
            type="button"
            data-personnel-batch-stop
            class="rounded border px-3 py-1 text-sm"
            :disabled="!canStopBatch"
            @click="void stopBatch()"
          >
            {{ batchStopping ? 'Остановка...' : 'Остановить оставшиеся' }}
          </button>
        </div>
      </template>
    </section>

    <p v-if="!errorMessage && loading" class="text-sm opacity-75">Загрузка...</p>
    <p v-else-if="!errorMessage && !forbidden && filteredItems.length === 0" class="text-sm opacity-75">
      Записей по выбранному фильтру нет.
    </p>

    <ul v-else-if="!forbidden && filteredItems.length > 0" class="divide-y rounded border">
      <li
        v-for="item in filteredItems"
        :key="item.id"
        :data-personnel-case="item.id"
        class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm"
      >
        <div class="flex flex-wrap items-center gap-2">
          <button
            type="button"
            :data-personnel-case-open="item.id"
            class="font-mono underline-offset-2 hover:underline"
            @click="void selectCase(item.id)"
          >
            {{ item.id }}
          </button>
          <span class="rounded border px-1.5 py-0.5 text-xs">
            {{ item.batchRef ? 'Группа' : 'Личный экземпляр' }}
          </span>
        </div>
        <div class="flex items-center gap-3">
          <span>{{ formatStateLabel(item.state) }}</span>
          <span class="text-xs opacity-65">v{{ item.version }}</span>
        </div>
      </li>
    </ul>

    <section
      v-if="!forbidden && (caseLoading || caseError || selectedCase)"
      data-personnel-case-detail
      class="space-y-2 rounded border p-3 text-sm"
    >
      <p v-if="caseLoading" class="opacity-75">Загрузка карточки дела...</p>
      <p v-if="caseError" role="alert" class="text-red-600">{{ caseError }}</p>
      <template v-if="!caseLoading && selectedCase">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <h2 class="font-semibold">
            Карточка: <span class="font-mono">{{ selectedCase.id }}</span>
          </h2>
          <span>{{ formatStateLabel(selectedCase.state) }} · v{{ selectedCase.version }}</span>
        </div>
        <p class="text-xs opacity-80">
          Тип: {{ selectedCase.batchRef ? `Экземпляр группы (${selectedCase.batchRef})` : 'Личный экземпляр сотрудника' }}
        </p>
        <div class="flex flex-wrap gap-2 pt-1">
          <button
            v-if="selectedCase.availableActions.includes('save_draft')"
            type="button"
            data-personnel-draft-edit
            class="rounded border px-3 py-1 text-sm"
            :disabled="caseBusy"
            @click="openWizard('draft', $event, { caseId: selectedCase.id, version: selectedCase.version })"
          >
            Редактировать черновик
          </button>
          <button
            v-if="selectedCase.availableActions.includes('confirm_draft')"
            type="button"
            data-personnel-draft-confirm
            class="rounded border px-3 py-1 text-sm font-medium"
            :disabled="caseBusy"
            @click="void decideDraft('confirm')"
          >
            Подтвердить к запуску
          </button>
          <button
            v-if="selectedCase.availableActions.includes('cancel_draft')"
            type="button"
            data-personnel-draft-cancel
            class="rounded border px-3 py-1 text-sm"
            :disabled="caseBusy"
            @click="void decideDraft('cancel')"
          >
            Отменить черновик
          </button>
        </div>
        <p v-if="selectedCase.availableActions.includes('confirm_draft')" class="text-xs opacity-75">
          Подтверждение черновика фиксирует намерение запуска процесса и не заменяет подпись.
        </p>
      </template>
    </section>

    <PersonnelWizard
      v-if="wizardOpen"
      :mode="wizardMode"
      :draft-case-id="editingDraft?.caseId"
      :initial-version="editingDraft?.version"
      @close="closeWizard"
      @submitted="handleWizardSubmitted"
    />

    <ProviderSettings
      v-if="providerSettingsOpen"
      @close="closeProviderSettings"
    />
  </section>
</template>
