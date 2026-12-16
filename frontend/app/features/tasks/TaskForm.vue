<script setup lang="ts">
import {
  FxForm,
  FxFormItem,
  FxTextField,
  FxSelect,
  FxDatePicker,
  FxCheckbox,
  FxFlex,
  FxGrid,
  FxGi,
} from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { useDraft } from '~/composables/useDraft'
import { computed, watch } from 'vue'
import * as v from 'valibot'
import { CreatedSchema } from '~/core/contracts/workspace'
import { useWorkspace } from '~/composables/useWorkspace'
const props = defineProps<{ projectId: string }>()
const emit = defineEmits<{ close: []; created: [id: string] }>()
const { api, state, project, refresh, busy, run, error, can } = useWorkspace({ view: 'options' })
defineExpose({ busy })
const formSchema = v.object({
  title: v.pipe(v.string(), v.maxLength(255)),
  description: v.pipe(v.string(), v.maxLength(10000)),
  assignee_id: v.string(),
  project_id: v.nullable(v.string()),
  due_at: v.nullable(v.number()),
  priority: v.picklist([1, 2, 3]),
  requires_acceptance: v.boolean(),
})
const {
  value: form,
  shared,
  conflict,
  failed,
  toggle,
  reconcile,
  clear,
} = useDraft(
  ['task', 'new', props.projectId],
  formSchema,
  () => ({
    title: '',
    description: '',
    assignee_id: state.value?.actor ?? '',
    project_id: props.projectId || null,
    due_at: null,
    priority: 2 as const,
    requires_acceptance: false,
  }),
  (item) =>
    !item.title &&
    !item.description &&
    !item.due_at &&
    !item.requires_acceptance &&
    item.priority === 2 &&
    item.project_id === (props.projectId || null) &&
    (!item.assignee_id || item.assignee_id === state.value?.actor),
)
function discard() {
  if ((form.value.title || form.value.description) && !window.confirm('Удалить черновик задачи?'))
    return
  clear()
  emit('close')
}
const members = computed(() => new Set(project(form.value.project_id)?.members))
const users = computed(() =>
  state.value?.users.filter(
    (u) => !form.value.project_id || u.id === state.value?.actor || members.value.has(u.id),
  ),
)
watch(
  [() => form.value.project_id, users],
  () => {
    if (users.value && !users.value.some((u) => u.id === form.value.assignee_id))
      form.value.assignee_id = state.value?.actor ?? ''
  },
  { immediate: true },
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
  if (!can('tasks.task.create') || !form.value.title.trim() || !form.value.assignee_id) return
  void run(async () => {
    const submitted = JSON.stringify(form.value)
    const task = v.parse(
      CreatedSchema,
      await api('task', {
        ...form.value,
        title: form.value.title.trim(),
        project_id: form.value.project_id || null,
        due_at: form.value.due_at ? new Date(form.value.due_at).toISOString() : null,
      }),
    )
    if (JSON.stringify(form.value) === submitted) clear()
    await refresh('task')
    emit('created', task.id)
  })
}
</script>
<template>
  <FxForm @submit.prevent="create" :disabled="busy || !can('tasks.task.create')">
    <FxFormItem label="Название" required>
      <FxTextField
        v-model:value="form.title"
        :input-props="{ 'aria-label': 'Название' }"
        autofocus
        placeholder="Что нужно сделать?"
        :maxlength="255"
      />
    </FxFormItem>
    <FxFormItem label="Описание">
      <FxTextField
        v-model:value="form.description"
        :input-props="{ 'aria-label': 'Описание' }"
        type="textarea"
        :autosize="{ minRows: 3, maxRows: 7 }"
        :maxlength="10000"
        placeholder="Детали и ожидаемый результат"
      />
    </FxFormItem>
    <FxGrid cols="1 540:2" responsive="self" :x-gap="16">
      <FxGi
        ><FxFormItem label="Проект"
          ><FxSelect
            v-model:value="form.project_id"
            aria-label="Проект задачи"
            placeholder="Без проекта"
            clearable
            filterable
            :options="projectOptions" /></FxFormItem
      ></FxGi>
      <FxGi
        ><FxFormItem label="Исполнитель" required
          ><FxSelect
            v-model:value="form.assignee_id"
            aria-label="Исполнитель"
            filterable
            :options="userOptions" /></FxFormItem
      ></FxGi>
      <FxGi
        ><FxFormItem label="Крайний срок"
          ><FxDatePicker
            v-model:value="form.due_at"
            aria-label="Крайний срок"
            type="datetime"
            clearable
            format="dd.MM.yyyy HH:mm"
            placeholder="Без срока"
            style="width: 100%" /></FxFormItem
      ></FxGi>
      <FxGi
        ><FxFormItem label="Приоритет"
          ><FxSelect
            v-model:value="form.priority"
            aria-label="Приоритет"
            :options="priorities" /></FxFormItem
      ></FxGi>
    </FxGrid>
    <FxFlex vertical :size="16">
      <FxCheckbox v-if="can('tasks.task.accept')" v-model:checked="form.requires_acceptance"
        >Проверить результат перед завершением</FxCheckbox
      >
      <FxDraftOptions
        :shared="shared"
        :conflict="conflict"
        :failed="failed"
        @toggle="toggle"
        @reconcile="reconcile"
      />
      <FxAlert type="error" v-if="error" role="alert">{{ error }}</FxAlert>
      <FxFlex justify="end">
        <FxButton :disabled="busy" @click="discard">Удалить черновик</FxButton>
        <FxButton
          attr-type="submit"
          type="primary"
          :disabled="!form.title.trim() || !form.assignee_id"
          :loading="busy"
          >Создать задачу</FxButton
        >
      </FxFlex>
    </FxFlex>
  </FxForm>
</template>
