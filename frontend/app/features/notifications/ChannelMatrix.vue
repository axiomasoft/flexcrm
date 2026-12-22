<script setup lang="ts">
import { computed, onMounted, onScopeDispose, reactive, ref, watch } from 'vue'
import FxButton from '~/components/ui/FxButton.vue'
import { getRuntimeConfigSnapshot } from '~/core/api/clientSingleton'
import { useSessionStore } from '~/stores/session.store'

type Mode = 'instant' | 'hourly' | 'daily' | 'off'
type Quiet = { timezone: string; start_minute: number; end_minute: number }
type Preference = { category: string; digest_mode: Mode; channel_modes: Record<string, Mode>; quiet_hours_json: Quiet | null }
type Change = { category: string; channel: string; mode: Mode; quiet_hours_json?: Quiet | null }
type Preview = { mode: string; reason: string; nextAt: string | null; source: string }
type ErrorKind = '' | 'load' | 'preview' | 'save' | 'validation' | 'test' | 'poll'

class PreferenceRequestError extends Error {
  constructor(
    readonly status: number,
    readonly code = '',
    message = '',
  ) {
    super(message || String(status))
  }
}

const emit = defineEmits<{ close: [] }>()
const session = useSessionStore()
const config = getRuntimeConfigSnapshot()

let scopeAbort = new AbortController()
let scope = session.contextHeaders
let scopeKey = JSON.stringify(session.queryScope)
let signal = AbortSignal.any([scopeAbort.signal, scope.signal])

const items = ref<Preference[]>([])
const version = ref('')
const busy = ref(false)
const saving = ref(false)
const error = ref('')
const errorKind = ref<ErrorKind>('')
const errorStatus = ref<number | null>(null)
const message = ref('')
const advanced = ref(false)
const confirm = ref(false)
const pendingReset = ref(false)
const changes = ref<Change[]>([])
const previews = reactive<Record<string, Preview>>({})
const previewErrors = reactive<Record<string, string>>({})
const defaultZone = Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC'
const zone = ref(defaultZone)
const quietDrafts = reactive(new Map<string, Quiet | null>())
const quietEnabled = ref(false)
const start = ref('22:00')
const end = ref('07:00')
const selected = ref('tasks')
const expandedGroups = reactive(new Set<string>(['tasks']))
const isMobile = ref(false)
const operation = ref('')
const testState = ref('')
const testPending = computed(() => ['queued', 'deferred', 'uncertain', 'transferred'].includes(testState.value))
const polling = ref(false)
const categories = computed(() => [...new Set(['tasks', 'task.assigned', 'task.review', 'security', ...items.value.map(item => item.category).filter(category => !category.startsWith('sub_'))])])
const channels = [
  { key: 'in_app', name: 'В системе' },
  { key: 'email', name: 'Электронная почта' },
  { key: 'push', name: 'Push' },
  { key: 'sms', name: 'SMS' },
] as const
const mandatoryCategories = ['requires_ack', 'security', 'role_revoke', 'hitl', 'webhook_subscription_paused']
const modes: Record<Mode, string> = { instant: 'Сразу', hourly: 'Раз в час', daily: 'Раз в день', off: 'Выключено' }
const categoryNames: Record<string, string> = {
  tasks: 'Задачи (общее правило)',
  'task.assigned': 'Назначение задачи',
  'task.review': 'Задача на проверке',
  security: 'Безопасность',
  requires_ack: 'Требует подтверждения',
  role_revoke: 'Отзыв роли',
  hitl: 'Подтверждение действия',
  webhook_subscription_paused: 'Приостановка вебхука',
}
const reasonNames: Record<string, string> = {
  mandatory: 'Обязательное уведомление',
  channel_unavailable: 'Канал недоступен',
  entity_muted: 'Объект заглушён',
  channel_disabled: 'Канал выключен',
  quiet_hours: 'Тихие часы',
  digest: 'Ожидает дайджеста',
  digest_due: 'Дайджест готов',
  enabled: 'Канал включён',
}
const sourceNames: Record<string, string> = {
  channel: 'Канал (переопределение)',
  category: 'Категория',
  default: 'По умолчанию',
  mandatory: 'Обязательное',
  availability: 'Доступность',
  entity: 'Объект',
}
const testStateNames: Record<string, string> = {
  queued: 'В очереди',
  deferred: 'Отложено',
  transferred: 'Передано',
  delivered: 'Доставлено (тест)',
  uncertain: 'Проверяем результат',
  read: 'Прочитано',
}
const timePattern = /^([01]\d|2[0-3]):[0-5]\d$/
const versionPattern = /^"notification-policy-v3-[0-9a-f]{64}"$/
const endpoint = '/api/v1/notifications/preferences'

let testCommand: { category: string; key: string } | undefined
let commandKey: string | undefined
let timer: ReturnType<typeof setTimeout> | undefined
let hydratingQuiet = false
let mediaQuery: MediaQueryList | undefined

