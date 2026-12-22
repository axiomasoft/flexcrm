<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { FxEmpty, FxFormItem, FxSelect, FxTable, FxTag, FxTextField } from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { getApiClient } from '~/core/api/clientSingleton'
import { unavailable, type CellCall, type CellResult } from '~/core/api/cellTransport'
import { ApiError } from '~/core/contracts/problem.contracts'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

type Option = { value: string; label: string }
type Forecast = CellResult<'access.assignments.preview'>
type PermissionsMap = CellResult<'access.effective_permissions'>['permissions']
type RetryKind = 'init' | 'inspect' | 'preview' | 'people' | 'departments'

const emit = defineEmits<{ changed: []; revoked: [] }>()
const session = useSessionStore()
const shell = useShellStore()
const scopeKey = computed(() => JSON.stringify(session.queryScope))
const call: CellCall = (operation, input, headers, signal) => {
  const request = getApiClient().call
  if (!request) throw unavailable()
  return request(operation, input, headers, signal)
}

const inspector = ref<HTMLElement>()
const visible = ref(false)
const busy = ref(false)
const denied = ref(false)
const error = ref('')
const notice = ref('')
const people = ref<Option[]>([])
const roles = ref<Option[]>([])
const departments = ref<Option[]>([])
const peopleNext = ref<string | null>(null)
const departmentNext = ref<string | null>(null)
const departmentError = ref(false)
const showDepartments = ref(false)
const user = ref<string | null>(null)
const role = ref<string | null>(null)
const object = ref<string | null>(null)
const field = ref('name')
const action = ref('org.department.view')
const decision = ref<CellResult<'access.explain'>>()
const preview = ref<Forecast>()
const manage = ref(false)
const diagnose = ref(false)
const effectivePermissions = ref<PermissionsMap>({})
const matrixSearch = ref('')
const matrixDomain = ref<string | null>(null)
const lastFailed = ref<{ kind: RetryKind; change?: Forecast['change'] } | null>(null)

const actions = [
  { value: 'org.department.view', label: 'Просмотреть отдел' },
  { value: 'org.department.edit', label: 'Изменить отдел' },
  { value: 'org.member.view', label: 'Посмотреть карточку сотрудника' },
]
const origins: Record<string, string> = {
  manual: 'Назначено вручную',
  system_bootstrap: 'Системная роль',
  provisioning: 'При подключении',
  sso_sync: 'Синхронизация',
  delegation: 'Делегирование',
}
const scopes: Record<string, string> = {
  own: 'Свои записи',
  department: 'Отдел',
  department_tree: 'Отдел и подотделы',
  company: 'Компания',
}
const denyReasons: Record<string, string> = {
  tariff_feature_disabled: 'Функция отключена в текущем тарифе.',
  active_role_mismatch: 'Выбранная рабочая роль не совпадает с активной ролью сеанса.',
  rbac_denied: 'У выбранной роли нет разрешения на это действие.',
  fls_denied: 'Роль не открывает это поле.',
  acl_denied: 'Нет персонального или группового доступа к этому объекту.',
  rls_denied: 'Запись скрыта границей компании или области данных.',
}
const stageLabels: Record<string, string> = {
  Tariff: 'Тариф',
  ActiveRole: 'Активная роль',
  RBAC: 'Права роли (RBAC)',
  FLS: 'Доступ к полю (FLS)',
  ACL: 'Доступ к объекту (ACL)',
  RLS: 'Граница компании (RLS)',
}
const stageStatusLabels: Record<string, string> = {
  passed: 'Пройдено',
  denied: 'Отказ',
  skipped: 'Пропущено',
}
const domainLabels: Record<string, string> = {
  org: 'Компания и отделы',
  access: 'Права и роли',
  tasks: 'Задачи',
  projects: 'Проекты',
  crm: 'CRM',
  files: 'Файлы',
  drive: 'Диск',
  messenger: 'Мессенджер',
  feed: 'Лента',
  notifications: 'Уведомления',
  calendar: 'Календарь',
  audit: 'Аудит',
}

