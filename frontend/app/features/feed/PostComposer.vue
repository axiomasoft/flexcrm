<script setup lang="ts">
import { computed, inject, onMounted, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxInput from '~/components/ui/FxInput.vue'
import { workspaceExtensions } from '~/core/contracts/extensions'
import { useSessionStore } from '~/stores/session.store'

export interface DraftSubject {
  subject_company_id: string
  subject_type: 'event' | 'task' | 'deal' | 'file' | 'document' | 'canvas'
  subject_id: string
}

export interface AudiencePreview {
  surface: string
  target_id: string
  recipient_count: number
}

const props = withDefaults(defineProps<{
  companyId: string
  pollFeatureEnabled?: boolean
}>(), {
  pollFeatureEnabled: true,
})

const emit = defineEmits<{
  (e: 'published', payload: { id?: string; operation_id?: string; status: string }): void
  (e: 'close'): void
}>()

const DRAFT_KEY = 'flexcrm:feed:composer:draft:v1'
const session = useSessionStore()
const extensions = inject(workspaceExtensions, null)

const kind = ref<'post' | 'announcement' | 'poll'>('post')
const title = ref('')
const body = ref('')
const surface = ref<'company.feed' | 'dept.feed' | 'group.feed' | 'holding.feed'>('company.feed')
const targetId = ref('')
const departmentPath = ref('')
const requiresAck = ref(false)
const ackDeadlineAt = ref('')
const pollOptions = ref<string[]>(['', ''])
const pollAnonymous = ref(false)
const pollMultiple = ref(false)
const pollChangeable = ref(false)
const pollClosesAt = ref('')
const pollGatedNotice = ref<string | null>(null)
const subjects = ref<DraftSubject[]>([])
const newSubjectType = ref<DraftSubject['subject_type']>('file')
const newSubjectId = ref('')

const busy = ref(false)
const error = ref<string | null>(null)
const statusMessage = ref<string | null>(null)
const preview = ref<AudiencePreview | null>(null)

const isHolding = computed(() => surface.value === 'holding.feed')
const needsTarget = computed(() => surface.value === 'dept.feed' || surface.value === 'group.feed')

watch(isHolding, (holding) => {
  if (holding) {
    requiresAck.value = false
  }
})

function saveDraft() {
  try {
    sessionStorage.setItem(DRAFT_KEY, JSON.stringify({
      kind: kind.value,
      title: title.value,
      body: body.value,
      surface: surface.value,
      targetId: targetId.value,
      departmentPath: departmentPath.value,
      requiresAck: requiresAck.value,
      subjects: subjects.value,
    }))
  } catch {
    // ignore storage quota errors
  }
}

function clearDraft() {
  try {
    sessionStorage.removeItem(DRAFT_KEY)
  } catch {
    // ignore
  }
}

onMounted(() => {
  try {
    const raw = sessionStorage.getItem(DRAFT_KEY)
    if (!raw) return
    const parsed = JSON.parse(raw)
    if (typeof parsed.title === 'string') title.value = parsed.title
    if (typeof parsed.body === 'string') body.value = parsed.body
    if (parsed.kind === 'post' || parsed.kind === 'announcement') kind.value = parsed.kind
    if (['company.feed', 'dept.feed', 'group.feed', 'holding.feed'].includes(parsed.surface)) {
      surface.value = parsed.surface
    }
    if (typeof parsed.targetId === 'string') targetId.value = parsed.targetId
    if (typeof parsed.departmentPath === 'string') departmentPath.value = parsed.departmentPath
    if (typeof parsed.requiresAck === 'boolean') requiresAck.value = parsed.requiresAck
    if (Array.isArray(parsed.subjects)) subjects.value = parsed.subjects
  } catch {
    // ignore invalid draft
  }
})

watch([kind, title, body, surface, targetId, departmentPath, requiresAck, subjects], saveDraft, { deep: true })

function addSubject() {
  const id = newSubjectId.value.trim()
  if (!id) return
  subjects.value.push({
    subject_company_id: props.companyId,
    subject_type: newSubjectType.value,
    subject_id: id,
  })
  newSubjectId.value = ''
}

function selectKind(next: 'post' | 'announcement' | 'poll') {
  pollGatedNotice.value = null
  if (next === 'poll' && !props.pollFeatureEnabled) {
    pollGatedNotice.value = 'Опросы недоступны на текущем тарифе. Введённый текст сохранён.'
    return
  }
  kind.value = next
}

function addPollOption() {
  if (pollOptions.value.length < 50) {
    pollOptions.value.push('')
  }
}

function removePollOption(index: number) {
  if (pollOptions.value.length > 2) {
    pollOptions.value.splice(index, 1)
  }
}

function removeSubject(index: number) {
  subjects.value.splice(index, 1)
}

function openEventEditor() {
  extensions?.openEventEditor?.({ mode: 'create' })
}

function authHeaders(extra: Record<string, string> = {}): Record<string, string> {
  const headers: Record<string, string> = {
    'Content-Type': 'application/json',
    Accept: 'application/json',
    ...extra,
  }
  if (session.activeCompanyId) headers['FlexCrm-Company-Id'] = session.activeCompanyId
  if (session.activeRoleId) headers['FlexCrm-Active-Role'] = session.activeRoleId
  return headers
}

async function previewAudience() {
  error.value = null
  try {
    const res = await fetch('/api/v1/feed/posts/preview-audience', {
      method: 'POST',
      headers: authHeaders(),
      body: JSON.stringify({
        surface: surface.value,
        target_id: needsTarget.value ? targetId.value || null : null,
        department_path: surface.value === 'dept.feed' ? departmentPath.value || null : null,
        requires_ack: requiresAck.value,
      }),
    })
    if (!res.ok) {
      error.value = `Не удалось получить предпросмотр аудитории (${res.status})`
      return
    }
    preview.value = await res.json()
  } catch (err) {
    error.value = err instanceof Error ? err.message : 'Ошибка предпросмотра аудитории'
  }
}

async function submit() {
  error.value = null
  statusMessage.value = null
  if (!title.value.trim()) {
    error.value = kind.value === 'poll' ? 'Укажите вопрос опроса' : 'Укажите заголовок записи'
    return
  }
  if (kind.value === 'poll') {
    const cleanOptions = pollOptions.value.map(o => o.trim()).filter(Boolean)
    if (cleanOptions.length < 2) {
      error.value = 'Укажите минимум два варианта ответа'
      return
    }
    busy.value = true
    try {
      const closesAt = pollClosesAt.value
        ? new Date(pollClosesAt.value).toISOString()
        : new Date(Date.now() + 7 * 24 * 3600 * 1000).toISOString()
      const res = await fetch('/api/v1/polls', {
        method: 'POST',
        headers: authHeaders({ 'Idempotency-Key': crypto.randomUUID() }),
        body: JSON.stringify({
          question: title.value.trim(),
          options: cleanOptions,
          is_anonymous: pollAnonymous.value,
          allow_multiple: pollMultiple.value,
          allow_vote_change: pollChangeable.value,
          closes_at: closesAt,
        }),
      })
      const payload = await res.json().catch(() => ({}))
      if (!res.ok) {
        error.value = payload.detail || payload.message || `Ошибка создания опроса (${res.status})`
        return
      }
      clearDraft()
      title.value = ''
      body.value = ''
      pollOptions.value = ['', '']
      emit('published', { id: payload.post_id, status: 'published' })
    } catch (err) {
      error.value = err instanceof Error ? err.message : 'Ошибка сети при создании опроса'
    } finally {
      busy.value = false
    }
    return
  }
  if (needsTarget.value && !targetId.value.trim()) {
    error.value = 'Укажите идентификатор цели для выбранной поверхности'
    return
  }

  busy.value = true
  try {
    const idempotencyKey = crypto.randomUUID()
    const res = await fetch('/api/v1/feed/posts', {
      method: 'POST',
      headers: authHeaders({ 'Idempotency-Key': idempotencyKey }),
      body: JSON.stringify({
        kind: kind.value,
        title: title.value.trim(),
        body: body.value.trim() || null,
        surface: surface.value,
        target_id: needsTarget.value ? targetId.value.trim() : null,
        department_path: surface.value === 'dept.feed' ? departmentPath.value.trim() || null : null,
        requires_ack: isHolding.value ? false : requiresAck.value,
        ack_deadline_at: kind.value === 'announcement' && ackDeadlineAt.value ? new Date(ackDeadlineAt.value).toISOString() : null,
        subjects: subjects.value,
      }),
    })
    const payload = await res.json().catch(() => ({}))
    if (res.status === 202) {
      statusMessage.value = 'Публикация принята в обработку'
      clearDraft()
      title.value = ''
      body.value = ''
      subjects.value = []
      emit('published', { operation_id: payload.operation_id, status: 'pending' })
      return
    }
    if (!res.ok) {
      error.value = payload.detail || payload.message || `Ошибка публикации (${res.status})`
      return
    }
    clearDraft()
    title.value = ''
    body.value = ''
    subjects.value = []
    emit('published', { id: payload.id, status: 'published' })
  } catch (err) {
    error.value = err instanceof Error ? err.message : 'Ошибка сети при публикации'
  } finally {
    busy.value = false
  }
}

function onKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape') {
    emit('close')
  }
}
</script>

