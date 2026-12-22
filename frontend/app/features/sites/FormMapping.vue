<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { useSessionStore } from '~/stores/session.store'
import {
  createSitesIdempotencyKey,
  extractHttpStatus,
  isAbortError,
  isSitesApiConfigured,
  isSitesApiUnavailableError,
  sitesApiFetch,
  type SiteHttpError,
} from './sitesRequest'

export type SiteFormFieldType = 'text' | 'email' | 'phone' | 'textarea' | 'select' | 'checkbox' | 'number'
export type FormPreviewViewport = 'desktop' | 'tablet' | 'mobile'

export interface SiteFormField {
  key: string
  label: string
  type: SiteFormFieldType
  required: boolean
  order: number
  visibleWhen?: { field: string; equals: string | boolean } | null
}

const MAX_FIELDS = 30
const BLOCK_KEY_PATTERN = /^[a-zA-Z0-9._-]{1,96}$/
const FIELD_KEY_PATTERN = /^[a-zA-Z0-9_]{1,64}$/

const CRM_TARGET_OPTIONS: ReadonlyArray<{ value: string; label: string }> = [
  { value: 'contact_name', label: 'Имя контакта' },
  { value: 'contact_email', label: 'Email контакта' },
  { value: 'contact_phone', label: 'Телефон контакта' },
  { value: 'company_title', label: 'Компания' },
  { value: 'company_inn', label: 'ИНН компании' },
  { value: 'comment', label: 'Комментарий' },
  { value: 'title', label: 'Заголовок заявки' },
  { value: 'utm_source', label: 'UTM source' },
  { value: 'utm_medium', label: 'UTM medium' },
  { value: 'utm_campaign', label: 'UTM campaign' },
]

const ALLOWED_CRM_TARGETS = new Set(CRM_TARGET_OPTIONS.map((item) => item.value))

const props = withDefaults(defineProps<{
  siteId?: string
  pageId?: string
  expectedVersion?: number
  readonly?: boolean
  forbidden?: boolean
}>(), {
  siteId: '',
  pageId: '',
  expectedVersion: 1,
  readonly: false,
  forbidden: false,
})

const emit = defineEmits<{
  (e: 'saved', payload: { formVersionId: string; version: number; revisionNo: number }): void
  (e: 'forbidden'): void
}>()

const session = useSessionStore()

function createDefaultFields(): SiteFormField[] {
  return [
    { key: 'name', label: 'Имя', type: 'text', required: true, order: 0, visibleWhen: null },
    { key: 'email', label: 'Email', type: 'email', required: true, order: 1, visibleWhen: null },
    { key: 'phone', label: 'Телефон', type: 'phone', required: false, order: 2, visibleWhen: null },
  ]
}

function createDefaultFieldMap(): Record<string, string> {
  return {
    name: 'contact_name',
    email: 'contact_email',
    phone: 'contact_phone',
  }
}

const blockKey = ref('lead-form')
const fields = ref<SiteFormField[]>(createDefaultFields())
const fieldMap = ref<Record<string, string>>(createDefaultFieldMap())
const duplicatePolicy = ref<'create_new' | 'merge' | 'skip'>('create_new')
const assigneeQueueRef = ref('')
const processingRequired = ref(true)
const processingVersion = ref('v1')
const marketingEnabled = ref(false)
const marketingVersion = ref('m1')
const previewViewport = ref<FormPreviewViewport>('desktop')
const previewValues = reactive<Record<string, string | boolean>>({})

const version = ref(props.expectedVersion)
const saving = ref(false)
const localForbidden = ref(false)
const disconnected = ref(false)
const status = ref('')
const error = ref('')
const errorStatus = ref<number | null>(null)
const hasNetworkError = ref(false)
const pendingIdempotencyKey = ref<string | null>(null)
const validationSubmitted = ref(false)

let scopeGeneration = 0
let activeAbort: AbortController | null = null

const scopeKey = computed(() => JSON.stringify(session.queryScope))
const isForbidden = computed(() => props.forbidden || localForbidden.value)
const controlsDisabled = computed(() => saving.value || props.readonly || isForbidden.value)

function nextAbortSignal(): AbortSignal {
  activeAbort?.abort()
  activeAbort = new AbortController()
  return activeAbort.signal
}

