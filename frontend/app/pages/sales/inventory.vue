<script setup lang="ts">
import InventoryScreen from '~/features/inventory/InventoryScreen.vue'
const route = useRoute()
</script>
<template><InventoryScreen :store-id="String(route.query.store_id ?? '')" :channel-id="String(route.query.channel_id ?? '')" /></template>
