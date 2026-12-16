<script setup lang="ts">
import {
  NForm,
  NFormItem,
  NInput,
  NSelect,
  NDatePicker,
  NCheckbox,
  NAlert,
  NFlex,
  NButton,
  NGrid,
  NGi,
} from 'naive-ui'
import { computed, reactive, watch } from 'vue'
import * as v from 'valibot'
import { CreatedSchema } from '~/core/contracts/workspace'
import { useWorkspace } from '~/composables/useWorkspace'
const props = defineProps<{ projectId: string }>()
const emit = defineEmits<{ close: []; created: [id: string] }>()
const { api, state, project, refresh, busy, run, error, can } = useWorkspace()
defineExpose({ busy })
const form = reactive({
  title: '',
  description: '',
  assignee_id: state.value?.actor ?? '',
  project_id: props.projectId || null,
  due_at: null as number | null,
  priority: 2,
  requires_acceptance: false,
})
const users = computed(() =>
  state.value?.users.filter(
    (u) =>
      !form.project_id ||
      u.id === state.value?.actor ||
      project(form.project_id)?.members.includes(u.id),
  ),
)
watch(
  () => form.project_id,
  () => {
    if (!users.value?.some((u) => u.id === form.assignee_id))
      form.assignee_id = state.value?.actor ?? ''
  },
)
const priorities = ['Низкий', 'Обычный', 'Высокий'].map((label, index) => ({
  label,
  value: index + 1,
}))
const projectOptions = computed(() =>
  state.value?.projects.map((p) => ({ label: p.title, value: p.id })),
)
const userOptions = computed(() => users.value?.map((u) => ({ label: u.name, value: u.id })))
function create() {
  if (!form.title.trim() || !form.assignee_id) return
  void run(async () => {
    const task = v.parse(
      CreatedSchema,
      await api('task', {
        ...form,
        title: form.title.trim(),
        project_id: form.project_id || null,
        due_at: form.due_at ? new Date(form.due_at).toISOString() : null,
      }),
    )
    await refresh()
    emit('created', task.id)
  })
}
</script>
<template>
  <NForm @submit.prevent="create" :disabled="busy">
    <NFormItem label="Название" required>
      <NInput
        v-model:value="form.title"
        :input-props="{ 'aria-label': 'Название' }"
        autofocus
        placeholder="Что нужно сделать?"
        :maxlength="255"
      />
    </NFormItem>
    <NFormItem label="Описание">
      <NInput
        v-model:value="form.description"
        :input-props="{ 'aria-label': 'Описание' }"
        type="textarea"
        :autosize="{ minRows: 3, maxRows: 7 }"
        :maxlength="10000"
        placeholder="Детали и ожидаемый результат"
      />
    </NFormItem>
    <NGrid cols="1 540:2" responsive="self" :x-gap="16">
      <NGi
        ><NFormItem label="Проект"
          ><NSelect
            v-model:value="form.project_id"
            aria-label="Проект задачи"
            placeholder="Без проекта"
            clearable
            filterable
            :options="projectOptions" /></NFormItem
      ></NGi>
      <NGi
        ><NFormItem label="Исполнитель" required
          ><NSelect
            v-model:value="form.assignee_id"
            aria-label="Исполнитель"
            filterable
            :options="userOptions" /></NFormItem
      ></NGi>
      <NGi
        ><NFormItem label="Крайний срок"
          ><NDatePicker
            v-model:value="form.due_at"
            aria-label="Крайний срок"
            type="datetime"
            clearable
            format="dd.MM.yyyy HH:mm"
            placeholder="Без срока"
            style="width: 100%" /></NFormItem
      ></NGi>
      <NGi
        ><NFormItem label="Приоритет"
          ><NSelect
            v-model:value="form.priority"
            aria-label="Приоритет"
            :options="priorities" /></NFormItem
      ></NGi>
    </NGrid>
    <NFlex vertical :size="16">
      <NCheckbox v-if="can('tasks.task.accept')" v-model:checked="form.requires_acceptance"
        >Проверить результат перед завершением</NCheckbox
      >
      <NAlert type="error" v-if="error" role="alert">{{ error }}</NAlert>
      <NFlex justify="end">
        <NButton :disabled="busy" @click="emit('close')">Отмена</NButton>
        <NButton
          attr-type="submit"
          type="primary"
          :disabled="!form.title.trim() || !form.assignee_id"
          :loading="busy"
          >Создать задачу</NButton
        >
      </NFlex>
    </NFlex>
  </NForm>
</template>
