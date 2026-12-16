<script setup vapor lang="ts">
const props = withDefaults(
  defineProps<{
    status?: 'online' | 'busy' | 'offline'
    label?: string
  }>(),
  {
    status: 'online',
    label: '',
  },
)
</script>

<template>
  <span
    class="fx-status-dot"
    :class="`--${props.status}`"
    :title="props.label || undefined"
    :aria-label="props.label || props.status"
  />
</template>

<style scoped lang="scss">
.fx-status-dot {
  display: inline-block;
  width: 8px;
  height: 8px;
  border-radius: var(--radius-full);
  flex-shrink: 0;

  &.--online {
    background-color: var(--color-status-success);
  }

  &.--busy {
    background-color: var(--color-status-warning);
  }

  &.--offline {
    background-color: var(--color-border-strong);
  }
}
</style>
