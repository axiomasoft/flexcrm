<script setup lang="ts">
import { useId } from 'vue'
import { useTheme } from '@themeply/vue'
import { FxRadioButton, FxRadioGroup } from '~/components/ui/controls'
import { Check } from 'lucide-vue-next'
import { palettes } from '#theme'
import { usePalette } from '~/composables/useAppNaiveTheme'
import FxButton from '~/components/ui/FxButton.vue'

withDefaults(defineProps<{ compact?: boolean }>(), { compact: false })

const palette = usePalette()
const { preference, set } = useTheme()
const radioGroupName = useId()
</script>

<template>
  <div data-fx-appearance class="fx-appearance" :class="{ '--compact': compact }">
    <div class="fx-appearance__section">
      <div class="fx-appearance__label">Палитра</div>
      <div class="fx-appearance__colors" role="group" aria-label="Палитра">
        <FxButton
          v-for="(item, key) of palettes"
          :key="key"
          class="fx-appearance__palette-btn"
          :size="compact ? 'small' : 'medium'"
          :aria-pressed="palette === key"
          :type="palette === key ? 'primary' : 'default'"
          secondary
          @click="palette = key"
        >
          <template #icon>
            <span
              class="fx-appearance__swatch"
              :style="{ background: item.swatch || 'var(--color-action-primary)' }"
            >
              <Check v-if="palette === key" :size="13" aria-hidden="true" />
            </span>
          </template>
          <span class="fx-appearance__palette-label">{{ item.label }}</span>
        </FxButton>
      </div>
    </div>

    <div class="fx-appearance__section">
      <div class="fx-appearance__label">Режим</div>
      <FxRadioGroup
        :name="radioGroupName"
        :size="compact ? 'small' : 'medium'"
        :value="preference"
        aria-label="Режим"
        @update:value="set"
      >
        <FxRadioButton value="light">Светлый</FxRadioButton>
        <FxRadioButton value="dark">Тёмный</FxRadioButton>
        <FxRadioButton value="system">Авто</FxRadioButton>
      </FxRadioGroup>
    </div>
  </div>
</template>

<style scoped lang="scss">
.fx-appearance {
  display: grid;
  gap: var(--spacing-sm);

  &.--compact {
    gap: var(--spacing-xs);
  }

  &__section {
    display: grid;
    gap: 6px;
  }

  &__label {
    font-size: 11px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--color-text-muted);
  }

  &__colors {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: var(--spacing-xs);
  }

  &__palette-btn {
    color: var(--color-text);
    justify-content: flex-start;

    &[aria-pressed='true'] {
      box-shadow: inset 0 0 0 1px var(--color-action-primary);
    }
  }

  &__palette-label {
    @include fx-truncate;
  }

  &__swatch {
    display: grid;
    place-items: center;
    width: 18px;
    height: 18px;
    flex-shrink: 0;
    border-radius: var(--radius-full);
    color: var(--color-shell-foreground);
  }

  :deep(.n-radio-group) {
    display: flex;
    width: 100%;
  }

  :deep(.n-radio-button) {
    flex: 1;
    text-align: center;
    padding-inline: var(--spacing-xs);
  }
}

@media (forced-colors: active) {
  .fx-appearance__palette-btn[aria-pressed='true'] {
    outline: 2px solid Highlight;
    outline-offset: -2px;
  }
}
</style>
