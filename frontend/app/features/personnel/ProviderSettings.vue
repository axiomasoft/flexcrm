<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import {
  SIGNING_API_PREFIX,
  createSigningIdempotencyKey,
  formatAttemptStateLabel,
  isAttemptCancellable,
  isAttemptReconcilable,
  isAttemptUncertainOrConflict,
  isSigningAbortError,
  isSigningApiConfigured,
  isValidUuid,
  signingApiFetch,
  type SigningHttpError,
} from '~/composables/requests/signingRequest'
import { useSessionStore } from '~/stores/session.store'

export type SigningSimulatorProvider = 'simulator' | 'goskey_simulator'

export type SimulatorScenario =
  | 'success'
  | 'refused'
  | 'uncertain'
  | 'expired'
  | 'conflict'
  | 'forbidden'

export type SimulatorAttemptState =
  | 'sent'
  | 'uncertain'
  | 'confirmed'
  | 'refused'
  | 'expired'
  | 'cancelled'
  | 'conflict'

export interface SigningProfileItem {
  profileRef: string
  legalEntityRef: string
  provider: SigningSimulatorProvider
  providerScopeKey?: string
  profileVersion: number
  state?: string
  validFrom?: string
  retiredAt?: string | null
  representativeRef?: string
  isLocalMock?: boolean
}

export interface SimulatorAttemptRecord {
  attemptRef: string
  operationId: string
  idempotencyKey: string
  requestSignature: string
  documentTitle: string
  legalEntityRef: string
  representativeRef: string
  lockedProvider: SigningSimulatorProvider
  lockedProfileRef: string
  lockedProfileVersion: number
  scenario: SimulatorScenario
  processDueAt: string
  providerExpiresAt: string
  state: SimulatorAttemptState
  returnedFromApp: boolean
  reconcileCount: number
  lastReconcileKey: string | null
  lastNote: string
  createdAt: string
  updatedAt: string
}

const SCENARIO_OPTIONS: Array<{
  value: SimulatorScenario
  label: string
  description: string
}> = [
  {
    value: 'success',
    label: 'Успех (синтетическое подтверждение)',
    description: 'После сверки имитатор вернёт синтетический статус «Подтверждено» без юридической силы.',
  },
  {
    value: 'refused',
    label: 'Отказ подписания',
    description: 'Имитирует отказ пользователя во внешнем приложении при сверке результата.',
  },
  {
    value: 'uncertain',
    label: 'Неизвестный результат (uncertain)',
    description: 'Потеря ответа: попытка остаётся в состоянии ожидания до повторной сверки.',
  },
  {
    value: 'expired',
    label: 'Истечение окна операции',
    description: 'Срок операции во внешнем приложении истёк независимо от срока всего процесса.',
  },
  {
    value: 'conflict',
    label: 'Конфликт терминальных статусов',
    description: 'Расхождение ответов имитатора: требуется ручная проверка, автозавершения нет.',
  },
  {
    value: 'forbidden',
    label: 'Нет доступа / посторонний (403)',
    description: 'Проверка отказа fail-closed: доступ закрыт, чужие данные не отображаются.',
  },
]

const PROVIDER_LABELS: Record<SigningSimulatorProvider, string> = {
  goskey_simulator: 'Госключ (имитатор)',
  simulator: 'Базовый имитатор',
}

const emit = defineEmits<{
  (e: 'close'): void
  (e: 'saved', profile: SigningProfileItem): void
}>()

const session = useSessionStore()

const activeTab = ref<'settings' | 'simulator'>('settings')

// Settings state
const legalEntityRef = ref('')
const provider = ref<SigningSimulatorProvider>('goskey_simulator')
const simulatorScenario = ref('goskey-synthetic-happy-path')
const representativeRef = ref('')
const expectedVersion = ref(0)
const profiles = ref<SigningProfileItem[]>([])
const loading = ref(false)
const saving = ref(false)
const forbidden = ref(false)
const apiDisconnected = ref(false)
const errorMessage = ref<string | null>(null)
const noticeMessage = ref<string | null>(null)

const saveIntent = ref<{ key: string; signature: string; validFrom: string } | null>(null)

// Simulator state (purely local mockup — zero real provider or Goskey calls)
const simDocumentTitle = ref('Кадровый приказ №17 (макет)')
const simScenario = ref<SimulatorScenario>('success')
const simProcessDueAt = ref('2026-12-31T18:00')
const simProviderExpiresAt = ref('2026-12-23T12:00')
const simSelectedProfileRef = ref('')
const attempts = ref<SimulatorAttemptRecord[]>([])
const activeAttemptRef = ref<string | null>(null)
const simNotice = ref<string | null>(null)
const simError = ref<string | null>(null)
const launchIntent = ref<{ key: string; signature: string } | null>(null)

let scopeGeneration = 0
let listAbort: AbortController | null = null
let saveAbort: AbortController | null = null

const profilesApiPath = `${SIGNING_API_PREFIX}/profiles`
const scopeKey = computed(() => JSON.stringify(session.queryScope))