function mandatory(category: string) {
  return mandatoryCategories.includes(category)
}

function preference(category: string) {
  return items.value.find(item => item.category === category)
}

function savedMode(category: string, channel: string): Mode {
  const saved = preference(category)
  return saved?.channel_modes[channel] ?? saved?.digest_mode ?? 'instant'
}

function mode(category: string, channel: string): Mode {
  return changes.value.find(change => change.category === category && change.channel === channel)?.mode ?? savedMode(category, channel)
}

function isCellDirty(category: string, channel: string): boolean {
  return changes.value.some(change => change.category === category && change.channel === channel && change.mode !== savedMode(category, channel))
}

function minute(value: string) {
  const [hours, minutes] = value.split(':').map(Number)
  return (hours ?? 0) * 60 + (minutes ?? 0)
}

function hhmm(value: number) {
  return `${String(Math.floor(value / 60)).padStart(2, '0')}:${String(value % 60).padStart(2, '0')}`
}

function isValidTime(value: string): boolean {
  return timePattern.test(value.trim())
}

function isValidTimeZone(tz: string): boolean {
  const trimmed = tz.trim()
  if (!trimmed) return false
  try {
    new Intl.DateTimeFormat('ru-RU', { timeZone: trimmed })
    return true
  } catch {
    return false
  }
}

function formatDeferred(iso: string | null, tz: string): string {
  if (!iso) return ''
  const parsed = new Date(iso)
  if (Number.isNaN(parsed.getTime())) return ''
  const safeZone = isValidTimeZone(tz) ? tz.trim() : defaultZone
  try {
    return parsed.toLocaleString('ru-RU', { timeZone: safeZone })
  } catch {
    return parsed.toISOString()
  }
}

function safePreviewZone(): string {
  return isValidTimeZone(zone.value) ? zone.value.trim() : defaultZone
}

const quietValidationError = computed(() => {
  if (!quietEnabled.value || mandatory(selected.value)) return ''
  if (!isValidTime(start.value) || !isValidTime(end.value)) {
    return 'Укажите время начала и окончания в формате ЧЧ:ММ.'
  }
  if (start.value.trim() === end.value.trim()) {
    return 'Время начала и окончания тихих часов не должно совпадать.'
  }
  if (!isValidTimeZone(zone.value)) {
    return 'Укажите корректный часовой пояс IANA (например, UTC или Europe/Moscow).'
  }
  return ''
})

function quietWindowDescription(value: Quiet | null): string {
  if (!value) return 'Тихие часы выключены — уведомления приходят по расписанию канала.'
  if (value.start_minute === value.end_minute) return 'Интервал некорректен: начало и конец совпадают.'
  if (value.start_minute > value.end_minute) {
    return `Переход через полночь: с ${hhmm(value.start_minute)} до ${hhmm(value.end_minute)} следующего дня (${value.timezone}).`
  }
  return `Внутри суток: с ${hhmm(value.start_minute)} до ${hhmm(value.end_minute)} (${value.timezone}).`
}

const quietSummary = computed(() => {
  if (mandatory(selected.value)) {
    return 'Для обязательных уведомлений тихие часы не действуют — они доставляются сразу.'
  }
  if (!quietEnabled.value) return quietWindowDescription(null)
  if (quietValidationError.value) return quietValidationError.value
  return quietWindowDescription(quiet())
})

const draftCount = computed(() => {
  const proposed = new Set(changes.value.map(change => `${change.category}:${change.channel}`))
  for (const category of quietDrafts.keys()) {
    if (![...proposed].some(key => key.startsWith(`${category}:`))) {
      proposed.add(`${category}:quiet`)
    }
  }
  return proposed.size
})

function quiet(): Quiet | null {
  return quietEnabled.value
    ? { timezone: zone.value.trim(), start_minute: minute(start.value.trim()), end_minute: minute(end.value.trim()) }
    : null
}

function sameQuiet(a: Quiet | null | undefined, b: Quiet | null | undefined): boolean {
  if (!a && !b) return true
  if (!a || !b) return false
  return a.timezone === b.timezone && a.start_minute === b.start_minute && a.end_minute === b.end_minute
}

function loadQuiet() {
  hydratingQuiet = true
  try {
    const value = quietDrafts.has(selected.value) ? quietDrafts.get(selected.value) : preference(selected.value)?.quiet_hours_json
    quietEnabled.value = !!value
    zone.value = value?.timezone ?? defaultZone
    start.value = value ? hhmm(value.start_minute) : '22:00'
    end.value = value ? hhmm(value.end_minute) : '07:00'
  } finally {
    hydratingQuiet = false
  }
}

