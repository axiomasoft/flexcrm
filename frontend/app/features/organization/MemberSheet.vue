<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { FxFormItem, FxSelect, FxTextField } from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { getApiClient } from '~/core/api/clientSingleton'
import { unavailable, type CellCall, type CellResult } from '~/core/api/cellTransport'
import { ApiError } from '~/core/contracts/problem.contracts'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

type Person = CellResult<'org.users.index'>['data'][number]
type Department = CellResult<'org.departments.show'>
type Page = CellResult<'org.invitations.index'>
type Invitation = Page['data'][number]
type Status = NonNullable<Invitation['status']>
type Option = { value: string; label: string }
type Command = (signal: AbortSignal) => Promise<void>
const emit = defineEmits<{ removed: []; revoked: [] }>()
const session = useSessionStore()
const shell = useShellStore()
const scopeKey = computed(() => JSON.stringify(session.queryScope))
const currentContext = () => session.contextHeaders
const call: CellCall = (operation, input, headers, signal) => {
  const request = getApiClient().call
  if (!request) throw unavailable()
  return request(operation, input, headers, signal)
}
const states = { pending: 'Приглашён', accepted: 'Принял', expired: 'Срок истёк', revoked: 'Отозвано' }
const filters = Object.entries(states).map(([value, label]) => ({ value, label }))
const reasons = {
  last_company_owner: 'Назначьте другого владельца компании.',
  reassign_department_head: 'Сначала смените руководителя отдела.',
  self_removal: 'Нельзя исключить себя.',
}
const periods = [{ value: 3600, label: 'Час' }, { value: 86400, label: 'Сутки' }, { value: 604800, label: 'Неделя' }]
const delivery = { unconfirmed: 'Доставка не подтверждена', failed: 'Письмо не доставлено', sent: 'Письмо отправлено' }
const canEdit = ref(false)
const canInvite = ref(false)
const visible = ref(false)
const busy = ref(false)
const error = ref('')
const notice = ref('')
const name = ref('')
const departmentName = ref('')
const member = ref('')
const preview = ref<CellResult<'org.members.removal_preview'>>()
const confirm = ref(false)
const page = ref<Page>()
const status = ref<Status>('pending')
const email = ref('')
const role = ref<string | null>(null)
const department = ref<string | null>(null)
const roles = ref<Option[]>([])
const departments = ref<Option[]>([])
const moreDepartments = ref<string | null>(null)
const seconds = ref(86400)
const retry = shallowRef<Command>()
let focused: HTMLElement | null = null
let task = new AbortController()
let initialPermissions = new AbortController()
let contextSignal: AbortSignal | undefined
let monitor: ReturnType<typeof setInterval> | undefined
let checking: AbortSignal | undefined
let pendingIssue: Command | undefined
const pendingRemovals = new Map<string, { version: number; command: Command }>()
let memberLookup: { id: string; name: string; departmentId?: string } | undefined

