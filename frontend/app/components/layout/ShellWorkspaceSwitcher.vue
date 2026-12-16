<script setup lang="ts">
import FxButton from '~/components/ui/FxButton.vue'
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { FxDropdown, type DropdownOption, useMessage } from '~/components/ui/controls'
import FxIcon from '~/components/ui/FxIcon.vue'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

withDefaults(
  defineProps<{
    collapsed?: boolean
  }>(),
  {
    collapsed: false,
  },
)

const router = useRouter()
const route = useRoute()
const message = useMessage()
const session = useSessionStore()
const shell = useShellStore()

const currentTenantName = computed(
  () =>
    shell.bootstrap?.tenant.display_name ?? session.activeAccount?.display_name ?? 'Пространство',
)
const context = computed(() => shell.bootstrap?.context)
const subtitle = computed(() =>
  context.value && context.value.companies.length > 1
    ? context.value.company_name
    : (shell.bootstrap?.tenant.subdomain_host ?? ''),
)
const options = computed<DropdownOption[]>(() => {
  const companies = context.value?.companies ?? []
  const groups: DropdownOption[] = []
  if (companies.length > 1) {
    groups.push({
      type: 'group',
      label: 'Компании',
      key: 'companies',
      children: companies.map((company) => ({
        label: company.name,
        key: 'company/' + company.company_id,
        disabled: company.company_id === context.value?.company_id,
      })),
    })
  }
  if (session.accounts.length > 1 || !groups.length) {
    groups.push({
      type: 'group',
      label: 'Рабочие пространства',
      key: 'accounts',
      children: session.accounts.map((account) => ({
        label: account.display_name,
        key: 'account/' + account.account_id,
        disabled: account.account_id === session.activeAccountId,
      })),
    })
  }
  return groups
})

async function handleSelect(key: string | number) {
  if (typeof key !== 'string') return
  const [kind, id] = key.split('/')
  if (!id) return
  try {
    await router.push({
      path: route.path === '/drive/files' ? route.path : shell.defaultRoute,
      query:
        kind === 'company'
          ? { workspace: session.activeAccountId, company: id }
          : { workspace: id },
    })
  } catch (err) {
    message.error(err instanceof Error ? err.message : 'Не удалось переключить пространство')
  }
}
</script>

<template>
  <FxDropdown trigger="click" placement="bottom-start" :options="options" @select="handleSelect">
    <FxButton
      text
      class="fx-ws-switcher"
      :class="{ '--collapsed': collapsed }"
      :title="`${currentTenantName} (${subtitle})`"
    >
      <span class="fx-ws-switcher__badge">
        <FxIcon name="building" :size="15" />
      </span>
      <span v-if="!collapsed" class="fx-ws-switcher__meta">
        <span class="fx-ws-switcher__name">{{ currentTenantName }}</span>
        <span v-if="subtitle" class="fx-ws-switcher__host">{{ subtitle }}</span>
      </span>
      <FxIcon v-if="!collapsed" name="chevron-down" :size="14" class="fx-ws-switcher__arrow" />
    </FxButton>
  </FxDropdown>
</template>

<style scoped lang="scss">
.fx-ws-switcher {
  @include fx-focus-ring;
  @include fx-interactive-item;
  display: flex;
  align-items: center;
  gap: 8px;
  width: 100%;
  padding: 6px 8px;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-elevated);
  color: var(--color-text);
  cursor: pointer;
  text-align: left;

  &:hover {
    border-color: var(--color-border-strong);
    background: var(--color-bg-subtle);
  }

  &__badge {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 26px;
    height: 26px;
    border-radius: var(--radius-sm);
    background: var(--color-shell-sidebar-active);
    color: var(--color-action-primary);
    flex-shrink: 0;
  }

  &__meta {
    display: flex;
    flex-direction: column;
    min-width: 0;
    flex: 1;
  }

  &__name {
    @include fx-truncate;
    font-size: var(--text-sm);
    font-weight: 600;
    line-height: 1.25;
  }

  &__host {
    @include fx-truncate;
    font-size: 11px;
    color: var(--color-text-muted);
    line-height: 1.2;
  }

  &__arrow {
    color: var(--color-text-muted);
    flex-shrink: 0;
  }

  &.--collapsed {
    justify-content: center;
    padding: 6px;
  }
}
</style>
