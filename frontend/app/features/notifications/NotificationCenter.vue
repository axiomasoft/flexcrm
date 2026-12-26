<script setup lang="ts">
import { computed, nextTick, onMounted, onScopeDispose, reactive, ref, watch } from 'vue'
import FxButton from '~/components/ui/FxButton.vue'
import { FxDrawer, FxDrawerContent } from '~/components/ui/controls'
import FxIcon from '~/components/ui/FxIcon.vue'
import { canAppendPanel } from '~/core/contracts/panel'
import { localDate, useWorkspace } from '~/composables/useWorkspace'
import { ApiError } from '~/core/contracts/problem.contracts'
import { usePanelStackStore } from '~/stores/panelStack.store'
import * as v from 'valibot'
import { getApiClient, getRuntimeConfigSnapshot } from '~/core/api/clientSingleton'
import { useSessionStore } from '~/stores/session.store'
import { useRoute, useRouter } from 'vue-router'
import ChannelMatrix from './ChannelMatrix.vue'

const uuid = v.pipe(v.string(), v.regex(/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/))
const baseItem = { id: uuid, read_at: v.nullable(v.string()), created_at: v.string() }
const item = v.variant('status', [
  v.strictObject({ ...baseItem, status: v.literal('neutral') }),
  v.strictObject({
    ...baseItem,
    status: v.literal('available'),
    source: v.literal('tasks'),
    category: v.string(),
    urgency: v.picklist(['direct_action', 'ambient_digest', 'mandatory_immediate']),
    is_mandatory_immediate: v.boolean(),
    item_count: v.number(),
    review: v.optional(v.strictObject({
      version: v.pipe(v.number(), v.safeInteger(), v.minValue(1)),
      attemptNo: v.pipe(v.number(), v.safeInteger(), v.minValue(1), v.maxValue(2147483647)),
    })),
    ref: v.strictObject({ kind: v.literal('task'), id: uuid }),
  }),
])
const page = v.strictObject({
  items: v.array(item),
  next_cursor: v.nullable(uuid),
  unread_count: v.number(),
  partial: v.boolean(),
})
const update = v.strictObject({ updated: v.number() })

type InboxItem = v.InferOutput<typeof item>
type InboxPage = v.InferOutput<typeof page>
type InboxFilter = { unread: boolean; source: string; category: string }

class InboxRequestError extends Error {
  constructor(readonly status: number) {
    super('Не удалось загрузить уведомления')
  }
}

function cookie(name: string) {
  const match = document.cookie.split('; ').find((value) => value.startsWith(name + '='))
  return match && decodeURIComponent(match.slice(name.length + 1))
}

function useNotificationInbox() {
  const session = useSessionStore()
  const config = getRuntimeConfigSnapshot()
  async function request(path: string, method: 'GET' | 'POST', signal: AbortSignal) {
    const { companyId, activeRoleId } = session.contextHeaders
    if (config.apiMode !== 'live' || !companyId || !activeRoleId)
      throw new InboxRequestError(403)
    const send = async (refresh: boolean) => {
      const assertion = await session.ensureAssertion(refresh)
      signal.throwIfAborted()
      if (!assertion) throw new InboxRequestError(401)
      const headers = new Headers({
        Accept: 'application/json',
        Authorization: 'Bearer ' + assertion,
        'FlexCrm-Company-Id': companyId,
        'FlexCrm-Active-Role': activeRoleId,
        'FlexCrm-UI-Version': config.uiVersion,
      })
      if (method === 'POST') headers.set('Content-Type', 'application/json')
      const xsrf = method === 'POST' && cookie('XSRF-TOKEN')
      if (xsrf) headers.set('X-XSRF-TOKEN', xsrf)
      return fetch(config.apiBaseUrl.replace(/\/+$/, '') + path, {
        method, headers, signal, cache: 'no-store', credentials: 'include', redirect: 'error',
        ...(method === 'POST' ? { body: '{}' } : {}),
      })
    }
    let response = await send(false)
    if (response.status === 401) response = await send(true)
    signal.throwIfAborted()
    if (!response.ok) throw new InboxRequestError(response.status)
    const body = await response.json()
    signal.throwIfAborted()
    return body
  }

  return {
    async list(filter: InboxFilter, cursor: string | null, signal: AbortSignal): Promise<InboxPage> {
      const query = new URLSearchParams({ unread_only: String(filter.unread) })
      if (filter.source) query.set('source', filter.source)
      if (filter.category) query.set('category', filter.category)
      if (cursor) query.set('after_id', cursor)
      return v.parse(page, await request('/api/v1/notifications?' + query, 'GET', signal))
    },
    async open(id: string, signal: AbortSignal): Promise<InboxItem> {
      return v.parse(item, await request('/api/v1/notifications/' + v.parse(uuid, id) + '/open', 'GET', signal))
    },
    async read(id: string | null, signal: AbortSignal) {
      const path = id === null ? '/read-all' : '/' + v.parse(uuid, id) + '/read'
      return v.parse(update, await request('/api/v1/notifications' + path, 'POST', signal))
    },
  }
}

