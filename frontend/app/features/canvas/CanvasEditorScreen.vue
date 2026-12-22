<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useHead } from '#imports'
import { useRoute, useRouter } from 'vue-router'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxEmptyState from '~/components/ui/FxEmptyState.vue'
import FxPageHeader from '~/components/ui/FxPageHeader.vue'
import FxSearchInput from '~/components/ui/FxSearchInput.vue'
import { useSessionStore } from '~/stores/session.store'
import CanvasEditor from './CanvasEditor.vue'
import TemplatePreview from './TemplatePreview.vue'
import {
  CANVAS_TEMPLATES,
  DEFAULT_BOARD_FOLDERS,
  buildBoardsRouteQuery,
  cloneBoardRecord,
  createBoardRecord,
  filterAndSortBoards,
  formatBoardDate,
  formatObjectCount,
  getBoardsScopeKey,
  getTemplateMeta,
  loadBoardRecords,
  loadBoardViewport,
  saveBoardRecords,
  saveBoardViewport,
  upsertBoardRecord,
  type BoardListView,
  type BoardRecord,
  type BoardSortMode,
  type CanvasTemplateId,
  type CanvasTemplateMeta,
} from './boardGallery'
import {
  buildLinkTargetRoute,
  cloneCanvasScene,
  emptyCanvasScene,
  getLinkKindLabel,
  getLinkTargetId,
  loadCanvasSnapshot,
  type CanvasAccessError,
  type CanvasObjectLink,
  type CanvasScene,
  type CanvasViewport,
} from './scene'

useHead({ title: 'Доски' })

const route = useRoute()
const router = useRouter()
const session = useSessionStore()

const workspaceParam = computed(() => (
  typeof route.query.workspace === 'string' && route.query.workspace
    ? route.query.workspace
    : (session.activeAccountId ?? null)
))
const companyParam = computed(() => (
  typeof route.query.company === 'string' && route.query.company
    ? route.query.company
    : (session.activeCompanyId ?? null)
))
const scopeKey = computed(() => getBoardsScopeKey(workspaceParam.value, companyParam.value))
const currentOwner = computed(() => session.identity?.fullName || session.identity?.email || 'Вы')

const records = ref<BoardRecord[]>([])
watch(
  scopeKey,
  (key) => {
    records.value = loadBoardRecords(key)
  },
  { immediate: true },
)

const activeNodeId = computed(() => (
  typeof route.query.node === 'string' && route.query.node.trim() ? route.query.node : null
))
const activeRevisionId = computed(() => (
  typeof route.query.revision === 'string' && route.query.revision.trim() ? route.query.revision : ''
))
const activeFocusObjectId = computed(() => (
  typeof route.query.focusObject === 'string' && route.query.focusObject.trim() ? route.query.focusObject : null
))

const activeRecord = computed<BoardRecord | null>(() => {
  if (!activeNodeId.value) return null
  return records.value.find((item) => item.id === activeNodeId.value) ?? null
})

const editorRef = ref<InstanceType<typeof CanvasEditor> | null>(null)
const activeScene = ref<CanvasScene>(emptyCanvasScene())
const activeLinks = ref<Record<string, CanvasObjectLink>>({})
const activeViewport = ref<CanvasViewport>({ x: 0, y: 0, scale: 1 })
const activeTitle = ref('Новая доска')
const activeEtag = ref('')
const activeSyncStatus = ref<'local-draft' | 'saved'>('local-draft')
const activeReadOnly = ref(false)
const activeAccessError = ref<CanvasAccessError | null>(null)
const activeLoadError = ref('')
const activeLoading = ref(false)
const activeLinkPanel = ref<{ objectId: string; link: CanvasObjectLink } | null>(null)

let activeLoadSeq = 0

async function fetchRemoteBoard(nodeId: string, revisionId?: string, rebase = false) {
  const seq = ++activeLoadSeq
  activeLoading.value = true
  activeLoadError.value = ''
  if (!rebase) {
    activeAccessError.value = null
  }
  try {
    const result = await loadCanvasSnapshot(nodeId, revisionId || null)
    if (seq !== activeLoadSeq) return
    if (result.status === 'loaded') {
      const snap = result.snapshot
      activeAccessError.value = null
      activeLoadError.value = ''
      activeTitle.value = snap.name
      activeReadOnly.value = !snap.abilities.edit || snap.mode === 'pin'
      if (rebase && editorRef.value) {
        activeEtag.value = snap.etag
        activeSyncStatus.value = snap.etag ? 'saved' : 'local-draft'
        editorRef.value.applyRebasedBase(snap.content, snap.etag)
        return
      }
      activeScene.value = cloneCanvasScene(snap.content)
      activeEtag.value = snap.etag
      activeSyncStatus.value = snap.etag ? 'saved' : 'local-draft'
      if (!revisionId && activeRecord.value) {
        const updated: BoardRecord = {
          ...activeRecord.value,
          title: snap.name,
          etag: snap.etag,
          syncStatus: snap.etag ? 'saved' : 'local-draft',
          scene: cloneCanvasScene(snap.content),
        }
        persistRecords(upsertBoardRecord(records.value, updated))
      }
    } else if (result.status === 'forbidden' || result.status === 'not_found') {
      // Fail-closed: hide cached content immediately on 403/404
      activeAccessError.value = { statusCode: result.statusCode, message: result.message }
      activeScene.value = emptyCanvasScene()
      activeLinks.value = {}
      activeLinkPanel.value = null
      activeReadOnly.value = true
    } else {
      activeLoadError.value = result.message
    }
  } finally {
    if (seq === activeLoadSeq) {
      activeLoading.value = false
    }
  }
}

