<script lang="ts">
import type { Router } from 'vue-router'

// Keep only the depth of the list behind Drive. Recheck access on every page on return.
const driveReturns = new WeakMap<Router, { scope: string; path: string; pages: number }>()
</script>

<script setup lang="ts">
import { computed, onScopeDispose, ref, watch } from 'vue'
import { useRoute, useRouter, type LocationQueryRaw } from 'vue-router'
import {
  FxDropdown,
  FxSelect,
  FxTable,
  FxTag,
  FxText,
  useMessage,
  type DropdownOption,
} from '~/components/ui/controls'
import {
  FxAlert,
  FxEmptyState,
  FxSearchInput,
  FxSurface,
  FxViewBar,
} from '~/components/ui'
import FxAvatar from '~/components/ui/FxAvatar.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import FxPageHeader from '~/components/ui/FxPageHeader.vue'
import { useListRoute } from '~/composables/useListRoute'
import { getApiClient } from '~/core/api/clientSingleton'
import { unavailable } from '~/core/api/cellTransport'
import { ApiError } from '~/core/contracts/problem.contracts'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'
import ProjectWizard from './ProjectWizard.vue'
import {
  buildProjectLinks,
  effectiveVisibility,
  matchesProjectFilters,
  PROJECT_STATUS_VALUES,
  PROJECT_VIEW_OPTIONS,
  PROJECT_VISIBILITY_OPTIONS,
  PROJECT_VISIBILITY_VALUES,
  projectActivityMeta,
  projectCoverInitials,
  projectVisibilityLabel,
  resolveProjectRoutes,
  type ProjectListItem,
  type ProjectStatusFilter,
  type ProjectViewMode,
  type ProjectVisibilityFilter,
} from './projectList'

const PAGE_SIZE = 100
const session = useSessionStore()
const shell = useShellStore()
const panels = usePanelStackStore()
const route = useRoute()
const router = useRouter()
const message = useMessage()
const { field, search, q } = useListRoute()

const statusField = field('status', 'active', [...PROJECT_STATUS_VALUES])
const visibilityField = field('visibility', 'all', [...PROJECT_VISIBILITY_VALUES])
const modeField = field('mode', 'list', ['list', 'grid'])

const status = computed(() => statusField.value as ProjectStatusFilter)
const visibility = computed(() => effectiveVisibility(status.value, visibilityField.value as ProjectVisibilityFilter))
const mode = computed<ProjectViewMode>({
  get: () => modeField.value as ProjectViewMode,
  set: (value) => { modeField.value = value },
})

const projects = ref<ProjectListItem[]>([])
const people = ref<Map<string, string>>(new Map())
const creationEnabled = import.meta.env.VITE_FLEXCRM_PROJECT_CREATION !== 'off'
const creating = ref(false)
const loaded = ref(false)
const loading = ref(false)
const loadingMore = ref(false)
const refreshing = ref(false)
const error = ref('')
const errorStatus = ref<number | null>(null)
const after = ref<string>()
let loadedPages = 1

const projectRoutes = computed(() => resolveProjectRoutes(shell.sidebarEntries))
const feedRoute = computed(() => projectRoutes.value.feedRoute)
const calendarRoute = computed(() => projectRoutes.value.calendarRoute)

const effectiveQuery = computed(() => (search.value.trim() ? q.value : ''))
const hasActiveFilters = computed(
  () => status.value !== 'active' || visibilityField.value !== 'all' || Boolean(search.value.trim()),
)
const isActiveScope = computed(() => status.value !== 'own' && status.value !== 'archived')

const filtered = computed(() =>
  projects.value.filter((project) =>
    matchesProjectFilters(project, {
      status: status.value,
      visibility: visibilityField.value as ProjectVisibilityFilter,
      query: effectiveQuery.value,
      identityId: session.identity?.id,
    }),
  ),
)

const surfaceState = computed<'pending' | 'empty' | 'error' | 'ready'>(() => {
  if (loading.value && !loaded.value) return 'pending'
  if (error.value && !projects.value.length) return 'error'
  if (!filtered.value.length) return 'empty'
  return 'ready'
})

