<script setup lang="ts">
import FxButton from '~/components/ui/FxButton.vue'
import {
  FxBreadcrumb,
  FxBreadcrumbItem,
  FxButtonGroup,
  FxEmpty,
  FxIconBox,
  useMessage,
  FxSpin,
} from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import { NuxtLink } from '#components'
import { FileText, Link2, ArrowLeft } from 'lucide-vue-next'
import { useListRoute } from '~/composables/useListRoute'
import { useDriveLink } from '~/composables/useDriveLink'
import { computed, defineAsyncComponent, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useQuery } from '@tanstack/vue-query'
import * as v from 'valibot'
import { CreatedSchema, DriveSchema, FileSchema } from '~/core/contracts/workspace'
import { localDate, useWorkspace } from '~/composables/useWorkspace'
import DriveAddMenu from './DriveAddMenu.vue'
import DriveDocumentTitle from './DriveDocumentTitle.vue'

const DriveDocument = defineAsyncComponent(() => import('./DriveDocument.vue'))
const driveLink = useDriveLink()
const message = useMessage()
const route = useRoute(),
  router = useRouter()
const { api, scope, notify, busy, error, run, state, project } = useWorkspace({ view: 'drive' })
const parent = computed(() => String(route.query.folder ?? '') || null)
const canWrite = computed(() => state.value?.disk_write)
const query = useQuery({
  queryKey: computed(() => [...scope.value, 'drive', parent.value]),
  queryFn: async ({ signal }) =>
    v.parse(DriveSchema, await api('drive', { parent: parent.value }, signal)),
  retry: false,
  staleTime: 0,
  refetchOnWindowFocus: true,
  refetchInterval: 30000,
})
const drive = computed(() => (query.isError.value ? undefined : query.data.value))
const documentId = computed(() => String(route.query.document ?? ''))
const current = computed(() =>
  drive.value?.items.find((i) => i.id === documentId.value && i.kind === 'document'),
)
async function copyLink() {
  try {
    await navigator.clipboard.writeText(window.location.href)
    message.success('Ссылка скопирована')
  } catch {
    message.info('Скопируйте ссылку из адресной строки.')
  }
}
const creating = ref(false)
const { search, field } = useListRoute()
const displayMode = field('mode', 'grid', ['grid', 'list'])
const grid = computed({
  get: () => displayMode.value === 'grid',
  set: (enabled: boolean) => {
    displayMode.value = enabled ? 'grid' : 'list'
  },
})

