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
import { computed, onScopeDispose, ref, watch } from 'vue'
import { getApiClient } from '~/core/api/clientSingleton'
import { unavailable } from '~/core/api/cellTransport'
import { ApiError } from '~/core/contracts/problem.contracts'
import { useSessionStore } from '~/stores/session.store'
import type { taskFromMessage } from './index'
import * as v from 'valibot'
import { CreatedSchema } from '~/core/contracts/workspace'
import { useWorkspace } from '~/composables/useWorkspace'
const props = defineProps<{ projectId: string; fromMessage?: ReturnType<typeof taskFromMessage> }>()
const session = useSessionStore()
const controller = new AbortController()
onScopeDispose(() => controller.abort())
const awaitingConfirmation = ref(false)
const emit = defineEmits<{ close: []; created: [id: string] }>()
const { api, state, project, refresh, busy, run, error, can } = useWorkspace({ view: 'options' })
watch(() => session.queryScope, () => {
  controller.abort()
  emit('close')
}, { flush: 'sync' })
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
const initial = (): v.InferOutput<typeof formSchema> => ({
  title: '',
  description: '',
  assignee_id: state.value?.actor ?? '',
  project_id: props.projectId || null,
  due_at: null,
  priority: 2,
  requires_acceptance: false,
})
// A message command belongs to this opening, never to the ordinary task draft.
const draft = props.fromMessage ? undefined : useDraft(
  ['task', 'new', props.projectId],
  formSchema,
  initial,
  (item) =>
    !item.title &&
    !item.description &&
    !item.due_at &&
    !item.requires_acceptance &&
    item.priority === 2 &&
    item.project_id === (props.projectId || null) &&
    (!item.assignee_id || item.assignee_id === state.value?.actor),
)
const form = draft?.value ?? ref(initial())
function discard() {
  if ((form.value.title || form.value.description) && !window.confirm('Удалить черновик задачи?'))
    return
  draft?.clear()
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
    if (!awaitingConfirmation.value && users.value && !users.value.some((u) => u.id === form.value.assignee_id))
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
  if (controller.signal.aborted || !can('tasks.task.create') || !form.value.title.trim() || !form.value.assignee_id) return
  void run(async () => {
    if (props.fromMessage) {
      const call = getApiClient().call
      if (!call) throw unavailable()
      const command = props.fromMessage.submit(form.value, session.contextHeaders)
      let result
      try {
        result = await call('tasks.task.create_from_source', command.body, command.context, controller.signal)
      } catch (failure) {
        if (failure instanceof ApiError && [400, 401, 403, 404, 422].includes(failure.status)) {
          props.fromMessage.settled()
          awaitingConfirmation.value = false
          throw failure
        }
        awaitingConfirmation.value = true
        throw new Error('Создание не подтверждено. Повторите отправку, чтобы проверить результат.')
      }
      controller.signal.throwIfAborted()
      props.fromMessage.settled()
      emit('created', result.id)
      await refresh('task')
      return
    }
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
    controller.signal.throwIfAborted()
    if (JSON.stringify(form.value) === submitted) draft?.clear()
    await refresh('task')
    controller.signal.throwIfAborted()
    emit('created', task.id)
  })
}
</script>
<template>
  <FxForm @submit.prevent="create" :disabled="busy || !can('tasks.task.create')">
    <p v-if="fromMessage">Исходное сообщение будет доступно только участникам с правом чтения.</p>
    <FxFormItem label="Название" required>
      <FxTextField
        v-model:value="form.title"
        :input-props="{ 'aria-label': 'Название' }"
        :disabled="awaitingConfirmation"
        autofocus
        placeholder="Что нужно сделать?"
        :maxlength="255"
      />
    </FxFormItem>
    <FxFormItem v-if="!fromMessage" label="Описание">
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
            :disabled="awaitingConfirmation"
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
            :disabled="awaitingConfirmation"
            aria-label="Исполнитель"
            filterable
            :options="userOptions" /></FxFormItem
      ></FxGi>
      <FxGi
        ><FxFormItem label="Крайний срок"
          ><FxDatePicker
            v-model:value="form.due_at"
            :disabled="awaitingConfirmation"
            aria-label="Крайний срок"
            type="datetime"
            clearable
            format="dd.MM.yyyy HH:mm"
            placeholder="Без срока"
            style="width: 100%" /></FxFormItem
      ></FxGi>
      <FxGi v-if="!fromMessage"
        ><FxFormItem label="Приоритет"
          ><FxSelect
            v-model:value="form.priority"
            aria-label="Приоритет"
            :options="priorities" /></FxFormItem
      ></FxGi>
    </FxGrid>
    <FxFlex vertical :size="16">
      <FxCheckbox v-if="can('tasks.task.accept')" v-model:checked="form.requires_acceptance" :disabled="awaitingConfirmation"
        >Проверить результат перед завершением</FxCheckbox
      >
      <small v-if="form.requires_acceptance && can('tasks.task.accept')">
        Исполнитель сдаст текст или ссылку. После проверки результат можно принять или вернуть на доработку.
      </small>
      <FxDraftOptions
        v-if="draft"
        :shared="draft.shared.value"
        :conflict="draft.conflict.value"
        :failed="draft.failed.value"
        @toggle="draft.toggle"
        @reconcile="draft.reconcile"
      />
      <FxAlert type="error" v-if="error" role="alert">{{ error }}</FxAlert>
      <FxFlex justify="end">
        <FxButton v-if="fromMessage" :disabled="busy" @click="emit('close')">Отмена</FxButton>
        <FxButton v-else :disabled="busy" @click="discard">Удалить черновик</FxButton>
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
