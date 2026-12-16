<script setup lang="ts">
import { computed } from 'vue'
import FxButton from './FxButton.vue'
const props = defineProps<{ total?: number; size?: number }>()
const page = defineModel<number>({ required: true })
const pages = computed(() => Math.max(1, Math.ceil((props.total ?? 0) / (props.size || 1))))
</script>

<template>
  <nav v-if="size && (pages > 1 || page > 1)" aria-label="Страницы" class="row">
    <FxButton size="small" :disabled="page === 1" @click="page = Math.min(page - 1, pages)"
      >Назад</FxButton
    >
    <span aria-live="polite">{{ page <= pages ? page + ' из ' + pages : 'Страница пуста' }}</span>
    <FxButton size="small" :disabled="page >= pages" @click="page++">Далее</FxButton>
  </nav>
</template>