watch(
  [activeNodeId, activeRevisionId, scopeKey],
  ([nodeId, revisionId, key]) => {
    activeLinkPanel.value = null
    activeAccessError.value = null
    activeLoadError.value = ''
    if (!nodeId) return
    activeViewport.value = loadBoardViewport(key, nodeId)
    const existing = records.value.find((item) => item.id === nodeId)
    if (revisionId) {
      // Always verify access when a specific version/revision is requested
      activeScene.value = emptyCanvasScene()
      activeLinks.value = {}
      activeTitle.value = existing?.title ?? 'Версия доски'
      activeEtag.value = ''
      activeReadOnly.value = true
      void fetchRemoteBoard(nodeId, revisionId)
      return
    }
    if (existing) {
      const cloned = cloneBoardRecord(existing)
      activeScene.value = cloned.scene
      activeLinks.value = cloned.links ? { ...cloned.links } : {}
      activeTitle.value = cloned.title
      activeEtag.value = cloned.etag
      activeSyncStatus.value = cloned.syncStatus
      activeReadOnly.value = false
      // Only check server automatically for already-persisted server boards, never local drafts
      if (cloned.syncStatus === 'saved' && cloned.etag) {
        void fetchRemoteBoard(nodeId)
      }
    } else {
      activeScene.value = emptyCanvasScene()
      activeLinks.value = {}
      activeTitle.value = 'Новая доска'
      activeEtag.value = ''
      activeSyncStatus.value = 'local-draft'
      activeReadOnly.value = false
      void fetchRemoteBoard(nodeId)
    }
  },
  { immediate: true },
)

const parseView = (value: unknown): BoardListView => (value === 'list' ? 'list' : 'grid')
const parseSort = (value: unknown): BoardSortMode => (value === 'name' ? 'name' : 'updated')

const search = ref('')
const listView = ref<BoardListView>(parseView(route.query.view))
const sortMode = ref<BoardSortMode>(parseSort(route.query.sort))

watch(
  () => [route.query.view, route.query.sort] as const,
  ([qView, qSort]) => {
    if (activeNodeId.value) return
    listView.value = parseView(qView)
    sortMode.value = parseSort(qSort)
  },
)

const filteredBoards = computed(() => filterAndSortBoards(records.value, search.value, sortMode.value))

function persistRecords(next: BoardRecord[]) {
  records.value = next
  saveBoardRecords(scopeKey.value, next)
}

function setListView(next: BoardListView) {
  listView.value = next
  void router.replace({
    path: '/drive/boards',
    query: buildBoardsRouteQuery(route.query, { view: next }),
  })
}

function setSortMode(next: BoardSortMode) {
  sortMode.value = next
  void router.replace({
    path: '/drive/boards',
    query: buildBoardsRouteQuery(route.query, { sort: next }),
  })
}

// Template preview modal
const previewTemplate = ref<CanvasTemplateMeta | null>(null)
function openPreview(template: CanvasTemplateMeta) {
  previewTemplate.value = template
}
function closePreview() {
  previewTemplate.value = null
}

// Creation dialog
const createOpen = ref(false)
const createTemplateId = ref<CanvasTemplateId>('blank')
const createTitle = ref('')
const createFolder = ref<string>(DEFAULT_BOARD_FOLDERS[0]!)
const createError = ref('')

const createTemplateMeta = computed(() => getTemplateMeta(createTemplateId.value))

function openCreateDialog(templateId: CanvasTemplateId = 'blank') {
  previewTemplate.value = null
  const meta = getTemplateMeta(templateId)
  createTemplateId.value = meta.id
  createTitle.value = meta.id === 'blank' ? 'Новая доска' : meta.label
  createFolder.value = DEFAULT_BOARD_FOLDERS[0]!
  createError.value = ''
  createOpen.value = true
}

function closeCreateDialog() {
  createOpen.value = false
  createError.value = ''
}

function usePreviewTemplate() {
  if (!previewTemplate.value) return
  openCreateDialog(previewTemplate.value.id)
}

