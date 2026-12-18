<script setup lang="ts">
import { computed, onMounted, onScopeDispose, reactive, ref } from 'vue'
import { getRuntimeConfigSnapshot } from '~/core/api/clientSingleton'
import { useSessionStore } from '~/stores/session.store'

type Mode = 'instant' | 'hourly' | 'daily' | 'off'
type Quiet = { timezone: string; start_minute: number; end_minute: number }
type Preference = { category: string; digest_mode: Mode; channel_modes: Record<string, Mode>; quiet_hours_json: Quiet | null }
type Change = { category: string; channel: string; mode: Mode; quiet_hours_json?: Quiet | null }
type Preview = { mode: string; reason: string; nextAt: string | null; source: string }
const emit = defineEmits<{ close: [] }>()
const session = useSessionStore()
const config = getRuntimeConfigSnapshot()
const abort = new AbortController()
const scope = session.contextHeaders
const signal = AbortSignal.any([abort.signal, scope.signal])
const items = ref<Preference[]>([])
const version = ref('')
const busy = ref(false)
const error = ref('')
const message = ref('')
const advanced = ref(false)
const confirm = ref(false)
const changes = ref<Change[]>([])
const previews = reactive<Record<string, Preview>>({})
const defaultZone = Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC'
const zone = ref(defaultZone)
const quietDrafts = new Map<string, Quiet | null>()
const quietEnabled = ref(false)
const start = ref('22:00')
const end = ref('07:00')
const selected = ref('tasks')
const operation = ref('')
const testState = ref('')
const testPending = computed(() => ['queued', 'deferred', 'uncertain', 'transferred'].includes(testState.value))
const polling = ref(false)
const categories = computed(() => [...new Set(['tasks', 'task.assigned', 'task.review', 'security', ...items.value.map(item => item.category).filter(category => !category.startsWith('sub_'))])])
const channels = [{ key: 'in_app', name: 'В системе' }, { key: 'email', name: 'Электронная почта' }, { key: 'push', name: 'Push' }, { key: 'sms', name: 'SMS' }]
const modes: Record<Mode, string> = { instant: 'Сразу', hourly: 'Раз в час', daily: 'Раз в день', off: 'Выключено' }
const reasonNames: Record<string, string> = { mandatory: 'Обязательное уведомление', channel_unavailable: 'Канал недоступен', entity_muted: 'Объект заглушён', channel_disabled: 'Канал выключен', quiet_hours: 'Тихие часы', digest: 'Ожидает дайджеста', digest_due: 'Дайджест готов', enabled: 'Канал включён' }
const sourceNames: Record<string, string> = { channel: 'Канал', category: 'Категория', default: 'По умолчанию', mandatory: 'Обязательное', availability: 'Доступность', entity: 'Объект' }
let testCommand: { category: string; key: string } | undefined
let commandKey: string | undefined
let timer: ReturnType<typeof setTimeout> | undefined
const endpoint = '/api/v1/notifications/preferences'
function mandatory(category: string) { return ['requires_ack', 'security', 'role_revoke', 'hitl', 'webhook_subscription_paused'].includes(category) }
function preference(category: string) { return items.value.find(item => item.category === category) }
function savedMode(category: string, channel: string): Mode {
  const saved = preference(category)
  return saved?.channel_modes[channel] ?? saved?.digest_mode ?? 'instant'
}
function mode(category: string, channel: string): Mode {
  return changes.value.find(change => change.category === category && change.channel === channel)?.mode ?? savedMode(category, channel)
}
function minute(value: string) { const [hours, minutes] = value.split(':').map(Number); return (hours ?? 0) * 60 + (minutes ?? 0) }
function hhmm(value: number) { return `${String(Math.floor(value / 60)).padStart(2, '0')}:${String(value % 60).padStart(2, '0')}` }
function quiet(): Quiet | null { return quietEnabled.value ? { timezone: zone.value, start_minute: minute(start.value), end_minute: minute(end.value) } : null }
function loadQuiet() {
  const value = quietDrafts.has(selected.value) ? quietDrafts.get(selected.value) : preference(selected.value)?.quiet_hours_json
  quietEnabled.value = !!value
  zone.value = value?.timezone ?? defaultZone
  start.value = value ? hhmm(value.start_minute) : '22:00'
  end.value = value ? hhmm(value.end_minute) : '07:00'
}
function rememberQuiet() {
  const category = selected.value
  const saved = preference(category)?.quiet_hours_json
  const next = quiet()
  if (next?.timezone === saved?.timezone && next?.start_minute === saved?.start_minute && next?.end_minute === saved?.end_minute)
    quietDrafts.delete(category)
  else if (!mandatory(category) && available(category, 'in_app')) quietDrafts.set(category, next)
}
function selectCategory(category: string) {
  rememberQuiet()
  selected.value = category
  loadQuiet()
}
async function request(path: string, method: 'GET' | 'POST' | 'PUT', body?: unknown, key?: string) {
  const { companyId, activeRoleId, contextEpoch } = scope
  if (config.apiMode !== 'live' || !companyId || !activeRoleId) throw new Error('403')
  const assertCurrent = () => {
    signal.throwIfAborted()
    if (session.contextEpoch !== contextEpoch || session.activeCompanyId !== companyId || session.activeRoleId !== activeRoleId)
      throw new Error('Рабочая область изменилась')
  }
  const send = async (refresh: boolean) => {
    assertCurrent()
    const assertion = await session.ensureAssertion(refresh)
    assertCurrent()
    if (!assertion) throw new Error('401')
    const headers = new Headers({ Accept: 'application/json', Authorization: 'Bearer ' + assertion, 'FlexCrm-Company-Id': companyId, 'FlexCrm-Active-Role': activeRoleId, 'FlexCrm-UI-Version': config.uiVersion })
    if (method !== 'GET') {
      headers.set('Content-Type', 'application/json')
      const token = document.cookie.split('; ').find(value => value.startsWith('XSRF-TOKEN='))
      if (token) headers.set('X-XSRF-TOKEN', decodeURIComponent(token.slice(11)))
    }
    if (key) headers.set('Idempotency-Key', key)
    if (method === 'PUT') headers.set('If-Match', version.value)
    return fetch(config.apiBaseUrl.replace(/\/+$/, '') + path, { method, headers, signal, cache: 'no-store', credentials: 'include', redirect: 'error', ...(body === undefined ? {} : { body: JSON.stringify(body) }) })
  }
  let response = await send(false)
  if (response.status === 401) response = await send(true)
  assertCurrent()
  if (!response.ok) throw new Error(String(response.status))
  const payload = await response.json()
  assertCurrent()
  return { body: payload, etag: response.headers.get('ETag') || '' }
}
async function preview(category: string, channel: string, proposed: Change[] = []) {
  const result = await request(endpoint + '/preview', 'POST', { category, channel, tzid: zone.value, at: new Date().toISOString(), ...(proposed.length ? { preset: proposed } : {}) })
  previews[category + ':' + channel] = result.body as Preview
}
async function refreshPreviews() {
  await Promise.all(categories.value.flatMap(category => channels.map(channel => preview(category, channel.key))))
}
function applyMatrix(result: { body: { items: Preference[]; matrixVersion?: unknown }; etag: string }) {
  const value = 'matrixVersion' in result.body ? result.body.matrixVersion : result.etag
  if (typeof value !== 'string' || !/^"notification-policy-v3-[0-9a-f]{64}"$/.test(value)) {
    version.value = ''
    throw new Error('missing_version')
  }
  version.value = value
  items.value = result.body.items
  changes.value = []
  quietDrafts.clear()
  commandKey = undefined
  confirm.value = false
  loadQuiet()
}
async function load() {
  busy.value = true; error.value = ''
  try {
    const result = await request(endpoint, 'GET')
    applyMatrix(result)
    await refreshPreviews()
  } catch (reason) { if (!signal.aborted) error.value = String(reason).includes('403') ? 'Настройки недоступны для вашей роли.' : 'Не удалось загрузить настройки.' }
  finally { busy.value = false }
}
function available(category: string, channel: string) { const value = previews[category + ':' + channel]; return !!value && value.reason !== 'channel_unavailable' }
function choose(category: string, channel: string, value: Mode) {
  changes.value = changes.value.filter(change => change.category !== category || change.channel !== channel)
  if (value !== savedMode(category, channel)) changes.value.push({ category, channel, mode: value })
  commandKey = undefined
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
  const proposed: Change[] = []
  quietDrafts.clear()
  for (const category of categories.value) {
    if (mandatory(category)) continue
    for (const { key } of channels) {
      if (available(category, key) && savedMode(category, key) !== 'instant')
        proposed.push({ category, channel: key, mode: 'instant' })
    }
    if (available(category, 'in_app') && preference(category)?.quiet_hours_json) quietDrafts.set(category, null)
  }
  changes.value = withQuiet(proposed)
  loadQuiet()
  commandKey = undefined
  confirm.value = changes.value.length > 0
}
async function review() {
  rememberQuiet()
  const proposed = withQuiet(changes.value.map(change => ({ ...change })))
  if (!proposed.length) return
  busy.value = true
  try {
    await Promise.all(proposed.map(change => preview(change.category, change.channel, proposed)))
    changes.value = proposed
    confirm.value = true
  } catch { error.value = 'Не удалось получить прогноз.' }
  finally { busy.value = false }
}
async function save() {
  busy.value = true; error.value = ''
  commandKey ??= crypto.randomUUID()
  try {
    const result = await request(endpoint, 'PUT', { changes: changes.value, expectedVersion: version.value }, commandKey)
    applyMatrix(result)
    message.value = 'Настройки сохранены.'
    await refreshPreviews()
  } catch (reason) { error.value = String(reason).includes('409') ? 'Настройки изменились в другой вкладке. Обновите матрицу.' : 'Не удалось сохранить настройки.' }
  finally { busy.value = false }
}
function cancel() { quietDrafts.clear(); changes.value = []; confirm.value = false; commandKey = undefined; loadQuiet(); void refreshPreviews().catch(() => { error.value = 'Не удалось обновить прогноз.' }) }
async function testDelivery() {
  if (busy.value || testPending.value) return
  busy.value = true; error.value = ''
  testCommand ??= { category: selected.value, key: crypto.randomUUID() }
  try {
    const result = await request(endpoint + '/test', 'POST', { category: testCommand.category, channel: 'in_app', fixtureId: 'test-notice' }, testCommand.key)
    operation.value = result.body.operationId
    testState.value = result.body.state
    testCommand = undefined
    void poll()
  } catch { if (!signal.aborted) error.value = 'Не удалось начать тестовую доставку.' }
  finally { busy.value = false }
}
async function poll() {
  if (!operation.value || polling.value || !testPending.value) return
  if (timer) clearTimeout(timer)
  timer = undefined
  polling.value = true
  error.value = ''
  try {
    const result = await request(endpoint + '/tests/' + encodeURIComponent(operation.value), 'GET')
    testState.value = result.body.state
    if (testPending.value) timer = setTimeout(() => void poll(), 1500)
  } catch { if (!signal.aborted) error.value = 'Не удалось проверить статус доставки.' }
  finally { polling.value = false }
}
onMounted(() => void load())
onScopeDispose(() => { abort.abort(); if (timer) clearTimeout(timer) })
</script>