const scopeSummary = computed(() => {
  if (!loaded.value) return ''
  if (after.value) {
    return `Показано ${filtered.value.length} из ${projects.value.length} загруженных · поиск и фильтры работают по загруженной части`
  }
  return `Показано ${filtered.value.length} из ${projects.value.length} · поиск по всем загруженным проектам`
})

const isForbidden = computed(() => errorStatus.value === 403)
const showCreateButton = computed(() => loaded.value && creationEnabled && !isForbidden.value)

function replaceFilters(patch: {
  status?: ProjectStatusFilter
  visibility?: ProjectVisibilityFilter
  q?: string
}) {
  const nextQuery: LocationQueryRaw = { ...route.query, page: undefined }
  if ('status' in patch) {
    nextQuery.status = !patch.status || patch.status === 'active' ? undefined : patch.status
  }
  if ('visibility' in patch) {
    nextQuery.visibility = !patch.visibility || patch.visibility === 'all' ? undefined : patch.visibility
  }
  if ('q' in patch) {
    nextQuery.q = patch.q ? patch.q : undefined
  }
  void router.replace({ query: nextQuery, hash: route.hash })
}

function selectActiveScope() {
  replaceFilters({ status: 'active', visibility: 'all' })
}

function toggleOwn() {
  replaceFilters({ status: status.value === 'own' ? 'active' : 'own' })
}

function toggleArchived() {
  replaceFilters({ status: status.value === 'archived' ? 'active' : 'archived' })
}

function updateVisibility(next: ProjectVisibilityFilter) {
  if (status.value === 'own' || status.value === 'archived') {
    replaceFilters({ visibility: next })
    return
  }
  replaceFilters({
    status: next === 'open' ? 'open' : next === 'private' ? 'private' : 'active',
    visibility: 'all',
  })
}

function resetFilters() {
  replaceFilters({ status: 'active', visibility: 'all', q: '' })
}

function resolveUserName(userId?: string | null): string | null {
  if (!userId) return null
  if (userId === session.identity?.id) return session.identity.fullName || 'Вы'
  return people.value.get(userId) ?? null
}

function ownerLabel(project: ProjectListItem): string {
  if (!project.owner_id) return 'Не указан'
  if (project.owner_id === session.identity?.id) return 'Вы'
  return people.value.get(project.owner_id) ?? 'Руководитель'
}

function ownerAvatarName(project: ProjectListItem): string {
  return resolveUserName(project.owner_id) ?? 'Р'
}

function memberAvatars(project: ProjectListItem) {
  return (project.memberRefs ?? []).slice(0, 3).map((member) => ({
    userId: member.userId,
    name: resolveUserName(member.userId) ?? 'Сотрудник',
  }))
}

function projectDateLabel(project: ProjectListItem): string {
  if (project.endsOn) return `Срок до ${project.endsOn}`
  if (project.startsOn) return `С ${project.startsOn}`
  return ''
}

function openProject(projectId: string, trigger?: HTMLElement | null) {
  const anchor = trigger ?? document.querySelector<HTMLElement>(
    `[data-panel-trigger="${CSS.escape(`project:${projectId}:title`)}"]`,
  )
  void panels.open({ kind: 'project', id: projectId }, anchor ?? undefined)
}

function actionOptions(project: ProjectListItem): DropdownOption[] {
  const links = buildProjectLinks(project, {
    accountId: session.activeAccountId,
    companyId: session.activeCompanyId,
    feedRoute: feedRoute.value,
    calendarRoute: calendarRoute.value,
  })
  return [
    { key: 'open', label: 'Открыть проект' },
    ...links.map((link) => ({ key: `link:${link.key}`, label: link.label })),
    { type: 'divider', key: 'divider-share' },
    { key: 'copy', label: 'Копировать ссылку' },
  ]
}

async function copyProjectLink(projectId: string) {
  const resolved = router.resolve({
    path: '/work/projects',
    query: {
      workspace: session.activeAccountId || undefined,
      company: session.activeCompanyId || undefined,
      project: projectId,
    },
  })
  const href = typeof window !== 'undefined' ? new URL(resolved.href, window.location.origin).href : resolved.href
  try {
    await navigator.clipboard.writeText(href)
    message.success('Ссылка скопирована')
  } catch {
    message.info('Не удалось скопировать ссылку')
  }
}

