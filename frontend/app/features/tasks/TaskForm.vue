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
import FxDraftOptions from '~/components/ui/FxDraftOptions.vue'
import { useDraft } from '~/composables/useDraft'
import { computed, onScopeDispose, ref, shallowRef, watch } from 'vue'
import { getApiClient } from '~/core/api/clientSingleton'
import { unavailable } from '~/core/api/cellTransport'
import { ApiError } from '~/core/contracts/problem.contracts'
import { useSessionStore } from '~/stores/session.store'
import { describeTaskError, type TaskErrorInfo } from './taskList'
import type { taskFromMessage } from './index'
import * as v from 'valibot'
import { CreatedSchema } from '~/core/contracts/workspace'
import { useWorkspace } from '~/composables/useWorkspace'
const props = defineProps<{
  projectId: string
  initialDueAt?: number | null
  fromMessage?: ReturnType<typeof taskFromMessage>
}>()
const session = useSessionStore()
const controller = new AbortController()
onScopeDispose(() => controller.abort())
const checkTaskList = ref(false)
const submitted = ref(false)
const inFlight = ref(false)
const submitError = ref<TaskErrorInfo | null>(null)
const emit = defineEmits<{ close: []; created: [id: string] }>()
const { api, state, project, refresh, busy, run, error: optionsError, retry: retryOptions, can } = useWorkspace({ view: 'options' })
const isBusy = computed(() => busy.value || inFlight.value)
watch(() => session.queryScope, () => {
  controller.abort()
  emit('close')
}, { flush: 'sync' })
defineExpose({ busy: isBusy })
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
  due_at: props.initialDueAt ?? null,
  priority: 2,
  requires_acceptance: false,
})
const isEmpty = (item: v.InferOutput<typeof formSchema>) =>
  !item.title &&
  !item.description &&
  item.due_at === (props.initialDueAt ?? null) &&
  !item.requires_acceptance &&
  item.priority === 2 &&
  item.project_id === (props.projectId || null) &&
  (!item.assignee_id || item.assignee_id === state.value?.actor)