const subject = computed(() => people.value.find((item) => item.value === user.value)?.label)
const selectedRole = computed(() => roles.value.find((item) => item.value === role.value)?.label)
const person = computed(() => action.value === 'org.member.view')
const complete = computed(() => !!subject.value && !!selectedRole.value)
const grantedByLabel = computed(() => {
  const id = decision.value?.granted_by_principal_id
  if (!id) return ''
  return people.value.find((item) => item.value === id)?.label || id
})

const fieldModes: Record<string, string> = {
  hidden: 'поля скрыты',
  masked: 'поля частично скрыты',
  read_only: 'доступно только чтение',
  read_write: 'доступны чтение и запись',
}
function describeFields(policy: Record<string, unknown>) {
  const { default_mode, ...rules } = policy
  const fallback = typeof default_mode === 'string' ? fieldModes[default_mode] : undefined
  return [
    `По умолчанию ${fallback ?? fieldModes.hidden}`,
    ...Object.entries(rules).map(([name, rule]) =>
      `${name}: ${typeof rule === 'string' ? rule : JSON.stringify(rule)}`),
  ].join('. ')
}

const permissionRows = computed(() =>
  Object.entries(effectivePermissions.value)
    .map(([key, meta]) => {
      const domain = key.split('.')[0] || 'other'
      const supported = actions.find((item) => item.value === key)
      const canExplain = diagnose.value && (showDepartments.value || key === 'org.member.view')
      return {
        key,
        domain,
        domainLabel: domainLabels[domain] || domain,
        scope: meta.data_scope,
        scopeLabel: scopes[meta.data_scope] || meta.data_scope || 'В области роли',
        fieldPolicyText: describeFields(meta.field_policy),
        explainLabel: canExplain && supported ? 'Проверить право «' + supported.label + '»' : undefined,
      }
    })
    .sort((a, b) => a.domainLabel.localeCompare(b.domainLabel, 'ru') || a.key.localeCompare(b.key)),
)
const domainOptions = computed(() => {
  const seen = new Map<string, string>()
  for (const row of permissionRows.value) {
    if (!seen.has(row.domain)) seen.set(row.domain, row.domainLabel)
  }
  return [...seen.entries()].map(([value, label]) => ({ value, label }))
})
const filteredPermissions = computed(() => {
  const term = matrixSearch.value.trim().toLowerCase()
  const domain = matrixDomain.value
  return permissionRows.value.filter((row) => {
    if (domain && row.domain !== domain) return false
    if (term) {
      return (
        row.key.toLowerCase().includes(term) ||
        row.domainLabel.toLowerCase().includes(term) ||
        row.scopeLabel.toLowerCase().includes(term)
      )
    }
    return true
  })
})
const groupedPermissions = computed(() => {
  const groups = new Map<string, { domain: string; label: string; items: typeof filteredPermissions.value }>()
  for (const row of filteredPermissions.value) {
    const group = groups.get(row.domain)
    if (group) group.items.push(row)
    else groups.set(row.domain, { domain: row.domain, label: row.domainLabel, items: [row] })
  }
  return [...groups.values()]
})

const listboxProps = { role: 'listbox' }
function optionProps(option: unknown, selected: string | null) {
  const active = typeof option === 'object' && option !== null && 'value' in option && option.value === selected
  return { role: 'option', 'aria-selected': active }
}
const command = ref('')
let focused: HTMLElement | null = null
let current: AbortController | undefined
const pending = ref(false)
const unknown = ref(false)

function clear() {
  current?.abort()
  busy.value = pending.value = unknown.value = false
  decision.value = preview.value = undefined
  error.value = notice.value = command.value = ''
  lastFailed.value = null
}

function resetAll() {
  clear()
  visible.value = false
  denied.value = false
  user.value = role.value = object.value = null
  action.value = 'org.department.view'
  field.value = 'name'
  people.value = roles.value = departments.value = []
  peopleNext.value = departmentNext.value = null
  showDepartments.value = departmentError.value = false
  diagnose.value = manage.value = false
  effectivePermissions.value = {}
  matrixSearch.value = ''
  matrixDomain.value = null
}

