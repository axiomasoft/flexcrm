<script setup lang="ts">
import { computed, h, onScopeDispose, reactive, ref } from 'vue'
import { humanByteSize, type Node, type ResumableUpload, type VaulterClient } from '@vaulter/vue'
import { FxDropdown, FxIconBox, type DropdownOption } from '~/components/ui/controls'
import FxButton from '~/components/ui/FxButton.vue'
import { ChevronDown, FileText, FileUp, FolderPlus, LayoutDashboard, Plus } from 'lucide-vue-next'
import { isDriveDenied } from './driveAdapter'

export type DriveUploadTarget = { driveId: string; parentId: string | null }

interface UploadQueueItem {
  id: number
  file: File
  name: string
  size: number
  sent: number
  status: 'uploading' | 'done' | 'error' | 'cancelled'
  error: string
  retryable: boolean
  targetDriveId: string
  targetParentId: string | null
  targetLabel: string
  client: VaulterClient
  upload: ResumableUpload | null
}

const props = withDefaults(defineProps<{
  busy: boolean
  creating: boolean
  error: string
  driveId: string
  parentId: string | null
  client: VaulterClient
  documentEnabled: boolean
  canWrite?: boolean
  targetLabel?: string
}>(), {
  canWrite: true,
  targetLabel: 'Корень диска',
})

const emit = defineEmits<{
  folder: []
  createFolder: [name: string]
  close: []
  document: []
  board: []
  uploaded: [target: DriveUploadTarget]
  error: [error: unknown, file: File]
}>()

const fileInput = ref<HTMLInputElement>()
const items = reactive<UploadQueueItem[]>([])
let nextId = 0
let disposed = false

onScopeDispose(() => {
  disposed = true
  for (const item of items) {
    if (item.status === 'uploading' && item.upload) {
      item.status = 'cancelled'
      void item.upload.abort()
    }
  }
})

const icon = (component: typeof FileText) => () => h(FxIconBox, { component, size: 18 })
const options = computed<DropdownOption[]>(() => [
  { key: 'uploads', type: 'group', label: 'Загрузка', children: [{ key: 'upload', label: 'Файл', icon: icon(FileUp) }] },
  { key: 'create', type: 'group', label: 'Создание', children: [
    { key: 'folder', label: 'Папка', icon: icon(FolderPlus) },
    ...(props.documentEnabled ? [
      { key: 'document', label: 'Текстовый документ', icon: icon(FileText) },
      { key: 'board', label: 'Свободный холст', icon: icon(LayoutDashboard) },
    ] : []),
  ] },
])

const hasFinished = computed(() => items.some((item) => item.status !== 'uploading'))

function openPicker() {
  fileInput.value?.click()
}

function select(key: string) {
  if (props.busy || !props.canWrite) return
  if (key === 'upload') openPicker()
  if (key === 'folder') emit('folder')
  if (key === 'document') emit('document')
  if (key === 'board') emit('board')
}

function uploadErrorMessage(error: unknown): { message: string; retryable: boolean } {
  if (isDriveDenied(error)) {
    return { message: 'Нет прав на загрузку в эту папку', retryable: false }
  }
  const status = typeof error === 'object' && error !== null && 'status' in error && typeof error.status === 'number'
    ? error.status
    : undefined
  if (status === 409) return { message: 'Файл с таким именем уже существует', retryable: true }
  if (status === 413) return { message: 'Файл превышает допустимый размер', retryable: true }
  if (status === 422) return { message: 'Проверьте имя и допустимые символы файла', retryable: true }
  const reason = error instanceof Error && error.message ? error.message : 'Не удалось загрузить файл'
  return { message: reason, retryable: true }
}

function progressOf(item: UploadQueueItem): number {
  if (item.size <= 0) return item.status === 'done' ? 1 : 0
  return Math.min(Math.max(item.sent / item.size, 0), 1)
}

function progressPercent(item: UploadQueueItem): number {
  return Math.round(progressOf(item) * 100)
}

async function runUpload(item: UploadQueueItem): Promise<void> {
  item.status = 'uploading'
  item.error = ''
  item.retryable = false
  if (!item.upload) {
    item.sent = 0
    item.upload = item.client.uploads.start(item.targetDriveId, item.file, {
      parentId: item.targetParentId,
      onProgress: (sent) => {
        if (!disposed && item.status === 'uploading') item.sent = sent
      },
    })
  }
  const current = item.upload
  const isCurrent = () => !disposed && item.status === 'uploading' && item.upload === current
  try {
    const node: Node = await current.start()
    if (!isCurrent()) return
    void node
    item.sent = item.size
    item.status = 'done'
    item.upload = null
    emit('uploaded', { driveId: item.targetDriveId, parentId: item.targetParentId })
  } catch (error) {
    if (!isCurrent()) return
    const { message, retryable } = uploadErrorMessage(error)
    item.status = 'error'
    item.error = message
    item.retryable = retryable
    emit('error', error, item.file)
  }
}

function enqueue(files: File[]) {
  if (!props.canWrite || props.busy || !files.length) return
  const targetDriveId = props.driveId
  const targetParentId = props.parentId
  const targetLabel = props.targetLabel
  const client = props.client
  for (const file of files) {
    items.push({
      id: nextId++,
      file,
      name: file.name,
      size: file.size,
      sent: 0,
      status: 'uploading',
      error: '',
      retryable: false,
      targetDriveId,
      targetParentId,
      targetLabel,
      client,
      upload: null,
    })
    const item = items[items.length - 1]!
    void runUpload(item)
  }
}

