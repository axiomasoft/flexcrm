<script setup lang="ts">
import { useRoute } from 'vue-router'
import { useSessionStore } from '~/stores/session.store'
import { provideWorkspaceChanges } from '~/composables/useWorkspaceChanges'
import { defineAsyncComponent } from 'vue'

const DocumentWorkspace = defineAsyncComponent(() => import('./DocumentWorkspace.vue'))

provideWorkspaceChanges()
const session = useSessionStore()
const route = useRoute('doc-id')
</script>
<template>
  <main class="standalone">
    <DocumentWorkspace
      :key="JSON.stringify([session.queryScope, route.params.id, route.query.revisionId, route.query.revision])"
      :id="String(route.params.id)"
      standalone
    />
  </main>
</template>
<style scoped>
.standalone {
  height: 100dvh;
  background: var(--color-bg-page);
}
</style>
