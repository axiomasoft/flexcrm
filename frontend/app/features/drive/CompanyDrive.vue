<script setup lang="ts">
import { VaulterBreadcrumb, VaulterNodeList, type Node, type NodeAction, type VaulterSelectionChange } from '@vaulter/vue'
import '@vaulter/vue/theme.css'
import FxButton from '~/components/ui/FxButton.vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxViewBar from '~/components/ui/FxViewBar.vue'
import { FxEmpty, FxSpin, useMessage } from '~/components/ui/controls'
import { computed, defineAsyncComponent, onScopeDispose, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useInfiniteQuery, useQuery } from '@tanstack/vue-query'
import { useListRoute } from '~/composables/useListRoute'
import { useWorkspace } from '~/composables/useWorkspace'
import { getApiClient } from '~/core/api/clientSingleton'
import { useSessionStore } from '~/stores/session.store'
import * as v from 'valibot'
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
      if (!options.some((drive) => drive.id === project.drive_id)) options.push({ id: project.drive_id, name: project.title })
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
const creating = ref(false)
const creatingDrive = ref(false)
const renaming = ref<Node | null>(null)
const renameValue = ref('')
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

function closeRename() {
  renaming.value = null
  renameValue.value = ''
}

function clearView() {
  generation++
  selected.value = []
  hidden.value.clear()
  creating.value = false
  creatingDrive.value = false
  closeRename()
  actionError.value = ''
  busy.value = false
}

watch(viewKey, clearView, { flush: 'sync' })
watch(denied, (value) => { if (value) clearView() }, { flush: 'sync' })
onScopeDispose(() => { generation++ })

watch(visible, (nodes, before) => {
  // A direct link need not belong to this page. Revalidate only a previously listed node that disappeared.
  const id = inspector.value?.node
  if (id && before.has(id) && !nodes.has(id) && !hidden.value.has(id) && (!listing.isError.value || denied.value))
    inspectorEpoch.value++
  if (renaming.value && !nodes.get(renaming.value.id)?.abilities.edit) closeRename()
  if (!listing.isError.value || denied.value) {
    selected.value = selected.value.filter((id) => nodes.has(id))
    actionError.value = ''
  }
}, { flush: 'sync' })