function failClosed(message: string) {
  current?.abort()
  busy.value = pending.value = unknown.value = false
  decision.value = preview.value = undefined
  people.value = roles.value = departments.value = []
  peopleNext.value = departmentNext.value = null
  showDepartments.value = departmentError.value = false
  diagnose.value = manage.value = false
  effectivePermissions.value = {}
  matrixSearch.value = ''
  matrixDomain.value = null
  user.value = role.value = object.value = null
  command.value = notice.value = ''
  lastFailed.value = null
  denied.value = true
  error.value = message
  emit('revoked')
}

function close() {
  if (pending.value) return
  resetAll()
}

function resetMatrixFilters() {
  matrixSearch.value = ''
  matrixDomain.value = null
}

function formatValidationError(reason: ApiError): string {
  const details = Object.values(reason.fieldErrors).flat().filter(Boolean)
  if (details.length) return details.join(' ')
  return reason.detail || 'Проверьте корректность выбранных параметров.'
}

function explainDeny(code: string | null | undefined): string {
  if (!code) return 'Для выбранного действия нет доступного основания.'
  return denyReasons[code] || 'Для выбранного действия нет доступного основания.'
}

watch([user, role, object, action, field], clear, { flush: 'sync' })
watch(person, (isPerson) => {
  object.value = null
  field.value = isPerson ? 'full_name' : 'name'
}, { flush: 'sync' })
watch(scopeKey, () => {
  focused = null
  resetAll()
}, { flush: 'sync' })
onBeforeUnmount(clear)

async function run<T>(
  work: (signal: AbortSignal, reqContext: typeof session.contextHeaders, isCurrent: () => boolean) => Promise<T>,
  options?: { confirm?: boolean; retry?: { kind: RetryKind; change?: Forecast['change'] } },
) {
  if (busy.value) return
  const confirm = options?.confirm ?? false
  const task = new AbortController()
  const reqContext = session.contextHeaders
  const expectedScope = scopeKey.value
  const isCurrent = () =>
    !task.signal.aborted && !reqContext.signal.aborted && scopeKey.value === expectedScope
  current = task
  busy.value = true
  pending.value = confirm
  error.value = ''
  lastFailed.value = null
  try {
    const result = await work(task.signal, reqContext, isCurrent)
    if (isCurrent()) return result
  } catch (reason) {
    if (!isCurrent()) return
    const code = reason instanceof ApiError ? reason.status : 0
    if (options?.retry?.change === 'revoke' && reason instanceof ApiError &&
      (code === 403 || code === 409) && reason.errorCode === 'lockout_prevented_last_company_owner') {
      unknown.value = false
      preview.value = decision.value = undefined
      command.value = ''
      error.value = 'Нельзя снять роль последнего владельца компании.'
      return
    }
    if (code === 401 || code === 403) {
      failClosed('Нет права на это действие.')
      return
    }
    unknown.value = pending.value && (!code || code >= 500 || (reason instanceof ApiError && reason.errorCode === 'command_in_progress'))
    if (!unknown.value && code !== 422) preview.value = undefined
    decision.value = undefined
    if (unknown.value) {
      error.value = 'Ответ не получен. Проверьте результат той же командой.'
    } else if (code === 404) {
      error.value = 'Запись недоступна.'
    } else if (code === 409 || code === 412) {
      error.value = 'Назначение изменилось. Проверьте роль и обновите прогноз.'
      if (options?.retry) lastFailed.value = options.retry
    } else if (code === 422 && reason instanceof ApiError) {
      error.value = formatValidationError(reason)
    } else {
      error.value = 'Не удалось проверить доступ. Попробуйте ещё раз.'
      if (options?.retry) lastFailed.value = options.retry
    }
  } finally {
    if (current === task) pending.value = busy.value = false
  }
}

