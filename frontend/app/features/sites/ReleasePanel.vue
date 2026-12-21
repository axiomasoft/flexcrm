<script setup lang="ts">
import { computed, ref } from 'vue'

export interface ReleasePageEntry {
  path: string
  pageId: string
  revisionNo: number
}

const props = withDefaults(defineProps<{
  siteId?: string
  siteVersion?: number
  activeReleaseId?: string | null
  pages?: ReleasePageEntry[]
  storeBinding?: Record<string, unknown> | null
}>(), {
  siteId: '',
  siteVersion: 1,
  activeReleaseId: null,
  pages: () => [],
  storeBinding: null,
})

const emit = defineEmits<{
  (e: 'published', payload: { operationId: string; releaseId: string; statusUrl: string }): void
  (e: 'activated', payload: { releaseId: string; version: number }): void
}>()

const expectedVersion = ref(props.siteVersion)
const rollbackReleaseId = ref('')
const rollbackReason = ref('')
const busy = ref(false)
const statusMessage = ref('')
const errorMessage = ref('')
const lastOperationId = ref('')

const canPublish = computed(() => props.siteId.trim().length > 0 && props.pages.length > 0 && !busy.value)
const canRollback = computed(() => props.siteId.trim().length > 0 && rollbackReleaseId.value.trim().length > 0 && rollbackReason.value.trim().length > 0 && !busy.value)

async function publishRelease() {
  if (!canPublish.value) return
  busy.value = true
  errorMessage.value = ''
  statusMessage.value = ''
  try {
    const response = await fetch(`/api/v1/sites/${encodeURIComponent(props.siteId)}/releases`, {
      method: 'POST',
      headers: {
        'content-type': 'application/json',
        'idempotency-key': crypto.randomUUID(),
      },
      body: JSON.stringify({
        expectedVersion: expectedVersion.value,
        pageRevisions: props.pages,
        ...(props.storeBinding ? { storeBinding: props.storeBinding } : {}),
        confirmed: true,
      }),
    })
    if (response.status === 409) throw new Error('Конфликт версии сайта. Обновите состояние перед публикацией.')
    if (!response.ok) throw new Error('Не удалось запустить публикацию выпуска.')
    const data = await response.json() as { operation?: { operationId: string; releaseId: string; statusUrl: string } }
    if (data.operation) {
      lastOperationId.value = data.operation.operationId
      statusMessage.value = `Публикация поставлена в очередь (${data.operation.operationId}).`
      emit('published', data.operation)
    }
  } catch (e) {
    errorMessage.value = e instanceof Error ? e.message : 'Не удалось запустить публикацию.'
  } finally {
    busy.value = false
  }
}

async function activatePreviousRelease() {
  if (!canRollback.value) return
  busy.value = true
  errorMessage.value = ''
  statusMessage.value = ''
  try {
    const response = await fetch(
      `/api/v1/sites/${encodeURIComponent(props.siteId)}/releases/${encodeURIComponent(rollbackReleaseId.value.trim())}/activate`,
      {
        method: 'POST',
        headers: {
          'content-type': 'application/json',
          'idempotency-key': crypto.randomUUID(),
        },
        body: JSON.stringify({
          expectedVersion: expectedVersion.value,
          reason: rollbackReason.value.trim(),
        }),
      },
    )
    if (response.status === 409) throw new Error('Не удалось переключить выпуск: конфликт версии или медиа-разрешений.')
    if (!response.ok) throw new Error('Не удалось выполнить откат выпуска.')
    const data = await response.json() as { release?: { releaseId: string; version: number } }
    if (data.release) {
      expectedVersion.value = data.release.version
      statusMessage.value = `Активирован выпуск ${data.release.releaseId}.`
      emit('activated', data.release)
    }
  } catch (e) {
    errorMessage.value = e instanceof Error ? e.message : 'Не удалось выполнить откат.'
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section class="release-panel" aria-label="Управление выпусками сайта">
    <h2>Выпуски сайта</h2>
    <p v-if="activeReleaseId">Активный выпуск: <code>{{ activeReleaseId }}</code></p>
    <p v-else>Сайт ещё не опубликован.</p>
    <p class="release-forms-note">В выпуск включаются только формы, закреплённые за выбранными ревизиями страниц.</p>

    <div class="release-actions">
      <button type="button" :disabled="!canPublish" @click="publishRelease">
        {{ busy ? 'Выполнение…' : 'Опубликовать выпуск' }}
      </button>
    </div>

    <fieldset class="rollback-controls">
      <legend>Откат на предыдущий выпуск</legend>
      <input
        v-model="rollbackReleaseId"
        aria-label="ID предыдущего выпуска"
        placeholder="ID готового выпуска"
        :disabled="busy"
      />
      <input
        v-model="rollbackReason"
        aria-label="Причина отката"
        placeholder="Причина отката"
        :disabled="busy"
      />
      <button type="button" :disabled="!canRollback" @click="activatePreviousRelease">
        Вернуть выпуск
      </button>
    </fieldset>

    <p v-if="statusMessage" role="status">{{ statusMessage }}</p>
    <p v-if="errorMessage" role="alert">{{ errorMessage }}</p>
  </section>
</template>