const props = defineProps<{ show: boolean }>()
const emit = defineEmits<{ close: []; unread: [count: number, scope: string]; afterLeave: [] }>()
const inbox = useNotificationInbox()
const route = useRoute()
const router = useRouter()
const settingsOpen = computed(() => route.query['notification-settings'] === '1')
function showSettings() { void router.push({ query: { ...route.query, 'notification-settings': '1' }, hash: route.hash }) }
async function hideSettings() {
  const query = { ...route.query }; delete query['notification-settings']
  await router.replace({ query, hash: route.hash }); await nextTick()
  document.querySelector<HTMLElement>('[data-notification-settings]')?.focus()
}
const session = useSessionStore()
const scope = JSON.stringify(session.queryScope)
const workspace = useWorkspace(null)
const quickActions = import.meta.env.VITE_FLEXCRM_NOTIFICATION_QUICK_ACTIONS !== 'off'
const panels = usePanelStackStore()
const filter = reactive<InboxFilter>({ unread: false, source: '', category: '' })
const tab = ref<'all' | 'unread' | 'decisions'>('all')
const rows = ref<InboxItem[]>([])
const list = ref<HTMLElement>()
const cursor = ref<string | null>(null)
const unread = ref(0)
const loaded = ref(false)
const pending = ref(false)
const partial = ref(false)
const issue = ref('')
const forbidden = ref(false)
const notice = ref('')
const action = ref<string>()
const openedTask = ref<string>()
const commands = new Map<string, { command: Decision; key: string }>()
const eligible = reactive(new Set<string>())
const reviewStates = reactive(new Map<string, 'pending' | 'accepted' | 'returned' | 'cancelled'>())
let updates: BroadcastChannel | undefined
const collapsedDays = reactive(new Set<string>())
let loadRequest: AbortController | undefined
let commandRequest: AbortController | undefined
const seenCursors = new Set<string>()
let scrollTop = 0
let openTriggerId: string | undefined

type DayGroup = { key: string; label: string; items: InboxItem[] }

function parseDate(value: string): Date | null {
  const normalized = value.includes('T')
    ? value
    : value.replace(' ', 'T') + (/(Z|[+-]\d\d(:\d\d)?)$/.test(value) ? '' : 'Z')
  const parsed = new Date(normalized)
  return Number.isNaN(parsed.getTime()) ? null : parsed
}

function dayKey(date: Date | null): string {
  if (!date) return 'unknown'
  const y = date.getFullYear()
  const m = String(date.getMonth() + 1).padStart(2, '0')
  const d = String(date.getDate()).padStart(2, '0')
  return `${y}-${m}-${d}`
}

function dayLabel(key: string, date: Date | null): string {
  if (!date || key === 'unknown') return 'Без даты'
  const now = new Date()
  if (key === dayKey(now)) return 'Сегодня'
  const yesterday = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1)
  if (key === dayKey(yesterday)) return 'Вчера'
  const sameYear = date.getFullYear() === now.getFullYear()
  return date.toLocaleDateString('ru-RU', {
    day: 'numeric',
    month: 'long',
    ...(sameYear ? {} : { year: 'numeric' }),
  })
}

