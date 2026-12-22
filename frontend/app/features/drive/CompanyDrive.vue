<script setup lang="ts">
import type { Node, NodeAction, VaulterSelectionChange } from '@vaulter/vue'
import '@vaulter/vue/theme.css'
import FxButton from '~/components/ui/FxButton.vue'
import { FxAlert, FxSelectionBar, FxViewBar } from '~/components/ui'
import { FxBreadcrumb, FxBreadcrumbItem, FxConfigProvider, FxEmpty, FxSelect, FxSpin, useMessage } from '~/components/ui/controls'
import { computed, defineAsyncComponent, onScopeDispose, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useInfiniteQuery, useQuery } from '@tanstack/vue-query'
import { useListRoute } from '~/composables/useListRoute'
import { useWorkspace } from '~/composables/useWorkspace'
import { getApiClient } from '~/core/api/clientSingleton'
import { useSessionStore } from '~/stores/session.store'
import * as v from 'valibot'
import { HardDrive, Link2, Trash2 } from 'lucide-vue-next'
import { toolbarTheme, toolbarSearchTheme } from '~/components/ui/toolbarTheme'
import DriveRootSelect from './DriveRootSelect.vue'
import DriveItems from './DriveItems.vue'
import DriveAddMenu from './DriveAddMenu.vue'
import DriveSelection from './DriveSelection.vue'
import { createDriveAdapter, isDriveDenied, type DrivePage, type RecentPage } from './driveAdapter'

const DriveInspector = defineAsyncComponent(() => import('./DriveInspector.vue'))
const DocumentWorkspace = defineAsyncComponent(() => import('./DocumentWorkspace.vue'))
const message = useMessage()
const session = useSessionStore()
const route = useRoute()
const router = useRouter()
const { scope, state, notify } = useWorkspace({ view: 'drive' })
const { search, q, field } = useListRoute()
const collection = field('collection', 'folder', ['folder', 'starred', 'recent'])
const mode = field('mode', 'grid', ['grid', 'list'])
const sort = field('sort', 'name', ['name', 'modified'])
const parent = computed(() => typeof route.query.folder === 'string' ? route.query.folder : null)
const directDrive = computed(() => typeof route.query.drive === 'string' ? route.query.drive : null)
const documentId = computed(() => typeof route.query.document === 'string' ? route.query.document : '')
const adapter = computed(() => createDriveAdapter())
const drives = useQuery({
  queryKey: computed(() => [...scope.value, 'drive-roots']),
  enabled: computed(() => !!session.activeCompanyId && !!session.activeRoleId && !documentId.value),
  queryFn: ({ signal }) => adapter.value.drives(signal), retry: false, staleTime: 0,
  refetchOnWindowFocus: true,
})
const projects = useQuery({
  queryKey: computed(() => [...scope.value, 'project-drive-roots']),
  enabled: computed(() => !!session.activeCompanyId && !!session.activeRoleId && !documentId.value && !!getApiClient().call),
  queryFn: ({ signal }) => adapter.value.projects(signal), retry: false, staleTime: 0,
  refetchOnWindowFocus: true,
})
const choices = computed(() => {
  const roots = drives.isError.value ? [] : drives.data.value ?? []
  const options = [...roots].sort((a, b) => Number(b.profile === 'company') - Number(a.profile === 'company') || a.name.localeCompare(b.name)).map((drive) => ({ id: drive.id, name: drive.profile === 'personal' ? 'Мой диск' : drive.name }))
  const availableProjects = projects.isSuccess.value ? projects.data.value : []
  for (const project of availableProjects ?? []) {
    if (!options.some((drive) => drive.id === project.id)) options.push(project)
  }
  if (!getApiClient().call) {
    for (const project of state.value?.projects ?? []) {
      if (project.drive_id && !options.some((drive) => drive.id === project.drive_id)) options.push({ id: project.drive_id, name: project.title })
    }
  }
  return options
})
const legacyParent = useQuery({
  queryKey: computed(() => [...scope.value, 'drive-of-folder', parent.value]),
  enabled: computed(() => !!parent.value && !directDrive.value && !choices.value.some((drive) => drive.id === parent.value) && !documentId.value),
  queryFn: () => adapter.value.client.nodes.get(parent.value!), retry: false, staleTime: 0,
})
const selectedDrive = computed(() => directDrive.value ?? (choices.value.some((drive) => drive.id === parent.value)
  ? parent.value : parent.value ? legacyParent.data.value?.drive_id : choices.value[0]?.id) ?? null)