<template>
  <section class="channel-matrix" aria-label="Настройки уведомлений" :aria-busy="busy">
    <header class="channel-matrix__header"><FxButton text @click="emit('close')">Назад к уведомлениям</FxButton><h2>Настройки уведомлений</h2></header>
    <p>Настройки действуют во всех рабочих пространствах аккаунта. Доступность канала определяется текущей компанией и ролью.</p>
    <p v-if="error" role="alert">{{ error }} <FxButton text @click="load">Обновить</FxButton></p>
    <p v-if="message" role="status">{{ message }}</p>
    <div v-if="version" class="channel-matrix__content">
      <div role="group" aria-label="Режим настроек">
        <FxButton :aria-pressed="!advanced" @click="advanced = false">Простой</FxButton>
        <FxButton :aria-pressed="advanced" @click="advanced = true">Расширенный</FxButton>
      </div>
      <label>Категория<select :value="selected" :disabled="busy || confirm" @change="selectCategory(($event.target as HTMLSelectElement).value)"><option v-for="category in categories" :key="category">{{ category }}</option></select></label>
      <div class="channel-matrix__table">
        <table><thead><tr><th>Категория</th><th>Канал</th><th>Частота</th><th>Решение</th></tr></thead><tbody>
          <template v-for="category in (advanced ? categories : [selected])" :key="category">
            <tr v-for="channel in channels" :key="channel.key">
              <td>{{ category }}</td><td>{{ channel.name }}</td>
              <td><select :aria-label="`${category}: ${channel.name}`" :value="mode(category, channel.key)" :disabled="busy || !available(category, channel.key) || mandatory(category) || confirm" @change="choose(category, channel.key, ($event.target as HTMLSelectElement).value as Mode)"><option v-for="(name, value) in modes" :key="value" :value="value">{{ name }}</option></select></td>
              <td v-if="previews[category + ':' + channel.key]">{{ reasonNames[previews[category + ':' + channel.key]!.reason] }}<small>{{ sourceNames[previews[category + ':' + channel.key]!.source] }}<br v-if="previews[category + ':' + channel.key]!.nextAt">{{ previews[category + ':' + channel.key]!.mode === 'deferred' ? new Date(previews[category + ':' + channel.key]!.nextAt!).toLocaleString('ru-RU', { timeZone: zone }) : '' }}</small></td>
              <td v-else>Загрузка…</td>
            </tr>
          </template>
        </tbody></table>
      </div>
      <fieldset :disabled="mandatory(selected) || busy || confirm"><legend>Тихие часы для {{ selected }}</legend>
        <label><input v-model="quietEnabled" type="checkbox"> Включить</label>
        <template v-if="quietEnabled"><label>С <input v-model="start" type="time"></label><label>До <input v-model="end" type="time"></label><label>Часовой пояс <input v-model="zone" type="text"></label></template>
      </fieldset>
      <div v-if="confirm" role="region" aria-label="Подтвердить изменения"><h3>Изменения настроек</h3><ul>
        <li v-for="change in changes" :key="change.category + change.channel">
          {{ change.category }} · {{ change.channel }} · {{ modes[change.mode] }}
          <strong v-if="change.quiet_hours_json === null"> · Сбросить тихие часы</strong>
          <span v-else-if="change.quiet_hours_json"> · Тихие часы {{ hhmm(change.quiet_hours_json.start_minute) }}–{{ hhmm(change.quiet_hours_json.end_minute) }} ({{ change.quiet_hours_json.timezone }})</span>
        </li>
      </ul><FxButton :disabled="busy" @click="save">Подтвердить</FxButton> <FxButton text @click="cancel">Отмена</FxButton></div>
      <div v-else class="channel-matrix__actions"><FxButton :disabled="busy" @click="review">Предпросмотр и сохранить</FxButton><FxButton text :disabled="busy" @click="reset">Сбросить настройки</FxButton></div>
      <div><FxButton :disabled="busy || !available(selected, 'in_app') || testPending" @click="testDelivery">Тестовая доставка</FxButton><FxButton v-if="testPending && error" text :disabled="polling" @click="poll">Проверить статус</FxButton><p v-if="testState" role="status">{{ ({queued:'В очереди',deferred:'Отложено',transferred:'Передано',delivered:'Доставлено (тест)',uncertain:'Проверяем результат',read:'Прочитано'} as Record<string,string>)[testState] || testState }}</p></div>
    </div>
  </section>
</template>

<style scoped lang="scss">
.channel-matrix { padding: 20px; color: var(--color-text); overflow: auto; height: 100%; }
.channel-matrix__header { display: flex; gap: 12px; align-items: center; flex-wrap: wrap; }
.channel-matrix__content { display: grid; gap: 16px; }
.channel-matrix__table { overflow-x: auto; }
table { border-collapse: collapse; width: 100%; font-size: var(--text-sm); }
th, td { padding: 9px; text-align: left; vertical-align: top; border-bottom: 1px solid var(--color-border); }
small { display: block; color: var(--color-text-muted); }
select, input:not([type='checkbox']) { @include fx-focus-ring; min-height: 34px; background: var(--color-bg-page); color: var(--color-text); border: 1px solid var(--color-border); border-radius: var(--radius-md); padding: 3px 6px; }
fieldset { display: flex; flex-wrap: wrap; gap: 12px; border: 1px solid var(--color-border); border-radius: var(--radius-md); }
label, .channel-matrix__actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
</style>
