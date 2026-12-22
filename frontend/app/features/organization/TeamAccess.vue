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
import { computed, ref, reactive, watch } from 'vue'
import { useListRoute } from '~/composables/useListRoute'
import { useWorkspace } from '~/composables/useWorkspace'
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
const { api, state, run, can, busy, error, refresh, name } = useWorkspace(props.access ? { view: 'team' } : null)
const modal = ref<'employee' | 'assignment'>()
const visible = ref(false)
const selected = ref('')
const { search } = useListRoute()
const form = reactive({ name: '', email: '', password: '', operation: '' })
const role = ref('')
const rights = reactive({
  chat_write: true,
  disk_write: false,
  all_projects: false,
  task_submit: true,
})
const index = computed(() => {
  const data = state.value
  const departments = new Map<string, string[]>()
  const projects = new Map<string, number>()
  for (const d of data?.departments ?? []) {
    for (const id of d.members) {
      if (!departments.has(id)) departments.set(id, [])
      departments.get(id)!.push(d.name)
    }
  }
  for (const p of data?.projects ?? []) {
    for (const id of p.members) projects.set(id, (projects.get(id) ?? 0) + 1)
  }
  return {
    departments,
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
const employees = computed(() =>
  state.value?.users.filter((u) =>
    u.name.toLowerCase().includes(search.value.trim().toLowerCase()),
  ),
)
const assigned = computed(() => rolesFor(selected.value).find((r) => r.role_id === role.value))
let savedRights = ''
function mayDiscard() {
  if (!visible.value) return true
  if (busy.value) return false
  const modified =
    modal.value === 'assignment'
      ? JSON.stringify(rights) !== savedRights
      : Boolean(
          form.name.trim() || form.email.trim() || form.password,
        )
  return !modified || window.confirm('Закрыть форму без сохранения изменений?')
}
onBeforeRouteLeave(mayDiscard)
function close() {
  if (mayDiscard()) visible.value = false
}
function clearForm() {
  modal.value = undefined
  Object.assign(form, { name: '', email: '', password: '', operation: '' })
}
function start() {
  clearForm()
  form.operation = crypto.randomUUID()
  modal.value = 'employee'
  visible.value = true
}
function edit(id: string, roleId: string) {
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
watch(() => session.contextEpoch, () => {
  revoked.value = false
  visible.value = false
  selected.value = role.value = savedRights = ''
  clearForm()
}, { flush: 'sync' })
function save() {
  if (!valid.value || (modal.value === 'assignment' && !assigned.value)) return
  void run(async () => {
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
    visible.value = false
    await refresh('access')
  })
}
</script>
<template>
  <template v-if="!props.access">
    <MemberSheet v-if="!props.picking" ref="sheet" :key="session.contextEpoch" @removed="treeRevision++" @revoked="revoked = true" />
    <section v-if="revoked" class="fx-work">
      <FxAlert type="error" role="alert">
        Нет доступа в текущей рабочей области.
        <FxButton size="small" @click="revoked = false; treeRevision++">Повторить</FxButton>
      </FxAlert>
    </section>
    <CompanyTree v-else :key="session.contextEpoch + '-' + treeRevision" :picking="props.picking" @confirmed="emit('selectionConfirmed', $event)">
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
        v-if="can('org.users.manage') && can('access.assignments.manage')"
        type="primary"
        @click="start"
        ><template #icon><FxIcon name="plus" /></template>Добавить сотрудника</FxButton
      >
      <FxSearchInput v-if="state" v-model="search" placeholder="Найти сотрудника" />
    </header>
    <AccessInspector :key="session.contextEpoch" @changed="refresh('access')" />
    <FxAlert v-if="state && error && !modal" type="error" role="alert">{{ error }}</FxAlert>
    <div v-if="state" class="stack">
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
        />
      </div>
    </div>
    <FxSheet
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
        <FxAlert v-if="error" type="error" role="alert">{{ error }}</FxAlert>
        <FxFlex justify="end" style="margin-top: 20px">
          <FxButton :disabled="busy" @click="close">Отмена</FxButton>
          <FxButton type="primary" attr-type="submit" :disabled="!valid" :loading="busy">{{
            modal === 'assignment'
              ? 'Сохранить'
              : 'Создать'
          }}</FxButton>
        </FxFlex>
      </FxForm>
    </FxSheet>
  </section>
</template>
