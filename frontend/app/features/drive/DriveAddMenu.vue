<script setup lang="ts">
import { h, ref } from 'vue'
import {
  NButton,
  NDropdown,
  NIcon,
  NUpload,
  type DropdownOption,
  type UploadFileInfo,
  type UploadInst,
} from 'naive-ui'
import { ChevronDown, FileText, FileUp, FolderPlus, Plus } from 'lucide-vue-next'

const props = defineProps<{ busy: boolean }>()
const emit = defineEmits<{ folder: []; document: []; upload: [file: File] }>()
const upload = ref<UploadInst>()
const icon = (component: typeof FileText) => () => h(NIcon, { component, size: 18 })
const options: DropdownOption[] = [
  {
    key: 'uploads',
    type: 'group',
    label: 'Загрузка',
    children: [{ key: 'upload', label: 'Файл', icon: icon(FileUp) }],
  },
  {
    key: 'create',
    type: 'group',
    label: 'Создание',
    children: [
      { key: 'folder', label: 'Папка', icon: icon(FolderPlus) },
      { key: 'document', label: 'Текстовый документ', icon: icon(FileText) },
    ],
  },
]
function select(key: string) {
  if (props.busy) return
  if (key === 'upload') upload.value?.openOpenFileDialog()
  if (key === 'folder') emit('folder')
  if (key === 'document') emit('document')
}
function beforeUpload({ file }: { file: UploadFileInfo }) {
  if (file.file && !props.busy) emit('upload', file.file)
  return false
}
</script>

<template>
  <NUpload
    ref="upload"
    abstract
    :disabled="busy"
    :default-upload="false"
    :show-file-list="false"
    @before-upload="beforeUpload"
  >
    <NDropdown
      trigger="click"
      placement="bottom-start"
      :options="options"
      :disabled="busy"
      @select="select"
    >
      <NButton type="primary" :loading="busy" aria-haspopup="menu">
        <template #icon><NIcon :component="Plus" /></template>
        Добавить
        <NIcon :component="ChevronDown" :size="15" style="margin-left: 6px" />
      </NButton>
    </NDropdown>
  </NUpload>
</template>
