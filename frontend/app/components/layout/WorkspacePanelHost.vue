<script setup lang="ts">
import { useSheetContent } from '~/composables/useSheetContent'
import { useWorkspaceExtensions } from '~/composables/useWorkspaceExtensions'
import { panelKey, panelLimit } from '~/core/contracts/panel'
import { usePanelStackStore } from '~/stores/panelStack.store'

const panels = usePanelStackStore()
const { panelViews } = useWorkspaceExtensions()
// Keep the outgoing record mounted until the sheet's leave animation completes.
const slots = Array.from({ length: panelLimit }, (_, index) =>
  useSheetContent(() => panels.stack[index]),
)
</script>

<template>
  <template v-for="(slot, i) in slots" :key="i">
    <component
      v-if="slot.content.value"
      :is="panelViews[slot.content.value.kind]"
      :key="panelKey(slot.content.value)"
      :id="slot.content.value.id"
      :show="slot.visible.value"
      @close="i === panels.stack.length - 1 && panels.requestClose()"
      @after-leave="slot.afterLeave"
    />
  </template>
</template>
