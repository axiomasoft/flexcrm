<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxInput from '~/components/ui/FxInput.vue'
import { FxFlex, FxFormItem, FxSelect, FxTag, FxText } from '~/components/ui/controls'
import { useSessionStore } from '~/stores/session.store'
import {
  createSalesApi,
  extractSalesConflictEntityId,
  extractSalesValidationDetails,
  getSalesErrorMessage,
  isSalesAbortError,
  isSalesConflict,
  isSalesForbidden,
  isSalesNetworkError,
  isSalesUnprocessable,
  newSalesIdempotencyKey,
  type CompanyRequisite,
  type ContactCompanyLink,
  type CounterpartyCompany,
  type CounterpartyContact,
  type CounterpartyKind,
  type SalesApi,
} from './ClientPicker.vue'

const ENTITY_KIND_LABELS: Record<CounterpartyKind, string> = {
  rf_org: 'Российская организация (ЮЛ)',
  rf_ip: 'ИП',
  foreign: 'Иностранная компания',
  individual: 'Физлицо',
  other: 'Другое',
}

const props = withDefaults(
  defineProps<{
    entityType?: 'contact' | 'company'
    contactId?: string
    companyId?: string
    api?: SalesApi
    open?: boolean
  }>(),
  {
    entityType: 'contact',
    contactId: '',
    companyId: '',
    api: undefined,
    open: true,
  },
)

const emit = defineEmits<{
  close: []
  'open-merge': [payload: { entityType: 'contact' | 'company'; survivorId: string }]
  'open-client': [payload: { entityType: 'contact' | 'company'; id: string }]
  linked: [link: ContactCompanyLink]
  updated: [payload: { entityType: 'contact' | 'company'; id: string }]
}>()

const session = useSessionStore()
const resolvedApi = computed(() => props.api ?? createSalesApi())

const activeEntityId = computed(() =>
  props.entityType === 'company' ? props.companyId : props.contactId,
)

let scopeController = new AbortController()
let loadSeq = 0
let linkSeq = 0
let editSeq = 0

const loading = ref(false)
const error = ref<string | null>(null)
const errorValidationDetails = ref<string[]>([])
const forbiddenMessage = ref<string | null>(null)
const conflictId = ref<string | null>(null)
const canRetryLoad = ref(false)

const contact = ref<CounterpartyContact | null>(null)
const links = ref<ContactCompanyLink[]>([])
const companies = ref<CounterpartyCompany[]>([])
const primaryCompany = ref<CounterpartyCompany | null>(null)
const companyRecord = ref<CounterpartyCompany | null>(null)
const requisites = ref<CompanyRequisite[]>([])
const requisitesForbidden = ref(false)
const linksForbidden = ref(false)
const companiesForbidden = ref(false)

const selectedCompanyId = ref<string | null>(null)
const linking = ref(false)
const linkError = ref<string | null>(null)
const linkValidationDetails = ref<string[]>([])
const linkCanRetrySameKey = ref(false)
const lastLinkIdempotencyKey = ref<string | null>(null)

const editing = ref(false)
const saving = ref(false)
const editError = ref<string | null>(null)
const editValidationDetails = ref<string[]>([])
const editConflictId = ref<string | null>(null)
const editCanRetrySameKey = ref(false)
const lastEditIdempotencyKey = ref<string | null>(null)

const draftName = ref('')
const draftPhone = ref('')
const draftEmail = ref('')
const draftInn = ref('')

const companyOptions = computed(() =>
  companies.value.map((co) => ({
    value: co.id,
    label: [co.name, co.inn ? `ИНН ${co.inn}` : null].filter(Boolean).join(' · '),
  })),
)

const displayTitle = computed(() => {
  if (props.entityType === 'company') return companyRecord.value?.name ?? 'Компания-контрагент'
  return contact.value?.full_name ?? 'Контакт'
})

const currentSurvivorId = computed(() =>
  props.entityType === 'company' ? companyRecord.value?.id ?? '' : contact.value?.id ?? '',
)

const displayedCompany = computed(() =>
  props.entityType === 'company' ? companyRecord.value : primaryCompany.value,
)

function companyNameById(id: string): string {
  return companies.value.find((c) => c.id === id)?.name ?? `Контрагент ${id.slice(0, 8)}`
}

