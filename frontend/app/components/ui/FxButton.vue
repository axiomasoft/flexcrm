<script setup lang="ts">
import { NButton } from 'naive-ui'

withDefaults(
  defineProps<{
    type?: 'default' | 'primary' | 'info' | 'success' | 'warning' | 'error'
    size?: 'tiny' | 'small' | 'medium' | 'large'
    loading?: boolean
    disabled?: boolean
    text?: boolean
    block?: boolean
    quaternary?: boolean
    secondary?: boolean
    ghost?: boolean
    circle?: boolean
    attrType?: 'button' | 'submit' | 'reset'
  }>(),
  {
    type: 'default',
    size: 'medium',
    loading: false,
    disabled: false,
    text: false,
    block: false,
    quaternary: false,
    secondary: false,
    ghost: false,
    circle: false,
    attrType: 'button',
  },
)
</script>

<template>
  <NButton
    :type="type"
    :text="text"
    :class="{ 'fx-text-action': text }"
    :size="size"
    :loading="loading"
    :disabled="disabled"
    :block="block"
    :quaternary="quaternary"
    :secondary="secondary"
    :ghost="ghost"
    :circle="circle"
    :attr-type="attrType"
  >
    <template v-if="$slots.icon" #icon>
      <slot name="icon" />
    </template>
    <slot />
  </NButton>
</template>

<style scoped>
/* Allow an icon, its label and a counter to share the parent flex layout. */
.fx-text-action :deep(.n-button__content) {
  display: contents;
}
</style>