function hideNode(id: string) {
  hidden.value.add(id)
  if (renaming.value?.id === id) closeRename()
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
    }
    if (started === generation)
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
function createFolder(name: string) {
  const client = adapter.value.client
  const drive = selectedDrive.value
  const location = folder.value
  if (!drive || !canWrite.value) return
  void run(async (current) => {
    await client.folders.create(drive, { name, parentId: location })
    if (!current()) return
    creating.value = false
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
    creatingDrive.value = false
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
  renaming.value = node
  renameValue.value = node.name
}
async function rename() {
  const node = renaming.value
  const name = renameValue.value.trim()
  const client = adapter.value.client
  if (!node || !name || !visible.value.get(node.id)?.abilities.edit) return
  void run(async (current) => {
    await client.nodes.update(node.id, { name }, { etag: node.etag })
    if (!current()) return
    closeRename()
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
  <section v-else class="fx-work fx-office" data-vaulter-theme>
    <header class="bar">
      <h1 class="clip">Диск</h1>
      <DriveAddMenu v-if="canWrite && selectedDrive" :key="[...scope, selectedDrive, folder].join('/')"
        :busy="busy" :drive-id="selectedDrive" :parent-id="folder" :client="adapter.client" :document-enabled="documentEnabled"
        @folder="creating = true" @document="createDocument" @uploaded="refresh"
        @error="actionError = $event instanceof Error ? $event.message : 'Загрузка недоступна'" />
      <FxButton v-if="selectedDrive" quaternary @click="copyLink">Копировать ссылку</FxButton>
      <FxButton v-if="selectedDrive" quaternary @click="inspect(null)">Корзина</FxButton>
      <FxSearchInput v-if="collection !== 'recent'" v-model="search" placeholder="Поиск на диске" />
    </header>
    <div class="row drive-root-options">
      <label for="drive-root">Рабочая область</label>
      <select id="drive-root" :value="selectedDrive ?? ''" @change="navigate(($event.target as HTMLSelectElement).value, null)">
        <option v-if="!selectedDrive" value="">Выберите диск</option>
        <option v-for="drive in choices" :key="drive.id" :value="drive.id">{{ drive.name }}</option>
      </select>
      <FxButton size="small" :disabled="busy || !session.activeCompanyId || !session.activeRoleId" @click="creatingDrive = true">Новый диск</FxButton>
      <FxViewBar v-model="collection" label="Быстрый доступ" :options="[
        { id: 'folder', label: 'Файлы' }, { id: 'recent', label: 'Недавние' }, { id: 'starred', label: 'Избранное' },
      ]" />
    </div>
    <div class="tools">
      <VaulterBreadcrumb v-if="collection === 'folder'" :root-label="label" :path="breadcrumbs.slice(1)"
        @navigate="navigate(selectedDrive, $event)" />
      <div class="row push">
        <small v-if="firstPage">Объектов · {{ total }}</small>
        <FxViewBar v-if="collection !== 'recent'" v-model="sort" label="Сортировка" :options="[
          { id: 'name', label: 'Имя' }, { id: 'modified', label: 'Изменено' },
        ]" />
        <FxViewBar v-model="mode" label="Представление" :options="[
          { id: 'grid', label: 'Плитка', icon: 'grid' }, { id: 'list', label: 'Список', icon: 'list' },
        ]" />
      </div>
    </div>
    <FxAlert v-if="actionError || listing.isError.value || drives.isError.value || legacyParent.isError.value" type="error" role="alert">
      {{ denied ? 'Диск недоступен' : actionError || listing.error.value?.message || drives.error.value?.message || legacyParent.error.value?.message }}
    </FxAlert>
    <DriveSelection :key="viewKey" :nodes="items" :selected="selected" :change-star="star"
      :authoritative="!listing.isError.value || denied" @update="selectVisible" @denied="hideNode" @changed="refresh" />
    <FxButton v-if="selected.length === 1 && visible.get(selected[0]!)?.abilities.view"
      size="small" @click="inspect(selected[0]!)">Свойства</FxButton>
    <FxSpin v-if="drives.isPending.value || listing.isFetching.value && !firstPage" />
    <FxEmpty v-else-if="!items.length && !listing.isError.value" class="surface empty"
      :description="search ? 'Ничего не найдено' : 'Нет объектов'" />
    <VaulterNodeList v-else :nodes="items" :view-mode="mode === 'grid' ? 'grid' : 'list'" selection-mode="multiple"
      :selected-ids="selected" :actions="['rename']" label="Файлы диска"
      @selection-change="changeSelection" @action="nodeAction" @open="open">
      <template #actions="{ node, actions, run: invoke }">
        <FxButton v-if="node.abilities.view" size="small" quaternary :aria-label="'Свойства ' + node.name"
          @click.stop="inspect(node.id)">Свойства</FxButton>
        <FxButton v-if="actions.includes('rename')" size="small" quaternary :aria-label="'rename ' + node.name"
          @click.stop="invoke('rename')">Переименовать</FxButton>
      </template>
    </VaulterNodeList>
    <DriveInspector v-if="inspector" :key="[viewKey, inspector.node, inspector.revision, inspectorEpoch].join('/')"
      :drive-id="inspector.drive" :node-id="inspector.node" :revision-id="inspector.revision" :allow-restore="documentEnabled"
      @close="closeInspector" @changed="refresh" @denied="inspectorDenied" />
    <FxButton v-if="firstPage && listing.hasNextPage.value" :loading="listing.isFetchingNextPage.value" @click="listing.fetchNextPage()">Ещё</FxButton>
    <FxNameModal :show="creating" title="Новая папка" label="Название папки" placeholder="Например, договоры"
      :limit="180" :error="actionError" :busy="busy" @close="creating = false" @submit="createFolder" />
    <FxNameModal :show="creatingDrive" title="Новый диск" label="Название диска" placeholder="Например, Документы HR"
      :limit="180" :error="actionError" :busy="busy" @close="creatingDrive = false" @submit="createDrive" />
    <FxSheet :show="renaming !== null" title="Переименовать" :busy="busy" @close="closeRename">
      <form class="stack" @submit.prevent="rename">
        <label for="rename-node">Название</label>
        <input id="rename-node" v-model="renameValue" maxlength="180" autofocus />
        <FxButton type="primary" :disabled="!renameValue.trim()" :loading="busy" attr-type="submit">Сохранить</FxButton>
      </form>
    </FxSheet>
  </section>
</template>
<style scoped>
.drive-root-options { flex-wrap: wrap; gap: 12px; }
.drive-root-options select, #rename-node { min-width: 180px; padding: 8px; border: 1px solid var(--color-border); border-radius: 6px; background: var(--color-bg-elevated); color: var(--color-text); }
.tools { flex-wrap: wrap; }
</style>