const folder = computed(() => parent.value === selectedDrive.value ? null : parent.value)
const label = computed(() => choices.value.find((drive) => drive.id === selectedDrive.value)?.name ?? 'Диск')
const listing = useInfiniteQuery({
  queryKey: computed(() => [...scope.value, 'drive-page', selectedDrive.value, folder.value, collection.value, q.value, sort.value]),
  enabled: computed(() => !documentId.value && !!selectedDrive.value),
  initialPageParam: null as string | null,
  queryFn: async ({ signal, pageParam }): Promise<DrivePage | RecentPage> => {
    const client = adapter.value
    if (collection.value === 'recent') return client.recent(selectedDrive.value, pageParam, signal)
    return client.page({ driveId: selectedDrive.value!, parentId: collection.value === 'starred' ? null : folder.value,
      q: q.value, sort: sort.value as 'name' | 'modified', starred: collection.value === 'starred', cursor: pageParam }, signal)
  },
  getNextPageParam: (last) => last.nextCursor ?? undefined,
  retry: false, staleTime: 0, refetchOnWindowFocus: true,
})
const denied = computed(() => isDriveDenied(listing.error.value) || isDriveDenied(drives.error.value))
const hidden = ref(new Set<string>())
const firstPage = computed(() => denied.value || listing.isError.value ? undefined : listing.data.value?.pages[0])
function isDrivePage(page: DrivePage | RecentPage | undefined): page is DrivePage {
  return !!page && 'breadcrumbs' in page
}
const breadcrumbs = computed(() => isDrivePage(firstPage.value) ? firstPage.value.breadcrumbs : [])
const items = computed(() => !firstPage.value ? [] :
  listing.data.value?.pages.flatMap((page) => page.items.filter((node) => !hidden.value.has(node.id))) ?? [])
const visible = computed(() => new Map(items.value.map((node) => [node.id, node])))
const total = computed(() => isDrivePage(firstPage.value) ? firstPage.value.total : items.value.length)
const parentResource = useQuery({
  queryKey: computed(() => [...scope.value, 'drive-parent', breadcrumbs.value.at(-1)?.id]),
  enabled: computed(() => !!breadcrumbs.value.length && collection.value === 'folder' && !documentId.value),
  queryFn: () => adapter.value.client.nodes.get(breadcrumbs.value.at(-1)!.id), retry: false, staleTime: 0,
})
const canWrite = computed(() => !!firstPage.value && !parentResource.isError.value &&
  collection.value === 'folder' && !!parentResource.data.value?.abilities.create)
const selected = ref<string[]>([])
const authoritative = computed(() => !listing.isError.value || denied.value)
const selectionCount = computed(() => authoritative.value ? selected.value.length : 0)
const selectionActions = computed(() => {
  const actions: { id: string; label: string }[] = [
    { id: 'star', label: 'В избранное' },
    { id: 'unstar', label: 'Убрать из избранного' },
  ]
  if (selected.value.length === 1 && visible.value.get(selected.value[0]!)?.abilities.view) {
    actions.push({ id: 'inspect', label: 'Свойства' })
  }
  return actions
})
const idleSection = computed(() => collection.value === 'recent'
  ? 'Недавние файлы'
  : collection.value === 'starred'
    ? 'Избранное'
    : breadcrumbs.value.at(-1)?.name ?? label.value)
