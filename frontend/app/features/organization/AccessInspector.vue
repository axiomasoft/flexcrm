<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { FxFormItem, FxSelect, FxTextField } from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { getApiClient } from '~/core/api/clientSingleton'
import { unavailable, type CellCall, type CellResult } from '~/core/api/cellTransport'
import { ApiError } from '~/core/contracts/problem.contracts'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

type Option = { value: string; label: string }
type Forecast = CellResult<'access.assignments.preview'>
const emit = defineEmits<{ changed: [] }>()
const session = useSessionStore()
const shell = useShellStore()
const context = session.contextHeaders
const call: CellCall = (operation, input, headers, signal) => {
  const request = getApiClient().call
  if (!request) throw unavailable()
  return request(operation, input, headers, signal)
}
const visible = ref(false)
const busy = ref(false)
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
const actions = [
  { value: 'org.department.view', label: 'Просмотреть отдел' },
  { value: 'org.department.edit', label: 'Изменить отдел' },
  { value: 'org.member.view', label: 'Посмотреть карточку сотрудника' },
]
const subject = computed(() => people.value.find((item) => item.value === user.value)?.label)
const selectedRole = computed(() => roles.value.find((item) => item.value === role.value)?.label)
const person = computed(() => action.value === 'org.member.view')
const origins: Record<string, string> = {
  manual: 'Назначено вручную', system_bootstrap: 'Системная роль', provisioning: 'При подключении',
  sso_sync: 'Синхронизация', delegation: 'Делегирование',
}
const scopes: Record<string, string> = {
  own: 'Свои записи', department: 'Отдел', department_tree: 'Отдел и подотделы', company: 'Компания',
}
const complete = computed(() => !!subject.value && !!selectedRole.value)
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
}
function close() {
  if (pending.value) return
  clear()
  visible.value = false
  user.value = role.value = object.value = null
  action.value = 'org.department.view'
  field.value = 'name'
  people.value = roles.value = departments.value = []
  peopleNext.value = departmentNext.value = null
  showDepartments.value = departmentError.value = false
  diagnose.value = manage.value = false
}
watch([user, role, object, action, field], clear, { flush: 'sync' })
watch(action, () => {
  object.value = null
  field.value = person.value ? 'full_name' : 'name'
})
onBeforeUnmount(clear)
async function run(work: (signal: AbortSignal) => Promise<void>, confirm = false) {
  if (busy.value) return
  const task = new AbortController()
  current = task
  busy.value = true
  pending.value = confirm
  error.value = ''
  try {
    await work(task.signal)
  } catch (reason) {
    if (task.signal.aborted || context.signal.aborted) return
    const code = reason instanceof ApiError ? reason.status : 0
    unknown.value = pending.value && (!code || code >= 500 || (reason instanceof ApiError && reason.errorCode === 'command_in_progress'))
    if (!unknown.value) preview.value = undefined
    decision.value = undefined
    error.value = unknown.value ? 'Ответ не получен. Проверьте результат той же командой.'
      : reason instanceof ApiError && reason.errorCode === 'lockout_prevented_last_company_owner'
        ? 'Нельзя снять роль последнего администратора компании.'
        : code === 403 ? 'Нет права на это действие.'
          : code === 404 ? 'Запись недоступна.'
            : [409, 412].includes(code) ? 'Назначение изменилось. Проверьте роль и обновите прогноз.'
              : 'Не удалось проверить доступ. Попробуйте ещё раз.'
  } finally {
    if (current === task) pending.value = busy.value = false
  }
}
async function loadPeople(signal: AbortSignal) {
  const result = await call('org.users.index', { q: '', limit: 100, cursor: peopleNext.value ?? undefined }, context, signal)
  people.value.push(...result.data.flatMap((p) => p.id && p.full_name ? [{ value: p.id, label: p.full_name }] : []))
  peopleNext.value = result.meta.next_cursor
}
async function loadDepartments(signal: AbortSignal) {
  departmentError.value = false
  try {
    const result = await call('org.departments.index', { q: '', limit: 100, cursor: departmentNext.value ?? undefined }, context, signal)
    departments.value.push(...result.data.flatMap((d) => d.id && d.name ? [{ value: d.id, label: d.name }] : []))
    departmentNext.value = result.meta.next_cursor
  } catch {
    if (!signal.aborted && !context.signal.aborted) departmentError.value = true
  }
}
function open(event: MouseEvent) {
  focused = event.currentTarget as HTMLElement
  visible.value = true
  void run(async (signal) => {
    const { permissions } = await call('access.effective_permissions', undefined, context, signal)
    diagnose.value = !!permissions['access.audit.explain']
    manage.value = !!(permissions['access.assignments.manage'] || permissions['access.assignment.manage'])
    if (!diagnose.value && !manage.value) throw unavailable()
    showDepartments.value = diagnose.value && !!permissions['org.department.view']
    const [records] = await Promise.all([
      call('access.roles.index', undefined, context, signal),
      loadPeople(signal),
    ])
    roles.value = records.data.flatMap((r) => r.id && r.name && !r.is_archived ? [{ value: r.id, label: r.name }] : [])
    if (showDepartments.value) await loadDepartments(signal)
    else action.value = 'org.member.view'
  })
}
async function inspect(signal: AbortSignal) {
  if (!user.value || !role.value || !object.value) return
  decision.value = undefined
  decision.value = await call('access.explain', {
    subject_id: user.value, role_id: role.value, resource_id: object.value,
    resource_type: person.value ? 'org_user' : 'org_department', capability: action.value, field: field.value.trim() || undefined,
  }, context, signal)
}
function forecast(change: Forecast['change']) {
  preview.value = undefined
  notice.value = ''
  void run(async (signal) => {
    if (!user.value || !role.value) return
    preview.value = await call('access.assignments.preview', {
      userId: user.value, roleId: role.value, change, scope: 'company',
    }, { ...context, idempotencyKey: crypto.randomUUID() }, signal)
    command.value = crypto.randomUUID()
  })
}
function confirmChange() {
  void run(async (signal) => {
    const change = preview.value
    if (!change || !role.value || !user.value || !command.value) return
    const headers = { ...context, idempotencyKey: command.value, ifMatch: change.ifMatch }
    if (change.change === 'grant') {
      await call('access.assignments.store', { user_id: user.value, role_id: role.value }, headers, signal)
    } else if (change.assignmentId) {
      await call('access.assignments.destroy', { assignment_id: change.assignmentId }, headers, signal)
    } else return
    preview.value = decision.value = undefined
    unknown.value = pending.value = false
    notice.value = change.change === 'grant' ? 'Роль назначена.' : 'Роль отозвана.'
    emit('changed')
    if (diagnose.value && object.value) await inspect(signal)
  }, true)
}
</script>

