<script setup lang="ts">
import { computed, defineAsyncComponent } from 'vue'
import { useRoute } from 'vue-router'
import { FxEmpty } from '~/components/ui/controls'
import { useSessionStore } from '~/stores/session.store'
import { provideWorkspaceChanges } from '~/composables/useWorkspaceChanges'

const DocumentWorkspace = defineAsyncComponent(() => import('./DocumentWorkspace.vue'))

provideWorkspaceChanges()
const session = useSessionStore()
const route = useRoute()
const available = computed(() => !!session.activeCompanyId && !!session.activeRoleId)
const documentId = computed(() => 'id' in route.params && typeof route.params.id === 'string' ? route.params.id : '')
const workspaceKey = computed(() =>
  JSON.stringify([session.queryScope, documentId.value, route.query.revisionId, route.query.revision]),
)
</script>
<template>
  <main class="standalone">
    <DocumentWorkspace
      v-if="available"
      :key="workspaceKey"
      :id="documentId"
      standalone
    />
    <FxEmpty v-else description="Выберите компанию и роль" />
  </main>
</template>
<style scoped>
.standalone {
  height: 100dvh;
  min-width: 0;
  background: var(--color-bg-page);
}
</style>