const readinessLabel = computed(() => {
  if (forbidden.value) return 'Доступ запрещён (403)'
  if (apiDisconnected.value) return 'Локальный имитатор (без подключения к API)'
  if (profiles.value.length > 0) return 'Готов к имитации (профиль зарегистрирован)'
  return 'Ожидает настройки профиля имитатора'
})

const selectedProfile = computed<SigningProfileItem | null>(() => {
  if (simSelectedProfileRef.value) {
    const found = profiles.value.find((p) => p.profileRef === simSelectedProfileRef.value)
    if (found) return found
  }
  return profiles.value[0] ?? null
})

const activeAttempt = computed<SimulatorAttemptRecord | null>(() => {
  if (!activeAttemptRef.value) return attempts.value[0] ?? null
  return attempts.value.find((a) => a.attemptRef === activeAttemptRef.value) ?? attempts.value[0] ?? null
})

const profileChangedSinceAttempt = computed(() => {
  const attempt = activeAttempt.value
  const current = selectedProfile.value
  if (!attempt || !current) return false
  return (
    attempt.lockedProfileRef !== current.profileRef ||
    attempt.lockedProfileVersion !== current.profileVersion ||
    attempt.lockedProvider !== current.provider
  )
})

const currentLaunchSignature = computed(() =>
  JSON.stringify({
    documentTitle: simDocumentTitle.value.trim(),
    legalEntityRef: (selectedProfile.value?.legalEntityRef ?? legalEntityRef.value).trim().toLowerCase(),
    representativeRef: (representativeRef.value || selectedProfile.value?.representativeRef || '').trim().toLowerCase(),
    provider: selectedProfile.value?.provider ?? provider.value,
    profileRef: selectedProfile.value?.profileRef ?? 'local-default',
    profileVersion: selectedProfile.value?.profileVersion ?? expectedVersion.value,
    scenario: simScenario.value,
    processDueAt: simProcessDueAt.value,
    providerExpiresAt: simProviderExpiresAt.value,
  }),
)

const isRetrySameLaunch = computed(
  () => launchIntent.value !== null && launchIntent.value.signature === currentLaunchSignature.value,
)

function formatProviderLabel(value: SigningSimulatorProvider): string {
  return PROVIDER_LABELS[value] ?? value
}

function getSaveIdempotencyMeta(signature: string): { key: string; validFrom: string } {
  if (saveIntent.value && saveIntent.value.signature === signature) {
    return { key: saveIntent.value.key, validFrom: saveIntent.value.validFrom }
  }
  const meta = {
    key: createSigningIdempotencyKey('signing-profile'),
    signature,
    validFrom: new Date().toISOString(),
  }
  saveIntent.value = meta
  return { key: meta.key, validFrom: meta.validFrom }
}

function getLaunchIdempotencyKey(signature: string): { key: string; reused: boolean } {
  if (launchIntent.value && launchIntent.value.signature === signature) {
    return { key: launchIntent.value.key, reused: true }
  }
  const key = createSigningIdempotencyKey('sim-launch')
  launchIntent.value = { key, signature }
  return { key, reused: false }
}

function abortInFlight(): void {
  listAbort?.abort()
  listAbort = null
  saveAbort?.abort()
  saveAbort = null
}

function failClosedForForbidden(message: string): void {
  abortInFlight()
  forbidden.value = true
  profiles.value = []
  attempts.value = []
  activeAttemptRef.value = null
  simSelectedProfileRef.value = ''
  saveIntent.value = null
  launchIntent.value = null
  noticeMessage.value = null
  simNotice.value = null
  simError.value = message
  errorMessage.value = message
}

function resetStateForScopeChange(): void {
  abortInFlight()
  scopeGeneration += 1
  loading.value = false
  saving.value = false
  forbidden.value = false
  apiDisconnected.value = false
  errorMessage.value = null
  noticeMessage.value = null
  profiles.value = []
  legalEntityRef.value = ''
  representativeRef.value = ''
  expectedVersion.value = 0
  provider.value = 'goskey_simulator'
  simulatorScenario.value = 'goskey-synthetic-happy-path'
  saveIntent.value = null

  simDocumentTitle.value = 'Кадровый приказ №17 (макет)'
  simScenario.value = 'success'
  simProcessDueAt.value = '2026-12-31T18:00'
  simProviderExpiresAt.value = '2026-12-23T12:00'
  simSelectedProfileRef.value = ''
  attempts.value = []
  activeAttemptRef.value = null
  simNotice.value = null
  simError.value = null
  launchIntent.value = null
}

function isHttpError(err: unknown): err is SigningHttpError {
  return typeof err === 'object' && err !== null && 'status' in err && typeof (err as { status?: unknown }).status === 'number'
}

