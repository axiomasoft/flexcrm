<script setup lang="ts">
import { VaulterNodeList, type Node, type NodeId } from '@vaulter/vue'
import '@vaulter/vue/theme.css'
import './theme.css'

defineProps<{
  nodes: Node[]
  viewMode: 'list' | 'grid'
  loading?: boolean
  dark?: boolean
}>()

const selectedIds = defineModel<readonly NodeId[]>({ default: () => [] })
const emit = defineEmits<{ open: [node: Node] }>()

function canAttach(node: Node): boolean {
  const scanStatus = node.file?.scan_status
  return node.kind === 'file'
    && node.abilities.view && node.abilities.download
    && (scanStatus === 'clean' || scanStatus === 'not_required')
}
</script>

<template>
  <section class="fx-office" data-vaulter-theme :data-office-theme="dark ? 'dark' : 'light'">
    <VaulterNodeList
      v-model:selected-ids="selectedIds"
      :nodes="nodes"
      :view-mode="viewMode"
      :loading="loading"
      :is-selectable="canAttach"
      :actions="[]"
      selection-mode="multiple"
      label="Файлы для вложения"
      @open="emit('open', $event)"
    >
      <template #preview="{ node, selected }">
        <span v-if="selected" :aria-label="`Выбрано: ${node.name}`">✓</span>
      </template>
    </VaulterNodeList>
  </section>
</template>
