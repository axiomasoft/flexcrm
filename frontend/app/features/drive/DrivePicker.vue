<script setup lang="ts">
import { computed, onMounted, onScopeDispose, ref, shallowRef } from 'vue'
import type { Node } from '@vaulter/vue'
import type { DriveChoice } from '~/core/contracts/extensions'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { FxBreadcrumb, FxBreadcrumbItem, FxSelect } from '~/components/ui/controls'
import DriveRootSelect from './DriveRootSelect.vue'
import { createDriveAdapter, isDriveDenied, type DriveSummary } from './driveAdapter'

const props = defineProps<{ purpose: 'message_attachment' | 'task_result' }>()
const emit = defineEmits<{ close: []; select: [choice: DriveChoice] }>()
const stop = new AbortController()
const denied = ref(false)
const drives = shallowRef<DriveSummary[]>([])
const drive = ref('')
const items = shallowRef<Node[]>([])
const breadcrumbs = shallowRef<{ id: string; name: string }[]>([])
const folder = ref('')
const parent = shallowRef<Node>()
const next = ref<string | null>(null)
const busy = ref(false)
const error = ref('')
const mode = ref<'live' | 'pin'>(props.purpose === 'task_result' ? 'pin' : 'live')
let retryAction: (() => Promise<void>) | null = null

const adapter = createDriveAdapter({
  signal: stop.signal,
  onDenied: () => {
    markDenied()
  },
})

const currentDriveName = computed(() => drives.value.find((item) => item.id === drive.value)?.name ?? 'Корень диска')
const readOnlyFolder = computed(() => !!parent.value && !parent.value.abilities.create)

function markDenied() {
  denied.value = true
  retryAction = null
  items.value = []
  breadcrumbs.value = []
  parent.value = undefined
  next.value = null
  error.value = 'Нет прав доступа к выбранному диску или папке.'
}

function describeError(failure: unknown): string {
  if (isDriveDenied(failure)) return 'Нет прав доступа к выбранному диску или папке.'
  const status = typeof failure === 'object' && failure !== null && 'status' in failure && typeof failure.status === 'number'
    ? failure.status
    : undefined
  if (status === 409) return 'Конфликт имени или версии файла. Обновите папку и повторите.'
  if (status === 422) return 'Файл не прошёл проверку. Выберите другой файл или повторите.'
  if (failure instanceof Error && failure.message) return failure.message
  return 'Не удалось проверить файл. Проверьте доступ и состояние загрузки.'
}

onScopeDispose(() => stop.abort())

async function run(action: () => Promise<void>) {
  if (busy.value || stop.signal.aborted) return
  busy.value = true
  error.value = ''
  denied.value = false
  retryAction = action
  try {
    await action()
    retryAction = null
  } catch (failure) {
    if (stop.signal.aborted) return
    if (isDriveDenied(failure)) {
      markDenied()
    } else {
      error.value = describeError(failure)
    }
  } finally {
    busy.value = false
  }
}

function retryLast() {
  if (retryAction && !denied.value) void run(retryAction)
}

function goUp() {
  const destination = parent.value?.parent_id
  if (destination) void run(() => load(destination))
}

async function load(id?: string, cursor?: string) {
  if (!drive.value) return
  if (!cursor) {
    items.value = []
    breadcrumbs.value = []
    parent.value = undefined
    next.value = null
  }
  const page = await adapter.page({ driveId: drive.value, parentId: id, cursor })
  breadcrumbs.value = page.breadcrumbs
  folder.value = page.breadcrumbs.at(-1)?.id ?? ''
  if (folder.value) parent.value = await adapter.client.nodes.get(folder.value)
  items.value = [...items.value, ...page.items.filter((n) => n.abilities.view)]
  next.value = page.nextCursor
}

async function switchDrive(nextDriveId: string) {
  drive.value = nextDriveId
  folder.value = ''
  breadcrumbs.value = []
  items.value = []
  parent.value = undefined
  next.value = null
  await load()
}

async function loadInitial() {
  const [companyDrives, projectDrives] = await Promise.all([adapter.drives(), adapter.projects()])
  drives.value = [...companyDrives, ...projectDrives.map((d) => ({ ...d, profile: 'project', status: 'active' }))]
  drive.value = drives.value[0]?.id ?? ''
  if (drive.value) await load()
}