function rememberQuiet() {
  if (hydratingQuiet) return
  const category = selected.value
  if (mandatory(category)) return
  const saved = preference(category)?.quiet_hours_json
  if (quietEnabled.value && quietValidationError.value) return
  const next = quiet()
  if (sameQuiet(next, saved)) {
    quietDrafts.delete(category)
  } else if (available(category, 'in_app')) {
    quietDrafts.set(category, next)
  }
}

function selectCategory(category: string) {
  if (category === selected.value) return
  if (quietEnabled.value && quietValidationError.value) {
    setError(quietValidationError.value, 'validation', null)
    return
  }
  rememberQuiet()
  selected.value = category
  expandedGroups.add(category)
  if (errorKind.value === 'validation') clearError()
  loadQuiet()
}

function toggleGroup(category: string) {
  if (expandedGroups.has(category)) {
    expandedGroups.delete(category)
    return
  }
  if (quietEnabled.value && quietValidationError.value && selected.value !== category) {
    setError(quietValidationError.value, 'validation', null)
    return
  }
  rememberQuiet()
  expandedGroups.add(category)
  if (selected.value !== category) {
    selected.value = category
    if (errorKind.value === 'validation') clearError()
    loadQuiet()
  }
}

function activeChannelsSummary(category: string): string {
  const active = channels
    .filter(channel => available(category, channel.key) && mode(category, channel.key) !== 'off')
    .map(channel => `${channel.name}: ${modes[mode(category, channel.key)]}`)
  const hasQuiet = quietDrafts.has(category) ? !!quietDrafts.get(category) : !!preference(category)?.quiet_hours_json
  const base = active.length ? active.join(' · ') : 'Все каналы выключены'
  return hasQuiet && !mandatory(category) ? `${base} · Тихие часы` : base
}

function clearError() {
  error.value = ''
  errorKind.value = ''
  errorStatus.value = null
}

function setError(text: string, kind: ErrorKind, status: number | null) {
  error.value = text
  errorKind.value = kind
  errorStatus.value = status
}

function resetLocalState() {
  if (timer) clearTimeout(timer)
  timer = undefined
  items.value = []
  version.value = ''
  changes.value = []
  quietDrafts.clear()
  for (const key of Object.keys(previews)) delete previews[key]
  for (const key of Object.keys(previewErrors)) delete previewErrors[key]
  commandKey = undefined
  testCommand = undefined
  operation.value = ''
  testState.value = ''
  confirm.value = false
  pendingReset.value = false
  busy.value = false
  saving.value = false
  polling.value = false
  message.value = ''
  clearError()
  selected.value = 'tasks'
  expandedGroups.clear()
  expandedGroups.add('tasks')
  loadQuiet()
}

function clearMatrixAccess() {
  items.value = []
  version.value = ''
  changes.value = []
  quietDrafts.clear()
  for (const key of Object.keys(previews)) delete previews[key]
  for (const key of Object.keys(previewErrors)) delete previewErrors[key]
  commandKey = undefined
  testCommand = undefined
  operation.value = ''
  testState.value = ''
  confirm.value = false
  pendingReset.value = false
  if (timer) clearTimeout(timer)
  timer = undefined
  loadQuiet()
}

watch([quietEnabled, start, end, zone], () => {
  if (hydratingQuiet) return
  if (errorKind.value === 'validation' && !quietValidationError.value) clearError()
  if (!quietValidationError.value) {
    rememberQuiet()
    commandKey = undefined
  }
})

watch(() => JSON.stringify(session.queryScope), (nextKey) => {
  if (nextKey === scopeKey) return
  scopeAbort.abort()
  scopeAbort = new AbortController()
  scope = session.contextHeaders
  scopeKey = nextKey
  signal = AbortSignal.any([scopeAbort.signal, scope.signal])
  resetLocalState()
  void load()
}, { flush: 'sync' })