const searchActive = computed(() => collection.value !== 'recent' && !!(q.value || search.value.trim()))
type NameEditor = 'drive' | 'folder' | 'emptyFolder' | Node
const editor = ref<NameEditor | null>(null)
const renaming = computed(() => typeof editor.value === 'object' ? editor.value : null)
const actionError = ref('')
const busy = ref(false)
const documentEnabled = computed(() => !!getApiClient().workspace && !!state.value?.disk_write)
const viewKey = computed(() => JSON.stringify([...scope.value, selectedDrive.value, folder.value,
  collection.value, q.value, sort.value, documentId.value]))
const driveIdentifier = v.pipe(v.string(), v.uuid())
const inspectorEpoch = ref(0)
const inspector = computed(() => {
  const { node, revision, trash } = route.query
  const drive = directDrive.value
  if (!v.is(driveIdentifier, drive)) return null
  if (trash === '1' && node === undefined && revision === undefined)
    return { drive, node: null, revision: null }
  if (!v.is(driveIdentifier, node)) return null
  if (revision !== undefined && !v.is(driveIdentifier, revision)) return null
  return { drive, node, revision }
})
let generation = 0

function editName(target: NameEditor | null) {
  if (busy.value) return
  actionError.value = ''
  editor.value = editor.value === target ? null : target
}

function clearView() {
  generation++
  selected.value = []
  hidden.value.clear()
  editor.value = null
  actionError.value = ''
  busy.value = false
}

watch(viewKey, clearView, { flush: 'sync' })
watch(canWrite, (allowed) => {
  if (!allowed && (editor.value === 'folder' || editor.value === 'emptyFolder')) editor.value = null
})
watch(denied, (value) => { if (value) clearView() }, { flush: 'sync' })
onScopeDispose(() => { generation++ })

watch(visible, (nodes, before) => {
  // A direct link need not belong to this page. Revalidate only a previously listed node that disappeared.
  const id = inspector.value?.node
  if (id && before.has(id) && !nodes.has(id) && !hidden.value.has(id) && (!listing.isError.value || denied.value))
    inspectorEpoch.value++
  if (renaming.value && !nodes.get(renaming.value.id)?.abilities.edit) editor.value = null
  if (!listing.isError.value || denied.value) {
    selected.value = selected.value.filter((id) => nodes.has(id))
    actionError.value = ''
  }
}, { flush: 'sync' })

function hideNode(id: string) {
  hidden.value.add(id)
  if (renaming.value?.id === id) editor.value = null
}

