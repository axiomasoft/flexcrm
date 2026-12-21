<script setup lang="ts">
import { ref } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxSurface from '~/components/ui/FxSurface.vue'
import { FxFlex, FxInput, FxText } from '~/components/ui/controls'
import { newSalesIdempotencyKey } from './ClientPicker.vue'
import type { DealStageSummary } from './DealPanel.vue'

const props = defineProps<{
  stages: DealStageSummary[]
  canManagePipeline: boolean
  busy?: boolean
  error?: string | null
}>()

const emit = defineEmits<{
  close: []
  updateStage: [payload: { stageId: string; name: string; sortOrder: number; ifMatch?: string; idempotencyKey: string }]
}>()

const drafts = ref<Record<string, { name: string; sortOrder: string }>>({})

function draftFor(stage: DealStageSummary) {
  if (!drafts.value[stage.id]) {
    drafts.value[stage.id] = {
      name: stage.name,
      sortOrder: String(stage.sort_order),
    }
  }
  return drafts.value[stage.id]!
}

function saveStage(stage: DealStageSummary) {
  if (!props.canManagePipeline || props.busy) return
  const draft = draftFor(stage)
  const parsedOrder = Number.parseInt(draft.sortOrder, 10)
  emit('updateStage', {
    stageId: stage.id,
    name: draft.name.trim() || stage.name,
    sortOrder: Number.isNaN(parsedOrder) ? stage.sort_order : parsedOrder,
    idempotencyKey: newSalesIdempotencyKey('stage-patch'),
  })
}
</script>

<template>
  <FxSurface class="pipeline-settings" data-testid="pipeline-settings" padding="lg">
    <FxFlex justify="space-between" align="center">
      <FxText as="h2" size="lg" weight="semibold">Настройка стадий воронки</FxText>
      <FxButton size="sm" variant="ghost" @click="emit('close')">Закрыть</FxButton>
    </FxFlex>

    <FxAlert
      v-if="!canManagePipeline"
      type="warning"
      title="Недостаточно прав для настройки воронки (требуется crm.pipeline.manage)."
    />
    <FxAlert v-else-if="error" type="error" :title="error" />

    <div v-if="canManagePipeline" class="stage-rows">
      <div v-for="stage in stages" :key="stage.id" class="stage-row" :data-stage-edit="stage.id">
        <FxInput v-model:value="draftFor(stage).name" placeholder="Название стадии" />
        <FxInput v-model:value="draftFor(stage).sortOrder" placeholder="Порядок" />
        <FxButton size="sm" :disabled="busy" @click="saveStage(stage)">Сохранить</FxButton>
      </div>
    </div>
  </FxSurface>
</template>

<style scoped>
.pipeline-settings {
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.stage-rows {
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.stage-row {
  display: flex;
  gap: 8px;
  align-items: center;
}
</style>
