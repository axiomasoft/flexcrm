<script setup lang="ts">
import { computed } from 'vue'
import FxButton from './FxButton.vue'

const props = withDefaults(
  defineProps<{
    total?: number
    size?: number
    loading?: boolean
    showTotal?: boolean
  }>(),
  {
    total: undefined,
    size: undefined,
    loading: false,
    showTotal: false,
  },
)

const page = defineModel<number>({ required: true })
const pages = computed(() => Math.max(1, Math.ceil((props.total ?? 0) / (props.size || 1))))
const outOfRange = computed(() => page.value > pages.value)

function prev() {
  if (props.loading || page.value <= 1) return
  page.value = Math.max(1, Math.min(page.value - 1, pages.value))
}

function next() {
  if (props.loading || page.value >= pages.value) return
  page.value = Math.min(pages.value, page.value + 1)
}
</script>

<template>
  <nav v-if="size && (pages > 1 || page > 1)" aria-label="Страницы" class="row fx-pager">
    <FxButton size="small" :disabled="loading || page <= 1" @click="prev">Назад</FxButton>
    <span class="fx-pager__status" aria-live="polite">
      {{ outOfRange ? 'Страница пуста' : page + ' из ' + pages }}
      <span v-if="showTotal && typeof total === 'number'" class="fx-pager__total">· {{ total }}</span>
    </span>
    <FxButton size="small" :disabled="loading || page >= pages" @click="next">Далее</FxButton>
  </nav>
</template>

<style scoped>
.fx-pager {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--spacing-xs);
  min-width: 0;
}
.fx-pager__status {
  color: var(--color-text-muted);
  font-size: var(--text-sm);
  white-space: nowrap;
}
.fx-pager__total {
  margin-inline-start: var(--spacing-2xs);
}
@media (max-width: 767px), (pointer: coarse) {
  .fx-pager :deep(button) {
    min-height: var(--layout-touch-target);
    min-width: var(--layout-touch-target);
  }
}
</style>
