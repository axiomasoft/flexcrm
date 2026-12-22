<script lang="ts">
export type SigningRegisterViewFormat = 'compact' | 'expanded'

export const ALLOWED_REGISTER_COLUMNS = [
  'series',
  'registrationNumber',
  'subjectType',
  'state',
  'registeredAt',
  'legalEntityRef',
] as const

export type RegisterColumnId = (typeof ALLOWED_REGISTER_COLUMNS)[number]

export const DEFAULT_REGISTER_COLUMNS: readonly RegisterColumnId[] = [
  'series',
  'registrationNumber',
  'state',
  'registeredAt',
]

export const REGISTER_COLUMN_LABELS: Record<RegisterColumnId, string> = {
  series: 'Серия',
  registrationNumber: 'Номер регистрации',
  subjectType: 'Тип документа',
  state: 'Статус',
  registeredAt: 'Дата регистрации',
  legalEntityRef: 'Юридическое лицо',
}

export interface RegisterSettingsProps {
  companyId: string
  actorId: string
  viewFormat: SigningRegisterViewFormat
  open: boolean
  initiatorEl?: HTMLElement | null
  isAdmin?: boolean
  numberingRule?: string
  visibilityScope?: string
}
</script>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'

const props = withDefaults(defineProps<RegisterSettingsProps>(), {
  isAdmin: false,
  numberingRule: 'Уникальный номер в области компания / серия / год; отменённые номера не используются повторно.',
  visibilityScope: 'Видимость записей и сейфа определяется правами роли и участниками конверта.',
})
const emit = defineEmits<{
  close: []
  'update:columns': [columns: RegisterColumnId[]]
}>()

const viewFormatLabel = computed(() =>
  props.viewFormat === 'compact' ? 'компактный' : 'расширенный',
)

const storageKey = () =>
  `flexcrm:signing-register:cols:${props.companyId}:${props.actorId}:${props.viewFormat}`

const selectedColumns = ref<RegisterColumnId[]>([...DEFAULT_REGISTER_COLUMNS])

function loadColumns(): void {
  selectedColumns.value = [...DEFAULT_REGISTER_COLUMNS]
  if (typeof window === 'undefined' || !window.localStorage) return
  try {
    const raw = window.localStorage.getItem(storageKey())
    if (!raw) return
    const parsed = JSON.parse(raw)
    if (Array.isArray(parsed)) {
      const valid = parsed.filter((c): c is RegisterColumnId =>
        typeof c === 'string' && (ALLOWED_REGISTER_COLUMNS as readonly string[]).includes(c),
      )
      if (valid.length > 0) {
        selectedColumns.value = valid
      }
    }
  } catch {
    // Ignore corrupt localStorage entries; server-enforced ACL/FLS always governs data.
  }
}

function saveColumns(): void {
  if (typeof window !== 'undefined' && window.localStorage) {
    window.localStorage.setItem(storageKey(), JSON.stringify(selectedColumns.value))
  }
  emit('update:columns', [...selectedColumns.value])
}

function toggleColumn(col: RegisterColumnId): void {
  const idx = selectedColumns.value.indexOf(col)
  if (idx >= 0) {
    if (selectedColumns.value.length > 1) {
      selectedColumns.value.splice(idx, 1)
    }
  } else {
    selectedColumns.value.push(col)
  }
  saveColumns()
}

function handleClose(): void {
  emit('close')
  props.initiatorEl?.focus()
}

function onKeydown(event: KeyboardEvent): void {
  if (props.open && event.key === 'Escape') {
    event.preventDefault()
    handleClose()
  }
}

watch(() => [props.companyId, props.actorId, props.viewFormat], loadColumns, { immediate: true })
onMounted(() => window.addEventListener('keydown', onKeydown))
onUnmounted(() => window.removeEventListener('keydown', onKeydown))
</script>

<template>
  <aside
    v-if="props.open"
    class="register-settings"
    role="dialog"
    aria-label="Настройки колонок реестра"
    data-testid="register-settings"
  >
    <header class="register-settings__header">
      <h4>Видимые поля ({{ viewFormatLabel }})</h4>
      <button type="button" data-testid="register-settings-close" @click="handleClose">Закрыть</button>
    </header>
    <p class="register-settings__note">
      Настройки колонок не меняют стадию документа и состав подписантов.
    </p>
    <ul class="register-settings__list">
      <li v-for="col in ALLOWED_REGISTER_COLUMNS" :key="col">
        <label>
          <input
            type="checkbox"
            :checked="selectedColumns.includes(col)"
            :data-testid="`register-col-${col}`"
            @change="toggleColumn(col)"
          />
          <span>{{ REGISTER_COLUMN_LABELS[col] }}</span>
        </label>
      </li>
    </ul>
    <section
      v-if="props.isAdmin"
      class="register-settings__admin"
      data-testid="register-admin-rules"
    >
      <h5>Правила нумерации и видимости (администратор)</h5>
      <p>{{ props.numberingRule }}</p>
      <p>{{ props.visibilityScope }}</p>
    </section>
  </aside>
</template>

<style scoped>
.register-settings {
  display: grid;
  gap: 10px;
  padding: 12px;
  border-radius: var(--radius-md, 6px);
  border: 1px solid var(--color-border-strong);
  background: var(--color-bg-surface);
}
.register-settings__header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}
.register-settings__header h4 {
  margin: 0;
  font-size: 14px;
}
.register-settings__note {
  margin: 0;
  font-size: 12px;
  color: var(--color-text-muted);
}
.register-settings__list {
  display: grid;
  gap: 6px;
  margin: 0;
  padding: 0;
  list-style: none;
  font-size: 13px;
}
.register-settings__list label {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}
.register-settings__admin {
  display: grid;
  gap: 4px;
  padding-top: 8px;
  border-top: 1px solid var(--color-border-subtle);
  font-size: 12px;
}
.register-settings__admin h5 {
  margin: 0;
  font-size: 12px;
}
.register-settings__admin p {
  margin: 0;
  color: var(--color-text-muted);
}
</style>