async function run(work: (current: () => boolean) => Promise<void>, id?: string) {
  if (busy.value || denied.value) return
  const started = generation
  const client = adapter.value
  const current = () => {
    if (started !== generation || (id && !visible.value.has(id))) return false
    client.assertCurrent()
    return true
  }
  busy.value = true
  actionError.value = ''
  try { await work(current) }
  catch (error) {
    if (started !== generation || (id && !visible.value.has(id))) return
    if (id && isDriveDenied(error)) {
      hideNode(id)
      await refresh()
    } else if (isDriveDenied(error)) {
      await refresh()
    }
    if (started !== generation) return
    if (editor.value && error instanceof Error && 'status' in error) {
      if (error.status === 409) {
        actionError.value = 'Не удалось сохранить название. Проверьте, нет ли такого имени.'
        return
      }
      if (error.status === 412) {
        actionError.value = editor.value === 'folder' || editor.value === 'emptyFolder' || editor.value === 'drive'
          ? 'Папка изменилась. Обновите список перед созданием.'
          : 'Объект изменился. Обновите список перед переименованием.'
        return
      }
      if (error.status === 422) {
        actionError.value = 'Проверьте длину названия и допустимые символы.'
        return
      }
    }
    actionError.value = id || isDriveDenied(error) || !(error instanceof Error) ? 'Действие недоступно' : error.message
  } finally { if (started === generation) busy.value = false }
}
function navigate(drive: string | null, node: string | null, nextCollection = 'folder', document?: string) {
  void router.push({ path: '/drive/files', query: { workspace: session.activeAccountId || undefined,
    company: session.activeCompanyId || undefined, drive: drive ?? undefined, folder: node ?? undefined,
    collection: nextCollection === 'folder' ? undefined : nextCollection,
    document, mode: mode.value === 'grid' ? undefined : mode.value, sort: sort.value === 'name' ? undefined : sort.value } })
}
function inspect(id: string | null) {
  if (!selectedDrive.value || (id && !visible.value.get(id)?.abilities.view)) return
  void router.push({ query: { ...route.query, drive: selectedDrive.value, node: id ?? undefined,
    revision: undefined, trash: id ? undefined : '1' } })
}
function closeInspector() {
  void router.replace({ query: { ...route.query, node: undefined, revision: undefined, trash: undefined } })
}
function inspectorDenied() {
  if (inspector.value?.node) hideNode(inspector.value.node)
  void refresh()
}
function changeSelection(change: VaulterSelectionChange) {
  selectVisible([...change.ids])
}
function selectVisible(ids: string[]) {
  selected.value = ids.filter((id) => visible.value.has(id))
}
async function refresh() {
  const started = generation
  notify('drive')
  const fresh = await listing.refetch()
  if (started === generation && fresh.isSuccess) hidden.value.clear()
}
function handleUploaded(target: { driveId: string; parentId: string | null }) {
  if (target.driveId === selectedDrive.value && target.parentId === folder.value) {
    void refresh()
  }
}
function retryLoad() {
  if (drives.isError.value) void drives.refetch()
  if (legacyParent.isError.value) void legacyParent.refetch()
  if (listing.isError.value) void refresh()
}
function createFolder(name: string) {
  const client = adapter.value.client
  const drive = selectedDrive.value
  const location = folder.value
  if (!drive || !canWrite.value) return
  void run(async (current) => {
    await client.folders.create(drive, { name, parentId: location })
    if (!current()) return
    editor.value = null
    await refresh()
  })
}
function createDrive(name: string) {
  const client = adapter.value
  const trimmed = name.trim()
  if (!trimmed) return
  void run(async (current) => {
    const created = await client.createDrive({ name: trimmed, profile: 'company' }, crypto.randomUUID())
    if (!current()) return
    editor.value = null
    await drives.refetch()
    navigate(created.id, null)
  })
}
function nextDocumentName() {
  const existing = new Set(items.value.map((node) => node.name.toLocaleLowerCase('ru')))
  const base = 'Новый документ'
  if (!existing.has(base.toLocaleLowerCase('ru'))) return base
  for (let i = 2; i < 1000; i++) {
    const candidate = `${base} ${i}`
    if (!existing.has(candidate.toLocaleLowerCase('ru'))) return candidate
  }
  return `${base} ${crypto.randomUUID().slice(0, 8)}`
}
function createDocument() {
  const client = adapter.value
  const drive = selectedDrive.value
  const location = folder.value ?? breadcrumbs.value.at(-1)?.id
  const url = route.fullPath
  if (!drive || !location || !canWrite.value || !documentEnabled.value) return
  void run(async (current) => {
    const created = await client.forMutation(crypto.randomUUID()).documents.create(drive, {
      name: nextDocumentName(),
      type: 'vaulter/rich-text',
      parentId: location,
    })
    if (!current()) return
    await refresh()
    if (current() && route.fullPath === url) navigate(drive, location, 'folder', created.id)
  })
}
function nodeAction(action: NodeAction, node: Node) {
  if (action !== 'rename' || !visible.value.get(node.id)?.abilities.edit) return
  editName(renaming.value?.id === node.id ? null : node)
}
function rename(name: string) {
  const node = renaming.value
  const client = adapter.value.client
  if (!node || !name || !visible.value.get(node.id)?.abilities.edit) return
  void run(async (current) => {
    await client.nodes.update(node.id, { name }, { etag: node.etag })
    if (!current()) return
    editor.value = null
    await refresh()
  }, node.id)
}
const star = computed(() => {
  const client = adapter.value
  return (node: Node, starred: boolean, key: string) => client.changeStar(node, starred, key)
})
function open(node: Node) {
  const client = adapter.value
  if (!visible.value.has(node.id)) return
  void run(async (current) => {
    const target = await client.client.nodes.get(node.id)
    if (!current() || target.id !== node.id || target.drive_id !== selectedDrive.value) return
    if (target.kind === 'folder' || target.kind === 'document') {
      await client.recordView(target)
      if (!current()) return
      if (target.kind === 'folder') navigate(target.drive_id, target.id)
      else navigate(target.drive_id, target.parent_id, 'folder', target.id)
      return
    }
    if (!target.abilities.download) return
    const blob = await client.client.files.download(target.id)
    if (!current() || !visible.value.get(node.id)?.abilities.download) return
    await client.recordView(target)
    if (!current() || !visible.value.get(node.id)?.abilities.download) return
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = target.name
    link.click()
    setTimeout(() => URL.revokeObjectURL(url), 1000)
  }, node.id)
}
async function copyLink() {
  try { await navigator.clipboard.writeText(window.location.href); message.success('Ссылка скопирована') }
  catch { message.info('Скопируйте ссылку из адресной строки.') }
}
</script>