function resetPreviewValues() {
  for (const key of Object.keys(previewValues)) {
    delete previewValues[key]
  }
}

function resetForScopeChange() {
  scopeGeneration += 1
  activeAbort?.abort()
  activeAbort = null
  blockKey.value = 'lead-form'
  fields.value = createDefaultFields()
  fieldMap.value = createDefaultFieldMap()
  duplicatePolicy.value = 'create_new'
  assigneeQueueRef.value = ''
  processingRequired.value = true
  processingVersion.value = 'v1'
  marketingEnabled.value = false
  marketingVersion.value = 'm1'
  previewViewport.value = 'desktop'
  resetPreviewValues()
  version.value = props.expectedVersion
  saving.value = false
  localForbidden.value = false
  disconnected.value = false
  status.value = ''
  error.value = ''
  errorStatus.value = null
  hasNetworkError.value = false
  pendingIdempotencyKey.value = null
  validationSubmitted.value = false
}

function markEdited() {
  pendingIdempotencyKey.value = null
  hasNetworkError.value = false
  if (status.value) status.value = ''
}

function normalizeOrders() {
  fields.value = fields.value.map((field, index) => ({
    ...field,
    order: index,
  }))
}

const blockKeyError = computed(() => {
  const trimmed = blockKey.value.trim()
  if (!trimmed || !BLOCK_KEY_PATTERN.test(trimmed)) {
    return 'Ключ блока может содержать только латинские буквы, цифры, точка, дефис или подчёркивание (1–96 символов).'
  }
  return ''
})

const consentError = computed(() => {
  if (!processingRequired.value) {
    return 'Требуется отдельное согласие на обработку обращения.'
  }
  if (!processingVersion.value.trim()) {
    return 'Укажите версию текста согласия на обработку.'
  }
  if (marketingEnabled.value && !marketingVersion.value.trim()) {
    return 'Укажите версию маркетингового согласия.'
  }
  return ''
})

const fieldRowErrors = computed<Record<number, string>>(() => {
  const result: Record<number, string> = {}
  const keyCounts = new Map<string, number>()
  for (const field of fields.value) {
    const k = field.key.trim()
    if (k) keyCounts.set(k, (keyCounts.get(k) ?? 0) + 1)
  }

  const knownKeys = new Set(fields.value.map((f) => f.key.trim()).filter(Boolean))

  fields.value.forEach((field, index) => {
    const issues: string[] = []
    const key = field.key.trim()
    if (!key || !FIELD_KEY_PATTERN.test(key)) {
      issues.push('некорректный ключ поля')
    } else if ((keyCounts.get(key) ?? 0) > 1) {
      issues.push(`дублирующийся ключ «${key}»`)
    }
    if (!field.label.trim()) {
      issues.push('не заполнена подпись')
    }
    const target = fieldMap.value[field.key] ?? ''
    if (target && !ALLOWED_CRM_TARGETS.has(target)) {
      issues.push(`недопустимая привязка CRM «${target}»`)
    }
    if (field.visibleWhen?.field) {
      const dep = field.visibleWhen.field.trim()
      if (dep === key) {
        issues.push('правило видимости не может ссылаться на само поле')
      } else if (!knownKeys.has(dep)) {
        issues.push(`неизвестное поле условия «${dep}»`)
      }
    }
    if (issues.length > 0) {
      result[index] = issues.join('; ')
    }
  })

  return result
})

const hasValidationErrors = computed(() =>
  Boolean(blockKeyError.value) ||
  Boolean(consentError.value) ||
  fields.value.length === 0 ||
  fields.value.length > MAX_FIELDS ||
  Object.keys(fieldRowErrors.value).length > 0,
)

const canSave = computed(() =>
  props.siteId.trim().length > 0 &&
  props.pageId.trim().length > 0 &&
  fields.value.length > 0 &&
  fields.value.length <= MAX_FIELDS &&
  !controlsDisabled.value,
)

const previewOrderedFields = computed(() =>
  [...fields.value].sort((a, b) => a.order - b.order),
)