async function loadPeople(
  signal: AbortSignal,
  reqContext: typeof session.contextHeaders,
  isCurrent: () => boolean,
) {
  const result = await call('org.users.index', { q: '', limit: 100, cursor: peopleNext.value ?? undefined }, reqContext, signal)
  if (!isCurrent()) return
  people.value.push(...result.data.flatMap((p) => p.id && p.full_name ? [{ value: p.id, label: p.full_name }] : []))
  peopleNext.value = result.meta.next_cursor
}

async function loadDepartments(
  signal: AbortSignal,
  reqContext: typeof session.contextHeaders,
  isCurrent: () => boolean,
) {
  departmentError.value = false
  try {
    const result = await call('org.departments.index', { q: '', limit: 100, cursor: departmentNext.value ?? undefined }, reqContext, signal)
    if (!isCurrent()) return
    departments.value.push(...result.data.flatMap((d) => d.id && d.name ? [{ value: d.id, label: d.name }] : []))
    departmentNext.value = result.meta.next_cursor
  } catch (reason) {
    if (!isCurrent()) return
    const code = reason instanceof ApiError ? reason.status : 0
    if (code === 401 || code === 403) {
      showDepartments.value = false
      departments.value = []
      departmentNext.value = null
      departmentError.value = false
      if (action.value !== 'org.member.view') {
        action.value = 'org.member.view'
        object.value = null
        field.value = 'full_name'
      }
      return
    }
    departmentError.value = true
  }
}

function initialize() {
  denied.value = false
  void run(async (signal, reqContext, isCurrent) => {
    const { permissions } = await call('access.effective_permissions', undefined, reqContext, signal)
    if (!isCurrent()) return
    effectivePermissions.value = permissions
    diagnose.value = !!permissions['access.audit.explain']
    manage.value = !!(permissions['access.assignments.manage'] || permissions['access.assignment.manage'])
    if (!diagnose.value && !manage.value) {
      failClosed('Нет права на проверку или управление доступом.')
      return
    }
    showDepartments.value = diagnose.value && !!permissions['org.department.view']
    const [records] = await Promise.all([
      call('access.roles.index', undefined, reqContext, signal),
      loadPeople(signal, reqContext, isCurrent),
    ])
    if (!isCurrent()) return
    roles.value = records.data.flatMap((r) => r.id && r.name && !r.is_archived ? [{ value: r.id, label: r.name }] : [])
    if (showDepartments.value) await loadDepartments(signal, reqContext, isCurrent)
    else action.value = 'org.member.view'
  }, { retry: { kind: 'init' } })
}

function open(event: MouseEvent) {
  focused = event.currentTarget as HTMLElement
  visible.value = true
  initialize()
}

async function inspect(
  signal: AbortSignal,
  reqContext: typeof session.contextHeaders,
  isCurrent: () => boolean,
) {
  if (!user.value || !role.value || !object.value) return
  decision.value = undefined
  const result = await call('access.explain', {
    subject_id: user.value,
    role_id: role.value,
    resource_id: object.value,
    resource_type: person.value ? 'org_user' : 'org_department',
    capability: action.value,
    field: field.value.trim() || undefined,
  }, reqContext, signal)
  if (!isCurrent()) return
  decision.value = result
}

function explainAction(key: string) {
  if (!diagnose.value || busy.value || unknown.value) return
  action.value = key
  inspector.value?.focus()
  if (complete.value && object.value) void run(inspect, { retry: { kind: 'inspect' } })
}

function forecast(change: Forecast['change']) {
  if (busy.value || unknown.value) return
  preview.value = undefined
  notice.value = ''
  void run(async (signal, reqContext, isCurrent) => {
    if (!user.value || !role.value) return
    const result = await call('access.assignments.preview', {
      userId: user.value,
      roleId: role.value,
      change,
      scope: 'company',
    }, { ...reqContext, idempotencyKey: crypto.randomUUID() }, signal)
    if (!isCurrent()) return
    preview.value = result
    command.value = crypto.randomUUID()
  }, { retry: { kind: 'preview', change } })
}