function resetData(): void {
  contact.value = null
  links.value = []
  companies.value = []
  primaryCompany.value = null
  companyRecord.value = null
  requisites.value = []
  requisitesForbidden.value = false
  linksForbidden.value = false
  companiesForbidden.value = false
  selectedCompanyId.value = null
  error.value = null
  errorValidationDetails.value = []
  forbiddenMessage.value = null
  conflictId.value = null
  canRetryLoad.value = false
  linkError.value = null
  linkValidationDetails.value = []
  linkCanRetrySameKey.value = false
  lastLinkIdempotencyKey.value = null
  editError.value = null
  editValidationDetails.value = []
  editConflictId.value = null
  editCanRetrySameKey.value = false
  lastEditIdempotencyKey.value = null
  editing.value = false
}

function resetScopeState(): void {
  scopeController.abort()
  scopeController = new AbortController()
  loadSeq++
  linkSeq++
  editSeq++
  loading.value = false
  linking.value = false
  saving.value = false
  resetData()
}

function startEdit(): void {
  editError.value = null
  editValidationDetails.value = []
  editConflictId.value = null
  editCanRetrySameKey.value = false
  lastEditIdempotencyKey.value = null
  if (props.entityType === 'company' && companyRecord.value) {
    draftName.value = companyRecord.value.name
    draftPhone.value = companyRecord.value.primary_phone ?? ''
    draftEmail.value = companyRecord.value.primary_email ?? ''
    draftInn.value = companyRecord.value.inn ?? ''
    editing.value = true
  } else if (props.entityType === 'contact' && contact.value) {
    draftName.value = contact.value.full_name
    draftPhone.value = contact.value.primary_phone ?? ''
    draftEmail.value = contact.value.primary_email ?? ''
    draftInn.value = ''
    editing.value = true
  }
}

function cancelEdit(): void {
  editing.value = false
  editError.value = null
  editValidationDetails.value = []
  editConflictId.value = null
  editCanRetrySameKey.value = false
  lastEditIdempotencyKey.value = null
}

function onDraftChanged(): void {
  lastEditIdempotencyKey.value = null
  editCanRetrySameKey.value = false
  editConflictId.value = null
}

async function loadRequisites(targetCompanyId: string, seq: number, signal: AbortSignal): Promise<void> {
  try {
    const reqs = await resolvedApi.value.listCompanyRequisites(targetCompanyId, signal)
    if (seq !== loadSeq || signal.aborted) return
    requisites.value = reqs
    requisitesForbidden.value = false
  } catch (err) {
    if (seq !== loadSeq || signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      requisites.value = []
      requisitesForbidden.value = true
      return
    }
    requisites.value = []
  }
}

async function loadPanel(): Promise<void> {
  const targetId = activeEntityId.value
  if (!targetId || !props.open) return
  const seq = ++loadSeq
  const signal = scopeController.signal
  loading.value = true
  error.value = null
  errorValidationDetails.value = []
  forbiddenMessage.value = null
  conflictId.value = null
  canRetryLoad.value = false
  requisitesForbidden.value = false
  linksForbidden.value = false
  companiesForbidden.value = false
  try {
    if (props.entityType === 'company') {
      const co = await resolvedApi.value.getCompany(targetId, signal)
      if (seq !== loadSeq || signal.aborted) return
      companyRecord.value = co
      contact.value = null
      links.value = []
      primaryCompany.value = null
      await loadRequisites(co.id, seq, signal)
      return
    }

    const ct = await resolvedApi.value.getContact(targetId, signal)
    if (seq !== loadSeq || signal.aborted) return
    contact.value = ct
    companyRecord.value = null

    const [linksResult, companiesResult] = await Promise.allSettled([
      resolvedApi.value.listContactCompanies(targetId, signal),
      resolvedApi.value.listCompanies(signal),
    ])
    if (seq !== loadSeq || signal.aborted) return

    if (linksResult.status === 'fulfilled') {
      links.value = linksResult.value
      linksForbidden.value = false
    } else if (isSalesForbidden(linksResult.reason)) {
      links.value = []
      linksForbidden.value = true
    } else if (!isSalesAbortError(linksResult.reason)) {
      links.value = []
      linkError.value = getSalesErrorMessage(linksResult.reason, 'Не удалось загрузить связи контакта.')
    }

    if (companiesResult.status === 'fulfilled') {
      companies.value = companiesResult.value
      companiesForbidden.value = false
    } else if (isSalesForbidden(companiesResult.reason)) {
      companies.value = []
      companiesForbidden.value = true
    } else if (!isSalesAbortError(companiesResult.reason)) {
      companies.value = []
    }

    const primaryLink = links.value.find((l) => l.is_primary) ?? links.value[0] ?? null
    if (primaryLink) {
      try {
        const co = await resolvedApi.value.getCompany(primaryLink.crm_company_id, signal)
        if (seq !== loadSeq || signal.aborted) return
        primaryCompany.value = co
      } catch (err) {
        if (seq !== loadSeq || signal.aborted || isSalesAbortError(err)) return
        primaryCompany.value = null
      }
      await loadRequisites(primaryLink.crm_company_id, seq, signal)
    } else {
      primaryCompany.value = null
      requisites.value = []
    }
  } catch (err) {
    if (seq !== loadSeq || signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      resetData()
      forbiddenMessage.value =
        props.entityType === 'company'
          ? 'Нет доступа к карточке контрагента (403).'
          : 'Нет доступа к карточке клиента (403).'
      return
    }
    if (isSalesUnprocessable(err)) {
      errorValidationDetails.value = extractSalesValidationDetails(err)
    }
    canRetryLoad.value = true
    error.value = getSalesErrorMessage(err, 'Не удалось загрузить карточку клиента.')
  } finally {
    if (seq === loadSeq) loading.value = false
  }
}

