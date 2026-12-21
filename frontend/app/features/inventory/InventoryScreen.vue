<script setup lang="ts">
import { ref, onMounted } from 'vue'
const props = withDefaults(defineProps<{ storeId?: string; channelId?: string }>(), { storeId: '', channelId: '' })
const documents = ref<any[]>([]); const loading = ref(false); const error = ref('')
async function load() { loading.value=true; error.value=''; try { const r=await $fetch<{items:any[]}>('/api/v1/commerce/stock-documents',{query:{store_id:props.storeId,channel_id:props.channelId,limit:25}}); documents.value=r.items??[] } catch { error.value='Не удалось загрузить документы' } finally { loading.value=false } }
async function cancel(document:any) { await $fetch(`/api/v1/commerce/stock-documents/${document.id}/cancel`,{method:'POST',query:{store_id:props.storeId,channel_id:props.channelId},body:{expectedVersion:document.version}}); await load() }
async function post(document:any) { await $fetch(`/api/v1/commerce/stock-documents/${document.id}/post`,{method:'POST',query:{store_id:props.storeId,channel_id:props.channelId},headers:{'Idempotency-Key':crypto.randomUUID()},body:{expectedVersion:document.version}}); await load() }
onMounted(load)
</script>
<template><section aria-label="Склад"><header><h1>Склад</h1><button type="button" @click="load" :disabled="loading">Обновить</button></header><p v-if="error" role="alert">{{ error }}</p><p v-if="loading">Загрузка…</p><ul v-else><li v-for="document in documents" :key="document.id"><NuxtLink :to="`/sales/inventory?document=${document.id}`">{{ document.number }} · {{ document.kind }} · {{ document.state }}</NuxtLink><button v-if="document.state==='draft'" type="button" @click="post(document)">Провести</button><button v-if="document.state==='draft'" type="button" @click="cancel(document)">Отменить</button></li><li v-if="!documents.length">Документов нет</li></ul></section></template>
