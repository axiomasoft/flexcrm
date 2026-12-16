<script setup lang="ts">
import FxButton from '~/components/ui/FxButton.vue'
import { computed, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useMagicKeys } from '@vueuse/core'
import { FxTextField, FxModal, FxEmpty } from '~/components/ui/controls'
import FxIcon from '~/components/ui/FxIcon.vue'
import { flattenSidebarItems } from '~/core/navigation/navTree'
import { useShellStore } from '~/stores/shell.store'

interface SearchHit {
  readonly key: string
  readonly title: string
  readonly category: string
  readonly route: string
  readonly icon: string
}

const router = useRouter()
const shell = useShellStore()

const query = ref('')

const keys = useMagicKeys()
const cmdK = keys['Meta+K']
const ctrlK = keys['Ctrl+K']

watch([cmdK, ctrlK], ([a, b]) => {
  if (a || b) {
    shell.setGlobalSearchOpen(true)
  }
})

const allHits = computed<SearchHit[]>(() => {
  const hits: SearchHit[] = []
  const items = flattenSidebarItems(shell.sidebarEntries)
  for (const item of items) {
    if (item.route) {
      hits.push({
        key: `sec:${item.id}`,
        title: item.title,
        category: 'Раздел',
        route: item.route,
        icon: item.icon ?? 'dot',
      })
    }
    for (const top of item.top_menu ?? []) {
      hits.push({
        key: `top:${item.id}:${top.id}`,
        title: `${item.title} → ${top.title}`,
        category: 'Страница раздела',
        route: top.route,
        icon: top.icon ?? item.icon ?? 'dot',
      })
    }
    for (const tab of item.workspace_rail?.tabs ?? []) {
      hits.push({
        key: `rail:${item.id}:${tab.id}`,
        title: `${item.title} → ${tab.title}`,
        category: 'Вкладка',
        route: tab.route,
        icon: tab.icon,
      })
    }
  }
  return hits
})

const filteredHits = computed(() => {
  const q = query.value.trim().toLowerCase()
  if (!q) return allHits.value.slice(0, 10)
  return allHits.value
    .filter((h) => h.title.toLowerCase().includes(q) || h.category.toLowerCase().includes(q))
    .slice(0, 12)
})

async function openHit(hit: SearchHit): Promise<void> {
  shell.setGlobalSearchOpen(false)
  query.value = ''
  await router.push(hit.route)
}

function handleEnter(): void {
  const first = filteredHits.value[0]
  if (first) void openHit(first)
}
</script>

<template>
  <FxModal
    :show="shell.globalSearchOpen"
    preset="card"
    class="fx-search-modal"
    style="width: 560px; max-width: calc(100vw - 32px)"
    :bordered="false"
    @update:show="shell.setGlobalSearchOpen($event)"
  >
    <template #header>Глобальный поиск</template>
    <div class="fx-search">
      <FxTextField
        v-model:value="query"
        autofocus
        clearable
        size="large"
        placeholder="Поиск разделов, вкладок и команд…"
        @keydown.enter="handleEnter"
      >
        <template #prefix>
          <FxIcon name="search" :size="16" />
        </template>
      </FxTextField>

      <div class="fx-search__list">
        <FxButton
          text
          v-for="hit in filteredHits"
          :key="hit.key"
          class="fx-search__row"
          @click="openHit(hit)"
        >
          <FxIcon :name="hit.icon" :size="16" class="fx-search__icon" />
          <span class="fx-search__title">{{ hit.title }}</span>
          <span class="fx-search__cat">{{ hit.category }}</span>
        </FxButton>

        <FxEmpty
          v-if="filteredHits.length === 0"
          :description="`Ничего не найдено по запросу «${query}»`"
        />
      </div>
    </div>
  </FxModal>
</template>

<style scoped lang="scss">
.fx-search {
  display: flex;
  flex-direction: column;
  gap: 12px;

  &__list {
    display: flex;
    flex-direction: column;
    gap: 2px;
    max-height: 340px;
    overflow-y: auto;
    @include fx-scrollbar;
  }

  &__row {
    @include fx-focus-ring;
    @include fx-interactive-item;
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 8px 10px;
    border: 0;
    border-radius: var(--radius-md);
    background: transparent;
    color: var(--color-text);
    cursor: pointer;
    text-align: left;

    &:hover {
      background: var(--color-shell-sidebar-hover);
    }
  }

  &__icon {
    color: var(--color-action-primary);
  }

  &__title {
    @include fx-truncate;
    flex: 1;
    font-size: var(--text-base);
    font-weight: 500;
  }

  &__cat {
    font-size: var(--text-xs);
    color: var(--color-text-muted);
  }

  &__empty {
    padding: 24px 12px;
    text-align: center;
    color: var(--color-text-muted);
    font-size: var(--text-sm);
  }
}
</style>