function toggleDay(key: string) {
  if (collapsedDays.has(key)) collapsedDays.delete(key)
  else collapsedDays.add(key)
}

function escapeAttr(value: string) {
  return typeof CSS !== 'undefined' && typeof CSS.escape === 'function'
    ? CSS.escape(value)
    : value.replace(/["\\]/g, '\\$&')
}

function itemTitle(row: InboxItem): string {
  if (row.status === 'neutral') return 'Источник уведомления недоступен'
  if (row.category === 'task.review') return 'Задача на проверке'
  if (row.category === 'task.assigned') return 'Назначена задача'
  return 'Уведомление о задаче'
}

const suspended = computed(() => !!openedTask.value && panels.stack.some(
  (panel) => panel.kind === 'task' && panel.id === openedTask.value,
))
const visible = computed(() => props.show && !suspended.value)
function needsDecision(row: InboxItem) {
  return row.status === 'available' && row.urgency === 'direct_action' &&
    (!reviewCommand(row) || reviewStates.get(row.id) === 'pending')
}

const displayRows = computed(() => tab.value === 'decisions'
  ? rows.value.filter(needsDecision)
  : rows.value)
const dayGroups = computed<DayGroup[]>(() => {
  const groups: DayGroup[] = []
  const byKey = new Map<string, DayGroup>()
  for (const row of displayRows.value) {
    const date = parseDate(row.created_at)
    const key = dayKey(date)
    let group = byKey.get(key)
    if (!group) {
      group = { key, label: dayLabel(key, date), items: [] }
      byKey.set(key, group)
      groups.push(group)
    }
    group.items.push(row)
  }
  return groups
})

function reviewCommand(row: InboxItem) {
  if (row.status === 'available' && row.category === 'task.review' &&
      row.item_count === 1 && row.review) {
    return { id: row.ref.id, version: row.review.version, attemptNo: row.review.attemptNo }
  }
}

type Decision = NonNullable<ReturnType<typeof reviewCommand>>
function matches(a: Decision, b?: Decision) {
  return a.id === b?.id && a.version === b.version && a.attemptNo === b.attemptNo
}

async function checkReview(row: InboxItem, signal: AbortSignal) {
  const command = reviewCommand(row)
  const call = getApiClient().call
  if (!command || !call) return false
  const { id, version, attemptNo } = command
  const context = session.contextHeaders
  try {
    // A decision changes the task version and removes 'accept'. Resolve the
    // original attempt independently of permission to act on the current one.
    const { items } = await call('tasks.task.result_attempts', { id }, context, signal)
    signal.throwIfAborted()
    const attempt = items.find(item => item.attemptNo === attemptNo)
    if (!attempt) return false
    reviewStates.set(row.id, attempt.reviewState)
    if (!quickActions || attempt !== items[0] || attempt.reviewState !== 'pending') return false
    const { data } = await call('tasks.task.get', { id }, context, signal)
    return !signal.aborted && data.id === id && data.version === version && data.actions.includes('accept')
  } catch {
    return false
  }
}

// Keep owner requests bounded. A projection alone never authorizes a decision.
async function checkReviews(items: InboxItem[], signal: AbortSignal) {
  const candidates = items.filter(reviewCommand)
  for (let i = 0; i < candidates.length; i += 4) {
    signal.throwIfAborted()
    await Promise.all(candidates.slice(i, i + 4).map(async (row) => {
      if (await checkReview(row, signal) && !signal.aborted) eligible.add(row.id)
    }))
  }
}

function clearProjection() {
  rows.value = []
  cursor.value = null
  loaded.value = partial.value = false
  forbidden.value = false
  issue.value = ''
  unread.value = scrollTop = 0
  openTriggerId = undefined
  notice.value = ''
  eligible.clear()
  reviewStates.clear()
  commands.clear()
  collapsedDays.clear()
  seenCursors.clear()
  emit('unread', 0, scope)
}

function stopRequests() {
  loadRequest?.abort()
  commandRequest?.abort()
  action.value = undefined
  pending.value = false
  eligible.clear()
}

watch(
  [() => session.queryScope, () => session.protectedViewHidden, () => session.isAccessExpired],
  () => {
    stopRequests()
    clearProjection()
  },
  { flush: 'sync' },
)

async function restorePosition() {
  await nextTick()
  if (list.value) list.value.scrollTop = scrollTop
}

async function refresh(append = false, preserve = false, useSavedScroll = false) {
  if (
    scope !== JSON.stringify(session.queryScope) ||
    session.protectedViewHidden ||
    session.isAccessExpired
  ) return
  if (append) {
    if (!cursor.value || seenCursors.has(cursor.value)) {
      cursor.value = null
      partial.value = true
      notice.value = 'Курсор устарел. Обновите список уведомлений.'
      return
    }
    seenCursors.add(cursor.value)
  } else {
    seenCursors.clear()
  }
  loadRequest?.abort()
  eligible.clear()
  const request = new AbortController()
  loadRequest = request
  const signal = AbortSignal.any([request.signal, session.contextHeaders.signal])
  const previous = useSavedScroll ? scrollTop : (list.value?.scrollTop ?? scrollTop)
  const depth = preserve ? Math.max(rows.value.length, 1) : 1
  pending.value = true
  issue.value = ''
  forbidden.value = false
  try {
    // The inbox counts rows after applying source/category filters. The
    // bell always reflects the whole inbox, even when the drawer is closed.
    const globalFilter = { unread: false, source: '', category: '' }
    const filtered = filter.source || filter.category || filter.unread
    const [first, global] = await Promise.all([
      inbox.list(props.show ? filter : globalFilter, append ? cursor.value : null, signal),
      props.show && filtered ? inbox.list(globalFilter, null, signal) : null,
    ])
    signal.throwIfAborted()
    emit('unread', (global ?? first).unread_count, scope)
    if (!props.show) return
    let page = first
    const nextRows = append ? [...rows.value, ...page.items] : [...page.items]
    let incomplete = page.partial
    while (!append && nextRows.length < depth && page.next_cursor) {
      if (seenCursors.has(page.next_cursor)) {
        incomplete = true
        page = { ...page, next_cursor: null }
        break
      }
      seenCursors.add(page.next_cursor)
      page = await inbox.list(filter, page.next_cursor, signal)
      nextRows.push(...page.items)
      incomplete ||= page.partial
    }
    signal.throwIfAborted()
    reviewStates.clear()
    rows.value = nextRows
    if (page.next_cursor && seenCursors.has(page.next_cursor)) {
      cursor.value = null
      incomplete = true
    } else {
      cursor.value = page.next_cursor
    }
    unread.value = page.unread_count
    partial.value = incomplete
    loaded.value = true
    await checkReviews(nextRows, signal)
    signal.throwIfAborted()
    if (!append) {
      scrollTop = preserve ? previous : 0
      await restorePosition()
    }
  } catch (error) {
    if (signal.aborted) return
    if (error instanceof InboxRequestError && error.status < 500 && error.status !== 429) {
      commandRequest?.abort()
      clearProjection()
      if (error.status === 403) {
        forbidden.value = true
        issue.value = 'Нет доступа к уведомлениям.'
      } else {
        issue.value = 'Не удалось загрузить уведомления'
      }
    } else {
      rows.value = rows.value.map(neutral)
      issue.value = loaded.value ? 'Не удалось обновить список' : 'Не удалось загрузить уведомления'
    }
  } finally {
    if (loadRequest === request) pending.value = false
  }
}

function selectTab(value: 'all' | 'unread' | 'decisions') {
  tab.value = value
  filter.unread = value === 'unread'
}

watch(() => [filter.source, filter.category, filter.unread], () => {
  if (!props.show) return
  stopRequests()
  notice.value = ''
  rows.value = []
  loaded.value = false
  cursor.value = null
  void refresh()
})

watch(() => props.show, (show) => {
  if (show) {
    rows.value = rows.value.map(neutral)
    void refresh(false, true)
  } else {
    stopRequests()
    notice.value = ''
  }
}, { immediate: true })

watch(suspended, (hidden, wasHidden) => {
  if (!hidden && wasHidden) {
    openedTask.value = undefined
    void refresh(false, true, true).then(async () => {
      if (visible.value && openTriggerId) {
        const target = rows.value.find((row) => row.id === openTriggerId)
        if (target) {
          collapsedDays.delete(dayKey(parseDate(target.created_at)))
          await nextTick()
        }
        list.value?.querySelector<HTMLElement>(
          `[data-notification-id="${escapeAttr(openTriggerId)}"] [data-notification-open]`,
        )?.focus()
      }
    })
  }
})

function syncInbox() {
  if (!document.hidden && !action.value) void refresh(false, true)
}

onMounted(() => {
  window.addEventListener('focus', syncInbox)
  document.addEventListener('visibilitychange', syncInbox)
  if (!props.show) syncInbox()
  try {
    // Share only an invalidation hint. Each screen reads its own authorized data.
    const recipient = [session.activeAccountId, session.activeCompanyId, session.identity?.id]
    updates = new BroadcastChannel('flexcrm.notifications.v1:' + JSON.stringify(recipient))
    updates.onmessage = ({ data }) => {
      if (data === 'changed') syncInbox()
    }
  } catch {
    // Embedded clients may only support refresh on focus.
  }
})

onScopeDispose(() => {
  window.removeEventListener('focus', syncInbox)
  document.removeEventListener('visibilitychange', syncInbox)
  updates?.close()
  stopRequests()
})

async function run(id: string, operation: (signal: AbortSignal) => Promise<void>) {
  if (action.value || !visible.value || scope !== JSON.stringify(session.queryScope)) return
  const request = new AbortController()
  commandRequest = request
  const signal = AbortSignal.any([request.signal, session.contextHeaders.signal])
  action.value = id
  notice.value = ''
  try {
    await operation(signal)
  } catch (error) {
    if (!signal.aborted) {
      if (error instanceof InboxRequestError && [401, 403].includes(error.status)) {
        loadRequest?.abort()
        pending.value = false
        clearProjection()
        if (error.status === 403) {
          forbidden.value = true
          issue.value = 'Нет доступа к уведомлениям.'
        } else {
          issue.value = 'Не удалось загрузить уведомления'
        }
      } else if (error instanceof InboxRequestError && error.status === 404) {
        reviewUnavailable(id)
      } else {
        notice.value = 'Не удалось выполнить действие. Повторите попытку.'
      }
    }
  } finally {
    if (commandRequest === request) action.value = undefined
  }
}

function neutral(row: InboxItem): InboxItem {
  return { id: row.id, status: 'neutral', read_at: row.read_at, created_at: row.created_at }
}

function reviewUnavailable(id: string) {
  eligible.delete(id)
  commands.delete(id)
  rows.value = rows.value.map((row) => row.id === id ? neutral(row) : row)
  notice.value = 'Источник уведомления недоступен.'
}

function open(row: InboxItem, event: MouseEvent) {
  const trigger = event.currentTarget as HTMLElement
  void run(row.id, async (signal) => {
    const latest = await inbox.open(row.id, signal)
    signal.throwIfAborted()
    if (latest.id !== row.id || latest.status === 'neutral' || row.status !== 'available' || row.ref.id !== latest.ref.id)
      return reviewUnavailable(row.id)
    if (!canAppendPanel(panels.stack, latest.ref)) {
      notice.value = 'Закройте одну из открытых панелей и повторите попытку.'
      return
    }
    scrollTop = list.value?.scrollTop ?? 0
    openTriggerId = row.id
    openedTask.value = latest.ref.id
    try {
      await panels.open(latest.ref, trigger)
    } catch (error) {
      if (openedTask.value === latest.ref.id) openedTask.value = undefined
      throw error
    }
    if (!panels.stack.some((panel) => panel.kind === 'task' && panel.id === latest.ref.id)) {
      if (openedTask.value === latest.ref.id) openedTask.value = undefined
    }
  })
}

function read(id: string | null) {
  void run(id ?? 'all', async (signal) => {
    try {
      await inbox.read(id, signal)
    } catch (error) {
      signal.throwIfAborted()
      if (!(error instanceof InboxRequestError) || ![401, 403].includes(error.status)) throw error
      await refresh(false, true)
      if (!signal.aborted && loaded.value) notice.value = 'Нет права отмечать уведомления прочитанными.'
      return
    }
    signal.throwIfAborted()
    updates?.postMessage('changed')
    await refresh(false, true)
  })
}

function accept(row: InboxItem) {
  const expected = reviewCommand(row)
  if (!expected || !eligible.has(row.id)) return
  void run(row.id, async (signal) => {
    const latest = await inbox.open(row.id, signal)
    signal.throwIfAborted()
    if (latest.status === 'neutral' || latest.id !== row.id || expected.id !== latest.ref.id)
      return reviewUnavailable(row.id)
    const call = getApiClient().call
    if (!call || !matches(expected, reviewCommand(latest)) || !await checkReview(row, signal)) {
      signal.throwIfAborted()
      eligible.delete(row.id)
      commands.delete(row.id)
      notice.value = 'Задача больше не ожидает вашего решения.'
      return
    }
    signal.throwIfAborted()
    const prior = commands.get(row.id)
    const idempotencyKey = prior && matches(expected, prior.command) ? prior.key : crypto.randomUUID()
    commands.set(row.id, { command: expected, key: idempotencyKey })
    try {
      await call('tasks.task.accept', expected, { ...session.contextHeaders, idempotencyKey }, signal)
    } catch (error) {
      signal.throwIfAborted()
      if (error instanceof ApiError && error.errorCode !== 'command_in_progress' &&
          [400, 401, 403, 404, 409, 422].includes(error.status)) {
        eligible.delete(row.id)
        commands.delete(row.id)
        notice.value = 'Задача больше не ожидает вашего решения.'
        await refresh(false, true)
        return
      }
      throw error
    }
    signal.throwIfAborted()
    commands.delete(row.id)
    updates?.postMessage('changed')
    reviewStates.set(row.id, 'accepted')
    eligible.delete(row.id)
    notice.value = 'Задача принята.'
    await workspace.refresh('task')
    signal.throwIfAborted()
    await refresh(false, true)
  })
}

function dismiss() {
  if (settingsOpen.value) { void hideSettings(); return }
  if (!suspended.value) emit('close')
}
</script>

<template>
  <FxDrawer :show="visible" placement="right" width="min(100vw, 660px)"
    @update:show="!$event && dismiss()" @after-leave="!show && emit('afterLeave')">
    <FxDrawerContent title="Уведомления" closable :body-content-style="{ padding: '0' }" @close="dismiss">
      <ChannelMatrix v-if="settingsOpen" @close="hideSettings" />
      <section v-else class="notification-center" aria-label="Центр уведомлений" :aria-busy="pending">
        <div class="notification-center__toolbar">
          <div class="notification-center__summary">
            <strong aria-live="polite">{{ loaded ? `${unread} новых` : 'Входящие' }}</strong>
            <FxButton text data-notification-settings :disabled="!!action || pending" @click="showSettings">Настройки</FxButton>
            <FxButton v-if="loaded && unread > 0" text :disabled="!!action || pending" @click="read(null)">
              Прочитать все
            </FxButton>
          </div>
          <div class="notification-center__filters">
            <div class="notification-center__tabs" role="group" aria-label="Раздел уведомлений">
              <FxButton size="small" :aria-pressed="tab === 'all'" @click="selectTab('all')">Все</FxButton>
              <FxButton size="small" :aria-pressed="tab === 'unread'" @click="selectTab('unread')">Непрочитанные</FxButton>
              <FxButton size="small" :aria-pressed="tab === 'decisions'" @click="selectTab('decisions')">Решения</FxButton>
            </div>
            <label>
              <span>Источник</span>
              <select v-model="filter.source">
                <option value="">Все источники</option>
                <option value="tasks">Задачи</option>
              </select>
            </label>
            <label>
              <span>Событие</span>
              <select v-model="filter.category">
                <option value="">Все события</option>
                <option value="task.review">На проверке</option>
                <option value="task.assigned">Назначение</option>
              </select>
            </label>
          </div>
        </div>

        <div v-if="notice" class="notification-center__feedback" role="status">{{ notice }}</div>
        <div v-if="issue || partial" class="notification-center__feedback" :class="{ 'notification-center__feedback--denied': forbidden }" role="alert">
          {{ issue || 'Часть источников сейчас недоступна.' }}
          <FxButton text size="small" :disabled="pending" @click="refresh(false, true)">Повторить</FxButton>
        </div>
        <div ref="list" class="notification-center__scroll">
          <div v-if="!loaded && pending" class="notification-center__skeletons" role="status" aria-label="Загрузка уведомлений">
            <div v-for="line in 4" :key="line" class="notification-center__placeholder" />
          </div>
          <p v-else-if="loaded && !displayRows.length && !cursor" class="notification-center__empty">Нет уведомлений по этому фильтру</p>
          <p v-else-if="loaded && !displayRows.length && cursor" class="notification-center__empty">Нет событий, требующих решения, на загруженной странице.</p>
          <div v-if="dayGroups.length" class="notification-center__groups">
            <div v-for="group in dayGroups" :key="group.key" class="notification-center__group" :data-notification-day="group.key">
              <button
                type="button"
                class="notification-center__group-toggle"
                :aria-expanded="!collapsedDays.has(group.key)"
                @click="toggleDay(group.key)"
              >
                <span class="notification-center__group-label">{{ group.label }}</span>
                <span class="notification-center__group-count">{{ group.items.length }}</span>
                <FxIcon :name="collapsedDays.has(group.key) ? 'chevron-right' : 'chevron-down'" :size="14" />
              </button>
              <ul v-if="!collapsedDays.has(group.key)" class="notification-center__list">
                <li
                  v-for="row in group.items"
                  :key="row.id"
                  :data-notification-id="row.id"
                  :data-status="row.status"
                  :data-read="row.read_at === null ? 'false' : 'true'"
                  :data-completed="reviewStates.get(row.id) === 'accepted' ? 'true' : 'false'"
                  :class="{
                    'notification-center__unread': row.read_at === null,
                    'notification-center__completed': reviewStates.get(row.id) === 'accepted',
                  }"
                >
                  <FxIcon :name="row.status === 'available' ? 'list' : 'bell'" :size="18" />
                  <div class="notification-center__details">
                    <div class="notification-center__title-row">
                      <span v-if="row.read_at === null" class="notification-center__dot" aria-hidden="true" />
                      <strong>{{ itemTitle(row) }}</strong>
                      <template v-if="row.status === 'available'">
                        <span v-if="reviewStates.get(row.id) === 'accepted'" class="notification-center__pill notification-center__pill--done">Выполнено</span>
                        <span v-else-if="reviewStates.get(row.id) === 'returned'" class="notification-center__pill">Возвращено</span>
                        <span v-else-if="reviewStates.get(row.id) === 'cancelled'" class="notification-center__pill">Отменено</span>
                        <span v-else-if="needsDecision(row)" class="notification-center__pill notification-center__pill--action">Требует решения</span>
                        <span v-else-if="row.is_mandatory_immediate" class="notification-center__pill notification-center__pill--mandatory">Обязательно</span>
                        <span v-if="row.read_at === null" class="notification-center__pill notification-center__pill--unread">Непрочитано</span>
                        <span v-else class="notification-center__pill notification-center__pill--read">Прочитано</span>
                      </template>
                    </div>
                    <small>
                      <time :datetime="row.created_at">{{ localDate(row.created_at, true) }}</time>
                      <template v-if="row.status === 'available' && row.item_count > 1"> · Событий: {{ row.item_count }}</template>
                    </small>
                    <div v-if="row.status === 'available'" class="notification-center__row-actions">
                      <FxButton text size="small" data-notification-open :disabled="!!action || pending" @click="open(row, $event)">Открыть задачу</FxButton>
                      <FxButton v-if="eligible.has(row.id)" text size="small"
                        :disabled="!!action || pending" @click="accept(row)">Принять</FxButton>
                    </div>
                  </div>
                  <FxButton v-if="row.status === 'available' && row.read_at === null" text size="small" :disabled="!!action || pending"
                    aria-label="Отметить прочитанным" title="Отметить прочитанным" @click="read(row.id)">
                    <FxIcon name="check" :size="16" />
                  </FxButton>
                </li>
              </ul>
            </div>
          </div>
          <FxButton v-if="cursor" text class="notification-center__next" :disabled="pending || !!action" @click="refresh(true)">
            Загрузить ещё
          </FxButton>
        </div>
      </section>
    </FxDrawerContent>
  </FxDrawer>
</template>

<style scoped lang="scss">
.notification-center {
  display: flex;
  flex-direction: column;
  height: 100%;
  color: var(--color-text);

  &__toolbar {
    padding: 8px 20px 16px;
    border-bottom: 1px solid var(--color-border);
  }

  &__summary, &__filters, &__tabs, &__row-actions {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
  }

  &__summary { justify-content: space-between; margin-bottom: 12px; }
  &__filters { justify-content: space-between; }
  &__filters label { display: grid; gap: 4px; font-size: var(--text-sm); }

  &__filters select {
    @include fx-focus-ring;
    min-height: 32px;
    padding-inline: 8px;
    color: var(--color-text);
    background: var(--color-bg-page);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-md);
  }

  &__scroll { flex: 1; min-height: 0; overflow: auto; }
  &__feedback, &__empty, &__skeletons { padding: 14px 20px; }
  &__feedback {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    background: var(--color-bg-subtle);
  }
  &__feedback--denied { color: var(--color-danger, #c62828); }
  &__empty { color: var(--color-text-muted); }

  &__groups { display: flex; flex-direction: column; }

  &__group-toggle {
    @include fx-focus-ring;
    display: flex;
    align-items: center;
    gap: 8px;
    width: 100%;
    padding: 8px 20px;
    border: 0;
    border-bottom: 1px solid var(--color-border);
    background: var(--color-bg-elevated, var(--color-bg-page));
    color: var(--color-text-muted);
    font-size: var(--text-xs, 12px);
    font-weight: 600;
    text-align: left;
    cursor: pointer;

    &:hover { color: var(--color-text); }
  }

  &__group-count {
    margin-inline-start: auto;
    font-variant-numeric: tabular-nums;
  }

  &__list {
    margin: 0;
    padding: 0;
    list-style: none;

    li {
      display: grid;
      grid-template-columns: auto minmax(0, 1fr) auto;
      align-items: start;
      gap: 12px;
      padding: 14px 20px;
      border-bottom: 1px solid var(--color-border);
    }
  }

  &__details { display: grid; gap: 5px; min-width: 0; }
  &__details small { color: var(--color-text-muted); }
  &__title-row {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px;
  }
  &__dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--color-accent, #2563eb);
    flex-shrink: 0;
  }
  &__pill {
    padding: 1px 6px;
    border-radius: var(--radius-sm, 4px);
    font-size: 11px;
    line-height: 1.4;
    border: 1px solid var(--color-border);
    color: var(--color-text-muted);
    background: var(--color-bg-page);

    &--action { color: var(--color-warning, #b45309); border-color: currentColor; }
    &--mandatory { color: var(--color-danger, #c62828); border-color: currentColor; }
    &--done { color: var(--color-success, #15803d); border-color: currentColor; }
    &--unread { color: var(--color-accent, #2563eb); border-color: currentColor; }
    &--read { opacity: 0.8; }
  }
  &__unread { background: var(--color-bg-subtle); }
  &__completed { border-inline-start: 3px solid var(--color-success, #15803d); }
  &__next { margin: 8px 20px; }
  &__placeholder {
    height: 58px;
    margin-bottom: 10px;
    border-radius: var(--radius-md);
    background: var(--color-bg-subtle);
  }

  @include fx-respond-below($bp-mobile) {
    &__toolbar { padding: 8px 14px 14px; }
    &__group-toggle { padding: 10px 14px; min-height: 40px; }
    &__list li { padding: 12px 14px; }
    &__feedback, &__empty, &__skeletons { padding: 12px 14px; }
  }
}
</style>
