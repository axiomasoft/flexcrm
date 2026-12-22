<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useSessionStore } from '~/stores/session.store'
import ContractWizard, { type ContractWizardSubmitPayload, type SigningPartyDraft } from './ContractWizard.vue'
import RegisterSettings, { type RegisterColumnId, type SigningRegisterViewFormat } from './RegisterSettings.vue'
import SigningQueue, { type SigningQueueParty } from './SigningQueue.vue'
import {
  SIGNING_VAULT_UI_PATH,
  cancelSigningAttempt,
  createSigningIdempotencyKey,
  fetchSigningEnvelope,
  fetchSigningRegistry,
  formatEnvelopeStateLabel,
  isSigningAbortError,
  isSigningApiConfigured,
  reconcileSigningAttempt,
  resolveSafeVaultHref,
  startSigningAttempt,
  type SigningEnvelopeDetail,
  type SigningRegistrationFilter,
  type SigningRegistryItem,
  type SigningRegistryScope,
  type SigningRegistryViewMode,
} from './signingRequest'

export interface SignatureScreenProps {
  forbidden?: boolean
  autoLoad?: boolean
}

const props = withDefaults(defineProps<SignatureScreenProps>(), {
  forbidden: false,
  autoLoad: true,
})

const session = useSessionStore()

const DEMO_ENVELOPE_REF = '00000000-0000-7000-8000-000000000020'
const DEMO_PROFILE_REF = '00000000-0000-7000-8000-000000000044'

function buildDemoParties(): SigningPartyDraft[] {
  return [
    {
      partyId: '00000000-0000-7000-8000-000000000023',
      ordinal: 1,
      name: 'Представитель компании (тест)',
      authorityRef: 'company-rep',
      required: true,
      isTestParticipant: true,
    },
    {
      partyId: '00000000-0000-7000-8000-000000000024',
      ordinal: 2,
      name: 'Контрагент (тест)',
      authorityRef: 'counterparty',
      required: true,
      isTestParticipant: true,
    },
  ]
}

function buildDemoQueueParties(): SigningQueueParty[] {
  return [
    {
      partyId: '00000000-0000-7000-8000-000000000023',
      ordinal: 1,
      identityRef: '00000000-0000-4000-8000-000000000003',
      authorityRef: 'company-rep',
      name: 'Представитель компании (тест)',
      required: true,
      state: 'ready',
      isTestParticipant: true,
    },
    {
      partyId: '00000000-0000-7000-8000-000000000024',
      ordinal: 2,
      identityRef: '00000000-0000-4000-8000-000000000004',
      authorityRef: 'counterparty',
      name: 'Контрагент (тест)',
      required: true,
      state: 'waiting',
      isTestParticipant: true,
    },
  ]
}

function buildDemoEnvelope(): SigningEnvelopeDetail {
  return {
    envelopeRef: DEMO_ENVELOPE_REF,
    state: 'ready',
    version: 1,
    legalEntityRef: '00000000-0000-7000-8000-000000000057',
    subjectRef: { kind: 'contract', id: DEMO_ENVELOPE_REF },
    sourceRef: {
      nodeId: '00000000-0000-7000-8000-000000000070',
      revisionKind: 'file',
      revisionId: '00000000-0000-7000-8000-000000000071',
    },
    parties: buildDemoQueueParties(),
    allowedActions: ['send'],
    documentTitle: 'Договор поставки №104 (демо)',
    counterpartyName: 'ООО Контрагент (тест)',
    legalEntityName: 'ООО Ромашка (тест)',
    revisionLabel: 'rev-1',
    processDueAt: '2026-12-31',
    refusalReason: null,
    vaultDeepLink: SIGNING_VAULT_UI_PATH,
    isDemo: true,
  }
}

const apiConfigured = computed(() => isSigningApiConfigured())
const scopeKey = computed(() => JSON.stringify(session.queryScope))
let scopeGeneration = 0
let activeAbort: AbortController | null = null

const localForbidden = ref(false)
const isForbidden = computed(() => props.forbidden || localForbidden.value)

const wizardOpen = ref(false)
const wizardBtnRef = ref<HTMLButtonElement | null>(null)
const registerSettingsOpen = ref(false)
const settingsBtnRef = ref<HTMLButtonElement | null>(null)

