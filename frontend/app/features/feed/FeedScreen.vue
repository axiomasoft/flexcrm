<script setup lang="ts">
import { computed, inject, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { workspaceExtensions } from '~/core/contracts/extensions'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxInput from '~/components/ui/FxInput.vue'
import { useSessionStore } from '~/stores/session.store'
import type { AckReportData } from './AckReport.vue'
import {
  buildFeedScopeKey,
  createScopedAbortController,
  isAbortError,
  normalizeFeedPost,
  readFeedAnchor,
  removeFeedAnchor,
  writeFeedAnchor,
  type FeedFilterTab,
  type FeedStorageScope,
  type FeedSurface,
} from './feedStorage'
import PostCard, { type FeedPostItem, type FeedSubjectItem } from './PostCard.vue'
import PostComposer from './PostComposer.vue'

const props = withDefaults(defineProps<{
  initialTab?: FeedFilterTab
  initialGroupId?: string
  pollFeatureEnabled?: boolean
}>(), {
  initialTab: 'all',
  initialGroupId: '',
  pollFeatureEnabled: true,
})

const session = useSessionStore()
const extensions = inject(workspaceExtensions, null)
const route = useRoute()
const router = useRouter()

function resolveInitialTab(): FeedFilterTab {
  const queryTab = typeof route?.query?.tab === 'string' ? route.query.tab : ''
  const querySurface = typeof route?.query?.surface === 'string' ? route.query.surface : ''
  if (resolveInitialGroupId()) return 'groups'
  if (queryTab === 'company' || querySurface === 'company.feed') return 'company'
  if (queryTab === 'groups' || querySurface === 'group.feed' || route?.path === '/feed/groups') return 'groups'
  if (queryTab === 'ack' || route?.path === '/feed/ack') return 'ack'
  return props.initialTab
}

function resolveInitialGroupId(): string {
  const queryGroup =
    typeof route?.query?.group === 'string'
      ? route.query.group
      : typeof route?.query?.groupId === 'string'
        ? route.query.groupId
        : route?.query?.surface === 'group.feed' && typeof route.query.target_id === 'string'
          ? route.query.target_id
          : ''
  return queryGroup.trim() || props.initialGroupId.trim()
}

const activeTab = ref<FeedFilterTab>(resolveInitialTab())
const selectedGroupId = ref(resolveInitialGroupId())
const posts = ref<FeedPostItem[]>([])
const pendingNewPosts = ref<FeedPostItem[]>([])
const subjectsByPost = ref<Record<string, FeedSubjectItem[]>>({})
const ackReportsByPost = ref<Record<string, AckReportData | null>>({})
const ackReportLoadingByPost = ref<Record<string, boolean>>({})
const ackReportLoadingMoreByPost = ref<Record<string, boolean>>({})
const ackReportDeniedByPost = ref<Record<string, boolean>>({})
const ackReportErrorByPost = ref<Record<string, string | null>>({})
const retryingOutcomes = new Set<string>()
const ackBusyByPost = ref<Record<string, boolean>>({})
const ackErrorByPost = ref<Record<string, string | null>>({})
const ackForbiddenByPost = ref<Record<string, boolean>>({})
const voteBusyByPoll = ref<Record<string, boolean>>({})
const closeBusyByPoll = ref<Record<string, boolean>>({})
const pollHasVotedByPoll = ref<Record<string, boolean>>({})
const pollErrorByPoll = ref<Record<string, { message: string; action: 'vote' | 'close'; retryable: boolean; optionIds?: string[] } | null>>({})
const pollForbiddenByPoll = ref<Record<string, boolean>>({})
const pollCloseForbiddenByPoll = ref<Record<string, boolean>>({})
const nextCursor = ref<string | null>(null)
const searchQuery = ref('')
const appliedSearchQuery = ref('')
const loading = ref(false)
const error = ref<string | null>(null)
const forbidden = ref(false)
const lastFailedCursor = ref<string | null>(null)
const composerOpen = ref(false)

let composerTrigger: HTMLElement | null = null
let activeLoadRequest: { id: number; controller: AbortController; cleanup: () => void } | null = null
let activeSubjectsRequest: { controller: AbortController; cleanup: () => void } | null = null
const activeActionControllers = new Set<{ controller: AbortController; cleanup: () => void }>()
const closeIdempotencyKeys = new Map<string, string>()
let loadRequestSeq = 0

const UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i

const currentScope = computed<FeedStorageScope>(() => ({
  companyId: session.activeCompanyId,
  accountId: session.activeAccountId,
  userId: session.identity?.id,
  roleId: session.activeRoleId,
}))
const currentScopeKey = computed(() => buildFeedScopeKey(currentScope.value))

const composerInitialSurface = computed<FeedSurface>(() =>
  activeTab.value === 'groups' ? 'group.feed' : 'company.feed',
)

const filteredPosts = computed(() => {
  return posts.value.filter((post) => {
    if (activeTab.value === 'company') {
      return post.surface === 'company.feed'
    }
    if (activeTab.value === 'groups') {
      if (post.surface !== 'group.feed') return false
      if (selectedGroupId.value.trim()) {
        return post.target_id === selectedGroupId.value.trim()
      }
      return true
    }
    if (activeTab.value === 'ack') {
      return Boolean(post.requires_ack && !post.acknowledged_by_actor)
    }
    return true
  })
})

const hasActiveFilter = computed(() => {
  return (
    appliedSearchQuery.value.length > 0 ||
    activeTab.value !== 'all' ||
    selectedGroupId.value.trim().length > 0
  )
})

const summaryStats = computed(() => {
  let pendingAck = 0
  let groupPosts = 0
  let pollPosts = 0
  for (const post of posts.value) {
    if (post.requires_ack && post.acknowledged_by_actor === false) pendingAck++
    if (post.surface === 'group.feed') groupPosts++
    if (post.kind === 'poll') pollPosts++
  }
  return {
    total: posts.value.length,
    pendingAck,
    groupPosts,
    pollPosts,
  }
})

function authHeaders(extra: Record<string, string> = {}): Record<string, string> {
  const headers: Record<string, string> = {
    Accept: 'application/json',
    'Content-Type': 'application/json',
    ...extra,
  }
  if (session.activeCompanyId) headers['FlexCrm-Company-Id'] = session.activeCompanyId
  if (session.activeRoleId) headers['FlexCrm-Active-Role'] = session.activeRoleId
  return headers
}

function abortActiveRequests() {
  activeLoadRequest?.controller.abort()
  activeLoadRequest?.cleanup()
  activeLoadRequest = null
  activeSubjectsRequest?.controller.abort()
  activeSubjectsRequest?.cleanup()
  activeSubjectsRequest = null
  for (const entry of activeActionControllers) {
    entry.controller.abort()
    entry.cleanup()
  }
  activeActionControllers.clear()
}

function clearStreamState() {
  posts.value = []
  pendingNewPosts.value = []
  subjectsByPost.value = {}
  ackReportsByPost.value = {}
  ackReportLoadingByPost.value = {}
  ackReportLoadingMoreByPost.value = {}
  ackReportDeniedByPost.value = {}
  ackReportErrorByPost.value = {}
  retryingOutcomes.clear()
  ackBusyByPost.value = {}
  ackErrorByPost.value = {}
  ackForbiddenByPost.value = {}
  voteBusyByPoll.value = {}
  closeBusyByPoll.value = {}
  pollHasVotedByPoll.value = {}
  pollErrorByPoll.value = {}
  pollForbiddenByPoll.value = {}
  pollCloseForbiddenByPoll.value = {}
  closeIdempotencyKeys.clear()
  nextCursor.value = null
  error.value = null
  lastFailedCursor.value = null
  loading.value = false
}

async function parseErrorPayload(res: Response): Promise<{ code: string | null; detail: string | null }> {
  try {
    const data = (await res.json()) as Record<string, unknown>
    const code = typeof data?.error_code === 'string' ? data.error_code : typeof data?.code === 'string' ? data.code : null
    if (typeof data?.detail === 'string' && data.detail.trim()) {
      return { code, detail: data.detail.trim() }
    }
    if (typeof data?.message === 'string' && data.message.trim()) {
      return { code, detail: data.message.trim() }
    }
    if (data?.errors && typeof data.errors === 'object') {
      for (const value of Object.values(data.errors as Record<string, unknown>)) {
        if (Array.isArray(value) && typeof value[0] === 'string' && value[0].trim()) {
          return { code, detail: value[0].trim() }
        }
        if (typeof value === 'string' && value.trim()) {
          return { code, detail: value.trim() }
        }
      }
    }
    return { code, detail: null }
  } catch {
    return { code: null, detail: null }
  }
}

function failClosedForbidden(message = 'Доступ к ленте ограничен (403)') {
  forbidden.value = true
  composerOpen.value = false
  clearStreamState()
  removeFeedAnchor(currentScope.value)
  error.value = message
}

function mergeNormalizedPosts(existing: FeedPostItem[], incoming: FeedPostItem[], append: boolean): FeedPostItem[] {
  const base = append ? [...existing] : []
  const seen = new Set(base.map((item) => item.id))
  for (const item of incoming) {
    if (seen.has(item.id)) continue
    seen.add(item.id)
    base.push(item)
  }
  return base
}

async function resolveSubjects(postIds: string[], capturedScopeKey: string | null) {
  if (postIds.length === 0) return
  activeSubjectsRequest?.controller.abort()
  activeSubjectsRequest?.cleanup()
  const scoped = createScopedAbortController()
  activeSubjectsRequest = scoped
  try {
    const res = await fetch('/api/v1/feed/posts/subjects/resolve', {
      method: 'POST',
      headers: authHeaders(),
      signal: scoped.controller.signal,
      body: JSON.stringify({ post_ids: postIds }),
    })
    if (capturedScopeKey !== currentScopeKey.value || scoped.controller.signal.aborted) return
    if (res.status === 403) {
      subjectsByPost.value = {}
      return
    }
    if (!res.ok) return
    const payload = await res.json()
    if (capturedScopeKey !== currentScopeKey.value || scoped.controller.signal.aborted) return
    if (payload?.subjects && typeof payload.subjects === 'object') {
      for (const postId of postIds) {
        const subjects = payload.subjects[postId]
        subjectsByPost.value[postId] = Array.isArray(subjects) ? subjects : []
      }
    }
  } catch (err) {
    if (isAbortError(err)) return
    // Non-fatal network error: subjects remain unenriched.
  } finally {
    scoped.cleanup()
    if (activeSubjectsRequest === scoped) activeSubjectsRequest = null
  }
}

async function loadOutcome(post: FeedPostItem, signal: AbortSignal): Promise<FeedPostItem | null> {
  const needsPoll = post.kind === 'poll' && !post.poll
  const needsAck = post.requires_ack && post.acknowledged_by_actor === undefined
  if (!needsPoll && !needsAck) return post
  try {
    const response = await fetch(`/api/v1/feed/posts/${encodeURIComponent(post.id)}/outcome`, {
      headers: authHeaders(),
      signal,
    })
    if ([401, 403, 404].includes(response.status)) return null
    if (!response.ok) return { ...post, outcomeUnavailable: true }
    const outcome = await response.json()
    if (outcome?.post_id !== post.id ||
        (needsAck && typeof outcome.acknowledged_by_actor !== 'boolean') ||
        (needsPoll && !outcome.poll?.poll_id)) {
      return { ...post, outcomeUnavailable: true }
    }
    return {
      ...post,
      outcomeUnavailable: false,
      poll: outcome.poll ?? null,
      acknowledged_by_actor: outcome.acknowledged_by_actor,
      ack_deadline_at: outcome.ack_deadline_at ?? null,
      ack_report: outcome.ack_report ?? null,
    }
  } catch (err) {
    if (signal.aborted || isAbortError(err)) return post
    return { ...post, outcomeUnavailable: true }
  }
}

async function retryOutcome(post: FeedPostItem) {
  if (!post.outcomeUnavailable || retryingOutcomes.has(post.id)) return
  const scoped = createScopedAbortController()
  activeActionControllers.add(scoped)
  retryingOutcomes.add(post.id)
  try {
    const result = await loadOutcome(post, scoped.controller.signal)
    if (scoped.controller.signal.aborted) return
    const index = posts.value.indexOf(post)
    if (index < 0) return
    if (result) posts.value[index] = result
    else posts.value.splice(index, 1)
  } finally {
    if (activeActionControllers.delete(scoped)) retryingOutcomes.delete(post.id)
    scoped.cleanup()
  }
}

async function loadFeed(cursor: string | null = null) {
  activeLoadRequest?.controller.abort()
  activeLoadRequest?.cleanup()
  activeSubjectsRequest?.controller.abort()

  const capturedScopeKey = currentScopeKey.value
  const requestId = ++loadRequestSeq
  const scoped = createScopedAbortController()
  activeLoadRequest = { id: requestId, controller: scoped.controller, cleanup: scoped.cleanup }

  loading.value = true
  error.value = null
  if (!cursor) {
    forbidden.value = false
  }
  lastFailedCursor.value = null

  const trimmedQuery = searchQuery.value.trim()
  if (!cursor) {
    appliedSearchQuery.value = trimmedQuery
  }

  try {
    const params = new URLSearchParams()
    if (trimmedQuery) params.set('q', trimmedQuery)
    if (cursor) params.set('cursor', cursor)
    params.set('limit', '20')

    const res = await fetch(`/api/v1/feed/posts?${params.toString()}`, {
      headers: authHeaders(),
      signal: scoped.controller.signal,
    })
    if (requestId !== loadRequestSeq || capturedScopeKey !== currentScopeKey.value || scoped.controller.signal.aborted) {
      return
    }
    if (res.status === 403) {
      failClosedForbidden('Доступ к ленте ограничен (403)')
      return
    }
    if (!res.ok) {
      lastFailedCursor.value = cursor
      error.value = `Не удалось загрузить ленту (${res.status})`
      return
    }
    const payload = await res.json()
    if (requestId !== loadRequestSeq || capturedScopeKey !== currentScopeKey.value || scoped.controller.signal.aborted) {
      return
    }
    const rawList: unknown[] = []
    if (!cursor && Array.isArray(payload?.sticky_mandatory_ack)) {
      rawList.push(...payload.sticky_mandatory_ack)
    }
    if (!cursor && Array.isArray(payload?.sticky_pinned)) {
      rawList.push(...payload.sticky_pinned)
    }
    if (Array.isArray(payload?.items)) {
      rawList.push(...payload.items)
    }
    const normalized = rawList
      .map((entry) => normalizeFeedPost(entry))
      .filter((item): item is FeedPostItem => item !== null)

    const unique = mergeNormalizedPosts([], normalized, false)
    const outcomes = await Promise.all(unique.map((post) => loadOutcome(post, scoped.controller.signal)))
    if (requestId !== loadRequestSeq || capturedScopeKey !== currentScopeKey.value || scoped.controller.signal.aborted) return
    const visible = outcomes.filter((post): post is FeedPostItem => post !== null)
    if (!cursor) {
      subjectsByPost.value = {}
      ackReportsByPost.value = {}
      ackReportDeniedByPost.value = {}
    }
    posts.value = mergeNormalizedPosts(posts.value, visible, Boolean(cursor))
    nextCursor.value = typeof payload?.next_cursor === 'string' ? payload.next_cursor : null
    forbidden.value = false

    const needsSubjectResolve = visible
      .filter((item) => !Array.isArray(item.subjects))
      .map((item) => item.id)
    if (needsSubjectResolve.length > 0) {
      await resolveSubjects(needsSubjectResolve, capturedScopeKey)
    }
    if (requestId === loadRequestSeq && capturedScopeKey === currentScopeKey.value && !cursor) {
      restoreAnchor()
    }
  } catch (err) {
    if (isAbortError(err) || requestId !== loadRequestSeq || capturedScopeKey !== currentScopeKey.value) {
      return
    }
    lastFailedCursor.value = cursor
    error.value = err instanceof Error ? err.message : 'Ошибка загрузки ленты'
  } finally {
    scoped.cleanup()
    if (activeLoadRequest?.id === requestId) {
      activeLoadRequest = null
      loading.value = false
    }
  }
}

function retryLoad() {
  void loadFeed(lastFailedCursor.value)
}

function clearSearch() {
  searchQuery.value = ''
  appliedSearchQuery.value = ''
  void loadFeed(null)
}

function resetFilters() {
  activeTab.value = 'all'
  selectedGroupId.value = ''
  if (searchQuery.value.trim() || appliedSearchQuery.value) {
    clearSearch()
  }
}

function selectTab(tab: FeedFilterTab) {
  if (tab !== activeTab.value) composerOpen.value = false
  activeTab.value = tab
}

function saveAnchor(postId: string) {
  writeFeedAnchor(currentScope.value, postId)
}

function restoreAnchor() {
  const anchor = readFeedAnchor(currentScope.value)
  if (!anchor) return
  void nextTick(() => {
    const cards = document.querySelectorAll('[data-feed-post]')
    for (const el of cards) {
      if (el instanceof HTMLElement && el.getAttribute('data-feed-post') === anchor) {
        el.scrollIntoView?.({ block: 'nearest' })
        break
      }
    }
  })
}

function openComposer(event: MouseEvent) {
  if (forbidden.value) return
  composerTrigger = event.currentTarget instanceof HTMLElement ? event.currentTarget : null
  composerOpen.value = true
}

function closeComposer() {
  composerOpen.value = false
  void nextTick(() => {
    if (composerTrigger?.isConnected) {
      composerTrigger.focus({ preventScroll: true })
    }
    composerTrigger = null
  })
}

async function onPublished() {
  closeComposer()
  await loadFeed(null)
}

function applyPendingPosts() {
  if (pendingNewPosts.value.length === 0) return
  posts.value = mergeNormalizedPosts(pendingNewPosts.value, posts.value, false)
  pendingNewPosts.value = []
}

function onOpenDiscussion(post: FeedPostItem) {
  saveAnchor(post.id)
}

function onOpenSubject(subject: FeedSubjectItem) {
  if (!subject.accessible) return
  if (subject.subject_type === 'event') {
    onOpenCalendarEvent(subject.subject_id)
    return
  }
  if (subject.route && subject.route.startsWith('/') && !subject.route.startsWith('//')) {
    void router.push(subject.route)
  }
}

function onOpenCalendarEvent(eventId: string) {
  if (!UUID_RE.test(eventId)) return
  void router.push({ path: '/work/calendar', query: { eventId, mode: 'view' } })
}

async function onAcknowledge(post: FeedPostItem) {
  if (post.outcomeUnavailable || ackBusyByPost.value[post.id] || ackForbiddenByPost.value[post.id] || post.acknowledged_by_actor) return
  const capturedScopeKey = currentScopeKey.value
  const scoped = createScopedAbortController()
  activeActionControllers.add(scoped)
  ackBusyByPost.value = { ...ackBusyByPost.value, [post.id]: true }
  ackErrorByPost.value = { ...ackErrorByPost.value, [post.id]: null }
  error.value = null
  try {
    const res = await fetch(`/api/v1/feed/posts/${encodeURIComponent(post.id)}/ack`, {
      method: 'POST',
      headers: authHeaders(),
      signal: scoped.controller.signal,
    })
    if (capturedScopeKey !== currentScopeKey.value || scoped.controller.signal.aborted) return
    if (res.status === 403) {
      ackForbiddenByPost.value = { ...ackForbiddenByPost.value, [post.id]: true }
      const { detail } = await parseErrorPayload(res)
      ackErrorByPost.value = {
        ...ackErrorByPost.value,
        [post.id]: detail || 'Недостаточно прав для подтверждения ознакомления (403)',
      }
      return
    }
    if (res.status === 409) {
      const { code, detail } = await parseErrorPayload(res)
      if (code === 'feed.already_acknowledged') {
        posts.value = posts.value.map((item) =>
          item.id === post.id ? { ...item, acknowledged_by_actor: true, ack_report: undefined } : item,
        )
        return
      }
      ackErrorByPost.value = {
        ...ackErrorByPost.value,
        [post.id]: detail || 'Конфликт при подтверждении ознакомления (409)',
      }
      return
    }
    if (!res.ok) {
      const { detail } = await parseErrorPayload(res)
      ackErrorByPost.value = {
        ...ackErrorByPost.value,
        [post.id]: detail || `Не удалось подтвердить ознакомление (${res.status})`,
      }
      return
    }
    posts.value = posts.value.map((item) =>
      item.id === post.id ? { ...item, acknowledged_by_actor: true, ack_report: undefined } : item,
    )
    // Invalidate cached report so reopened report fetches updated totals.
    if (ackReportsByPost.value[post.id] !== undefined) {
      const nextReports = { ...ackReportsByPost.value }
      delete nextReports[post.id]
      ackReportsByPost.value = nextReports
    }
  } catch (err) {
    if (isAbortError(err) || capturedScopeKey !== currentScopeKey.value) return
    ackErrorByPost.value = {
      ...ackErrorByPost.value,
      [post.id]: err instanceof Error ? err.message : 'Ошибка сети при подтверждении ознакомления',
    }
  } finally {
    scoped.cleanup()
    activeActionControllers.delete(scoped)
    if (capturedScopeKey === currentScopeKey.value) {
      ackBusyByPost.value = { ...ackBusyByPost.value, [post.id]: false }
    }
  }
}

async function fetchAckReport(post: FeedPostItem, cursor: string | null = null) {
  const postId = post.id
  if (cursor) {
    if (ackReportLoadingMoreByPost.value[postId] || ackReportLoadingByPost.value[postId]) return
  } else {
    if (ackReportLoadingByPost.value[postId]) return
  }
  const capturedScopeKey = currentScopeKey.value
  const scoped = createScopedAbortController()
  activeActionControllers.add(scoped)
  if (cursor) {
    ackReportLoadingMoreByPost.value = { ...ackReportLoadingMoreByPost.value, [postId]: true }
  } else {
    ackReportLoadingByPost.value = { ...ackReportLoadingByPost.value, [postId]: true }
    ackReportErrorByPost.value = { ...ackReportErrorByPost.value, [postId]: null }
  }
  try {
    const query = cursor ? `?${new URLSearchParams({ cursor, limit: '20' }).toString()}` : ''
    const res = await fetch(`/api/v1/feed/posts/${encodeURIComponent(postId)}/ack-report${query}`, {
      headers: authHeaders(),
      signal: scoped.controller.signal,
    })
    if (capturedScopeKey !== currentScopeKey.value || scoped.controller.signal.aborted) return
    if (res.status === 403) {
      ackReportsByPost.value = { ...ackReportsByPost.value, [postId]: null }
      ackReportDeniedByPost.value = { ...ackReportDeniedByPost.value, [postId]: true }
      ackReportErrorByPost.value = { ...ackReportErrorByPost.value, [postId]: null }
      return
    }
    if (!res.ok) {
      const { detail } = await parseErrorPayload(res)
      ackReportDeniedByPost.value = { ...ackReportDeniedByPost.value, [postId]: false }
      ackReportErrorByPost.value = {
        ...ackReportErrorByPost.value,
        [postId]: detail || `Не удалось загрузить отчёт ознакомления (${res.status})`,
      }
      return
    }
    const data = (await res.json()) as AckReportData
    if (cursor && ackReportsByPost.value[postId]) {
      const existing = ackReportsByPost.value[postId]!
      const seen = new Set(existing.pending_users.map((u) => u.user_id))
      const mergedUsers = [...existing.pending_users]
      for (const user of data.pending_users ?? []) {
        if (!seen.has(user.user_id)) {
          seen.add(user.user_id)
          mergedUsers.push(user)
        }
      }
      ackReportsByPost.value = {
        ...ackReportsByPost.value,
        [postId]: {
          ...data,
          pending_users: mergedUsers,
        },
      }
    } else {
      ackReportsByPost.value = { ...ackReportsByPost.value, [postId]: data }
    }
    ackReportDeniedByPost.value = { ...ackReportDeniedByPost.value, [postId]: false }
    ackReportErrorByPost.value = { ...ackReportErrorByPost.value, [postId]: null }
  } catch (err) {
    if (isAbortError(err) || capturedScopeKey !== currentScopeKey.value) return
    ackReportDeniedByPost.value = { ...ackReportDeniedByPost.value, [postId]: false }
    ackReportErrorByPost.value = {
      ...ackReportErrorByPost.value,
      [postId]: err instanceof Error ? err.message : 'Ошибка сети при загрузке отчёта ознакомления',
    }
  } finally {
    scoped.cleanup()
    activeActionControllers.delete(scoped)
    if (capturedScopeKey === currentScopeKey.value) {
      if (cursor) {
        ackReportLoadingMoreByPost.value = { ...ackReportLoadingMoreByPost.value, [postId]: false }
      } else {
        ackReportLoadingByPost.value = { ...ackReportLoadingByPost.value, [postId]: false }
      }
    }
  }
}

async function onToggleAckReport(payload: { post: FeedPostItem; open: boolean }) {
  if (!payload.open) return
  const postId = payload.post.id
  if (ackReportDeniedByPost.value[postId]) return
  if (ackReportsByPost.value[postId] !== undefined && ackReportsByPost.value[postId] !== null) return
  if (payload.post.ack_report) {
    ackReportsByPost.value = { ...ackReportsByPost.value, [postId]: payload.post.ack_report }
    ackReportDeniedByPost.value = { ...ackReportDeniedByPost.value, [postId]: false }
    ackReportErrorByPost.value = { ...ackReportErrorByPost.value, [postId]: null }
    return
  }
  await fetchAckReport(payload.post, null)
}

async function onRetryAckReport(post: FeedPostItem) {
  if (ackReportDeniedByPost.value[post.id]) return
  await fetchAckReport(post, null)
}

async function onLoadMoreAckReport(post: FeedPostItem) {
  const current = ackReportsByPost.value[post.id]
  if (!current?.next_cursor || ackReportDeniedByPost.value[post.id]) return
  await fetchAckReport(post, current.next_cursor)
}

function updatePollLocally(pollId: string, patch: Partial<NonNullable<FeedPostItem['poll']>>) {
  posts.value = posts.value.map((item) => {
    if (item.poll?.poll_id !== pollId) return item
    return {
      ...item,
      poll: {
        ...item.poll,
        ...patch,
      },
    }
  })
}

async function onVotePoll(payload: { pollId: string; optionIds: string[] }) {
  if (voteBusyByPoll.value[payload.pollId] || closeBusyByPoll.value[payload.pollId] || pollForbiddenByPoll.value[payload.pollId]) {
    return
  }
  if (!payload.optionIds.length) {
    pollErrorByPoll.value = {
      ...pollErrorByPoll.value,
      [payload.pollId]: { message: 'Выберите хотя бы один вариант ответа.', action: 'vote', retryable: false },
    }
    return
  }
  const capturedScopeKey = currentScopeKey.value
  const scoped = createScopedAbortController()
  activeActionControllers.add(scoped)
  voteBusyByPoll.value = { ...voteBusyByPoll.value, [payload.pollId]: true }
  pollErrorByPoll.value = { ...pollErrorByPoll.value, [payload.pollId]: null }
  error.value = null
  try {
    const res = await fetch(`/api/v1/polls/${encodeURIComponent(payload.pollId)}/vote`, {
      method: 'POST',
      headers: authHeaders(),
      signal: scoped.controller.signal,
      body: JSON.stringify({ option_ids: payload.optionIds }),
    })
    if (capturedScopeKey !== currentScopeKey.value || scoped.controller.signal.aborted) return
    if (res.status === 403) {
      const { detail } = await parseErrorPayload(res)
      pollForbiddenByPoll.value = { ...pollForbiddenByPoll.value, [payload.pollId]: true }
      pollErrorByPoll.value = {
        ...pollErrorByPoll.value,
        [payload.pollId]: {
          message: detail || 'Недостаточно прав для голосования в опросе (403)',
          action: 'vote',
          retryable: false,
        },
      }
      return
    }
    if (res.status === 409) {
      const { code, detail } = await parseErrorPayload(res)
      if (code === 'feed.poll_closed') {
        updatePollLocally(payload.pollId, { state: 'closed' })
        pollErrorByPoll.value = {
          ...pollErrorByPoll.value,
          [payload.pollId]: { message: detail || 'Опрос уже закрыт (409)', action: 'vote', retryable: false },
        }
        return
      }
      if (code === 'feed.poll_already_voted') {
        pollHasVotedByPoll.value = { ...pollHasVotedByPoll.value, [payload.pollId]: true }
        updatePollLocally(payload.pollId, { has_voted: true })
        pollErrorByPoll.value = {
          ...pollErrorByPoll.value,
          [payload.pollId]: { message: detail || 'Вы уже проголосовали в этом опросе (409)', action: 'vote', retryable: false },
        }
        return
      }
      pollErrorByPoll.value = {
        ...pollErrorByPoll.value,
        [payload.pollId]: {
          message: detail || 'Конфликт при сохранении голоса (409)',
          action: 'vote',
          retryable: true,
          optionIds: [...payload.optionIds],
        },
      }
      return
    }
    if (!res.ok) {
      const { detail } = await parseErrorPayload(res)
      pollErrorByPoll.value = {
        ...pollErrorByPoll.value,
        [payload.pollId]: {
          message: detail || `Не удалось отправить голос (${res.status})`,
          action: 'vote',
          retryable: true,
          optionIds: [...payload.optionIds],
        },
      }
      return
    }
    pollHasVotedByPoll.value = { ...pollHasVotedByPoll.value, [payload.pollId]: true }
    updatePollLocally(payload.pollId, { has_voted: true })
    await loadFeed(null)
  } catch (err) {
    if (isAbortError(err) || capturedScopeKey !== currentScopeKey.value) return
    pollErrorByPoll.value = {
      ...pollErrorByPoll.value,
      [payload.pollId]: {
        message: err instanceof Error ? err.message : 'Ошибка сети при голосовании',
        action: 'vote',
        retryable: true,
        optionIds: [...payload.optionIds],
      },
    }
  } finally {
    scoped.cleanup()
    activeActionControllers.delete(scoped)
    if (capturedScopeKey === currentScopeKey.value) {
      voteBusyByPoll.value = { ...voteBusyByPoll.value, [payload.pollId]: false }
    }
  }
}

async function onClosePoll(payload: { pollId: string }) {
  if (
    closeBusyByPoll.value[payload.pollId] ||
    voteBusyByPoll.value[payload.pollId] ||
    pollForbiddenByPoll.value[payload.pollId] ||
    pollCloseForbiddenByPoll.value[payload.pollId]
  ) {
    return
  }
  const capturedScopeKey = currentScopeKey.value
  const scoped = createScopedAbortController()
  activeActionControllers.add(scoped)
  closeBusyByPoll.value = { ...closeBusyByPoll.value, [payload.pollId]: true }
  pollErrorByPoll.value = { ...pollErrorByPoll.value, [payload.pollId]: null }
  error.value = null
  let idempotencyKey = closeIdempotencyKeys.get(payload.pollId)
  if (!idempotencyKey) {
    idempotencyKey = crypto.randomUUID()
    closeIdempotencyKeys.set(payload.pollId, idempotencyKey)
  }
  try {
    const res = await fetch(`/api/v1/polls/${encodeURIComponent(payload.pollId)}/close`, {
      method: 'POST',
      headers: authHeaders({ 'Idempotency-Key': idempotencyKey }),
      signal: scoped.controller.signal,
      body: JSON.stringify({ expected_state: 'open' }),
    })
    if (capturedScopeKey !== currentScopeKey.value || scoped.controller.signal.aborted) return
    if (res.status === 403) {
      const { detail } = await parseErrorPayload(res)
      pollCloseForbiddenByPoll.value = { ...pollCloseForbiddenByPoll.value, [payload.pollId]: true }
      updatePollLocally(payload.pollId, { can_close: false })
      pollErrorByPoll.value = {
        ...pollErrorByPoll.value,
        [payload.pollId]: {
          message: detail || 'Недостаточно прав для закрытия опроса (403)',
          action: 'close',
          retryable: false,
        },
      }
      return
    }
    if (res.status === 409) {
      const { detail } = await parseErrorPayload(res)
      closeIdempotencyKeys.delete(payload.pollId)
      updatePollLocally(payload.pollId, { state: 'closed' })
      pollErrorByPoll.value = {
        ...pollErrorByPoll.value,
        [payload.pollId]: {
          message: detail || 'Опрос уже закрыт (409)',
          action: 'close',
          retryable: false,
        },
      }
      return
    }
    if (!res.ok) {
      const { detail } = await parseErrorPayload(res)
      pollErrorByPoll.value = {
        ...pollErrorByPoll.value,
        [payload.pollId]: {
          message: detail || `Не удалось закрыть опрос (${res.status})`,
          action: 'close',
          retryable: true,
        },
      }
      return
    }
    const data = (await res.json().catch(() => ({}))) as { closed_at?: string | null }
    closeIdempotencyKeys.delete(payload.pollId)
    updatePollLocally(payload.pollId, {
      state: 'closed',
      closed_at: typeof data?.closed_at === 'string' ? data.closed_at : undefined,
    })
    await loadFeed(null)
  } catch (err) {
    if (isAbortError(err) || capturedScopeKey !== currentScopeKey.value) return
    pollErrorByPoll.value = {
      ...pollErrorByPoll.value,
      [payload.pollId]: {
        message: err instanceof Error ? err.message : 'Ошибка сети при закрытии опроса',
        action: 'close',
        retryable: true,
      },
    }
  } finally {
    scoped.cleanup()
    activeActionControllers.delete(scoped)
    if (capturedScopeKey === currentScopeKey.value) {
      closeBusyByPoll.value = { ...closeBusyByPoll.value, [payload.pollId]: false }
    }
  }
}

function onRetryPoll(payload: { pollId: string }) {
  const errState = pollErrorByPoll.value[payload.pollId]
  if (!errState?.retryable || pollForbiddenByPoll.value[payload.pollId]) return
  if (errState.action === 'close') {
    void onClosePoll({ pollId: payload.pollId })
    return
  }
  if (errState.optionIds && errState.optionIds.length > 0) {
    void onVotePoll({ pollId: payload.pollId, optionIds: errState.optionIds })
  }
}

watch([resolveInitialTab, resolveInitialGroupId], ([tab, group]) => {
  composerOpen.value = false
  activeTab.value = tab
  selectedGroupId.value = group
})

watch(
  () => session.queryScope,
  () => {
    abortActiveRequests()
    composerOpen.value = false
    forbidden.value = false
    searchQuery.value = ''
    appliedSearchQuery.value = ''
    selectedGroupId.value = ''
    clearStreamState()
    void loadFeed(null)
  },
  { flush: 'sync' },
)

onMounted(() => {
  void loadFeed(null)
})

onBeforeUnmount(() => {
  abortActiveRequests()
})
</script>

<template>
  <section class="fx-feed-layout" data-feed-screen>
    <div class="fx-feed-screen">
      <header class="fx-feed-screen__header">
        <h1 class="fx-feed-screen__title">Лента</h1>
        <div class="fx-feed-screen__controls">
          <FxInput
            v-model="searchQuery"
            placeholder="Поиск по ленте..."
            clearable
            data-feed-search
            @keyup.enter="loadFeed(null)"
          />
          <FxButton
            size="small"
            secondary
            data-feed-search-btn
            @click="loadFeed(null)"
          >
            Найти
          </FxButton>
          <FxButton
            v-if="searchQuery || appliedSearchQuery"
            size="small"
            quaternary
            data-feed-search-clear
            @click="clearSearch"
          >
            Сбросить
          </FxButton>
          <FxButton
            v-if="!forbidden"
            size="small"
            type="primary"
            data-feed-open-composer
            @click="openComposer"
          >
            Новая запись
          </FxButton>
        </div>
      </header>

      <nav class="fx-feed-screen__tabs" aria-label="Разделы ленты" data-feed-tabs>
        <FxButton
          size="small"
          :type="activeTab === 'all' ? 'primary' : 'default'"
          data-feed-tab="all"
          @click="selectTab('all')"
        >
          Вся лента
        </FxButton>
        <FxButton
          size="small"
          :type="activeTab === 'company' ? 'primary' : 'default'"
          data-feed-tab="company"
          @click="selectTab('company')"
        >
          Компания
        </FxButton>
        <FxButton
          size="small"
          :type="activeTab === 'groups' ? 'primary' : 'default'"
          data-feed-tab="groups"
          @click="selectTab('groups')"
        >
          Группы и проекты
        </FxButton>
        <FxButton
          size="small"
          :type="activeTab === 'ack' ? 'primary' : 'default'"
          data-feed-tab="ack"
          @click="selectTab('ack')"
        >
          Ожидают ознакомления
        </FxButton>
      </nav>

      <div v-if="activeTab === 'groups' && !forbidden" class="fx-feed-screen__group-filter" data-feed-group-filter>
        <FxInput
          v-model="selectedGroupId"
          placeholder="Фильтр по UUID группы или проекта"
          clearable
          data-feed-group-input
        />
        <span class="fx-feed-screen__audience-note" data-feed-group-audience-note>
          Ограниченная аудитория: записи видны только участникам группы или проекта.
        </span>
      </div>

      <PostComposer
        v-if="composerOpen && !forbidden"
        :company-id="session.activeCompanyId || ''"
        :initial-surface="composerInitialSurface"
        :initial-target-id="activeTab === 'groups' ? selectedGroupId : ''"
        :poll-feature-enabled="pollFeatureEnabled"
        @published="onPublished"
        @open-event="onOpenCalendarEvent"
        @close="closeComposer"
      />

      <FxAlert
        v-if="forbidden"
        type="error"
        :title="error || 'Доступ к ленте ограничен (403)'"
        data-feed-forbidden
      />

      <FxAlert
        v-else-if="error"
        type="error"
        :title="error"
        retry-label="Повторить"
        :retrying="loading"
        data-feed-error
        @retry="retryLoad"
      />

      <div v-if="pendingNewPosts.length > 0 && !forbidden" class="fx-feed-screen__new-banner" data-feed-new-banner>
        <FxButton size="small" secondary @click="applyPendingPosts">
          Показать новые записи ({{ pendingNewPosts.length }})
        </FxButton>
      </div>

      <div v-if="!forbidden" class="fx-feed-screen__stream" data-feed-stream>
        <p v-if="loading && posts.length === 0" class="fx-feed-screen__loading" data-feed-loading>
          Загрузка ленты...
        </p>

        <PostCard
          v-for="post in filteredPosts"
          :key="post.id"
          :post="post"
          :subjects="subjectsByPost[post.id]"
          :ack-busy="Boolean(ackBusyByPost[post.id])"
          :ack-error="ackErrorByPost[post.id]"
          :ack-forbidden="Boolean(ackForbiddenByPost[post.id])"
          :vote-busy="Boolean(post.poll && voteBusyByPoll[post.poll.poll_id])"
          :close-busy="Boolean(post.poll && closeBusyByPoll[post.poll.poll_id])"
          :poll-has-voted="Boolean(post.poll && pollHasVotedByPoll[post.poll.poll_id])"
          :poll-error="post.poll ? pollErrorByPoll[post.poll.poll_id]?.message ?? null : null"
          :poll-error-retryable="Boolean(post.poll && pollErrorByPoll[post.poll.poll_id]?.retryable)"
          :poll-forbidden="Boolean(post.poll && pollForbiddenByPoll[post.poll.poll_id])"
          :poll-close-forbidden="Boolean(post.poll && pollCloseForbiddenByPoll[post.poll.poll_id])"
          :ack-report="ackReportsByPost[post.id]"
          :ack-report-loading="Boolean(ackReportLoadingByPost[post.id])"
          :ack-report-loading-more="Boolean(ackReportLoadingMoreByPost[post.id])"
          :ack-report-denied="ackReportDeniedByPost[post.id]"
          :ack-report-error="ackReportErrorByPost[post.id]"
          @click="saveAnchor(post.id)"
          @open-discussion="onOpenDiscussion"
          @open-subject="onOpenSubject"
          @acknowledge="onAcknowledge"
          @vote-poll="onVotePoll"
          @close-poll="onClosePoll"
          @retry-poll="onRetryPoll"
          @toggle-ack-report="onToggleAckReport"
          @retry-ack-report="onRetryAckReport"
          @load-more-ack-report="onLoadMoreAckReport"
          @retry-outcome="retryOutcome(post)"
        >
          <template #discussion>
            <component
              :is="extensions.Conversation"
              v-if="extensions?.Conversation"
              kind="post"
              :id="post.id"
              :title="post.title"
              embedded
            />
            <p v-else>Обсуждение недоступно.</p>
          </template>
        </PostCard>

        <div
          v-if="!loading && !error && filteredPosts.length === 0"
          class="fx-feed-screen__empty"
          data-feed-empty
        >
          <p v-if="hasActiveFilter">
            По вашему запросу ничего не найдено.
          </p>
          <p v-else>
            В ленте пока нет записей.
          </p>
          <FxButton
            v-if="hasActiveFilter"
            size="small"
            secondary
            data-feed-reset-filters
            @click="resetFilters"
          >
            Сбросить фильтры
          </FxButton>
        </div>
      </div>

      <div v-if="nextCursor && !forbidden" class="fx-feed-screen__more">
        <FxButton
          size="small"
          secondary
          :loading="loading"
          :disabled="loading"
          data-feed-load-more
          @click="loadFeed(nextCursor)"
        >
          Загрузить ещё
        </FxButton>
      </div>
    </div>

    <aside v-if="!forbidden" class="fx-feed-sidebar" data-feed-sidebar aria-label="Сводка ленты">
      <div class="fx-feed-sidebar__card">
        <h2 class="fx-feed-sidebar__title">Сводка</h2>
        <dl class="fx-feed-sidebar__stats">
          <div>
            <dt>Загружено записей</dt>
            <dd data-feed-stat-total>{{ summaryStats.total }}</dd>
          </div>
          <div>
            <dt>Требуют ознакомления</dt>
            <dd data-feed-stat-ack>{{ summaryStats.pendingAck }}</dd>
          </div>
          <div>
            <dt>Группы и проекты</dt>
            <dd data-feed-stat-groups>{{ summaryStats.groupPosts }}</dd>
          </div>
          <div>
            <dt>Опросы</dt>
            <dd data-feed-stat-polls>{{ summaryStats.pollPosts }}</dd>
          </div>
        </dl>
      </div>
    </aside>
  </section>
</template>

<style scoped>
.fx-feed-layout {
  display: grid;
  grid-template-columns: minmax(0, 860px) minmax(220px, 260px);
  justify-content: center;
  gap: 20px;
  padding: 20px;
}
.fx-feed-screen {
  display: flex;
  flex-direction: column;
  gap: 16px;
  min-width: 0;
}
.fx-feed-screen__header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
}
.fx-feed-screen__title {
  margin: 0;
  font-size: 22px;
  font-weight: 600;
}
.fx-feed-screen__controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}
.fx-feed-screen__tabs {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.fx-feed-screen__group-filter {
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: 10px 12px;
  border-radius: 8px;
  border: 1px solid var(--fx-border, #e2e8f0);
  background: var(--fx-surface-subtle, #f8fafc);
}
.fx-feed-screen__audience-note {
  font-size: 12px;
  color: var(--fx-warning-text, #92400e);
}
.fx-feed-screen__stream {
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.fx-feed-screen__loading,
.fx-feed-screen__empty {
  color: var(--fx-text-muted, #64748b);
  text-align: center;
  padding: 24px 0;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 10px;
}
.fx-feed-screen__empty p {
  margin: 0;
}
.fx-feed-screen__more {
  display: flex;
  justify-content: center;
}
.fx-feed-sidebar__card {
  position: sticky;
  top: 16px;
  padding: 16px;
  border-radius: 10px;
  border: 1px solid var(--fx-border, #e2e8f0);
  background: var(--fx-surface, #ffffff);
}
.fx-feed-sidebar__title {
  margin: 0 0 12px;
  font-size: 14px;
  font-weight: 600;
}
.fx-feed-sidebar__stats {
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: 8px;
  font-size: 13px;
}
.fx-feed-sidebar__stats > div {
  display: flex;
  justify-content: space-between;
  gap: 8px;
}
.fx-feed-sidebar__stats dt {
  color: var(--fx-text-muted, #64748b);
}
.fx-feed-sidebar__stats dd {
  margin: 0;
  font-weight: 600;
}
@media (max-width: 960px) {
  .fx-feed-layout {
    grid-template-columns: minmax(0, 1fr);
    padding: 12px;
  }
  .fx-feed-sidebar {
    display: none;
  }
}
</style>