function handleActionSelect(project: ProjectListItem, key: string | number) {
  const action = String(key)
  if (action === 'open') {
    openProject(project.id)
    return
  }
  if (action === 'copy') {
    void copyProjectLink(project.id)
    return
  }
  if (action.startsWith('link:')) {
    const linkKey = action.slice(5)
    const link = buildProjectLinks(project, {
      accountId: session.activeAccountId,
      companyId: session.activeCompanyId,
      feedRoute: feedRoute.value,
      calendarRoute: calendarRoute.value,
    }).find((item) => item.key === linkKey)
    if (link) void router.push(link.to)
  }
}

let pending: AbortController | undefined
let directoryPending: AbortController | undefined
let directoryScope = ''
let created: string | undefined
let requestSeq = 0

async function loadDirectory() {
  const scopeKey = JSON.stringify(session.queryScope)
  if (directoryScope === scopeKey && people.value.size) return
  directoryPending?.abort()
  const run = directoryPending = new AbortController()
  directoryScope = scopeKey
  try {
    const call = getApiClient().call
    if (!call) return
    const result = await call('org.users.index', { q: '', limit: PAGE_SIZE }, session.contextHeaders, run.signal)
    if (run.signal.aborted) return
    const next = new Map<string, string>()
    for (const user of result.data) {
      if (user.id && user.full_name) next.set(user.id, user.full_name)
    }
    people.value = next
  } catch {
    // Directory is optional enrichment; keep fallback labels if unavailable.
  }
}

function clearProjects() {
  projects.value = []
  loaded.value = false
  after.value = undefined
}

async function load(kind: 'replace' | 'more' | 'refresh' = 'replace') {
  pending?.abort()
  const run = pending = new AbortController()
  const seq = ++requestSeq
  error.value = ''
  errorStatus.value = null

  if (kind === 'replace') {
    loading.value = true
    loadingMore.value = false
    refreshing.value = false
    clearProjects()
  } else if (kind === 'more') {
    loadingMore.value = true
  } else {
    refreshing.value = true
  }

  try {
    const call = getApiClient().call
    if (!call) throw unavailable()

    const append = kind === 'more'
    const pagesToFetch = append ? 1 : loadedPages
    const collected = append ? [...projects.value] : []
    const seen = new Set(collected.map((item) => item.id))
    let cursor = append ? after.value : undefined
    let pageCount = append ? loadedPages : 0

    for (let i = 0; i < pagesToFetch; i++) {
      const { data } = await call('projects.project.list', { after: cursor }, session.contextHeaders, run.signal)
      if (run.signal.aborted || seq !== requestSeq) return
      pageCount++
      for (const item of data) {
        if (seen.has(item.id)) continue
        seen.add(item.id)
        collected.push(item)
      }
      cursor = data.length === PAGE_SIZE ? data.at(-1)?.id : undefined
      if (!cursor) break
    }

    projects.value = collected
    after.value = cursor
    loadedPages = pageCount
    loaded.value = true
    if (kind === 'replace' && collected.length) void loadDirectory()
  } catch (e) {
    if (!run.signal.aborted && seq === requestSeq) {
      errorStatus.value = e instanceof ApiError ? e.status : null
      if (isForbidden.value) {
        clearProjects()
        loadedPages = 1
      }
      error.value = isForbidden.value
        ? 'Нет доступа к проектам в выбранной компании.'
        : 'Не удалось получить список проектов.'
    }
  } finally {
    if (!run.signal.aborted && seq === requestSeq) {
      loading.value = false
      loadingMore.value = false
      refreshing.value = false
    }
  }
}

onScopeDispose(router.afterEach((to, from, failure) => {
  if (failure || to.path !== '/drive/files' || loadedPages <= 1) return
  driveReturns.set(router, {
    scope: JSON.stringify(session.queryScope),
    path: from.fullPath,
    pages: loadedPages,
  })
}))

watch(
  () => session.queryScope,
  (scope) => {
    const saved = driveReturns.get(router)
    driveReturns.delete(router)
    loadedPages = saved?.path === route.fullPath && saved.scope === JSON.stringify(scope) ? saved.pages : 1
    creating.value = false
    created = undefined
    people.value = new Map()
    directoryScope = ''
    void load('replace')
  },
  { immediate: true },
)