const viewMode = ref<SigningRegistryViewMode>('list')
const scopeFilter = ref<SigningRegistryScope>('own')
const registrationFilter = ref<SigningRegistrationFilter>('registered')
const statusFilter = ref('')
const searchQuery = ref('')
const visibleColumns = ref<RegisterColumnId[]>(['series', 'registrationNumber', 'state', 'registeredAt'])

const registryItems = ref<SigningRegistryItem[]>([])
const registryCount = ref(0)
const loadingRegistry = ref(false)
const busy = ref(false)
const errorMessage = ref('')
const errorStatus = ref<number | null>(null)
const demoNotice = ref('')

const envelopeRef = ref('')
const envelopeState = ref('draft')
const envelopeVersion = ref(1)
const documentTitle = ref('')
const counterpartyName = ref('')
const legalEntityName = ref('')
const revisionLabel = ref('')
const revisionDigest = ref<string | null>(null)
const revisionChanged = ref(false)
const processDueAt = ref<string | null>(null)
const refusalReason = ref<string | null>(null)
const vaultDeepLink = ref<string | null>(null)
const profileRef = ref(DEMO_PROFILE_REF)
const profileVersion = ref(1)

const draftParties = ref<SigningPartyDraft[]>([])
const queueParties = ref<SigningQueueParty[]>([])

// Preserve idempotency key per pending payload so transient network retries reuse it safely.
const pendingIdempotencyKeys = new Map<string, string>()

function getOrCreateIdempotencyKey(fingerprint: string): string {
  const existing = pendingIdempotencyKeys.get(fingerprint)
  if (existing) return existing
  const created = createSigningIdempotencyKey('signing')
  pendingIdempotencyKeys.set(fingerprint, created)
  return created
}

function clearIdempotencyKey(fingerprint: string): void {
  pendingIdempotencyKeys.delete(fingerprint)
}

const registerViewFormat = computed<SigningRegisterViewFormat>(() =>
  viewMode.value === 'board' ? 'compact' : 'expanded',
)

const safeVaultUrl = computed(() =>
  resolveSafeVaultHref(vaultDeepLink.value, envelopeRef.value) ?? SIGNING_VAULT_UI_PATH,
)

const companyIdForSettings = computed(() => session.activeCompanyId ?? 'demo-company')
const actorIdForSettings = computed(() => session.identity?.id ?? 'demo-actor')

const filteredRegistryItems = computed(() => {
  if (isForbidden.value) return []
  return registryItems.value
})

function applyEnvelopeDetail(detail: SigningEnvelopeDetail): void {
  envelopeRef.value = detail.envelopeRef
  envelopeState.value = detail.state
  envelopeVersion.value = detail.version
  documentTitle.value = detail.documentTitle ?? `Конверт ${detail.envelopeRef.slice(0, 8)}`
  counterpartyName.value = detail.counterpartyName ?? 'Контрагент'
  legalEntityName.value = detail.legalEntityName ?? detail.legalEntityRef
  revisionLabel.value = detail.revisionLabel ?? `v${detail.version}`
  revisionDigest.value = detail.revisionDigest ?? null
  revisionChanged.value = detail.revisionChanged === true
  processDueAt.value = detail.processDueAt ?? null
  refusalReason.value = detail.refusalReason ?? null
  vaultDeepLink.value = resolveSafeVaultHref(detail.vaultDeepLink, detail.envelopeRef)
  queueParties.value = detail.parties.map((p) => ({
    partyId: p.partyId,
    ordinal: p.ordinal,
    identityRef: p.identityRef,
    authorityRef: p.authorityRef,
    required: p.required,
    state: p.state,
    name: p.name,
    isTestParticipant: p.isTestParticipant ?? detail.isDemo === true,
    latestAttemptId: p.latestAttemptId ?? null,
    latestAttemptState: p.latestAttemptState ?? null,
  }))
  draftParties.value = detail.parties.map((p) => ({
    partyId: p.partyId,
    ordinal: p.ordinal,
    name: p.name ?? p.authorityRef,
    authorityRef: p.authorityRef,
    required: p.required,
    isTestParticipant: p.isTestParticipant ?? detail.isDemo === true,
  }))
}

