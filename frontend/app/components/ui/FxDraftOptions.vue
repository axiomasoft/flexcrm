<script setup lang="ts">
import { NCheckbox } from 'naive-ui'
import FxButton from './FxButton.vue'
defineProps<{ shared: boolean; conflict: boolean; failed: boolean }>()
defineEmits<{ toggle: [enabled: boolean]; reconcile: [useOther: boolean] }>()
</script>
<template>
  <div class="draft-options">
    <span v-if="failed" role="alert"
      >Не удалось сохранить черновик. Скопируйте текст перед выходом.</span
    >
    <template v-else-if="conflict">
      <span role="alert">Черновик изменён в другой вкладке.</span>
      <FxButton size="small" @click="$emit('reconcile', false)">Оставить мой</FxButton>
      <FxButton size="small" @click="$emit('reconcile', true)">Загрузить другой</FxButton>
    </template>
    <NCheckbox v-else :checked="shared" @update:checked="$emit('toggle', $event)">
      Хранить черновик на устройстве до 24 ч и синхронизировать вкладки
    </NCheckbox>
  </div>
</template>
<style scoped>
.draft-options {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  padding: 4px 12px;
}
</style>
