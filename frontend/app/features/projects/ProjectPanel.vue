<script lang="ts">
import type { ProjectQuickLink } from './projectList'

// Keep the last visited section link per tenant/company + project in memory so
// navigating to a linked module and returning restores the highlighted tab
// without writing to history.state (owned by panelStack) or cross-scope storage.
const rememberedTabs = new Map<string, ProjectQuickLink['key']>()

// Retain uncertain commands across panel remounts only within the same session scope.
type ProjectCommand = { execute: () => Promise<unknown>; label: string }
const commandsByScope = new WeakMap<readonly unknown[], Map<string, ProjectCommand>>()
</script>

<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { computed, onScopeDispose, reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import {
  FxDropdown,
  FxFlex,
  FxInput,
  FxSelect,
  FxSpin,
  FxTag,
  FxText,
  useMessage,
  type DropdownOption,
} from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxAvatar from '~/components/ui/FxAvatar.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import { getApiClient } from '~/core/api/clientSingleton'
import { unavailable, type CellResult } from '~/core/api/cellTransport'
import type { PanelProps } from '~/core/contracts/panel'
import { ApiError } from '~/core/contracts/problem.contracts'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'
import {
  buildProjectLinks,
  canOpenProjectDrive,
  projectActivityMeta,
  projectCoverInitials,
  projectDriveStatusHint,
  projectVisibilityLabel,
  resolveProjectRoutes,
} from './projectList'
import {
  canRetryProjectProvisioning,
  formatProjectMutationError,
  formatProjectSpaceStatus,
  isProjectMember,
  PROJECT_ROLE_LABELS,
  PROJECT_ROLE_OPTIONS,
  PROJECT_SPACE_LABELS,
  projectFailedSpaces,
  projectVisibilityConsequence,
  roleHint,
  type ProjectMemberRole,
  type ProjectSpaceKey,
} from './projectMembers'

type Project = CellResult<'projects.project.get'>['data']
type TabKey = ProjectQuickLink['key']

const TEAM_FILTER_THRESHOLD = 8
const TEAM_PREVIEW_LIMIT = 12
const MOBILE_PRIMARY_TABS: readonly TabKey[] = ['files', 'tasks', 'chat']

const props = defineProps<PanelProps>()
const emit = defineEmits<{ close: []; afterLeave: [] }>()
const router = useRouter()
const panels = usePanelStackStore()
const session = useSessionStore()
const shell = useShellStore()
const toast = useMessage()
const context = session.contextHeaders

function client() {
  const call = getApiClient().call
  if (!call) throw unavailable()
  return call
}

const tabMemoryKey = computed(() =>
  JSON.stringify([session.queryScope.slice(0, -1), props.id]),
)

const { data: project, error: readError, refetch, isFetching } = useQuery<Project>({
  queryKey: computed(() => [...session.queryScope, 'workspace', 'projects.project.get', props.id]),
  queryFn: async ({ signal }) => (await client()('projects.project.get', { id: props.id }, context, signal)).data,
  staleTime: 1000,
  retry: false,
  refetchInterval: (query) => query.state.data?.provisioning_state === 'provisioning' || query.state.data?.fence_pending ? 5000 : false,
})

const busy = ref(false)
const message = ref('')
const error = ref('')
const errorNeedsRefresh = ref(false)
const confirming = ref(false)
const confirmingVisibility = ref<'private' | 'internal_company' | null>(null)
type MemberConfirmation = { userId: string; role: ProjectMemberRole; version: number; roster: string }
const roleEditor = ref<MemberConfirmation & { nextRole: ProjectMemberRole } | null>(null)
const removingMember = ref<MemberConfirmation | null>(null)
const candidate = ref<string | null>(null)
const inviteRole = ref<ProjectMemberRole>('project_member')
const rosterQuery = ref('')
const teamFilter = ref('')
const showAllMembers = ref(false)
const lastTab = ref<TabKey | null>(rememberedTabs.get(tabMemoryKey.value) ?? null)
const commands = computed(() => {
  const scope = session.queryScope
  let entries = commandsByScope.get(scope)
  if (!entries) {
    entries = reactive(new Map<string, ProjectCommand>())
    commandsByScope.set(scope, entries)
  }
  return entries
})
const pending = computed(() => commands.value.get(props.id))
const peopleById = reactive(new Map<string, string>())

function resetLocalState() {
  confirming.value = false
  confirmingVisibility.value = null
  roleEditor.value = null
  removingMember.value = null
  candidate.value = null
  inviteRole.value = 'project_member'
  rosterQuery.value = ''
  teamFilter.value = ''
  showAllMembers.value = false
  error.value = ''
  errorNeedsRefresh.value = false
  message.value = ''
  peopleById.clear()
  lastTab.value = rememberedTabs.get(tabMemoryKey.value) ?? null
}

watch(() => props.id, resetLocalState)
watch(() => session.queryScope, resetLocalState)

const spaceKeys: readonly ProjectSpaceKey[] = ['drive', 'chat', 'feed']
const spaces = PROJECT_SPACE_LABELS
const roles = PROJECT_ROLE_LABELS

const projectRoutes = computed(() => resolveProjectRoutes(shell.sidebarEntries))
const can = (capability: NonNullable<Project['capabilities']>[number]) =>
  !readError.value && !context.signal.aborted && project.value?.capabilities?.includes(capability) === true
const mutable = computed(() => can('manage') && project.value?.status === 'active' && !project.value.fence_pending)

const isForbiddenRead = computed(() => readError.value instanceof ApiError && readError.value.status === 403)
const isNotFoundRead = computed(() => readError.value instanceof ApiError && readError.value.status === 404)
const readErrorMessage = computed(() => {
  if (isForbiddenRead.value) return 'Нет доступа к проекту. Чужие данные скрыты.'
  if (isNotFoundRead.value) return 'Проект не найден или был удалён.'
  return 'Проект недоступен.'
})

const { data: people, error: peopleError } = useQuery({
  queryKey: computed(() => [...session.queryScope, 'project-members', props.id, rosterQuery.value]),
  queryFn: ({ signal }) => client()('org.users.index', { q: rosterQuery.value, limit: 100 }, context, signal),
  enabled: computed(() => !!project.value?.memberRefs && props.show && !readError.value),
  retry: false,
})

watch(people, (result) => {
  for (const person of result?.data ?? []) {
    const name = person.full_name?.trim()
    if (person.id && name) peopleById.set(person.id, name)
  }
}, { immediate: true })

function memberDisplayName(userId: string): string {
  return peopleById.get(userId) ??
    (session.identity?.id === userId ? session.identity.fullName || 'Вы' : 'Сотрудник')
}

const ownerName = computed(() => {
  const ownerId = project.value?.owner_id
  if (!ownerId) return 'Не указан'
  if (ownerId === session.identity?.id) return session.identity.fullName || 'Вы'
  return peopleById.get(ownerId) ?? 'Руководитель'
})

const choices = computed(() => people.value?.data.flatMap((p) =>
  p.id && p.full_name && p.status === 'active'
    && p.id !== project.value?.owner_id
    && !isProjectMember(project.value, p.id)
    ? [{ label: p.full_name, value: p.id }] : []) ?? [])

const candidateAlreadyInTeam = computed(() =>
  Boolean(candidate.value && (candidate.value === project.value?.owner_id || isProjectMember(project.value, candidate.value))),
)

const failedSpaces = computed(() => projectFailedSpaces(project.value))
const canRetryProvisioning = computed(() => canRetryProjectProvisioning(project.value, mutable.value))
const nextVisibilityTarget = computed<'private' | 'internal_company'>(() =>
  project.value?.visibility === 'private' ? 'internal_company' : 'private',
)
const isReadOnlyMember = computed(() =>
  Boolean(project.value && project.value.status === 'active' && !project.value.fence_pending && project.value.memberRefs && !can('members') && !can('join')),
)

const navLinks = computed<ProjectQuickLink[]>(() => {
  if (!project.value || readError.value || context.signal.aborted) return []
  return buildProjectLinks(project.value, {
    accountId: session.activeAccountId,
    companyId: session.activeCompanyId,
    feedRoute: projectRoutes.value.feedRoute,
    calendarRoute: projectRoutes.value.calendarRoute,
  })
})

const driveReady = computed(() => Boolean(project.value && !readError.value && !context.signal.aborted && canOpenProjectDrive(project.value)))
const driveHint = computed(() => {
  const current = project.value
  if (!current) return ''
  if (current.provisioning_state === 'degraded' && !current.capabilities?.includes('files')) {
    return 'Сбой подготовки рабочих областей'
  }
  return projectDriveStatusHint(current)
})

const primaryLinks = computed(() => {
  const primary = navLinks.value.filter((link) => MOBILE_PRIMARY_TABS.includes(link.key))
  const activeOverflow = lastTab.value && !MOBILE_PRIMARY_TABS.includes(lastTab.value)
    ? navLinks.value.find((link) => link.key === lastTab.value)
    : undefined
  return activeOverflow ? [...primary, activeOverflow] : primary
})

const overflowLinks = computed(() => {
  const shown = new Set(primaryLinks.value.map((link) => link.key))
  return navLinks.value.filter((link) => !shown.has(link.key))
})

const overflowMenuOptions = computed<DropdownOption[]>(() =>
  overflowLinks.value.map((link) => ({ key: link.key, label: link.label })),
)

const headerMenuOptions = computed<DropdownOption[]>(() => {
  const options: DropdownOption[] = []
  if (driveReady.value) {
    options.push({ key: 'drive', label: 'Открыть папку' })
  }
  options.push(
    { key: 'copy', label: 'Копировать ссылку' },
    { type: 'divider', key: 'divider-back' },
    { key: 'list', label: 'К списку' },
  )
  return options
})

const hasOverviewDetails = computed(() => {
  const p = project.value
  if (!p) return false
  return Boolean(p.goal || p.description || p.startsOn || p.endsOn || p.tags?.length)
})

const isRestrictedAccess = computed(() => {
  const p = project.value
  if (!p) return false
  return !p.memberRefs && (!p.capabilities || p.capabilities.length === 0)
})

const totalMembers = computed(() => project.value?.memberRefs?.length ?? 0)
const showTeamFilter = computed(() => totalMembers.value > TEAM_FILTER_THRESHOLD)

const filteredMembers = computed(() => {
  const list = project.value?.memberRefs ?? []
  const query = teamFilter.value.trim().toLocaleLowerCase()
  if (!query) return list
  return list.filter((member) => {
    const name = memberDisplayName(member.userId).toLocaleLowerCase()
    const roleLabel = roles[member.role].toLocaleLowerCase()
    return name.includes(query) || roleLabel.includes(query)
  })
})

const canCollapseTeam = computed(() => !teamFilter.value.trim() && filteredMembers.value.length > TEAM_PREVIEW_LIMIT)
const visibleMembers = computed(() => {
  if (showAllMembers.value || teamFilter.value.trim()) return filteredMembers.value
  return filteredMembers.value.slice(0, TEAM_PREVIEW_LIMIT)
})
const hiddenMembersCount = computed(() => Math.max(0, filteredMembers.value.length - visibleMembers.value.length))

const notificationsLabel = computed(() => {
  if (project.value?.switches?.notifications === false) return 'Выключены'
  if (project.value?.switches?.notifications === true) return 'Включены'
  return 'По умолчанию'
})

const notificationsTagType = computed<'default' | 'success'>(() =>
  project.value?.switches?.notifications === false ? 'default' : 'success',
)

const activityMeta = computed(() => (project.value ? projectActivityMeta(project.value) : null))

function rememberTab(key: TabKey) {
  lastTab.value = key
  rememberedTabs.set(tabMemoryKey.value, key)
}

function handleOverflowSelect(key: string | number) {
  const target = navLinks.value.find((link) => link.key === String(key))
  if (!target) return
  rememberTab(target.key)
  void router.push(target.to)
}

async function copyProjectLink() {
  if (!project.value) return
  const resolved = router.resolve({
    path: '/work/projects',
    query: {
      workspace: session.activeAccountId || undefined,
      company: session.activeCompanyId || undefined,
      project: project.value.id,
    },
  })
  const href = typeof window !== 'undefined' ? new URL(resolved.href, window.location.origin).href : resolved.href
  try {
    await navigator.clipboard.writeText(href)
    toast.success('Ссылка скопирована')
  } catch {
    toast.info('Не удалось скопировать ссылку')
  }
}

function handleHeaderMenu(key: string | number) {
  const action = String(key)
  if (action === 'drive') {
    const driveLink = navLinks.value.find((link) => link.key === 'files')
    if (driveLink) {
      rememberTab('files')
      void router.push(driveLink.to)
    }
    return
  }
  if (action === 'copy') {
    void copyProjectLink()
    return
  }
  if (action === 'list') {
    emit('close')
  }
}

onScopeDispose(panels.beforeClose({ kind: 'project', id: props.id }, () => !busy.value))

function closeSubDialogs() {
  confirming.value = false
  confirmingVisibility.value = null
  roleEditor.value = null
  removingMember.value = null
}

function rosterSnapshot(current: Project) {
  return JSON.stringify(current.memberRefs?.map(({ userId, role }) => [userId, role]) ?? [])
}

function memberConfirmation(userId: string, role: ProjectMemberRole): MemberConfirmation | null {
  const current = project.value
  if (!current?.version || !can('members') || pending.value || busy.value || !peopleById.has(userId)) return null
  if (!current.memberRefs?.some((m) => m.userId === userId && m.role === role)) return null
  return { userId, role, version: current.version, roster: rosterSnapshot(current) }
}

function openRoleEditor(userId: string, role: ProjectMemberRole) {
  const target = memberConfirmation(userId, role)
  if (target) roleEditor.value = { ...target, nextRole: role }
}

function openRemoveConfirm(userId: string, role: ProjectMemberRole) {
  removingMember.value = memberConfirmation(userId, role)
}

function stillCurrent(target: MemberConfirmation) {
  const current = project.value
  if (
    current?.version === target.version &&
    rosterSnapshot(current) === target.roster &&
    can('members') &&
    peopleById.has(target.userId)
  ) return true
  closeSubDialogs()
  error.value = 'Данные проекта изменились. Проверьте состав команды и подтвердите действие заново.'
  errorNeedsRefresh.value = false
  return false
}

watch(project, () => {
  const target = roleEditor.value ?? removingMember.value
  if (target && !busy.value) stillCurrent(target)
}, { deep: true })

function confirmRoleChange() {
  const editor = roleEditor.value
  if (!editor || editor.nextRole === editor.role || !stillCurrent(editor)) return
  member(editor.userId, 'upsert', editor.nextRole, `Смена роли: ${memberDisplayName(editor.userId)}`, editor.version)
}

function confirmMemberRemoval() {
  const target = removingMember.value
  if (!target || !stillCurrent(target)) return
  member(target.userId, 'remove', target.role, `Исключение: ${memberDisplayName(target.userId)}`, target.version)
}

function inviteSelectedMember() {
  if (!candidate.value || busy.value || pending.value) return
  if (candidateAlreadyInTeam.value) {
    error.value = 'Этот сотрудник уже состоит в проекте. Измените его роль в списке команды.'
    errorNeedsRefresh.value = false
    return
  }
  member(candidate.value, 'add', inviteRole.value, `Приглашение: ${memberDisplayName(candidate.value)}`)
}

async function run(command: () => Promise<unknown>, label = '') {
  if (busy.value || context.signal.aborted) return
  const entries = commands.value
  const id = props.id
  entries.set(id, { execute: command, label })
  busy.value = true
  error.value = ''
  errorNeedsRefresh.value = false
  message.value = ''
  try {
    await command()
    entries.delete(id)
    if (entries !== commands.value || id !== props.id) return
    closeSubDialogs()
    candidate.value = null
    inviteRole.value = 'project_member'
    message.value = 'Команда принята.'
  } catch (e) {
    const view = formatProjectMutationError(e)
    if (view.clearPending) entries.delete(id)
    if (entries !== commands.value || id !== props.id) return
    error.value = view.message
    errorNeedsRefresh.value = view.needsRefresh
    closeSubDialogs()
  } finally {
    if (!context.signal.aborted) await refetch()
    busy.value = false
  }
}

function update(fields: { status?: 'archived'; visibility?: Project['visibility']; retryOperationId?: string }, label = '') {
  const expectedVersion = project.value?.version
  if (!expectedVersion || !mutable.value) return
  const headers = { ...context, idempotencyKey: crypto.randomUUID() }
  const input = { id: props.id, expectedVersion, ...fields }
  void run(() => client()('projects.project.update', { ...input }, headers), label)
}

function member(
  userId: string,
  action: 'add' | 'join' | 'remove' | 'upsert',
  role: ProjectMemberRole = 'project_member',
  label = '',
  expectedVersion = project.value?.version,
) {
  if (!expectedVersion || !can(action === 'join' ? 'join' : 'members')) return
  if (action === 'add' && (userId === project.value?.owner_id || isProjectMember(project.value, userId))) {
    error.value = 'Этот сотрудник уже состоит в проекте. Измените его роль в списке команды.'
    errorNeedsRefresh.value = false
    return
  }
  const headers = { ...context, idempotencyKey: crypto.randomUUID() }
  const input = { id: props.id, userId, action, role, expectedVersion }
  void run(() => client()('projects.project.change_membership', { ...input }, headers), label)
}
</script>

<template>
  <FxSheet
    :show="show"
    :title="project?.name ?? 'Проект'"
    :busy="busy"
    :width="1040"
    variant="panel"
    class="project-sheet"
    @close="emit('close')"
    @after-leave="emit('afterLeave')"
  >
    <template v-if="project && !readError" #header-extra>
      <FxButton text size="small" :loading="isFetching" @click="refetch()">Обновить</FxButton>
      <FxDropdown trigger="click" placement="bottom-end" :options="headerMenuOptions" @select="handleHeaderMenu">
        <FxButton quaternary circle size="small" aria-label="Меню проекта" data-project-header-menu>
          <template #icon><FxIcon name="more" :size="18" /></template>
        </FxButton>
      </FxDropdown>
    </template>

    <div v-if="readError" class="project-error-state" data-project-state="restricted">
      <FxAlert type="error" role="alert">
        {{ readErrorMessage }}
      </FxAlert>
      <FxFlex align="center">
        <FxButton v-if="!isNotFoundRead" @click="refetch()">Обновить</FxButton>
        <FxButton text @click="emit('close')">К списку</FxButton>
      </FxFlex>
    </div>

    <template v-else-if="project">
      <header class="project-identity">
        <div class="project-cover" aria-hidden="true">{{ projectCoverInitials(project) }}</div>
        <div class="project-identity__body">
          <div class="project-identity__title-row">
            <h2 class="project-title" :title="project.name || project.code || 'Проект'">
              {{ project.name || project.code || 'Проект' }}
            </h2>
          </div>
          <div class="project-meta">
            <FxTag v-if="project.code" size="small">{{ project.code }}</FxTag>
            <FxTag
              size="small"
              :type="project.visibility === 'private' ? 'default' : 'info'"
              :data-visibility="project.visibility ?? 'internal_company'"
            >
              {{ projectVisibilityLabel(project) }}
            </FxTag>
            <FxTag v-if="project.status === 'archived'" size="small" type="warning" data-lifecycle="archived">
              В архиве
            </FxTag>
            <FxTag v-else-if="activityMeta && activityMeta.label !== 'Активен'" size="small" :type="activityMeta.type">
              {{ activityMeta.label }}
            </FxTag>
            <span class="project-owner" data-project-owner>
              <FxAvatar :name="ownerName" :size="20" />
              <span>{{ ownerName }}</span>
            </span>
          </div>
        </div>
      </header>

      <nav class="tabs" aria-label="Разделы проекта">
        <div class="tabs__desktop">
          <NuxtLink
            v-for="link in navLinks"
            :key="link.key"
            class="tabs__link"
            :class="{ 'tabs__link--active': lastTab === link.key, 'tabs__link--drive': link.key === 'files' }"
            :data-project-tab="link.key"
            :aria-current="lastTab === link.key ? 'page' : undefined"
            :to="link.to"
            @click="rememberTab(link.key)"
          >
            {{ link.label }}
          </NuxtLink>
        </div>

        <div class="tabs__mobile">
          <NuxtLink
            v-for="link in primaryLinks"
            :key="link.key"
            class="tabs__link"
            :class="{ 'tabs__link--active': lastTab === link.key, 'tabs__link--drive': link.key === 'files' }"
            :aria-current="lastTab === link.key ? 'page' : undefined"
            :data-project-tab-mobile="link.key"
            :to="link.to"
            @click="rememberTab(link.key)"
          >
            {{ link.label }}
          </NuxtLink>
          <FxDropdown
            v-if="overflowMenuOptions.length"
            trigger="click"
            placement="bottom-end"
            :options="overflowMenuOptions"
            @select="handleOverflowSelect"
          >
            <FxButton size="small" secondary data-project-tabs-more>
              Ещё
              <template #icon><FxIcon name="chevron-down" :size="14" /></template>
            </FxButton>
          </FxDropdown>
        </div>

        <FxButton text class="tabs__back" @click="emit('close')">К списку</FxButton>
        <span
          v-if="!driveReady && driveHint"
          class="tabs__unavailable"
          data-drive-status="unavailable"
        >
          Диск: {{ driveHint }}
        </span>
      </nav>

      <FxAlert v-if="project.status === 'archived'" type="warning" data-project-state="archived">
        Проект в архиве. Новые задачи, сообщения, файлы и приглашения недоступны — данные открыты только для чтения.
      </FxAlert>
      <FxAlert v-if="project.fence_pending" type="warning" data-fence-lock>
        Проверяем изменение доступа. Новые записи, смена видимости, архивация и изменение состава временно заблокированы.
      </FxAlert>
      <FxAlert v-if="isRestrictedAccess" type="info" data-access-notice="restricted">
        Ограниченный доступ: внутренние разделы и состав команды скрыты.
      </FxAlert>
      <FxAlert v-if="error" type="error" role="alert" data-mutation-error>
        {{ error }}
      </FxAlert>
      <FxFlex v-if="(pending && !busy) || (error && errorNeedsRefresh)" align="center" class="mutation-actions">
        <FxText v-if="pending?.label && !busy">{{ pending.label }}</FxText>
        <FxButton v-if="pending && !busy" type="primary" data-retry-command @click="run(pending.execute, pending.label)">
          Повторить команду
        </FxButton>
        <FxButton v-if="errorNeedsRefresh || (pending && !busy)" data-error-refresh :loading="isFetching" @click="refetch()">
          Обновить данные
        </FxButton>
      </FxFlex>
      <FxText v-if="message" role="status" data-mutation-status>{{ message }}</FxText>

      <div class="columns">
        <section class="stack" aria-label="Обзор проекта">
          <div class="block">
            <h3>О проекте</h3>
            <template v-if="hasOverviewDetails">
              <strong v-if="project.goal" class="project-goal">{{ project.goal }}</strong>
              <p v-if="project.description" class="project-description">{{ project.description }}</p>
              <FxText v-if="project.startsOn || project.endsOn" depth="2" class="project-dates">
                {{ project.startsOn || 'Без даты начала' }} — {{ project.endsOn || 'Без срока' }}
              </FxText>
              <FxFlex v-if="project.tags?.length" class="project-tags">
                <FxTag v-for="tag in project.tags" :key="tag" size="small">{{ tag }}</FxTag>
              </FxFlex>
            </template>
            <FxText v-else depth="3" data-empty-overview>
              Описание, цель, даты и теги пока не заполнены.
            </FxText>
          </div>

          <div class="block" data-section="project-timeline">
            <h3>Сроки и события</h3>
            <FxText v-if="project.endsOn" depth="2">
              Целевой срок завершения: {{ project.endsOn }}
            </FxText>
            <FxText depth="3">
              Подробная сводка ближайших задач и последних изменений появится при подключении источника событий — сейчас переходите в доступные разделы выше.
            </FxText>
          </div>

          <div class="block" data-section="project-spaces">
            <h3>Подготовка рабочих областей</h3>
            <template v-if="project.resources">
              <div v-for="kind in spaceKeys" :key="kind" class="space-item" :data-space-row="kind" :data-space-state="project.resources[kind]">
                <div class="row resource-row">
                  <span class="wide">{{ spaces[kind] }}</span>
                  <code v-if="kind === 'drive' && can('files') && project.resources.drive === 'ready' && project.drive_id" class="resource-code">ID диска {{ project.drive_id }}</code>
                  <FxTag :type="formatProjectSpaceStatus(kind, project).type" size="small">
                    {{ formatProjectSpaceStatus(kind, project).label }}
                  </FxTag>
                </div>
                <FxText v-if="formatProjectSpaceStatus(kind, project).reason" depth="3" class="resource-hint" data-space-reason>
                  {{ formatProjectSpaceStatus(kind, project).reason }}
                </FxText>
              </div>
            </template>
            <FxText v-else depth="3" data-empty-resources>
              Рабочие области ещё не инициализированы.
            </FxText>
            <FxText v-if="project.status === 'active' && !project.fence_pending && project.provisioning_state === 'provisioning'" depth="3" class="resource-hint">
              Управление участниками и настройками станет доступно после завершения подготовки.
            </FxText>
            <template v-if="canRetryProvisioning && !pending">
              <FxText v-if="failedSpaces.length" depth="2" class="resource-hint" data-retry-scope>
                Сбой подключения: {{ failedSpaces.map((key) => spaces[key]).join(', ') }}.
                Повторится общая операция подготовки проекта.
              </FxText>
              <FxButton
                data-retry-provisioning
                @click="update({ retryOperationId: project.operation_id! }, 'Повтор подготовки рабочих областей')"
              >
                Повторить подготовку
              </FxButton>
            </template>
          </div>

          <div class="block" data-section="project-notifications">
            <div class="row">
              <h3 class="wide">Уведомления проекта</h3>
              <FxTag size="small" :type="notificationsTagType">{{ notificationsLabel }}</FxTag>
            </div>
            <FxText depth="3">
              Настройки уведомлений этого проекта отделены от общих уведомлений аккаунта.
            </FxText>
          </div>

          <template v-if="mutable && project.provisioning_state === 'ready' && !pending">
            <div class="block" data-section="project-visibility">
              <h3>Настройки видимости</h3>
              <FxText depth="3">
                Текущий режим: {{ projectVisibilityLabel(project) }}.
              </FxText>
              <FxButton
                v-if="!confirmingVisibility"
                data-visibility-toggle
                @click="confirmingVisibility = nextVisibilityTarget"
              >
                {{ project.visibility === 'private' ? 'Открыть для компании' : 'Оставить доступ участникам' }}
              </FxButton>
              <div v-else class="confirm-box" role="alertdialog" aria-label="Подтверждение смены видимости" data-confirm="visibility">
                <FxText>{{ projectVisibilityConsequence(confirmingVisibility) }}</FxText>
                <FxFlex>
                  <FxButton @click="confirmingVisibility = null">Отмена</FxButton>
                  <FxButton
                    type="primary"
                    data-visibility-confirm
                    @click="update({ visibility: confirmingVisibility }, 'Изменение видимости проекта')"
                  >
                    Применить
                  </FxButton>
                </FxFlex>
              </div>
            </div>

            <div class="block danger-zone" data-section="project-danger-zone">
              <h3>Опасные операции</h3>
              <FxButton v-if="!confirming" type="warning" secondary data-archive-trigger @click="confirming = true">
                В архив
              </FxButton>
              <div v-else class="confirm-box" role="alertdialog" aria-label="Подтверждение архивации проекта" data-confirm="archive">
                <strong>Архивировать «{{ project.name || project.code || 'Проект' }}»?</strong>
                <FxText depth="2">
                  Новые задачи, сообщения, файлы и приглашения будут недоступны. Существующие данные останутся открыты только для чтения.
                </FxText>
                <FxFlex>
                  <FxButton @click="confirming = false">Отмена</FxButton>
                  <FxButton
                    type="warning"
                    data-archive-confirm
                    @click="update({ status: 'archived' }, 'Архивация проекта')"
                  >
                    Архивировать проект
                  </FxButton>
                </FxFlex>
              </div>
            </div>
          </template>

          <div v-if="project.status === 'archived'" class="block" data-section="project-restore">
            <h3>Восстановление проекта</h3>
            <FxText depth="3" data-restore-unavailable>
              Проект переведён в архив и открыт только для чтения. Восстановление из архива пока не поддерживается API (допустим только переход в архив).
            </FxText>
          </div>
        </section>

        <section class="stack" aria-label="Команда проекта">
          <div class="row">
            <h3 class="wide">Команда</h3>
            <FxTag v-if="project.memberRefs" size="small" data-team-count>{{ totalMembers }}</FxTag>
          </div>

          <FxButton
            v-if="can('join') && session.identity && !pending"
            type="primary"
            data-join-project
            @click="member(session.identity.id, 'join', 'project_member', 'Вступление в проект')"
          >
            Вступить
          </FxButton>

          <FxText v-if="isReadOnlyMember" depth="3" data-access-hint="readonly-member">
            Управлять составом, ролями и ограничениями может только руководитель проекта.
          </FxText>

          <FxAlert v-if="peopleError" type="warning">Справочник недоступен.</FxAlert>

          <FxText v-if="!project.memberRefs" depth="3" data-team-state="restricted">
            Список участников скрыт согласно вашим правам доступа.
          </FxText>

          <FxText v-else-if="totalMembers === 0" depth="3" data-team-state="empty">
            В проекте пока нет участников.
          </FxText>

          <template v-else>
            <FxInput
              v-if="showTeamFilter"
              v-model:value="teamFilter"
              clearable
              size="small"
              placeholder="Фильтр по участникам"
              aria-label="Фильтр по участникам"
              data-member-filter
            />

            <FxText v-if="!filteredMembers.length" depth="3" data-team-state="no-match">
              Участники по запросу не найдены.
            </FxText>

            <div v-else class="member-list" data-member-list>
              <div v-for="m in visibleMembers" :key="m.userId" class="row member-row" :data-member-row="m.userId">
                <FxAvatar :name="memberDisplayName(m.userId)" :size="26" />
                <span class="wide clip member-name">{{ memberDisplayName(m.userId) }}</span>
                <FxTag size="small" :data-member-role="m.role">{{ roles[m.role] }}</FxTag>
                <template v-if="can('members') && m.role !== 'project_owner' && !pending">
                  <FxButton
                    v-if="peopleById.has(m.userId)"
                    text
                    size="small"
                    :data-member-role-action="m.userId"
                    @click="openRoleEditor(m.userId, m.role)"
                  >
                    Роль
                  </FxButton>
                  <FxButton
                    text
                    size="small"
                    type="error"
                    :disabled="!peopleById.has(m.userId)"
                    :data-member-remove="m.userId"
                    @click="openRemoveConfirm(m.userId, m.role)"
                  >
                    Убрать
                  </FxButton>
                </template>
              </div>
            </div>

            <FxButton
              v-if="canCollapseTeam"
              text
              size="small"
              data-team-toggle
              @click="showAllMembers = !showAllMembers"
            >
              {{ showAllMembers ? 'Свернуть список' : `Показать всех (${filteredMembers.length})` }}
            </FxButton>
          </template>

          <div v-if="can('members') && !pending" class="invite-box" data-section="project-invite">
            <h4>Добавить участника</h4>
            <FxSelect
              v-model:value="candidate"
              filterable
              remote
              clearable
              :virtual-scroll="false"
              data-invite-user
              :options="choices"
              placeholder="Найти сотрудника"
              aria-label="Найти сотрудника"
              @search="rosterQuery = $event"
            />
            <FxSelect
              v-model:value="inviteRole"
              :virtual-scroll="false"
              data-invite-role
              aria-label="Роль участника"
              :options="PROJECT_ROLE_OPTIONS.map(({ label, value }) => ({ label, value }))"
            />
            <FxText depth="3" class="resource-hint">{{ roleHint(inviteRole) }}</FxText>
            <FxAlert v-if="candidateAlreadyInTeam" type="warning" data-invite-duplicate-warning>
              Этот сотрудник уже состоит в проекте. Измените его роль в списке команды.
            </FxAlert>
            <FxButton
              :disabled="!candidate || candidateAlreadyInTeam || busy"
              data-invite-submit
              @click="inviteSelectedMember"
            >
              Добавить в проект
            </FxButton>
          </div>
        </section>
      </div>
    </template>
    <FxSpin v-else />
  </FxSheet>

  <FxSheet
    :show="Boolean(roleEditor)"
    title="Смена роли участника"
    :busy="busy"
    :width="440"
    data-sheet="member-role"
    @close="roleEditor = null"
  >
    <template v-if="roleEditor">
      <div class="member-sheet-person">
        <FxAvatar :name="memberDisplayName(roleEditor.userId)" :size="36" />
        <div class="member-sheet-person__meta">
          <strong data-role-sheet-name>{{ memberDisplayName(roleEditor.userId) }}</strong>
          <FxText depth="3">Текущая роль: {{ roles[roleEditor.role] }}</FxText>
        </div>
      </div>

      <label class="role-sheet-field">
        <span>Новая роль</span>
        <FxSelect
          v-model:value="roleEditor.nextRole"
          :virtual-scroll="false"
          data-role-sheet-select
          aria-label="Новая роль"
          :disabled="busy"
          :options="PROJECT_ROLE_OPTIONS.map(({ label, value }) => ({ label, value }))"
        />
      </label>

      <FxText depth="3">{{ roleHint(roleEditor.nextRole) }}</FxText>
      <FxAlert type="info">
        При смене роли прежние права доступа будут пересчитаны для задач, файлов и чата проекта.
      </FxAlert>
    </template>

    <template #footer>
      <FxButton :disabled="busy" @click="roleEditor = null">Отмена</FxButton>
      <FxButton
        type="primary"
        data-role-sheet-confirm
        :loading="busy"
        :disabled="busy || !roleEditor || roleEditor.nextRole === roleEditor.role"
        @click="confirmRoleChange"
      >
        Сохранить роль
      </FxButton>
    </template>
  </FxSheet>

  <FxSheet
    :show="Boolean(removingMember)"
    title="Исключить из проекта"
    :busy="busy"
    :width="440"
    data-sheet="member-remove"
    @close="removingMember = null"
  >
    <template v-if="removingMember">
      <div class="member-sheet-person">
        <FxAvatar :name="memberDisplayName(removingMember.userId)" :size="36" />
        <div class="member-sheet-person__meta">
          <strong data-remove-sheet-name>{{ memberDisplayName(removingMember.userId) }}</strong>
          <FxText depth="3">Роль: {{ roles[removingMember.role] }}</FxText>
        </div>
      </div>

      <FxAlert type="warning">
        Сотрудник потеряет доступ к задачам, файлам, чату и ленте проекта. Сам проект и уже созданные данные сохранятся.
      </FxAlert>
    </template>

    <template #footer>
      <FxButton :disabled="busy" @click="removingMember = null">Отмена</FxButton>
      <FxButton
        type="error"
        data-remove-sheet-confirm
        :loading="busy"
        :disabled="busy || !removingMember || !peopleById.has(removingMember.userId)"
        @click="confirmMemberRemoval"
      >
        Исключить участника
      </FxButton>
    </template>
  </FxSheet>
</template>

<style scoped lang="scss">
.project-error-state {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.project-identity {
  display: flex;
  align-items: flex-start;
  gap: var(--spacing-sm);
  min-width: 0;

  &__body {
    display: flex;
    flex-direction: column;
    gap: 6px;
    min-width: 0;
    flex: 1;
  }

  &__title-row {
    min-width: 0;
  }
}

.project-cover {
  display: grid;
  place-items: center;
  width: 40px;
  height: 40px;
  border-radius: var(--radius-md);
  background: var(--gradient-brand);
  color: var(--color-on-primary);
  font-size: var(--text-xs, 12px);
  font-weight: 700;
  flex-shrink: 0;
  user-select: none;
}

.project-title {
  margin: 0;
  font-size: 18px;
  line-height: 1.3;
  font-weight: 650;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
  overflow-wrap: anywhere;
}

.project-meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  min-width: 0;
}

.project-owner {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 13px;
  color: var(--color-text-muted);
  min-width: 0;
  overflow-wrap: anywhere;
}

.tabs {
  display: flex;
  flex-wrap: wrap;
  gap: 12px 16px;
  align-items: center;
  padding-block: 8px;
  border-block: 1px solid var(--color-border);

  &__desktop {
    display: flex;
    flex-wrap: wrap;
    gap: 8px 16px;
    align-items: center;
    flex: 1 1 auto;
    min-width: 0;
  }

  &__mobile {
    display: none;
    flex-wrap: wrap;
    gap: 8px 12px;
    align-items: center;
    flex: 1 1 auto;
    min-width: 0;
  }

  &__link {
    display: inline-flex;
    align-items: center;
    padding: 4px 8px;
    border-radius: var(--radius-sm);
    font-weight: 500;
    white-space: nowrap;
    color: var(--color-link);
    text-decoration: none;

    &:hover {
      background: var(--color-bg-subtle);
      text-decoration: none;
    }

    &--drive {
      background: color-mix(in srgb, var(--color-action-primary) 10%, transparent);
    }

    &--active {
      background: color-mix(in srgb, var(--color-action-primary) 14%, transparent);
      font-weight: 600;
    }
  }

  &__unavailable {
    font-size: 12px;
    color: var(--color-text-muted);
    overflow-wrap: anywhere;
  }

  &__back {
    margin-inline-start: auto;
    flex-shrink: 0;
  }
}

.columns {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 340px), 1fr));
  gap: 24px 32px;
  align-items: start;
}

