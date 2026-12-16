<script setup lang="ts">
import { computed } from 'vue'
import { useWorkspaceExtensions } from '~/composables/useWorkspaceExtensions'
import SectionOverviewView from './SectionOverviewView.vue'
import { useShellStore } from '~/stores/shell.store'

const { EmbeddedRail } = useWorkspaceExtensions()
const shell = useShellStore()
const isEmbeddedRail = computed(() => shell.activeMatch?.section.surface_mode === 'embedded_rail')
</script>

<template>
  <EmbeddedRail v-if="isEmbeddedRail" />
  <SectionOverviewView v-else />
</template>
