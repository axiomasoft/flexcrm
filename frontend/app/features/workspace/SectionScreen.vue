<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { FxSpin } from '~/components/ui/controls'
import { useWorkspaceExtensions } from '~/composables/useWorkspaceExtensions'
import { useShellStore } from '~/stores/shell.store'
import SectionOverviewView, {
  findExactNavInfo,
  normalizeSectionPath,
  resolveSectionAlias,
} from './SectionOverviewView.vue'

const { EmbeddedRail } = useWorkspaceExtensions()
const shell = useShellStore()
const route = useRoute()
const router = useRouter()

const lastReplacedKey = ref<string | null>(null)

const aliasTarget = computed(() =>
  resolveSectionAlias(route.path, route.query, route.hash),
)

const isEmbeddedRail = computed(() => {
  if (aliasTarget.value) return false
  const exact = findExactNavInfo(shell.sidebarEntries, route.path)
  return Boolean(exact && exact.section.surface_mode === 'embedded_rail')
})

watch(
  () => route.fullPath,
  (next, prev) => {
    if (prev !== undefined && next !== prev && shell.mobileDrawerOpen) {
      shell.setMobileDrawer(false)
    }

    const target = aliasTarget.value
    if (!target) {
      lastReplacedKey.value = null
      return
    }

    const currentNormalized = normalizeSectionPath(route.path)
    if (target.path === currentNormalized) {
      lastReplacedKey.value = null
      return
    }

    const key = `${target.path}?${JSON.stringify(target.query)}${target.hash ?? ''}`
    if (lastReplacedKey.value === key) return
    lastReplacedKey.value = key

    if (shell.mobileDrawerOpen) {
      shell.setMobileDrawer(false)
    }
    void router.replace(target)
  },
  { immediate: true },
)
</script>

<template>
  <div v-if="aliasTarget" class="fx-section-redirect" role="status" data-section-redirecting>
    <FxSpin size="medium" />
    <span>Переходим в раздел…</span>
  </div>
  <EmbeddedRail v-else-if="isEmbeddedRail" />
  <SectionOverviewView v-else />
</template>

<style scoped lang="scss">
.fx-section-redirect {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: var(--spacing-sm);
  min-height: 240px;
  color: var(--color-text-muted);
  font-size: var(--text-sm);
}
</style>
