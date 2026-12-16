<script setup lang="ts">
import { NInput } from 'naive-ui'

const modelValue = defineModel<string>({ default: '' })

withDefaults(
  defineProps<{
    type?: 'text' | 'password' | 'textarea'
    placeholder?: string
    size?: 'small' | 'medium' | 'large'
    disabled?: boolean
    clearable?: boolean
    showPasswordOn?: 'click' | 'mousedown'
    autocomplete?: string
    inputId?: string
  }>(),
  {
    type: 'text',
    placeholder: '',
    size: 'medium',
    disabled: false,
    clearable: false,
    showPasswordOn: undefined,
    autocomplete: undefined,
    inputId: undefined,
  },
)
</script>

<template>
  <NInput
    v-model:value="modelValue"
    :type="type"
    :placeholder="placeholder"
    :size="size"
    :disabled="disabled"
    :clearable="clearable"
    :show-password-on="showPasswordOn"
    :input-props="{
      ...(autocomplete ? { autocomplete } : {}),
      ...(inputId ? { id: inputId } : {}),
    }"
  >
    <template v-if="$slots.prefix" #prefix>
      <slot name="prefix" />
    </template>
    <template v-if="$slots.suffix" #suffix>
      <slot name="suffix" />
    </template>
  </NInput>
</template>
