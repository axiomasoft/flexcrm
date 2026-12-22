<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { NModal } from 'naive-ui'

const props = withDefaults(defineProps<{
  show: boolean
  title: string
  width?: number
  busy?: boolean
  variant?: 'dialog' | 'panel'
  mode?: 'view' | 'edit'
  dirty?: boolean
  dirtyLabel?: string
}>(), {
  width: 500,
  busy: false,
  variant: 'dialog',
  dirty: false,
  dirtyLabel: 'Есть несохранённые изменения',
})
const emit = defineEmits<{ close: []; afterLeave: [] }>()

const viewportHeight = ref<number>()
watch(() => props.show, (open, _, onCleanup) => {
  if (!open || typeof window === 'undefined' || !window.visualViewport) {
    viewportHeight.value = undefined
    return
  }
  const vv = window.visualViewport
  const sync = () => {
    viewportHeight.value = Math.round(vv.height)
  }
  sync()
  vv.addEventListener('resize', sync)
  vv.addEventListener('scroll', sync)
  onCleanup(() => {
    vv.removeEventListener('resize', sync)
    vv.removeEventListener('scroll', sync)
    viewportHeight.value = undefined
  })
}, { immediate: true })

const sheetStyle = computed(() => ({
  width: `${props.width}px`,
  maxWidth: props.variant === 'panel' ? '100vw' : 'calc(100vw - 32px)',
  ...(viewportHeight.value ? { '--fx-sheet-vh': `${viewportHeight.value}px` } : {}),
}))
</script>
<template>
  <NModal
    :show="show"
    preset="card"
    class="fx-sheet"
    :class="{ 'fx-sheet--panel': variant === 'panel' }"
    :data-sheet-variant="variant"
    :data-sheet-mode="mode"
    :data-sheet-dirty="dirty ? 'true' : undefined"
    :title="title"
    :aria-label="title"
    :style="sheetStyle"
    :bordered="false"
    :closable="!busy"
    :mask-closable="!busy"
    :close-on-esc="!busy"
    @update:show="!$event && emit('close')"
    @after-leave="emit('afterLeave')"
  >
    <template v-if="mode || dirty || $slots['header-extra']" #header-extra>
      <div class="fx-sheet__meta">
        <span v-if="mode" class="fx-sheet__badge" :data-mode="mode">
          {{ mode === 'edit' ? 'Редактирование' : 'Просмотр' }}
        </span>
        <span v-if="dirty" class="fx-sheet__badge fx-sheet__badge--dirty" role="status">
          {{ dirtyLabel }}
        </span>
        <slot name="header-extra" />
      </div>
    </template>
    <div class="fx-work fx-sheet__body" :inert="!show">
      <div class="stack"><slot /></div>
    </div>
    <template v-if="$slots.footer" #footer>
      <div class="fx-work fx-sheet__footer" :inert="!show">
        <slot name="footer" />
      </div>
    </template>
  </NModal>
</template>

<style lang="scss">
.n-card.n-modal.fx-sheet {
  display: flex;
  flex-direction: column;
  max-height: calc(var(--fx-sheet-vh, 100dvh) - 32px);
  overflow: hidden;

  > .n-card-header {
    flex-shrink: 0;
    position: sticky;
    top: 0;
    z-index: 2;
    gap: var(--spacing-xs);
    background: var(--color-bg-elevated);
    border-block-end: 1px solid var(--color-border);
  }

  > .n-card__content {
    flex: 1 1 auto;
    min-height: 0;
    overflow-y: auto;
    overscroll-behavior: contain;
    -webkit-overflow-scrolling: touch;
  }

  > .n-card__footer {
    flex-shrink: 0;
    position: sticky;
    bottom: 0;
    z-index: 2;
    background: var(--color-bg-elevated);
    border-block-start: 1px solid var(--color-border);
    padding-block-end: max(var(--spacing-sm), env(safe-area-inset-bottom));
  }

  &.fx-sheet--panel,
  &[data-workspace-panel] {
    margin: 0 0 0 auto;
    height: var(--fx-sheet-vh, 100dvh);
    max-height: var(--fx-sheet-vh, 100dvh);
    border-radius: var(--radius-lg) 0 0 var(--radius-lg);
  }

  .fx-sheet__meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: flex-end;
    gap: var(--spacing-2xs);
  }

  .fx-sheet__badge {
    display: inline-flex;
    align-items: center;
    padding: 2px var(--spacing-xs);
    border-radius: var(--radius-full);
    font-size: var(--text-xs, 12px);
    font-weight: 500;
    line-height: 1.4;
    border: 1px solid var(--color-border);
    color: var(--color-text-muted);
    background: var(--color-bg-subtle);
    white-space: nowrap;

    &[data-mode='edit'] {
      color: var(--color-link);
      border-color: color-mix(in srgb, var(--color-action-primary) 35%, transparent);
      background: color-mix(in srgb, var(--color-action-primary) 10%, var(--color-bg-elevated));
    }

    &--dirty {
      color: var(--color-text);
      border-color: color-mix(in srgb, var(--color-status-warning) 50%, transparent);
      background: color-mix(in srgb, var(--color-status-warning) 14%, var(--color-bg-elevated));
    }
  }

  .fx-sheet__footer {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: flex-end;
    gap: var(--spacing-xs);
  }
}

@include fx-respond-below($bp-mobile) {
  .n-card.n-modal.fx-sheet {
    width: 100% !important;
    max-width: 100% !important;
    height: var(--fx-sheet-vh, 100dvh);
    max-height: var(--fx-sheet-vh, 100dvh);
    min-height: 0;
    margin: 0;
    border-radius: 0;

    > .n-card-header {
      padding-inline: var(--spacing-md);
    }

    > .n-card__content {
      padding-inline: var(--spacing-md);
    }

    > .n-card__footer {
      padding-inline: var(--spacing-md);
    }

    .fx-sheet__badge {
      white-space: normal;
    }

    .fx-sheet__footer button {
      min-height: var(--layout-touch-target);
    }
  }
}
</style>