function close() {
  task.abort()
  memberLookup = undefined
  busy.value = visible.value = confirm.value = false
  error.value = notice.value = member.value = name.value = departmentName.value = email.value = ''
  retry.value = page.value = preview.value = undefined
  role.value = department.value = moreDepartments.value = null
  roles.value = departments.value = []
  seconds.value = 86400
  status.value = 'pending'
}
function forget() {
  initialPermissions.abort()
  pendingIssue = undefined
  pendingRemovals.clear()
  focused = null
  canInvite.value = canEdit.value = false
  close()
}
function revoked() {
  forget()
  emit('revoked')
}
function bindContextSignal() {
  contextSignal?.removeEventListener('abort', forget)
  contextSignal = currentContext().signal
  contextSignal.addEventListener('abort', forget, { once: true })
}
bindContextSignal()
async function loadPermissions() {
  initialPermissions.abort()
  const controller = new AbortController()
  initialPermissions = controller
  const runScope = scopeKey.value
  const context = currentContext()
  try {
    const { permissions } = await call('access.effective_permissions', undefined, context, controller.signal)
    if (context.signal.aborted || controller.signal.aborted || runScope !== scopeKey.value) return
    canEdit.value = !!permissions['org.member.edit']
    canInvite.value = !!permissions['org.member.invite']
  } catch (reason) {
    if (controller.signal.aborted || runScope !== scopeKey.value) return
    forget()
    if (reason instanceof ApiError && [401, 403, 404].includes(reason.status)) emit('revoked')
  }
}
watch(scopeKey, () => {
  forget()
  bindContextSignal()
  void loadPermissions()
})
async function revalidate() {
  const { signal } = task
  const runScope = scopeKey.value
  const context = currentContext()
  if (!visible.value || signal.aborted || checking === signal) return
  checking = signal
  try {
    const lookup = memberLookup
    if (lookup && !busy.value) {
      const row = await readMember(lookup, signal)
      if (signal.aborted || runScope !== scopeKey.value) return
      if (!row) {
        if (retry.value && canEdit.value) {
          name.value = departmentName.value = ''
        } else {
          close()
          emit('removed')
        }
        return
      }
      name.value = row.full_name
      if (retry.value && pendingRemovals.get(row.id)?.version !== row.currentVersion) {
        pendingRemovals.delete(row.id)
        close()
        return
      }
    }
    if ((lookup && canEdit.value) || (!lookup && canInvite.value)) {
      const { permissions } = await call('access.effective_permissions', undefined, context, signal)
      if (signal.aborted || runScope !== scopeKey.value) return
      if ((lookup && !permissions['org.member.edit']) || (!lookup && !permissions['org.member.invite'])) {
        revoked()
        return
      }
    }
    const before = preview.value
    if (member.value && before && !retry.value && !busy.value) {
      const current = await call('org.members.removal_preview', {
        userId: member.value, expectedVersion: before.currentVersion,
      }, { ...context, idempotencyKey: crypto.randomUUID() }, signal)
      if (signal.aborted || runScope !== scopeKey.value) return
      if (current.previewRef !== before.previewRef && !busy.value) close()
    }
  } catch (reason) {
    if (signal.aborted || runScope !== scopeKey.value) return
    if (reason instanceof ApiError && [401, 403, 404].includes(reason.status)) revoked()
    else if (memberLookup || preview.value) close()
  } finally {
    if (checking === signal) checking = undefined
  }
}
onBeforeUnmount(() => {
  contextSignal?.removeEventListener('abort', forget)
  window.removeEventListener('focus', revalidate)
  clearInterval(monitor)
  forget()
})
onMounted(async () => {
  window.addEventListener('focus', revalidate)
  monitor = setInterval(revalidate, 3000)
  await loadPermissions()
})
async function run(command: Command, write = false) {
  if (busy.value) return
  const { signal } = task
  const runScope = scopeKey.value
  const context = currentContext()
  busy.value = true
  error.value = notice.value = ''
  try {
    if (write && command === retry.value) {
      const { permissions } = await call('access.effective_permissions', undefined, context, signal)
      if (signal.aborted || runScope !== scopeKey.value) return
      if (!(member.value ? permissions['org.member.edit'] : permissions['org.member.invite'])) {
        revoked()
        return
      }
    }
    await command(signal)
    if (signal.aborted || runScope !== scopeKey.value) return
    if (command === pendingIssue) pendingIssue = undefined
    if (write) retry.value = undefined
  } catch (reason) {
    if (signal.aborted || context.signal.aborted || runScope !== scopeKey.value) return
    const code = reason instanceof ApiError ? reason.status : 0
    if (code === 401 || code === 403 || code === 404) {
      revoked()
      error.value = 'Действие недоступно в текущей компании.'
      return
    }
    const pending = write && (!code || code >= 500 || (reason instanceof ApiError && reason.errorCode.endsWith('command_in_progress')))
    retry.value = pending ? command : undefined
    if (!pending) {
      if (command === pendingIssue) pendingIssue = undefined
      if (member.value) {
        if (pendingRemovals.get(member.value)?.command === command) pendingRemovals.delete(member.value)
        preview.value = undefined
        confirm.value = false
      }
    }
    error.value = pending ? 'Ответ не подтверждён. Повторите проверку той же операции.'
      : code === 402 ? 'Нет свободных мест.'
        : code === 409 ? 'Приглашение на этот адрес уже существует или членство изменилось. Проверьте действующие приглашения.'
          : code === 412 ? 'Данные изменились. Откройте карточку заново.' : 'Проверьте данные и повторите попытку.'
  } finally {
    if (!signal.aborted && runScope === scopeKey.value) busy.value = false
  }
}
async function load(signal: AbortSignal, cursor?: string) {
  const runScope = scopeKey.value
  const result = await call('org.invitations.index', { status: status.value, cursor, limit: 10 }, currentContext(), signal)
  if (signal.aborted || runScope !== scopeKey.value) return
  page.value = result
}
async function loadDepartments(signal: AbortSignal) {
  const runScope = scopeKey.value
  const result = await call('org.departments.index', { cursor: moreDepartments.value ?? undefined, limit: 100 }, currentContext(), signal)
  if (signal.aborted || runScope !== scopeKey.value) return
  departments.value.push(...result.data.flatMap((d) => d.id && d.name ? [{ value: d.id, label: d.name }] : []))
  moreDepartments.value = result.meta.next_cursor
}
function roleOptionProps(option: unknown) {
  const selected = typeof option === 'object' && option !== null && 'value' in option && option.value === role.value
  return { role: 'option', 'aria-selected': selected }
}
async function readMember(lookup: NonNullable<typeof memberLookup>, signal: AbortSignal) {
  let cursor: string | undefined
  do {
    const { data, meta } = await call('org.users.index', {
      q: lookup.name, departmentId: lookup.departmentId, cursor, limit: 100,
    }, currentContext(), signal)
    if (signal.aborted) return
    const row = data.find((item) => item.id === lookup.id)
    if (row?.id && row.full_name) return { ...row, id: row.id, full_name: row.full_name }
    if (row || meta.next_cursor === cursor) return
    cursor = meta.next_cursor ?? undefined
  } while (cursor)
}
function open(event: MouseEvent, person?: Person, unit?: Department) {
  close()
  task = new AbortController()
  focused = event.currentTarget as HTMLElement
  visible.value = true
  const runScope = scopeKey.value
  const context = currentContext()
  void run(async (signal) => {
    if (person?.id && person.full_name) {
      const lookup = { id: person.id, name: person.full_name, departmentId: unit?.id }
      const row = await readMember(lookup, signal)
      if (signal.aborted || runScope !== scopeKey.value) return
      if (!row) throw unavailable()
      memberLookup = lookup
      if (canEdit.value && row.currentVersion) {
        const pending = pendingRemovals.get(row.id)
        if (pending?.version === row.currentVersion) {
          retry.value = pending.command
          notice.value = 'Исключение сотрудника ещё не подтверждено.'
        } else {
          pendingRemovals.delete(row.id)
          const result = await call('org.members.removal_preview', {
            userId: row.id, expectedVersion: row.currentVersion,
          }, { ...context, idempotencyKey: crypto.randomUUID() }, signal)
          if (signal.aborted || runScope !== scopeKey.value) return
          preview.value = result
        }
      }
      if (signal.aborted || runScope !== scopeKey.value) return
      member.value = row.id
      name.value = row.full_name
      departmentName.value = unit?.name ?? ''
    }
    if (!person && canInvite.value) {
      await load(signal)
      if (signal.aborted || runScope !== scopeKey.value) return
      if (pendingIssue) {
        retry.value = pendingIssue
        notice.value = 'Для предыдущего приглашения ещё нет подтверждения.'
      }
      const choices = await call('org.invitations.role_options', undefined, context, signal)
      if (signal.aborted || runScope !== scopeKey.value) return
      roles.value = choices.data.map(({ id, label }) => ({ value: id, label }))
      await loadDepartments(signal)
    }
  })
}
defineExpose({ open })
function issue() {
  if (!canInvite.value || !role.value || retry.value || busy.value) return
  const normalizedEmail = email.value.trim().toLowerCase()
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(normalizedEmail) || normalizedEmail.length > 254) {
    error.value = 'Проверьте адрес электронной почты.'
    return
  }
  const hasDuplicatePending = page.value?.data.some(
    (item) => item.status === 'pending' && item.delivery_email?.trim().toLowerCase() === normalizedEmail,
  )
  if (hasDuplicatePending) {
    error.value = 'На этот адрес уже есть активное приглашение. Используйте повторную отправку или отзыв.'
    return
  }
  const body = { delivery_email: email.value.trim(), target_role_id: role.value, department_id: department.value, expires_in_seconds: seconds.value }
  const idempotencyKey = crypto.randomUUID()
  const runScope = scopeKey.value
  const context = currentContext()
  pendingIssue = async (signal) => {
    const result = await call('org.invitations.store', body, { ...context, idempotencyKey }, signal)
    if (signal.aborted || runScope !== scopeKey.value) return
    if (!result.id || !result.operationId) throw unavailable()
    email.value = ''
    status.value = 'pending'
    notice.value = 'Приглашение создано.'
    await load(signal)
  }
  void run(pendingIssue, true)
}
function resend(item: Invitation) {
  const { id, etag: ifMatch } = item
  if (!id || !ifMatch || busy.value || retry.value) return
  const idempotencyKey = crypto.randomUUID()
  const runScope = scopeKey.value
  const context = currentContext()
  void run(async (signal) => {
    const result = await call('org.invitations.resend', { id }, { ...context, idempotencyKey, ifMatch }, signal)
    if (signal.aborted || runScope !== scopeKey.value) return
    if (result.id !== id) throw unavailable()
    notice.value = 'Приглашение отправлено повторно.'
    await load(signal)
  }, true)
}
function revoke(item: Invitation, correct: boolean) {
  const { id, etag: ifMatch } = item
  if (!id || !ifMatch || busy.value || retry.value) return
  const idempotencyKey = crypto.randomUUID()
  const runScope = scopeKey.value
  const context = currentContext()
  void run(async (signal) => {
    await call('org.invitations.revoke', { id }, { ...context, idempotencyKey, ifMatch }, signal)
    if (signal.aborted || runScope !== scopeKey.value) return
    notice.value = correct ? 'Старая ссылка отозвана. Исправьте адрес и отправьте новое приглашение.' : 'Приглашение отозвано.'
    if (correct) {
      email.value = item.delivery_email ?? ''
      role.value = item.target_role_id ?? null
      department.value = item.department_id ?? null
    }
    await load(signal)
  }, true)
}
function remove() {
  const before = preview.value
  if (!confirm.value || !before?.canRemove || busy.value || retry.value) return
  const input = { id: before.companyId, user_id: member.value, previewRef: before.previewRef }
  const headers = { ...currentContext(), idempotencyKey: crypto.randomUUID(), ifMatch: before.membershipETag }
  const runScope = scopeKey.value
  const command: Command = async (signal) => {
    await call('org.companies.members.remove', input, headers, signal)
    if (signal.aborted || runScope !== scopeKey.value) return
    pendingRemovals.delete(input.user_id)
    close()
    notice.value = 'Сотрудник исключён из компании.'
    emit('removed')
  }
  pendingRemovals.set(input.user_id, { version: before.currentVersion, command })
  void run(command, true)
}
</script>

