<script setup lang="ts">
import { computed, nextTick, onScopeDispose, reactive, ref, watch } from 'vue'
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
const notice = ref('')
const action = ref<string>()
const openedTask = ref<string>()
const commands = new Map<string, { command: Decision; key: string }>()
const eligible = reactive(new Set<string>())
const accepted = reactive(new Set<string>())
let loadRequest: AbortController | undefined
let commandRequest: AbortController | undefined
let scrollTop = 0
let openTriggerId: string | undefined

const suspended = computed(() => !!openedTask.value && panels.stack.some(
  (panel) => panel.kind === 'task' && panel.id === openedTask.value,
))
const visible = computed(() => props.show && !suspended.value)
const displayRows = computed(() => tab.value === 'decisions'
  ? rows.value.filter((row) => row.status === 'available' && row.urgency === 'direct_action')
  : rows.value)

function reviewCommand(row: InboxItem) {
  if (quickActions && row.status === 'available' && row.category === 'task.review' &&
      row.item_count === 1 && row.review) {
    return { id: row.ref.id, version: row.review.version, attemptNo: row.review.attemptNo }
  }
}

type Decision = NonNullable<ReturnType<typeof reviewCommand>>
function matches(a: Decision, b?: Decision) {
  return a.id === b?.id && a.version === b.version && a.attemptNo === b.attemptNo
}

async function currentAttempt(command: Decision, signal: AbortSignal) {
  const call = getApiClient().call
  if (!call) return false
  const { id, version, attemptNo } = command
  const context = session.contextHeaders
  try {
    const { data } = await call('tasks.task.get', { id }, context, signal)
    if (signal.aborted || data.id !== id || data.version !== version || !data.actions.includes('accept')) return false
    const history = await call('tasks.task.result_attempts', { id }, context, signal)
    const [latest] = history.items
    return !signal.aborted && latest?.attemptNo === attemptNo && latest.reviewState === 'pending'
  } catch {
    return false
  }
}

// Keep owner requests bounded. A projection alone never authorizes a decision.
async function checkReviews(items: InboxItem[], signal: AbortSignal) {
  const candidates = items.filter((row) => reviewCommand(row) && !accepted.has(row.id))
  for (let i = 0; i < candidates.length; i += 4) {
    signal.throwIfAborted()
    await Promise.all(candidates.slice(i, i + 4).map(async (row) => {
      const expected = reviewCommand(row)
      if (expected && await currentAttempt(expected, signal) && !signal.aborted) eligible.add(row.id)
    }))
  }
}

function clearProjection() {
  rows.value = []
  cursor.value = null
  loaded.value = partial.value = false
  unread.value = scrollTop = 0
  openTriggerId = undefined
  notice.value = ''
  eligible.clear()
  accepted.clear()
  commands.clear()
  emit('unread', 0, scope)
}

function stopRequests() {
  loadRequest?.abort()
  commandRequest?.abort()
  action.value = undefined
  pending.value = false
  eligible.clear()
}

watch(() => session.queryScope, () => {
  stopRequests()
  clearProjection()
}, { flush: 'sync' })

async function restorePosition() {
  await nextTick()
  if (list.value) list.value.scrollTop = scrollTop
}