async function attachCompany(reuseKey = false): Promise<void> {
  if (!contact.value || !selectedCompanyId.value || linking.value || linksForbidden.value) return
  const seq = ++linkSeq
  const signal = scopeController.signal
  const key =
    reuseKey && lastLinkIdempotencyKey.value
      ? lastLinkIdempotencyKey.value
      : newSalesIdempotencyKey()
  lastLinkIdempotencyKey.value = key
  linkCanRetrySameKey.value = false
  linkError.value = null
  linkValidationDetails.value = []
  conflictId.value = null
  linking.value = true
  try {
    const created = await resolvedApi.value.createContactCompanyLink(
      contact.value.id,
      { crm_company_id: selectedCompanyId.value, is_primary: links.value.length === 0 },
      key,
      signal,
    )
    if (seq !== linkSeq || signal.aborted) return
    lastLinkIdempotencyKey.value = null
    emit('linked', created)
    selectedCompanyId.value = null
    await loadPanel()
  } catch (err) {
    if (seq !== linkSeq || signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      lastLinkIdempotencyKey.value = null
      linkError.value = 'Недостаточно прав для связывания контакта с контрагентом (403).'
      return
    }
    if (isSalesConflict(err)) {
      lastLinkIdempotencyKey.value = null
      conflictId.value = extractSalesConflictEntityId(err)
      linkError.value = getSalesErrorMessage(
        err,
        'Такая связь уже существует или запись изменилась (409).',
      )
      return
    }
    if (isSalesUnprocessable(err)) {
      lastLinkIdempotencyKey.value = null
      linkValidationDetails.value = extractSalesValidationDetails(err)
      linkError.value = getSalesErrorMessage(err, 'Проверьте параметры связи.')
      return
    }
    if (isSalesNetworkError(err)) {
      linkCanRetrySameKey.value = true
      linkError.value = getSalesErrorMessage(err, 'Нет соединения с сервером.')
      return
    }
    lastLinkIdempotencyKey.value = null
    linkError.value = getSalesErrorMessage(err, 'Не удалось связать контакт с контрагентом.')
  } finally {
    if (seq === linkSeq) linking.value = false
  }
}

