<script setup lang="ts">
import { computed, inject, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxInput from '~/components/ui/FxInput.vue'
import { workspaceExtensions } from '~/core/contracts/extensions'
import { useSessionStore } from '~/stores/session.store'
import {
  buildFeedScopeKey,
  createScopedAbortController,
  formatFeedAudienceLabel,
  isAbortError,
  isRestrictedAudience,
  readFeedDraft,
  removeFeedDraft,
  writeFeedDraft,
  type FeedPostKind,
  type FeedStorageScope,
  type FeedSurface,
  type StoredDraftSubject,
} from './feedStorage'

export type DraftSubject = StoredDraftSubject

export interface AudiencePreview {
  surface: string
  target_id: string
  recipient_count: number
}

const props = withDefaults(defineProps<{
  companyId: string
  pollFeatureEnabled?: boolean
  initialSurface?: FeedSurface
  initialTargetId?: string
}>(), {
  pollFeatureEnabled: true,
  initialSurface: 'company.feed',
  initialTargetId: '',
})

const emit = defineEmits<{
  (e: 'published', payload: { id?: string; operation_id?: string; status: string }): void
  (e: 'close'): void
}>()

const session = useSessionStore()
const extensions = inject(workspaceExtensions, null)

const kind = ref<FeedPostKind>('post')
const title = ref('')
const body = ref('')
const surface = ref<FeedSurface>(props.initialSurface)
const targetId = ref(props.initialTargetId)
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
const previewLoading = ref(false)
const error = ref<string | null>(null)
const statusMessage = ref<string | null>(null)
const preview = ref<AudiencePreview | null>(null)

let inFlightSubmit = false
let hydratingDraft = false
let submitAbort: { controller: AbortController; cleanup: () => void } | null = null
let previewAbort: { controller: AbortController; cleanup: () => void } | null = null
let pendingIdempotencyKey: string | null = null
let pendingFingerprint: string | null = null

const isHolding = computed(() => surface.value === 'holding.feed')
const needsTarget = computed(() => surface.value === 'dept.feed' || surface.value === 'group.feed')
const audienceLabel = computed(() =>
  formatFeedAudienceLabel(surface.value, needsTarget.value ? targetId.value.trim() || null : null),
)
const audienceRestricted = computed(() => isRestrictedAudience(surface.value))

const currentScope = computed<FeedStorageScope>(() => ({
  companyId: props.companyId || session.activeCompanyId,
  accountId: session.activeAccountId,
  userId: session.identity?.id,
  roleId: session.activeRoleId,
}))
const currentScopeKey = computed(() => buildFeedScopeKey(currentScope.value))

function abortRequests() {
  submitAbort?.controller.abort()
  submitAbort?.cleanup()
  submitAbort = null
  previewAbort?.controller.abort()
  previewAbort?.cleanup()
  previewAbort = null
  inFlightSubmit = false
  busy.value = false
  previewLoading.value = false
}

function resetIdempotency() {
  pendingIdempotencyKey = null
  pendingFingerprint = null
}

function resolveIdempotencyKey(fingerprint: string): string {
  if (pendingIdempotencyKey && pendingFingerprint === fingerprint) {
    return pendingIdempotencyKey
  }
  pendingIdempotencyKey = crypto.randomUUID()
  pendingFingerprint = fingerprint
  return pendingIdempotencyKey
}

function resetFormDefaults() {
  kind.value = 'post'
  title.value = ''
  body.value = ''
  surface.value = props.initialSurface
  targetId.value = props.initialTargetId
  departmentPath.value = ''
  requiresAck.value = false
  ackDeadlineAt.value = ''
  pollOptions.value = ['', '']
  pollAnonymous.value = false
  pollMultiple.value = false
  pollChangeable.value = false
  pollClosesAt.value = ''
  subjects.value = []
  newSubjectId.value = ''
}

function hydrateDraftForScope(scope: FeedStorageScope) {
  hydratingDraft = true
  try {
    resetFormDefaults()
    const saved = readFeedDraft(scope)
    if (!saved) return
    if (saved.kind === 'poll' && !props.pollFeatureEnabled) {
      kind.value = 'post'
    } else {
      kind.value = saved.kind
    }
    title.value = saved.title
    body.value = saved.body
    surface.value = saved.surface
    targetId.value = saved.targetId
    departmentPath.value = saved.departmentPath
    requiresAck.value = saved.surface === 'holding.feed' ? false : saved.requiresAck
    ackDeadlineAt.value = saved.ackDeadlineAt
    pollOptions.value = saved.pollOptions
    pollAnonymous.value = saved.pollAnonymous
    pollMultiple.value = saved.pollMultiple
    pollChangeable.value = saved.pollChangeable
    pollClosesAt.value = saved.pollClosesAt
    subjects.value = saved.subjects
  } finally {
    hydratingDraft = false
  }
}

function saveDraft() {
  if (hydratingDraft) return
  writeFeedDraft(currentScope.value, {
    kind: kind.value,
    title: title.value,
    body: body.value,
    surface: surface.value,
    targetId: targetId.value,
    departmentPath: departmentPath.value,
    requiresAck: requiresAck.value,
    ackDeadlineAt: ackDeadlineAt.value,
    pollOptions: pollOptions.value,
    pollAnonymous: pollAnonymous.value,
    pollMultiple: pollMultiple.value,
    pollChangeable: pollChangeable.value,
    pollClosesAt: pollClosesAt.value,
    subjects: subjects.value,
  })
}

function clearDraft(scope: FeedStorageScope = currentScope.value) {
  removeFeedDraft(scope)
}

watch(isHolding, (holding) => {
  if (holding) {
    requiresAck.value = false
  }
})

// Invalidate audience preview whenever audience parameters change.
watch([surface, targetId, departmentPath, requiresAck], () => {
  preview.value = null
})

watch(
  [
    kind,
    title,
    body,
    surface,
    targetId,
    departmentPath,
    requiresAck,
    ackDeadlineAt,
    pollOptions,
    pollAnonymous,
    pollMultiple,
    pollChangeable,
    pollClosesAt,
    subjects,
  ],
  () => {
    if (!hydratingDraft) {
      resetIdempotency()
      saveDraft()
    }
  },
  { deep: true, flush: 'sync' },
)

// Isolate state and drafts strictly per account/company/user/role scope.
watch(
  () => currentScopeKey.value,
  (nextKey, prevKey) => {
    if (nextKey === prevKey) return
    abortRequests()
    resetIdempotency()
    error.value = null
    statusMessage.value = null
    preview.value = null
    pollGatedNotice.value = null
    hydrateDraftForScope(currentScope.value)
  },
  { flush: 'sync' },
)

onMounted(() => {
  hydrateDraftForScope(currentScope.value)
})

onBeforeUnmount(() => {
  abortRequests()
})

function addSubject() {
  const id = newSubjectId.value.trim()
  const companyId = props.companyId || session.activeCompanyId || ''
  if (!id || !companyId) return
  subjects.value.push({
    subject_company_id: companyId,
    subject_type: newSubjectType.value,
    subject_id: id,
  })
  newSubjectId.value = ''
}

function selectKind(next: FeedPostKind) {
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
  if (needsTarget.value && !targetId.value.trim()) {
    preview.value = null
    error.value = 'Укажите идентификатор цели для предпросмотра аудитории'
    return
  }
  previewAbort?.controller.abort()
  previewAbort?.cleanup()
  const scoped = createScopedAbortController()
  previewAbort = scoped
  const capturedScopeKey = currentScopeKey.value
  error.value = null
  previewLoading.value = true
  try {
    const res = await fetch('/api/v1/feed/posts/preview-audience', {
      method: 'POST',
      headers: authHeaders(),
      signal: scoped.controller.signal,
      body: JSON.stringify({
        surface: surface.value,
        target_id: needsTarget.value ? targetId.value.trim() || null : null,
        department_path: surface.value === 'dept.feed' ? departmentPath.value.trim() || null : null,
        requires_ack: requiresAck.value,
      }),
    })
    if (capturedScopeKey !== currentScopeKey.value || scoped.controller.signal.aborted) return
    if (res.status === 403) {
      preview.value = null
      error.value = 'Недостаточно прав для предпросмотра аудитории (403)'
      return
    }
    if (!res.ok) {
      preview.value = null
      error.value = `Не удалось получить предпросмотр аудитории (${res.status})`
      return
    }
    preview.value = await res.json()
  } catch (err) {
    if (isAbortError(err) || capturedScopeKey !== currentScopeKey.value) return
    preview.value = null
    error.value = err instanceof Error ? err.message : 'Ошибка предпросмотра аудитории'
  } finally {
    scoped.cleanup()
    if (previewAbort === scoped) {
      previewAbort = null
      previewLoading.value = false
    }
  }
}

async function submit() {
  if (inFlightSubmit || busy.value) return
  error.value = null
  statusMessage.value = null
  if (!title.value.trim()) {
    error.value = kind.value === 'poll' ? 'Укажите вопрос опроса' : 'Укажите заголовок записи'
    return
  }
  if (kind.value === 'poll') {
    const cleanOptions = pollOptions.value.map((o) => o.trim()).filter(Boolean)
    if (cleanOptions.length < 2) {
      error.value = 'Укажите минимум два варианта ответа'
      return
    }
    if (pollClosesAt.value) {
      const parsedClose = new Date(pollClosesAt.value).getTime()
      if (Number.isNaN(parsedClose) || parsedClose <= Date.now()) {
        error.value = 'Дата закрытия опроса должна быть в будущем'
        return
      }
    }
    const bodyPayload = {
      question: title.value.trim(),
      options: cleanOptions,
      is_anonymous: pollAnonymous.value,
      allow_multiple: pollMultiple.value,
      allow_vote_change: pollChangeable.value,
      closes_at: pollClosesAt.value
        ? new Date(pollClosesAt.value).toISOString()
        : new Date(Date.now() + 7 * 24 * 3600 * 1000).toISOString(),
    }
    const fingerprint = JSON.stringify({ scope: currentScopeKey.value, endpoint: 'poll', ...bodyPayload })
    const capturedScope = { ...currentScope.value }
    const capturedScopeKey = currentScopeKey.value
    const scoped = createScopedAbortController()
    submitAbort = scoped
    inFlightSubmit = true
    busy.value = true
    try {
      const res = await fetch('/api/v1/polls', {
        method: 'POST',
        headers: authHeaders({ 'Idempotency-Key': resolveIdempotencyKey(fingerprint) }),
        signal: scoped.controller.signal,
        body: JSON.stringify(bodyPayload),
      })
      const payload = await res.json().catch(() => ({}))
      if (capturedScopeKey !== currentScopeKey.value || scoped.controller.signal.aborted) return
      if (res.status === 403) {
        preview.value = null
        error.value = payload.detail || payload.message || 'Недостаточно прав для создания опроса (403)'
        return
      }
      if (!res.ok) {
        error.value = payload.detail || payload.message || `Ошибка создания опроса (${res.status})`
        return
      }
      resetIdempotency()
      clearDraft(capturedScope)
      hydratingDraft = true
      try {
        title.value = ''
        body.value = ''
        pollOptions.value = ['', '']
        pollClosesAt.value = ''
      } finally {
        hydratingDraft = false
      }
      emit('published', { id: payload.post_id, status: 'published' })
    } catch (err) {
      if (isAbortError(err) || capturedScopeKey !== currentScopeKey.value) return
      error.value = err instanceof Error ? err.message : 'Ошибка сети при создании опроса'
    } finally {
      scoped.cleanup()
      if (submitAbort === scoped) {
        submitAbort = null
        inFlightSubmit = false
        busy.value = false
      }
    }
    return
  }

  if (needsTarget.value && !targetId.value.trim()) {
    error.value = 'Укажите идентификатор цели для выбранной поверхности'
    return
  }

  const bodyPayload = {
    kind: kind.value,
    title: title.value.trim(),
    body: body.value.trim() || null,
    surface: surface.value,
    target_id: needsTarget.value ? targetId.value.trim() : null,
    department_path: surface.value === 'dept.feed' ? departmentPath.value.trim() || null : null,
    requires_ack: isHolding.value ? false : requiresAck.value,
    ack_deadline_at:
      kind.value === 'announcement' && requiresAck.value && ackDeadlineAt.value
        ? new Date(ackDeadlineAt.value).toISOString()
        : null,
    subjects: subjects.value,
  }
  const fingerprint = JSON.stringify({ scope: currentScopeKey.value, endpoint: 'post', ...bodyPayload })
  const capturedScope = { ...currentScope.value }
  const capturedScopeKey = currentScopeKey.value
  const scoped = createScopedAbortController()
  submitAbort = scoped
  inFlightSubmit = true
  busy.value = true
  try {
    const res = await fetch('/api/v1/feed/posts', {
      method: 'POST',
      headers: authHeaders({ 'Idempotency-Key': resolveIdempotencyKey(fingerprint) }),
      signal: scoped.controller.signal,
      body: JSON.stringify(bodyPayload),
    })
    const payload = await res.json().catch(() => ({}))
    if (capturedScopeKey !== currentScopeKey.value || scoped.controller.signal.aborted) return
    if (res.status === 202) {
      statusMessage.value = 'Публикация принята в обработку'
      resetIdempotency()
      clearDraft(capturedScope)
      hydratingDraft = true
      try {
        title.value = ''
        body.value = ''
        subjects.value = []
        ackDeadlineAt.value = ''
      } finally {
        hydratingDraft = false
      }
      emit('published', { operation_id: payload.operation_id, status: 'pending' })
      return
    }
    if (res.status === 403) {
      preview.value = null
      error.value = payload.detail || payload.message || 'Недостаточно прав для публикации (403)'
      return
    }
    if (!res.ok) {
      error.value = payload.detail || payload.message || `Ошибка публикации (${res.status})`
      return
    }
    resetIdempotency()
    clearDraft(capturedScope)
    hydratingDraft = true
    try {
      title.value = ''
      body.value = ''
      subjects.value = []
      ackDeadlineAt.value = ''
    } finally {
      hydratingDraft = false
    }
    emit('published', { id: payload.id, status: 'published' })
  } catch (err) {
    if (isAbortError(err) || capturedScopeKey !== currentScopeKey.value) return
    error.value = err instanceof Error ? err.message : 'Ошибка сети при публикации'
  } finally {
    scoped.cleanup()
    if (submitAbort === scoped) {
      submitAbort = null
      inFlightSubmit = false
      busy.value = false
    }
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
        <select
          :value="kind"
          data-feed-composer-kind
          @change="selectKind(($event.target as HTMLSelectElement).value as FeedPostKind)"
        >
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
      :placeholder="kind === 'poll' ? 'Вопрос опроса' : 'Заголовок записи'"
      data-feed-composer-title
    />

    <FxInput
      v-if="kind !== 'poll'"
      v-model="body"
      type="textarea"
      placeholder="Текст сообщения..."
      data-feed-composer-body
    />

    <div v-if="kind !== 'poll'" class="fx-post-composer__subjects">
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

    <div class="fx-post-composer__footer">
      <div
        class="fx-post-composer__audience-summary"
        :class="{ 'fx-post-composer__audience-summary--restricted': audienceRestricted }"
        data-feed-composer-submit-audience
      >
        <span>Аудитория: {{ audienceLabel }}</span>
        <span v-if="audienceRestricted" class="fx-post-composer__restricted-pill">
          Ограниченная аудитория
        </span>
      </div>
      <div class="fx-post-composer__actions">
        <FxButton
          size="small"
          secondary
          attr-type="button"
          :loading="previewLoading"
          :disabled="busy || previewLoading"
          data-feed-preview-btn
          @click="previewAudience"
        >
          Предпросмотр аудитории
        </FxButton>
        <FxButton size="small" quaternary attr-type="button" data-feed-composer-cancel @click="emit('close')">
          Отмена
        </FxButton>
        <FxButton
          size="small"
          type="primary"
          attr-type="submit"
          :loading="busy"
          :disabled="busy"
          data-feed-publish-btn
        >
          Опубликовать
        </FxButton>
      </div>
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
.fx-post-composer__footer {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 10px;
  padding-top: 8px;
  border-top: 1px solid var(--fx-border, #e2e8f0);
}
.fx-post-composer__audience-summary {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  font-size: 13px;
  color: var(--fx-text-muted, #475569);
}
.fx-post-composer__audience-summary--restricted {
  color: var(--fx-warning-text, #9a3412);
}
.fx-post-composer__restricted-pill {
  font-size: 11px;
  font-weight: 600;
  padding: 2px 6px;
  border-radius: 999px;
  background: var(--fx-warning-bg, #ffedd5);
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
@media (max-width: 767px) {
  .fx-post-composer {
    padding: 12px;
  }
  .fx-post-composer__footer,
  .fx-post-composer__actions {
    width: 100%;
    flex-direction: column;
    align-items: stretch;
  }
}
</style>