watch(
  () => panels.stack.length,
  (size, previous) => {
    if (!size && previous && !loading.value) void load(loaded.value ? 'refresh' : 'replace')
  },
)

onScopeDispose(() => {
  pending?.abort()
  directoryPending?.abort()
})

function finish() {
  if (created) {
    void panels.open({ kind: 'project', id: created })
    created = undefined
  }
}
</script>

<template>
  <section class="fx-work projects-registry">
    <FxPageHeader title="Проекты">
      <template #primary>
        <FxButton v-if="showCreateButton" type="primary" @click="creating = true">
          <template #icon><FxIcon name="plus" /></template>Создать проект
        </FxButton>
      </template>
    </FxPageHeader>

    <FxSurface
      :state="surfaceState"
      :refreshing="refreshing"
      :error-message="error"
      :retry-label="isForbidden ? '' : 'Обновить список'"
      label="Реестр проектов"
      @retry="load(loaded ? 'refresh' : 'replace')"
    >
      <template #toolbar>
        <div class="projects-toolbar">
          <div class="projects-toolbar__search">
            <FxSearchInput v-model="search" placeholder="Название, код или тег" label="Поиск проектов" />
          </div>
          <div class="projects-toolbar__filters" role="group" aria-label="Фильтры проектов">
            <FxButton
              :type="isActiveScope ? 'primary' : 'default'"
              :secondary="isActiveScope"
              :aria-pressed="isActiveScope"
              data-filter-btn="active"
              @click="selectActiveScope"
            >
              Действующие
            </FxButton>
            <FxButton
              :type="status === 'own' ? 'primary' : 'default'"
              :secondary="status === 'own'"
              :aria-pressed="status === 'own'"
              data-filter-btn="own"
              @click="toggleOwn"
            >
              Мои
            </FxButton>
            <FxSelect
              :value="visibility"
              class="projects-visibility"
              :options="[...PROJECT_VISIBILITY_OPTIONS]"
              aria-label="Видимость проектов"
              data-filter-select="visibility"
              @update:value="updateVisibility($event as ProjectVisibilityFilter)"
            />
            <FxButton
              :type="status === 'archived' ? 'primary' : 'default'"
              :secondary="status === 'archived'"
              :aria-pressed="status === 'archived'"
              data-filter-btn="archived"
              @click="toggleArchived"
            >
              Архив
            </FxButton>
            <FxButton
              v-if="hasActiveFilters"
              text
              data-filter-btn="reset"
              @click="resetFilters"
            >
              Сброс
            </FxButton>
          </div>
          <div class="projects-toolbar__view">
            <FxViewBar
              v-model="mode"
              label="Представление"
              :options="PROJECT_VIEW_OPTIONS"
            />
          </div>
        </div>
        <p v-if="loaded && !isForbidden" class="projects-scope-note" data-scope-note>
          {{ scopeSummary }}
        </p>
        <FxAlert
          v-if="error && projects.length"
          type="error"
          class="projects-inline-alert"
          :retry-label="isForbidden ? '' : 'Обновить список'"
          :retrying="refreshing || loadingMore"
          @retry="load(loaded ? 'refresh' : 'replace')"
        >
          {{ error }}
        </FxAlert>
      </template>

      <template #error>
        <FxEmptyState
          v-if="isForbidden"
          variant="forbidden"
          :title="error"
          description="Обратитесь к администратору компании для получения доступа."
        />
        <FxAlert
          v-else
          type="error"
          retry-label="Обновить список"
          @retry="load('replace')"
        >
          {{ error }}
        </FxAlert>
      </template>

      <template #empty>
        <FxEmptyState
          v-if="hasActiveFilters"
          variant="search"
          :title="search.trim() ? 'Совпадений нет' : 'Нет проектов по выбранному фильтру'"
          :description="after ? 'Поиск и фильтры выполнены по загруженной части. Попробуйте загрузить ещё проекты или сбросить условия.' : undefined"
          reset-label="Сбросить фильтры"
          @reset="resetFilters"
        />
        <FxEmptyState
          v-else
          title="Проектов пока нет"
          :description="showCreateButton ? 'Создайте первый проект, чтобы собрать команду, задачи и файлы.' : 'В выбранной компании пока нет доступных проектов.'"
          :action-label="showCreateButton ? 'Создать проект' : ''"
          @action="creating = true"
        />
      </template>

      <div v-if="mode === 'list'" class="projects-table-wrap">
        <FxTable class="projects-table" :bordered="false" :single-line="false">
          <thead>
            <tr>
              <th scope="col">Проект</th>
              <th scope="col">Руководитель</th>
              <th scope="col">Участники</th>
              <th scope="col">Доступ</th>
              <th scope="col">Активность</th>
              <th scope="col" class="projects-col-actions"><span class="sr-only">Действия</span></th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="project in filtered"
              :key="project.id"
              class="projects-row"
              :data-project-row="project.id"
            >
              <td class="projects-cell-main">
                <div class="projects-lead">
                  <div class="projects-cover" aria-hidden="true">{{ projectCoverInitials(project) }}</div>
                  <div class="projects-lead__body">
                    <FxButton
                      text
                      type="primary"
                      class="projects-name"
                      :data-panel-trigger="'project:' + project.id + ':title'"
                      @click="openProject(project.id, $event.currentTarget as HTMLElement)"
                    >
                      <span class="clip">{{ project.name || project.code }}</span>
                    </FxButton>
                    <FxText depth="3" class="projects-meta-line">
                      <span>{{ project.code || 'Проект' }}</span>
                      <span aria-hidden="true">·</span>
                      <span>Проект</span>
                      <template v-if="project.goal">
                        <span aria-hidden="true">·</span>
                        <span class="clip">{{ project.goal }}</span>
                      </template>
                    </FxText>
                    <div v-if="project.tags?.length" class="projects-tags">
                      <FxTag v-for="tag in project.tags.slice(0, 3)" :key="tag" size="small">{{ tag }}</FxTag>
                    </div>
                  </div>
                </div>
              </td>
              <td class="projects-cell-owner">
                <div class="projects-owner">
                  <span class="projects-avatar-guard" @click.stop>
                    <FxAvatar :name="ownerAvatarName(project)" :size="24" />
                  </span>
                  <span class="clip">{{ ownerLabel(project) }}</span>
                </div>
              </td>
              <td class="projects-cell-members">
                <div class="projects-members">
                  <div
                    v-if="memberAvatars(project).length"
                    class="projects-avatar-stack"
                    aria-hidden="true"
                    @click.stop
                  >
                    <span
                      v-for="avatar in memberAvatars(project)"
                      :key="avatar.userId"
                      class="projects-avatar-guard"
                      :title="avatar.name"
                      @click.stop
                    >
                      <FxAvatar :name="avatar.name" :size="24" />
                    </span>
                  </div>
                  <FxButton
                    text
                    class="projects-members-btn"
                    :data-panel-trigger="'project:' + project.id + ':members'"
                    @click="openProject(project.id, $event.currentTarget as HTMLElement)"
                  >
                    {{ project.memberRefs ? 'Участники · ' + project.memberRefs.length : 'Открыть проект' }}
                  </FxButton>
                </div>
              </td>
              <td class="projects-cell-visibility">
                <FxTag
                  size="small"
                  :type="project.visibility === 'private' ? 'default' : 'info'"
                  :data-visibility="project.visibility ?? 'internal_company'"
                >
                  {{ projectVisibilityLabel(project) }}
                </FxTag>
              </td>
              <td class="projects-cell-activity">
                <div class="projects-activity">
                  <FxTag
                    size="small"
                    :type="projectActivityMeta(project).type"
                    :data-lifecycle="project.status ?? 'active'"
                  >
                    {{ projectActivityMeta(project).label }}
                  </FxTag>
                  <FxText v-if="projectDateLabel(project)" depth="3" class="projects-date">
                    {{ projectDateLabel(project) }}
                  </FxText>
                </div>
              </td>
              <td class="projects-cell-actions">
                <FxDropdown
                  trigger="click"
                  placement="bottom-end"
                  :options="actionOptions(project)"
                  @select="(key) => handleActionSelect(project, key)"
                >
                  <FxButton
                    quaternary
                    circle
                    size="small"
                    class="projects-menu-btn"
                    :data-project-menu="project.id"
                    :aria-label="'Действия с проектом ' + (project.name || project.code || '')"
                    @click.stop
                  >
                    <template #icon><FxIcon name="more" :size="18" /></template>
                  </FxButton>
                </FxDropdown>
              </td>
            </tr>
          </tbody>
        </FxTable>
      </div>

      <div v-else class="projects-grid" data-view="grid">
        <article
          v-for="project in filtered"
          :key="project.id"
          class="projects-card"
          :data-project-card="project.id"
        >
          <div class="projects-card__head">
            <div class="projects-cover projects-cover--sm" aria-hidden="true">{{ projectCoverInitials(project) }}</div>
            <div class="projects-card__title">
              <FxButton
                text
                type="primary"
                class="projects-name"
                :data-panel-trigger="'project:' + project.id + ':title'"
                @click="openProject(project.id, $event.currentTarget as HTMLElement)"
              >
                <span class="clip">{{ project.name || project.code }}</span>
              </FxButton>
              <FxText depth="3" class="projects-meta-line">{{ project.code || 'Проект' }} · Проект</FxText>
            </div>
            <FxDropdown
              trigger="click"
              placement="bottom-end"
              :options="actionOptions(project)"
              @select="(key) => handleActionSelect(project, key)"
            >
              <FxButton
                quaternary
                circle
                size="small"
                class="projects-menu-btn"
                :data-project-menu="project.id"
                :aria-label="'Действия с проектом ' + (project.name || project.code || '')"
                @click.stop
              >
                <template #icon><FxIcon name="more" :size="18" /></template>
              </FxButton>
            </FxDropdown>
          </div>
          <p v-if="project.goal" class="projects-card__goal">{{ project.goal }}</p>
          <div class="projects-card__badges">
            <FxTag
              size="small"
              :type="project.visibility === 'private' ? 'default' : 'info'"
              :data-visibility="project.visibility ?? 'internal_company'"
            >
              {{ projectVisibilityLabel(project) }}
            </FxTag>
            <FxTag
              size="small"
              :type="projectActivityMeta(project).type"
              :data-lifecycle="project.status ?? 'active'"
            >
              {{ projectActivityMeta(project).label }}
            </FxTag>
          </div>
          <div class="projects-card__foot">
            <div class="projects-owner">
              <span class="projects-avatar-guard" @click.stop>
                <FxAvatar :name="ownerAvatarName(project)" :size="22" />
              </span>
              <span class="clip">{{ ownerLabel(project) }}</span>
            </div>
            <FxButton
              text
              class="projects-members-btn"
              :data-panel-trigger="'project:' + project.id + ':members'"
              @click="openProject(project.id, $event.currentTarget as HTMLElement)"
            >
              {{ project.memberRefs ? 'Участники · ' + project.memberRefs.length : 'Открыть проект' }}
            </FxButton>
          </div>
        </article>
      </div>

      <template v-if="after" #footer>
        <div class="projects-footer">
          <FxText depth="3">Загружено {{ projects.length }} проектов</FxText>
          <FxButton :loading="loadingMore" @click="load('more')">Показать ещё</FxButton>
        </div>
      </template>
    </FxSurface>

    <ProjectWizard
      :key="session.contextEpoch"
      :show="creating"
      @close="creating = false"
      @created="(id) => { created = id; creating = false }"
      @after-leave="finish"
    />
  </section>
