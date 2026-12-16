<script setup lang="ts">
import { NModal } from 'naive-ui'
withDefaults(defineProps<{ show: boolean; title: string; width?: number; busy?: boolean }>(), {
  width: 500,
  busy: false,
})
const emit = defineEmits<{ close: []; afterLeave: [] }>()
</script>
<template>
  <NModal
    :show="show"
    preset="card"
    :title="title"
    :aria-label="title"
    :style="{ width: width + 'px', maxWidth: 'calc(100vw - 32px)' }"
    :bordered="false"
    :closable="!busy"
    :mask-closable="!busy"
    :close-on-esc="!busy"
    @update:show="!$event && emit('close')"
    @after-leave="emit('afterLeave')"
  >
    <div class="fx-work" :inert="!show">
      <div class="stack"><slot /></div>
    </div>
  </NModal>
</template>
