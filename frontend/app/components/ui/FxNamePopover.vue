<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import { NButton, NInput, NPopover, type InputInst } from 'naive-ui'
import { isAppearanceTarget } from './controls'

const props = withDefaults(defineProps<{
  show: boolean
  label: string
  inputId?: string
  initial?: string
  placeholder?: string
  submitLabel?: string
  limit?: number
  busy: boolean
  error?: string
  placement?: 'bottom' | 'bottom-start' | 'bottom-end'
}>(), { initial: '', limit: 180, submitLabel: 'Создать', placement: 'bottom' })

const emit = defineEmits<{ close: []; submit: [name: string] }>()
const errorId = useId()
const anchor = ref<HTMLElement>()
const form = ref<HTMLFormElement>()
const input = ref<InputInst>()
const offset = ref(0)
const draft = ref('')
const name = computed(() => draft.value.trim())
const valid = computed(() => !!name.value && name.value !== props.initial.trim())

watch(() => [props.show, props.inputId, props.label] as const, ([show, inputId, label], prev) => {
  if (!show) {
    if (form.value?.contains(document.activeElement)) focusTrigger()
    draft.value = ''
    return
  }
  if (!prev || !prev[0] || prev[1] !== inputId || prev[2] !== label) {
    draft.value = props.initial
  }
}, { immediate: true })

watch(() => props.initial, (next, prev) => {
  // Keep user's typed input on background refreshes of the same object,
  // but update when the popover was untouched (e.g. switched object cleanly).
  if (props.show && draft.value === prev) draft.value = next
})

function focusTrigger() {
  anchor.value
    ?.querySelector<HTMLElement>('button, a[href], [tabindex]:not([tabindex="-1"])')
    ?.focus({ preventScroll: true })
}
function close(event?: MouseEvent) {
  if (!props.show || props.busy || (event && anchor.value?.contains(event.target as Node))) return
  if (event && isAppearanceTarget(event.target)) return
  if (!event) focusTrigger()
  emit('close')
}
function submit() {
  if (props.show && valid.value && !props.busy) emit('submit', name.value)
}
// Flipping alignment alone cannot fit a wide form around a central trigger on mobile.
function fitViewport() {
  if (!form.value) return
  const rect = form.value.getBoundingClientRect()
  const left = rect.left - offset.value
  const viewportWidth = window.visualViewport?.width ?? document.documentElement.clientWidth
  const max = viewportWidth - rect.width - 8
  offset.value = Math.max(8, Math.min(left, max)) - left
}

watch(input, async (field, _, onCleanup) => {
  if (!field) return
  await nextTick()
  if (!props.show || input.value !== field) return
  const resize = () => requestAnimationFrame(fitViewport)
  window.addEventListener('resize', resize)
  window.visualViewport?.addEventListener('resize', resize)
  window.visualViewport?.addEventListener('scroll', resize)
  onCleanup(() => {
    window.removeEventListener('resize', resize)
    window.visualViewport?.removeEventListener('resize', resize)
    window.visualViewport?.removeEventListener('scroll', resize)
    offset.value = 0
  })
  fitViewport()
  field.focus()
  if (props.initial) field.select()
}, { flush: 'post' })
</script>

<template>
  <NPopover trigger="manual" :show="show" :placement="placement" :animated="false"
    :style="{ translate: offset + 'px' }" :arrow-wrapper-style="{ translate: -offset + 'px' }"
    :arrow-point-to-center="true" @clickoutside="close"
    :theme-overrides="{
      padding: '0', color: 'var(--color-bg-elevated)', textColor: 'var(--color-text)',
      borderRadius: 'var(--radius-lg)', boxShadow: 'var(--shadow-lg)',
    }">
    <template #trigger>
      <span ref="anchor" class="name-anchor"><slot /></span>
    </template>
    <form ref="form" class="name-form" role="dialog" :aria-label="label"
      @submit.prevent="submit" @keydown.esc.stop.prevent="close()">
      <strong>{{ label }}</strong>
      <NInput
        ref="input"
        v-model:value="draft"
        :status="error ? 'error' : undefined"
        :input-props="{
          id: inputId,
          'aria-label': label,
          'aria-invalid': error ? 'true' : undefined,
          'aria-describedby': error ? errorId : undefined,
        }"
        :maxlength="limit"
        :placeholder="placeholder"
        :readonly="busy"
      />
      <span v-if="error" :id="errorId" class="name-error" role="alert">{{ error }}</span>
      <div class="name-actions">
        <NButton quaternary :disabled="busy" @click="close()">Отмена</NButton>
        <NButton type="primary" attr-type="submit" :loading="busy" :disabled="!valid">{{ submitLabel }}</NButton>
      </div>
    </form>
  </NPopover>
</template>

<style scoped>
.name-anchor { display: inline-flex; }
.name-form {
  box-sizing: border-box;
  width: min(328px, calc(100vw - 24px));
  display: grid;
  gap: var(--spacing-sm);
  padding: var(--spacing-md);
  font-size: 14px;
}
.name-actions { display: flex; justify-content: flex-end; gap: var(--spacing-xs); }
.name-error { color: var(--color-status-error); overflow-wrap: anywhere; }
@media (pointer: coarse) {
  .name-form { --layout-control-medium: var(--layout-touch-target); }
}
</style>