async function loadProfiles(): Promise<void> {
  if (!isSigningApiConfigured()) {
    apiDisconnected.value = true
    errorMessage.value = null
    return
  }

  apiDisconnected.value = false
  listAbort?.abort()
  const controller = new AbortController()
  listAbort = controller
  const generation = scopeGeneration
  const requestScope = scopeKey.value

  const trimmedEntity = legalEntityRef.value.trim()
  if (trimmedEntity !== '' && !isValidUuid(trimmedEntity)) {
    errorMessage.value = 'Укажите корректный UUID юридического лица для фильтрации профилей.'
    return
  }

  loading.value = true
  errorMessage.value = null
  try {
    const payload = await signingApiFetch<{ items?: SigningProfileItem[] }>(session, profilesApiPath, {
      method: 'GET',
      query: {
        limit: 25,
        legalEntityRef: trimmedEntity !== '' ? trimmedEntity.toLowerCase() : undefined,
      },
      signal: controller.signal,
      fallbackError: 'Не удалось загрузить профили провайдера.',
    })
    if (generation !== scopeGeneration || scopeKey.value !== requestScope || controller.signal.aborted) {
      return
    }
    forbidden.value = false
    profiles.value = Array.isArray(payload.items) ? payload.items : []
    if (!simSelectedProfileRef.value && profiles.value.length > 0) {
      simSelectedProfileRef.value = profiles.value[0]!.profileRef
    }
  } catch (err) {
    if (isSigningAbortError(err, controller.signal) || generation !== scopeGeneration || scopeKey.value !== requestScope) {
      return
    }
    if (isHttpError(err) && err.status === 403) {
      failClosedForForbidden('Доступ к настройкам провайдера и имитатору подписи закрыт для текущей роли (403).')
      return
    }
    if (isHttpError(err)) {
      errorMessage.value = err.message
    } else {
      errorMessage.value = 'Ошибка сети при загрузке профилей провайдера. Повторите попытку.'
    }
    profiles.value = []
  } finally {
    if (listAbort === controller) listAbort = null
    if (generation === scopeGeneration && scopeKey.value === requestScope) {
      loading.value = false
    }
  }
}

async function saveProfile(): Promise<void> {
  if (forbidden.value || saving.value) return

  errorMessage.value = null
  noticeMessage.value = null

  const trimmedEntity = legalEntityRef.value.trim()
  if (!isValidUuid(trimmedEntity)) {
    errorMessage.value = 'Укажите корректный UUID юридического лица.'
    return
  }

  const trimmedRepresentative = representativeRef.value.trim()
  if (trimmedRepresentative !== '' && !isValidUuid(trimmedRepresentative)) {
    errorMessage.value = 'Укажите корректный UUID представителя организации или оставьте поле пустым.'
    return
  }

  const trimmedScenario = simulatorScenario.value.trim()
  if (!trimmedScenario || `simulator:${trimmedScenario}`.length > 128) {
    errorMessage.value = 'Название синтетического сценария должно быть непустым и не длиннее 118 символов.'
    return
  }

  if (!Number.isInteger(expectedVersion.value) || expectedVersion.value < 0) {
    errorMessage.value = 'Ожидаемая версия профиля должна быть целым неотрицательным числом.'
    return
  }

  const normalizedEntity = trimmedEntity.toLowerCase()
  const signature = JSON.stringify({
    legalEntityRef: normalizedEntity,
    provider: provider.value,
    simulatorScenario: trimmedScenario,
    expectedVersion: expectedVersion.value,
  })
  const { key: idempotencyKey, validFrom } = getSaveIdempotencyMeta(signature)

  // Mock / disconnected mode: pure local in-memory profile versioning without network fetch
  if (!isSigningApiConfigured()) {
    apiDisconnected.value = true
    const latest = profiles.value
      .filter((p) => p.legalEntityRef === normalizedEntity && p.provider === provider.value)
      .reduce((max, p) => Math.max(max, p.profileVersion), 0)
    if (latest !== expectedVersion.value) {
      errorMessage.value = `Конфликт версии профиля (409): ожидалась v${expectedVersion.value}, текущая v${latest}. Введённые данные сохранены.`
      return
    }
    const created: SigningProfileItem = {
      profileRef: createSigningIdempotencyKey('local-profile'),
      legalEntityRef: normalizedEntity,
      provider: provider.value,
      providerScopeKey: `simulator:${trimmedScenario}`,
      profileVersion: latest + 1,
      state: 'local_mock',
      validFrom,
      retiredAt: null,
      representativeRef: trimmedRepresentative.toLowerCase() || undefined,
      isLocalMock: true,
    }
    profiles.value = [created, ...profiles.value]
    if (!simSelectedProfileRef.value) {
      simSelectedProfileRef.value = created.profileRef
    }
    expectedVersion.value = created.profileVersion
    saveIntent.value = null
    noticeMessage.value = `Локально (макет) создана неизменяемая версия профиля v${created.profileVersion}. Существующие попытки не переназначаются.`
    emit('saved', created)
    return
  }

  saveAbort?.abort()
  const controller = new AbortController()
  saveAbort = controller
  const generation = scopeGeneration
  const requestScope = scopeKey.value

  saving.value = true
  try {
    const created = await signingApiFetch<SigningProfileItem>(session, profilesApiPath, {
      method: 'POST',
      idempotencyKey,
      signal: controller.signal,
      body: {
        legalEntityRef: normalizedEntity,
        provider: provider.value,
        simulatorScenario: trimmedScenario,
        validFrom,
        expectedVersion: expectedVersion.value,
      },
      fallbackError: 'Сохранение профиля отклонено.',
    })
    if (generation !== scopeGeneration || scopeKey.value !== requestScope || controller.signal.aborted) {
      return
    }
    saveIntent.value = null
    noticeMessage.value = `Создана неизменяемая версия профиля v${created.profileVersion}. Существующие отправки не переносятся.`
    emit('saved', created)
    await loadProfiles()
  } catch (err) {
    if (isSigningAbortError(err, controller.signal) || generation !== scopeGeneration || scopeKey.value !== requestScope) {
      return
    }
    if (isHttpError(err) && err.status === 403) {
      failClosedForForbidden('Доступ к сохранению профиля провайдера закрыт для текущей роли (403).')
      return
    }
    if (isHttpError(err)) {
      errorMessage.value = err.message
    } else {
      errorMessage.value = 'Ошибка сети при сохранении профиля провайдера. Введённые данные сохранены.'
    }
  } finally {
    if (saveAbort === controller) saveAbort = null
    if (generation === scopeGeneration && scopeKey.value === requestScope) {
      saving.value = false
    }
  }
}

