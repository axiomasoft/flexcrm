<script setup lang="ts">
import { computed } from 'vue'
export type SiteBlock = { id: string; type: string; props: Record<string, unknown> }
const props = withDefaults(defineProps<{ modelValue: SiteBlock[]; readonly?: boolean }>(), { readonly: false })
const emit = defineEmits<{ 'update:modelValue': [SiteBlock[]] }>()
const allowed = ['hero', 'text', 'image', 'button', 'columns', 'spacer', 'form']
const blocks = computed(() => props.modelValue)
function add(type: string) { emit('update:modelValue', [...props.modelValue, { id: crypto.randomUUID(), type, props: {} }]) }
function remove(index: number) { emit('update:modelValue', props.modelValue.filter((_, i) => i !== index)) }
function move(index: number, direction: -1 | 1) { const next = [...props.modelValue]; const target = index + direction; if (target < 0 || target >= next.length) return; [next[index], next[target]] = [next[target]!, next[index]!]; emit('update:modelValue', next) }
</script>
<template>
  <section class="block-editor" aria-label="Редактор блоков">
    <div class="block-toolbar"><button v-for="type in allowed" :key="type" :disabled="readonly" type="button" @click="add(type)">Добавить {{ type }}</button></div>
    <ol><li v-for="(block, index) in blocks" :key="block.id"><strong>{{ block.type }}</strong><button type="button" :disabled="readonly || index === 0" @click="move(index, -1)">↑</button><button type="button" :disabled="readonly || index === blocks.length - 1" @click="move(index, 1)">↓</button><button type="button" :disabled="readonly" @click="remove(index)">Удалить</button></li></ol>
  </section>
</template>