function confirmCreateBoard() {
  const trimmedTitle = createTitle.value.trim()
  if (!trimmedTitle) {
    createError.value = 'Укажите название доски'
    return
  }
  const trimmedFolder = createFolder.value.trim() || DEFAULT_BOARD_FOLDERS[0]!
  const record = createBoardRecord({
    title: trimmedTitle,
    templateId: createTemplateId.value,
    folder: trimmedFolder,
    owner: currentOwner.value,
  })
  persistRecords(upsertBoardRecord(records.value, record))
  createOpen.value = false
  createError.value = ''
  openBoard(record.id)
}

function openBoard(nodeId: string) {
  const existing = records.value.find((item) => item.id === nodeId)
  activeViewport.value = loadBoardViewport(scopeKey.value, nodeId)
  if (existing) {
    const cloned = cloneBoardRecord(existing)
    activeScene.value = cloned.scene
    activeLinks.value = cloned.links ? { ...cloned.links } : {}
    activeTitle.value = cloned.title
    activeEtag.value = cloned.etag
    activeSyncStatus.value = cloned.syncStatus
    activeReadOnly.value = false
    activeAccessError.value = null
  }
  void router.push({
    path: '/drive/boards',
    query: buildBoardsRouteQuery(route.query, { node: nodeId, revision: null, focusObject: null }),
  })
}

function closeBoard() {
  activeLinkPanel.value = null
  void router.push({
    path: '/drive/boards',
    query: buildBoardsRouteQuery(route.query, { node: null, revision: null, focusObject: null }),
  })
}

function handleViewportChange(nextViewport: CanvasViewport) {
  if (!activeNodeId.value) return
  activeViewport.value = { ...nextViewport }
  saveBoardViewport(scopeKey.value, activeNodeId.value, nextViewport)
}

function handleLinksChange(nextLinks: Record<string, CanvasObjectLink>) {
  if (!activeNodeId.value || activeAccessError.value) return
  activeLinks.value = { ...nextLinks }
  if (!activeRecord.value) return
  const updated: BoardRecord = {
    ...activeRecord.value,
    updatedAt: new Date().toISOString(),
    links: Object.keys(nextLinks).length > 0 ? { ...nextLinks } : undefined,
  }
  persistRecords(upsertBoardRecord(records.value, updated))
}

function handleOpenLink(payload: { objectId: string; link: CanvasObjectLink }) {
  activeLinkPanel.value = {
    objectId: payload.objectId,
    link: { ...payload.link },
  }
}

function closeLinkPanelAndReturn() {
  const returnObjectId = activeLinkPanel.value?.objectId ?? null
  activeLinkPanel.value = null
  if (returnObjectId) {
    void editorRef.value?.focusObject(returnObjectId)
  }
}

const activeLinkTargetRoute = computed(() => {
  if (!activeLinkPanel.value || !activeNodeId.value) return null
  return buildLinkTargetRoute(activeLinkPanel.value.link, {
    workspace: workspaceParam.value,
    company: companyParam.value,
    returnNodeId: activeNodeId.value,
    returnObjectId: activeLinkPanel.value.objectId,
    returnRevisionId: activeRevisionId.value || null,
  })
})

const activeLinkHref = computed(() => {
  const target = activeLinkTargetRoute.value
  if (!target) return '#'
  return router.resolve(target).href
})

function openFullLinkTarget() {
  const target = activeLinkTargetRoute.value
  if (!target) return
  void router.push(target)
}

function handleReloadBase() {
  if (!activeNodeId.value) return
  void fetchRemoteBoard(activeNodeId.value, undefined, true)
}

function handleRetryLoad() {
  if (!activeNodeId.value) return
  void fetchRemoteBoard(activeNodeId.value, activeRevisionId.value || undefined)
}

function handleAccessDenied(err: CanvasAccessError) {
  activeAccessError.value = err
  activeLinkPanel.value = null
  activeReadOnly.value = true
}

function handleRebased(nextEtag: string, rebasedScene: CanvasScene) {
  if (!activeNodeId.value) return
  activeEtag.value = nextEtag
  activeScene.value = cloneCanvasScene(rebasedScene)
  if (activeRecord.value) {
    const updated: BoardRecord = {
      ...activeRecord.value,
      etag: nextEtag,
      updatedAt: new Date().toISOString(),
      scene: cloneCanvasScene(rebasedScene),
    }
    persistRecords(upsertBoardRecord(records.value, updated))
  }
}

function handleSceneChange(nextScene: CanvasScene) {
  if (!activeNodeId.value || activeAccessError.value) return
  const base = activeRecord.value ?? {
    id: activeNodeId.value,
    title: activeTitle.value,
    templateId: 'blank' as CanvasTemplateId,
    folder: DEFAULT_BOARD_FOLDERS[0]!,
    owner: currentOwner.value,
    updatedAt: new Date().toISOString(),
    syncStatus: 'local-draft' as const,
    etag: activeEtag.value,
    scene: emptyCanvasScene(),
  }
  const updated: BoardRecord = {
    ...base,
    updatedAt: new Date().toISOString(),
    scene: cloneCanvasScene(nextScene),
  }
  activeScene.value = cloneCanvasScene(nextScene)
  persistRecords(upsertBoardRecord(records.value, updated))
}