<template>
  <DocumentWorkspace v-if="documentId" :key="[...scope, documentId].join('/')" :id="documentId" />
  <section v-else class="fx-work fx-office drive-browser" data-vaulter-theme>
    <FxConfigProvider :theme-overrides="toolbarTheme" abstract>
      <header class="drive-head">
        <h1>Диск</h1>
        <DriveRootSelect id="drive-root" class="drive-root" label="Рабочая область"
          :value="selectedDrive" :loading="drives.isPending.value" :drives="choices"
          @update:value="navigate($event, null)" />
        <DriveAddMenu v-if="selectedDrive" :key="scope.join('/')"
          :busy="busy" :can-write="canWrite" :drive-id="selectedDrive" :parent-id="folder"
          :target-label="breadcrumbs.at(-1)?.name ?? label" :client="adapter.client" :document-enabled="documentEnabled"
          :creating="editor === 'folder'" :error="editor === 'folder' ? actionError : ''" @create-folder="createFolder" @close="editName(null)"
          @board="router.push('/drive/boards')" @folder="editName('folder')" @document="createDocument" @uploaded="handleUploaded" />
        <FxConfigProvider v-if="collection !== 'recent'" :theme-overrides="toolbarSearchTheme" abstract>
          <FxSearchInput v-model="search" placeholder="Поиск на диске" />
        </FxConfigProvider>
        <div class="drive-actions">
          <FxButton v-if="selectedDrive" text title="Копировать ссылку" aria-label="Копировать ссылку" @click="copyLink">
            <Link2 :size="18" />
          </FxButton>
          <FxNamePopover :show="editor === 'drive'" label="Название диска" placeholder="Например, Документы HR"
            placement="bottom-end" :busy="busy" :error="editor === 'drive' ? actionError : ''" @close="editName(null)" @submit="createDrive">
            <FxButton text :disabled="busy || !session.activeCompanyId || !session.activeRoleId"
              aria-haspopup="dialog" :aria-expanded="editor === 'drive'" @click="editName('drive')">
              <HardDrive :size="17" /> Новый диск
            </FxButton>
          </FxNamePopover>
          <FxButton v-if="selectedDrive" text @click="inspect(null)"><Trash2 :size="16" /> Корзина</FxButton>
        </div>
      </header>
      <div class="drive-tools">
        <FxViewBar v-model="collection" label="Быстрый доступ" :options="[
          { id: 'folder', label: 'Файлы' }, { id: 'recent', label: 'Недавние' }, { id: 'starred', label: 'Избранное' },
        ]" />
        <div class="drive-display">
          <FxSelect v-if="collection !== 'recent'" v-model:value="sort" class="drive-sort" :bordered="false"
            aria-label="Сортировка" :options="[
              { value: 'name', label: 'По имени' }, { value: 'modified', label: 'По изменению' },
            ]" />
          <FxViewBar v-model="mode" label="Представление" :options="[
            { id: 'grid', label: 'Плитка', icon: 'grid' }, { id: 'list', label: 'Список', icon: 'list' },
          ]" />
        </div>
      </div>
    </FxConfigProvider>
    <FxBreadcrumb v-if="collection === 'folder' && breadcrumbs.length > 1" class="drive-path">
      <FxBreadcrumbItem @click="navigate(selectedDrive, null)">{{ label }}</FxBreadcrumbItem>
      <FxBreadcrumbItem v-for="part in breadcrumbs.slice(1)" :key="part.id"
        @click="navigate(selectedDrive, part.id)">{{ part.name }}</FxBreadcrumbItem>
    </FxBreadcrumb>
    <FxAlert
      v-if="(actionError && !editor) || listing.isError.value || drives.isError.value || legacyParent.isError.value"
      type="error"
      class="drive-alert"
      :retry-label="!denied && (listing.isError.value || drives.isError.value || legacyParent.isError.value) ? 'Повторить' : ''"
      :retrying="listing.isFetching.value || drives.isFetching.value || legacyParent.isFetching.value"
      @retry="retryLoad"
    >
      {{ denied ? 'Диск недоступен' : actionError || listing.error.value?.message || drives.error.value?.message || legacyParent.error.value?.message }}
    </FxAlert>
    <DriveSelection :key="viewKey" :nodes="items" :selected="selected" :change-star="star"
      :authoritative="authoritative" @update="selectVisible" @denied="hideNode" @changed="refresh">
      <template #default="{ running, apply, clear }">
        <FxSelectionBar
          class="drive-selection-bar"
          :count="selectionCount"
          label="Выбрано"
          :busy="running"
          :actions="selectionActions"
          @action="(id) => id === 'inspect' ? selected[0] && inspect(selected[0]) : apply(id === 'star')"
          @clear="clear"
        >
          <template #idle>
            <span class="drive-idle-summary">{{ idleSection }}</span>
            <span v-if="firstPage" class="drive-idle-count">Объектов · {{ total }}</span>
          </template>
        </FxSelectionBar>
      </template>
    </DriveSelection>
    <FxSpin v-if="drives.isPending.value || listing.isFetching.value && !firstPage" class="drive-loading" />
    <FxEmpty v-else-if="!items.length && !listing.isError.value && !drives.isError.value && !legacyParent.isError.value"
      class="drive-empty" :description="searchActive ? 'Ничего не найдено'
        : collection === 'recent' ? 'Вы ещё не открывали файлы'
        : collection === 'starred' ? 'В избранном пока нет файлов'
        : !selectedDrive ? 'Нет доступных дисков' : folder ? 'Папка пуста' : 'На диске пока нет файлов'">
      <template #extra>
        <FxButton v-if="searchActive" @click="search = ''">Сбросить поиск</FxButton>
        <FxButton v-else-if="collection !== 'folder'" @click="collection = 'folder'">К файлам</FxButton>
        <FxNamePopover v-else-if="canWrite" :show="editor === 'emptyFolder'" label="Название папки"
          placeholder="Например, Договоры" :busy="busy" :error="editor === 'emptyFolder' ? actionError : ''" @close="editName(null)" @submit="createFolder">
          <FxButton aria-haspopup="dialog" :aria-expanded="editor === 'emptyFolder'" @click="editName('emptyFolder')">Создать папку</FxButton>
        </FxNamePopover>
      </template>
    </FxEmpty>
    <DriveItems v-else-if="items.length" :items="items" :grid="mode === 'grid'" :selected="selected"
      :renaming="renaming" :busy="busy" :error="actionError" @rename="rename" @close="editName(null)"
      @selection-change="changeSelection" @action="nodeAction" @open="open" @inspect="inspect" />
    <DriveInspector v-if="inspector" :key="[viewKey, inspector.node, inspector.revision, inspectorEpoch].join('/')"
      :drive-id="inspector.drive" :node-id="inspector.node" :revision-id="inspector.revision" :allow-restore="documentEnabled"
      @close="closeInspector" @changed="refresh" @denied="inspectorDenied" />
    <FxButton v-if="firstPage && listing.hasNextPage.value" :loading="listing.isFetchingNextPage.value" @click="listing.fetchNextPage()">Ещё</FxButton>
  </section>