// A message command belongs to this opening, never to the ordinary task draft.
const draft = props.fromMessage ? undefined : useDraft(
  ['task', 'new', props.projectId],
  formSchema,
  initial,
  isEmpty,
)
const form = draft?.value ?? ref(initial())
if (!props.fromMessage && props.initialDueAt != null && !form.value.title && !form.value.description && form.value.due_at === null) {
  form.value.due_at = props.initialDueAt
}
// Replay through taskFromMessage so the original context and key are checked again.
const messagePayload = shallowRef<typeof form.value>()
const fieldsLocked = computed(() => isBusy.value || !!messagePayload.value || !can('tasks.task.create'))
const isDirty = computed(() => !isEmpty(form.value))
const moreOpen = ref(
  Boolean(form.value.description || form.value.priority !== 2 || form.value.requires_acceptance),
)
watch(
  () => Boolean(form.value.description || form.value.priority !== 2 || form.value.requires_acceptance),
  (hasExtras) => {
    if (hasExtras) moreOpen.value = true
  },
)
const fieldErrors = computed(() => {
  const errors: { title?: string; assignee_id?: string; due_at?: string; description?: string } = {}
  const trimmedTitle = form.value.title.trim()
  if (!trimmedTitle) {
    errors.title = 'Укажите название задачи.'
  } else if (props.fromMessage && /[\x00-\x1f\x7f]/.test(trimmedTitle)) {
    errors.title = 'Название не должно содержать управляющих символов.'
  } else if (trimmedTitle.length > 255) {
    errors.title = 'Название не должно превышать 255 символов.'
  }
  if (!form.value.assignee_id) {
    errors.assignee_id = 'Выберите исполнителя.'
  }
  if (
    form.value.due_at !== null &&
    (!Number.isFinite(form.value.due_at) || Number.isNaN(new Date(form.value.due_at).getTime()))
  ) {
    errors.due_at = 'Укажите корректную дату и время.'
  }
  if (!props.fromMessage && form.value.description.length > 10000) {
    errors.description = 'Описание не должно превышать 10 000 символов.'
  }
  return errors
})
const hasValidationErrors = computed(() => Object.keys(fieldErrors.value).length > 0)
const optionsErrorInfo = computed(() =>
  optionsError.value ? describeTaskError(new Error(optionsError.value), 'Не удалось загрузить справочники.') : null,
)
const errorMessage = computed(() => submitError.value?.message || '')
const canRetrySubmit = computed(() =>
  Boolean(messagePayload.value && submitError.value?.retryable),
)
function discard() {
  if (isDirty.value && !window.confirm('Удалить черновик задачи?')) return
  submitError.value = null
  submitted.value = false
  draft?.clear()
  emit('close')
}
function cancelFromMessage() {
  if (
    messagePayload.value &&
    !window.confirm('Создание задачи ещё не подтверждено. Закрыть форму?')
  ) {
    return
  }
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
    if (!fieldsLocked.value && users.value && !users.value.some((u) => u.id === form.value.assignee_id))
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
  if (controller.signal.aborted || isBusy.value || checkTaskList.value || !can('tasks.task.create')) return
  submitted.value = true
  submitError.value = null
  if (!messagePayload.value && hasValidationErrors.value) {
    if (fieldErrors.value.description) moreOpen.value = true
    return
  }
  inFlight.value = true
  void run(async () => {
    try {
      if (props.fromMessage) {
        const call = getApiClient().call
        if (!call) throw unavailable()
        const payload = messagePayload.value ?? { ...form.value }
        const command = props.fromMessage.submit(payload, session.contextHeaders)
        messagePayload.value = payload
        let result
        try {
          result = await call('tasks.task.create_from_source', command.body, command.context, controller.signal)
        } catch (failure) {
          const info = describeTaskError(failure, 'Не удалось создать задачу из сообщения.')
          if (
            failure instanceof ApiError &&
            ([400, 401, 403, 404, 422].includes(failure.status) ||
              (failure.status === 409 && info.code !== 'command_in_progress'))
          ) {
            props.fromMessage.settled()
            messagePayload.value = undefined
            submitError.value = info
            return
          }
          submitError.value = {
            ...info,
            retryable: true,
            message: 'Создание не подтверждено. Повторите отправку, чтобы проверить результат.',
          }
          return
        }
        controller.signal.throwIfAborted()
        props.fromMessage.settled()
        messagePayload.value = undefined
        emit('created', result.id)
        await refresh('task')
        return
      }
      const submittedPayload = JSON.stringify(form.value)
      let task
      try {
        task = v.parse(
          CreatedSchema,
          await api('task', {
            ...form.value,
            title: form.value.title.trim(),
            project_id: form.value.project_id || null,
            due_at: form.value.due_at ? new Date(form.value.due_at).toISOString() : null,
          }),
        )
      } catch (failure) {
        const info = describeTaskError(failure, 'Не удалось создать задачу.')
        if (info.retryable) {
          checkTaskList.value = true
          submitError.value = {
            ...info,
            retryable: false,
            message: 'Ответ не получен. Задача могла сохраниться. Проверьте список задач перед повторной отправкой.',
          }
          await refresh('task')
        } else {
          submitError.value = info
        }
        return
      }
      controller.signal.throwIfAborted()
      if (JSON.stringify(form.value) === submittedPayload) draft?.clear()
      await refresh('task')
      controller.signal.throwIfAborted()
      emit('created', task.id)
    } finally {
      inFlight.value = false
    }
  })
}
</script>
<template>
  <FxForm class="task-form" @submit.prevent="create" :disabled="isBusy || !can('tasks.task.create')">
    <p
      v-if="fromMessage"
      class="task-form__hint"
      :data-source-channel-id="fromMessage.source.channelId"
      :data-source-message-id="fromMessage.source.messageId"
    >
      Основание: сообщение в беседе. Исходное сообщение будет доступно только участникам с правом чтения.
    </p>
    <FxAlert
      v-if="optionsErrorInfo"
      type="warning"
      retry-label="Повторить"
      :retrying="isBusy"
      @retry="retryOptions()"
    >
      {{ optionsErrorInfo.message }}
    </FxAlert>
    <FxFormItem
      label="Название"
      required
      :validation-status="submitted && fieldErrors.title ? 'error' : undefined"
      :feedback="submitted ? fieldErrors.title : undefined"
    >
      <FxTextField
        v-model:value="form.title"
        :input-props="{ 'aria-label': 'Название' }"
        :disabled="fieldsLocked"
        autofocus
        placeholder="Что нужно сделать?"
        :maxlength="255"
      />
    </FxFormItem>
    <FxGrid cols="1 540:2" responsive="self" :x-gap="16">
      <FxGi
        ><FxFormItem
          label="Исполнитель"
          required
          :validation-status="submitted && fieldErrors.assignee_id ? 'error' : undefined"
          :feedback="submitted ? fieldErrors.assignee_id : undefined"
          ><FxSelect
            v-model:value="form.assignee_id"
            :disabled="fieldsLocked"
            aria-label="Исполнитель"
            filterable
            :options="userOptions" /></FxFormItem
      ></FxGi>
      <FxGi
        ><FxFormItem label="Проект"
          ><FxSelect
            v-model:value="form.project_id"
            :disabled="fieldsLocked"
            aria-label="Проект задачи"
            placeholder="Без проекта"
            clearable
            filterable
            :options="projectOptions" /></FxFormItem
      ></FxGi>
      <FxGi
        ><FxFormItem
          label="Крайний срок"
          :validation-status="submitted && fieldErrors.due_at ? 'error' : undefined"
          :feedback="submitted ? fieldErrors.due_at : undefined"
          ><FxDatePicker
            v-model:value="form.due_at"
            :disabled="fieldsLocked"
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
    <details v-if="!fromMessage" class="task-form__more" :open="moreOpen" @toggle="moreOpen = ($event.target as HTMLDetailsElement).open">
      <summary>Дополнительно: описание, приёмка, файлы и связи</summary>
      <FxFlex vertical :size="12" class="task-form__more-body">
        <FxFormItem
          label="Описание"
          :validation-status="submitted && fieldErrors.description ? 'error' : undefined"
          :feedback="submitted ? fieldErrors.description : undefined"
        >
          <FxTextField
            v-model:value="form.description"
            :input-props="{ 'aria-label': 'Описание' }"
            type="textarea"
            :autosize="{ minRows: 3, maxRows: 7 }"
            :maxlength="10000"
            placeholder="Детали и ожидаемый результат"
          />
        </FxFormItem>
        <FxCheckbox
          v-if="can('tasks.task.accept')"
          v-model:checked="form.requires_acceptance"
          :disabled="fieldsLocked"
        >
          Проверить результат перед завершением
        </FxCheckbox>
        <small v-if="form.requires_acceptance && can('tasks.task.accept')" class="task-form__hint">
          Исполнитель сдаст текст, ссылку или редакцию файла. После проверки результат можно принять или вернуть на доработку.
        </small>
        <small class="task-form__hint" data-task-attachments-note>
          Файлы с Диска, чек-лист, подзадачи и напоминания не передаются в запросе создания задачи. Редакции файлов можно прикрепить в карточке задачи после создания (блок «Результат задачи»).
        </small>
      </FxFlex>
    </details>
    <template v-else>
      <FxCheckbox
        v-if="can('tasks.task.accept')"
        v-model:checked="form.requires_acceptance"
        :disabled="fieldsLocked"
      >
        Проверить результат перед завершением
      </FxCheckbox>
      <small v-if="form.requires_acceptance && can('tasks.task.accept')" class="task-form__hint">
        Исполнитель сдаст текст, ссылку или редакцию файла. После проверки результат можно принять или вернуть на доработку.
      </small>
    </template>
    <FxFlex vertical :size="12">
      <FxDraftOptions
        v-if="draft"
        :shared="draft.shared.value"
        :conflict="draft.conflict.value"
        :failed="draft.failed.value"
        :dirty="isDirty"
        @toggle="draft.toggle"
        @reconcile="draft.reconcile"
      />
      <FxAlert
        v-if="errorMessage"
        type="error"
        role="alert"
        :retry-label="canRetrySubmit ? 'Повторить' : ''"
        :retrying="isBusy"
        @retry="create"
      >
        {{ errorMessage }}
      </FxAlert>
      <FxButton v-if="checkTaskList" :disabled="isBusy" @click="checkTaskList = false; submitError = null">
        Список проверен, задачи нет
      </FxButton>
      <div class="task-form__actions">
        <FxButton v-if="fromMessage" :disabled="isBusy" @click="cancelFromMessage">Отмена</FxButton>
        <FxButton v-else :disabled="isBusy" @click="discard">Удалить черновик</FxButton>
        <FxButton
          attr-type="submit"
          type="primary"
          :disabled="isBusy || checkTaskList || !can('tasks.task.create')"
          :loading="isBusy"
          >Создать задачу</FxButton
        >
      </div>
    </FxFlex>
  </FxForm>
</template>

<style scoped lang="scss">
.task-form {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
}
.task-form__hint {
  margin: 0;
  font-size: var(--text-xs);
  color: var(--color-text-muted);
}
.task-form__more {
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  padding: var(--spacing-xs) var(--spacing-sm);
}
.task-form__more > summary {
  cursor: pointer;
  font-weight: 500;
  font-size: var(--text-sm);
  user-select: none;
}
.task-form__more-body {
  padding-top: var(--spacing-sm);
}
.task-form__actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: var(--spacing-xs);
  position: sticky;
  bottom: 0;
  z-index: 1;
  padding-top: var(--spacing-xs);
  padding-bottom: max(0px, env(safe-area-inset-bottom));
  background: var(--color-bg-elevated);
  border-top: 1px solid var(--color-border);
}
@media (max-width: 767px), (pointer: coarse) {
  .task-form__actions :deep(button) {
    min-height: var(--layout-touch-target);
  }
}
</style>
