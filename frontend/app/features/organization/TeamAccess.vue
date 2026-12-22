<script setup lang="ts">
import {
  FxForm,
  FxFormItem,
  FxTextField,
  FxSelect,
  FxFlex,
  FxTag,
  FxTable,
  FxText,
  FxCheckbox,
  FxEmpty,
  FxSwitch,
  FxDivider,
} from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { onBeforeRouteLeave } from 'vue-router'
import { useQueryClient } from '@tanstack/vue-query'
import { computed, ref, reactive, watch } from 'vue'
import { useListRoute } from '~/composables/useListRoute'
import { useWorkspace } from '~/composables/useWorkspace'
import { ApiError } from '~/core/contracts/problem.contracts'
import { useShellStore } from '~/stores/shell.store'
import { useSessionStore } from '~/stores/session.store'
import AccessInspector from './AccessInspector.vue'
import CompanyTree from './CompanyTree.vue'
import MemberSheet from './MemberSheet.vue'
const sheet = ref<InstanceType<typeof MemberSheet>>()
const treeRevision = ref(0)
const revoked = ref(false)
const props = defineProps<{ access?: boolean; picking?: boolean }>()
const emit = defineEmits<{ selectionConfirmed: [selection: { employeeIds: string[]; departmentIds: string[] }] }>()
const shell = useShellStore()
const session = useSessionStore()
const scopeKey = computed(() => JSON.stringify(session.queryScope))
const cache = useQueryClient()
const { api, state, scope, run, can, busy, error, errorStatus, retry, refresh, name } = useWorkspace(props.access ? { view: 'team' } : null)
function organizationChanged() {
  // Don't render the former roster while the next visit waits for a fresh response.
  cache.removeQueries({ queryKey: [...scope.value, 'team'], type: 'inactive' })
  return refresh('access')
}
const modal = ref<'employee' | 'assignment'>()
const visible = ref(false)
const discardConfirm = ref(false)
const selected = ref('')
const departmentFilter = ref<string | null>(null)
const roleFilter = ref<string | null>(null)
const { search } = useListRoute()
const form = reactive({ name: '', email: '', password: '', operation: '' })
const role = ref('')
const defaultRights = {
  chat_write: true,
  disk_write: false,
  all_projects: false,
  task_submit: true,
}
const rights = reactive({ ...defaultRights })
const accessDenied = computed(() => revoked.value || errorStatus.value === 401 || errorStatus.value === 403)
const departmentOptions = computed(() =>
  (state.value?.departments ?? []).map((d) => ({ value: d.id, label: d.name })),
)
const roleFilterOptions = computed(() =>
  (state.value?.roles ?? []).map((r) => ({ value: r.id, label: r.name })),
)
const roleMatrix = computed(() => {
  const data = state.value
  if (!data) return []
  return data.roles.map((r) => {
    const rows = data.assignments.filter((a) => a.role_id === r.id)
    const ownerRole = ['company_admin', 'company_owner'].includes(r.code)
    return {
      id: r.id,
      name: r.name,
      code: r.code,
      total: rows.length,
      allProjects: ownerRole ? rows.length : rows.filter((a) => a.all_projects).length,
      chatWrite: rows.filter((a) => a.chat_write).length,
      taskSubmit: rows.filter((a) => a.task_submit).length,
      diskWrite: rows.filter((a) => a.disk_write).length,
    }
  })
})
const index = computed(() => {
  const data = state.value
  const departments = new Map<string, string[]>()
  const departmentIds = new Map<string, Set<string>>()
  const projects = new Map<string, number>()
  for (const d of data?.departments ?? []) {
    for (const id of d.members) {
      if (!departments.has(id)) departments.set(id, [])
      departments.get(id)!.push(d.name)
      if (!departmentIds.has(id)) departmentIds.set(id, new Set())
      departmentIds.get(id)!.add(d.id)
    }
  }
  for (const p of data?.projects ?? []) {
    for (const id of p.members) projects.set(id, (projects.get(id) ?? 0) + 1)
  }
  return {
    departments,
    departmentIds,
    projects,
    roles: new Set(data?.roles.map((r) => r.id)),
    assignments: Map.groupBy(data?.assignments ?? [], (a) => a.user_id),
  }
})
const rolesFor = (id: string) => index.value.assignments.get(id) ?? []
const editable = (id: string) =>
  id !== state.value?.actor &&
  can('access.assignments.manage') &&
  rolesFor(id).every((a) => index.value.roles.has(a.role_id))
