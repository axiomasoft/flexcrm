<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue'
import FxButton from '~/components/ui/FxButton.vue'
import { getApiClient } from '~/core/api/clientSingleton'
import { useSessionStore } from '~/stores/session.store'
import type { CanvasObject } from './scene'

const props = defineProps<{ object: CanvasObject; replacing: boolean }>()
const emit = defineEmits<{ created: [id: string, title: string]; close: [] }>()
const session = useSessionStore()
const title = ref(props.object.text ?? '')
const busy = ref(false)
const error = ref('')
const stop = new AbortController()
onBeforeUnmount(() => stop.abort())

async function createTask() {
  if (busy.value || !title.value.trim()) return
  busy.value = true
  const { workspace } = getApiClient()
  const context = session.contextHeaders
  const { signal } = stop
  try {
    if (!workspace) throw new Error()
    const options = await workspace(context, 'view', { view: 'options' }, signal) as { actor: string; company: string; permissions: string[] }
    if (signal.aborted || options.company !== context.companyId || !options.permissions.includes('tasks.task.create')) throw new Error()
    const created = await workspace(context, 'task', {
      title: title.value.trim(), description: '', assignee_id: options.actor, project_id: null,
      due_at: null, priority: 2, requires_acceptance: false,
    }, signal)
    if (!created || typeof created !== 'object' || !('id' in created) || typeof created.id !== 'string') throw new Error()
    if (!signal.aborted) emit('created', created.id, title.value.trim())
  } catch {
    error.value = 'Создание не подтверждено. Перед повтором проверьте список задач и права доступа.'
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <form class="boards-link-panel" data-testid="boards-task-form" @submit.prevent="createTask">
    <h2>Новая задача для себя</h2>
    <label>Название <input v-model="title" required maxlength="255" :disabled="busy"></label>
    <p v-if="replacing">Задача заменит текущую связь узла.</p>
    <p v-if="error" role="alert">{{ error }}</p>
    <FxButton attr-type="submit" :loading="busy" :disabled="!!error || !title.trim()">Создать и связать</FxButton>
    <FxButton :disabled="busy" @click="emit('close')">Отмена</FxButton>
  </form>
</template>