function handleBoardSaved(nextEtag: string, savedScene: CanvasScene) {
  if (!activeNodeId.value) return
  const base = activeRecord.value ?? {
    id: activeNodeId.value,
    title: activeTitle.value,
    templateId: 'blank' as CanvasTemplateId,
    folder: DEFAULT_BOARD_FOLDERS[0]!,
    owner: currentOwner.value,
    updatedAt: new Date().toISOString(),
    syncStatus: 'local-draft' as const,
    etag: '',
    scene: emptyCanvasScene(),
  }
  const confirmed = nextEtag.length > 0
  const updated: BoardRecord = {
    ...base,
    updatedAt: new Date().toISOString(),
    etag: nextEtag,
    syncStatus: confirmed ? 'saved' : 'local-draft',
    scene: cloneCanvasScene(savedScene),
  }
  activeEtag.value = nextEtag
  activeSyncStatus.value = updated.syncStatus
  activeScene.value = cloneCanvasScene(savedScene)
  persistRecords(upsertBoardRecord(records.value, updated))
}

function handleEditorCloseRequest() {
  if (activeLinkPanel.value) {
    closeLinkPanelAndReturn()
    return
  }
  closeBoard()
}

function deleteBoard(nodeId: string) {
  persistRecords(records.value.filter((item) => item.id !== nodeId))
}

function resetSearch() {
  search.value = ''
}

function onDialogKeydown(event: KeyboardEvent) {
  if (event.key !== 'Escape') return
  event.preventDefault()
  event.stopPropagation()
  if (createOpen.value) closeCreateDialog()
  else if (previewTemplate.value) closePreview()
}
</script>

