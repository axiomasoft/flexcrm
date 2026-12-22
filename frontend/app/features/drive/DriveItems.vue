<script setup lang="ts">
import { VaulterNodeList, humanByteSize, type Node, type NodeAction, type VaulterSelectionChange } from '@vaulter/vue'
import { File, FileArchive, FileAudio, FileImage, FileSpreadsheet, FileText, FileVideo, Folder, Info, Pencil, Star } from 'lucide-vue-next'
import FxButton from '~/components/ui/FxButton.vue'

defineProps<{ items: Node[]; grid: boolean; selected: string[]; renaming: Node | null; busy: boolean; error: string }>()
const emit = defineEmits<{
  close: []
  rename: [name: string]
  selectionChange: [change: VaulterSelectionChange]
  action: [action: NodeAction, node: Node]
  open: [node: Node]
  inspect: [id: string]
}>()
const icons = {
  folder: Folder, document: FileText, image: FileImage, pdf: FileText, archive: FileArchive,
  audio: FileAudio, video: FileVideo, file: File,
}
const dates = new Intl.DateTimeFormat('ru-RU', { day: 'numeric', month: 'short', year: 'numeric' })
function modified(node: Node) {
  const value = Date.parse(node.content_modified_at ?? node.updated_at)
  return Number.isFinite(value) ? dates.format(value) : ''
}
function isSheet(node: Node) {
  return node.presentation?.document_type === 'vaulter/spreadsheet' || /^(xlsx?|csv|ods)$/i.test(node.extension ?? '')
}
</script>

<template>
  <VaulterNodeList class="drive-items" :nodes="items" :view-mode="grid ? 'grid' : 'list'" selection-mode="multiple"
    :selected-ids="selected" :actions="['rename']" label="Файлы диска"
    @selection-change="emit('selectionChange', $event)" @action="(action, node) => emit('action', action, node)" @open="emit('open', $event)">
    <template #icon="{ node, kind }">
      <component :is="isSheet(node) ? FileSpreadsheet : icons[kind]" :class="{ sheet: isSheet(node) }"
        :stroke-width="kind === 'folder' ? 1 : 1.3" />
    </template>
    <template #name="{ node }">
      <FxButton v-if="node.abilities.view" text class="drive-name" :title="node.name"
        @click.stop="emit('open', node)">
        <span>{{ node.name }}</span>
      </FxButton>
      <span v-else>{{ node.name }}</span>
      <span class="drive-meta">
        <time>{{ modified(node) }}</time>
        <span v-if="node.kind !== 'folder' && node.size_bytes != null">{{ humanByteSize(node.size_bytes) }}</span>
      </span>
    </template>
    <template #actions="{ node, actions, run }">
      <Star v-if="node.viewer.starred" class="star" :size="16" fill="currentColor" aria-label="В избранном" />
      <FxNamePopover v-if="actions.includes('rename')" :show="renaming?.id === node.id" label="Переименовать"
        input-id="rename-node" :initial="node.name" submit-label="Сохранить" :busy="busy" :error="error"
        @submit="emit('rename', $event)" @close="emit('close')">
        <FxButton size="small" quaternary circle title="Переименовать" aria-haspopup="dialog"
          :aria-label="'Переименовать ' + node.name" :aria-expanded="renaming?.id === node.id" @click.stop="run('rename')">
          <Pencil :size="15" />
        </FxButton>
      </FxNamePopover>
      <FxButton v-if="node.abilities.view" size="small" quaternary circle title="Свойства"
        :aria-label="'Свойства ' + node.name" @click.stop="emit('inspect', node.id)">
        <Info :size="17" />
      </FxButton>
    </template>
  </VaulterNodeList>
</template>

