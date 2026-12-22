<script setup lang="ts">
import { nextTick, ref, watch } from 'vue'
import FxButton from '~/components/ui/FxButton.vue'
import { FxPopover, isAppearanceTarget } from '~/components/ui/controls'

const props = withDefaults(defineProps<{
  show: boolean
  title: string
  description?: string
  confirmLabel?: string
  cancelLabel?: string
  confirmType?: 'primary' | 'error' | 'warning' | 'default'
  busy?: boolean
  placement?: 'top' | 'top-start' | 'top-end' | 'bottom' | 'bottom-start' | 'bottom-end'
}>(), {
  description: '',
  confirmLabel: 'Подтвердить',
  cancelLabel: 'Отмена',
  confirmType: 'primary',
  busy: false,
  placement: 'top-end',
})

const emit = defineEmits<{ close: []; confirm: [] }>()
const anchor = ref<HTMLElement>()
const body = ref<HTMLElement>()
const cancelBtn = ref<{ $el?: HTMLElement }>()
const confirmBtn = ref<{ $el?: HTMLElement }>()

function focusTrigger() {
  anchor.value
    ?.querySelector<HTMLElement>('button, a[href], [tabindex]:not([tabindex="-1"])')
    ?.focus({ preventScroll: true })
}

function close(event?: MouseEvent) {
  if (!props.show || props.busy) return
  if (event && anchor.value?.contains(event.target as Node)) return
  if (event && isAppearanceTarget(event.target)) return
  if (!event) focusTrigger()
  emit('close')
}

function confirm() {
  if (!props.show || props.busy) return
  emit('confirm')
}

watch(() => props.show, async (visible) => {
  if (!visible) {
    if (body.value?.contains(document.activeElement)) focusTrigger()
    return
  }
  await nextTick()
  if (!props.show) return
  const target = props.confirmType === 'error' ? cancelBtn.value?.$el : confirmBtn.value?.$el
  target?.focus({ preventScroll: true })
}, { flush: 'post' })
</script>

<template>
  <FxPopover
    trigger="manual"
    :show="show"
    :placement="placement"
    :animated="false"
    @clickoutside="close"
    :theme-overrides="{
      padding: '0',
      color: 'var(--color-bg-elevated)',
      textColor: 'var(--color-text)',
      borderRadius: 'var(--radius-lg)',
      boxShadow: 'var(--shadow-lg)',
    }"
  >
    <template #trigger>
      <span ref="anchor" class="confirm-anchor"><slot /></span>
    </template>
    <div
      ref="body"
      class="confirm-dialog"
      role="dialog"
      :aria-label="title"
      @keydown.esc.stop.prevent="close()"
    >
      <strong class="confirm-dialog__title">{{ title }}</strong>
      <p v-if="description" class="confirm-dialog__description">{{ description }}</p>
      <div class="confirm-dialog__actions">
        <FxButton ref="cancelBtn" size="small" quaternary :disabled="busy" @click="close()">
          {{ cancelLabel }}
        </FxButton>
        <FxButton ref="confirmBtn" size="small" :type="confirmType" :loading="busy" :disabled="busy" @click="confirm">
          {{ confirmLabel }}
        </FxButton>
      </div>
    </div>
  </FxPopover>
</template>

<style scoped>
.confirm-anchor {
  display: inline-flex;
  max-width: 100%;
}
.confirm-dialog {
  box-sizing: border-box;
  width: min(300px, calc(100vw - 24px));
  display: grid;
  gap: var(--spacing-xs);
  padding: var(--spacing-md);
  font-size: 13px;
  overflow-wrap: anywhere;
}
.confirm-dialog__title {
  font-size: 14px;
  line-height: 1.35;
}
.confirm-dialog__description {
  margin: 0;
  color: var(--color-text-muted);
  line-height: 1.4;
}
.confirm-dialog__actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: var(--spacing-xs);
  margin-top: var(--spacing-2xs);
}
@media (max-width: 767px), (pointer: coarse) {
  .confirm-dialog__actions :deep(button) {
    min-height: var(--layout-touch-target);
    padding-inline: var(--spacing-md);
  }
}
</style>
