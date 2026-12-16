<script setup lang="ts">
import { NAlert } from 'naive-ui'

withDefaults(
  defineProps<{
    type: 'info' | 'success' | 'warning' | 'error'
    bordered?: boolean
  }>(),
  { bordered: true },
)
</script>

<template>
  <NAlert :type="type" :bordered="bordered" :role="type === 'error' ? 'alert' : 'status'">
    <slot />
  </NAlert>
</template>
