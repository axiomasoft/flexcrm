<script setup lang="ts">
import { h, ref } from 'vue'
import {
  FxDropdown,
  FxIconBox,
  FxUpload,
  type DropdownOption,
  type UploadFileInfo,
  type UploadInst,
} from '~/components/ui/controls'
import FxButton from '~/components/ui/FxButton.vue'
import { ChevronDown, FileText, FileUp, FolderPlus, Plus } from 'lucide-vue-next'

const props = defineProps<{ busy: boolean }>()
const emit = defineEmits<{ folder: []; document: []; upload: [file: File] }>()
const upload = ref<UploadInst>()
const icon = (component: typeof FileText) => () => h(FxIconBox, { component, size: 18 })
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
  <FxUpload
    ref="upload"
    abstract
    :disabled="busy"
    :default-upload="false"
    :show-file-list="false"
    @before-upload="beforeUpload"
  >
    <FxDropdown
      trigger="click"
      placement="bottom-start"
      :options="options"
      :disabled="busy"
      @select="select"
    >
      <FxButton type="primary" :loading="busy" aria-haspopup="menu">
        <template #icon><FxIconBox :component="Plus" /></template>
        Добавить
        <FxIconBox :component="ChevronDown" :size="15" style="margin-left: 6px" />
      </FxButton>
    </FxDropdown>
  </FxUpload>
</template>