async function request(path: string, method: 'GET' | 'POST' | 'PUT', body?: unknown, key?: string) {
  const activeScope = scope
  const activeSignal = signal
  const activeKey = scopeKey
  const { companyId, activeRoleId, contextEpoch } = activeScope
  if (config.apiMode !== 'live' || !companyId || !activeRoleId) {
    throw new PreferenceRequestError(403, 'forbidden', 'Настройки недоступны для вашей роли.')
  }
  const assertCurrent = () => {
    activeSignal.throwIfAborted()
    if (
      JSON.stringify(session.queryScope) !== activeKey ||
      session.contextEpoch !== contextEpoch ||
      session.activeCompanyId !== companyId ||
      session.activeRoleId !== activeRoleId
    ) {
      throw new DOMException('Рабочая область изменилась', 'AbortError')
    }
  }
  const send = async (refresh: boolean) => {
    assertCurrent()
    const assertion = await session.ensureAssertion(refresh)
    assertCurrent()
    if (!assertion) throw new PreferenceRequestError(401, 'unauthorized')
    const headers = new Headers({
      Accept: 'application/json',
      Authorization: 'Bearer ' + assertion,
      'FlexCrm-Company-Id': companyId,
      'FlexCrm-Active-Role': activeRoleId,
      'FlexCrm-UI-Version': config.uiVersion,
    })
    if (method !== 'GET') {
      headers.set('Content-Type', 'application/json')
      const token = document.cookie.split('; ').find(value => value.startsWith('XSRF-TOKEN='))
      if (token) headers.set('X-XSRF-TOKEN', decodeURIComponent(token.slice(11)))
    }
    if (key) headers.set('Idempotency-Key', key)
    if (method === 'PUT') headers.set('If-Match', version.value)
    return fetch(config.apiBaseUrl.replace(/\/+$/, '') + path, {
      method,
      headers,
      signal: activeSignal,
      cache: 'no-store',
      credentials: 'include',
      redirect: 'error',
      ...(body === undefined ? {} : { body: JSON.stringify(body) }),
    })
  }
  let response = await send(false)
  if (response.status === 401) response = await send(true)
  assertCurrent()
  if (!response.ok) {
    let code = ''
    let detail = ''
    try {
      const payload = await response.json()
      if (payload && typeof payload === 'object') {
        code = typeof payload.code === 'string' ? payload.code : ''
        detail = typeof payload.detail === 'string' ? payload.detail : ''
      }
    } catch {
      // Ignore non-JSON error bodies.
    }
    assertCurrent()
    throw new PreferenceRequestError(response.status, code, detail || String(response.status))
  }
  const payload = await response.json()
  assertCurrent()
  return { body: payload, etag: response.headers.get('ETag') || '' }
}

async function preview(category: string, channel: string, proposed: Change[] = []) {
  const key = category + ':' + channel
  const result = await request(endpoint + '/preview', 'POST', {
    category,
    channel,
    tzid: safePreviewZone(),
    at: new Date().toISOString(),
    ...(proposed.length ? { preset: proposed } : {}),
  })
  previews[key] = result.body as Preview
  delete previewErrors[key]
}

async function refreshPreviews() {
  const activeSignal = signal
  const tasks = categories.value.flatMap(category => channels.map(async (channel) => {
    const key = category + ':' + channel.key
    try {
      await preview(category, channel.key)
    } catch (reason) {
      if (activeSignal.aborted) return
      if (reason instanceof PreferenceRequestError && (reason.status === 401 || reason.status === 403)) {
        throw reason
      }
      previewErrors[key] = 'Не удалось получить прогноз.'
    }
  }))
  await Promise.all(tasks)
}

function applyMatrix(result: { body: { items: Preference[]; matrixVersion?: unknown }; etag: string }) {
  const value = 'matrixVersion' in result.body ? result.body.matrixVersion : result.etag
  if (typeof value !== 'string' || !versionPattern.test(value)) {
    version.value = ''
    throw new Error('missing_version')
  }
  version.value = value
  items.value = result.body.items
  changes.value = []
  quietDrafts.clear()
  commandKey = undefined
  confirm.value = false
  pendingReset.value = false
  loadQuiet()
}

async function load() {
  if (busy.value) return
  const activeSignal = signal
  busy.value = true
  message.value = ''
  clearError()
  try {
    const result = await request(endpoint, 'GET')
    applyMatrix(result)
    await refreshPreviews()
  } catch (reason) {
    if (activeSignal.aborted) return
    if (reason instanceof PreferenceRequestError && reason.status === 403) {
      clearMatrixAccess()
      setError('Настройки недоступны для вашей роли.', 'load', 403)
    } else if (reason instanceof PreferenceRequestError && reason.status === 401) {
      clearMatrixAccess()
      setError('Требуется повторный вход для доступа к настройкам.', 'load', 401)
    } else {
      setError('Не удалось загрузить настройки.', 'load', reason instanceof PreferenceRequestError ? reason.status : null)
    }
  } finally {
    if (signal === activeSignal) busy.value = false
  }
}

function available(category: string, channel: string) {
  const value = previews[category + ':' + channel]
  return !!value && value.reason !== 'channel_unavailable'
}

function choose(category: string, channel: string, value: Mode) {
  if (busy.value || saving.value || !available(category, channel) || mandatory(category) || confirm.value) return
  changes.value = changes.value.filter(change => change.category !== category || change.channel !== channel)
  if (value !== savedMode(category, channel)) changes.value.push({ category, channel, mode: value })
  commandKey = undefined
  pendingReset.value = false
  if (errorKind.value === 'save' || errorKind.value === 'preview') clearError()
}

function withQuiet(proposed: Change[]) {
  for (const [category, value] of quietDrafts) {
    const cell = proposed.find(change => change.category === category)
    if (cell) cell.quiet_hours_json = value
    else proposed.push({ category, channel: 'in_app', mode: savedMode(category, 'in_app'), quiet_hours_json: value })
  }
  return proposed
}

