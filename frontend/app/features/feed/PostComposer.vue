<script setup lang="ts">
import { computed, defineAsyncComponent, getCurrentInstance, inject, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { routerKey } from 'vue-router'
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
  (e: 'open-event', eventId: string): void
  (e: 'close'): void
}>()

const UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i

const session = useSessionStore()
const extensions = inject(workspaceExtensions, null)
const EventEditor = computed(() => extensions?.EventEditor ?? null)
const router = inject(routerKey, null)
const instance = getCurrentInstance()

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
const errorForbidden = ref(false)
const errorRetryable = ref(false)
const statusMessage = ref<string | null>(null)
const pendingOperation = ref<string>()
let statusTimer: ReturnType<typeof setTimeout> | undefined
let statusAbort: ReturnType<typeof createScopedAbortController> | null = null
let defaultPollDeadline: string | null = null
const unsupportedPoll = computed(() => kind.value === 'poll' && surface.value !== 'company.feed')
const preview = ref<AudiencePreview | null>(null)
const eventEditorOpen = ref(false)
const eventEditorMounted = ref(false)
const lastSavedEvent = ref<{ id: string; title: string } | null>(null)
const subjectLabels = ref<Record<string, string>>({})

let eventEditorTrigger: HTMLElement | null = null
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
const submitButtonLabel = computed(() => {
  if (kind.value === 'poll') return 'Создать опрос'
  if (kind.value === 'announcement') return 'Опубликовать объявление'
  return 'Опубликовать'
})
const eventEditorInitialDraft = computed(() => ({
  title: title.value.trim(),
  description: body.value.trim(),
}))

const currentScope = computed<FeedStorageScope>(() => ({
  companyId: props.companyId || session.activeCompanyId,
  accountId: session.activeAccountId,
  userId: session.identity?.id,
  roleId: session.activeRoleId,
  draftGroup: props.initialSurface === 'group.feed' ? props.initialTargetId.trim() : undefined,
}))
const currentScopeKey = computed(() => buildFeedScopeKey(currentScope.value))

function abortRequests() {
  clearTimeout(statusTimer)
  statusAbort?.controller.abort()
  statusAbort?.cleanup()
  statusAbort = null
  pendingOperation.value = undefined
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
  defaultPollDeadline = null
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
    if (saved.operationId && UUID_RE.test(saved.operationId)) {
      pendingOperation.value = saved.operationId
      void checkPublication()
    } else if (props.initialSurface === 'group.feed') {
      surface.value = props.initialSurface
      targetId.value = props.initialTargetId
    }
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
    operationId: pendingOperation.value,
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
  previewAbort?.controller.abort()
  previewAbort?.cleanup()
  previewAbort = null
  previewLoading.value = false
  preview.value = null
}, { flush: 'sync' })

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
    errorForbidden.value = false
    errorRetryable.value = false
    statusMessage.value = null
    preview.value = null
    pollGatedNotice.value = null
    eventEditorOpen.value = false
    lastSavedEvent.value = null
    subjectLabels.value = {}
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

function extractErrorMessage(
  status: number,
  payload: Record<string, unknown>,
  fallback: string,
): string {
  if (typeof payload.detail === 'string' && payload.detail.trim()) return payload.detail.trim()
  if (typeof payload.message === 'string' && payload.message.trim()) return payload.message.trim()
  if (payload.errors && typeof payload.errors === 'object') {
    for (const value of Object.values(payload.errors as Record<string, unknown>)) {
      if (Array.isArray(value) && typeof value[0] === 'string' && value[0].trim()) {
        return value[0].trim()
      }
      if (typeof value === 'string' && value.trim()) return value.trim()
    }
  }
  return `${fallback} (${status})`
}