</template>
<style scoped lang="scss">
.drive-browser {
  color: var(--color-shell-foreground);
  container-type: inline-size;
  .drive-head, .drive-tools { --color-focus-ring: var(--color-shell-foreground); }
}
.drive-head, .drive-actions, .drive-tools, .drive-display {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--spacing-sm);
}
.drive-head {
  margin-bottom: var(--spacing-md);
  h1 { font-size: 26px; font-weight: 600; margin-right: 4px; }
  .drive-root { width: clamp(170px, 15vw, 250px); }
  .fx-search-input { flex: 1 1 175px; max-width: 420px; }
  :deep(.n-input__prefix) { color: var(--color-shell-secondary); }
}
.drive-actions {
  gap: 6px;
  margin-left: auto;
  button {
    background: var(--color-shell-glass);
    border-radius: var(--radius-md);
    color: var(--color-shell-foreground);
    padding: 0 11px;
    gap: 7px;
    height: var(--layout-control-medium);
    &:hover { background: var(--color-shell-highlight); }
  }
}
.drive-tools {
  justify-content: space-between;
  padding-block: 9px;
  margin-bottom: var(--spacing-lg);
  border-block: 1px solid var(--color-shell-line);
  .drive-sort { width: 148px; }
  :deep(.fx-view-bar) { background: transparent; }
  :deep(.n-radio-button) {
    border-radius: var(--radius-md);
    font-weight: 500;
    padding-inline: var(--spacing-sm);
    &:hover:not(:has(input:checked)) { background: var(--color-shell-glass); }
  }
  :deep(.n-radio-group__splitor) { display: none; }
}
.drive-display { gap: var(--spacing-xs); }
.drive-path, .drive-empty {
  width: fit-content;
  max-width: 100%;
  margin-bottom: var(--spacing-md);
  border-radius: var(--radius-md);
  padding: var(--spacing-sm) var(--spacing-md);
  color: var(--color-text);
  background: var(--color-bg-elevated);
  overflow-wrap: anywhere;
}
.drive-alert { margin-bottom: var(--spacing-md); }
.drive-selection-bar {
  width: 100%;
  margin-bottom: var(--spacing-md);
}
.drive-idle-summary, .drive-idle-count {
  font-size: 13px;
  color: var(--color-shell-secondary);
}
.drive-idle-summary {
  overflow: hidden;
  text-overflow: ellipsis;
}
.drive-idle-count { margin-inline-start: auto; }
.drive-path { overflow-x: auto; }
.drive-empty { padding: var(--spacing-xl); margin: var(--spacing-2xl) auto; }
.drive-loading { display: flex; justify-content: center; }
@container (max-width: 970px) {
  .drive-actions { margin-left: 0; }
  .drive-head .fx-search-input { flex: 1 1 180px; }
}
@container (max-width: 720px) {
  .drive-head, .drive-tools { gap: var(--spacing-xs); --layout-control-medium: var(--layout-touch-target); }
  .drive-head .drive-root { flex: 1; min-width: 128px; }
  .drive-head .fx-search-input { flex-basis: 100%; max-width: none; }
  .drive-tools { margin-bottom: var(--spacing-md); }
  .drive-display { justify-content: space-between; width: 100%; }
  .drive-tools :deep(.n-radio-button) { padding-inline: 8px; }
  .drive-display :deep(.fx-view-bar__label) { font-size: 0; gap: 0; justify-content: center; }
}
</style>
