<script setup lang="ts">
import FxButton from '~/components/ui/FxButton.vue'
import { computed } from 'vue'
import { useTheme } from '@themeply/vue'
import { NTooltip } from 'naive-ui'
import FxIcon from './FxIcon.vue'

const { isDark, preference, toggle } = useTheme()

const title = computed(() => {
  if (preference.value === 'system') {
    return isDark.value ? 'Тема: системная (тёмная)' : 'Тема: системная (светлая)'
  }
  return isDark.value ? 'Переключить на светлую тему' : 'Переключить на тёмную тему'
})
</script>

<template>
  <NTooltip trigger="hover">
    <template #trigger>
      <FxButton text class="fx-theme-switch" :aria-label="title" @click="toggle()">
        <FxIcon :name="isDark ? 'sun' : 'moon'" :size="18" />
      </FxButton>
    </template>
    {{ title }}
  </NTooltip>
</template>

<style scoped lang="scss">
.fx-theme-switch {
  @include fx-focus-ring;
  @include fx-interactive-item;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 34px;
  height: 34px;
  border: 1px solid transparent;
  border-radius: var(--radius-md);
  background: transparent;
  color: var(--color-text-muted);
  cursor: pointer;

  &:hover {
    background: var(--color-shell-sidebar-hover);
    color: var(--color-text);
  }
}
</style>