onMounted(() => run(loadInitial))

async function choose(node: Node) {
  if (node.kind === 'folder') return load(node.id)
  const pin = mode.value === 'pin'
  const revisionId = node.file?.revision_id ?? node.document?.revision_id
  if (pin && !revisionId) throw new Error('У файла ещё нет готовой версии для закрепления.')
  const receipt = await adapter.json<DriveChoice & { scan: string }>('/api/v1/files/nodes/' + node.id + '/resolve-pointer', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ purpose: props.purpose, mode: mode.value, revisionId: pin ? revisionId : undefined }),
  })
  if (receipt.scan !== 'clean' || receipt.mode !== mode.value || (pin && receipt.revisionId !== revisionId)) {
    throw new Error('Файл ещё проверяется или недоступен для прикрепления.')
  }
  emit('select', { nodeId: node.id, revisionId: receipt.revisionId, revisionKind: receipt.revisionKind, mode: mode.value })
}

function upload(event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (file && !busy.value && parent.value?.abilities.create) {
    const targetFolder = folder.value || null
    const operation = adapter.client.uploads.start(drive.value, file, { parentId: targetFolder })
    const refresh = () => load(targetFolder ?? undefined)
    void run(async () => {
      await operation.start()
      retryAction = refresh
      await refresh()
    })
  }
}
</script>
<template>
  <FxSheet show title="Выбор с диска" @close="emit('close')">
    <p>Для открытия {{ purpose === 'task_result' ? 'проверяющему' : 'участникам беседы' }} нужен отдельный доступ на диске.</p>
    <FxAlert
      v-if="error"
      type="error"
      :retry-label="!denied && retryAction ? 'Повторить' : ''"
      :retrying="busy"
      @retry="retryLast"
    >
      {{ error }}
    </FxAlert>
    <DriveRootSelect v-model:value="drive" label="Диск" :drives="drives" :disabled="busy || !drives.length"
      @update:value="run(() => switchDrive($event))" />
    <FxSelect v-if="purpose === 'message_attachment'" v-model:value="mode" aria-label="Редакция"
      :disabled="busy" :options="[
        { value: 'live', label: 'Текущая версия' }, { value: 'pin', label: 'Закрепить версию' },
      ]" />
    <FxBreadcrumb v-if="breadcrumbs.length > 1" class="picker-path" aria-label="Путь">
      <FxBreadcrumbItem @click="run(() => load())">{{ currentDriveName }}</FxBreadcrumbItem>
      <FxBreadcrumbItem v-for="part in breadcrumbs.slice(1)" :key="part.id"
        @click="run(() => load(part.id))">{{ part.name }}</FxBreadcrumbItem>
    </FxBreadcrumb>
    <div class="picker-toolbar">
      <FxButton v-if="parent?.parent_id" :disabled="busy" @click="goUp">Вверх</FxButton>
      <label v-if="parent?.abilities.create" class="picker-upload">
        Загрузить файл
        <input type="file" :disabled="busy" @change="upload">
      </label>
      <span v-else-if="readOnlyFolder && !denied" class="picker-readonly">Нет прав на загрузку в эту папку</span>
    </div>
    <p v-if="busy" role="status">Проверка…</p>
    <p v-else-if="!denied && !drives.length && !error">Нет доступных дисков</p>
    <p v-else-if="!denied && !items.length && !error">Нет доступных файлов</p>
    <div v-if="!denied && items.length" class="picker-items">
      <FxButton v-for="item in items" :key="item.id" :disabled="busy" @click="run(() => choose(item))">
        {{ item.kind === 'folder' ? 'Папка · ' : '' }}{{ item.name }}
      </FxButton>
    </div>
    <FxButton v-if="!denied && next" :disabled="busy" @click="run(() => load(folder || undefined, next!))">Ещё</FxButton>
    <template #footer>
      <FxButton @click="emit('close')">Отмена</FxButton>
    </template>
  </FxSheet>
</template>
<style scoped>
.picker-path {
  overflow-x: auto;
  overflow-wrap: anywhere;
}
.picker-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);
}
.picker-upload {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);
  font-size: 13px;
}
.picker-readonly {
  font-size: 12px;
  color: var(--color-text-muted);
}
.picker-items {
  display: grid;
  gap: var(--spacing-xs);
}
</style>