function reset() {
  if (busy.value || saving.value) return
  message.value = ''
  clearError()
  const proposed: Change[] = []
  quietDrafts.clear()
  for (const category of categories.value) {
    if (mandatory(category)) continue
    for (const { key } of channels) {
      if (available(category, key) && savedMode(category, key) !== 'instant') {
        proposed.push({ category, channel: key, mode: 'instant' })
      }
    }
    if (available(category, 'in_app') && preference(category)?.quiet_hours_json) quietDrafts.set(category, null)
  }
  changes.value = withQuiet(proposed)
  loadQuiet()
  commandKey = undefined
  if (changes.value.length > 0) {
    pendingReset.value = true
    confirm.value = true
  } else {
    pendingReset.value = false
    confirm.value = false
    message.value = 'Настройки уже соответствуют значениям по умолчанию.'
  }
}

async function review() {
  if (busy.value || saving.value) return
  message.value = ''
  if (quietValidationError.value) {
    setError(quietValidationError.value, 'validation', null)
    return
  }
  rememberQuiet()
  const proposed = withQuiet(changes.value.map(change => ({ ...change })))
  if (!proposed.length) {
    message.value = 'Нет изменений для сохранения.'
    return
  }
  const activeSignal = signal
  busy.value = true
  clearError()
  try {
    await Promise.all(proposed.map(change => preview(change.category, change.channel, proposed)))
    changes.value = proposed
    pendingReset.value = false
    confirm.value = true
  } catch (reason) {
    if (activeSignal.aborted) return
    changes.value = proposed
    if (reason instanceof PreferenceRequestError && reason.status === 403) {
      setError('Нет прав для предпросмотра доставки. Ваши изменения сохранены локально.', 'preview', 403)
    } else if (reason instanceof PreferenceRequestError && reason.status === 422) {
      setError('Не удалось получить прогноз: проверьте параметры расписания и часовой пояс.', 'preview', 422)
    } else {
      setError('Не удалось получить прогноз.', 'preview', reason instanceof PreferenceRequestError ? reason.status : null)
    }
  } finally {
    if (signal === activeSignal) busy.value = false
  }
}

async function save() {
  if (busy.value || saving.value || !changes.value.length) return
  const activeSignal = signal
  busy.value = true
  saving.value = true
  message.value = ''
  clearError()
  commandKey ??= crypto.randomUUID()
  try {
    const result = await request(endpoint, 'PUT', { changes: changes.value, expectedVersion: version.value }, commandKey)
    applyMatrix(result)
    message.value = 'Настройки сохранены.'
    await refreshPreviews()
  } catch (reason) {
    if (activeSignal.aborted) return
    if (reason instanceof PreferenceRequestError && reason.status === 409) {
      commandKey = undefined
      setError('Настройки изменились в другой вкладке. Обновите матрицу.', 'save', 409)
    } else if (reason instanceof PreferenceRequestError && reason.status === 403) {
      commandKey = undefined
      setError('Нет прав для сохранения настроек. Ваши изменения сохранены локально.', 'save', 403)
    } else if (reason instanceof PreferenceRequestError && reason.status === 401) {
      commandKey = undefined
      setError('Сессия истекла. Ваши изменения сохранены локально — повторите после входа.', 'save', 401)
    } else if (reason instanceof PreferenceRequestError && reason.status === 422) {
      commandKey = undefined
      setError('Не удалось сохранить настройки: проверьте расписание и каналы.', 'save', 422)
    } else {
      // Preserve commandKey on network/5xx failures so retry is idempotent.
      setError('Не удалось сохранить настройки. Проверьте соединение и повторите попытку.', 'save', reason instanceof PreferenceRequestError ? reason.status : null)
    }
  } finally {
    if (signal === activeSignal) {
      busy.value = false
      saving.value = false
    }
  }
}

function editDraft() {
  confirm.value = false
  pendingReset.value = false
  clearError()
}

function cancel() {
  quietDrafts.clear()
  changes.value = []
  confirm.value = false
  pendingReset.value = false
  commandKey = undefined
  message.value = ''
  clearError()
  loadQuiet()
  void refreshPreviews().catch((reason) => {
    if (!signal.aborted) {
      setError('Не удалось обновить прогноз.', 'preview', reason instanceof PreferenceRequestError ? reason.status : null)
    }
  })
}

