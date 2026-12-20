<script setup lang="ts">
defineProps<{ document: Record<string, any> }>()
</script>
<template><article aria-label="Складской документ"><h2>{{ document.number }}</h2><p>{{ document.kind }} · {{ document.state }} · версия {{ document.version }}</p><ol><li v-for="line in document.lines ?? []" :key="line.id">{{ line.item_id }} · {{ line.quantity_units }} {{ line.unit }}</li></ol></article></template>