function clearForForbidden(message: string): void {
  localForbidden.value = true
  registryItems.value = []
  registryCount.value = 0
  queueParties.value = []
  draftParties.value = []
  vaultDeepLink.value = null
  wizardOpen.value = false
  registerSettingsOpen.value = false
  errorStatus.value = 403
  errorMessage.value = message
  demoNotice.value = ''
  pendingIdempotencyKeys.clear()
}

function resetStateForScopeChange(): void {
  activeAbort?.abort()
  activeAbort = null
  scopeGeneration += 1
  localForbidden.value = false
  errorMessage.value = ''
  errorStatus.value = null
  demoNotice.value = ''
  wizardOpen.value = false
  registerSettingsOpen.value = false
  pendingIdempotencyKeys.clear()
  busy.value = false
  loadingRegistry.value = false

  if (apiConfigured.value) {
    registryItems.value = []
    registryCount.value = 0
    queueParties.value = []
    draftParties.value = []
    envelopeRef.value = ''
    envelopeState.value = 'draft'
    vaultDeepLink.value = null
  } else {
    registryItems.value = []
    registryCount.value = 0
    draftParties.value = buildDemoParties()
    applyEnvelopeDetail(buildDemoEnvelope())
  }
}

function extractStatus(err: unknown): number | null {
  if (err && typeof err === 'object' && 'status' in err && typeof (err as { status?: unknown }).status === 'number') {
    return (err as { status: number }).status
  }
  return null
}

async function loadRegistry(): Promise<void> {
  if (!apiConfigured.value || props.forbidden) return
  activeAbort?.abort()
  const controller = new AbortController()
  activeAbort = controller
  const gen = scopeGeneration
  loadingRegistry.value = true
  errorMessage.value = ''
  errorStatus.value = null
  try {
    const page = await fetchSigningRegistry(
      session,
      {
        view: viewMode.value,
        scope: scopeFilter.value,
        registration: registrationFilter.value,
        q: searchQuery.value,
        status: statusFilter.value,
      },
      controller.signal,
    )
    if (gen !== scopeGeneration) return
    localForbidden.value = false
    registryItems.value = Array.isArray(page.items) ? page.items : []
    registryCount.value = typeof page.count === 'number' ? page.count : registryItems.value.length
    if (!envelopeRef.value && registryItems.value[0]) {
      await selectEnvelope(registryItems.value[0].id)
    }
  } catch (err) {
    if (gen !== scopeGeneration || isSigningAbortError(err, controller.signal)) return
    const status = extractStatus(err)
    if (status === 403) {
      clearForForbidden(err instanceof Error ? err.message : 'Доступ к реестру закрыт (403).')
      return
    }
    errorStatus.value = status
    errorMessage.value = err instanceof Error ? err.message : 'Не удалось загрузить реестр договоров.'
  } finally {
    if (gen === scopeGeneration) {
      loadingRegistry.value = false
    }
  }
}

async function selectEnvelope(id: string): Promise<void> {
  if (!apiConfigured.value || isForbidden.value) return
  const gen = scopeGeneration
  busy.value = true
  errorMessage.value = ''
  errorStatus.value = null
  try {
    const detail = await fetchSigningEnvelope(session, id)
    if (gen !== scopeGeneration) return
    applyEnvelopeDetail(detail)
  } catch (err) {
    if (gen !== scopeGeneration || isSigningAbortError(err)) return
    const status = extractStatus(err)
    if (status === 403) {
      clearForForbidden(err instanceof Error ? err.message : 'Доступ к конверту закрыт (403).')
      return
    }
    errorStatus.value = status
    errorMessage.value = err instanceof Error ? err.message : 'Не удалось загрузить карточку конверта.'
  } finally {
    if (gen === scopeGeneration) busy.value = false
  }
}

function openWizard() {
  if (isForbidden.value) return
  errorMessage.value = ''
  errorStatus.value = null
  wizardOpen.value = true
}

function closeWizard() {
  wizardOpen.value = false
}

