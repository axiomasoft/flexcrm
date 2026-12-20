<script setup lang="ts">
import { computed, onScopeDispose, ref, shallowRef, watch } from 'vue'
import { FxTag, FxTextField } from '~/components/ui/controls'
import { type CellResult, isTaskResultUrl } from '~/core/api/cellTransport'
import type { Task } from '~/core/contracts/workspace'

import { useWorkspaceExtensions } from '~/composables/useWorkspaceExtensions'
import type { DriveChoice } from '~/core/contracts/extensions'

import { useRouter } from 'vue-router'
const router = useRouter()
const { DrivePicker, locateDrive } = useWorkspaceExtensions()
async function openResult(file: Pin & { revisionKind?: string }) {
  const current = generation
  try {
    const drive = await locateDrive(file.nodeId)
    if (current !== generation) return
    await router.push(file.revisionKind === 'document'
      ? { path: '/doc/' + file.nodeId, query: { revisionId: file.revisionId } }
      : { path: '/drive/files', query: { drive, node: file.nodeId, revision: file.revisionId } })
  } catch {
    if (current === generation) message.value = 'Редакция недоступна.'
  }
}
type Pin = Pick<DriveChoice, 'nodeId' | 'revisionId'>
const files = ref<Pin[]>([])
const picking = ref(false)
function selectFile(choice: DriveChoice) {
  picking.value = false
  if (choice.mode !== 'pin' || locked.value || kind.value !== 'files' || files.value.length >= 10) return
  if (!files.value.some(f => f.nodeId === choice.nodeId && f.revisionId === choice.revisionId))
    files.value.push({ nodeId: choice.nodeId, revisionId: choice.revisionId })
}
type Action = 'submit' | 'reject' | 'accept' | 'cancel' | 'complete'
type Attempt = {
  attemptNo: number
  reviewState: 'pending' | 'accepted' | 'returned' | 'cancelled'
  version: number
  result?: { text?: string; url?: string; files?: (Pin & { revisionKind?: string })[] }
  reason?: string | null
}
type Command = {
  id: string
  action: Action
  key: string
  body: {
    version: number
    result?: { text: string } | { url: string } | { files: Pin[] }
    attemptNo?: number
    confirmCancelPending?: true
    rejectReason?: string
  }
}
const props = defineProps<{
  task: Task
  accessScope: string
  disabled: boolean
  actions: CellResult<'tasks.task.get'>['data']['actions']
  resultFormats?: CellResult<'tasks.task.get'>['data']['resultFormats']
  history: (id: string, cursor?: string) => Promise<{ items: Attempt[]; nextCursor: string | null }>
  transition: (command: Command) => Promise<void>
}>()
const emit = defineEmits<{ refresh: []; busy: [boolean]; dirty: [boolean] }>()
const labels = { pending: 'На проверке', accepted: 'Принято', returned: 'На доработке', cancelled: 'Отменено' }
const attempts = ref<Attempt[]>([])
const next = ref<string | null>(null)
const formats = computed(() => props.actions.includes('submit')
  ? (['text', 'url', 'files'] as const).filter((option) => props.resultFormats?.includes(option))
  : [])
const kind = ref<'text' | 'url' | 'files'>()
const result = ref('')
const reason = ref('')
const loading = ref(false)
const sending = ref(false)
const failed = ref(false)
const stale = ref(false)
const message = ref('')
const retry = shallowRef<Command | null>(null)
const pending = computed(() => attempts.value.find((row) => row.reviewState === 'pending'))
const locked = computed(() => props.disabled || sending.value || loading.value || !!retry.value || stale.value || failed.value)
const size = (value: string) => new TextEncoder().encode(value).length
const canSubmit = computed(() => kind.value && formats.value.includes(kind.value) && (kind.value === 'files' ? files.value.length > 0 : kind.value === 'text'
  ? !!result.value.trim() && !result.value.includes('\0') && size(result.value) <= 16384
  : isTaskResultUrl(result.value)))
const canReject = computed(() => !!reason.value.trim() && !reason.value.includes('\0') &&
  reason.value.length <= 2000 && size(reason.value) <= 4096)
let generation = 0

async function load(cursor?: string) {
  if (loading.value || !props.accessScope) return
  const current = generation
  loading.value = true
  failed.value = false
  message.value = ''
  try {
    const page = await props.history(props.task.id, cursor)
    if (current !== generation) return
    attempts.value = cursor ? [...attempts.value, ...page.items] : page.items
    next.value = page.nextCursor
  } catch {
    if (current !== generation) return
    attempts.value = []
    next.value = null
    failed.value = true
    message.value = 'Не удалось прочитать историю. Проверьте доступ и повторите загрузку.'
  } finally {
    if (current === generation) loading.value = false
  }
}

function start(action: Action) {
  if (locked.value || !props.actions.includes(action)) return
  const body: Command['body'] = { version: props.task.version }
  if (action === 'submit') {
    if (!canSubmit.value) return
    body.result = kind.value === 'files' ? { files: [...files.value] } : kind.value === 'text' ? { text: result.value } : { url: result.value }
  } else if (action === 'reject') {
    if (!canReject.value) return
    body.rejectReason = reason.value.trim()
  }
  if (pending.value && (action === 'accept' || action === 'reject' || action === 'cancel')) {
    body.attemptNo = pending.value.attemptNo
    if (action === 'cancel') {
      if (!window.confirm('Отменить задачу и закрыть попытку №' + body.attemptNo + '?')) return
      body.confirmCancelPending = true
    }
  }
  void send({ id: props.task.id, action, body, key: crypto.randomUUID() })
}