function addSubject() {
  const id = newSubjectId.value.trim()
  const companyId = props.companyId || session.activeCompanyId || ''
  if (!id || !companyId) return
  if (!UUID_RE.test(id)) {
    error.value = 'Укажите корректный UUID связанного объекта'
    errorForbidden.value = false
    errorRetryable.value = false
    return
  }
  const duplicate = subjects.value.some(
    (item) => item.subject_type === newSubjectType.value && item.subject_id.toLowerCase() === id.toLowerCase(),
  )
  if (duplicate) {
    error.value = 'Этот объект уже прикреплён к записи'
    errorForbidden.value = false
    errorRetryable.value = false
    return
  }
  error.value = null
  errorForbidden.value = false
  errorRetryable.value = false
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
  const removed = subjects.value[index]
  subjects.value.splice(index, 1)
  if (removed && lastSavedEvent.value?.id === removed.subject_id) {
    lastSavedEvent.value = null
  }
}

function openEventEditor(event?: MouseEvent) {
  eventEditorTrigger = event?.currentTarget instanceof HTMLElement ? event.currentTarget : null
  eventEditorMounted.value = true
  eventEditorOpen.value = true
}

function closeEventEditor() {
  eventEditorOpen.value = false
}

function onEventEditorAfterLeave() {
  void nextTick(() => {
    if (eventEditorTrigger?.isConnected) {
      eventEditorTrigger.focus({ preventScroll: true })
    }
    eventEditorTrigger = null
  })
}

function onEventSaved(saved: { id?: string; title?: string | null }) {
  const eventId = typeof saved?.id === 'string' ? saved.id.trim() : ''
  const companyId = props.companyId || session.activeCompanyId || ''
  if (eventId && companyId) {
    const exists = subjects.value.some(
      (item) => item.subject_type === 'event' && item.subject_id.toLowerCase() === eventId.toLowerCase(),
    )
    if (!exists) {
      subjects.value.push({
        subject_company_id: companyId,
        subject_type: 'event',
        subject_id: eventId,
      })
    }
    const label = typeof saved?.title === 'string' && saved.title.trim() ? saved.title.trim() : eventId
    subjectLabels.value = { ...subjectLabels.value, [`event:${eventId}`]: label }
    lastSavedEvent.value = { id: eventId, title: label }
  }
  eventEditorOpen.value = false
}