function isFieldVisibleInPreview(field: SiteFormField): boolean {
  const rule = field.visibleWhen
  if (!rule || !rule.field) return true
  const current = previewValues[rule.field]
  if (typeof rule.equals === 'boolean') {
    return Boolean(current) === rule.equals
  }
  return String(current ?? '') === String(rule.equals)
}

const visiblePreviewFields = computed(() =>
  previewOrderedFields.value.filter((field) => isFieldVisibleInPreview(field)),
)

function addField() {
  if (controlsDisabled.value || fields.value.length >= MAX_FIELDS) return
  const index = fields.value.length
  let candidate = `field_${index + 1}`
  let suffix = index + 1
  const existing = new Set(fields.value.map((f) => f.key))
  while (existing.has(candidate)) {
    suffix += 1
    candidate = `field_${suffix}`
  }
  fields.value.push({
    key: candidate,
    label: `Поле ${suffix}`,
    type: 'text',
    required: false,
    order: index,
    visibleWhen: null,
  })
  markEdited()
}

function removeField(index: number) {
  if (controlsDisabled.value || fields.value.length <= 1) return
  const removed = fields.value[index]
  if (!removed) return
  fields.value.splice(index, 1)
  const nextMap = { ...fieldMap.value }
  delete nextMap[removed.key]
  fieldMap.value = nextMap
  for (const field of fields.value) {
    if (field.visibleWhen?.field === removed.key) {
      field.visibleWhen = null
    }
  }
  delete previewValues[removed.key]
  normalizeOrders()
  markEdited()
}

function moveField(index: number, delta: -1 | 1) {
  const target = index + delta
  if (controlsDisabled.value || target < 0 || target >= fields.value.length) return
  const next = [...fields.value]
  const [moved] = next.splice(index, 1)
  if (!moved) return
  next.splice(target, 0, moved)
  fields.value = next
  normalizeOrders()
  markEdited()
}

function updateFieldKey(index: number, nextRaw: string) {
  const field = fields.value[index]
  if (!field || controlsDisabled.value) return
  const prevKey = field.key
  const nextKey = nextRaw.trim()
  if (prevKey === nextKey) return
  const nextMap = { ...fieldMap.value }
  if (prevKey in nextMap) {
    nextMap[nextKey] = nextMap[prevKey]!
    delete nextMap[prevKey]
    fieldMap.value = nextMap
  }
  field.key = nextKey
  for (const item of fields.value) {
    if (item.visibleWhen?.field === prevKey) {
      item.visibleWhen = { field: nextKey, equals: item.visibleWhen.equals }
    }
  }
  markEdited()
}

function updateVisibleWhenField(field: SiteFormField, depKey: string) {
  if (controlsDisabled.value) return
  if (!depKey) {
    field.visibleWhen = null
  } else {
    const dep = fields.value.find((item) => item.key === depKey)
    field.visibleWhen = {
      field: depKey,
      equals: dep?.type === 'checkbox' ? true : (field.visibleWhen?.equals ?? 'да'),
    }
  }
  markEdited()
}

function updateVisibleWhenEquals(field: SiteFormField, raw: string) {
  if (controlsDisabled.value || !field.visibleWhen) return
  const dep = fields.value.find((item) => item.key === field.visibleWhen?.field)
  field.visibleWhen = {
    field: field.visibleWhen.field,
    equals: dep?.type === 'checkbox' ? raw === 'true' : raw,
  }
  markEdited()
}

function applyForbiddenFailClosed(message: string) {
  activeAbort?.abort()
  activeAbort = null
  localForbidden.value = true
  fields.value = []
  fieldMap.value = {}
  status.value = ''
  pendingIdempotencyKey.value = null
  hasNetworkError.value = false
  errorStatus.value = 403
  error.value = message || 'Доступ к настройке CRM-формы закрыт для текущей роли (403).'
  emit('forbidden')
}

function buildFilteredFieldMap(): Record<string, string> {
  const result: Record<string, string> = {}
  for (const field of fields.value) {
    const key = field.key.trim()
    const target = fieldMap.value[field.key]
    if (key && target) {
      result[key] = target
    }
  }
  return result
}