async function send(command: Command) {
  if (props.disabled || sending.value || !props.accessScope || !props.actions.includes(command.action)) return
  if (command.action === 'submit') {
    const submitted = command.body.result
    if (!submitted || !formats.value.includes('files' in submitted ? 'files' : 'text' in submitted ? 'text' : 'url')) return
  }
  const current = generation
  sending.value = true
  emit('busy', true)
  message.value = ''
  try {
    await props.transition(command)
    if (current !== generation) return
    retry.value = null
    reason.value = result.value = ''
    stale.value = true
    emit('refresh')
  } catch (error) {
    if (current !== generation) return
    const { status, errorCode: code } = (error ?? {}) as { status?: number; errorCode?: string }
    if (!status || status >= 500 || status === 408 || code === 'command_in_progress') {
      retry.value = command
      message.value = 'Ответ не получен. Повторите исходную команду.'
      return
    }
    retry.value = null
    if ([401, 403, 404, 409].includes(status)) {
      attempts.value = []
      next.value = null
      stale.value = true
      message.value = status === 409 ? 'Задача изменилась. Обновите карточку.' : 'Нет доступа к результату.'
      emit('refresh')
    } else {
      message.value = 'Не удалось сохранить результат. Проверьте введённые данные.'
    }
  } finally {
    if (current === generation) {
      sending.value = false
      emit('busy', false)
    }
  }
}

watch([() => props.accessScope, () => props.task.id, () => props.task.version, () => formats.value.join()], () => {
  generation++
  sending.value = loading.value = failed.value = stale.value = false
  attempts.value = []
  next.value = retry.value = null
  result.value = reason.value = message.value = ''
  files.value = []
  picking.value = false
  kind.value = formats.value[0]
  emit('busy', false)
  void load()
}, { immediate: true })
watch(() => !!(files.value.length || result.value || reason.value || retry.value), (value) => emit('dirty', value))
onScopeDispose(() => { generation++ })
</script>

<template>
  <section v-if="accessScope" class="stack" aria-label="Результат задачи" data-testid="task-result">
    <strong>Результат задачи</strong>
    <p v-if="message" role="alert">{{ message }}</p>
    <FxButton v-if="failed" :disabled="loading" @click="load()">Загрузить историю</FxButton>
    <FxButton v-if="retry" :disabled="disabled || sending || !actions.includes(retry.action)" @click="send(retry)">
      Повторить команду
    </FxButton>
    <article v-for="row in attempts" :key="row.attemptNo" :data-attempt="row.attemptNo">
      <div class="row">
        <strong>Попытка №{{ row.attemptNo }}</strong>
        <FxTag>{{ labels[row.reviewState] }}</FxTag>
      </div>
      <p v-if="row.result?.text">{{ row.result.text }}</p>
      <a v-else-if="row.result?.url && isTaskResultUrl(row.result.url)" :href="row.result.url" target="_blank" rel="noopener noreferrer">
        {{ row.result?.url }}
      </a>
      <FxButton v-for="(file, index) in row.result?.files" :key="file.revisionId" @click="openResult(file)">Редакция {{ index + 1 }}</FxButton>
      <p v-if="row.reason">Причина возврата — {{ row.reason }}</p>
    </article>
    <FxButton v-if="next" :disabled="locked" @click="load(next)">Предыдущие попытки</FxButton>
    <template v-if="formats.length">
      <div class="row">
        <FxButton v-for="option in formats" :key="option" :disabled="locked"
          :aria-pressed="kind === option" @click="kind = option">
          {{ option === 'files' ? 'Файлы' : option === 'text' ? 'Текст' : 'Ссылка' }}
        </FxButton>
      </div>
      <template v-if="kind === 'files'">
        <FxButton :disabled="locked || files.length >= 10" @click="picking = true">Выбрать редакцию</FxButton>
        <FxButton v-for="(file, index) in files" :key="file.revisionId" :disabled="locked" @click="files.splice(index, 1)">Убрать редакцию {{ file.revisionId }}</FxButton>
        <DrivePicker v-if="picking" purpose="task_result" @close="picking = false" @select="selectFile" />
      </template>
      <FxTextField v-else v-model:value="result" :disabled="locked" :type="kind === 'text' ? 'textarea' : 'text'"
        :placeholder="kind === 'text' ? 'Что выполнено?' : 'https://'" :maxlength="kind === 'text' ? 16384 : 2048" />
      <FxButton type="primary" :disabled="locked || !canSubmit" @click="start('submit')">Сдать результат</FxButton>
    </template>
    <FxTextField v-if="actions.includes('reject')" v-model:value="reason" type="textarea"
      :disabled="locked" placeholder="Что доработать?" :maxlength="2000" />
    <div class="row">
      <FxButton v-if="actions.includes('accept')" type="primary" :disabled="locked" @click="start('accept')">Принять</FxButton>
      <FxButton v-if="actions.includes('reject')" :disabled="locked || !canReject" @click="start('reject')">Вернуть на доработку</FxButton>
      <FxButton v-if="actions.includes('complete') && !task.requires_acceptance" :disabled="locked" @click="start('complete')">Завершить</FxButton>
      <FxButton v-if="actions.includes('cancel')" :disabled="locked" @click="start('cancel')">Отменить задачу</FxButton>
    </div>
  </section>
</template>

<style scoped>
article { padding-block: 0.5rem; border-block-start: 1px solid currentColor; overflow-wrap: anywhere; }
p { white-space: pre-wrap; overflow-wrap: anywhere; }
</style>
