<script setup lang="ts">
import { computed, inject, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { routeLocationKey } from 'vue-router'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxEmptyState from '~/components/ui/FxEmptyState.vue'
import FxInput from '~/components/ui/FxInput.vue'
import FxPageHeader from '~/components/ui/FxPageHeader.vue'
import FxSurface from '~/components/ui/FxSurface.vue'
import { getRuntimeConfigSnapshot } from '~/core/api/clientSingleton'
import { useSessionStore } from '~/stores/session.store'
import RevisionSheet, { type SigningArtifactDetail } from './RevisionSheet.vue'
import {
  buildSigningContextHeaders,
  combineSigningSignals,
  isSigningAbortError,
  isValidUuid,
} from './signingRequest'

interface SigningSafeItem {
  artifactId: string
  nodeId: string
  revisionKind: 'file' | 'document'
  revisionRef: string
  state: 'sealed' | 'held'
  hold: boolean
  issuedAt: string
}

const props = withDefaults(
  defineProps<{
    envelopeRef?: string
    artifactId?: string
  }>(),
  {
    envelopeRef: '',
    artifactId: '',
  },
)

const STATE_LABELS: Record<string, string> = {
  sealed: 'Закреплено',
  held: 'На удержании',
}

const KIND_LABELS: Record<string, string> = {
  file: 'Файл',
  document: 'Документ',
}

const session = useSessionStore()
const injectedRoute = inject(routeLocationKey, null)

function readInitialQueryParam(key: string): string {
  const fromRoute = injectedRoute?.query?.[key]
  if (typeof fromRoute === 'string' && fromRoute.trim()) return fromRoute.trim()
  if (Array.isArray(fromRoute) && typeof fromRoute[0] === 'string' && fromRoute[0].trim()) {
    return fromRoute[0].trim()
  }
  if (typeof window !== 'undefined' && window.location.search) {
    const value = new URLSearchParams(window.location.search).get(key)
    if (value && value.trim()) return value.trim()
  }
  return ''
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

function apiUrl(path: string): string {
  const baseUrl = getRuntimeConfigSnapshot().apiBaseUrl.replace(/\/+$/, '')
  return `${baseUrl}${path}`
}

const initialEnvelopeRaw = (props.envelopeRef || readInitialQueryParam('envelopeRef')).trim()
const initialArtifactRaw = (props.artifactId || readInitialQueryParam('artifact') || readInitialQueryParam('artifactId')).trim()
const initialPartyRaw = readInitialQueryParam('partyId')

const linkedEnvelopeRef = ref(isValidUuid(initialEnvelopeRaw) ? initialEnvelopeRaw.toLowerCase() : '')
const deepLinkArtifactId = ref(isValidUuid(initialArtifactRaw) ? initialArtifactRaw.toLowerCase() : '')
const invalidDeepLinkNotice = ref(
  (initialEnvelopeRaw && !isValidUuid(initialEnvelopeRaw)) ||
    (initialArtifactRaw && !isValidUuid(initialArtifactRaw))
    ? 'Параметры ссылки из очереди содержат некорректный идентификатор и не были применены.'
    : '',
)

const partyId = ref(isValidUuid(initialPartyRaw) ? initialPartyRaw : '')
const revisionKindFilter = ref<'all' | 'file' | 'document'>('all')
const stateFilter = ref<'all' | 'sealed' | 'held'>('all')
const fromDate = ref('')
const untilDate = ref('')
const filterError = ref('')

const surfaceState = ref<'pending' | 'empty' | 'error' | 'ready'>('pending')
const errorMessage = ref('')
const items = ref<SigningSafeItem[]>([])
const nextCursor = ref<string | null>(null)
const loadingMore = ref(false)
const forbidden = ref(false)

const sheetOpen = ref(false)
const sheetBusy = ref(false)
const sheetError = ref('')
const downloadNotice = ref('')
const selectedArtifact = ref<SigningArtifactDetail | null>(null)
const verifiedArtifactId = ref<string | null>(null)
let lastTrigger: HTMLElement | null = null

const scopeKey = computed(() => JSON.stringify(session.queryScope))
let scopeGeneration = 0
let listAbort: AbortController | null = null
let sheetAbort: AbortController | null = null
let deepLinkHandled = false

const filteredItems = computed(() => {
  if (revisionKindFilter.value === 'all') return items.value
  return items.value.filter((item) => item.revisionKind === revisionKindFilter.value)
})

const hasActiveFilters = computed(() =>
  Boolean(
    partyId.value.trim() ||
      revisionKindFilter.value !== 'all' ||
      stateFilter.value !== 'all' ||
      fromDate.value.trim() ||
      untilDate.value.trim(),
  ),
)

const effectiveSheetEnvelopeRef = computed(() =>
  (selectedArtifact.value?.envelopeRef || linkedEnvelopeRef.value || '').trim(),
)

const isSelectedVerified = computed(() =>
  Boolean(
    selectedArtifact.value &&
      verifiedArtifactId.value === selectedArtifact.value.artifactId &&
      selectedArtifact.value.capabilities.includes('verify') &&
      selectedArtifact.value.artifactDigest?.trim(),
  ),
)

function buildQueryParams(): URLSearchParams {
  const params = new URLSearchParams()
  if (partyId.value.trim()) params.set('partyId', partyId.value.trim())
  if (stateFilter.value !== 'all') params.set('state', stateFilter.value)
  if (fromDate.value.trim()) params.set('from', fromDate.value.trim())
  if (untilDate.value.trim()) params.set('until', untilDate.value.trim())
  params.set('limit', '25')
  return params
}

function validateFilters(): string {
  const trimmedParty = partyId.value.trim()
  if (trimmedParty && !isValidUuid(trimmedParty)) {
    return 'Укажите корректный UUID стороны (partyId).'
  }
  const fromVal = fromDate.value.trim()
  const untilVal = untilDate.value.trim()
  if (fromVal && Number.isNaN(Date.parse(fromVal))) {
    return 'Некорректная дата начала периода (ожидается ISO-8601).'
  }
  if (untilVal && Number.isNaN(Date.parse(untilVal))) {
    return 'Некорректная дата окончания периода (ожидается ISO-8601).'
  }
  if (fromVal && untilVal && Date.parse(fromVal) > Date.parse(untilVal)) {
    return 'Дата начала периода не может быть позже даты окончания.'
  }
  return ''
}

function formatStateLabel(state: string): string {
  return STATE_LABELS[state] ?? state
}

function formatKindLabel(kind: string): string {
  return KIND_LABELS[kind] ?? kind
}

function syncSurfaceFromItems(): void {
  if (forbidden.value) {
    surfaceState.value = 'error'
    return
  }
  surfaceState.value = filteredItems.value.length > 0 ? 'ready' : 'empty'
}

function clearForForbidden(message: string): void {
  forbidden.value = true
  items.value = []
  nextCursor.value = null
  sheetOpen.value = false
  sheetBusy.value = false
  selectedArtifact.value = null
  verifiedArtifactId.value = null
  sheetError.value = ''
  downloadNotice.value = ''
  errorMessage.value = message
  surfaceState.value = 'error'
}

function resetStateForScopeChange(): void {
  listAbort?.abort()
  listAbort = null
  sheetAbort?.abort()
  sheetAbort = null
  scopeGeneration += 1
  forbidden.value = false
  errorMessage.value = ''
  filterError.value = ''
  items.value = []
  nextCursor.value = null
  loadingMore.value = false
  sheetOpen.value = false
  sheetBusy.value = false
  sheetError.value = ''
  downloadNotice.value = ''
  selectedArtifact.value = null
  verifiedArtifactId.value = null
  lastTrigger = null
  surfaceState.value = 'pending'
}

async function loadSafe(cursor?: string | null) {
  const validation = validateFilters()
  filterError.value = validation
  if (validation) {
    return
  }

  listAbort?.abort()
  const controller = new AbortController()
  listAbort = controller
  const gen = scopeGeneration
  const isPaging = Boolean(cursor)

  if (isPaging) {
    loadingMore.value = true
  } else {
    surfaceState.value = 'pending'
    nextCursor.value = null
  }
  errorMessage.value = ''

  try {
    const params = buildQueryParams()
    if (cursor) params.set('cursor', cursor)
    const response = await fetch(apiUrl(`/api/v1/files/signing/safe?${params.toString()}`), {
      cache: 'no-store',
      credentials: 'same-origin',
      redirect: 'error',
      headers: buildSigningContextHeaders(session),
      signal: combineSigningSignals(session, controller.signal),
    })
    if (gen !== scopeGeneration) return

    if (!response.ok) {
      if (response.status === 403) {
        clearForForbidden('Недостаточно прав для просмотра сейфа (403).')
        return
      }
      if (!isPaging) {
        items.value = []
        nextCursor.value = null
      }
      errorMessage.value =
        response.status === 401
          ? 'Сессия истекла. Выполните вход снова.'
          : response.status === 422
            ? 'Параметры фильтра не прошли проверку (422). Проверьте значения и повторите.'
            : 'Служба сейфа временно недоступна.'
      surfaceState.value = 'error'
      return
    }

    const payload = (await response.json()) as { items?: SigningSafeItem[]; nextCursor?: string | null }
    if (gen !== scopeGeneration) return
    forbidden.value = false
    const incoming = Array.isArray(payload.items) ? payload.items : []
    if (isPaging) {
      const seen = new Set(items.value.map((entry) => entry.artifactId))
      items.value = [...items.value, ...incoming.filter((entry) => !seen.has(entry.artifactId))]
    } else {
      items.value = incoming
    }
    nextCursor.value = payload.nextCursor ?? null
    syncSurfaceFromItems()
  } catch (err) {
    if (gen !== scopeGeneration || isSigningAbortError(err, controller.signal)) return
    if (!isPaging) {
      items.value = []
      nextCursor.value = null
    }
    errorMessage.value = 'Не удалось загрузить список документов сейфа.'
    surfaceState.value = 'error'
  } finally {
    if (gen === scopeGeneration) {
      loadingMore.value = false
    }
  }
}

function resetFilters(): void {
  partyId.value = ''
  revisionKindFilter.value = 'all'
  stateFilter.value = 'all'
  fromDate.value = ''
  untilDate.value = ''
  filterError.value = ''
  void loadSafe()
}

async function openArtifactById(artifactId: string, trigger?: HTMLElement | null) {
  if (!isValidUuid(artifactId)) return
  sheetAbort?.abort()
  const controller = new AbortController()
  sheetAbort = controller
  const gen = scopeGeneration

  lastTrigger = trigger ?? null
  sheetBusy.value = true
  sheetError.value = ''
  downloadNotice.value = ''
  selectedArtifact.value = null
  verifiedArtifactId.value = null
  sheetOpen.value = true
  try {
    const response = await fetch(
      apiUrl(`/api/v1/files/signing/safe/${encodeURIComponent(artifactId)}`),
      {
        cache: 'no-store',
        credentials: 'same-origin',
        redirect: 'error',
        headers: buildSigningContextHeaders(session),
        signal: combineSigningSignals(session, controller.signal),
      },
    )
    if (gen !== scopeGeneration) return
    if (!response.ok) {
      selectedArtifact.value = null
      verifiedArtifactId.value = null
      sheetError.value =
        response.status === 403
          ? 'Недостаточно прав для просмотра этой ревизии (403).'
          : response.status === 404
            ? 'Документ недоступен или доступ отозван.'
            : 'Не удалось проверить права доступа.'
      return
    }
    selectedArtifact.value = (await response.json()) as SigningArtifactDetail
  } catch (err) {
    if (gen !== scopeGeneration || isSigningAbortError(err, controller.signal)) return
    selectedArtifact.value = null
    sheetError.value = 'Ошибка связи при открытии ревизии.'
  } finally {
    if (gen === scopeGeneration) {
      sheetBusy.value = false
    }
  }
}

async function openArtifact(item: SigningSafeItem, event: MouseEvent) {
  const trigger = event.currentTarget instanceof HTMLElement ? event.currentTarget : null
  await openArtifactById(item.artifactId, trigger)
}

async function verifyArtifact(artifact: SigningArtifactDetail) {
  sheetAbort?.abort()
  const controller = new AbortController()
  sheetAbort = controller
  const gen = scopeGeneration

  sheetBusy.value = true
  sheetError.value = ''
  downloadNotice.value = ''
  verifiedArtifactId.value = null
  try {
    const response = await fetch(
      apiUrl(`/api/v1/files/signing/safe/${encodeURIComponent(artifact.artifactId)}`),
      {
        cache: 'no-store',
        credentials: 'same-origin',
        redirect: 'error',
        headers: buildSigningContextHeaders(session),
        signal: combineSigningSignals(session, controller.signal),
      },
    )
    if (gen !== scopeGeneration) return
    if (!response.ok) {
      if (response.status === 403 || response.status === 404) {
        selectedArtifact.value = null
        sheetError.value =
          response.status === 403
            ? 'Недостаточно прав для проверки целостности (403).'
            : 'Документ недоступен или доступ отозван.'
      } else {
        sheetError.value = 'Не удалось подтвердить целостность ревизии.'
      }
      return
    }
    const detail = (await response.json()) as SigningArtifactDetail
    if (gen !== scopeGeneration) return
    selectedArtifact.value = detail
    if (detail.capabilities.includes('verify') && detail.artifactDigest?.trim()) {
      verifiedArtifactId.value = detail.artifactId
      downloadNotice.value = 'Контрольная сумма подтверждена владельцем Files.'
    } else {
      verifiedArtifactId.value = null
      downloadNotice.value =
        'Подтверждающие данные недоступны для текущей роли — статус «Проверено» не установлен.'
    }
  } catch (err) {
    if (gen !== scopeGeneration || isSigningAbortError(err, controller.signal)) return
    sheetError.value = 'Ошибка сети при проверке целостности.'
  } finally {
    if (gen === scopeGeneration) {
      sheetBusy.value = false
    }
  }
}

async function downloadArtifact(artifact: SigningArtifactDetail) {
  if (!artifact.capabilities.includes('download')) {
    sheetError.value = 'Нет права на скачивание этого экземпляра (403).'
    return
  }

  const envelopeRef = (artifact.envelopeRef || linkedEnvelopeRef.value || '').trim().toLowerCase()
  if (!isValidUuid(artifact.revisionRef) || !isValidUuid(envelopeRef)) {
    sheetError.value =
      'Для выдачи ссылки на скачивание требуется корректная ссылка на конверт (envelopeRef). Откройте экземпляр из очереди подписания.'
    return
  }

  sheetAbort?.abort()
  const controller = new AbortController()
  sheetAbort = controller
  const gen = scopeGeneration

  sheetBusy.value = true
  sheetError.value = ''
  downloadNotice.value = ''
  try {
    const extraHeaders: Record<string, string> = { 'Content-Type': 'application/json' }
    const xsrf = readXsrfCookie()
    if (xsrf) extraHeaders['X-XSRF-TOKEN'] = xsrf

    const response = await fetch(
      apiUrl(`/api/v1/files/signing/safe/${encodeURIComponent(artifact.artifactId)}/download-grant`),
      {
        method: 'POST',
        cache: 'no-store',
        credentials: 'same-origin',
        redirect: 'error',
        headers: buildSigningContextHeaders(session, extraHeaders),
        signal: combineSigningSignals(session, controller.signal),
        body: JSON.stringify({ revisionRef: artifact.revisionRef, envelopeRef }),
      },
    )
    if (gen !== scopeGeneration) return
    if (!response.ok) {
      sheetError.value =
        response.status === 403
          ? 'Нет права на скачивание этого экземпляра (403).'
          : response.status === 404
            ? 'Документ недоступен или доступ отозван.'
            : response.status === 422
              ? 'Параметры запроса на скачивание не прошли проверку (422).'
              : 'Выдача ссылки на скачивание недоступна.'
      return
    }
    const grant = (await response.json()) as { downloadPath?: string; expiresIn?: number }
    if (gen !== scopeGeneration) return
    if (
      typeof grant.downloadPath !== 'string' ||
      !grant.downloadPath.startsWith('/api/v1/files/stream/') ||
      grant.downloadPath.startsWith('//')
    ) {
      sheetError.value = 'Получен некорректный адрес загрузки.'
      return
    }
    downloadNotice.value = `Ссылка выдана на ${grant.expiresIn ?? 60} с.`
    window.open(grant.downloadPath, '_blank', 'noopener,noreferrer')
  } catch (err) {
    if (gen !== scopeGeneration || isSigningAbortError(err, controller.signal)) return
    sheetError.value = 'Неизвестный результат выдачи ссылки (uncertain). Повторите запрос.'
  } finally {
    if (gen === scopeGeneration) {
      sheetBusy.value = false
    }
  }
}

function closeSheet() {
  sheetAbort?.abort()
  sheetAbort = null
  sheetOpen.value = false
}

async function afterSheetLeave() {
  await nextTick()
  if (lastTrigger?.isConnected) {
    lastTrigger.focus({ preventScroll: true })
  }
  lastTrigger = null
}

watch(revisionKindFilter, () => {
  if (surfaceState.value === 'ready' || surfaceState.value === 'empty') {
    syncSurfaceFromItems()
  }
})

watch(scopeKey, (next, prev) => {
  if (next === prev) return
  resetStateForScopeChange()
  void loadSafe()
})

onMounted(async () => {
  await loadSafe()
  if (!deepLinkHandled && deepLinkArtifactId.value && !forbidden.value) {
    deepLinkHandled = true
    await openArtifactById(deepLinkArtifactId.value)
  }
})

onBeforeUnmount(() => {
  listAbort?.abort()
  sheetAbort?.abort()
  scopeGeneration += 1
})
</script>

<template>
  <main class="signing-vault" data-signing-vault>
    <FxPageHeader
      title="Сейф подписания"
      eyebrow="Документы и подпись"
      description="Закреплённые неизменяемые ревизии, удержания и раздельная проверка прав чтения, сверки и скачивания."
    >
      <template #actions>
        <FxButton secondary @click="loadSafe()">Обновить</FxButton>
      </template>
    </FxPageHeader>

    <FxAlert v-if="invalidDeepLinkNotice" type="warning">
      {{ invalidDeepLinkNotice }}
    </FxAlert>

    <div v-if="linkedEnvelopeRef" class="signing-vault__context" data-vault-envelope-context>
      <span>Контекст конверта подписания:</span>
      <code class="signing-vault__mono">{{ linkedEnvelopeRef }}</code>
      <a href="/sales/signature" class="signing-vault__back-link">К реестру договоров</a>
    </div>

    <form class="signing-vault__filters" @submit.prevent="loadSafe()">
      <FxInput v-model="partyId" placeholder="UUID стороны (partyId)" input-id="vault-party-filter" />
      <select
        v-model="revisionKindFilter"
        aria-label="Тип ревизии"
        class="signing-vault__select"
        data-vault-kind-filter
      >
        <option value="all">Все типы</option>
        <option value="file">Файл</option>
        <option value="document">Документ</option>
      </select>
      <select v-model="stateFilter" aria-label="Состояние" class="signing-vault__select" data-vault-state-filter>
        <option value="all">Все состояния</option>
        <option value="sealed">Закреплено</option>
        <option value="held">На удержании</option>
      </select>
      <FxInput v-model="fromDate" placeholder="Период с (ISO-8601)" input-id="vault-from-filter" />
      <FxInput v-model="untilDate" placeholder="Период по (ISO-8601)" input-id="vault-until-filter" />
      <div class="signing-vault__filter-actions">
        <FxButton type="primary" attr-type="submit">Применить</FxButton>
        <FxButton v-if="hasActiveFilters" secondary data-vault-reset-filters @click="resetFilters">
          Сбросить
        </FxButton>
      </div>
    </form>

    <FxAlert v-if="filterError" type="warning" data-vault-filter-error>
      {{ filterError }}
    </FxAlert>

    <FxSurface :state="surfaceState" label="Документы сейфа" @retry="loadSafe()">
      <template #error="{ retry }">
        <FxAlert type="error">{{ errorMessage }}</FxAlert>
        <FxButton secondary @click="retry">Повторить</FxButton>
      </template>

      <template #empty>
        <FxEmptyState
          title="Документы не найдены"
          :description="
            items.length > 0
              ? 'Среди загруженных записей нет экземпляров выбранного типа ревизии.'
              : 'В сейфе нет закреплённых экземпляров, доступных текущей роли по заданным фильтрам.'
          "
        />
      </template>

      <div class="signing-vault__table-wrap">
        <table class="signing-vault__table">
          <thead>
            <tr>
              <th>Артефакт</th>
              <th>Тип и ревизия</th>
              <th>Состояние</th>
              <th>Удержание</th>
              <th>Проверка</th>
              <th>Дата фиксации</th>
              <th />
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in filteredItems" :key="item.artifactId" :data-vault-artifact="item.artifactId">
              <td class="signing-vault__mono">{{ item.artifactId }}</td>
              <td class="signing-vault__mono">{{ formatKindLabel(item.revisionKind) }} · {{ item.revisionRef }}</td>
              <td>{{ formatStateLabel(item.state) }}</td>
              <td>{{ item.hold ? 'Удерживается' : '—' }}</td>
              <td>{{ verifiedArtifactId === item.artifactId ? 'Проверено' : 'Не сверено' }}</td>
              <td>{{ item.issuedAt }}</td>
              <td class="signing-vault__row-action">
                <FxButton
                  size="small"
                  secondary
                  :data-vault-open="item.artifactId"
                  @click="openArtifact(item, $event)"
                >
                  Открыть
                </FxButton>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-if="nextCursor" class="signing-vault__pager">
        <FxButton secondary :disabled="loadingMore" @click="loadSafe(nextCursor)">
          {{ loadingMore ? 'Загрузка…' : 'Показать ещё' }}
        </FxButton>
      </div>
    </FxSurface>

    <RevisionSheet
      :show="sheetOpen"
      :artifact="selectedArtifact"
      :busy="sheetBusy"
      :error="sheetError"
      :download-notice="downloadNotice"
      :verified="isSelectedVerified"
      :envelope-ref="effectiveSheetEnvelopeRef"
      @close="closeSheet"
      @after-leave="afterSheetLeave"
      @verify="verifyArtifact"
      @download="downloadArtifact"
    />
  </main>
</template>

<style scoped>
.signing-vault {
  display: grid;
  gap: 16px;
}
.signing-vault__context {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  padding: 8px 12px;
  border-radius: var(--radius-md, 6px);
  border: 1px solid var(--color-border-subtle);
  background: var(--color-bg-subtle);
  font-size: 13px;
}
.signing-vault__back-link {
  margin-left: auto;
  color: var(--color-link);
}
.signing-vault__filters {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
  gap: 8px;
  align-items: center;
}
.signing-vault__filter-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.signing-vault__select {
  min-height: 34px;
  padding: 0 10px;
  border-radius: var(--radius-md, 6px);
  border: 1px solid var(--color-border-strong);
  background: var(--color-bg-surface);
  color: inherit;
}
.signing-vault__table-wrap {
  overflow-x: auto;
}
.signing-vault__table {
  width: 100%;
  border-collapse: collapse;
}
.signing-vault__table th,
.signing-vault__table td {
  padding: 10px 12px;
  border-bottom: 1px solid var(--color-border-subtle);
  text-align: left;
  font-size: 13px;
}
.signing-vault__mono {
  font-family: var(--font-mono, monospace);
  word-break: break-all;
}
.signing-vault__row-action {
  text-align: right;
  white-space: nowrap;
}
.signing-vault__pager {
  margin-top: 12px;
  display: flex;
  justify-content: flex-end;
}
</style>