async function testDelivery() {
  if (busy.value || testPending.value) return
  const activeSignal = signal
  busy.value = true
  message.value = ''
  clearError()
  testCommand ??= { category: selected.value, key: crypto.randomUUID() }
  try {
    const result = await request(endpoint + '/test', 'POST', { category: testCommand.category, channel: 'in_app', fixtureId: 'test-notice' }, testCommand.key)
    operation.value = result.body.operationId
    testState.value = result.body.state
    testCommand = undefined
    void poll()
  } catch (reason) {
    if (activeSignal.aborted) return
    if (reason instanceof PreferenceRequestError && reason.status === 403) {
      testCommand = undefined
      setError('Не удалось начать тестовую доставку. Нет прав для выполнения операции.', 'test', 403)
    } else if (reason instanceof PreferenceRequestError && reason.status === 422) {
      testCommand = undefined
      setError('Не удалось начать тестовую доставку. Проверьте выбранную категорию.', 'test', 422)
    } else {
      setError('Не удалось начать тестовую доставку.', 'test', reason instanceof PreferenceRequestError ? reason.status : null)
    }
  } finally {
    if (signal === activeSignal) busy.value = false
  }
}

async function poll() {
  if (!operation.value || polling.value || !testPending.value) return
  if (timer) clearTimeout(timer)
  timer = undefined
  const activeSignal = signal
  polling.value = true
  if (errorKind.value === 'poll') clearError()
  try {
    const result = await request(endpoint + '/tests/' + encodeURIComponent(operation.value), 'GET')
    testState.value = result.body.state
    if (testPending.value) timer = setTimeout(() => void poll(), 1500)
  } catch (reason) {
    if (!activeSignal.aborted) {
      setError('Не удалось проверить статус доставки.', 'poll', reason instanceof PreferenceRequestError ? reason.status : null)
    }
  } finally {
    if (signal === activeSignal) polling.value = false
  }
}

function handleMediaChange(event: MediaQueryListEvent) {
  isMobile.value = event.matches
}

onMounted(() => {
  if (typeof window !== 'undefined' && typeof window.matchMedia === 'function') {
    mediaQuery = window.matchMedia('(max-width: 767px)')
    isMobile.value = mediaQuery.matches
    mediaQuery.addEventListener?.('change', handleMediaChange)
  }
  void load()
})

onScopeDispose(() => {
  scopeAbort.abort()
  if (timer) clearTimeout(timer)
  mediaQuery?.removeEventListener?.('change', handleMediaChange)
})
</script>