function launchSimulatorAttempt(): void {
  if (forbidden.value) return

  simError.value = null
  simNotice.value = null

  if (!simDocumentTitle.value.trim()) {
    simError.value = 'Укажите название документа для запуска имитатора.'
    return
  }

  if (simScenario.value === 'forbidden') {
    failClosedForForbidden('Доступ к запуску имитатора подписи закрыт для текущей роли (403).')
    return
  }

  const signature = currentLaunchSignature.value
  const { key: idempotencyKey, reused } = getLaunchIdempotencyKey(signature)

  if (reused) {
    const existing = attempts.value.find((item) => item.idempotencyKey === idempotencyKey)
    if (existing) {
      activeAttemptRef.value = existing.attemptRef
      simNotice.value = `Повтор отправки с тем же Idempotency-Key (${idempotencyKey}) — дубликат попытки не создан.`
      return
    }
  }

  const now = new Date().toISOString()
  const lockedProfile = selectedProfile.value
  const attempt: SimulatorAttemptRecord = {
    attemptRef: createSigningIdempotencyKey('sim-attempt'),
    operationId: createSigningIdempotencyKey('sim-op'),
    idempotencyKey,
    requestSignature: signature,
    documentTitle: simDocumentTitle.value.trim(),
    legalEntityRef: (lockedProfile?.legalEntityRef ?? legalEntityRef.value.trim()) || 'не указано (макет)',
    representativeRef: (representativeRef.value.trim() || lockedProfile?.representativeRef) ?? 'не указан (макет)',
    lockedProvider: lockedProfile?.provider ?? provider.value,
    lockedProfileRef: lockedProfile?.profileRef ?? 'local-default',
    lockedProfileVersion: lockedProfile?.profileVersion ?? expectedVersion.value,
    scenario: simScenario.value,
    processDueAt: simProcessDueAt.value || 'не задан',
    providerExpiresAt: simProviderExpiresAt.value || 'не задан',
    state: 'sent',
    returnedFromApp: false,
    reconcileCount: 0,
    lastReconcileKey: null,
    lastNote: 'Попытка отправлена в локальный имитатор. Статус не подтверждён до сверки.',
    createdAt: now,
    updatedAt: now,
  }

  attempts.value = [attempt, ...attempts.value]
  activeAttemptRef.value = attempt.attemptRef
  simNotice.value = `Переход в имитатор запущен (макет, без реального Госключа). Idempotency-Key: ${idempotencyKey}`
}

function startNewAttemptIntent(): void {
  launchIntent.value = null
  simNotice.value = 'Подготовлен новый ключ идемпотентности для следующей попытки.'
  simError.value = null
}

function simulateReturnFromApp(attemptRef: string): void {
  const attempt = attempts.value.find((item) => item.attemptRef === attemptRef)
  if (!attempt || forbidden.value) return
  if (attempt.state !== 'sent' && attempt.state !== 'uncertain') return

  attempt.returnedFromApp = true
  attempt.state = 'uncertain'
  attempt.updatedAt = new Date().toISOString()
  attempt.lastNote = 'Пользователь вернулся из приложения-имитатора. Результат неизвестен (uncertain) до выполнения сверки.'
  simNotice.value = 'Возврат из имитатора сам по себе не подтверждает подпись — выполните сверку статуса.'
  simError.value = null
}

