<script setup lang="ts">
import { computed } from 'vue'
import { resolveIconComponent } from '~/core/icons/iconRegistry'

const props = withDefaults(
  defineProps<{
    name?: string
    size?: number
    strokeWidth?: number
  }>(),
  {
    name: 'dot',
    size: 18,
    strokeWidth: 1.85,
  },
)

const iconComponent = computed(() => resolveIconComponent(props.name))
</script>

<template>
  <component
    :is="iconComponent"
    class="fx-icon"
    :size="size"
    :stroke-width="strokeWidth"
    aria-hidden="true"
  />
</template>

<style scoped lang="scss">
.fx-icon {
  flex-shrink: 0;
  display: inline-block;
  vertical-align: middle;
}
</style>