function openCalendarEvent(eventId: string) {
  const cleanId = eventId.trim()
  if (!cleanId) return
  emit('open-event', cleanId)
  if (instance?.vnode.props?.onOpenEvent) return
  if (extensions?.openEventEditor) {
    extensions.openEventEditor({ mode: 'view', eventId: cleanId })
    return
  }
  if (router) {
    void router.push({ path: '/work/calendar', query: { eventId: cleanId, mode: 'view' } })
  }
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
    const result = await res.json()
    if (!scoped.controller.signal.aborted && previewAbort === scoped) preview.value = result
  } catch (err) {
    if (scoped.controller.signal.aborted || isAbortError(err) || capturedScopeKey !== currentScopeKey.value) return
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

async function checkPublication() {
  const operation = pendingOperation.value
  if (!operation || statusAbort) return
  clearTimeout(statusTimer)
  const scoped = createScopedAbortController()
  statusAbort = scoped
  statusMessage.value = `Публикация принята в обработку. Операция ${operation}`
  try {
    const response = await fetch(`/api/v1/feed/posts/publish-status/${operation}`, {
      headers: authHeaders(),
      signal: scoped.controller.signal,
    })
    if (!response.ok) throw new Error()
    const result = await response.json()
    if (scoped.controller.signal.aborted) return
    if (result.operation_id !== operation) throw new Error()
    if (result.state === 'published') {
      pendingOperation.value = undefined
      resetIdempotency()
      clearDraft()
      emit('published', { operation_id: operation, id: result.post_id, status: 'published' })
    } else if (result.state === 'failed' || result.state === 'cancelled') {
      pendingOperation.value = undefined
      statusMessage.value = null
      error.value = 'Публикация не выполнена. Черновик сохранён, проверьте его и повторите отправку.'
      resetIdempotency()
      saveDraft()
    } else if (result.state === 'pending' || result.state === 'submitting') {
      statusTimer = setTimeout(checkPublication, 3000)
    } else {
      statusMessage.value = `Итог публикации пока неизвестен. Операция ${operation}`
    }
  } catch {
    if (!scoped.controller.signal.aborted) {
      statusMessage.value = `Не удалось проверить публикацию. Операция ${operation}`
    }
  } finally {
    scoped.cleanup()
    if (statusAbort === scoped) statusAbort = null
  }
}

async function submit() {
  if (inFlightSubmit || busy.value || pendingOperation.value || unsupportedPoll.value) return
  error.value = null
  errorForbidden.value = false
  errorRetryable.value = false
  statusMessage.value = null
  const trimmedTitle = title.value.trim()
  if (!trimmedTitle) {
    error.value = kind.value === 'poll' ? 'Укажите вопрос опроса' : 'Укажите заголовок записи'
    return
  }
  if (trimmedTitle.length > 1024) {
    error.value = kind.value === 'poll' ? 'Вопрос опроса слишком длинный (макс. 1024 символа)' : 'Заголовок слишком длинный (макс. 1024 символа)'
    return
  }
  if (kind.value === 'poll') {
    const cleanOptions = pollOptions.value.map((o) => o.trim()).filter(Boolean)
    if (cleanOptions.length < 2) {
      error.value = 'Укажите минимум два варианта ответа'
      return
    }
    if (cleanOptions.some((o) => o.length > 512)) {
      error.value = 'Вариант ответа слишком длинный (макс. 512 символов)'
      return
    }
    const normalizedSet = new Set(cleanOptions.map((o) => o.toLowerCase()))
    if (normalizedSet.size !== cleanOptions.length) {
      error.value = 'Варианты ответа не должны повторяться'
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
      question: trimmedTitle,
      options: cleanOptions,
      is_anonymous: pollAnonymous.value,
      allow_multiple: pollMultiple.value,
      allow_vote_change: pollChangeable.value,
      closes_at: pollClosesAt.value
        ? new Date(pollClosesAt.value).toISOString()
        : (defaultPollDeadline ??= new Date(Date.now() + 7 * 24 * 3600 * 1000).toISOString()),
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
      const payload = (await res.json().catch(() => ({}))) as Record<string, unknown>
      if (capturedScopeKey !== currentScopeKey.value || scoped.controller.signal.aborted) return
      if (res.status === 403) {
        preview.value = null
        errorForbidden.value = true
        errorRetryable.value = false
        error.value = extractErrorMessage(res.status, payload, 'Недостаточно прав для создания опроса')
        return
      }
      if (!res.ok) {
        errorRetryable.value = true
        error.value = extractErrorMessage(res.status, payload, 'Ошибка создания опроса')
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
      emit('published', { id: typeof payload.post_id === 'string' ? payload.post_id : undefined, status: 'published' })
    } catch (err) {
      if (isAbortError(err) || capturedScopeKey !== currentScopeKey.value) return
      errorRetryable.value = true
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

  if (kind.value === 'announcement' && !isHolding.value && requiresAck.value && ackDeadlineAt.value) {
    const parsedDeadline = new Date(ackDeadlineAt.value).getTime()
    if (Number.isNaN(parsedDeadline) || parsedDeadline <= Date.now()) {
      error.value = 'Срок ознакомления должен быть в будущем'
      return
    }
  }

  if (needsTarget.value && !targetId.value.trim()) {
    error.value = 'Укажите идентификатор цели для выбранной поверхности'
    return
  }

  const bodyPayload = {
    kind: kind.value,
    title: trimmedTitle,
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
    const payload = (await res.json().catch(() => ({}))) as Record<string, unknown>
    if (capturedScopeKey !== currentScopeKey.value || scoped.controller.signal.aborted) return
    if (res.status === 202) {
      const operation = payload.operation_id
      if (typeof operation !== 'string' || !UUID_RE.test(operation) ||
          payload.status_url !== `/api/v1/feed/posts/publish-status/${operation}`) {
        error.value = 'Сервер принял публикацию, но не вернул корректную ссылку для проверки. Черновик сохранён.'
        return
      }
      pendingOperation.value = operation
      saveDraft()
      void checkPublication()
      return
    }
    if (res.status === 403) {
      preview.value = null
      errorForbidden.value = true
      errorRetryable.value = false
      error.value = extractErrorMessage(res.status, payload, 'Недостаточно прав для публикации')
      return
    }
    if (!res.ok) {
      errorRetryable.value = true
      error.value = extractErrorMessage(res.status, payload, 'Ошибка публикации')
      return
    }
    resetIdempotency()
    clearDraft(capturedScope)
    hydratingDraft = true
    try {
      title.value = ''
      body.value = ''
      subjects.value = []
      subjectLabels.value = {}
      lastSavedEvent.value = null
      ackDeadlineAt.value = ''
    } finally {
      hydratingDraft = false
    }
    emit('published', { id: typeof payload.id === 'string' ? payload.id : undefined, status: 'published' })
  } catch (err) {
    if (isAbortError(err) || capturedScopeKey !== currentScopeKey.value) return
    errorRetryable.value = true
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
    <FxAlert
      v-if="error"
      type="error"
      :title="error"
      :retry-label="errorRetryable && !errorForbidden ? 'Повторить' : ''"
      :retrying="busy"
      data-feed-composer-error
      @retry="submit"
    />
    <FxAlert v-if="pollGatedNotice" type="warning" :title="pollGatedNotice" data-feed-composer-poll-gated />
    <FxAlert v-if="statusMessage" type="info" :title="statusMessage" data-feed-composer-status />

    <FxButton v-if="pendingOperation" attr-type="button" data-feed-check-status @click="checkPublication">
      Проверить статус
    </FxButton>
    <FxAlert
      v-if="unsupportedPoll"
      type="warning"
      title="Опросы доступны только для всей компании. Для выбранной аудитории публикация опроса невозможна."
      data-feed-poll-audience-error
    />

    <fieldset :disabled="busy || Boolean(pendingOperation)" class="fx-post-composer__fields">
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

    <div v-if="lastSavedEvent" class="fx-post-composer__preview" data-feed-composer-event-saved>
      <span>Событие прикреплено: {{ lastSavedEvent.title }}</span>
      <FxButton
        size="tiny"
        secondary
        attr-type="button"
        data-feed-composer-event-link
        @click="openCalendarEvent(lastSavedEvent.id)"
      >
        Открыть в календаре
      </FxButton>
    </div>

    <ul v-if="subjects.length > 0" class="fx-post-composer__subject-list">
      <li v-for="(item, idx) in subjects" :key="`${item.subject_type}:${item.subject_id}:${idx}`">
        <span>{{ item.subject_type }}: {{ subjectLabels[`${item.subject_type}:${item.subject_id}`] || item.subject_id }}</span>
        <FxButton
          v-if="item.subject_type === 'event'"
          size="tiny"
          quaternary
          attr-type="button"
          :data-feed-composer-open-event="item.subject_id"
          @click="openCalendarEvent(item.subject_id)"
        >
          Открыть в календаре
        </FxButton>
        <FxButton size="tiny" quaternary attr-type="button" @click="removeSubject(idx)">
          Удалить
        </FxButton>
      </li>
    </ul>

    <component
      :is="EventEditor"
      v-if="eventEditorMounted && EventEditor"
      :show="eventEditorOpen"
      mode="create"
      :initial-draft="eventEditorInitialDraft"
      @close="closeEventEditor"
      @after-leave="onEventEditorAfterLeave"
      @saved="onEventSaved"
    />

    <div v-if="preview" class="fx-post-composer__preview" data-feed-audience-preview>
      Получателей: {{ preview.recipient_count }} ({{ preview.surface }})
    </div>

    </fieldset>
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
          {{ pendingOperation ? 'Закрыть' : 'Отмена' }}
        </FxButton>
        <FxButton
          size="small"
          type="primary"
          attr-type="submit"
          :loading="busy"
          :disabled="busy || unsupportedPoll || Boolean(pendingOperation)"
          data-feed-publish-btn
        >
          {{ submitButtonLabel }}
        </FxButton>
      </div>
    </div>
  </form>
</template>

<style scoped>
.fx-post-composer__fields {
  display: flex;
  flex-direction: column;
  gap: 12px;
  min-width: 0;
  margin: 0;
  padding: 0;
  border: 0;
}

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