<template>
  <main class="boards-page">
    <section v-if="activeNodeId" class="boards-editor-shell" aria-label="Открытая доска">
      <div class="boards-editor-bar">
        <FxButton size="small" data-testid="boards-back-btn" @click="closeBoard">
          ← К галерее
        </FxButton>
        <span
          class="boards-status-pill"
          :data-sync-status="activeSyncStatus"
        >
          {{ activeSyncStatus === 'saved' && activeEtag ? `Сохранено (${activeEtag})` : 'Локальный черновик' }}
        </span>
      </div>

      <FxAlert
        v-if="!activeAccessError && (activeSyncStatus !== 'saved' || !activeEtag)"
        type="warning"
        data-testid="boards-local-draft-alert"
        title="Локальный черновик: изменения хранятся только в этом браузере до сохранения на сервере."
      />

      <div class="boards-editor-layout">
        <CanvasEditor
          ref="editorRef"
          :node-id="activeNodeId"
          :title="activeTitle"
          :initial-scene="activeScene"
          :initial-etag="activeEtag"
          :initial-viewport="activeViewport"
          :initial-links="activeLinks"
          :initial-selected-id="activeFocusObjectId"
          :revision-id="activeRevisionId"
          :read-only="activeReadOnly"
          :access-error="activeAccessError"
          :load-error="activeLoadError"
          :loading="activeLoading"
          :is-process-diagram="activeRecord?.templateId === 'bpmn-flow'"
          @close="handleEditorCloseRequest"
          @saved="handleBoardSaved"
          @scene-change="handleSceneChange"
          @viewport-change="handleViewportChange"
          @links-change="handleLinksChange"
          @open-link="handleOpenLink"
          @reload-base="handleReloadBase"
          @retry-load="handleRetryLoad"
          @access-denied="handleAccessDenied"
          @rebased="handleRebased"
        />

        <aside
          v-if="activeLinkPanel && !activeAccessError"
          class="boards-link-panel"
          role="complementary"
          aria-label="Связанный объект"
          data-testid="boards-link-panel"
        >
          <header class="boards-link-panel__head">
            <div>
              <h2>{{ getLinkKindLabel(activeLinkPanel.link.kind) }}</h2>
              <p>{{ activeLinkPanel.link.label || getLinkTargetId(activeLinkPanel.link) }}</p>
            </div>
            <FxButton size="small" data-testid="boards-link-return-btn" @click="closeLinkPanelAndReturn">
              Вернуться к узлу
            </FxButton>
          </header>
          <div class="boards-link-panel__body">
            <dl class="boards-link-meta">
              <div><dt>Тип связи</dt><dd>{{ getLinkKindLabel(activeLinkPanel.link.kind) }}</dd></div>
              <div><dt>Идентификатор</dt><dd>{{ getLinkTargetId(activeLinkPanel.link) }}</dd></div>
              <div><dt>Узел холста</dt><dd>{{ activeLinkPanel.objectId }}</dd></div>
            </dl>
            <p class="boards-link-hint">
              Позиция и масштаб холста сохранены. Нажмите «Вернуться к узлу» или Escape, чтобы продолжить работу со схемой.
            </p>
            <div class="boards-link-actions">
              <FxButton type="primary" size="small" data-testid="boards-link-open-full" @click="openFullLinkTarget">
                Открыть карточку
              </FxButton>
              <a
                class="boards-link-anchor"
                :href="activeLinkHref"
                data-testid="boards-link-href"
                @click.prevent="openFullLinkTarget"
              >
                Перейти по прямой ссылке
              </a>
            </div>
          </div>
        </aside>
      </div>
    </section>

    <section v-else class="boards-gallery" aria-label="Галерея досок">
      <FxPageHeader
        title="Свободные холсты"
        description="Создайте пустую доску, выберите шаблон или продолжите работу с недавними черновиками"
      >
        <template #primary>
          <FxButton type="primary" data-testid="boards-new-btn" @click="openCreateDialog('blank')">
            Новая доска
          </FxButton>
        </template>
      </FxPageHeader>

      <section class="boards-section" aria-label="Шаблоны свободного холста">
        <div class="boards-section__head">
          <h2>Шаблоны</h2>
          <span class="boards-section__meta">{{ CANVAS_TEMPLATES.length }} готовых макета</span>
        </div>

        <div class="boards-templates-grid">
          <article
            v-for="tpl in CANVAS_TEMPLATES"
            :key="tpl.id"
            class="template-card"
            :data-template-card="tpl.id"
          >
            <button
              type="button"
              class="template-card__preview-btn"
              :aria-label="`Предпросмотр шаблона ${tpl.label}`"
              @click="openPreview(tpl)"
            >
              <TemplatePreview :template-id="tpl.id" />
            </button>
            <div class="template-card__body">
              <div class="template-card__title-row">
                <h3>{{ tpl.label }}</h3>
                <span class="template-card__count">{{ formatObjectCount(tpl.objectCount) }}</span>
              </div>
              <p class="template-card__desc">{{ tpl.description }}</p>
              <p class="template-card__purpose">{{ tpl.purpose }}</p>
              <div class="template-card__actions">
                <FxButton
                  type="primary"
                  size="small"
                  :data-template-create="tpl.id"
                  @click="openCreateDialog(tpl.id)"
                >
                  Создать
                </FxButton>
                <FxButton
                  size="small"
                  :data-template-preview="tpl.id"
                  @click="openPreview(tpl)"
                >
                  Просмотр
                </FxButton>
              </div>
            </div>
          </article>
        </div>
      </section>

      <section class="boards-section" aria-label="Недавние доски">
        <div class="boards-section__head boards-recent-head">
          <div>
            <h2>Недавние доски</h2>
            <span class="boards-section__meta">
              {{ records.length ? `${records.length} шт.` : 'Локальных и сохранённых досок пока нет' }}
            </span>
          </div>

          <div v-if="records.length > 0" class="boards-controls">
            <FxSearchInput
              v-model="search"
              class="boards-search"
              placeholder="Поиск по названию, папке или автору"
            />
            <div class="boards-view-toggle" role="group" aria-label="Вид списка досок">
              <FxButton
                size="small"
                :type="listView === 'grid' ? 'primary' : 'default'"
                :aria-pressed="listView === 'grid'"
                data-testid="boards-view-grid"
                @click="setListView('grid')"
              >
                Сетка
              </FxButton>
              <FxButton
                size="small"
                :type="listView === 'list' ? 'primary' : 'default'"
                :aria-pressed="listView === 'list'"
                data-testid="boards-view-list"
                @click="setListView('list')"
              >
                Список
              </FxButton>
            </div>
            <label class="boards-sort">
              <span class="sr-only">Сортировка</span>
              <select
                :value="sortMode"
                aria-label="Сортировка досок"
                data-testid="boards-sort-select"
                @change="setSortMode(($event.target as HTMLSelectElement).value as BoardSortMode)"
              >
                <option value="updated">По дате</option>
                <option value="name">По имени</option>
              </select>
            </label>
          </div>
        </div>

        <FxEmptyState
          v-if="records.length === 0"
          data-testid="boards-empty-state"
          title="Недавних досок пока нет"
          description="Создайте пустой холст или выберите один из шаблонов выше. До первого сохранения доска помечается как локальный черновик."
          action-label="Новая доска"
          @action="openCreateDialog('blank')"
        />

        <FxEmptyState
          v-else-if="filteredBoards.length === 0"
          variant="search"
          data-testid="boards-search-empty"
          title="Ничего не найдено"
          description="Попробуйте изменить запрос или сбросить фильтр."
          reset-label="Сбросить поиск"
          @reset="resetSearch"
        />

        <div
          v-else-if="listView === 'grid'"
          class="boards-recent-grid"
          data-testid="boards-recent-grid"
        >
          <article
            v-for="board in filteredBoards"
            :key="board.id"
            class="recent-card"
            :data-board-card="board.id"
          >
            <button
              type="button"
              class="recent-card__preview-btn"
              :aria-label="`Открыть доску ${board.title}`"
              @click="openBoard(board.id)"
            >
              <TemplatePreview :scene="board.scene" />
            </button>
            <div class="recent-card__body">
              <div class="recent-card__head">
                <h3 class="recent-card__title">{{ board.title }}</h3>
                <span class="boards-status-pill" :data-sync-status="board.syncStatus">
                  {{ board.syncStatus === 'saved' && board.etag ? 'Сохранено' : 'Локальный черновик' }}
                </span>
              </div>
              <dl class="recent-card__meta">
                <div><dt>Папка</dt><dd>{{ board.folder }}</dd></div>
                <div><dt>Владелец</dt><dd>{{ board.owner }}</dd></div>
                <div><dt>Обновлено</dt><dd><time :datetime="board.updatedAt">{{ formatBoardDate(board.updatedAt) }}</time></dd></div>
              </dl>
              <div class="recent-card__actions">
                <FxButton type="primary" size="small" :data-board-open="board.id" @click="openBoard(board.id)">
                  Открыть
                </FxButton>
                <FxButton size="small" :data-board-delete="board.id" @click="deleteBoard(board.id)">
                  Удалить
                </FxButton>
              </div>
            </div>
          </article>
        </div>

        <ul v-else class="boards-recent-list" data-testid="boards-recent-list">
          <li
            v-for="board in filteredBoards"
            :key="board.id"
            class="recent-row"
            :data-board-card="board.id"
          >
            <div class="recent-row__thumb">
              <TemplatePreview :scene="board.scene" />
            </div>
            <div class="recent-row__info">
              <div class="recent-card__head">
                <h3 class="recent-card__title">{{ board.title }}</h3>
                <span class="boards-status-pill" :data-sync-status="board.syncStatus">
                  {{ board.syncStatus === 'saved' && board.etag ? 'Сохранено' : 'Локальный черновик' }}
                </span>
              </div>
              <p class="recent-row__sub">
                {{ board.folder }} · {{ board.owner }} ·
                <time :datetime="board.updatedAt">{{ formatBoardDate(board.updatedAt) }}</time>
              </p>
            </div>
            <div class="recent-row__actions">
              <FxButton type="primary" size="small" :data-board-open="board.id" @click="openBoard(board.id)">
                Открыть
              </FxButton>
              <FxButton size="small" :data-board-delete="board.id" @click="deleteBoard(board.id)">
                Удалить
              </FxButton>
            </div>
          </li>
        </ul>
      </section>
    </section>

    <div
      v-if="previewTemplate"
      class="boards-modal-backdrop"
      role="dialog"
      aria-modal="true"
      aria-label="Просмотр шаблона"
      data-testid="boards-preview-modal"
      @keydown="onDialogKeydown"
      @click.self="closePreview"
    >
      <div class="boards-modal boards-modal--preview">
        <header class="boards-modal__head">
          <div>
            <h2>{{ previewTemplate.label }}</h2>
            <p>{{ formatObjectCount(previewTemplate.objectCount) }}</p>
          </div>
          <FxButton size="small" data-testid="boards-preview-close" @click="closePreview">
            Закрыть
          </FxButton>
        </header>
        <div class="boards-modal__body">
          <TemplatePreview :template-id="previewTemplate.id" large />
          <p>{{ previewTemplate.description }}</p>
          <p class="template-card__purpose">{{ previewTemplate.purpose }}</p>
        </div>
        <footer class="boards-modal__foot">
          <FxButton @click="closePreview">Закрыть</FxButton>
          <FxButton type="primary" data-testid="boards-preview-use" @click="usePreviewTemplate">
            Использовать шаблон
          </FxButton>
        </footer>
      </div>
    </div>

    <div
      v-if="createOpen"
      class="boards-modal-backdrop"
      role="dialog"
      aria-modal="true"
      aria-label="Создание доски"
      data-testid="boards-create-modal"
      @keydown="onDialogKeydown"
      @click.self="closeCreateDialog"
    >
      <form class="boards-modal" @submit.prevent="confirmCreateBoard">
        <header class="boards-modal__head">
          <div>
            <h2>Новая доска</h2>
            <p>Шаблон: {{ createTemplateMeta.label }}</p>
          </div>
          <FxButton size="small" @click="closeCreateDialog">Закрыть</FxButton>
        </header>

        <div class="boards-modal__body">
          <TemplatePreview :template-id="createTemplateMeta.id" />

          <label class="boards-field">
            <span>Название доски</span>
            <input
              v-model="createTitle"
              type="text"
              maxlength="120"
              required
              data-testid="boards-create-title"
              placeholder="Например, План спринта"
            />
          </label>

          <label class="boards-field">
            <span>Папка</span>
            <input
              v-model="createFolder"
              type="text"
              list="boards-folder-options"
              maxlength="120"
              data-testid="boards-create-folder"
              placeholder="Корень диска"
            />
            <datalist id="boards-folder-options">
              <option v-for="folder in DEFAULT_BOARD_FOLDERS" :key="folder" :value="folder" />
            </datalist>
          </label>

          <p v-if="createError" class="boards-field-error" role="alert">{{ createError }}</p>

          <FxAlert
            type="warning"
            title="Новая доска откроется как локальный черновик до первого сохранения на сервере."
          />
        </div>

        <footer class="boards-modal__foot">
          <FxButton @click="closeCreateDialog">Отмена</FxButton>
          <FxButton type="primary" attr-type="submit" data-testid="boards-create-submit">
            Создать доску
          </FxButton>
        </footer>
      </form>
    </div>
  </main>
