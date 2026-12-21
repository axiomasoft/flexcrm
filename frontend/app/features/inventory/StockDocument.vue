<script setup lang="ts">
defineProps<{ document: Record<string, any> }>()
const emit = defineEmits<{ (e: 'reverse', document: Record<string, any>): void }>()
</script>
<template>
  <article aria-label="Складской документ">
    <h2>{{ document.number }}</h2>
    <p>{{ document.kind }} · {{ document.state }} · версия {{ document.version }}</p>
    <p v-if="document.reversal_reason">Причина: {{ document.reversal_reason }}</p>
    <ol>
      <li v-for="line in document.lines ?? []" :key="line.id">
        {{ line.item_id }} · {{ line.quantity_units }} {{ line.unit }}
        <span v-if="line.expected_on_hand !== null && line.expected_on_hand !== undefined">
          (учёт: {{ line.expected_on_hand }}, дельта: {{ Number(line.quantity_units) - Number(line.expected_on_hand) }})
        </span>
      </li>
    </ol>
    <button v-if="document.state === 'posted'" type="button" @click="emit('reverse', document)">Отменить проведение</button>
  </article>
</template>
