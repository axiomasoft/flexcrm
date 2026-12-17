<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'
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
const context = useSessionStore().contextHeaders
const shell = useShellStore()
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
const initialPermissions = new AbortController()
let monitor: ReturnType<typeof setInterval> | undefined
let checking: AbortSignal | undefined
let pendingIssue: Command | undefined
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
  focused = null
  canInvite.value = canEdit.value = false
  close()
}
function revoked() {
  forget()
  emit('revoked')
}
context.signal.addEventListener('abort', forget, { once: true })
async function revalidate() {
  const { signal } = task
  if (!visible.value || signal.aborted || checking === signal) return
  checking = signal
  try {
    const lookup = memberLookup
    if (lookup && !busy.value) {
      const row = await readMember(lookup, signal)
      if (signal.aborted) return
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
    }
    if ((lookup && canEdit.value) || (!lookup && canInvite.value)) {
      const { permissions } = await call('access.effective_permissions', undefined, context, signal)
      if (signal.aborted) return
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
      if (current.previewRef !== before.previewRef && !busy.value) close()
    }
  } catch (reason) {
    if (signal.aborted) return
    if (reason instanceof ApiError && [401, 403, 404].includes(reason.status)) revoked()
    else close()
  } finally {
    if (checking === signal) checking = undefined
  }
}
onBeforeUnmount(() => {
  context.signal.removeEventListener('abort', forget)
  window.removeEventListener('focus', revalidate)
  clearInterval(monitor)
  forget()
})
onMounted(async () => {
  window.addEventListener('focus', revalidate)
  monitor = setInterval(revalidate, 3000)
  try {
    const signal = initialPermissions.signal
    const { permissions } = await call('access.effective_permissions', undefined, context, signal)
    if (context.signal.aborted || signal.aborted) return
    canEdit.value = !!permissions['org.member.edit']
    canInvite.value = !!permissions['org.member.invite']
  } catch {
    if (!initialPermissions.signal.aborted) forget()
  }
})
async function run(command: Command, write = false) {
  if (busy.value) return
  const { signal } = task
  busy.value = true
  error.value = notice.value = ''
  try {
    if (write && command === retry.value) {
      const { permissions } = await call('access.effective_permissions', undefined, context, signal)
      if (!(member.value ? permissions['org.member.edit'] : permissions['org.member.invite'])) {
        revoked()
        return
      }
    }
    await command(signal)
    if (signal.aborted) return
    if (command === pendingIssue) pendingIssue = undefined
    if (write) retry.value = undefined
  } catch (reason) {
    if (signal.aborted || context.signal.aborted) return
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
      preview.value = page.value = undefined
      confirm.value = false
    }
    error.value = pending ? 'Ответ не подтверждён. Повторите проверку той же операции.'
      : code === 402 ? 'Нет свободных мест.'
        : code === 409 ? 'Приглашение или членство изменилось. Проверьте действующие приглашения.'
          : code === 412 ? 'Данные изменились. Откройте карточку заново.' : 'Проверьте данные и повторите попытку.'
  } finally {
    if (!signal.aborted) busy.value = false
  }
}
async function load(signal: AbortSignal, cursor?: string) {
  page.value = await call('org.invitations.index', { status: status.value, cursor, limit: 10 }, context, signal)
}
async function loadDepartments(signal: AbortSignal) {
  const result = await call('org.departments.index', { cursor: moreDepartments.value ?? undefined, limit: 100 }, context, signal)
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
    }, context, signal)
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
  void run(async (signal) => {
    if (person?.id && person.full_name) {
      const lookup = { id: person.id, name: person.full_name, departmentId: unit?.id }
      const row = await readMember(lookup, signal)
      if (signal.aborted) return
      if (!row) throw unavailable()
      memberLookup = lookup
      if (canEdit.value && row.currentVersion) {
        preview.value = await call('org.members.removal_preview', {
          userId: row.id, expectedVersion: row.currentVersion,
        }, { ...context, idempotencyKey: crypto.randomUUID() }, signal)
      }
      if (signal.aborted) return
      member.value = row.id
      name.value = row.full_name
      departmentName.value = unit?.name ?? ''
    }
    if (!person && canInvite.value) {
      await load(signal)
      if (pendingIssue) {
        retry.value = pendingIssue
        notice.value = 'Для предыдущего приглашения ещё нет подтверждения.'
      }
      const choices = await call('org.invitations.role_options', undefined, context, signal)
      roles.value = choices.data.map(({ id, label }) => ({ value: id, label }))
      await loadDepartments(signal)
    }
  })
}
defineExpose({ open })
function issue() {
  if (!role.value || retry.value || busy.value) return
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim()) || email.value.trim().length > 254) {
    error.value = 'Проверьте адрес электронной почты.'
    return
  }
  const body = { delivery_email: email.value.trim(), target_role_id: role.value, department_id: department.value, expires_in_seconds: seconds.value }
  const idempotencyKey = crypto.randomUUID()
  pendingIssue = async (signal) => {
    const result = await call('org.invitations.store', body, { ...context, idempotencyKey }, signal)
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
  if (!id || !ifMatch) return
  const idempotencyKey = crypto.randomUUID()
  void run(async (signal) => {
    const result = await call('org.invitations.resend', { id }, { ...context, idempotencyKey, ifMatch }, signal)
    if (result.id !== id) throw unavailable()
    await load(signal)
  }, true)
}
function revoke(item: Invitation, correct: boolean) {
  const { id, etag: ifMatch } = item
  if (!id || !ifMatch) return
  const idempotencyKey = crypto.randomUUID()
  void run(async (signal) => {
    await call('org.invitations.revoke', { id }, { ...context, idempotencyKey, ifMatch }, signal)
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
  if (!confirm.value || !before?.canRemove) return
  const input = { id: before.companyId, user_id: member.value, previewRef: before.previewRef }
  const idempotencyKey = crypto.randomUUID()
  void run(async (signal) => {
    await call('org.companies.members.remove', input, { ...context, idempotencyKey, ifMatch: before.membershipETag }, signal)
    close()
    notice.value = 'Сотрудник исключён из компании.'
    emit('removed')
  }, true)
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
          <p>Связанные отделы · {{ preview.impact.departmentCount ?? '—' }}. Руководство · {{ preview.impact.headCount ?? '—' }}.</p>
          <p v-for="reason in preview.reasons" :key="reason">{{ reasons[reason] }}</p>
          <template v-if="preview.canRemove && !retry">
            <FxButton v-if="!confirm" type="error" :disabled="busy" @click="confirm = true">Исключить из компании</FxButton>
            <template v-else>
              <p>Сотрудник потеряет доступ к этой компании. Если она последняя, освободится место в аккаунте.</p>
              <FxButton type="error" :loading="busy" @click="remove">Подтвердить исключение</FxButton>
              <FxButton :disabled="busy" @click="confirm = false">Отмена</FxButton>
            </template>
          </template>
        </div>
        <p v-if="canInvite && !member && !busy && !roles.length">Нет доступных ролей для назначения.</p>
        <form v-if="canInvite && !member && roles.length" class="stack" @submit.prevent="issue">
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
          <FxButton type="primary" attr-type="submit" :disabled="!role || !email.trim() || !!retry" :loading="busy">Отправить приглашение</FxButton>
        </form>
        <template v-if="canInvite">
          <h3>Приглашения компании</h3>
          <FxSelect v-model:value="status" :options="filters" aria-label="Статус приглашения" :disabled="busy || !!retry" @update:value="run(load)" />
          <p v-if="page && !page.data.length">Нет приглашений с этим статусом.</p>
          <div v-for="(item, index) in page?.data" :key="item.id ?? index" class="stack">
            <strong>{{ item.delivery_email ?? 'Адрес скрыт' }}</strong>
            <span>{{ item.status ? states[item.status] : 'Статус скрыт' }} <template v-if="item.expires_at">· до {{ new Date(item.expires_at).toLocaleString('ru-RU') }}</template></span>
            <small v-if="item.delivery_status">{{ delivery[item.delivery_status] }}</small>
            <div v-if="!member && item.id && item.etag && item.status === 'pending'" class="row wrap">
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
