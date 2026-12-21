<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'

const props = defineProps<{
  mode: 'company' | 'draft'
}>()

const emit = defineEmits<{
  close: []
  submitted: []
}>()

const legalEntityRef = ref('')
const templateRevision = ref('')
const effectiveAt = ref('2026-12-17')
const departmentIdsRaw = ref('')
const routeVersion = ref(1)
const draftNote = ref('')
const previewResult = ref<{ eligibleCount: number; snapshotRef: string } | null>(null)
const errorMessage = ref<string | null>(null)
const submitting = ref(false)

function handleKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    emit('close')
  }
}

async function runPreview(): Promise<void> {
  errorMessage.value = null
  submitting.value = true
  try {
    const departmentIds = departmentIdsRaw.value
      .split(',')
      .map((s) => s.trim())
      .filter(Boolean)
    const response = await fetch('/api/v1/processes/signing/personnel-cases/preview', {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({
        legalEntityRef: legalEntityRef.value,
        effectiveAt: effectiveAt.value,
        departmentIds,
        templateRevision: templateRevision.value,
        routeVersion: routeVersion.value,
      }),
    })
    if (!response.ok) {
      errorMessage.value = `Предпросмотр отклонён (${response.status})`
      return
    }
    previewResult.value = (await response.json()) as { eligibleCount: number; snapshotRef: string }
  } catch {
    errorMessage.value = 'Ошибка сети при предпросмотре аудитории'
  } finally {
    submitting.value = false
  }
}

async function submitBatch(): Promise<void> {
  if (!previewResult.value) {
    return
  }
  errorMessage.value = null
  submitting.value = true
  try {
    const response = await fetch('/api/v1/processes/signing/personnel-cases', {
      method: 'POST',
      credentials: 'include',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'Idempotency-Key': crypto.randomUUID(),
      },
      body: JSON.stringify({
        snapshotRef: previewResult.value.snapshotRef,
        templateRevision: templateRevision.value,
        routeVersion: routeVersion.value,
        legalEntityRef: legalEntityRef.value,
        confirmed: true,
      }),
    })
    if (!response.ok) {
      errorMessage.value = `Запуск группы отклонён (${response.status})`
      return
    }
    emit('submitted')
  } catch {
    errorMessage.value = 'Ошибка сети при запуске группы'
  } finally {
    submitting.value = false
  }
}

async function saveDraft(): Promise<void> {
  errorMessage.value = null
  submitting.value = true
  try {
    const draftId = crypto.randomUUID()
    const response = await fetch(`/api/v1/processes/signing/personnel-drafts/${draftId}`, {
      method: 'PUT',
      credentials: 'include',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'Idempotency-Key': crypto.randomUUID(),
      },
      body: JSON.stringify({
        legalEntityRef: legalEntityRef.value,
        templateRevision: templateRevision.value,
        fields: { note: draftNote.value },
      }),
    })
    if (!response.ok) {
      errorMessage.value = `Сохранение черновика отклонено (${response.status})`
      return
    }
    emit('submitted')
  } catch {
    errorMessage.value = 'Ошибка сети при сохранении черновика'
  } finally {
    submitting.value = false
  }
}

onMounted(() => {
  window.addEventListener('keydown', handleKeydown)
})

onBeforeUnmount(() => {
  window.removeEventListener('keydown', handleKeydown)
})
</script>

<template>
  <div
    role="dialog"
    aria-modal="true"
    data-personnel-wizard
    class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
  >
    <div class="w-full max-w-lg space-y-4 rounded bg-white p-5 shadow-lg">
      <header class="flex items-center justify-between">
        <h2 class="text-lg font-semibold">
          {{ props.mode === 'company' ? 'Подготовка кадровой группы' : 'Личный черновик сотрудника' }}
        </h2>
        <button type="button" data-personnel-wizard-close class="px-2 py-1 text-sm" @click="emit('close')">
          Закрыть
        </button>
      </header>

      <div class="space-y-3">
        <label class="block text-sm">
          Юридическое лицо (UUID)
          <input v-model="legalEntityRef" type="text" class="mt-1 w-full rounded border px-2 py-1" />
        </label>

        <label class="block text-sm">
          Ревизия шаблона (UUID)
          <input v-model="templateRevision" type="text" class="mt-1 w-full rounded border px-2 py-1" />
        </label>

        <template v-if="props.mode === 'company'">
          <label class="block text-sm">
            Дата расчёта аудитории
            <input v-model="effectiveAt" type="date" class="mt-1 w-full rounded border px-2 py-1" />
          </label>
          <label class="block text-sm">
            Подразделения (UUID через запятую)
            <input v-model="departmentIdsRaw" type="text" class="mt-1 w-full rounded border px-2 py-1" />
          </label>
          <div v-if="previewResult" data-personnel-preview-result class="rounded border p-2 text-sm">
            Сотрудников в снимке: {{ previewResult.eligibleCount }}
          </div>
        </template>

        <template v-else>
          <label class="block text-sm">
            Комментарий к заявлению
            <textarea v-model="draftNote" rows="3" class="mt-1 w-full rounded border px-2 py-1" />
          </label>
        </template>
      </div>

      <p v-if="errorMessage" role="alert" class="text-sm text-red-600">{{ errorMessage }}</p>

      <footer class="flex justify-end gap-2">
        <button type="button" class="rounded border px-3 py-1.5 text-sm" @click="emit('close')">
          Отмена
        </button>
        <template v-if="props.mode === 'company'">
          <button
            type="button"
            :disabled="submitting"
            class="rounded border px-3 py-1.5 text-sm"
            @click="void runPreview()"
          >
            Рассчитать аудиторию
          </button>
          <button
            type="button"
            :disabled="submitting || !previewResult"
            class="rounded border px-3 py-1.5 text-sm font-medium"
            @click="void submitBatch()"
          >
            Запустить подготовку
          </button>
        </template>
        <template v-else>
          <button
            type="button"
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
