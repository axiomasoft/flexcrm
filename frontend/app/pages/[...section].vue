<script setup lang="ts">
import { computed } from 'vue'
import EmbeddedRailWorkspace from '~/features/workspace/EmbeddedRailWorkspace.vue'
import SectionOverviewView from '~/features/workspace/SectionOverviewView.vue'
import { useShellStore } from '~/stores/shell.store'

const shell = useShellStore()
const isEmbeddedRail = computed(
  () => shell.activeMatch?.section.surface_mode === 'embedded_rail',
)
</script>

<template>
  <EmbeddedRailWorkspace v-if="isEmbeddedRail" />
  <SectionOverviewView v-else />
</template>