async function dispatchAttempt(partyId: string, meta?: { source: 'wizard' | 'queue' }): Promise<void> {
  if (isForbidden.value) return
  const fingerprint = `attempt:${envelopeRef.value}:${partyId}:${envelopeVersion.value}:${profileRef.value}:${profileVersion.value}`

  if (!apiConfigured.value) {
    // Honest demo mode: never fabricate real signing completion or pretend backend succeeded.
    const party = queueParties.value.find((p) => p.partyId === partyId)
    if (party && party.ordinal === 1) {
      party.latestAttemptState = 'verifying'
    }
    envelopeState.value = 'pending'
    wizardOpen.value = false
    demoNotice.value =
      'Демо-режим: отправка выполнена локально на имитаторе без обращения к серверу и без реального подписания.'
    return
  }

  const gen = scopeGeneration
  busy.value = true
  errorMessage.value = ''
  errorStatus.value = null
  const idempotencyKey = getOrCreateIdempotencyKey(fingerprint)
  try {
    const response = await startSigningAttempt(
      session,
      envelopeRef.value,
      {
        partyId,
        expectedVersion: envelopeVersion.value,
        profileRef: profileRef.value,
        profileVersion: profileVersion.value,
        confirmed: true,
      },
      idempotencyKey,
    )
    if (gen !== scopeGeneration) return
    clearIdempotencyKey(fingerprint)
    const party = queueParties.value.find((p) => p.partyId === partyId)
    if (party) {
      party.latestAttemptId = response.attemptRef
      party.latestAttemptState = response.state || 'queued'
    }
    envelopeState.value = 'pending'
    wizardOpen.value = false
  } catch (err) {
    if (gen !== scopeGeneration || isSigningAbortError(err)) return
    const status = extractStatus(err)
    if (status === 403) {
      clearForForbidden(err instanceof Error ? err.message : 'Нет прав на отправку попытки (403).')
      return
    }
    if (status === 422) {
      clearIdempotencyKey(fingerprint)
    }
    // Keep wizard open and preserve user input on 409 / 422 / network errors.
    if (meta?.source === 'wizard') {
      wizardOpen.value = true
    }
    errorStatus.value = status
    errorMessage.value = err instanceof Error ? err.message : 'Не удалось отправить попытку подписания.'
  } finally {
    if (gen === scopeGeneration) busy.value = false
  }
}

async function handleWizardSubmit(payload: ContractWizardSubmitPayload): Promise<void> {
  if (payload.documentTitle) documentTitle.value = payload.documentTitle
  if (payload.counterpartyName) counterpartyName.value = payload.counterpartyName
  if (payload.legalEntityName) legalEntityName.value = payload.legalEntityName
  if (payload.revisionLabel) revisionLabel.value = payload.revisionLabel
  if (payload.dueAt) processDueAt.value = payload.dueAt
  await dispatchAttempt(payload.partyId, { source: 'wizard' })
}

async function handleStartAttempt(partyId: string): Promise<void> {
  await dispatchAttempt(partyId, { source: 'queue' })
}

async function handleReconcileAttempt(payload: { partyId: string; attemptId: string }): Promise<void> {
  if (isForbidden.value) return
  if (!apiConfigured.value) {
    demoNotice.value = 'Демо-режим: сверка результата недоступна без подключённого сервиса.'
    return
  }
  const gen = scopeGeneration
  const fingerprint = `reconcile:${payload.attemptId}:${envelopeVersion.value}`
  busy.value = true
  errorMessage.value = ''
  errorStatus.value = null
  const idempotencyKey = getOrCreateIdempotencyKey(fingerprint)
  try {
    const res = await reconcileSigningAttempt(
      session,
      payload.attemptId,
      envelopeVersion.value,
      'Ручная сверка из очереди подписания',
      idempotencyKey,
    )
    if (gen !== scopeGeneration) return
    clearIdempotencyKey(fingerprint)
    const party = queueParties.value.find((p) => p.partyId === payload.partyId)
    if (party) party.latestAttemptState = res.state || 'reconciling'
  } catch (err) {
    if (gen !== scopeGeneration || isSigningAbortError(err)) return
    const status = extractStatus(err)
    if (status === 403) {
      clearForForbidden(err instanceof Error ? err.message : 'Нет прав на сверку попытки (403).')
      return
    }
    errorStatus.value = status
    errorMessage.value = err instanceof Error ? err.message : 'Не удалось запросить сверку результата.'
  } finally {
    if (gen === scopeGeneration) busy.value = false
  }
}

