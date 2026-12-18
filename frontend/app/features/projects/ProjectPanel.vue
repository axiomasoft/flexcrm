<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { computed, onScopeDispose, ref, shallowRef } from 'vue'
import { FxFlex, FxSelect, FxSpin, FxTag, FxText } from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import { getApiClient } from '~/core/api/clientSingleton'
import { unavailable, type CellResult } from '~/core/api/cellTransport'
import type { PanelProps } from '~/core/contracts/panel'
import { ApiError } from '~/core/contracts/problem.contracts'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

type Project = CellResult<'projects.project.get'>['data']
const props = defineProps<PanelProps>()
const emit = defineEmits<{ close: []; afterLeave: [] }>()
const panels = usePanelStackStore()
const session = useSessionStore()
const shell = useShellStore()
const context = session.contextHeaders
function client() {
  const call = getApiClient().call
  if (!call) throw unavailable()
  return call
}
const { data: project, error: readError, refetch, isFetching } = useQuery<Project>({
  queryKey: [...session.queryScope, 'workspace', 'projects.project.get', props.id],
  queryFn: async ({ signal }) => (await client()('projects.project.get', { id: props.id }, context, signal)).data,
  staleTime: 1000,
  retry: false,
  refetchInterval: (query) => query.state.data?.provisioning_state === 'provisioning' || query.state.data?.fence_pending ? 5000 : false,
})
const busy = ref(false)
const message = ref('')
const error = ref('')
const confirming = ref(false)
const candidate = ref<string | null>(null)
const rosterQuery = ref('')
const pending = shallowRef<() => Promise<unknown>>()
const states = { provisioning: 'Подготовка', degraded: 'Требуется проверка', ready: 'Готово' }
const spaces = { drive: 'Диск', chat: 'Общий чат', feed: 'Группа' }
const roles = { project_member: 'Участник', project_owner: 'Руководитель', project_moderator: 'Модератор', external_guest: 'Гость' }
const routes = computed(() => shell.sidebarEntries.flatMap((item) => [item.route,
  ...item.children?.map((child) => child.route) ?? [], ...item.top_menu?.map((tab) => tab.route) ?? []]))
const calendar = computed(() => routes.value.find((path) => path === '/calendar' || path === '/work/calendar'))
const feed = computed(() => routes.value.find((path) => path === '/feed' || path === '/work/feed'))
const can = (capability: NonNullable<Project['capabilities']>[number]) =>
  !readError.value && !context.signal.aborted && project.value?.capabilities?.includes(capability)
const mutable = computed(() => can('manage') && project.value?.status === 'active' && !project.value.fence_pending)
const { data: people, error: peopleError } = useQuery({
  queryKey: computed(() => [...session.queryScope, 'project-members', props.id, rosterQuery.value]),
  queryFn: ({ signal }) => client()('org.users.index', { q: rosterQuery.value, limit: 100 }, context, signal),
  enabled: computed(() => !!project.value?.memberRefs && props.show), retry: false,
})
const choices = computed(() => people.value?.data.flatMap((p) =>
  p.id && p.full_name && p.status === 'active' && !project.value?.memberRefs?.some((m) => m.userId === p.id)
    ? [{ label: p.full_name, value: p.id }] : []) ?? [])
onScopeDispose(panels.beforeClose({ kind: 'project', id: props.id }, () => !busy.value))

async function run(command: () => Promise<unknown>) {
  if (busy.value || context.signal.aborted) return
  pending.value = command
  busy.value = true
  error.value = message.value = ''
  try {
    await command()
    pending.value = undefined
    confirming.value = false
    candidate.value = null
    message.value = 'Команда принята.'
  } catch (e) {
    if (e instanceof ApiError && [403, 404, 409, 422].includes(e.status)) {
      pending.value = undefined
      error.value = e.status === 409 ? 'Проект изменился. Проверьте обновлённые данные.' : 'Изменение недоступно.'
    } else error.value = 'Изменение ещё не подтверждено. Повторите исходную команду.'
  } finally {
    if (!context.signal.aborted) await refetch()
    busy.value = false
  }
}
function update(fields: { status?: 'archived'; visibility?: Project['visibility']; retryOperationId?: string }) {
  const expectedVersion = project.value?.version
  if (!expectedVersion || !mutable.value) return
  const headers = { ...context, idempotencyKey: crypto.randomUUID() }
  void run(() => client()('projects.project.update', { id: props.id, expectedVersion, ...fields }, headers))
}
function member(userId: string, action: 'add' | 'join' | 'remove' | 'upsert', role: 'project_member' | 'project_moderator' | 'external_guest' = 'project_member') {
  const expectedVersion = project.value?.version
  if (!expectedVersion || !can(action === 'join' ? 'join' : 'members')) return
  const headers = { ...context, idempotencyKey: crypto.randomUUID() }
  void run(() => client()('projects.project.change_membership', { id: props.id, userId, action, role, expectedVersion }, headers))
}
</script>