const employees = computed(() => {
  const term = search.value.trim().toLowerCase()
  const dept = departmentFilter.value
  const roleId = roleFilter.value
  return state.value?.users.filter((u) => {
    if (dept && !index.value.departmentIds.get(u.id)?.has(dept)) return false
    if (roleId && !rolesFor(u.id).some((a) => a.role_id === roleId)) return false
    if (term) {
      const matchName = u.name.toLowerCase().includes(term)
      const matchRole = rolesFor(u.id).some((a) => a.name.toLowerCase().includes(term))
      const matchDept = (index.value.departments.get(u.id) ?? []).some((d) => d.toLowerCase().includes(term))
      if (!matchName && !matchRole && !matchDept) return false
    }
    return true
  })
})
const assigned = computed(() => rolesFor(selected.value).find((r) => r.role_id === role.value))
let savedRights = ''
function isModified() {
  if (!visible.value) return false
  return modal.value === 'assignment'
    ? JSON.stringify(rights) !== savedRights
    : Boolean(form.name.trim() || form.email.trim() || form.password)
}
function mayLeave() {
  if (!visible.value) return true
  if (busy.value) return false
  if (isModified()) {
    discardConfirm.value = true
    return false
  }
  return true
}
onBeforeRouteLeave(mayLeave)
function forceClose() {
  if (busy.value) return
  discardConfirm.value = false
  visible.value = false
}
function close() {
  if (busy.value) return
  if (isModified() && !discardConfirm.value) {
    discardConfirm.value = true
    return
  }
  forceClose()
}
function clearForm() {
  discardConfirm.value = false
  modal.value = undefined
  selected.value = role.value = savedRights = ''
  Object.assign(rights, defaultRights)
  Object.assign(form, { name: '', email: '', password: '', operation: '' })
}
function resetFilters() {
  search.value = ''
  departmentFilter.value = null
  roleFilter.value = null
}
function start() {
  clearForm()
  form.operation = crypto.randomUUID()
  modal.value = 'employee'
  visible.value = true
}
function edit(id: string, roleId: string) {
  discardConfirm.value = false
  selected.value = id
  role.value = roleId
  const value = assigned.value
  rights.all_projects = value?.all_projects ?? false
  rights.chat_write = value?.chat_write ?? true
  rights.task_submit = value?.task_submit ?? true
  rights.disk_write = value?.disk_write ?? false
  savedRights = JSON.stringify(rights)
  modal.value = 'assignment'
  visible.value = true
}
const roleOptions = computed(() =>
  state.value?.roles.filter((r) => rolesFor(selected.value).some((a) => a.role_id === r.id)).map((r) => ({
    value: r.id,
    label:
      r.name + (rolesFor(selected.value).some((a) => a.role_id === r.id) ? ' · назначена' : ''),
  })),
)
const valid = computed(() => {
  switch (modal.value) {
    case 'employee':
      return !!form.name.trim() && !!form.email.trim() && form.password.length >= 12
    case 'assignment':
      return !!role.value
    default:
      return false
  }
})
function resetAccess() {
  visible.value = false
  departmentFilter.value = null
  roleFilter.value = null
  clearForm()
}
watch(accessDenied, (denied) => {
  if (denied) resetAccess()
}, { flush: 'sync' })
watch(scopeKey, () => {
  revoked.value = false
  resetAccess()
}, { flush: 'sync' })
function save() {
  if (accessDenied.value || !visible.value || busy.value || !valid.value || (modal.value === 'assignment' && !assigned.value)) return
  void run(async () => {
    try {
      switch (modal.value) {
        case 'employee':
          await api('employee', { ...form })
          break
        case 'assignment':
          await api('assignment', {
            user: selected.value,
            role: role.value,
            enabled: true,
            ...rights,
          })
          break
      }
    } catch (reason) {
      if (reason instanceof ApiError && [401, 403].includes(reason.status)) {
        revoked.value = true
      }
      throw reason
    }
    discardConfirm.value = false
    visible.value = false
    await refresh('access')
  })
}
</script>
<template>
  <template v-if="!props.access">
    <MemberSheet v-if="!props.picking" ref="sheet" :key="scopeKey" @removed="treeRevision++; organizationChanged()" @revoked="revoked = true" />
    <section v-if="revoked" class="fx-work">
      <FxAlert type="error" role="alert">
        Нет доступа в текущей рабочей области.
        <FxButton size="small" @click="revoked = false; treeRevision++">Повторить</FxButton>
      </FxAlert>
    </section>
    <CompanyTree v-else :key="scopeKey + '-' + treeRevision" :picking="props.picking" @changed="organizationChanged" @confirmed="emit('selectionConfirmed', $event)">
      <template #member="{ person, department }">
        <FxButton v-if="sheet" text :aria-label="'Карточка ' + person.full_name" @click="sheet?.open($event, person, department)">
          {{ person.full_name }}
        </FxButton>
        <template v-else>{{ person.full_name }}</template>
      </template>
    </CompanyTree>
  </template>
  <section v-else class="fx-work">
    <header class="bar">
      <h1>Доступ и роли</h1>
      <FxButton
        v-if="!accessDenied && can('org.users.manage') && can('access.assignments.manage')"
        type="primary"
        @click="start"
        ><template #icon><FxIcon name="plus" /></template>Добавить сотрудника</FxButton
      >
      <FxSearchInput v-if="!accessDenied && state" v-model="search" placeholder="Найти сотрудника" />
      <FxSelect
        v-if="!accessDenied && state && departmentOptions.length"
        v-model:value="departmentFilter"
        aria-label="Отдел"
        clearable
        :options="departmentOptions"
        placeholder="Все отделы"
        style="min-width: 180px"
      />
      <FxSelect
        v-if="!accessDenied && state && roleFilterOptions.length"
        v-model:value="roleFilter"
        aria-label="Фильтр по роли"
        clearable
        :options="roleFilterOptions"
        placeholder="Все роли"
        style="min-width: 180px"
      />
    </header>
    <AccessInspector v-if="!accessDenied" :key="scopeKey" @changed="refresh('access')" @revoked="revoked = true" />
    <FxAlert v-if="accessDenied" type="error" role="alert">
      Нет доступа в текущей рабочей области.
      <FxButton size="small" @click="revoked = false; retry()">Повторить</FxButton>
    </FxAlert>
    <FxAlert v-else-if="!state && error" type="error" role="alert">
      {{ error }}
      <FxButton size="small" @click="retry()">Повторить</FxButton>
    </FxAlert>
    <FxAlert v-else-if="state && error && !modal" type="error" role="alert">{{ error }}</FxAlert>
    <div v-if="state && !accessDenied" class="stack">
      <div class="surface pad stack">
        <div class="row">
          <FxIcon name="shield" />
          <h3>{{ shell.bootstrap?.context.active_role_name }}</h3>
          <FxTag type="info" round>{{
            state?.all_projects ? 'Все проекты' : 'Только свои проекты'
          }}</FxTag>
        </div>
        <p>
          Права действуют для активной роли. Доступ к отдельному проекту можно назначить в
          <NuxtLink to="/work/projects">списке участников</NuxtLink>.
        </p>
        <p>
          Исключение из компании, перевод между отделами и приглашения доступны в разделе
          <NuxtLink to="/admin/organization">Структура компании</NuxtLink>.
        </p>
      </div>
      <div v-if="roleMatrix.length" class="surface pad stack" aria-label="Матрица прав по ролям">
        <div class="row">
          <h3>Матрица прав по ролям</h3>
          <FxButton v-if="roleFilter" size="small" text @click="roleFilter = null">Показать все роли</FxButton>
        </div>
        <div class="scroll">
          <FxTable :bordered="false" size="small" style="white-space: nowrap">
            <thead>
              <tr>
                <th>Роль</th>
                <th>Назначений</th>
                <th>Все проекты</th>
                <th>Чат</th>
                <th>Задачи на проверку</th>
                <th>Файлы</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="item in roleMatrix" :key="item.id">
                <td>
                  <FxButton
                    text
                    :type="roleFilter === item.id ? 'primary' : undefined"
                    :aria-pressed="roleFilter === item.id"
                    @click="roleFilter = roleFilter === item.id ? null : item.id"
                  >{{ item.name }}</FxButton>
                </td>
                <td>{{ item.total }}</td>
                <td>{{ item.allProjects }} / {{ item.total }}</td>
                <td>{{ item.chatWrite }} / {{ item.total }}</td>
                <td>{{ item.taskSubmit }} / {{ item.total }}</td>
                <td>{{ item.diskWrite }} / {{ item.total }}</td>
              </tr>
            </tbody>
          </FxTable>
        </div>
      </div>
      <div class="surface scroll">
        <FxTable :bordered="false" style="white-space: nowrap">
          <thead>
            <tr>
              <th>Сотрудник</th>
              <th>Отделы</th>
              <th>Роли</th>
              <th>Проекты</th>
              <th>Доступ</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="u in employees" :key="u.id">
              <td>
                <div class="row">
                  <FxAvatar :name="u.name" />{{ u.name }}
                  <small v-if="u.id === state?.actor">Вы</small>
                </div>
              </td>
              <td>
                {{ index.departments.get(u.id)?.join(', ') || '—' }}
              </td>
              <td>
                <div class="row">
                  <FxTag v-for="r in rolesFor(u.id)" :key="r.id" type="info" size="small" round>{{
                    r.name
                  }}</FxTag>
                </div>
              </td>
              <td>
                {{
                  rolesFor(u.id).some(
                    (r) => r.all_projects || ['company_admin', 'company_owner'].includes(r.code),
                  )
                    ? 'Все'
                    : (index.projects.get(u.id) ?? 0)
                }}
              </td>
              <td>
                <FxButton
                  text
                  type="primary"
                  v-if="editable(u.id)"
                  @click="edit(u.id, rolesFor(u.id)[0]?.role_id || '')"
                >
                  Настроить</FxButton
                ><small v-else>Защищённая запись</small>
              </td>
            </tr>
          </tbody>
        </FxTable>
        <FxEmpty
          v-if="!employees?.length"
          class="empty"
          :description="state ? 'Сотрудники не найдены' : 'Загрузка…'"
        >
          <template v-if="search.trim() || departmentFilter || roleFilter" #extra>
            <FxButton size="small" @click="resetFilters">Сбросить фильтры</FxButton>
          </template>
        </FxEmpty>
      </div>
    </div>
    <FxSheet
      v-if="!accessDenied"
      :busy="busy"
      :show="visible"
      :title="modal === 'employee' ? 'Новый сотрудник' : name(selected)"
      @close="close"
      @after-leave="clearForm"
    >
      <FxForm :disabled="busy" @submit.prevent="save()">
        <template v-if="modal === 'employee'">
          <FxFormItem label="Имя и фамилия" required>
            <FxTextField
              v-model:value="form.name"
              autofocus
              placeholder="Анна Петрова"
              :input-props="{ 'aria-label': 'Имя и фамилия' }"
              :maxlength="140"
            />
          </FxFormItem>
          <FxFormItem label="Электронная почта" required>
            <FxTextField
              v-model:value="form.email"
              placeholder="name@company.ru"
              :input-props="{
                type: 'email',
                required: true,
                autocomplete: 'off',
                'aria-label': 'Электронная почта',
              }"
              :maxlength="254"
            />
          </FxFormItem>
          <FxFormItem label="Пароль для локального входа" required>
            <FxTextField
              v-model:value="form.password"
              type="password"
              show-password-on="click"
              :input-props="{
                'aria-label': 'Пароль для локального входа',
                autocomplete: 'new-password',
              }"
              placeholder="От 12 символов"
              :maxlength="120"
            />
          </FxFormItem>
          <FxText depth="3"
            >Будет создана локальная учётная запись с ролью «Сотрудник». Письмо не
            отправляется.</FxText
          >
        </template>
        <template v-else-if="modal === 'assignment'">
          <FxFormItem label="Роль" required
            ><FxSelect
              :value="role || null"
              aria-label="Роль"
              :options="roleOptions"
              placeholder="Выберите роль"
              @update:value="edit(selected, $event)"
          /></FxFormItem>
          <FxFlex vertical :size="12">
            <FxFlex align="center" justify="space-between"
              ><span>Доступ ко всем проектам компании</span
              ><FxSwitch
                v-model:value="rights.all_projects"
                aria-label="Доступ ко всем проектам компании"
            /></FxFlex>
            <FxText v-if="!rights.all_projects" depth="3"
              >Сотрудник видит только те проекты, в которых участвует.</FxText
            >
            <FxDivider style="margin: 4px 0" />
            <h3>Дополнительные права</h3>
            <FxCheckbox v-model:checked="rights.chat_write">Отправлять сообщения</FxCheckbox>
            <FxCheckbox v-model:checked="rights.task_submit"
              >Передавать свои задачи на проверку</FxCheckbox
            >
            <FxCheckbox v-model:checked="rights.disk_write"
              >Создавать папки и загружать файлы</FxCheckbox
            >
            <FxText depth="3"
              >Дополнительные права расширяют базовые права роли в компании и доступных
              проектах.</FxText
            >
          </FxFlex>
        </template>
        <FxAlert v-if="discardConfirm" type="warning" role="alert">
          <div class="stack">
            <span>Есть несохранённые изменения. Закрыть форму без сохранения?</span>
            <div class="row">
              <FxButton :disabled="busy" @click="discardConfirm = false">Продолжить</FxButton>
              <FxButton type="error" :disabled="busy" @click="forceClose">Закрыть без сохранения</FxButton>
            </div>
          </div>
        </FxAlert>
        <FxAlert v-if="error" type="error" role="alert">
          <div class="row">
            <span>{{ error }}</span>
            <FxButton v-if="!accessDenied" size="small" :disabled="busy || !valid" @click="save()">Повторить</FxButton>
          </div>
        </FxAlert>
        <FxFlex justify="end" style="margin-top: 20px">
          <FxButton :disabled="busy" @click="close">Отмена</FxButton>
          <FxButton type="primary" attr-type="submit" :disabled="busy || !valid" :loading="busy">{{
            modal === 'assignment'
              ? 'Сохранить'
              : 'Создать'
          }}</FxButton>
        </FxFlex>
      </FxForm>
    </FxSheet>
  </section>
</template>