async function refresh(append = false, preserve = false) {
  if (!props.show || scope !== JSON.stringify(session.queryScope)) return
  loadRequest?.abort()
  eligible.clear()
  const request = new AbortController()
  loadRequest = request
  const signal = AbortSignal.any([request.signal, session.contextHeaders.signal])
  const previous = list.value?.scrollTop ?? scrollTop
  const depth = preserve ? Math.max(rows.value.length, 1) : 1
  pending.value = true
  issue.value = ''
  try {
    let page = await inbox.list(filter, append ? cursor.value : null, signal)
    const nextRows = append ? [...rows.value, ...page.items] : [...page.items]
    let incomplete = page.partial
    while (!append && nextRows.length < depth && page.next_cursor) {
      page = await inbox.list(filter, page.next_cursor, signal)
      nextRows.push(...page.items)
      incomplete ||= page.partial
    }
    signal.throwIfAborted()
    rows.value = nextRows
    cursor.value = page.next_cursor
    unread.value = page.unread_count
    if (!filter.source && !filter.category) emit('unread', page.unread_count, scope)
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
    } else {
      rows.value = rows.value.map(neutral)
    }
    issue.value = loaded.value ? 'Не удалось обновить список' : 'Не удалось загрузить уведомления'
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
    void refresh(false, true).then(() => {
      if (visible.value && openTriggerId) {
        list.value?.querySelector<HTMLElement>(
          `[data-notification-id="${CSS.escape(openTriggerId)}"] [data-notification-open]`,
        )?.focus()
      }
    })
  }
})

onScopeDispose(stopRequests)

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
        issue.value = 'Не удалось загрузить уведомления'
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
    await panels.open(latest.ref, trigger)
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
    if (!call || !matches(expected, reviewCommand(latest)) || !await currentAttempt(expected, signal)) {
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
    accepted.add(row.id)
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
        <div v-if="issue || partial" class="notification-center__feedback" role="alert">
          {{ issue || 'Часть источников сейчас недоступна.' }}
          <FxButton text size="small" :disabled="pending" @click="refresh(false, true)">Повторить</FxButton>
        </div>
        <div ref="list" class="notification-center__scroll">
          <div v-if="!loaded && pending" class="notification-center__skeletons" role="status" aria-label="Загрузка уведомлений">
            <div v-for="line in 4" :key="line" class="notification-center__placeholder" />
          </div>
          <p v-else-if="loaded && !displayRows.length && !cursor" class="notification-center__empty">Нет уведомлений по этому фильтру</p>
          <ul v-if="displayRows.length" class="notification-center__list">
            <li v-for="row in displayRows" :key="row.id" :data-notification-id="row.id" :data-status="row.status"
              :class="{ 'notification-center__unread': row.read_at === null }">
              <FxIcon :name="row.status === 'available' ? 'list' : 'bell'" :size="18" />
              <div class="notification-center__details">
                <strong v-if="row.status === 'neutral'">Источник уведомления недоступен</strong>
                <strong v-else>{{ row.category === 'task.review' ? 'Задача на проверке' : 'Уведомление о задаче' }}</strong>
                <small>
                  <time :datetime="row.created_at">{{ localDate(row.created_at, true) }}</time>
                  <template v-if="row.status === 'available' && row.item_count > 1"> · Событий: {{ row.item_count }}</template>
                </small>
                <div v-if="row.status === 'available'" class="notification-center__row-actions">
                  <FxButton text size="small" data-notification-open :disabled="!!action || pending" @click="open(row, $event)">Открыть задачу</FxButton>
                  <FxButton v-if="eligible.has(row.id) && !accepted.has(row.id)" text size="small"
                    :disabled="!!action || pending" @click="accept(row)">Принять</FxButton>
                </div>
              </div>
              <FxButton v-if="row.status === 'available' && row.read_at === null" text size="small" :disabled="!!action || pending"
                aria-label="Отметить прочитанным" title="Отметить прочитанным" @click="read(row.id)">
                <FxIcon name="check" :size="16" />
              </FxButton>
            </li>
          </ul>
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
  &__feedback { background: var(--color-bg-subtle); }
  &__empty { color: var(--color-text-muted); }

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

  &__details { display: grid; gap: 5px; }
  &__details small { color: var(--color-text-muted); }
  &__unread { background: var(--color-bg-subtle); }
  &__next { margin: 8px 20px; }
  &__placeholder {
    height: 58px;
    margin-bottom: 10px;
    border-radius: var(--radius-md);
    background: var(--color-bg-subtle);
  }
}
</style>
