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

export interface RegisterSettingsProps {
  companyId: string
  actorId: string
  viewFormat: SigningRegisterViewFormat
  open: boolean
  initiatorEl?: HTMLElement | null
}
</script>

<script setup lang="ts">
import { onMounted, onUnmounted, ref, watch } from 'vue'

const props = defineProps<RegisterSettingsProps>()
const emit = defineEmits<{
  close: []
  'update:columns': [columns: RegisterColumnId[]]
}>()

const storageKey = () =>
  `flexcrm:signing-register:cols:${props.companyId}:${props.actorId}:${props.viewFormat}`

const selectedColumns = ref<RegisterColumnId[]>(['series', 'registrationNumber', 'state', 'registeredAt'])

function loadColumns(): void {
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
    <header>
      <h4>Видимые поля ({{ props.viewFormat }})</h4>
      <button type="button" data-testid="register-settings-close" @click="handleClose">Закрыть</button>
    </header>
    <p class="register-settings__note">
      Настройки колонок не меняют стадию документа и состав подписантов.
    </p>
    <ul>
      <li v-for="col in ALLOWED_REGISTER_COLUMNS" :key="col">
        <label>
          <input
            type="checkbox"
            :checked="selectedColumns.includes(col)"
            :data-testid="`register-col-${col}`"
            @change="toggleColumn(col)"
          />
          <span>{{ col }}</span>
        </label>
      </li>
    </ul>
  </aside>
</template>