function reconcileAttempt(attemptRef: string): void {
  const attempt = attempts.value.find((item) => item.attemptRef === attemptRef)
  if (!attempt || forbidden.value) return
  if (!isAttemptReconcilable(attempt.state)) return

  const now = new Date().toISOString()
  const reconcileKey = attempt.lastReconcileKey ?? createSigningIdempotencyKey('sim-reconcile')
  attempt.lastReconcileKey = reconcileKey
  attempt.reconcileCount += 1
  attempt.updatedAt = now
  simError.value = null

  switch (attempt.scenario) {
    case 'success':
      attempt.state = 'confirmed'
      attempt.lastNote = 'Сверка завершена: получено синтетическое подтверждение (без юридической силы).'
      simNotice.value = 'Имитатор подтвердил синтетический сценарий. Юридическая подпись не создавалась.'
      break
    case 'refused':
      attempt.state = 'refused'
      attempt.lastNote = 'Сверка завершена: имитатор зафиксировал отказ подписания.'
      simNotice.value = 'Попытка завершена отказом (имитатор).'
      break
    case 'uncertain':
      attempt.state = 'uncertain'
      attempt.lastNote = `Попытка #${attempt.reconcileCount}: ответ имитатора потерян, результат остаётся ожидающим (uncertain).`
      simNotice.value = 'Ответ всё ещё не получен — статус остаётся «Ожидает сверки» (uncertain). Не считайте документ подписанным.'
      break
    case 'expired':
      attempt.state = 'expired'
      attempt.lastNote = 'Сверка завершена: окно операции во внешнем приложении истекло (срок процесса не изменён).'
      simNotice.value = 'Окно операции имитатора истекло. Срок процесса учитывается отдельно.'
      break
    case 'conflict':
      attempt.state = 'conflict'
      attempt.lastNote = 'Сверка выявила конфликт терминальных статусов — требуется ручная проверка.'
      simError.value = 'Конфликт статусов в имитаторе: автоматическое завершение заблокировано.'
      break
    case 'forbidden':
      failClosedForForbidden('Сверка отклонена: недостаточно прав (403).')
      break
  }
}

function expireAttemptWindow(attemptRef: string): void {
  const attempt = attempts.value.find((item) => item.attemptRef === attemptRef)
  if (!attempt || forbidden.value) return
  if (attempt.state !== 'sent' && attempt.state !== 'uncertain') return

  attempt.state = 'expired'
  attempt.updatedAt = new Date().toISOString()
  attempt.lastNote = 'Окно операции имитатора истекло независимо от срока всего процесса.'
  simNotice.value = 'Окно операции истекло. Можно начать новую попытку в рамках срока процесса.'
  simError.value = null
}

function cancelAttempt(attemptRef: string): void {
  const attempt = attempts.value.find((item) => item.attemptRef === attemptRef)
  if (!attempt || forbidden.value) return
  if (!isAttemptCancellable(attempt.state)) return

  attempt.state = 'cancelled'
  attempt.updatedAt = new Date().toISOString()
  attempt.lastNote = 'Попытка отменена локально в имитаторе.'
  simNotice.value = 'Попытка отменена (имитатор).'
  simError.value = null
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    event.preventDefault()
    emit('close')
  }
}

watch(scopeKey, () => {
  resetStateForScopeChange()
  void loadProfiles()
})

onMounted(() => {
  window.addEventListener('keydown', onKeydown)
  void loadProfiles()
})

onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKeydown)
  abortInFlight()
})
</script>

