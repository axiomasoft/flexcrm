<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useHead } from '#imports'
import { useRoute, useRouter } from 'vue-router'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxEmptyState from '~/components/ui/FxEmptyState.vue'
import FxPageHeader from '~/components/ui/FxPageHeader.vue'
import FxSearchInput from '~/components/ui/FxSearchInput.vue'
import { useSessionStore } from '~/stores/session.store'
import { canvasRequest, createCanvasDocument, loadDrives, loadFolders, type Destination } from './canvasApi'
import { createCanvasSession, exportSessionLinks, exportSessionScene, rebasePendingOntoBase, type PendingGesture } from './sceneSession'
import BoardDeal from './BoardDeal.vue'
import BoardTask from './BoardTask.vue'
import CanvasEditor from './CanvasEditor.vue'
import TemplatePreview from './TemplatePreview.vue'
import {
  CANVAS_TEMPLATES,
  BOARD_ROOT,
  buildBoardsRouteQuery,
  clearBoardViewport,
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
  type CanvasObject,
  type CanvasTemplateId,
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
const scopeKey = computed(() => {
  const { activeAccountId, activeCompanyId, identity, activeRoleId } = session
  if (!identity?.id || !activeRoleId || !activeAccountId || !activeCompanyId ||
    workspaceParam.value !== activeAccountId || companyParam.value !== activeCompanyId) return ''
  return getBoardsScopeKey(activeAccountId, activeCompanyId, identity.id, activeRoleId)
})
const currentOwner = computed(() => session.identity?.fullName || session.identity?.email || 'Вы')
const records = ref<BoardRecord[]>([])
const verified = ref(new Set<string>())
const activeNodeId = computed(() => (
  typeof route.query.node === 'string' && route.query.node.trim() ? route.query.node : null
))
const activeRevisionId = computed(() => (
  typeof route.query.revision === 'string' && route.query.revision.trim() ? route.query.revision : ''
))
const activeFocusObjectId = computed(() => (
  typeof route.query.focusObject === 'string' && route.query.focusObject.trim() ? route.query.focusObject : null
))
const activeRecord = computed(() => records.value.find(item => item.id === activeNodeId.value))
const editorRef = ref<InstanceType<typeof CanvasEditor> | null>(null)
const editorKey = ref(0)
const activeScene = ref<CanvasScene>(emptyCanvasScene())
const activeLinks = ref<Record<string, CanvasObjectLink>>({})
const activeViewport = ref<CanvasViewport>({ x: 0, y: 0, scale: 1 })
const activeTitle = ref('Доска')
const activeEtag = ref('')
const activeReadOnly = ref(true)
const activeAccessError = ref<CanvasAccessError | null>(null)
const activeLoadError = ref('')
const activeLoading = ref(false)
const activeLinkPanel = ref<{ objectId: string; link: CanvasObjectLink } | null>(null)
const activeSyncStatus = computed(() => activeRevisionId.value ? 'revision' : activeRecord.value?.syncStatus)
const destinationOpen = ref(false)
const taskObject = ref<CanvasObject | null>(null)
let lifetime = new AbortController()
let request: ReturnType<typeof canvasRequest>
let createdId = ''

function clearEditor() {
  editorKey.value++
  activeLinkPanel.value = null
  taskObject.value = null
  destinationOpen.value = false
  activeScene.value = emptyCanvasScene()
  activeLinks.value = {}
  activeTitle.value = 'Доска'
  activeEtag.value = ''
  activeViewport.value = { x: 0, y: 0, scale: 1 }
  activeReadOnly.value = true
  activeAccessError.value = null
  activeLoadError.value = ''
  activeLoading.value = false
}

function showRecord(record: BoardRecord, readOnly: boolean) {
  activeScene.value = cloneCanvasScene(record.scene)
  activeTitle.value = record.title
  activeEtag.value = record.etag
  activeReadOnly.value = readOnly
  activeLinks.value = record.links ?? {}
  activeViewport.value = loadBoardViewport(scopeKey.value, record.id)
  editorKey.value++
}

function handleAccessDenied(error: CanvasAccessError) {
  if (activeNodeId.value) deleteBoard(activeNodeId.value)
  clearEditor()
  activeAccessError.value = error
}

async function fetchRemoteBoard(nodeId: string, revisionId: string, rebase = false) {
  if (activeLoading.value) return
  const { signal } = lifetime
  activeLoading.value = true
  activeLoadError.value = ''
  const result = await loadCanvasSnapshot(nodeId, revisionId || null, request)
  if (signal.aborted) return
  activeLoading.value = false
  if (result.status === 'error') {
    activeAccessError.value = null
    activeLoadError.value = result.message
    return
  }
  if (result.status !== 'loaded') {
    handleAccessDenied(result)
    return
  }
  const snap = result.snapshot
  activeAccessError.value = null
  const existing = activeRecord.value
  const readOnly = !snap.abilities.edit || snap.mode === 'pin' || !!revisionId || !snap.etag
  const record: BoardRecord = {
    ...(existing ?? createBoardRecord({ id: nodeId, title: snap.name, templateId: 'blank' })),
    title: snap.name, scene: snap.content, etag: snap.etag, syncStatus: 'saved', pending: [],
  }
  if (revisionId || snap.mode === 'pin') {
    showRecord(record, true)
    return
  }
  verified.value.add(nodeId)
  if (rebase && editorRef.value && !readOnly) {
    activeTitle.value = snap.name
    editorRef.value.applyRebasedBase(snap.content, snap.etag)
    return
  }
  if (existing?.pending?.length && !readOnly) {
    const restored = createCanvasSession(existing.scene, existing.etag, 1, existing.links)
    restored.pendingQueue = existing.pending.slice()
    rebasePendingOntoBase(restored, snap.content, snap.etag)
    record.pending = restored.pendingQueue
    record.scene = exportSessionScene(restored)
    record.links = exportSessionLinks(restored)
    record.syncStatus = restored.pendingQueue.length ? 'dirty' : 'saved'
  }
  if (!readOnly || !existing?.pending?.length) persistRecords(upsertBoardRecord(records.value, record))
  showRecord(record, readOnly)
}

// A gallery opened from storage must not render server previews before authorization.
async function verifyPreviews(signal: AbortSignal) {
  for (const record of records.value) {
    if (record.syncStatus === 'local-draft' || verified.value.has(record.id)) continue
    const result = await loadCanvasSnapshot(record.id, null, request)
    if (signal.aborted) return
    if (result.status === 'loaded') {
      const { snapshot } = result
      if (!record.pending?.length && records.value.includes(record)) {
        persistRecords(upsertBoardRecord(records.value, {
          ...record, scene: snapshot.content, title: snapshot.name, etag: snapshot.etag,
        }))
      }
      verified.value.add(record.id)
    } else if (result.status !== 'error') {
      deleteBoard(record.id)
    }
  }
}

watch(
  [activeNodeId, activeRevisionId, scopeKey, () => session.contextEpoch, () => session.sessionEpoch],
  ([nodeId, revisionId, key, epoch, login], [, , previousKey, previousEpoch, previousLogin]) => {
    lifetime.abort()
    lifetime = new AbortController()
    request = canvasRequest(session, lifetime.signal)
    clearEditor()
    if (key !== previousKey || epoch !== previousEpoch || login !== previousLogin) {
      verified.value.clear()
      records.value = key ? loadBoardRecords(key) : []
      createdId = ''
    }
    if (!key) return
    const justCreated = createdId === nodeId
    createdId = ''
    if (!nodeId) {
      void verifyPreviews(lifetime.signal)
      return
    }
    const record = activeRecord.value
    if (!revisionId && record && (record.syncStatus === 'local-draft' || justCreated)) {
      showRecord(record, false)
      if (justCreated) {
        const { signal } = lifetime
        void nextTick(() => {
          if (!signal.aborted) void editorRef.value?.save()
        })
      }
      return
    }
    verified.value.delete(nodeId)
    void fetchRemoteBoard(nodeId, revisionId)
  },
  { immediate: true },
)
onBeforeUnmount(() => lifetime.abort())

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

const filteredBoards = computed(() => filterAndSortBoards(
  records.value.filter(record => record.syncStatus === 'local-draft' || verified.value.has(record.id)),
  search.value, sortMode.value,
))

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
const createError = ref('')

const createTemplateMeta = computed(() => getTemplateMeta(createTemplateId.value))

function openCreateDialog(templateId: CanvasTemplateId = 'blank') {
  previewTemplate.value = null
  const meta = getTemplateMeta(templateId)
  createTemplateId.value = meta.id
  createTitle.value = meta.id === 'blank' ? 'Новая доска' : meta.label
  void chooseDrive()
  createError.value = ''
  createOpen.value = true
}

function closeCreateDialog() {
  createOpen.value = false
  destinationOpen.value = false
  createError.value = ''
}

function usePreviewTemplate() {
  if (!previewTemplate.value) return
  openCreateDialog(previewTemplate.value.id)
}

const drives = ref<Destination[]>([])
const driveId = ref('')
const folderPath = ref<Destination[]>([])
const folders = ref<Destination[]>([])
const folderError = ref('')
let destinationSeq = 0

async function browseFolders(path: Destination[]) {
  const seq = ++destinationSeq
  folderPath.value = path
  folders.value = []
  folderError.value = ''
  try {
    const children = await loadFolders(request, driveId.value, path.at(-1)?.id)
    if (seq === destinationSeq) folders.value = children
  } catch {
    if (seq === destinationSeq) folderError.value = 'Не удалось загрузить вложенные папки.'
  }
}

async function chooseDrive() {
  const seq = ++destinationSeq
  drives.value = []
  driveId.value = ''
  folders.value = []
  folderPath.value = []
  folderError.value = ''
  try {
    const available = await loadDrives(request)
    if (seq !== destinationSeq) return
    drives.value = available
    driveId.value = available.find(item => item.id === route.query.driveId)?.id ?? available[0]?.id ?? ''
    if (driveId.value) return browseFolders([])
  } catch {
    if (seq !== destinationSeq) return
  }
  folderError.value = 'Диск недоступен. Можно создать локальный черновик и выбрать диск при сохранении.'
}

watch([scopeKey, () => session.contextEpoch, () => session.sessionEpoch], () => {
  destinationSeq++
  closeCreateDialog()
  closePreview()
  search.value = ''
  drives.value = []
  folders.value = []
  folderPath.value = []
})

function selectFolder(id: string) {
  const child = folders.value.find(folder => folder.id === id)
  void browseFolders(child ? [...folderPath.value, child] : folderPath.value.slice(0, folderPath.value.findIndex(f => f.id === id) + 1))
}

const selectedFolder = computed(() => ({
  driveId: driveId.value,
  parentId: folderPath.value.at(-1)?.id ?? null,
  folder: folderPath.value.map(folder => folder.name).join(' / ') || BOARD_ROOT,
}))

function confirmCreateBoard() {
  const title = createTitle.value.trim()
  if (!title) {
    createError.value = 'Укажите название доски'
    return
  }
  const record = {
    ...createBoardRecord({ title, templateId: createTemplateId.value, owner: currentOwner.value }),
    ...selectedFolder.value,
  }
  persistRecords(upsertBoardRecord(records.value, record))
  closeCreateDialog()
  openBoard(record.id)
}

async function createDocument() {
  const draft = activeRecord.value
  if (!draft || draft.syncStatus !== 'local-draft') return
  const { signal } = lifetime
  if (!draft.driveId) {
    await chooseDrive()
    if (signal.aborted) return
    destinationOpen.value = true
    return
  }
  const { id, etag } = await createCanvasDocument(request, draft)
  if (signal.aborted) return
  const current = activeRecord.value!
  const pending = current.scene.objects.map(next => ({
    gestureId: crypto.randomUUID(), objectId: next.id, previous: null, next, createdAt: Date.now(),
  }))
  const record: BoardRecord = { ...current, id, etag, pending, syncStatus: 'dirty' }
  persistRecords(upsertBoardRecord(records.value.filter(item => item.id !== draft.id), record))
  saveBoardViewport(scopeKey.value, id, activeViewport.value)
  clearBoardViewport(scopeKey.value, draft.id)
  verified.value.add(id)
  createdId = id
  const focusObject = editorRef.value?.getSelectedIds().at(-1) ?? null
  await router.replace({ query: buildBoardsRouteQuery(route.query, { node: id, focusObject }) })
}

function confirmDestination() {
  const draft = activeRecord.value
  if (!draft || !driveId.value) return
  persistRecords(upsertBoardRecord(records.value, {
    ...draft, ...selectedFolder.value,
  }))
  destinationOpen.value = false
  const editor = editorRef.value
  void nextTick(() => {
    if (editorRef.value === editor) void editor?.save()
  })
}

function openBoard(nodeId: string) {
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
  if (!activeNodeId.value || activeAccessError.value || activeLoadError.value) return
  activeViewport.value = { ...nextViewport }
  saveBoardViewport(scopeKey.value, activeNodeId.value, nextViewport)
}

function handleLinksChange(nextLinks: Record<string, CanvasObjectLink>) {
  if (!activeNodeId.value || activeAccessError.value || activeReadOnly.value) return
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

async function openFullLinkTarget() {
  const target = activeLinkTargetRoute.value
  const panel = activeLinkPanel.value
  if (!target || !panel) return
  const { signal } = lifetime
  // Keep the return point in browser history even when the destination knows nothing about boards.
  await router.replace({ query: buildBoardsRouteQuery(route.query, { focusObject: panel.objectId }) })
  if (signal.aborted) return
  activeLinkPanel.value = null
  await router.push(target)
}

const dealId = computed(() => {
  const id = activeFocusObjectId.value
  if (!id || !activeScene.value.objects.some(obj => obj.id === id)) return ''
  const link = activeLinks.value[id]
  return link?.kind === 'deal' && getLinkTargetId(link) === route.query.deal ? getLinkTargetId(link) : ''
})

function startTask(objectId: string) {
  const link = activeLinks.value[objectId]
  if (link?.kind === 'task') return handleOpenLink({ objectId, link })
  taskObject.value = activeScene.value.objects.find(item => item.id === objectId) ?? null
}

async function taskCreated(taskId: string, title: string) {
  const target = taskObject.value
  const editor = editorRef.value
  taskObject.value = null
  await nextTick()
  if (target && editorRef.value === editor) editor?.linkTask(target.id, taskId, title)
}

function handleReloadBase() {
  if (activeNodeId.value) void fetchRemoteBoard(activeNodeId.value, '', true)
}

function handleRetryLoad() {
  if (activeNodeId.value) void fetchRemoteBoard(activeNodeId.value, activeRevisionId.value)
}

function handleSceneChange(nextScene: CanvasScene, pending: PendingGesture[], links: Record<string, CanvasObjectLink>) {
  if (!activeRecord.value || activeReadOnly.value || activeAccessError.value) return
  activeScene.value = cloneCanvasScene(nextScene)
  activeLinks.value = links
  if (activeLinkPanel.value && !links[activeLinkPanel.value.objectId]) activeLinkPanel.value = null
  persistRecords(upsertBoardRecord(records.value, {
    ...activeRecord.value, title: activeTitle.value, pending, links, scene: nextScene, etag: activeEtag.value,
    updatedAt: new Date().toISOString(),
    syncStatus: activeRecord.value.syncStatus === 'local-draft' ? 'local-draft' : pending.length ? 'dirty' : 'saved',
  }))
}

function handleEditorCloseRequest() {
  if (dealId.value) return router.replace({ query: {
    ...route.query, deal: undefined, fromBoard: undefined, fromObject: undefined, fromRevision: undefined,
  } })
  if (taskObject.value) {
    taskObject.value = null
    return
  }
  if (activeLinkPanel.value) {
    closeLinkPanelAndReturn()
    return
  }
  closeBoard()
}

function deleteBoard(nodeId: string) {
  verified.value.delete(nodeId)
  clearBoardViewport(scopeKey.value, nodeId)
  persistRecords(records.value.filter((item) => item.id !== nodeId))
}

function resetSearch() {
  search.value = ''
}

function onDialogKeydown(event: KeyboardEvent) {
  if (event.key !== 'Escape') return
  event.preventDefault()
  event.stopPropagation()
  if (createOpen.value || destinationOpen.value) closeCreateDialog()
  else if (previewTemplate.value) closePreview()
}
</script>

<template>
  <main class="boards-page">
    <FxAlert v-if="!scopeKey" type="warning" title="Выберите рабочую область, компанию и роль для доступа к доскам." />
    <section v-else-if="activeNodeId" class="boards-editor-shell" aria-label="Открытая доска">
      <div class="boards-editor-bar">
        <FxButton size="small" data-testid="boards-back-btn" @click="closeBoard">
          ← К галерее
        </FxButton>
        <span
          v-if="!activeLoading && !activeAccessError && !activeLoadError"
          class="boards-status-pill"
          :data-sync-status="activeSyncStatus"
        >
          {{ activeSyncStatus === 'revision' ? 'Версия' : activeSyncStatus === 'saved' && activeEtag
            ? `Сохранено (${activeEtag})` : activeSyncStatus === 'local-draft' ? 'Локальный черновик' : 'Не сохранено' }}
        </span>
      </div>

      <FxAlert
        v-if="activeSyncStatus === 'local-draft' && !activeAccessError"
        type="warning"
        data-testid="boards-local-draft-alert"
        title="Локальный черновик: изменения хранятся только в этом браузере до сохранения на сервере."
      />

      <div class="boards-editor-layout">
        <p v-if="activeLoading && !activeEtag" role="status">Проверяем доступ к доске…</p>
        <CanvasEditor
          v-else
          ref="editorRef"
          :key="editorKey"
          :request="request"
          :create-document="activeSyncStatus === 'local-draft' ? createDocument : undefined"
          :initial-pending="activeReadOnly ? undefined : activeRecord?.pending"
          :node-id="activeNodeId"
          :title="activeTitle"
          :initial-scene="activeScene"
          :initial-etag="activeEtag"
          :initial-viewport="activeViewport"
          :initial-links="activeLinks"
          :initial-selected-id="activeFocusObjectId"
          :revision-id="activeRevisionId"
          :read-only="activeReadOnly || !!dealId || !!taskObject || destinationOpen"
          :access-error="activeAccessError"
          :load-error="activeLoadError"
          :loading="activeLoading"
          :is-process-diagram="!activeLoadError && activeRecord?.templateId === 'bpmn-flow'"
          @close="handleEditorCloseRequest"
          @saved="activeEtag = $event"
          @create-task-from-object="startTask"
          @scene-change="handleSceneChange"
          @viewport-change="handleViewportChange"
          @links-change="handleLinksChange"
          @open-link="handleOpenLink"
          @reload-base="handleReloadBase"
          @retry-load="handleRetryLoad"
          @access-denied="handleAccessDenied"
          @rebased="activeEtag = $event"
        />

        <BoardDeal v-if="dealId" :key="dealId" :id="dealId" :request="request" @close="handleEditorCloseRequest" />
        <BoardTask v-if="taskObject" :key="taskObject.id" :object="taskObject" :replacing="!!activeLinks[taskObject.id]"
          @created="taskCreated" @close="taskObject = null" />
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
                  {{ board.syncStatus === 'saved' && board.etag ? 'Сохранено' : board.syncStatus === 'dirty' ? 'Не сохранено' : 'Локальный черновик' }}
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
                  {{ board.syncStatus === 'saved' && board.etag ? 'Сохранено' : board.syncStatus === 'dirty' ? 'Не сохранено' : 'Локальный черновик' }}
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
      v-if="createOpen || destinationOpen"
      class="boards-modal-backdrop"
      role="dialog"
      aria-modal="true"
      aria-label="Создание доски"
      data-testid="boards-create-modal"
      @keydown="onDialogKeydown"
      @click.self="closeCreateDialog"
    >
      <form class="boards-modal" @submit.prevent="destinationOpen ? confirmDestination() : confirmCreateBoard()">
        <header class="boards-modal__head">
          <div>
            <h2>{{ destinationOpen ? 'Выберите папку' : 'Новая доска' }}</h2>
            <p v-if="!destinationOpen">Шаблон: {{ createTemplateMeta.label }}</p>
          </div>
          <FxButton size="small" @click="closeCreateDialog">Закрыть</FxButton>
        </header>

        <div class="boards-modal__body">
          <TemplatePreview v-if="!destinationOpen" :template-id="createTemplateMeta.id" />

          <label v-if="!destinationOpen" class="boards-field">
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

          <label v-if="drives.length" class="boards-field">
            <span>Диск</span>
            <select v-model="driveId" data-testid="boards-create-drive" @change="browseFolders([])">
              <option v-for="drive in drives" :key="drive.id" :value="drive.id">{{ drive.name }}</option>
            </select>
          </label>
          <label v-if="driveId" class="boards-field">
            <span>Папка</span>
            <select :value="folderPath.at(-1)?.id ?? ''" data-testid="boards-create-folder"
              @change="selectFolder(($event.target as HTMLSelectElement).value)">
              <option value="">Корень диска</option>
              <option v-for="folder in [...folderPath, ...folders]" :key="folder.id" :value="folder.id">
                {{ folder.name }}
              </option>
            </select>
          </label>
          <p v-if="folderError" role="alert">{{ folderError }}</p>

          <p v-if="createError" class="boards-field-error" role="alert">{{ createError }}</p>

          <FxAlert
            type="warning"
            v-if="!destinationOpen"
            title="Новая доска откроется как локальный черновик до первого сохранения на сервере."
          />
        </div>

        <footer class="boards-modal__foot">
          <FxButton @click="closeCreateDialog">Отмена</FxButton>
          <FxButton type="primary" attr-type="submit" :disabled="destinationOpen && !driveId" data-testid="boards-create-submit">
            {{ destinationOpen ? 'Сохранить' : 'Создать доску' }}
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