<template>
  <section class="channel-matrix" aria-label="Настройки уведомлений" :aria-busy="busy">
    <header class="channel-matrix__header">
      <FxButton text @click="emit('close')">Назад к уведомлениям</FxButton>
      <h2>Настройки уведомлений</h2>
    </header>
    <p>Настройки действуют во всех рабочих пространствах аккаунта. Доступность канала определяется текущей компанией и ролью.</p>
    <p v-if="error" class="channel-matrix__alert" :data-error-kind="errorKind" :data-error-status="errorStatus ?? undefined" role="alert">
      <span>{{ error }}</span>
      <FxButton v-if="errorKind === 'save' && errorStatus !== 409" text :disabled="busy" @click="save">Повторить</FxButton>
      <FxButton v-if="errorKind === 'save' && confirm" text :disabled="busy" @click="editDraft">Изменить</FxButton>
      <FxButton v-if="errorKind === 'preview'" text :disabled="busy" @click="review">Повторить</FxButton>
      <FxButton v-if="errorKind === 'test'" text :disabled="busy || testPending" @click="testDelivery">Повторить</FxButton>
      <FxButton v-if="errorKind === 'load' || errorStatus === 409" text :disabled="busy" @click="load">Обновить</FxButton>
    </p>
    <p v-if="message" class="channel-matrix__status" role="status">{{ message }}</p>
    <div v-if="version" class="channel-matrix__content">
      <div class="channel-matrix__modes" role="group" aria-label="Режим настроек">
        <FxButton :aria-pressed="!advanced" @click="advanced = false">Простой</FxButton>
        <FxButton :aria-pressed="advanced" @click="advanced = true">Расширенный</FxButton>
        <span v-if="draftCount > 0 && !confirm" class="channel-matrix__draft-badge" role="status">Несохранённых изменений: {{ draftCount }}</span>
      </div>

      <label v-if="!isMobile">
        Категория
        <select :value="selected" :disabled="busy || confirm" @change="selectCategory(($event.target as HTMLSelectElement).value)">
          <option v-for="category in categories" :key="category" :value="category">{{ category }}</option>
        </select>
      </label>

      <div v-if="isMobile" class="channel-matrix__accordion" role="list" aria-label="Группы событий">
        <div
          v-for="category in categories"
          :key="category"
          class="channel-matrix__group"
          role="listitem"
          :data-category="category"
        >
          <button
            type="button"
            class="channel-matrix__group-header"
            :aria-expanded="expandedGroups.has(category)"
            @click="toggleGroup(category)"
          >
            <span class="channel-matrix__group-title">
              <strong>{{ category }}</strong>
              <small v-if="categoryNames[category]">{{ categoryNames[category] }}</small>
            </span>
            <span class="channel-matrix__group-summary">{{ activeChannelsSummary(category) }}</span>
          </button>
          <div v-if="expandedGroups.has(category)" class="channel-matrix__group-body">
            <div v-for="channel in channels" :key="channel.key" class="channel-matrix__group-row" :data-dirty="isCellDirty(category, channel.key) ? 'true' : undefined">
              <div class="channel-matrix__group-channel">
                <span>{{ channel.name }}</span>
                <select
                  :aria-label="`${category}: ${channel.name}`"
                  :value="mode(category, channel.key)"
                  :disabled="busy || !available(category, channel.key) || mandatory(category) || confirm"
                  @change="choose(category, channel.key, ($event.target as HTMLSelectElement).value as Mode)"
                >
                  <option v-for="(name, value) in modes" :key="value" :value="value">{{ name }}</option>
                </select>
              </div>
              <small v-if="previews[category + ':' + channel.key]">
                {{ reasonNames[previews[category + ':' + channel.key]!.reason] }} · {{ sourceNames[previews[category + ':' + channel.key]!.source] }}
                <template v-if="previews[category + ':' + channel.key]!.mode === 'deferred' && previews[category + ':' + channel.key]!.nextAt">
                  · {{ formatDeferred(previews[category + ':' + channel.key]!.nextAt, zone) }}
                </template>
              </small>
              <small v-else-if="previewErrors[category + ':' + channel.key]">{{ previewErrors[category + ':' + channel.key] }}</small>
              <small v-else>Загрузка…</small>
            </div>
            <div v-if="!confirm" class="channel-matrix__group-actions">
              <FxButton size="small" :disabled="busy || !!quietValidationError" @click="review">Предпросмотр и сохранить</FxButton>
            </div>
          </div>
        </div>
      </div>

      <div v-else class="channel-matrix__table">
        <table>
          <thead><tr><th>Категория</th><th>Канал</th><th>Частота</th><th>Решение</th></tr></thead>
          <tbody>
            <template v-for="category in (advanced ? categories : [selected])" :key="category">
              <tr v-for="channel in channels" :key="channel.key" :data-dirty="isCellDirty(category, channel.key) ? 'true' : undefined">
                <td>
                  {{ category }}
                  <small v-if="categoryNames[category]">{{ categoryNames[category] }}</small>
                </td>
                <td>{{ channel.name }}</td>
                <td>
                  <select
                    :aria-label="`${category}: ${channel.name}`"
                    :value="mode(category, channel.key)"
                    :disabled="busy || !available(category, channel.key) || mandatory(category) || confirm"
                    @change="choose(category, channel.key, ($event.target as HTMLSelectElement).value as Mode)"
                  >
                    <option v-for="(name, value) in modes" :key="value" :value="value">{{ name }}</option>
                  </select>
                </td>
                <td v-if="previews[category + ':' + channel.key]">
                  {{ reasonNames[previews[category + ':' + channel.key]!.reason] }}
                  <small>
                    {{ sourceNames[previews[category + ':' + channel.key]!.source] }}
                    <br v-if="previews[category + ':' + channel.key]!.nextAt">
                    {{ previews[category + ':' + channel.key]!.mode === 'deferred' ? formatDeferred(previews[category + ':' + channel.key]!.nextAt, zone) : '' }}
                  </small>
                </td>
                <td v-else-if="previewErrors[category + ':' + channel.key]">
                  <small>{{ previewErrors[category + ':' + channel.key] }}</small>
                </td>
                <td v-else>Загрузка…</td>
              </tr>
            </template>
          </tbody>
        </table>
      </div>

      <fieldset :disabled="mandatory(selected) || busy || confirm">
        <legend>Тихие часы для {{ selected }}</legend>
        <label><input v-model="quietEnabled" type="checkbox"> Включить</label>
        <template v-if="quietEnabled">
          <label>С <input v-model="start" type="time" :aria-invalid="!!quietValidationError"></label>
          <label>До <input v-model="end" type="time" :aria-invalid="!!quietValidationError"></label>
          <label>Часовой пояс <input v-model="zone" type="text" placeholder="Europe/Moscow" :aria-invalid="!!quietValidationError"></label>
        </template>
        <p class="channel-matrix__quiet-hint" :class="{ 'channel-matrix__quiet-hint--error': !!quietValidationError }">
          {{ quietSummary }}
        </p>
        <p class="channel-matrix__quiet-exceptions">
          Исключения: обязательные уведомления (безопасность, подтверждения, отзыв роли) доставляются сразу и не откладываются тихими часами.
        </p>
      </fieldset>

      <div v-if="confirm" class="channel-matrix__confirm" role="region" aria-label="Подтвердить изменения">
        <h3>Изменения настроек</h3>
        <p v-if="pendingReset" class="channel-matrix__reset-note">
          Сброс к значениям по умолчанию затронет перечисленные параметры. Изменения не применятся до подтверждения.
        </p>
        <ul>
          <li v-for="change in changes" :key="change.category + change.channel">{{ change.category }} · {{ change.channel }} · {{ modes[change.mode] }}<strong v-if="change.quiet_hours_json === null"> · Сбросить тихие часы</strong><span v-else-if="change.quiet_hours_json"> · Тихие часы {{ hhmm(change.quiet_hours_json.start_minute) }}–{{ hhmm(change.quiet_hours_json.end_minute) }} ({{ change.quiet_hours_json.timezone }})</span></li>
        </ul>
        <div class="channel-matrix__actions">
          <FxButton :disabled="busy || saving" @click="save">Подтвердить</FxButton>
          <FxButton v-if="errorKind === 'save'" text :disabled="busy" @click="editDraft">Изменить</FxButton>
          <FxButton text :disabled="busy" @click="cancel">Отмена</FxButton>
        </div>
      </div>
      <div v-else class="channel-matrix__actions">
        <FxButton :disabled="busy || !!quietValidationError" @click="review">Предпросмотр и сохранить</FxButton>
        <FxButton text :disabled="busy" @click="reset">Сбросить настройки</FxButton>
      </div>

      <div class="channel-matrix__test">
        <FxButton :disabled="busy || !available(selected, 'in_app') || testPending" @click="testDelivery">Тестовая доставка</FxButton>
        <FxButton v-if="testPending && error" text :disabled="polling" @click="poll">Проверить статус</FxButton>
        <p v-if="testState" role="status">{{ testStateNames[testState] || testState }}</p>
      </div>
    </div>
  </section>