async function handleCancelAttempt(payload: { partyId: string; attemptId: string }): Promise<void> {
  if (isForbidden.value) return
  if (!apiConfigured.value) {
    demoNotice.value = 'Демо-режим: отмена попытки недоступна без подключённого сервиса.'
    return
  }
  const gen = scopeGeneration
  const fingerprint = `cancel:${payload.attemptId}:${envelopeVersion.value}`
  busy.value = true
  errorMessage.value = ''
  errorStatus.value = null
  const idempotencyKey = getOrCreateIdempotencyKey(fingerprint)
  try {
    const res = await cancelSigningAttempt(
      session,
      payload.attemptId,
      envelopeVersion.value,
      'Отмена из очереди подписания',
      idempotencyKey,
    )
    if (gen !== scopeGeneration) return
    clearIdempotencyKey(fingerprint)
    const party = queueParties.value.find((p) => p.partyId === payload.partyId)
    if (party) party.latestAttemptState = res.state || 'cancel_requested'
  } catch (err) {
    if (gen !== scopeGeneration || isSigningAbortError(err)) return
    const status = extractStatus(err)
    if (status === 403) {
      clearForForbidden(err instanceof Error ? err.message : 'Нет прав на отмену попытки (403).')
      return
    }
    errorStatus.value = status
    errorMessage.value = err instanceof Error ? err.message : 'Не удалось запросить отмену попытки.'
  } finally {
    if (gen === scopeGeneration) busy.value = false
  }
}

function handleRecreateVersion() {
  if (isForbidden.value) return
  envelopeState.value = 'draft'
  envelopeVersion.value += 1
  revisionLabel.value = `rev-${envelopeVersion.value}`
  revisionChanged.value = false
  refusalReason.value = null
  wizardOpen.value = true
}

function handleColumnsUpdate(cols: RegisterColumnId[]) {
  visibleColumns.value = cols
}

watch(scopeKey, () => {
  resetStateForScopeChange()
  if (props.autoLoad && apiConfigured.value && !props.forbidden) {
    void loadRegistry()
  }
})

watch(
  () => props.forbidden,
  (next) => {
    if (next) {
      clearForForbidden('Доступ к реестру и операциям подписания закрыт для текущей роли (403).')
    }
  },
  { immediate: true },
)

onMounted(() => {
  if (!apiConfigured.value) {
    draftParties.value = buildDemoParties()
    applyEnvelopeDetail(buildDemoEnvelope())
  } else if (props.autoLoad && !props.forbidden) {
    void loadRegistry()
  }
})

onBeforeUnmount(() => {
  activeAbort?.abort()
  activeAbort = null
})
</script>