<template>
  <div class="fx-work">
    <FxButton v-if="canInvite" type="primary" @click="open($event)">Приглашения</FxButton>
    <p v-if="!visible && notice" role="status">{{ notice }}</p>
    <FxAlert v-if="!visible && error" type="error" role="alert">{{ error }}</FxAlert>
    <FxSheet :show="visible" :title="name || 'Приглашения сотрудников'" :width="600" @close="close" @after-leave="focused?.focus()">
      <template v-if="visible">
        <strong>{{ shell.bootstrap?.context.company_name }}</strong>
        <p v-if="busy" role="status">Проверяем данные…</p>
        <FxAlert v-if="error" type="error" role="alert">{{ error }}</FxAlert>
        <p v-if="notice" role="status">{{ notice }}</p>
        <FxButton v-if="retry" :loading="busy" @click="run(retry, true)">Проверить результат</FxButton>
        <p v-if="departmentName">Отдел · {{ departmentName }}</p>
        <div v-if="preview" class="stack">
          <p v-if="preview.roles">Роли · {{ preview.roles.join(', ') || 'Нет назначений' }}</p>
          <p>Связанные отделы · {{ preview.impact.departmentCount ?? '—' }}. Назначения ролей · {{ preview.impact.roleCount ?? '—' }}. Руководство · {{ preview.impact.headCount ?? '—' }}.</p>
          <p v-for="reason in preview.reasons" :key="reason">{{ reasons[reason] }}</p>
          <FxAlert type="info">
            Передача дел (задач и сделок), отключение интеграций и повторный приём сотрудника через этот экран пока недоступны (API не подключён).
            Перевод между отделами с проверкой последствий доступен в структуре компании.
          </FxAlert>
          <template v-if="preview.canRemove && !retry">
            <FxButton v-if="!confirm" type="error" :disabled="busy" @click="confirm = true">Исключить из компании</FxButton>
            <template v-else>
              <p>Исключить сотрудника «{{ name }}» из компании? Сотрудник потеряет доступ к этой компании. Если она последняя, освободится место в аккаунте.</p>
              <div class="row wrap">
                <FxButton type="error" :loading="busy" :disabled="busy" @click="remove">Подтвердить исключение</FxButton>
                <FxButton :disabled="busy" @click="confirm = false">Отмена</FxButton>
              </div>
            </template>
          </template>
        </div>
        <p v-if="canInvite && !member && !busy && !roles.length">Нет доступных ролей для назначения.</p>
        <form v-if="canInvite && !member && roles.length" class="stack" @submit.prevent="issue">
          <p class="hint">Приглашение отправляется по электронной почте (ссылка-токен не раскрывается в интерфейсе).</p>
          <FxFormItem label="Электронная почта">
            <FxTextField v-model:value="email" placeholder="name@example.org" :disabled="busy || !!retry" />
          </FxFormItem>
          <FxFormItem label="Назначаемая роль">
            <FxSelect v-model:value="role" :options="roles" aria-label="Назначаемая роль" :disabled="busy || !!retry"
              :virtual-scroll="false" :menu-props="{ role: 'listbox' }" :node-props="roleOptionProps" />
          </FxFormItem>
          <FxFormItem label="Отдел">
            <FxSelect v-model:value="department" filterable clearable :options="departments" aria-label="Отдел приглашения" :disabled="busy || !!retry" />
          </FxFormItem>
          <FxButton v-if="moreDepartments" text :disabled="busy || !!retry" @click="run(loadDepartments)">Ещё отделы</FxButton>
          <FxFormItem label="Срок действия">
            <FxSelect v-model:value="seconds" :options="periods" aria-label="Срок действия" :disabled="busy || !!retry" />
          </FxFormItem>
          <FxButton type="primary" attr-type="submit" :disabled="busy || !role || !email.trim() || !!retry" :loading="busy">Отправить приглашение</FxButton>
        </form>
        <template v-if="canInvite && !member">
          <h3>Приглашения компании</h3>
          <FxSelect v-model:value="status" :options="filters" aria-label="Статус приглашения" :disabled="busy || !!retry" @update:value="run(load)" />
          <p v-if="page && !page.data.length">Нет приглашений с этим статусом.</p>
          <div v-for="(item, index) in page?.data" :key="item.id ?? index" class="stack">
            <strong>{{ item.delivery_email ?? 'Адрес скрыт' }}</strong>
            <span>{{ item.status ? states[item.status] : 'Статус скрыт' }} <template v-if="item.expires_at">· до {{ new Date(item.expires_at).toLocaleString('ru-RU') }}</template></span>
            <small v-if="item.delivery_status">{{ delivery[item.delivery_status] }}</small>
            <div v-if="item.id && item.etag && item.status === 'pending'" class="row wrap">
              <FxButton v-if="item.delivery_status === 'failed' || item.delivery_status === 'sent'"
                :disabled="busy || !!retry" @click="resend(item)">Отправить повторно</FxButton>
              <FxButton :disabled="busy || !!retry" @click="revoke(item, false)">Отозвать</FxButton>
              <FxButton v-if="item.delivery_email" text :disabled="busy || !!retry" @click="revoke(item, true)">Исправить адрес</FxButton>
            </div>
          </div>
          <div v-if="page" class="row">
            <FxButton v-if="page.meta.prev_cursor" :disabled="busy || !!retry" @click="run(signal => load(signal, page?.meta.prev_cursor ?? undefined))">Назад</FxButton>
            <FxButton v-if="page.meta.next_cursor" :disabled="busy || !!retry" @click="run(signal => load(signal, page?.meta.next_cursor ?? undefined))">Далее</FxButton>
          </div>
        </template>
      </template>
    </FxSheet>
  </div>
</template>

<style scoped>
.hint { opacity: .8; margin: 0; font-size: 0.9em; }
.wrap { flex-wrap: wrap; }
</style>