async function saveEdit(reuseKey = false): Promise<void> {
  if (saving.value || forbiddenMessage.value) return
  const name = draftName.value.trim()
  if (!name) {
    editError.value =
      props.entityType === 'company' ? 'Введите название контрагента.' : 'Введите ФИО контакта.'
    return
  }
  const seq = ++editSeq
  const signal = scopeController.signal
  const key =
    reuseKey && lastEditIdempotencyKey.value
      ? lastEditIdempotencyKey.value
      : newSalesIdempotencyKey()
  lastEditIdempotencyKey.value = key
  editCanRetrySameKey.value = false
  editError.value = null
  editValidationDetails.value = []
  editConflictId.value = null
  saving.value = true
  try {
    if (props.entityType === 'company' && companyRecord.value) {
      const updated = await resolvedApi.value.updateCompany(
        companyRecord.value.id,
        {
          name,
          primary_phone: draftPhone.value.trim() || null,
          primary_email: draftEmail.value.trim() || null,
          inn: draftInn.value.trim() || null,
        },
        key,
        signal,
      )
      if (seq !== editSeq || signal.aborted) return
      companyRecord.value = updated
      lastEditIdempotencyKey.value = null
      editing.value = false
      emit('updated', { entityType: 'company', id: updated.id })
    } else if (props.entityType === 'contact' && contact.value) {
      const updated = await resolvedApi.value.updateContact(
        contact.value.id,
        {
          full_name: name,
          primary_phone: draftPhone.value.trim() || null,
          primary_email: draftEmail.value.trim() || null,
        },
        key,
        signal,
      )
      if (seq !== editSeq || signal.aborted) return
      contact.value = updated
      lastEditIdempotencyKey.value = null
      editing.value = false
      emit('updated', { entityType: 'contact', id: updated.id })
    }
  } catch (err) {
    if (seq !== editSeq || signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      lastEditIdempotencyKey.value = null
      editing.value = false
      editError.value = 'Недостаточно прав для редактирования записи (403).'
      return
    }
    if (isSalesConflict(err)) {
      lastEditIdempotencyKey.value = null
      editConflictId.value = extractSalesConflictEntityId(err)
      editError.value = editConflictId.value
        ? 'Запись с такими реквизитами уже существует. Перейдите к существующей записи.'
        : getSalesErrorMessage(err, 'Обнаружен конфликт или дубликат записи (409).')
      return
    }
    if (isSalesUnprocessable(err)) {
      lastEditIdempotencyKey.value = null
      editValidationDetails.value = extractSalesValidationDetails(err)
      editError.value = getSalesErrorMessage(err, 'Проверьте корректность полей.')
      return
    }
    if (isSalesNetworkError(err)) {
      editCanRetrySameKey.value = true
      editError.value = getSalesErrorMessage(err, 'Нет соединения с сервером.')
      return
    }
    lastEditIdempotencyKey.value = null
    editError.value = getSalesErrorMessage(err, 'Не удалось сохранить изменения.')
  } finally {
    if (seq === editSeq) saving.value = false
  }
}

function handleKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape' && props.open) {
    emit('close')
  }
}

watch(
  () => JSON.stringify(session.queryScope),
  async () => {
    resetScopeState()
    await nextTick()
    if (activeEntityId.value && props.open) void loadPanel()
  },
)