<template>
  <div
    role="dialog"
    aria-modal="true"
    aria-labelledby="provider-settings-title"
    data-provider-settings
    class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-3 sm:p-4"
  >
    <div class="max-h-[90vh] w-full max-w-2xl space-y-4 overflow-y-auto rounded-lg border bg-white p-4 shadow-lg sm:p-5 dark:bg-neutral-900">
      <header class="flex items-start justify-between gap-3">
        <div class="space-y-1">
          <div class="flex flex-wrap items-center gap-2">
            <h2 id="provider-settings-title" class="text-lg font-semibold">
              Настройки провайдера и Госключ на имитаторе
            </h2>
            <span
              data-mockup-badge
              class="rounded border border-amber-400 bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-800 dark:border-amber-600 dark:bg-amber-950/40 dark:text-amber-200"
            >
              Макет · имитатор / без реального провайдера и Госключа
            </span>
          </div>
          <p data-simulator-boundary-notice class="text-xs text-amber-700 dark:text-amber-300">
            Макет · имитатор / без реального провайдера и Госключа. Реальные подписи не запрашиваются и юридический результат не выдаётся. Смена провайдера не переназначает уже начатый экземпляр.
          </p>
        </div>
        <button
          type="button"
          data-provider-settings-close
          class="min-h-8 shrink-0 rounded border px-2.5 py-1 text-xs"
          @click="emit('close')"
        >
          Закрыть
        </button>
      </header>

      <div
        data-provider-readiness
        class="flex flex-wrap items-center justify-between gap-2 rounded border bg-neutral-50 px-3 py-2 text-xs dark:bg-neutral-800/50"
      >
        <span>
          <strong>Готовность:</strong> {{ readinessLabel }}
        </span>
        <span class="font-mono opacity-75">
          {{ apiDisconnected ? 'Локальный режим' : 'API с контекстом' }}
        </span>
      </div>

      <p
        v-if="forbidden"
        role="alert"
        data-provider-forbidden
        class="rounded border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-800 dark:bg-red-950/40 dark:text-red-300"
      >
        {{ errorMessage || 'Доступ к настройкам провайдера и имитатору подписи закрыт для текущей роли (403).' }}
      </p>

      <template v-else>
        <nav role="tablist" aria-label="Разделы настроек провайдера" class="flex gap-2 border-b pb-2">
          <button
            type="button"
            role="tab"
            :aria-selected="activeTab === 'settings'"
            data-provider-tab="settings"
            class="min-h-9 rounded border px-3 py-1 text-xs font-medium"
            :class="activeTab === 'settings' ? 'bg-neutral-900 text-white dark:bg-white dark:text-neutral-900' : ''"
            @click="activeTab = 'settings'"
          >
            Профили провайдера
          </button>
          <button
            type="button"
            role="tab"
            :aria-selected="activeTab === 'simulator'"
            data-provider-tab="simulator"
            class="min-h-9 rounded border px-3 py-1 text-xs font-medium"
            :class="activeTab === 'simulator' ? 'bg-neutral-900 text-white dark:bg-white dark:text-neutral-900' : ''"
            @click="activeTab = 'simulator'"
          >
            Имитатор перехода и сверки
            <span v-if="attempts.length > 0" class="ml-1 opacity-75">({{ attempts.length }})</span>
          </button>
        </nav>

        <!-- Settings Tab -->
        <section v-show="activeTab === 'settings'" class="space-y-4">
          <form class="space-y-3" @submit.prevent="void saveProfile()">
            <label class="block text-sm">
              <span>Юридическое лицо (UUID)</span>
              <input
                v-model="legalEntityRef"
                data-provider-legal-entity
                type="text"
                required
                placeholder="00000000-0000-7000-8000-000000000057"
                class="mt-1 w-full rounded border px-2 py-1.5 font-mono text-sm"
              />
            </label>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <label class="block text-sm">
                <span>Провайдер (только имитатор)</span>
                <select
                  v-model="provider"
                  data-provider-select
                  class="mt-1 w-full rounded border px-2 py-1.5 text-sm"
                >
                  <option value="goskey_simulator">Госключ (имитатор)</option>
                  <option value="simulator">Базовый имитатор</option>
                </select>
              </label>

              <label class="block text-sm">
                <span>Ожидаемая версия профиля</span>
                <input
                  v-model.number="expectedVersion"
                  data-provider-expected-version
                  type="number"
                  min="0"
                  required
                  class="mt-1 w-full rounded border px-2 py-1.5 text-sm"
                />
              </label>
            </div>

            <label class="block text-sm">
              <span>Представитель организации (UUID)</span>
              <input
                v-model="representativeRef"
                data-provider-representative
                type="text"
                placeholder="00000000-0000-7000-8000-000000000101"
                class="mt-1 w-full rounded border px-2 py-1.5 font-mono text-sm"
              />
            </label>

            <label class="block text-sm">
              <span>Синтетический сценарий</span>
              <input
                v-model="simulatorScenario"
                data-provider-scenario
                type="text"
                required
                class="mt-1 w-full rounded border px-2 py-1.5 text-sm"
              />
            </label>

            <div class="flex flex-wrap items-center justify-end gap-2 pt-1">
              <button
                type="button"
                class="min-h-9 rounded border px-3 py-1.5 text-sm"
                @click="emit('close')"
              >
                Отмена
              </button>
              <button
                type="submit"
                :disabled="saving"
                data-provider-save
                class="min-h-9 rounded border px-3 py-1.5 text-sm font-medium"
              >
                {{ saving ? 'Сохранение...' : 'Сохранить версию профиля' }}
              </button>
            </div>
          </form>

          <p v-if="errorMessage" role="alert" data-provider-error class="text-sm text-red-600 dark:text-red-400">
            {{ errorMessage }}
          </p>
          <p v-if="noticeMessage" role="status" data-provider-notice class="text-sm text-emerald-700 dark:text-emerald-300">
            {{ noticeMessage }}
          </p>

          <section class="space-y-2 border-t pt-3">
            <div class="flex items-center justify-between gap-2">
              <h3 class="text-sm font-medium">Зарегистрированные версии профилей</h3>
              <button
                v-if="!apiDisconnected"
                type="button"
                :disabled="loading"
                data-provider-reload
                class="rounded border px-2 py-0.5 text-xs"
                @click="void loadProfiles()"
              >
                Обновить
              </button>
            </div>
            <p v-if="apiDisconnected" data-provider-disconnected class="text-xs opacity-75">
              Режим макета: сервис профилей не подключён — сетевые запросы не выполняются. Созданные версии хранятся только локально.
            </p>
            <p v-if="loading" class="text-xs opacity-75">Загрузка профилей...</p>
            <p v-else-if="profiles.length === 0" class="text-xs opacity-75">
              Профили имитатора не найдены.
            </p>
            <ul v-else class="divide-y rounded border text-xs">
              <li
                v-for="item in profiles"
                :key="item.profileRef"
                :data-profile-item="item.profileRef"
                class="flex flex-col gap-1 px-2.5 py-2 sm:flex-row sm:items-center sm:justify-between"
              >
                <div class="space-y-0.5">
                  <div class="font-mono font-medium">
                    {{ formatProviderLabel(item.provider) }} ({{ item.provider }}) · v{{ item.profileVersion }}
                    <span v-if="item.isLocalMock" class="ml-1 rounded border px-1 py-0.2 text-[10px]">макет</span>
                    <span v-if="item.retiredAt" class="ml-1 text-amber-700 dark:text-amber-300">архивный</span>
                  </div>
                  <div v-if="item.providerScopeKey" class="font-mono opacity-70">
                    {{ item.providerScopeKey }}
                  </div>
                </div>
                <div class="flex items-center gap-2">
                  <span class="font-mono opacity-75">{{ item.legalEntityRef }}</span>
                  <button
                    type="button"
                    :data-select-profile="item.profileRef"
                    class="rounded border px-2 py-0.5 text-[11px]"
                    @click="simSelectedProfileRef = item.profileRef; activeTab = 'simulator'"
                  >
                    {{ simSelectedProfileRef === item.profileRef ? 'Выбран' : 'В имитатор' }}
                  </button>
                </div>
              </li>
            </ul>
          </section>
        </section>

        <!-- Simulator Tab -->
        <section v-show="activeTab === 'simulator'" data-simulator-panel class="space-y-4">
          <div class="rounded border border-amber-300 bg-amber-50/70 px-3 py-2 text-xs text-amber-900 dark:border-amber-700 dark:bg-amber-950/30 dark:text-amber-200">
            <strong>Переход во внешнее приложение (макет).</strong> Все действия выполняются локально в браузере без обращения к реальному провайдеру или Госключу.
          </div>

          <div class="space-y-3">
            <label class="block text-sm">
              <span>Документ (синтетический экземпляр)</span>
              <input
                v-model="simDocumentTitle"
                data-simulator-document
                type="text"
                class="mt-1 w-full rounded border px-2 py-1.5 text-sm"
              />
            </label>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <label class="block text-sm">
                <span>Срок процесса</span>
                <input
                  v-model="simProcessDueAt"
                  data-simulator-process-due
                  type="datetime-local"
                  class="mt-1 w-full rounded border px-2 py-1.5 text-sm"
                />
              </label>

              <label class="block text-sm">
                <span>Окно операции имитатора</span>
                <input
                  v-model="simProviderExpiresAt"
                  data-simulator-provider-expires
                  type="datetime-local"
                  class="mt-1 w-full rounded border px-2 py-1.5 text-sm"
                />
              </label>
            </div>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <label class="block text-sm">
                <span>Сценарий ответа имитатора</span>
                <select
                  v-model="simScenario"
                  data-simulator-scenario
                  class="mt-1 w-full rounded border px-2 py-1.5 text-sm"
                >
                  <option
                    v-for="opt in SCENARIO_OPTIONS"
                    :key="opt.value"
                    :value="opt.value"
                  >
                    {{ opt.label }}
                  </option>
                </select>
              </label>

              <div class="rounded border px-2.5 py-2 text-xs">
                <div class="font-medium">Профиль для новой попытки</div>
                <div class="mt-0.5 font-mono opacity-80" data-simulator-current-profile>
                  {{
                    selectedProfile
                      ? `${selectedProfile.provider} · v${selectedProfile.profileVersion}`
                      : `${provider} · v${expectedVersion} (локальный)`
                  }}
                </div>
              </div>
            </div>

            <p class="text-xs opacity-75">
              {{ SCENARIO_OPTIONS.find((opt) => opt.value === simScenario)?.description }}
            </p>

            <div class="flex flex-wrap items-center gap-2">
              <button
                type="button"
                data-simulator-launch
                class="min-h-9 rounded border px-3 py-1.5 text-sm font-medium"
                @click="launchSimulatorAttempt"
              >
                {{ isRetrySameLaunch ? 'Повторить отправку (тот же Idempotency-Key)' : 'Запустить переход в имитатор' }}
              </button>
              <button
                v-if="launchIntent"
                type="button"
                data-simulator-new-intent
                class="min-h-9 rounded border px-3 py-1.5 text-xs"
                @click="startNewAttemptIntent"
              >
                Новая попытка (новый ключ)
              </button>
            </div>
          </div>

          <p v-if="simError" role="alert" data-simulator-error class="text-sm text-red-600 dark:text-red-400">
            {{ simError }}
          </p>
          <p v-if="simNotice" role="status" data-simulator-notice class="text-sm text-emerald-700 dark:text-emerald-300">
            {{ simNotice }}
          </p>

          <p
            v-if="profileChangedSinceAttempt"
            role="status"
            data-simulator-profile-lock-notice
            class="rounded border border-sky-300 bg-sky-50 px-3 py-2 text-xs text-sky-900 dark:border-sky-700 dark:bg-sky-950/30 dark:text-sky-200"
          >
            Профиль провайдера изменён. Уже начатая попытка остаётся закреплённой за прежней версией ({{ activeAttempt?.lockedProvider }} · v{{ activeAttempt?.lockedProfileVersion }}).
          </p>

          <!-- Active attempt details -->
          <div
            v-if="activeAttempt"
            data-simulator-active-attempt
            class="space-y-2.5 rounded border p-3 text-xs"
          >
            <div class="flex flex-wrap items-center justify-between gap-2">
              <div class="font-medium">
                {{ activeAttempt.documentTitle }}
              </div>
              <span
                data-simulator-attempt-state
                class="rounded border px-2 py-0.5 font-medium"
                :class="
                  isAttemptUncertainOrConflict(activeAttempt.state)
                    ? 'border-amber-400 text-amber-800 dark:text-amber-300'
                    : activeAttempt.state === 'confirmed'
                      ? 'border-emerald-400 text-emerald-800 dark:text-emerald-300'
                      : activeAttempt.state === 'refused' || activeAttempt.state === 'expired'
                        ? 'border-red-400 text-red-700 dark:text-red-300'
                        : ''
                "
              >
                {{ formatAttemptStateLabel(activeAttempt.state) }}
              </span>
            </div>

            <dl class="grid grid-cols-1 gap-x-4 gap-y-1 sm:grid-cols-2">
              <div>
                <dt class="opacity-70">Закреплённый провайдер</dt>
                <dd class="font-mono" data-simulator-locked-profile>
                  {{ activeAttempt.lockedProvider }} · v{{ activeAttempt.lockedProfileVersion }}
                </dd>
              </div>
              <div>
                <dt class="opacity-70">Idempotency-Key</dt>
                <dd class="truncate font-mono" data-simulator-idempotency-key>
                  {{ activeAttempt.idempotencyKey }}
                </dd>
              </div>
              <div>
                <dt class="opacity-70">Срок процесса</dt>
                <dd class="font-mono">{{ activeAttempt.processDueAt }}</dd>
              </div>
              <div>
                <dt class="opacity-70">Окно операции имитатора</dt>
                <dd class="font-mono">{{ activeAttempt.providerExpiresAt }}</dd>
              </div>
              <div>
                <dt class="opacity-70">Operation ID</dt>
                <dd class="truncate font-mono">{{ activeAttempt.operationId }}</dd>
              </div>
              <div>
                <dt class="opacity-70">Сверок выполнено</dt>
                <dd class="font-mono" data-simulator-reconcile-count>{{ activeAttempt.reconcileCount }}</dd>
              </div>
            </dl>

            <p data-simulator-attempt-note class="opacity-85">{{ activeAttempt.lastNote }}</p>

            <div class="flex flex-wrap gap-2 pt-1">
              <button
                v-if="activeAttempt.state === 'sent' || activeAttempt.state === 'uncertain'"
                type="button"
                data-simulator-return
                class="min-h-8 rounded border px-2.5 py-1 text-xs"
                @click="simulateReturnFromApp(activeAttempt.attemptRef)"
              >
                Свернуть и вернуться
              </button>
              <button
                v-if="isAttemptReconcilable(activeAttempt.state)"
                type="button"
                data-simulator-reconcile
                class="min-h-8 rounded border px-2.5 py-1 text-xs font-medium"
                @click="reconcileAttempt(activeAttempt.attemptRef)"
              >
                Сверить статус
              </button>
              <button
                v-if="activeAttempt.state === 'sent' || activeAttempt.state === 'uncertain'"
                type="button"
                data-simulator-expire
                class="min-h-8 rounded border px-2.5 py-1 text-xs"
                @click="expireAttemptWindow(activeAttempt.attemptRef)"
              >
                Имитировать истечение окна
              </button>
              <button
                v-if="isAttemptCancellable(activeAttempt.state)"
                type="button"
                data-simulator-cancel
                class="min-h-8 rounded border px-2.5 py-1 text-xs"
                @click="cancelAttempt(activeAttempt.attemptRef)"
              >
                Отменить попытку
              </button>
            </div>
          </div>

          <!-- Attempt History -->
          <section class="space-y-2 border-t pt-3">
            <h3 class="text-sm font-medium">История попыток (макет)</h3>
            <p v-if="attempts.length === 0" class="text-xs opacity-75">
              Попыток пока нет. Запустите переход в имитатор выше.
            </p>
            <ul v-else class="divide-y rounded border text-xs">
              <li
                v-for="item in attempts"
                :key="item.attemptRef"
                :data-simulator-history-item="item.attemptRef"
                class="flex flex-col gap-1 px-2.5 py-2 sm:flex-row sm:items-center sm:justify-between"
              >
                <div class="space-y-0.5">
                  <button
                    type="button"
                    class="text-left font-medium underline-offset-2 hover:underline"
                    @click="activeAttemptRef = item.attemptRef"
                  >
                    {{ item.documentTitle }}
                  </button>
                  <div class="font-mono opacity-75">
                    {{ item.lockedProvider }} · v{{ item.lockedProfileVersion }} · ключ {{ item.idempotencyKey.slice(0, 12) }}…
                  </div>
                </div>
                <span class="font-medium">{{ formatAttemptStateLabel(item.state) }}</span>
              </li>
            </ul>
          </section>
        </section>
      </template>
    </div>
  </div>
</template>