<template>
  <form
    class="fx-post-composer"
    data-feed-composer
    @submit.prevent="submit"
    @keydown="onKeydown"
  >
    <FxAlert v-if="error" type="error" :title="error" data-feed-composer-error />
    <FxAlert v-if="pollGatedNotice" type="warning" :title="pollGatedNotice" data-feed-composer-poll-gated />
    <FxAlert v-if="statusMessage" type="info" :title="statusMessage" data-feed-composer-status />

    <div class="fx-post-composer__row" role="tablist" aria-label="Тип публикации">
      <FxButton
        size="small"
        :type="kind === 'post' ? 'primary' : 'default'"
        attr-type="button"
        data-feed-kind-tab="post"
        @click="selectKind('post')"
      >
        Сообщение
      </FxButton>
      <FxButton
        size="small"
        :type="kind === 'announcement' ? 'primary' : 'default'"
        attr-type="button"
        data-feed-kind-tab="announcement"
        @click="selectKind('announcement')"
      >
        Объявление
      </FxButton>
      <FxButton
        size="small"
        :type="kind === 'poll' ? 'primary' : 'default'"
        attr-type="button"
        data-feed-kind-tab="poll"
        @click="selectKind('poll')"
      >
        Опрос
      </FxButton>
    </div>

    <div class="fx-post-composer__row">
      <label class="fx-post-composer__label">
        Тип
        <select :value="kind" data-feed-composer-kind @change="selectKind(($event.target as HTMLSelectElement).value as 'post' | 'announcement' | 'poll')">
          <option value="post">Сообщение</option>
          <option value="announcement">Объявление</option>
          <option value="poll">Опрос</option>
        </select>
      </label>
      <label class="fx-post-composer__label">
        Аудитория
        <select v-model="surface" data-feed-composer-surface>
          <option value="company.feed">Компания</option>
          <option value="dept.feed">Отдел</option>
          <option value="group.feed">Группа / Проект</option>
          <option value="holding.feed">Холдинг</option>
        </select>
      </label>
      <label v-if="!isHolding && kind === 'announcement'" class="fx-post-composer__checkbox">
        <input v-model="requiresAck" type="checkbox" data-feed-composer-ack>
        Требовать ознакомление
      </label>
      <label v-if="kind === 'announcement' && requiresAck" class="fx-post-composer__label">
        Срок ознакомления
        <input v-model="ackDeadlineAt" type="datetime-local" data-feed-composer-ack-deadline>
      </label>
    </div>

    <div v-if="kind === 'poll'" class="fx-post-composer__poll" data-feed-composer-poll-form>
      <div class="fx-post-composer__row">
        <label class="fx-post-composer__checkbox">
          <input v-model="pollAnonymous" type="checkbox" data-feed-poll-anonymous>
          Анонимный опрос
        </label>
        <label class="fx-post-composer__checkbox">
          <input v-model="pollMultiple" type="checkbox" data-feed-poll-multiple>
          Несколько вариантов
        </label>
        <label class="fx-post-composer__checkbox">
          <input v-model="pollChangeable" type="checkbox" data-feed-poll-changeable>
          Разрешить смену голоса
        </label>
        <label class="fx-post-composer__label">
          Закрыть до
          <input v-model="pollClosesAt" type="datetime-local" data-feed-poll-closes-at>
        </label>
      </div>
      <div v-for="(_, idx) in pollOptions" :key="idx" class="fx-post-composer__row">
        <FxInput
          v-model="pollOptions[idx]"
          :placeholder="`Вариант ответа ${idx + 1}`"
          :data-feed-poll-option="idx"
        />
        <FxButton v-if="pollOptions.length > 2" size="tiny" quaternary attr-type="button" @click="removePollOption(idx)">
          Удалить
        </FxButton>
      </div>
      <FxButton size="tiny" secondary attr-type="button" data-feed-poll-add-option @click="addPollOption">
        Добавить вариант
      </FxButton>
    </div>

    <div v-if="needsTarget" class="fx-post-composer__row">
      <FxInput
        v-model="targetId"
        placeholder="UUID цели (отдела или группы)"
        data-feed-composer-target
      />
      <FxInput
        v-if="surface === 'dept.feed'"
        v-model="departmentPath"
        placeholder="Путь отдела (ltree)"
        data-feed-composer-dept-path
      />
    </div>

    <FxInput
      v-model="title"
      placeholder="Заголовок записи"
      data-feed-composer-title
    />

    <FxInput
      v-model="body"
      type="textarea"
      placeholder="Текст сообщения..."
      data-feed-composer-body
    />

    <div class="fx-post-composer__subjects">
      <select v-model="newSubjectType" data-feed-composer-subject-type>
        <option value="file">Файл (Vaulter)</option>
        <option value="task">Задача</option>
        <option value="event">Событие</option>
        <option value="deal">Сделка</option>
      </select>
      <FxInput
        v-model="newSubjectId"
        placeholder="UUID связанного объекта"
        data-feed-composer-subject-id
      />
      <FxButton size="small" secondary attr-type="button" data-feed-composer-add-subject @click="addSubject">
        Прикрепить
      </FxButton>
      <FxButton size="small" quaternary attr-type="button" data-feed-composer-event @click="openEventEditor">
        Создать событие
      </FxButton>
    </div>

    <ul v-if="subjects.length > 0" class="fx-post-composer__subject-list">
      <li v-for="(item, idx) in subjects" :key="`${item.subject_type}:${item.subject_id}:${idx}`">
        <span>{{ item.subject_type }}: {{ item.subject_id }}</span>
        <FxButton size="tiny" quaternary attr-type="button" @click="removeSubject(idx)">
          Удалить
        </FxButton>
      </li>
    </ul>

    <div v-if="preview" class="fx-post-composer__preview" data-feed-audience-preview>
      Получателей: {{ preview.recipient_count }} ({{ preview.surface }})
    </div>

    <div class="fx-post-composer__actions">
      <FxButton size="small" secondary attr-type="button" data-feed-preview-btn @click="previewAudience">
        Предпросмотр аудитории
      </FxButton>
      <FxButton size="small" quaternary attr-type="button" data-feed-composer-cancel @click="emit('close')">
        Отмена
      </FxButton>
      <FxButton size="small" type="primary" attr-type="submit" :loading="busy" data-feed-publish-btn>
        Опубликовать
      </FxButton>
    </div>
  </form>
</template>

<style scoped>
.fx-post-composer {
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding: 16px;
  border-radius: 10px;
  border: 1px solid var(--fx-border, #e2e8f0);
  background: var(--fx-surface, #ffffff);
}
.fx-post-composer__row,
.fx-post-composer__subjects,
.fx-post-composer__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}
.fx-post-composer__label {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 13px;
}
.fx-post-composer__checkbox {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 13px;
}
.fx-post-composer__subject-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.fx-post-composer__preview {
  font-size: 13px;
  color: var(--fx-text-muted, #475569);
}
</style>