function onPick(event: Event) {
  const input = event.target as HTMLInputElement
  if (input.files) enqueue(Array.from(input.files))
  // Reset so re-picking the same file triggers change again.
  input.value = ''
}

async function cancelItem(item: UploadQueueItem) {
  if (item.status !== 'uploading' || !item.upload) return
  const current = item.upload
  item.status = 'cancelled'
  item.error = ''
  item.retryable = false
  item.upload = null
  try {
    await current.abort()
  } catch {
    // Aborting an already settled upload does not turn cancellation into failure.
  }
}

function retryItem(item: UploadQueueItem) {
  if (item.status !== 'error' || !item.retryable) return
  void runUpload(item)
}

function clearFinished() {
  for (let i = items.length - 1; i >= 0; i -= 1) {
    if (items[i]!.status !== 'uploading') items.splice(i, 1)
  }
}

defineExpose({ openPicker, items, clearFinished, retryItem, cancelItem })
</script>

<template>
  <div v-if="canWrite || items.length" class="drive-add">
    <FxNamePopover v-if="canWrite" :show="creating" label="Название папки" placeholder="Например, Договоры"
      placement="bottom-start" :busy="busy" :error="error" @submit="emit('createFolder', $event)" @close="emit('close')">
      <FxDropdown trigger="click" placement="bottom-start" :options="options" :disabled="busy || creating" @select="select">
        <FxButton type="success" :loading="busy" aria-haspopup="menu" @click="creating && emit('close')">
          <template #icon><FxIconBox :component="Plus" /></template>
          Добавить <FxIconBox :component="ChevronDown" :size="15" />
        </FxButton>
      </FxDropdown>
    </FxNamePopover>
    <input
      ref="fileInput"
      type="file"
      multiple
      hidden
      :disabled="busy || !canWrite"
      aria-label="Выбрать файлы для загрузки"
      @change="onPick"
    >
    <div v-if="items.length" class="drive-upload-panel">
      <div class="drive-upload-header">
        <span>Загрузки ({{ items.length }})</span>
        <FxButton v-if="hasFinished" size="small" quaternary @click="clearFinished">Очистить</FxButton>
      </div>
      <ul class="drive-upload-queue" aria-label="Очередь загрузки">
        <li v-for="item in items" :key="item.id" class="drive-upload-item" :data-status="item.status" role="status">
          <div class="drive-upload-meta">
            <strong class="drive-upload-name">{{ item.name }}</strong>
            <span class="drive-upload-details">
              {{ humanByteSize(item.size) }} · В папку: {{ item.targetLabel }}
            </span>
          </div>
          <template v-if="item.status === 'uploading'">
            <div class="drive-upload-progress">
              <progress :value="progressOf(item)" max="1" :aria-label="'Загрузка ' + item.name" />
              <span>{{ progressPercent(item) }}%</span>
            </div>
            <FxButton size="small" @click="cancelItem(item)">Отменить загрузку</FxButton>
          </template>
          <span v-else-if="item.status === 'cancelled'" class="drive-upload-state">Отменено</span>
          <span v-else-if="item.status === 'done'" class="drive-upload-state drive-upload-state--done">Готово</span>
          <div v-else class="drive-upload-failure">
            <span class="drive-upload-error" role="alert">{{ item.error }}</span>
            <FxButton v-if="item.retryable" size="small" @click="retryItem(item)">Повторить</FxButton>
          </div>
        </li>
      </ul>
    </div>
  </div>
</template>
<style scoped>
.drive-add {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);
  max-width: 100%;
}
.drive-upload-panel {
  flex: 1 1 100%;
  min-width: 0;
  max-width: min(460px, 100%);
  padding: var(--spacing-xs) var(--spacing-sm);
  border-radius: var(--radius-md);
  background: var(--color-bg-elevated);
  color: var(--color-text);
  box-shadow: var(--shadow-md);
}
.drive-upload-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-xs);
  font-size: 12px;
  font-weight: 600;
  color: var(--color-text-muted);
  margin-bottom: var(--spacing-xs);
}
.drive-upload-queue {
  display: grid;
  gap: var(--spacing-xs);
  padding: 0;
  margin: 0;
  list-style: none;
}
.drive-upload-item {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-xs);
  padding-top: var(--spacing-xs);
  border-top: 1px solid var(--color-border);
  min-width: 0;
  overflow-wrap: anywhere;
  font-size: 13px;
}
.drive-upload-item:first-child {
  padding-top: 0;
  border-top: 0;
}
.drive-upload-meta {
  display: grid;
  min-width: 0;
  flex: 1 1 160px;
}
.drive-upload-name {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.drive-upload-details,
.drive-upload-state {
  font-size: 12px;
  color: var(--color-text-muted);
}
.drive-upload-state--done {
  color: var(--color-status-success);
}
.drive-upload-progress {
  display: flex;
  align-items: center;
  gap: var(--spacing-xs);
  font-size: 12px;
}
.drive-upload-progress progress {
  width: 96px;
}
.drive-upload-failure {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);
  width: 100%;
  min-width: 0;
}
.drive-upload-error {
  flex: 1 1 140px;
  min-width: 0;
  font-size: 12px;
  color: var(--color-status-error);
  overflow-wrap: anywhere;
}
</style>