</template>

<style scoped>
.boards-page {
  height: 100%;
  min-width: 0;
  display: flex;
  flex-direction: column;
  overflow-x: hidden;
}

.boards-editor-shell {
  height: 100%;
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding: 12px;
  min-width: 0;
}

.boards-editor-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.boards-editor-layout {
  flex: 1;
  display: flex;
  gap: 10px;
  min-width: 0;
  min-height: 0;
}

.boards-editor-layout > .canvas-editor {
  flex: 1;
  min-width: 0;
}

.boards-link-panel {
  width: 300px;
  flex-shrink: 0;
  border: 1px solid var(--color-border, #e2e8f0);
  border-radius: 8px;
  background: var(--color-bg-elevated, #fff);
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding: 14px;
  overflow-y: auto;
}

.boards-link-panel__head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 8px;
  flex-wrap: wrap;
}

.boards-link-panel__head h2 {
  margin: 0;
  font-size: 16px;
}

.boards-link-panel__head p {
  margin: 2px 0 0;
  font-size: 13px;
  color: var(--color-text-muted, #64748b);
  overflow-wrap: anywhere;
}

.boards-link-meta {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin: 0;
  font-size: 13px;
}

.boards-link-meta dt {
  font-size: 11px;
  color: var(--color-text-muted, #64748b);
}

.boards-link-meta dd {
  margin: 0;
  overflow-wrap: anywhere;
}

.boards-link-hint {
  font-size: 12px;
  color: var(--color-text-muted, #64748b);
  margin: 0;
}

.boards-link-actions {
  display: flex;
  flex-direction: column;
  gap: 8px;
  align-items: flex-start;
}

.boards-link-anchor {
  font-size: 12px;
  color: #2563eb;
  text-decoration: underline;
}

.boards-gallery {
  padding: 20px;
  display: flex;
  flex-direction: column;
  gap: 24px;
  min-width: 0;
}

.boards-section {
  display: flex;
  flex-direction: column;
  gap: 12px;
  min-width: 0;
}

.boards-section__head {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  justify-content: space-between;
  gap: 12px;
}

.boards-section__head h2 {
  margin: 0;
  font-size: 18px;
  line-height: 1.3;
}

.boards-section__meta {
  font-size: 13px;
  color: var(--color-text-muted, #64748b);
}

.boards-templates-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
  gap: 12px;
}

.template-card,
.recent-card {
  border: 1px solid var(--color-border, #e2e8f0);
  border-radius: 10px;
  padding: 12px;
  display: flex;
  flex-direction: column;
  gap: 10px;
  min-width: 0;
  background: var(--color-bg-elevated, #fff);
}

.template-card__preview-btn,
.recent-card__preview-btn {
  border: none;
  padding: 0;
  margin: 0;
  background: transparent;
  cursor: pointer;
  width: 100%;
  border-radius: 6px;
}

.template-card__preview-btn:focus-visible,
.recent-card__preview-btn:focus-visible {
  outline: 2px solid var(--color-focus-ring, #2563eb);
  outline-offset: 2px;
}

.template-card__body,
.recent-card__body {
  display: flex;
  flex-direction: column;
  gap: 6px;
  min-width: 0;
  flex: 1;
}

.template-card__title-row,
.recent-card__head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 8px;
  flex-wrap: wrap;
}

.template-card h3,
.recent-card__title {
  margin: 0;
  font-size: 15px;
  line-height: 1.3;
  overflow-wrap: anywhere;
}

.template-card__count {
  font-size: 12px;
  color: var(--color-text-muted, #64748b);
  white-space: nowrap;
}

.template-card__desc,
.template-card__purpose {
  margin: 0;
  font-size: 13px;
  line-height: 1.4;
}

.template-card__purpose {
  color: var(--color-text-muted, #64748b);
}

.template-card__actions,
.recent-card__actions,
.recent-row__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: auto;
  padding-top: 4px;
}

.boards-recent-head {
  align-items: center;
}

.boards-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  min-width: 0;
}

.boards-search {
  min-width: 220px;
  max-width: 100%;
}

.boards-view-toggle {
  display: flex;
  gap: 4px;
}

.boards-sort select {
  height: 30px;
  padding: 0 8px;
  border-radius: 6px;
  border: 1px solid var(--color-border, #e2e8f0);
  background: var(--color-bg-elevated, #fff);
  color: var(--color-text, #0f172a);
}

.boards-recent-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
  gap: 12px;
}

.recent-card__meta {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 4px 10px;
  margin: 0;
  font-size: 12px;
}

.recent-card__meta div {
  min-width: 0;
}

.recent-card__meta dt {
  color: var(--color-text-muted, #64748b);
}

.recent-card__meta dd {
  margin: 0;
  overflow-wrap: anywhere;
}

.boards-recent-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.recent-row {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 10px 12px;
  border: 1px solid var(--color-border, #e2e8f0);
  border-radius: 10px;
  background: var(--color-bg-elevated, #fff);
  min-width: 0;
}

.recent-row__thumb {
  width: 96px;
  flex-shrink: 0;
}

.recent-row__info {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.recent-row__sub {
  margin: 0;
  font-size: 12px;
  color: var(--color-text-muted, #64748b);
  overflow-wrap: anywhere;
}

.boards-status-pill {
  display: inline-flex;
  align-items: center;
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 600;
  white-space: nowrap;
  background: #fef3c7;
  color: #92400e;
}

.boards-status-pill[data-sync-status='saved'] {
  background: #dcfce7;
  color: #166534;
}

.boards-modal-backdrop {
  position: fixed;
  inset: 0;
  z-index: 1200;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 16px;
  background: rgba(15, 23, 42, 0.45);
}

.boards-modal {
  width: min(480px, 100%);
  max-height: calc(100vh - 32px);
  overflow: auto;
  border-radius: 12px;
  border: 1px solid var(--color-border, #e2e8f0);
  background: var(--color-bg-elevated, #fff);
  color: var(--color-text, #0f172a);
  display: flex;
  flex-direction: column;
  gap: 16px;
  padding: 18px;
}

.boards-modal--preview {
  width: min(680px, 100%);
}

.boards-modal__head,
.boards-modal__foot {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
}

.boards-modal__head h2 {
  margin: 0;
  font-size: 18px;
}

.boards-modal__head p {
  margin: 2px 0 0;
  font-size: 13px;
  color: var(--color-text-muted, #64748b);
}

.boards-modal__body {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.boards-field {
  display: flex;
  flex-direction: column;
  gap: 6px;
  font-size: 13px;
  font-weight: 500;
}

.boards-field input {
  min-height: 36px;
  padding: 6px 10px;
  border-radius: 6px;
  border: 1px solid var(--color-border, #cbd5e1);
  background: var(--color-bg-elevated, #fff);
  color: var(--color-text, #0f172a);
}

.boards-field-error {
  margin: 0;
  font-size: 13px;
  color: var(--color-text-danger, #b91c1c);
}

.sr-only {
  position: absolute;
  width: 1px;
  height: 1px;
  padding: 0;
  margin: -1px;
  overflow: hidden;
  clip: rect(0, 0, 0, 0);
  white-space: nowrap;
  border: 0;
}

@media (max-width: 767px) {
  .boards-gallery {
    padding: 12px;
    gap: 18px;
  }

  .boards-editor-shell {
    padding: 8px;
  }

  .boards-editor-layout {
    flex-direction: column;
  }

  .boards-link-panel {
    width: 100%;
    max-height: 50vh;
  }

  .boards-templates-grid {
    grid-template-columns: 1fr;
  }

  .template-card {
    flex-direction: row;
    align-items: flex-start;
  }

  .template-card__preview-btn {
    width: 112px;
    flex-shrink: 0;
  }

  .template-card__actions :deep(button),
  .recent-card__actions :deep(button),
  .recent-row__actions :deep(button),
  .boards-modal__foot :deep(button) {
    min-height: 44px;
  }

  .boards-controls {
    width: 100%;
  }

  .boards-search {
    flex: 1 1 100%;
    min-width: 0;
  }

  .boards-recent-grid {
    grid-template-columns: 1fr;
  }

  .recent-row {
    flex-wrap: wrap;
  }

  .recent-row__thumb {
    width: 84px;
  }

  .recent-row__actions {
    width: 100%;
    justify-content: flex-end;
  }

  .boards-modal-backdrop {
    padding: 0;
    align-items: stretch;
  }

  .boards-modal {
    width: 100%;
    max-height: 100vh;
    height: 100%;
    border-radius: 0;
    border: none;
  }
}
</style>
