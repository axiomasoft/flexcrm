<script setup lang="ts">
import type { NodeId, VaulterClient } from '@vaulter/vue'
import { useCollaboration } from '@vaulter/vue-collaboration'
import { onMounted, onScopeDispose } from 'vue'

const props = defineProps<{ nodeId: NodeId; client: VaulterClient }>()

const { doc, status, readOnly, error, connect, dispose } = useCollaboration(props.nodeId, {
  client: props.client,
  supportedSchemaVersion: 1,
})

onMounted(() => {
  // The composable exposes session failures through its error ref.
  void connect().catch(() => undefined)
})
onScopeDispose(dispose)
</script>

<template>
  <slot :doc="doc" :readonly="readOnly" :status="status" :error="error" />
</template>
