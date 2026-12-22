<script setup lang="ts">
import { computed, h } from 'vue'
import { FxSelect } from '~/components/ui/controls'

const props = defineProps<{
  value: string | null
  drives: readonly { id: string; name: string }[]
  label: string
}>()
defineEmits<{ 'update:value': [id: string] }>()
const options = computed(() => props.drives.map(drive => ({ value: drive.id, label: drive.name })))
function renderDrive(item: { value?: unknown; label?: unknown }) {
  return h('span', { 'data-drive-id': item.value }, String(item.label))
}
</script>

<template>
  <FxSelect filterable :value="value" :options="options" :fallback-option="false"
    :input-props="{ 'aria-label': label }" placeholder="Выберите диск"
    :render-label="renderDrive"
    @update:value="$emit('update:value', $event)" />
</template>