function retryLast() {
  const target = lastFailed.value
  if (!target || busy.value) return
  if (target.kind === 'init') initialize()
  else if (target.kind === 'inspect') void run(inspect, { retry: { kind: 'inspect' } })
  else if (target.kind === 'preview' && target.change) forecast(target.change)
  else if (target.kind === 'people') void run(loadPeople, { retry: { kind: 'people' } })
  else if (target.kind === 'departments') void run(loadDepartments, { retry: { kind: 'departments' } })
}

async function confirmChange() {
  const change = preview.value
  const userId = user.value
  const roleId = role.value
  if (busy.value || pending.value || !change || !roleId || !userId || !command.value) return
  const confirmed = await run(async (signal, reqContext, isCurrent) => {
    const headers = { ...reqContext, idempotencyKey: command.value, ifMatch: change.ifMatch }
    if (change.change === 'grant') {
      await call('access.assignments.store', { user_id: userId, role_id: roleId }, headers, signal)
    } else if (change.assignmentId) {
      await call('access.assignments.destroy', { assignment_id: change.assignmentId }, headers, signal)
    } else return
    if (!isCurrent()) return
    preview.value = decision.value = undefined
    unknown.value = pending.value = false
    command.value = ''
    notice.value = change.change === 'grant' ? 'Роль назначена.' : 'Роль отозвана.'
    emit('changed')
    return true
  }, { confirm: true, retry: { kind: 'preview', change: change.change } })
  if (confirmed && diagnose.value && object.value) await run(inspect, { retry: { kind: 'inspect' } })
}
</script>