<template>
  <main class="sales-signature-page" data-testid="sales-signature-page">
    <header class="sales-signature-page__header">
      <div>
        <h1>Подписание договоров</h1>
        <p class="sales-signature-page__subtitle">
          Реестр договоров, последовательность подписантов и проверка ревизий.
        </p>
      </div>
      <div class="sales-signature-page__actions">
        <a
          v-if="!isForbidden"
          :href="safeVaultUrl"
          class="sales-signature-page__vault-nav"
          data-testid="signature-vault-nav-link"
        >
          Сейф подписания
        </a>
        <button
          v-if="!isForbidden"
          ref="wizardBtnRef"
          type="button"
          data-testid="open-contract-wizard"
          @click="openWizard"
        >
          Подготовить договор
        </button>
      </div>
    </header>

    <div
      v-if="isForbidden"
      role="alert"
      class="sales-signature-page__banner sales-signature-page__banner--error"
      data-testid="signing-forbidden-banner"
    >
      {{ errorMessage || 'Доступ к реестру и операциям подписания закрыт для текущей роли (403).' }}
    </div>

    <template v-else>
      <div
        v-if="!apiConfigured"
        role="note"
        class="sales-signature-page__banner sales-signature-page__banner--demo"
        data-testid="signing-demo-banner"
      >
        <strong>Демо-режим:</strong> сервис подписания не подключён. Отображены демонстрационные данные на имитаторе — реальная отправка и юридически значимое подписание отключены.
      </div>

      <div
        v-else
        role="note"
        class="sales-signature-page__banner"
        data-testid="signing-simulator-banner"
      >
        Подписание выполняется через имитатор. Реальный провайдер подписи не подключён.
      </div>

      <p
        v-if="demoNotice"
        role="status"
        class="sales-signature-page__banner sales-signature-page__banner--demo"
        data-testid="signing-demo-notice"
      >
        {{ demoNotice }}
      </p>

      <section
        v-if="apiConfigured"
        class="sales-signature-page__registry"
        data-testid="signing-registry-section"
      >
        <form class="sales-signature-page__filters" @submit.prevent="void loadRegistry()">
          <select v-model="scopeFilter" aria-label="Область видимости" data-testid="registry-scope-filter">
            <option value="own">Мои</option>
            <option value="department">Отдел</option>
            <option value="all">Все доступные</option>
          </select>
          <select v-model="registrationFilter" aria-label="Регистрация" data-testid="registry-registration-filter">
            <option value="registered">Зарегистрированные</option>
            <option value="unregistered">Без номера</option>
          </select>
          <select v-model="statusFilter" aria-label="Статус" data-testid="registry-status-filter">
            <option value="">Все статусы</option>
            <option value="draft">Черновик</option>
            <option value="ready">Готов к отправке</option>
            <option value="pending">На подписании</option>
            <option value="complete">Подписано</option>
            <option value="refused">Отказ</option>
            <option value="expired">Истекло</option>
            <option value="cancelled">Отменено</option>
          </select>
          <input
            v-model="searchQuery"
            type="search"
            placeholder="Поиск по серии или номеру"
            data-testid="registry-search-input"
          >
          <button type="submit" :disabled="loadingRegistry" data-testid="registry-apply-filters">
            {{ loadingRegistry ? 'Загрузка…' : 'Обновить' }}
          </button>
        </form>

        <p v-if="errorMessage && !wizardOpen" role="alert" class="sales-signature-page__banner sales-signature-page__banner--error" data-testid="signing-error-banner">
          {{ errorMessage }}
        </p>

        <p v-if="!loadingRegistry && filteredRegistryItems.length === 0" class="sales-signature-page__empty" data-testid="signing-registry-empty">
          В реестре нет записей, доступных текущей роли по заданным фильтрам (всего: {{ registryCount }}).
        </p>

        <div v-else-if="filteredRegistryItems.length > 0" class="sales-signature-page__table-wrap">
          <table class="sales-signature-page__table" data-testid="signing-registry-table">
            <thead>
              <tr>
                <th v-if="visibleColumns.includes('series')">Серия</th>
                <th v-if="visibleColumns.includes('registrationNumber')">Номер</th>
                <th v-if="visibleColumns.includes('subjectType')">Тип</th>
                <th v-if="visibleColumns.includes('state')">Статус</th>
                <th v-if="visibleColumns.includes('registeredAt')">Дата</th>
                <th v-if="visibleColumns.includes('legalEntityRef')">Юрлицо</th>
                <th />
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="item in filteredRegistryItems"
                :key="item.id"
                :data-testid="`registry-row-${item.id}`"
              >
                <td v-if="visibleColumns.includes('series')">{{ item.series || '—' }}</td>
                <td v-if="visibleColumns.includes('registrationNumber')">{{ item.registrationNumber ?? '—' }}</td>
                <td v-if="visibleColumns.includes('subjectType')">{{ item.subjectType }}</td>
                <td v-if="visibleColumns.includes('state')">{{ formatEnvelopeStateLabel(item.state) }}</td>
                <td v-if="visibleColumns.includes('registeredAt')">{{ item.registeredAt || item.createdAt }}</td>
                <td v-if="visibleColumns.includes('legalEntityRef')" class="sales-signature-page__mono">{{ item.legalEntityRef }}</td>
                <td>
                  <button type="button" :data-testid="`registry-open-${item.id}`" @click="void selectEnvelope(item.id)">
                    Открыть
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <ContractWizard
        :open="wizardOpen"
        :document-title="documentTitle"
        :counterparty-name="counterpartyName"
        :legal-entity-name="legalEntityName"
        :required-fields-complete="true"
        :parties="draftParties"
        :profile-ref="profileRef"
        :profile-version="profileVersion"
        :expected-version="envelopeVersion"
        :revision-label="revisionLabel"
        :revision-digest="revisionDigest"
        :due-at="processDueAt"
        :is-demo="!apiConfigured"
        :busy="busy"
        :error-message="wizardOpen ? errorMessage : ''"
        :error-status="wizardOpen ? errorStatus : null"
        :allow-field-editing="true"
        :initiator-el="wizardBtnRef"
        @close="closeWizard"
        @submit="void handleWizardSubmit($event)"
      />

      <SigningQueue
        v-if="envelopeRef"
        :envelope-ref="envelopeRef"
        :envelope-state="envelopeState"
        :parties="queueParties"
        :refusal-reason="refusalReason"
        :vault-deep-link="vaultDeepLink"
        :can-recreate-version="envelopeState === 'refused' || envelopeState === 'expired' || revisionChanged"
        :view-mode="viewMode"
        :document-title="documentTitle"
        :revision-label="revisionLabel"
        :revision-digest="revisionDigest"
        :revision-changed="revisionChanged"
        :process-due-at="processDueAt"
        :demo-mode="!apiConfigured"
        :busy="busy"
        :error-message="!wizardOpen ? errorMessage : ''"
        :error-status="!wizardOpen ? errorStatus : null"
        :require-party-confirmation="true"
        @update:view-mode="viewMode = $event"
        @open-register-settings="registerSettingsOpen = true"
        @start-attempt="void handleStartAttempt($event)"
        @reconcile-attempt="void handleReconcileAttempt($event)"
        @cancel-attempt="void handleCancelAttempt($event)"
        @recreate-version="handleRecreateVersion"
      />

      <RegisterSettings
        :company-id="companyIdForSettings"
        :actor-id="actorIdForSettings"
        :view-format="registerViewFormat"
        :open="registerSettingsOpen"
        :initiator-el="settingsBtnRef"
        @close="registerSettingsOpen = false"
        @update:columns="handleColumnsUpdate"
      />
    </template>
  </main>
