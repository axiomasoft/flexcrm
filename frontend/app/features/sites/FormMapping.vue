<script setup lang="ts">
import { computed, ref } from 'vue'

export interface SiteFormField {
  key: string
  label: string
  type: 'text' | 'email' | 'phone' | 'textarea' | 'select' | 'checkbox' | 'number'
  required: boolean
  order: number
  visibleWhen?: { field: string; equals: string | boolean } | null
}

const props = withDefaults(defineProps<{
  siteId?: string
  pageId?: string
  expectedVersion?: number
}>(), {
  siteId: '',
  pageId: '',
  expectedVersion: 1,
})

const emit = defineEmits<{
  (e: 'saved', payload: { formVersionId: string; version: number; revisionNo: number }): void
}>()

const blockKey = ref('lead-form')
const fields = ref<SiteFormField[]>([
  { key: 'name', label: 'Имя', type: 'text', required: true, order: 0 },
  { key: 'email', label: 'Email', type: 'email', required: true, order: 1 },
  { key: 'phone', label: 'Телефон', type: 'phone', required: false, order: 2 },
])
const fieldMap = ref<Record<string, string>>({
  name: 'contact_name',
  email: 'contact_email',
  phone: 'contact_phone',
})
const duplicatePolicy = ref<'create_new' | 'merge' | 'skip'>('create_new')
const assigneeQueueRef = ref('')
const processingVersion = ref('v1')
const marketingEnabled = ref(false)
const marketingVersion = ref('m1')
const saving = ref(false)
const status = ref('')
const error = ref('')

const canSave = computed(() =>
  props.siteId.trim().length > 0 && props.pageId.trim().length > 0 && fields.value.length > 0 && fields.value.length <= 30 && !saving.value,
)

function addField() {
  if (fields.value.length >= 30) return
  const index = fields.value.length
  const key = `field_${index + 1}`
  fields.value.push({ key, label: `Поле ${index + 1}`, type: 'text', required: false, order: index })
}

async function saveFormRevision() {
  if (!canSave.value) return
  saving.value = true
  error.value = ''
  status.value = ''
  try {
    const response = await fetch(
      `/api/v1/sites/${encodeURIComponent(props.siteId.trim())}/pages/${encodeURIComponent(props.pageId.trim())}/form-revisions`,
      {
        method: 'POST',
        headers: {
          'content-type': 'application/json',
          'idempotency-key': crypto.randomUUID(),
        },
        body: JSON.stringify({
          expectedVersion: props.expectedVersion,
          blockKey: blockKey.value.trim(),
          fields: fields.value,
          fieldMap: fieldMap.value,
          consentPolicy: {
            processingRequired: true,
            processingVersion: processingVersion.value,
            marketingEnabled: marketingEnabled.value,
            marketingVersion: marketingEnabled.value ? marketingVersion.value : null,
          },
          duplicatePolicy: duplicatePolicy.value,
          assigneeQueueRef: assigneeQueueRef.value.trim() || null,
          schemaVersion: 1,
        }),
      },
    )
    if (response.status === 409) throw new Error('Конфликт версии страницы. Обновите редактор.')
    if (!response.ok) throw new Error('Не удалось сохранить форму.')
    const data = await response.json() as { formRevision?: { formVersionId: string; version: number; revisionNo: number } }
    if (data.formRevision) {
      status.value = `Форма сохранена в ревизии ${data.formRevision.revisionNo}.`
      emit('saved', data.formRevision)
    }
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Не удалось сохранить форму.'
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <section class="form-mapping" aria-label="Настройка CRM-формы">
    <h2>CRM-форма и сопоставление полей</h2>
    <label>
      Ключ блока формы
      <input v-model="blockKey" :disabled="saving" />
    </label>

    <div class="form-fields">
      <div v-for="(field, idx) in fields" :key="field.key" class="form-field-row">
        <input v-model="field.label" :aria-label="`Название поля ${idx + 1}`" :disabled="saving" />
        <select v-model="field.type" :aria-label="`Тип поля ${idx + 1}`" :disabled="saving">
          <option value="text">Текст</option>
          <option value="email">Email</option>
          <option value="phone">Телефон</option>
          <option value="textarea">Комментарий</option>
          <option value="checkbox">Флажок</option>
        </select>
        <label>
          <input v-model="field.required" type="checkbox" :disabled="saving" />
          Обязательное
        </label>
        <select v-model="fieldMap[field.key]" :aria-label="`Поле CRM для ${field.key}`" :disabled="saving">
          <option value="contact_name">Имя контакта</option>
          <option value="contact_email">Email контакта</option>
          <option value="contact_phone">Телефон контакта</option>
          <option value="company_title">Компания</option>
          <option value="comment">Комментарий</option>
          <option value="title">Заголовок заявки</option>
        </select>
      </div>
      <button type="button" :disabled="saving || fields.length >= 30" @click="addField">Добавить поле</button>
    </div>

    <fieldset>
      <legend>Дубли, очередь и согласия</legend>
      <label>
        Правило дублей
        <select v-model="duplicatePolicy" :disabled="saving">
          <option value="create_new">Создавать новую заявку</option>
          <option value="merge">Объединять</option>
          <option value="skip">Пропускать</option>
        </select>
      </label>
      <label>
        Очередь ответственных
        <input v-model="assigneeQueueRef" placeholder="queue:sales-inbound" :disabled="saving" />
      </label>
      <label>
        <input v-model="marketingEnabled" type="checkbox" :disabled="saving" />
        Отдельное маркетинговое согласие (F7.4)
      </label>
    </fieldset>

    <button type="button" :disabled="!canSave" @click="saveFormRevision">
      {{ saving ? 'Сохранение формы…' : 'Сохранить форму в ревизии' }}
    </button>
    <p v-if="status" role="status">{{ status }}</p>
    <p v-if="error" role="alert">{{ error }}</p>
  </section>
</template>