<template>
  <FxSheet :show="show" :title="project?.name ?? 'Проект'" :busy="busy" :width="1040" @close="emit('close')" @after-leave="emit('afterLeave')">
    <FxAlert v-if="readError" type="error" role="alert">Проект недоступен. <FxButton text @click="refetch()">Обновить</FxButton></FxAlert>
    <template v-else-if="project">
      <FxFlex align="center">
        <FxTag>{{ project.code }}</FxTag>
        <FxTag v-if="project.status === 'archived'" type="warning">В архиве</FxTag>
        <FxText>{{ project.visibility === 'private' ? 'Только участники' : 'Открытый проект' }}</FxText>
        <FxButton text :loading="isFetching" @click="refetch()">Обновить</FxButton>
      </FxFlex>
      <nav class="tabs" aria-label="Разделы проекта">
        <NuxtLink v-if="can('files') && project.status === 'active' && !project.fence_pending && project.provisioning_state === 'ready' && project.resources?.drive === 'ready' && project.drive_id"
          :to="{ path: '/drive/files', query: { workspace: session.activeAccountId || undefined, company: session.activeCompanyId || undefined, drive: project.drive_id } }">Открыть папку</NuxtLink>
        <FxButton text @click="emit('close')">К списку</FxButton>
        <NuxtLink v-if="can('tasks')" :to="{ path: '/work/tasks', query: { project: project.id } }">Задачи</NuxtLink>
        <NuxtLink v-if="can('chat') && project.chat_space_id" :to="{ path: '/messenger/chats', query: { kind: 'channel', chat: project.chat_space_id } }">Чат проекта</NuxtLink>
        <NuxtLink v-if="can('feed') && project.feed_group_id && feed" :to="{ path: feed, query: { group: project.feed_group_id } }">Лента</NuxtLink>
        <NuxtLink v-if="project.memberRefs && calendar" :to="{ path: calendar, query: { project: project.id } }">Календарь</NuxtLink>
      </nav>
      <FxAlert v-if="project.fence_pending" type="warning">Проверяем изменение доступа. Новые записи временно закрыты.</FxAlert>
      <FxAlert v-if="error" type="error" role="alert">{{ error }}</FxAlert>
      <FxButton v-if="pending && !busy" @click="run(pending)">Повторить команду</FxButton>
      <FxText v-if="message" role="status">{{ message }}</FxText>
      <div class="columns">
        <section class="stack">
          <h3>О проекте</h3>
          <strong v-if="project.goal">{{ project.goal }}</strong>
          <p v-if="project.description">{{ project.description }}</p>
          <FxText v-if="project.startsOn || project.endsOn">{{ project.startsOn || 'Без даты начала' }} — {{ project.endsOn || 'Без срока' }}</FxText>
          <FxFlex><FxTag v-for="tag in project.tags" :key="tag">{{ tag }}</FxTag></FxFlex>
          <h3>Подготовка рабочих областей</h3>
          <div v-for="(label, kind) in spaces" :key="kind" class="row">
            <span class="wide">{{ label }}</span>
            <code v-if="kind === 'drive' && can('files') && project.resources?.drive === 'ready' && project.drive_id">ID диска {{ project.drive_id }}</code>
            <FxTag v-if="project.resources" :type="project.resources[kind] === 'ready' ? 'success' : 'default'">{{ states[project.resources[kind]] }}</FxTag>
          </div>
          <FxButton v-if="mutable && project.provisioning_state === 'degraded' && project.operation_id && !pending"
            @click="update({ retryOperationId: project.operation_id })">Повторить подготовку</FxButton>
          <template v-if="mutable && project.provisioning_state === 'ready' && !pending">
            <h3>Настройки</h3>
            <FxButton @click="update({ visibility: project.visibility === 'private' ? 'internal_company' : 'private' })">
              {{ project.visibility === 'private' ? 'Открыть для компании' : 'Оставить доступ участникам' }}
            </FxButton>
            <FxButton v-if="!confirming" @click="confirming = true">В архив</FxButton>
            <template v-else>
              <FxText>Новые задачи, сообщения, файлы и приглашения будут недоступны.</FxText>
              <FxFlex><FxButton @click="confirming = false">Отмена</FxButton>
                <FxButton type="warning" @click="update({ status: 'archived' })">Архивировать проект</FxButton></FxFlex>
            </template>
          </template>
        </section>
        <section class="stack">
          <h3>Команда</h3>
          <FxButton v-if="can('join') && session.identity && !pending" type="primary" @click="member(session.identity.id, 'join')">Вступить</FxButton>
          <FxAlert v-if="peopleError" type="warning">Справочник недоступен.</FxAlert>
          <div v-for="m in project.memberRefs" :key="m.userId" class="row">
            <span class="wide">{{ people?.data.find((p) => p.id === m.userId)?.full_name || (session.identity?.id === m.userId ? 'Вы' : 'Сотрудник') }}</span>
            <FxTag size="small">{{ roles[m.role] }}</FxTag>
            <template v-if="can('members') && m.role !== 'project_owner' && !pending && people?.data.some((p) => p.id === m.userId && p.full_name)">
              <FxButton v-if="m.role !== 'external_guest'" text @click="member(m.userId, 'upsert', m.role === 'project_member' ? 'project_moderator' : 'project_member')">
                {{ m.role === 'project_member' ? 'В модераторы' : 'Снять роль' }}
              </FxButton>
              <FxButton text type="error" @click="member(m.userId, 'remove', m.role)">Убрать</FxButton>
            </template>
          </div>
          <template v-if="can('members') && !pending">
            <FxSelect v-model:value="candidate" filterable remote clearable :options="choices" placeholder="Найти сотрудника" @search="rosterQuery = $event" />
            <FxButton :disabled="!candidate" @click="candidate && member(candidate, 'add')">Добавить в проект</FxButton>
          </template>
        </section>
      </div>
    </template>
    <FxSpin v-else />
  </FxSheet>
</template>

<style scoped>
.tabs { display: flex; flex-wrap: wrap; gap: 20px; align-items: center; }
.columns { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 360px), 1fr)); gap: 32px; }
.columns section { overflow-wrap: anywhere; min-width: 0; }
.row { flex-wrap: wrap; }
h3 { margin: 12px 0 0; }
</style>