</template>

<style scoped>
.sales-signature-page {
  display: grid;
  gap: 16px;
}
.sales-signature-page__header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-start;
  gap: 12px;
}
.sales-signature-page__header h1 {
  margin: 0;
  font-size: 22px;
}
.sales-signature-page__subtitle {
  margin: 4px 0 0;
  font-size: 13px;
  color: var(--color-text-muted, #64748b);
}
.sales-signature-page__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}
.sales-signature-page__vault-nav {
  font-size: 13px;
}
.sales-signature-page__banner {
  margin: 0;
  padding: 10px 14px;
  border-radius: var(--radius-md, 6px);
  font-size: 13px;
  background: var(--color-bg-subtle, #f1f5f9);
  border: 1px solid var(--color-border-subtle, #cbd5e1);
}
.sales-signature-page__banner--demo {
  background: #fef3c7;
  border-color: #f59e0b;
  color: #78350f;
}
.sales-signature-page__banner--error {
  background: #fee2e2;
  border-color: #ef4444;
  color: #7f1d1d;
}
.sales-signature-page__registry {
  display: grid;
  gap: 10px;
}
.sales-signature-page__filters {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
}
.sales-signature-page__filters input,
.sales-signature-page__filters select {
  padding: 6px 10px;
  border-radius: 6px;
  border: 1px solid var(--color-border-strong, #cbd5e1);
  background: var(--color-bg-surface, #fff);
  color: inherit;
  font-size: 13px;
}
.sales-signature-page__empty {
  margin: 0;
  font-size: 13px;
  color: var(--color-text-muted, #64748b);
}
.sales-signature-page__table-wrap {
  overflow-x: auto;
}
.sales-signature-page__table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
}
.sales-signature-page__table th,
.sales-signature-page__table td {
  padding: 8px 10px;
  border-bottom: 1px solid var(--color-border-subtle, #e2e8f0);
  text-align: left;
}
.sales-signature-page__mono {
  font-family: var(--font-mono, monospace);
  word-break: break-all;
}
</style>
