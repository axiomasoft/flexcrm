<script setup lang="ts">
import { clearError } from '#app'
import { NResult, NCard } from 'naive-ui'
import FxButton from '~/components/ui/FxButton.vue'

defineProps<{
  error: {
    statusCode?: number
    message?: string
  }
}>()

function handleReset(): void {
  void clearError({ redirect: '/' })
}
</script>

<template>
  <div class="fx-error-page">
    <NCard style="max-width: 460px">
      <NResult
        :status="error.statusCode === 404 ? '404' : error.statusCode === 403 ? '403' : '500'"
        title="Страница недоступна"
        :description="error.message || 'Произошла непредвиденная ошибка.'"
      >
        <template #footer
          ><FxButton type="primary" @click="handleReset">Вернуться в FlexCRM</FxButton></template
        >
      </NResult>
    </NCard>
  </div>
</template>

<style scoped lang="scss">
.fx-error-page {
  min-height: 100dvh;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
  background: var(--color-bg-page);
}
</style>