watch(
  () => [props.entityType, activeEntityId.value, props.open] as const,
  ([, id, isOpen]) => {
    editing.value = false
    if (id && isOpen) void loadPanel()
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
    class="fx-client-panel"
    role="region"
    :aria-label="entityType === 'company' ? 'Карточка контрагента CRM' : 'Карточка клиента CRM'"
    data-client-panel
  >
    <FxFlex justify="space-between" align="center" :size="8" wrap class="fx-client-panel__header">
      <FxText strong data-client-panel-title>{{ displayTitle }}</FxText>
      <FxFlex :size="8" wrap>
        <FxButton
          v-if="currentSurvivorId && !forbiddenMessage && !editing"
          size="small"
          secondary
          data-client-panel-edit
          @click="startEdit"
        >
          Изменить
        </FxButton>
        <FxButton
          v-if="currentSurvivorId && !forbiddenMessage"
          size="small"
          secondary
          data-client-panel-merge
          @click="emit('open-merge', { entityType, survivorId: currentSurvivorId })"
        >
          Слить дубли
        </FxButton>
        <FxButton size="small" quaternary data-client-panel-close @click="emit('close')">
          Закрыть
        </FxButton>
      </FxFlex>
    </FxFlex>

    <FxAlert
      v-if="forbiddenMessage"
      type="error"
      data-client-panel-forbidden
    >
      {{ forbiddenMessage }}
    </FxAlert>

    <FxAlert
      v-if="error"
      type="error"
      :retry-label="canRetryLoad ? 'Повторить' : ''"
      :retrying="loading"
      data-client-panel-error
      @retry="loadPanel"
    >
      <div>{{ error }}</div>
      <ul v-if="errorValidationDetails.length > 0" class="fx-client-panel__validation-list">
        <li v-for="(item, idx) in errorValidationDetails" :key="idx">{{ item }}</li>
      </ul>
    </FxAlert>

    <FxAlert
      v-if="editError && !editing"
      type="error"
      data-client-panel-edit-error
    >
      {{ editError }}
    </FxAlert>

    <div v-if="loading && !contact && !companyRecord" class="fx-client-panel__loading" data-client-panel-loading>
      <FxText depth="3">Загрузка карточки…</FxText>
    </div>

    <div v-if="!forbiddenMessage && (contact || companyRecord)" class="fx-client-panel__body">
      <div v-if="editing" class="fx-client-panel__section fx-client-panel__edit" data-client-panel-edit-form>
        <FxFormItem :label="entityType === 'company' ? 'Название' : 'ФИО'" :show-feedback="false">
          <FxInput
            v-model="draftName"
            data-client-edit-name
            @update:model-value="onDraftChanged"
          />
        </FxFormItem>
        <div class="fx-client-panel__edit-grid">
          <FxFormItem label="Телефон" :show-feedback="false">
            <FxInput
              v-model="draftPhone"
              data-client-edit-phone
              @update:model-value="onDraftChanged"
            />
          </FxFormItem>
          <FxFormItem label="Email" :show-feedback="false">
            <FxInput
              v-model="draftEmail"
              data-client-edit-email
              @update:model-value="onDraftChanged"
            />
          </FxFormItem>
        </div>
        <FxFormItem v-if="entityType === 'company'" label="ИНН" :show-feedback="false">
          <FxInput
            v-model="draftInn"
            data-client-edit-inn
            @update:model-value="onDraftChanged"
          />
        </FxFormItem>

        <FxAlert
          v-if="editError"
          :type="editConflictId ? 'warning' : 'error'"
          data-client-edit-error
        >
          <div>{{ editError }}</div>
          <ul v-if="editValidationDetails.length > 0" class="fx-client-panel__validation-list" data-client-edit-validation>
            <li v-for="(item, idx) in editValidationDetails" :key="idx">{{ item }}</li>
          </ul>
          <template v-if="editConflictId" #actions>
            <FxButton
              size="small"
              type="primary"
              secondary
              data-client-edit-open-conflict
              @click="emit('open-client', { entityType, id: editConflictId })"
            >
              Перейти к существующей записи
            </FxButton>
          </template>
        </FxAlert>

        <FxFlex :size="8" justify="end" wrap>
          <FxButton size="small" quaternary :disabled="saving" data-client-edit-cancel @click="cancelEdit">
            Отмена
          </FxButton>
          <FxButton
            v-if="editCanRetrySameKey"
            size="small"
            type="warning"
            secondary
            :loading="saving"
            data-client-edit-retry
            @click="saveEdit(true)"
          >
            Повторить с тем же ключом
          </FxButton>
          <FxButton
            size="small"
            type="primary"
            :loading="saving"
            data-client-edit-save
            @click="saveEdit(false)"
          >
            Сохранить
          </FxButton>
        </FxFlex>
      </div>

      <template v-if="contact && !editing">
        <div class="fx-client-panel__section" data-client-channels>
          <FxText depth="3">Основные каналы</FxText>
          <div>Телефон: {{ contact.primary_phone ?? '—' }}</div>
          <div>Email: {{ contact.primary_email ?? '—' }}</div>
        </div>

        <div class="fx-client-panel__section" data-client-links>
          <FxText depth="3">Компания-контрагент и связи</FxText>
          <div v-if="linksForbidden" class="fx-client-panel__hint" data-client-links-forbidden>
            Нет доступа к связям контакта (403).
          </div>
          <template v-else>
            <div v-if="displayedCompany" class="fx-client-panel__company-head">
              <FxText strong>{{ displayedCompany.name }}</FxText>
              <FxTag v-if="displayedCompany.inn" size="small">ИНН {{ displayedCompany.inn }}</FxTag>
              <FxButton
                size="tiny"
                quaternary
                data-open-primary-company
                @click="emit('open-client', { entityType: 'company', id: displayedCompany.id })"
              >
                Открыть
              </FxButton>
            </div>
            <div v-else class="fx-client-panel__hint">Связь с контрагентом не задана.</div>

            <ul v-if="links.length > 0" class="fx-client-panel__link-list">
              <li v-for="link in links" :key="link.id" class="fx-client-panel__link-item">
                <span>{{ companyNameById(link.crm_company_id) }}</span>
                <FxTag v-if="link.is_primary" size="small" type="info">Основная</FxTag>
                <FxText v-if="link.role_label || link.position_title" depth="3">
                  {{ [link.role_label, link.position_title].filter(Boolean).join(' · ') }}
                </FxText>
              </li>
            </ul>

            <div v-if="requisitesForbidden" class="fx-client-panel__hint" data-client-requisites-forbidden>
              Реквизиты недоступны (403).
            </div>
            <div v-for="req in requisites" :key="req.id" class="fx-client-panel__requisite">
              {{ req.full_legal_name }} ({{ req.preset_type }})
            </div>

            <FxAlert
              v-if="linkError"
              :type="conflictId ? 'warning' : 'error'"
              data-client-link-error
            >
              <div>{{ linkError }}</div>
              <ul v-if="linkValidationDetails.length > 0" class="fx-client-panel__validation-list">
                <li v-for="(item, idx) in linkValidationDetails" :key="idx">{{ item }}</li>
              </ul>
              <template v-if="conflictId" #actions>
                <FxButton
                  size="small"
                  type="primary"
                  secondary
                  data-client-link-open-conflict
                  @click="emit('open-client', { entityType: 'company', id: conflictId })"
                >
                  Открыть контрагента
                </FxButton>
              </template>
            </FxAlert>

            <FxFlex v-if="!companiesForbidden" :size="8" align="center" wrap class="fx-client-panel__link-form">
              <FxSelect
                v-model:value="selectedCompanyId"
                :options="companyOptions"
                filterable
                clearable
                placeholder="Выберите контрагента…"
                aria-label="Выбрать контрагента"
                data-client-link-select
                class="fx-client-panel__link-select"
              />
              <FxButton
                v-if="linkCanRetrySameKey"
                size="small"
                type="warning"
                secondary
                :loading="linking"
                data-client-link-retry
                @click="attachCompany(true)"
              >
                Повторить
              </FxButton>
              <FxButton
                size="small"
                :loading="linking"
                :disabled="!selectedCompanyId || linking"
                data-client-link-submit
                @click="attachCompany(false)"
              >
                Связать
              </FxButton>
            </FxFlex>
          </template>
        </div>
      </template>

      <template v-if="companyRecord && !editing">
        <div class="fx-client-panel__section" data-client-company-details>
          <FxText depth="3">Сведения о контрагенте</FxText>
          <div>Тип: {{ companyRecord.entity_kind ? ENTITY_KIND_LABELS[companyRecord.entity_kind] : '—' }}</div>
          <div>ИНН: {{ companyRecord.inn ?? '—' }}</div>
          <div>КПП: {{ companyRecord.kpp ?? '—' }}</div>
          <div>ОГРН: {{ companyRecord.ogrn ?? '—' }}</div>
          <div>Телефон: {{ companyRecord.primary_phone ?? '—' }}</div>
          <div>Email: {{ companyRecord.primary_email ?? '—' }}</div>
        </div>

        <div class="fx-client-panel__section" data-client-requisites>
          <FxText depth="3">Реквизиты</FxText>
          <div v-if="requisitesForbidden" class="fx-client-panel__hint" data-client-requisites-forbidden>
            Реквизиты недоступны (403).
          </div>
          <div v-else-if="requisites.length === 0" class="fx-client-panel__hint">
            Реквизиты не добавлены.
          </div>
          <div v-for="req in requisites" :key="req.id" class="fx-client-panel__requisite">
            {{ req.full_legal_name }} ({{ req.preset_type }})
          </div>
        </div>
      </template>
    </div>
  </section>
</template>

<style scoped lang="scss">
.fx-client-panel {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
  padding: var(--spacing-md);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-elevated);
}

.fx-client-panel__header {
  border-bottom: 1px solid var(--color-border);
  padding-bottom: var(--spacing-xs);
}

.fx-client-panel__body {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.fx-client-panel__section {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-2xs);
  font-size: 13px;
}

.fx-client-panel__company-head {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--spacing-xs);
}

.fx-client-panel__link-list {
  list-style: none;
  margin: var(--spacing-2xs) 0 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: var(--spacing-2xs);
}

.fx-client-panel__link-item {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--spacing-xs);
}

.fx-client-panel__link-form {
  margin-top: var(--spacing-xs);
}

.fx-client-panel__link-select {
  min-width: 14rem;
  flex: 1 1 14rem;
}

.fx-client-panel__edit-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--spacing-sm);
}

.fx-client-panel__requisite {
  font-size: 12px;
  color: var(--color-text-muted);
}

.fx-client-panel__hint {
  font-size: 12px;
  color: var(--color-text-muted);
}

.fx-client-panel__validation-list {
  margin: var(--spacing-2xs) 0 0;
  padding-left: 18px;
  font-size: 12px;
}

.fx-client-panel__loading {
  padding: var(--spacing-sm) 0;
}

@media (max-width: 640px) {
  .fx-client-panel__edit-grid {
    grid-template-columns: 1fr;
  }
}
</style>