.columns section {
  overflow-wrap: anywhere;
  min-width: 0;
}

.block {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding-block-end: 12px;
  border-block-end: 1px solid var(--color-border);
  min-width: 0;

  &:last-child {
    border-block-end: 0;
    padding-block-end: 0;
  }
}

.project-goal,
.project-description {
  overflow-wrap: anywhere;
}

.project-tags {
  flex-wrap: wrap;
}

.resource-row {
  flex-wrap: wrap;
}

.resource-code {
  font-size: 12px;
  color: var(--color-text-muted);
  overflow-wrap: anywhere;
}

.resource-hint {
  font-size: 12px;
  color: var(--color-text-muted);
}

.member-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
  max-height: 360px;
  overflow-y: auto;
  padding-inline-end: 4px;
}

.member-row {
  flex-wrap: wrap;
  gap: 8px;
}

.member-name {
  min-width: 0;
}

.mutation-actions {
  flex-wrap: wrap;
}

.space-item {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.confirm-box {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding: 10px 12px;
  border-radius: var(--radius-md);
  border: 1px solid var(--color-border);
  background: var(--color-bg-subtle);
}

.danger-zone {
  padding: 12px;
  border: 1px solid color-mix(in srgb, var(--color-status-warning) 45%, transparent);
  border-radius: var(--radius-md);
  background: color-mix(in srgb, var(--color-status-warning) 6%, transparent);
}

.invite-box {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding-block-start: 12px;
  border-block-start: 1px solid var(--color-border);
}

.member-sheet-person {
  display: flex;
  align-items: center;
  gap: var(--spacing-sm);
  min-width: 0;

  &__meta {
    display: flex;
    flex-direction: column;
    gap: 2px;
    min-width: 0;
    overflow-wrap: anywhere;
  }
}

.role-sheet-field {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

h3,
h4 {
  margin: 0;
}

@media (max-width: 767px) {
  .tabs__desktop {
    display: none;
  }

  .tabs__mobile {
    display: flex;
  }

  .tabs__back {
    margin-inline-start: 0;
  }

  .member-list {
    max-height: 300px;
  }
}
</style>

<style lang="scss">
.n-card.n-modal.project-sheet > .n-card-header > .n-card-header__main {
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
  overflow-wrap: anywhere;
  min-width: 0;
}
</style>