async function saveFormRevision() {
  if (!canSave.value) return
  validationSubmitted.value = true
  error.value = ''
  errorStatus.value = null
  status.value = ''
  hasNetworkError.value = false

  if (hasValidationErrors.value) {
    error.value = blockKeyError.value || consentError.value || 'Исправьте подсвеченные поля формы перед сохранением.'
    return
  }

  if (!isSitesApiConfigured()) {
    disconnected.value = true
    error.value = 'Сервис сайтов не подключён: сохранение формы недоступно. Введённые поля сохранены.'
    return
  }

  // Uses sitesApiFetch with idempotency-key, If-Match, tenant context headers and AbortSignal.
  const idempotencyKey = pendingIdempotencyKey.value ?? createSitesIdempotencyKey('form-rev')
  pendingIdempotencyKey.value = idempotencyKey
  disconnected.value = false

  const gen = scopeGeneration
  const signal = nextAbortSignal()
  const siteId = props.siteId.trim()
  const pageId = props.pageId.trim()
  saving.value = true

  try {
    const data = await sitesApiFetch<{ formRevision?: { formVersionId: string; version: number; revisionNo: number } }>(
      session,
      `/api/v1/sites/${encodeURIComponent(siteId)}/pages/${encodeURIComponent(pageId)}/form-revisions`,
      {
        method: 'POST',
        idempotencyKey,
        ifMatch: `"${version.value}"`,
        signal,
        body: {
          expectedVersion: version.value,
          blockKey: blockKey.value.trim(),
          fields: fields.value.map((field, index) => ({
            key: field.key.trim(),
            label: field.label.trim(),
            type: field.type,
            required: field.required,
            order: index,
            visibleWhen: field.visibleWhen?.field
              ? { field: field.visibleWhen.field.trim(), equals: field.visibleWhen.equals }
              : null,
          })),
          fieldMap: buildFilteredFieldMap(),
          consentPolicy: {
            processingRequired: processingRequired.value,
            processingVersion: processingVersion.value.trim() || 'v1',
            marketingEnabled: marketingEnabled.value,
            marketingVersion: marketingEnabled.value ? (marketingVersion.value.trim() || 'm1') : null,
          },
          duplicatePolicy: duplicatePolicy.value,
          assigneeQueueRef: assigneeQueueRef.value.trim() || null,
          schemaVersion: 1,
        },
        fallbackError: 'Не удалось сохранить форму. Введённые настройки сохранены.',
      },
    )
    if (gen !== scopeGeneration) return
    pendingIdempotencyKey.value = null
    if (data.formRevision) {
      version.value = data.formRevision.version
      status.value = `Форма сохранена в ревизии ${data.formRevision.revisionNo}.`
      emit('saved', data.formRevision)
    }
  } catch (err) {
    if (gen !== scopeGeneration || isAbortError(err, signal)) return
    const statusCode = extractHttpStatus(err)
    errorStatus.value = statusCode
    if (statusCode === 403) {
      applyForbiddenFailClosed(
        err instanceof Error ? err.message : 'Доступ к настройке CRM-формы закрыт для текущей роли (403).',
      )
      return
    }
    if (statusCode === 409) {
      // Preserve user edits, rotate key for next attempt after version conflict.
      pendingIdempotencyKey.value = null
      const siteErr = err as SiteHttpError
      error.value = siteErr.currentVersion !== undefined
        ? `Конфликт версии страницы (текущая: ${siteErr.currentVersion}). Введённые поля сохранены — обновите редактор.`
        : 'Конфликт версии страницы. Введённые поля сохранены — обновите редактор.'
      return
    }
    if (statusCode === 422) {
      // Preserve user edits so operator can fix invalid fields/mapping.
      pendingIdempotencyKey.value = null
      error.value = err instanceof Error && err.message
        ? err.message
        : 'Настройки формы не прошли проверку (422). Введённые поля сохранены.'
      return
    }
    if (isSitesApiUnavailableError(err) && !isSitesApiConfigured()) {
      disconnected.value = true
    }
    // Network / 5xx error: preserve input AND pendingIdempotencyKey for safe retry.
    hasNetworkError.value = true
    error.value = err instanceof Error && err.message
      ? err.message
      : 'Ошибка сети при сохранении формы. Введённые настройки сохранены.'
  } finally {
    if (gen === scopeGeneration) saving.value = false
  }
}

watch(() => props.expectedVersion, (next) => {
  version.value = next
})