<template>
  <div class="surface pad row">
    <FxIcon name="shield" />
    <strong>{{ shell.bootstrap?.context.company_name }}</strong>
    <FxButton type="primary" @click="open">Проверить доступ</FxButton>
  </div>
  <FxSheet :show="visible" title="Проверка доступа" :width="700" :busy="pending" @close="close" @after-leave="focused?.focus()">
    <p>{{ shell.bootstrap?.context.company_name }} · {{ shell.bootstrap?.context.active_role_name }}</p>
    <div class="inspector">
      <FxFormItem label="Сотрудник">
        <FxSelect v-model:value="user" aria-label="Сотрудник" filterable :options="people"
          :virtual-scroll="false" :menu-props="listboxProps" :node-props="(option) => optionProps(option, user)"
          :disabled="busy || unknown" />
      </FxFormItem>
      <FxButton v-if="peopleNext" text :disabled="busy || unknown" @click="run(loadPeople)">Показать ещё сотрудников</FxButton>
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
        <FxButton v-if="!person && (departmentNext || departmentError)" text :disabled="busy || unknown" @click="run(loadDepartments)">
          {{ departmentError ? 'Повторить загрузку отделов' : 'Показать ещё отделы' }}
        </FxButton>
        <FxFormItem label="Поле">
          <FxTextField v-model:value="field" :input-props="{ 'aria-label': 'Поле' }" :disabled="busy || unknown" :maxlength="255" />
        </FxFormItem>
        <FxButton :disabled="!complete || !object || busy || unknown" @click="run(inspect)">Проверить право</FxButton>
      </template>
    </div>
    <FxAlert v-if="error" type="error" role="alert">{{ error }}</FxAlert>
    <p v-if="notice" role="status">{{ notice }}</p>
    <FxAlert v-if="decision" :type="decision.allowed ? 'success' : 'warning'" role="status">
      <strong>{{ decision.allowed ? 'Доступ разрешён' : 'Доступ закрыт' }}</strong>
      <p v-if="decision.allowed">
        {{ scopes[decision.scope ?? ''] || 'В области роли' }}. {{ origins[decision.origin ?? ''] }}
        <span v-if="decision.expires_at === null">Без ограничения срока.</span>
        <span v-else-if="decision.expires_at">До {{ new Date(decision.expires_at).toLocaleString('ru-RU') }}.</span>
      </p>
      <p v-else>{{ decision.deny_reason === 'fls_denied' ? 'Роль не открывает это поле.' : 'Для выбранного действия нет доступного основания.' }}</p>
    </FxAlert>
    <div v-if="manage && !preview" class="row">
      <FxButton :disabled="!complete || busy" @click="forecast('grant')">Проверить выдачу</FxButton>
      <FxButton :disabled="!complete || busy" @click="forecast('revoke')">Проверить отзыв</FxButton>
    </div>
    <section v-if="preview" class="stack">
      <h3>{{ preview.change === 'grant' ? 'Выдача роли' : 'Отзыв роли' }}</h3>
      <p>{{ subject }} · {{ selectedRole }} · {{ shell.bootstrap?.context.company_name }}</p>
      <p v-if="preview.change === 'grant'">Сотрудник сможет выбрать эту роль в компании.</p>
      <p v-else>Назначение на компанию прекратится. Сеансы с этим назначением закроются.</p>
      <p v-if="preview.remaining?.includes('assignment')">Есть ещё одно назначение этой роли.</p>
      <p v-if="preview.remaining?.includes('share')">Доступ по приглашению сохранится. Право на объект проверяется отдельно.</p>
      <div class="row">
        <FxButton :disabled="busy || unknown" @click="preview = undefined">Отменить</FxButton>
        <FxButton :type="preview.change === 'grant' ? 'primary' : 'error'" :loading="pending" @click="confirmChange">
          {{ unknown ? 'Проверить результат' : preview.change === 'grant' ? 'Назначить роль' : 'Отозвать роль' }}
        </FxButton>
      </div>
    </section>
    <FxButton :disabled="pending" @click="close">Закрыть</FxButton>
  </FxSheet>
</template>

<style scoped>
.inspector { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(240px, 100%), 1fr)); gap: 0 16px; align-items: center; }
</style>