</template>

<style scoped lang="scss">
.projects-registry {
  container-type: inline-size;
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.projects-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs) var(--spacing-sm);
  min-width: 0;

  &__search {
    flex: 1 1 200px;
    min-width: 0;
    max-width: 340px;
  }

  &__filters {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: var(--spacing-2xs);
    min-width: 0;
  }

  &__view {
    margin-inline-start: auto;
    flex-shrink: 0;
  }
}

.projects-visibility {
  width: 152px;
}

.projects-scope-note {
  margin-block-start: var(--spacing-xs);
  font-size: var(--text-xs);
  color: var(--color-text-muted);
}

.projects-inline-alert {
  margin-block-start: var(--spacing-xs);
}

.projects-table-wrap {
  width: 100%;
  overflow-x: auto;
}

.projects-table {
  width: 100%;

  th {
    white-space: nowrap;
    font-size: var(--text-xs);
    font-weight: 600;
    color: var(--color-text-muted);
  }
}

.projects-col-actions {
  width: 48px;
  text-align: right;
}

.projects-lead {
  display: flex;
  align-items: flex-start;
  gap: var(--spacing-xs);
  min-width: 0;

  &__body {
    display: flex;
    flex-direction: column;
    gap: 2px;
    min-width: 0;
  }
}

.projects-cover {
  display: grid;
  place-items: center;
  width: 36px;
  height: 36px;
  border-radius: var(--radius-md);
  background: var(--gradient-brand);
  color: var(--color-on-primary);
  font-size: var(--text-xs);
  font-weight: 700;
  flex-shrink: 0;
  user-select: none;

  &--sm {
    width: 32px;
    height: 32px;
  }
}