</template>

<style scoped lang="scss">
.channel-matrix { padding: 20px; color: var(--color-text); overflow: auto; height: 100%; }
.channel-matrix__header { display: flex; gap: 12px; align-items: center; flex-wrap: wrap; }
.channel-matrix__content { display: grid; gap: 16px; }
.channel-matrix__modes { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.channel-matrix__draft-badge { font-size: var(--text-sm); color: var(--color-accent, #2563eb); }
.channel-matrix__alert {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  padding: 10px 12px;
  border-radius: var(--radius-md);
  background: var(--color-bg-subtle);
  color: var(--color-danger, #c62828);
}
.channel-matrix__status { color: var(--color-success, #15803d); }
.channel-matrix__table { overflow-x: auto; }
.channel-matrix__table tr[data-dirty='true'] { background: var(--color-bg-subtle); }
.channel-matrix__accordion { display: grid; gap: 8px; }
.channel-matrix__group { border: 1px solid var(--color-border); border-radius: var(--radius-md); overflow: hidden; }
.channel-matrix__group-header {
  @include fx-focus-ring;
  width: 100%;
  display: grid;
  gap: 4px;
  text-align: left;
  padding: 10px 12px;
  border: 0;
  background: var(--color-bg-elevated, var(--color-bg-page));
  color: var(--color-text);
  cursor: pointer;
}
.channel-matrix__group-title { display: flex; align-items: baseline; flex-wrap: wrap; gap: 6px; }
.channel-matrix__group-summary { font-size: var(--text-sm); color: var(--color-text-muted); }
.channel-matrix__group-body { display: grid; gap: 10px; padding: 12px; border-top: 1px solid var(--color-border); }
.channel-matrix__group-row { display: grid; gap: 4px; padding-bottom: 8px; border-bottom: 1px solid var(--color-border); }
.channel-matrix__group-row[data-dirty='true'] { background: var(--color-bg-subtle); padding: 6px; border-radius: var(--radius-sm, 4px); }
.channel-matrix__group-channel { display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; }
.channel-matrix__group-actions { display: flex; justify-content: flex-end; }
table { border-collapse: collapse; width: 100%; font-size: var(--text-sm); }
th, td { padding: 9px; text-align: left; vertical-align: top; border-bottom: 1px solid var(--color-border); }
small { display: block; color: var(--color-text-muted); }
select, input:not([type='checkbox']) { @include fx-focus-ring; min-height: 34px; background: var(--color-bg-page); color: var(--color-text); border: 1px solid var(--color-border); border-radius: var(--radius-md); padding: 3px 6px; }
fieldset { display: flex; flex-wrap: wrap; gap: 12px; border: 1px solid var(--color-border); border-radius: var(--radius-md); padding: 12px; }
.channel-matrix__quiet-hint,
.channel-matrix__quiet-exceptions,
.channel-matrix__reset-note { width: 100%; margin: 0; font-size: var(--text-sm); color: var(--color-text-muted); }
.channel-matrix__quiet-hint--error { color: var(--color-danger, #c62828); }
.channel-matrix__confirm { padding: 12px; border: 1px solid var(--color-border); border-radius: var(--radius-md); background: var(--color-bg-subtle); }
.channel-matrix__confirm ul { margin: 8px 0 12px; padding-left: 20px; }
label, .channel-matrix__actions, .channel-matrix__test { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
</style>
