<script setup lang="ts">
import { defineAsyncComponent } from 'vue'
import { FxPopover } from '~/components/ui/controls'
import { Palette } from 'lucide-vue-next'
import FxButton from '~/components/ui/FxButton.vue'

const FxAppearanceControls = defineAsyncComponent(() => import('./FxAppearanceControls.vue'))
</script>

<template>
  <FxPopover
    data-fx-appearance
    trigger="click"
    placement="bottom-end"
    :width="288"
    style="max-width: calc(100vw - 24px)"
  >
    <template #trigger>
      <FxButton text data-fx-appearance class="fx-theme-switch" aria-label="Оформление" title="Оформление">
        <Palette :size="19" />
      </FxButton>
    </template>
    <div class="appearance">
      <strong>Оформление</strong>
      <FxAppearanceControls />
    </div>
  </FxPopover>
</template>

<style scoped lang="scss">
.fx-theme-switch {
  @include fx-focus-ring;
  width: 34px;
  height: 34px;
  color: var(--color-text-muted);
  border-radius: var(--radius-md);
  &:hover { background: var(--color-shell-sidebar-hover); }
}
.appearance {
  display: grid;
  gap: var(--spacing-sm);
  padding-block: var(--spacing-xs);
}
</style>
