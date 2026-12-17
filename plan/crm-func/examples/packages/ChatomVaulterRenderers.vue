<script setup lang="ts">
import { registerNodeRenderer } from '@axiomasoft/chatom/vue'
import type { Component } from 'vue'

const props = defineProps<{
  attachmentInput: Component
  attachmentFiles: Component
}>()

registerNodeRenderer('chatom.attachments.input', props.attachmentInput, { replace: true })
registerNodeRenderer('chatom.attachments.files', props.attachmentFiles, { replace: true })
</script>

<template>
  <slot />
</template>