.projects-name {
  max-width: 100%;
  font-size: var(--text-base);
  font-weight: 600;
  justify-content: flex-start;
}

.projects-meta-line {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: var(--text-xs);
  min-width: 0;
}

.projects-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  margin-top: 2px;
}

.projects-owner {
  display: inline-flex;
  align-items: center;
  gap: var(--spacing-2xs);
  min-width: 0;
  max-width: 180px;
}

.projects-avatar-guard {
  display: inline-flex;
  flex-shrink: 0;
  pointer-events: none;
}

.projects-members {
  display: flex;
  align-items: center;
  gap: var(--spacing-xs);
  min-width: 0;
}

.projects-avatar-stack {
  display: inline-flex;
  align-items: center;

  .projects-avatar-guard + .projects-avatar-guard {
    margin-inline-start: -8px;
  }
}

.projects-members-btn {
  font-size: var(--text-sm);
  white-space: nowrap;
}

.projects-activity {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 2px;
}

.projects-date {
  font-size: var(--text-xs);
  white-space: nowrap;
}

.projects-cell-actions {
  text-align: right;
  white-space: nowrap;
}

.projects-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(100%, 272px), 1fr));
  gap: var(--spacing-sm);
  padding: var(--spacing-sm);
}

.projects-card {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
  min-width: 0;
  padding: var(--spacing-sm);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  background: var(--color-bg-elevated);
  box-shadow: var(--shadow-sm);

  &__head {
    display: flex;
    align-items: flex-start;
    gap: var(--spacing-xs);
    min-width: 0;
  }

  &__title {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 2px;
  }

  &__goal {
    font-size: var(--text-sm);
    color: var(--color-text-muted);
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
  }

  &__badges {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
  }

  &__foot {
    margin-top: auto;
    padding-top: var(--spacing-2xs);
    border-top: 1px solid var(--color-border);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--spacing-xs);
    min-width: 0;
  }
}