<style scoped lang="scss">
.drive-items.vaulter-node-list {
  --tile: clamp(196px, 14.5vw, 288px);
  background: transparent;
  padding-bottom: var(--spacing-md);
  :deep(.vaulter-node-list__item) {
    display: flex;
    align-items: center;
    gap: var(--spacing-sm);
    min-width: 0;
    padding: var(--spacing-md);
    background: var(--color-bg-elevated);
    box-shadow: var(--shadow-md);
    border-radius: var(--radius-lg);
    position: relative;
    cursor: pointer;
    transition: box-shadow var(--duration-fast), background var(--duration-fast);
    &:hover { background: var(--color-bg-subtle); box-shadow: var(--shadow-lg); }
    &:focus-visible { outline: 2px solid var(--color-shell-foreground); outline-offset: 3px; }
    &.is-selected {
      background: var(--vaulter-selected);
      box-shadow: inset 0 0 0 3px var(--color-action-primary), var(--shadow-md);
      outline: 2px solid var(--color-shell-foreground);
    }
  }
  :deep(.vaulter-node-list__icon) {
    display: grid;
    place-items: center;
    color: var(--color-action-primary);
    svg { width: 100%; height: 100%; fill: color-mix(in srgb, currentColor 12%, transparent); }
    &.vaulter-node-icon--folder svg { color: var(--color-drive-folder); fill: currentColor; }
    &.vaulter-node-icon--pdf { color: var(--color-status-error); }
    &.vaulter-node-icon--archive { color: var(--color-status-warning); }
    &.vaulter-node-icon--image, .sheet { color: var(--color-status-success); }
    &.vaulter-node-icon--audio, &.vaulter-node-icon--video { color: var(--color-drive-media); }
  }
  :deep(.vaulter-node-list__size), :deep(.vaulter-node-list__modified) { display: none; }
  :deep(.vaulter-node-list__name) { min-width: 0; width: 100%; }
  :deep(.vaulter-node-list__actions) {
    display: flex;
    align-items: center;
    color: var(--color-text-muted);
    button { color: inherit; }
  }
  .star { color: var(--color-status-warning); margin-right: 6px; }
  .drive-name {
    min-width: 0;
    display: flex;
    max-width: 100%;
    justify-content: flex-start;
    color: var(--color-text);
    font-weight: 600;
    font-size: 14px;
    span { overflow: hidden; white-space: nowrap; text-overflow: ellipsis; line-height: 1.5; }
    &:hover { color: var(--color-link); }
  }
  .drive-meta { display: flex; gap: 10px; font-size: 12px; color: var(--color-text-muted); }
  &[data-view='grid'] {
    :deep(.vaulter-node-list__items) {
      display: grid;
      gap: var(--spacing-md);
      grid-template-columns: repeat(auto-fill, minmax(min(100%, var(--tile)), 1fr));
    }
    :deep(.vaulter-node-list__item) {
      flex-direction: column;
      justify-content: flex-end;
      aspect-ratio: 1.08;
    }
    :deep(.vaulter-node-list__icon) {
      width: 48%;
      height: 52%;
      min-height: 60px;
      filter: drop-shadow(0 6px 6px color-mix(in srgb, currentColor 16%, transparent));
    }
    :deep(.vaulter-node-icon--folder) { width: 64%; height: 58%; }
    :deep(.vaulter-node-list__actions) { position: absolute; top: 7px; right: 7px; left: 12px; justify-content: flex-end; }
    .star { margin-right: auto; }
    .drive-meta { margin-top: 3px; justify-content: space-between; }
  }
  &[data-view='list'] {
    :deep(.vaulter-node-list__items) { background: var(--color-bg-elevated); border-radius: var(--radius-lg); }
    :deep(.vaulter-node-list__item) {
      padding-block: 4px;
      min-height: var(--fx-row-height);
      box-shadow: none;
      border-radius: 0;
      &:first-child { border-start-start-radius: var(--radius-lg); border-start-end-radius: var(--radius-lg); }
      &:last-child { border-end-start-radius: var(--radius-lg); border-end-end-radius: var(--radius-lg); }
      & + li { border-top: 1px solid var(--color-border); }
      &.is-selected { outline: 2px solid var(--color-action-primary); outline-offset: -2px; }
      &:focus-visible { outline-color: var(--color-focus-ring); outline-offset: -2px; }
    }
    :deep(.vaulter-node-list__name) { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
    :deep(.vaulter-node-list__icon) { width: 26px; flex: none; }
    :deep(.vaulter-node-list__actions) { min-width: 84px; justify-content: flex-end; }
    .drive-meta { flex: 0 0 228px; justify-content: space-between; font-size: 13px; }
  }
}
@container (max-width: 640px) {
  .drive-items.vaulter-node-list {
    --tile: 144px;
    &[data-view='grid'] {
      :deep(.vaulter-node-list__items) { gap: 10px; }
      :deep(.vaulter-node-list__item) { padding: 32px 10px 12px; aspect-ratio: auto; gap: 6px; }
      :deep(.vaulter-node-list__icon) { height: 72px; }
      .drive-meta span { display: none; }
    }
    &[data-view='list'] {
      :deep(.vaulter-node-list__name) { display: block; }
      :deep(.vaulter-node-list__item) { padding: 10px; gap: 8px; }
      .drive-meta { font-size: 11px; flex-wrap: wrap; gap: 4px; }
    }
  }
}
@media (hover: hover) and (pointer: fine) {
  .drive-items :deep(.vaulter-node-list__item:not(:hover, :focus-within, .is-selected) .vaulter-node-list__actions button:not([aria-expanded="true"])) {
    opacity: 0;
  }
}
</style>