<template>
  <div class="surface pad row">
    <FxIcon name="shield" />
    <strong>{{ shell.bootstrap?.context.company_name }}</strong>
    <FxButton type="primary" @click="open">Проверить доступ</FxButton>
  </div>
  <FxSheet :show="visible" title="Проверка доступа" :width="720" :busy="pending" @close="close" @after-leave="focused?.focus()">
    <p>{{ shell.bootstrap?.context.company_name }} · {{ shell.bootstrap?.context.active_role_name }}</p>
    <div v-if="!denied" ref="inspector" tabindex="-1" class="inspector">
      <FxFormItem label="Сотрудник">
        <FxSelect v-model:value="user" aria-label="Сотрудник" filterable :options="people"
          :virtual-scroll="false" :menu-props="listboxProps" :node-props="(option) => optionProps(option, user)"
          :disabled="busy || unknown" />
      </FxFormItem>
      <FxButton v-if="peopleNext" text :disabled="busy || unknown" @click="run(loadPeople, { retry: { kind: 'people' } })">Показать ещё сотрудников</FxButton>
      <FxFormItem label="Рабочая роль">
        <FxSelect v-model:value="role" aria-label="Рабочая роль" filterable :options="roles"
          :virtual-scroll="false" :menu-props="listboxProps" :node-props="(option) => optionProps(option, role)"
          :disabled="busy || unknown" />
      </FxFormItem>
      <template v-if="diagnose">
        <FxFormItem v-if="showDepartments" label="Действие">
          <FxSelect v-model:value="action" aria-label="Действие" :options="actions"
            :virtual-scroll="false" :menu-props="listboxProps" :node-props="(option) => optionProps(option, action)"
            :disabled="busy || unknown" />
        </FxFormItem>
        <FxFormItem label="Объект">
          <FxSelect v-model:value="object" aria-label="Объект" filterable :options="person ? people : departments"
            :virtual-scroll="false" :menu-props="listboxProps" :node-props="(option) => optionProps(option, object)"
            :disabled="busy || unknown" />
        </FxFormItem>
        <FxButton v-if="!person && (departmentNext || departmentError)" text :disabled="busy || unknown" @click="run(loadDepartments, { retry: { kind: 'departments' } })">
          {{ departmentError ? 'Повторить загрузку отделов' : 'Показать ещё отделы' }}
        </FxButton>
        <FxFormItem label="Поле">
          <FxTextField v-model:value="field" :input-props="{ 'aria-label': 'Поле' }" :disabled="busy || unknown" :maxlength="255" />
        </FxFormItem>
        <FxButton :disabled="!complete || !object || busy || unknown" @click="run(inspect, { retry: { kind: 'inspect' } })">Проверить право</FxButton>
      </template>
    </div>
    <FxAlert v-if="error" type="error" role="alert">
      <div class="row wrap">
        <span>{{ error }}</span>
        <FxButton v-if="lastFailed && !denied && !unknown" size="small" :disabled="busy" @click="retryLast">Повторить</FxButton>
      </div>
    </FxAlert>
    <p v-if="notice" role="status">{{ notice }}</p>
    <FxAlert v-if="decision" :type="decision.allowed ? 'success' : 'warning'" role="status">
      <strong>{{ decision.allowed ? 'Доступ разрешён' : 'Доступ закрыт' }}</strong>
      <p v-if="decision.allowed">
        {{ scopes[decision.scope ?? ''] || 'В области роли' }}. {{ origins[decision.origin ?? ''] }}
        <span v-if="grantedByLabel"> Выдал: {{ grantedByLabel }}.</span>
        <span v-if="decision.expires_at === null"> Без ограничения срока.</span>
        <span v-else-if="decision.expires_at"> До {{ new Date(decision.expires_at).toLocaleString('ru-RU') }}.</span>
      </p>
      <p v-else>{{ explainDeny(decision.deny_reason) }}</p>
      <ol v-if="decision.trace.length" class="trace-list" aria-label="Цепочка проверки доступа">
        <li v-for="step in decision.trace" :key="step.stage" class="trace-step">
          <span class="trace-stage">{{ stageLabels[step.stage] || step.stage }}</span>
          <FxTag size="small" round :type="step.status === 'passed' ? 'success' : step.status === 'denied' ? 'error' : 'default'">
            {{ stageStatusLabels[step.status] || step.status }}
          </FxTag>
          <span v-if="step.deny_reason" class="trace-reason">{{ explainDeny(step.deny_reason) }}</span>
        </li>
      </ol>
    </FxAlert>
    <div v-if="!denied && manage && !preview" class="row">
      <FxButton :disabled="!complete || busy || unknown" @click="forecast('grant')">Проверить выдачу</FxButton>
      <FxButton :disabled="!complete || busy || unknown" @click="forecast('revoke')">Проверить отзыв</FxButton>
    </div>
    <section v-if="!denied && preview" class="stack" aria-label="Сравнение изменений">
      <h3>{{ preview.change === 'grant' ? 'Выдача роли' : 'Отзыв роли' }}</h3>
      <p>{{ subject }} · {{ selectedRole }} · {{ shell.bootstrap?.context.company_name }}</p>
      <div class="diff-grid">
        <div class="diff-card">
          <strong>Было</strong>
          <p v-if="preview.change === 'grant'">
            {{ preview.remaining?.includes('assignment') ? 'Есть ещё одно назначение этой роли.' : 'Роль не назначена в компании.' }}
          </p>
          <p v-else>Роль назначена в компании.</p>
        </div>
        <div class="diff-card">
          <strong>Станет</strong>
          <p v-if="preview.change === 'grant'">Сотрудник сможет выбрать эту роль в компании.</p>
          <p v-else>
            {{ preview.remaining?.includes('assignment')
              ? 'Текущее назначение прекратится, но другое назначение этой роли сохранится.'
              : 'Назначение на компанию прекратится. Сеансы с этим назначением закроются.' }}
          </p>
        </div>
      </div>
      <p v-if="preview.remaining?.includes('assignment')">Есть ещё одно назначение этой роли.</p>
      <p v-if="preview.remaining?.includes('share')">Доступ по приглашению сохранится. Право на объект проверяется отдельно.</p>
      <div class="row">
        <FxButton :disabled="busy || unknown" @click="preview = undefined">Отменить</FxButton>
        <FxButton
          :type="preview.change === 'grant' ? 'primary' : 'error'"
          :disabled="busy || pending"
          :loading="pending"
          @click="confirmChange"
        >
          {{ unknown ? 'Проверить результат' : preview.change === 'grant' ? 'Назначить роль' : 'Отозвать роль' }}
        </FxButton>
      </div>
    </section>
    <details v-if="!denied && permissionRows.length" class="matrix-panel">
      <summary>Права активной роли ({{ filteredPermissions.length }} из {{ permissionRows.length }})</summary>
      <p v-if="diagnose">Проверка использует сотрудника, роль, объект и поле из формы выше.</p>
      <div class="matrix-controls">
        <FxTextField
          v-model:value="matrixSearch"
          placeholder="Найти право или раздел"
          :input-props="{ 'aria-label': 'Поиск права' }"
          clearable
        />
        <FxSelect
          v-model:value="matrixDomain"
          aria-label="Раздел прав"
          clearable
          placeholder="Все разделы"
          :options="domainOptions"
        />
      </div>
      <template v-if="filteredPermissions.length">
        <div class="matrix-desktop scroll">
          <FxTable :bordered="false" size="small">
            <thead>
              <tr>
                <th>Раздел</th>
                <th>Право</th>
                <th>Область данных</th>
                <th>Поля</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="item in filteredPermissions" :key="item.key">
                <td>{{ item.domainLabel }}</td>
                <td>
                  <FxButton v-if="item.explainLabel" text type="primary" :aria-label="item.explainLabel"
                    :disabled="busy || unknown" @click="explainAction(item.key)">{{ item.key }}</FxButton>
                  <code v-else>{{ item.key }}</code>
                </td>
                <td><FxTag size="small" type="info" round>{{ item.scopeLabel }}</FxTag></td>
                <td>{{ item.fieldPolicyText }}</td>
              </tr>
            </tbody>
          </FxTable>
        </div>
        <div class="matrix-mobile" aria-label="Дерево прав">
          <section v-for="group in groupedPermissions" :key="group.domain" class="matrix-group">
            <h4>{{ group.label }}</h4>
            <ul>
              <li v-for="item in group.items" :key="item.key">
                <FxButton v-if="item.explainLabel" text type="primary" :aria-label="item.explainLabel"
                  :disabled="busy || unknown" @click="explainAction(item.key)">{{ item.key }}</FxButton>
                <code v-else>{{ item.key }}</code>
                <span class="matrix-meta">{{ item.scopeLabel }} · {{ item.fieldPolicyText }}</span>
              </li>
            </ul>
          </section>
        </div>
      </template>
      <FxEmpty v-else description="Права не найдены">
        <template #extra>
          <FxButton size="small" @click="resetMatrixFilters">Сбросить фильтры</FxButton>
        </template>
      </FxEmpty>
    </details>
    <FxButton :disabled="pending" @click="close">Закрыть</FxButton>
  </FxSheet>