watch(() => props.forbidden, (next) => {
  if (next) {
    activeAbort?.abort()
    localForbidden.value = true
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
  <section class="form-mapping" aria-label="Настройка CRM-формы">
    <header class="form-mapping-header">
      <h2>CRM-форма и сопоставление полей</h2>
      <span class="form-meta">Ревизия страницы v{{ version }}</span>
    </header>

    <div
      v-if="isForbidden"
      class="form-alert form-alert--forbidden"
      role="alert"
      data-testid="form-mapping-forbidden"
    >
      <strong>Доступ к настройке форм запрещён (403)</strong>
      <p>{{ error || 'Недостаточно прав для изменения CRM-формы.' }}</p>
    </div>

    <div v-if="disconnected && !isForbidden" class="form-banner" role="status" data-testid="form-mapping-disconnected">
      {{ error || 'Сервис сайтов не подключён: сохранение формы недоступно.' }}
    </div>

    <template v-if="!isForbidden">
      <div class="form-key-group">
        <label>
          Ключ блока формы
          <input
            v-model="blockKey"
            :class="{ 'is-invalid': Boolean(blockKeyError) && validationSubmitted }"
            :aria-invalid="Boolean(blockKeyError) && validationSubmitted ? 'true' : undefined"
            :disabled="controlsDisabled"
            @input="markEdited"
          />
        </label>
        <p v-if="blockKeyError && validationSubmitted" class="field-error" data-testid="form-block-key-error">
          {{ blockKeyError }}
        </p>
      </div>

      <div class="form-fields" role="region" aria-label="Таблица полей формы">
        <div
          v-for="(field, idx) in fields"
          :key="`${idx}-${field.order}`"
          class="form-field-row"
          :class="{ 'is-invalid': Boolean(fieldRowErrors[idx]) }"
          :data-field-index="idx"
          :data-field-key="field.key"
        >
          <input
            :value="field.key"
            :aria-label="`Ключ поля ${idx + 1}`"
            placeholder="field_key"
            :aria-invalid="Boolean(fieldRowErrors[idx]) ? 'true' : undefined"
            :disabled="controlsDisabled"
            @change="updateFieldKey(idx, ($event.target as HTMLInputElement).value)"
          />
          <input
            v-model="field.label"
            :aria-label="`Название поля ${idx + 1}`"
            placeholder="Подпись"
            :disabled="controlsDisabled"
            @input="markEdited"
          />
          <select
            v-model="field.type"
            :aria-label="`Тип поля ${idx + 1}`"
            :disabled="controlsDisabled"
            @change="markEdited"
          >
            <option value="text">Текст</option>
            <option value="email">Email</option>
            <option value="phone">Телефон</option>
            <option value="textarea">Комментарий</option>
            <option value="select">Список</option>
            <option value="number">Число</option>
            <option value="checkbox">Флажок</option>
          </select>
          <label class="inline-check">
            <input
              v-model="field.required"
              type="checkbox"
              :disabled="controlsDisabled"
              @change="markEdited"
            />
            Обязательное
          </label>
          <select
            v-model="fieldMap[field.key]"
            :aria-label="`Поле CRM для ${field.key}`"
            :aria-invalid="Boolean(fieldMap[field.key] && !ALLOWED_CRM_TARGETS.has(fieldMap[field.key]!)) ? 'true' : undefined"
            :disabled="controlsDisabled"
            @change="markEdited"
          >
            <option value="">Без привязки CRM</option>
            <option v-for="option in CRM_TARGET_OPTIONS" :key="option.value" :value="option.value">
              {{ option.label }}
            </option>
          </select>
          <div class="visibility-rule">
            <select
              :value="field.visibleWhen?.field ?? ''"
              :aria-label="`Условие видимости для ${field.key}`"
              :disabled="controlsDisabled"
              @change="updateVisibleWhenField(field, ($event.target as HTMLSelectElement).value)"
            >
              <option value="">Всегда видимо</option>
              <option
                v-for="candidate in fields.filter((c) => c.key && c.key !== field.key)"
                :key="candidate.key"
                :value="candidate.key"
              >
                Если «{{ candidate.label || candidate.key }}»
              </option>
            </select>
            <input
              v-if="field.visibleWhen?.field"
              :value="String(field.visibleWhen.equals)"
              :aria-label="`Значение условия для ${field.key}`"
              placeholder="равно"
              :disabled="controlsDisabled"
              @input="updateVisibleWhenEquals(field, ($event.target as HTMLInputElement).value)"
            />
          </div>
          <div class="field-row-actions">
            <button
              type="button"
              :aria-label="`Поднять поле ${idx + 1}`"
              :disabled="controlsDisabled || idx === 0"
              @click="moveField(idx, -1)"
            >
              ↑
            </button>
            <button
              type="button"
              :aria-label="`Опустить поле ${idx + 1}`"
              :disabled="controlsDisabled || idx === fields.length - 1"
              @click="moveField(idx, 1)"
            >
              ↓
            </button>
            <button
              type="button"
              :aria-label="`Удалить поле ${idx + 1}`"
              :disabled="controlsDisabled || fields.length <= 1"
              @click="removeField(idx)"
            >
              Удалить
            </button>
          </div>
          <p v-if="fieldRowErrors[idx]" class="field-error" :data-testid="`form-field-error-${idx}`">
            {{ fieldRowErrors[idx] }}
          </p>
        </div>

        <button
          type="button"
          class="form-btn"
          :disabled="controlsDisabled || fields.length >= MAX_FIELDS"
          @click="addField"
        >
          Добавить поле
        </button>
      </div>

      <fieldset class="form-policy">
        <legend>Дубли, очередь и согласия</legend>
        <label>
          Правило дублей
          <select v-model="duplicatePolicy" :disabled="controlsDisabled" @change="markEdited">
            <option value="create_new">Создавать новую заявку</option>
            <option value="merge">Объединять</option>
            <option value="skip">Пропускать</option>
          </select>
        </label>
        <label>
          Очередь ответственных
          <input
            v-model="assigneeQueueRef"
            placeholder="queue:sales-inbound"
            :disabled="controlsDisabled"
            @input="markEdited"
          />
        </label>
        <label class="inline-check">
          <input
            v-model="processingRequired"
            type="checkbox"
            :disabled="controlsDisabled"
            data-testid="processing-consent-checkbox"
            @change="markEdited"
          />
          Обязательное согласие на обработку обращения
        </label>
        <label>
          Версия согласия на обработку
          <input
            v-model="processingVersion"
            placeholder="v1"
            :disabled="controlsDisabled"
            @input="markEdited"
          />
        </label>
        <label class="inline-check">
          <input
            v-model="marketingEnabled"
            type="checkbox"
            :disabled="controlsDisabled"
            @change="markEdited"
          />
          Отдельное маркетинговое согласие (F7.4)
        </label>
        <label v-if="marketingEnabled">
          Версия маркетингового согласия
          <input
            v-model="marketingVersion"
            placeholder="m1"
            :disabled="controlsDisabled"
            @input="markEdited"
          />
        </label>
        <p v-if="consentError && validationSubmitted" class="field-error" data-testid="form-consent-error">
          {{ consentError }}
        </p>
      </fieldset>

      <section class="form-preview" aria-label="Предпросмотр формы">
        <div class="form-preview-head">
          <h3>Предпросмотр формы</h3>
          <div class="viewport-switch" role="group" aria-label="Размер предпросмотра формы">
            <button
              type="button"
              :class="{ 'is-active': previewViewport === 'desktop' }"
              data-form-viewport="desktop"
              @click="previewViewport = 'desktop'"
            >
              Компьютер
            </button>
            <button
              type="button"
              :class="{ 'is-active': previewViewport === 'tablet' }"
              data-form-viewport="tablet"
              @click="previewViewport = 'tablet'"
            >
              Планшет
            </button>
            <button
              type="button"
              :class="{ 'is-active': previewViewport === 'mobile' }"
              data-form-viewport="mobile"
              @click="previewViewport = 'mobile'"
            >
              Телефон
            </button>
          </div>
        </div>
        <div :class="['form-preview-surface', `form-preview-surface--${previewViewport}`]" :data-viewport="previewViewport">
          <div v-for="field in visiblePreviewFields" :key="field.key" class="preview-field">
            <label>
              <span>{{ field.label || field.key }}<strong v-if="field.required"> *</strong></span>
              <input
                v-if="field.type === 'checkbox'"
                type="checkbox"
                :checked="Boolean(previewValues[field.key])"
                @change="previewValues[field.key] = ($event.target as HTMLInputElement).checked"
              />
              <textarea
                v-else-if="field.type === 'textarea'"
                :value="String(previewValues[field.key] ?? '')"
                @input="previewValues[field.key] = ($event.target as HTMLTextAreaElement).value"
              />
              <input
                v-else
                :type="field.type === 'phone' ? 'tel' : field.type === 'select' ? 'text' : field.type"
                :value="String(previewValues[field.key] ?? '')"
                @input="previewValues[field.key] = ($event.target as HTMLInputElement).value"
              />
            </label>
          </div>
        </div>
      </section>

      <div class="form-save-bar">
        <button type="button" class="form-btn form-btn--primary" :disabled="!canSave" @click="saveFormRevision">
          {{ saving ? 'Сохранение формы…' : 'Сохранить форму в ревизии' }}
        </button>
        <button
          v-if="hasNetworkError"
          type="button"
          class="form-btn"
          :disabled="!canSave"
          data-testid="form-retry-save"
          @click="saveFormRevision"
        >
          Повторить сохранение
        </button>
      </div>

      <p v-if="status" role="status" class="form-status">{{ status }}</p>
      <p v-if="error && !disconnected" role="alert" class="form-alert" data-testid="form-mapping-error">{{ error }}</p>
    </template>
  </section>
</template>

<style scoped>
.form-mapping {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-md, 8px);
  padding: 0.85rem;
  background: var(--color-surface, #ffffff);
}

.form-mapping-header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 0.5rem;
}

.form-mapping-header h2 {
  margin: 0;
  font-size: var(--text-base, 1rem);
}

.form-meta {
  font-size: var(--text-xs, 0.75rem);
  color: var(--color-text-muted, #59636e);
}

.form-fields {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.form-field-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.4rem;
  padding: 0.45rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
}

.form-field-row.is-invalid,
.is-invalid {
  border-color: var(--color-error, #cf222e);
}

.visibility-rule,
.field-row-actions,
.form-save-bar,
.viewport-switch {
  display: inline-flex;
  flex-wrap: wrap;
  gap: 0.35rem;
  align-items: center;
}

.inline-check {
  display: inline-flex;
  align-items: center;
  gap: 0.3rem;
}

.form-policy {
  display: flex;
  flex-direction: column;
  gap: 0.45rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  padding: 0.65rem;
}

.form-preview-head {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 0.5rem;
}

.form-preview-head h3 {
  margin: 0;
  font-size: var(--text-sm, 0.875rem);
}

.form-preview-surface {
  margin-top: 0.5rem;
  padding: 0.75rem;
  border: 1px dashed var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.form-preview-surface--tablet {
  max-width: 720px;
}

.form-preview-surface--mobile {
  max-width: 375px;
}

.viewport-switch button.is-active {
  font-weight: 600;
  border-color: var(--color-text, #0969da);
}

.field-error,
.form-alert {
  margin: 0;
  color: var(--color-error, #cf222e);
  font-size: var(--text-xs, 0.75rem);
}

.form-banner {
  border: 1px solid var(--color-warning, #d4a72c);
  background: var(--color-warning-subtle, #fff8c5);
  border-radius: var(--radius-sm, 6px);
  padding: 0.5rem 0.65rem;
  font-size: var(--text-xs, 0.75rem);
}

.form-status {
  margin: 0;
  color: #116329;
  font-size: var(--text-xs, 0.75rem);
}

.form-btn {
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  padding: 0.35rem 0.65rem;
  background: var(--color-surface, #ffffff);
  cursor: pointer;
}

.form-btn--primary {
  font-weight: 600;
  border-color: var(--color-text, #0969da);
}

.form-btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

@media (max-width: 640px) {
  .form-field-row {
    flex-direction: column;
    align-items: stretch;
  }

  .form-save-bar {
    position: sticky;
    bottom: 0;
    background: var(--color-surface, #ffffff);
    padding-top: 0.4rem;
    padding-bottom: max(0.4rem, env(safe-area-inset-bottom, 0px));
  }
}
</style>