const title = (i: { name: string; project: string | null; id: string }) => {
  const p = project(i.project)
  return p?.drive_id === i.id ? p.title : i.name
}
const items = computed(
  () =>
    drive.value?.items.filter((i) =>
      title(i).toLowerCase().includes(search.value.trim().toLowerCase()),
    ) ?? [],
)
function createFolder(name: string) {
  void run(async () => {
    await api('folder', { name, parent: parent.value })
    creating.value = false
    notify('drive')
    await query.refetch()
  })
}
function createDocument() {
  void run(async () => {
    const folder = parent.value
    const location = route.fullPath
    const created = v.parse(CreatedSchema, await api('document', { parent: folder }))
    notify('drive')
    await query.refetch()
    if (route.fullPath === location) await router.push(driveLink(folder, created.id))
  })
}
async function renameDocument(name: string, sequence: number) {
  if (!current.value) return
  try {
    await api('document-rename', { id: current.value.id, name, sequence })
  } finally {
    // Refresh the breadcrumbs even when another participant renamed the document first.
    notify('drive')
    await query.refetch()
  }
}
function upload(file: File) {
  const dir = drive.value?.id
  if (!dir || !canWrite.value) return
  void run(async () => {
    if (file.size > 5 * 1024 * 1024 || !file.size)
      throw new Error('Выберите непустой файл размером до 5 МБ.')
    const data = await new Promise<string>((resolve, reject) => {
      const reader = new FileReader()
      reader.onload = () => resolve(String(reader.result).split(',')[1]!)
      reader.onerror = () => reject(new Error('Не удалось прочитать файл'))
      reader.readAsDataURL(file)
    })
    await api('upload', { parent: dir, name: file.name, data, operation: crypto.randomUUID() })
    notify('drive')
    await query.refetch()
  })
}
function download(id: string) {
  void run(async () => {
    const file = v.parse(FileSchema, await api('download', { id }))
    const bytes = Uint8Array.from(atob(file.data), (c) => c.charCodeAt(0))
    const url = URL.createObjectURL(new Blob([bytes], { type: 'application/octet-stream' }))
    const a = document.createElement('a')
    a.href = url
    a.download = file.name
    a.click()
    setTimeout(() => URL.revokeObjectURL(url), 1000)
  })
}
function size(n: number) {
  return n < 1024
    ? n + ' Б'
    : n < 1048576
      ? Math.ceil(n / 1024) + ' КБ'
      : (n / 1048576).toFixed(1) + ' МБ'
}
</script>
<template>
  <section class="fx-work">
    <header class="bar">
      <FxButton
        v-if="documentId"
        quaternary
        circle
        aria-label="Вернуться в папку"
        @click="router.push(driveLink(parent))"
        ><template #icon><FxIconBox :component="ArrowLeft" /></template
      ></FxButton>
      <DriveDocumentTitle
        v-if="current && canWrite"
        :key="[...scope, current.id].join('/')"
        :name="current.name"
        :sequence="current.sequence"
        :rename="renameDocument"
      />
      <h1 v-else class="clip">{{ current?.name ?? 'Диск компании' }}</h1>
      <DriveAddMenu
        v-if="canWrite && drive && !documentId"
        :busy="busy"
        @folder="creating = true"
        @document="createDocument"
        @upload="upload"
      />
      <FxButton
        v-if="drive"
        quaternary
        :class="{ push: documentId }"
        aria-label="Копировать ссылку"
        title="Копировать ссылку"
        @click="copyLink"
      >
        <template #icon><FxIconBox :component="Link2" /></template>
      </FxButton>
      <FxSearchInput v-if="!documentId" v-model="search" placeholder="Поиск в папке" />
    </header>
    <div class="tools">
      <FxBreadcrumb class="path" aria-label="Путь на диске">
        <FxBreadcrumbItem><NuxtLink :to="driveLink()">Общий диск</NuxtLink></FxBreadcrumbItem>
        <FxBreadcrumbItem v-for="part in drive?.path" :key="part.id"
          ><NuxtLink :to="driveLink(part.id)">{{
            state?.projects.find((p) => p.drive_id === part.id)?.title ?? part.name
          }}</NuxtLink></FxBreadcrumbItem
        >
        <FxBreadcrumbItem v-if="current" :title="current.name">{{ current.name }}</FxBreadcrumbItem>
      </FxBreadcrumb>
      <div v-if="!documentId" class="row push">
        <small v-if="drive">Объектов · {{ items.length }}</small>
        <FxButtonGroup size="small">
          <FxButton
            v-for="mode in [true, false]"
            size="small"
            :key="String(mode)"
            :type="grid === mode ? 'primary' : 'default'"
            :aria-label="mode ? 'Плитка' : 'Список'"
            :aria-pressed="grid === mode"
            @click="grid = mode"
          >
            <template #icon><FxIcon :name="mode ? 'grid' : 'list'" /></template>
          </FxButton>
        </FxButtonGroup>
      </div>
    </div>
    <FxAlert type="error" v-if="!creating && (error || query.error.value)" role="alert">{{
      error || query.error.value?.message
    }}</FxAlert>
    <FxSpin v-if="!drive && !query.isError.value" />
    <DriveDocument v-else-if="current" :key="[...scope, current.id].join('/')" :id="current.id" />
    <FxEmpty v-else-if="documentId && drive" description="Документ недоступен в этой папке" />
    <FxEmpty
      v-else-if="!items.length && !query.isError.value"
      class="surface empty"
      :description="search ? 'Ничего не найдено' : 'В папке пока пусто'"
    >
      <template v-if="canWrite && !search" #extra
        >Создайте документ, папку или загрузите файл до 5 МБ.</template
      >
    </FxEmpty>
    <div v-else :class="grid ? 'tiles' : 'surface'">
      <component
        v-for="item in items"
        :is="item.kind === 'file' ? FxButton : NuxtLink"
        :key="item.id"
        class="node"
        :class="{ surface: grid }"
        :title="title(item)"
        v-bind="
          item.kind === 'file'
            ? { text: true, disabled: busy, onClick: () => download(item.id) }
            : { to: item.kind === 'folder' ? driveLink(item.id) : driveLink(parent, item.id) }
        "
      >
        <FxIconBox
          v-if="item.kind === 'document'"
          :component="FileText"
          :size="grid ? 66 : 23"
          color="var(--color-link)"
        />
        <FxIcon
          v-else
          :class="item.kind"
          :name="item.kind === 'folder' ? 'folder' : 'file'"
          :size="grid ? 66 : 23"
          :stroke-width="1.25"
        />
        <strong class="clip">{{ title(item) }}</strong>
        <small>{{
          item.kind === 'folder'
            ? project(item.project)?.drive_id === item.id
              ? 'Проект'
              : 'Папка'
            : item.kind === 'document'
              ? 'Документ'
              : size(item.size)
        }}</small>
        <small>{{ localDate(item.at) }}</small>
        <FxIcon
          v-if="!grid"
          :name="item.kind === 'file' ? 'download' : 'chevron-right'"
          :size="16"
        />
      </component>
    </div>
    <FxNameModal
      :show="creating"
      title="Новая папка"
      label="Название папки"
      placeholder="Например, договоры"
      :limit="180"
      :error="error"
      :busy="busy"
      @close="creating = false"
      @submit="createFolder"
    />
  </section>
</template>
<style scoped lang="scss">
.path {
  max-width: 100%;
  overflow-x: auto;
  scrollbar-width: thin;
}
.path :deep(.n-breadcrumb-item__link) {
  max-width: min(65vw, 36ch);
  overflow: hidden;
  text-overflow: ellipsis;
}
.tiles {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(185px, 100%), 1fr));
  gap: 14px;
}
.fx-work .node {
  display: flex;
  align-items: center;
  text-align: left;
  width: 100%;
  gap: 16px;
  padding: 14px 18px;
  font: inherit;
  color: inherit;
  border: 0;
  border-bottom: 1px solid var(--color-border);
  background: var(--color-bg-elevated);
  cursor: pointer;
  min-width: 0;
}
.fx-work .node:hover {
  text-decoration: none;
  color: var(--color-link);
  background: var(--color-bg-subtle);
}
.node strong {
  flex: 1;
  font-weight: 550;
  max-width: 100%;
}
.fx-work .tiles .node {
  padding: 24px 12px 16px;
  flex-direction: column;
  gap: 6px;
  border: 1px solid var(--color-border);
}
.fx-work .tiles .node:hover {
  border-color: var(--color-action-primary);
}
.folder {
  color: var(--color-action-primary);
  fill: color-mix(in srgb, currentColor 16%, transparent);
}
.file {
  color: var(--color-text-muted);
}
.tiles .node :deep(.fx-icon) {
  margin-bottom: 10px;
}
@media (max-width: 767px) {
  .tiles {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .fx-work .node {
    gap: 6px;
    padding: 10px;
  }
  .node small:last-of-type {
    display: none;
  }
}
</style>
