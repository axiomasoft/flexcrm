<script setup lang="ts">
import { computed } from 'vue'
import { SiteStudio } from '~/features/sites'

definePageMeta({ layout: 'default' })

const route = useRoute()
const siteId = computed(() => (typeof route.query.siteId === 'string' ? route.query.siteId.trim() : ''))
const pageId = computed(() => (typeof route.query.pageId === 'string' ? route.query.pageId.trim() : ''))
</script>
<template>
  <SiteStudio :site-id="siteId" :page-id="pageId" />
</template>
