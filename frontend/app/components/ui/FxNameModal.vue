<script setup lang="ts">
import { ref } from 'vue'
import { NAlert, NButton, NFlex, NForm, NFormItem, NInput, NText } from 'naive-ui'
import FxSheet from './FxSheet.vue'
const props = defineProps<{
  show: boolean
  title: string
  label: string
  placeholder: string
  limit: number
  busy: boolean
  error?: string
}>()
const emit = defineEmits<{ close: []; submit: [name: string]; afterLeave: [] }>()
const name = ref('')
function close() {
  if (!name.value.trim() || window.confirm('Закрыть форму без сохранения названия?')) emit('close')
}
function afterLeave() {
  name.value = ''
  emit('afterLeave')
}
function submit() {
  if (props.show && !props.busy && name.value.trim()) emit('submit', name.value.trim())
}
</script>
<template>
  <FxSheet
    :show="show"
    :title="title"
    :busy="busy"
    @close="close"
    @after-leave="afterLeave"
  >
    <NForm @submit.prevent="submit" :disabled="busy">
      <NFormItem :label="label" required>
        <NInput
          v-model:value="name"
          :input-props="{ 'aria-label': label }"
          :placeholder="placeholder"
          :maxlength="limit"
          show-count
          autofocus
          clearable
        />
      </NFormItem>
      <NFlex vertical :size="18">
        <NText v-if="$slots.default" depth="3"><slot /></NText>
        <NAlert type="error" v-if="error" role="alert">{{ error }}</NAlert>
        <NFlex justify="end">
          <NButton :disabled="busy" @click="close">Отмена</NButton>
          <NButton type="primary" attr-type="submit" :loading="busy" :disabled="!name.trim()"
            >Создать</NButton
          >
        </NFlex>
      </NFlex>
    </NForm>
  </FxSheet>
</template>
