<script setup lang="ts">
import { computed, h, provide, ref, type App } from 'vue'
import { VaulterUploader, provideVaulterClient, type VaulterClient } from '@vaulter/vue'
import { FxDropdown, FxIconBox, type DropdownOption } from '~/components/ui/controls'
import FxButton from '~/components/ui/FxButton.vue'
import { ChevronDown, FileText, FileUp, FolderPlus, LayoutDashboard, Plus } from 'lucide-vue-next'

const props = defineProps<{ busy: boolean; driveId: string; parentId: string | null; client: VaulterClient; documentEnabled: boolean }>()
const emit = defineEmits<{ folder: []; document: []; board: []; uploaded: []; error: [error: unknown] }>()
// The package accepts a Vue provider and uses its provide() method. Keep the
// client in this component's context, so a retiring uploader keeps its old client.
provideVaulterClient({ provide } as unknown as App, props.client)
const uploader = ref<InstanceType<typeof VaulterUploader>>()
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
function select(key: string) {
  if (props.busy) return
  if (key === 'upload') uploader.value?.openPicker()
  if (key === 'folder') emit('folder')
  if (key === 'document') emit('document')
  if (key === 'board') emit('board')
}
</script>

<template>
  <div class="drive-add">
    <FxDropdown trigger="click" placement="bottom-start" :options="options" :disabled="busy" @select="select">
      <FxButton type="primary" :loading="busy" aria-haspopup="menu">
        <template #icon><FxIconBox :component="Plus" /></template>
        Добавить <FxIconBox :component="ChevronDown" :size="15" />
      </FxButton>
    </FxDropdown>
    <VaulterUploader ref="uploader" :drive-id="driveId" :parent-id="parentId" :resumable-threshold="0"
      :disabled="busy" @uploaded="emit('uploaded')" @error="(_file, error) => emit('error', error)">
      <template #dropzone><span class="drive-drop-target" /></template>
      <template #item="{ item, progress, cancel }">
        <div class="row" role="status">
          <span>{{ item.name }}</span>
          <progress v-if="item.status === 'uploading'" :value="progress" max="100" />
          <FxButton v-if="item.status === 'uploading' && item.abort" size="small" @click="cancel">Отменить загрузку</FxButton>
          <span v-else-if="item.status === 'cancelled'">Отменено</span>
          <span v-else-if="item.status === 'done'">Готово</span>
        </div>
      </template>
    </VaulterUploader>
  </div>
</template>
<style scoped>
.drive-add :deep(.vaulter-uploader) { padding: 0; border: 0; }
.drive-drop-target { display: none; }
</style>