</template>

<style scoped>
.inspector { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(240px, 100%), 1fr)); gap: 0 16px; align-items: center; }
.wrap { flex-wrap: wrap; gap: 8px; align-items: center; }
.trace-list { margin: 8px 0 0; padding-left: 18px; display: grid; gap: 4px; }
.trace-step { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
.trace-stage { font-weight: 500; }
.trace-reason { font-size: 0.9em; opacity: 0.9; }
.diff-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(220px, 100%), 1fr)); gap: 12px; }
.diff-card { border: 1px solid var(--fx-border, rgba(128, 128, 128, 0.25)); border-radius: 8px; padding: 10px 12px; }
.diff-card p { margin: 4px 0 0; }
.matrix-panel { margin-top: 8px; border-top: 1px solid var(--fx-border, rgba(128, 128, 128, 0.2)); padding-top: 8px; }
.matrix-panel summary { cursor: pointer; font-weight: 500; margin-bottom: 8px; }
.matrix-controls { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(200px, 100%), 1fr)); gap: 8px; margin-bottom: 8px; }
.matrix-mobile { display: none; }
.matrix-group { margin-bottom: 10px; }
.matrix-group h4 { margin: 0 0 4px; font-size: 0.95em; }
.matrix-group ul { margin: 0; padding-left: 16px; display: grid; gap: 4px; }
.matrix-meta { display: block; font-size: 0.85em; opacity: 0.8; }
@media (max-width: 720px) {
  .matrix-desktop { display: none; }
  .matrix-mobile { display: block; }
}
</style>