.projects-footer {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-xs);
}

.sr-only {
  position: absolute;
  width: 1px;
  height: 1px;
  padding: 0;
  margin: -1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
  border: 0;
}

@container (max-width: 720px) {
  .projects-toolbar {
    &__search {
      flex-basis: 100%;
      max-width: none;
    }

    &__view {
      margin-inline-start: 0;
      width: 100%;
    }
  }

  .projects-visibility {
    flex: 1 1 140px;
  }

  .projects-table {
    thead {
      display: none;
    }

    tbody,
    tr {
      display: grid;
    }

    tr {
      grid-template-columns: minmax(0, 1fr) auto;
      grid-template-areas:
        'main actions'
        'owner visibility'
        'members activity';
      align-items: center;
      gap: var(--spacing-2xs) var(--spacing-xs);
      padding: var(--spacing-sm);
      border-bottom: 1px solid var(--color-border);
    }

    td {
      display: block;
      height: auto !important;
      padding: 0 !important;
      border: 0 !important;
      min-width: 0;
    }
  }

  .projects-cell-main { grid-area: main; }
  .projects-cell-actions { grid-area: actions; align-self: start; }
  .projects-cell-owner { grid-area: owner; }
  .projects-cell-visibility { grid-area: visibility; justify-self: end; }
  .projects-cell-members { grid-area: members; }
  .projects-cell-activity { grid-area: activity; align-items: flex-end; }
  .projects-activity { align-items: flex-end; }
  .projects-avatar-stack { display: none; }
}

@media (max-width: 767px), (pointer: coarse) {
  .projects-toolbar__filters :deep(button),
  .projects-menu-btn {
    min-height: var(--layout-touch-target);
    min-width: var(--layout-touch-target);
  }
}
</style>
