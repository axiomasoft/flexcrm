<script setup lang="ts">
import FxButton from '~/components/ui/FxButton.vue'
import { computed, h, inject, ref, watch } from 'vue'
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
const navigateDrawer = inject<(target: string) => Promise<void>>('flexcrm:drawer-navigate')
const route = useRoute()
const message = useMessage()
const session = useSessionStore()
const shell = useShellStore()

const open = ref(false)
const switching = ref(false)

watch(
  () => session.queryScope,
  () => {
    open.value = false
  },
  { flush: 'sync' },
)

const scopedBootstrap = computed(() => {
  const boot = shell.bootstrap
  if (!boot) return null
  if (
    boot.tenant.account_id !== session.activeAccountId ||
    boot.context.company_id !== session.activeCompanyId ||
    boot.context.active_role_id !== session.activeRoleId ||
    boot.context.role_epoch !== session.sessionEpoch
  ) {
    return null
  }
  return boot
})

const currentTenantName = computed(
  () =>
    scopedBootstrap.value?.tenant.display_name ??
    session.activeAccount?.display_name ??
    'Пространство',
)
const context = computed(() => scopedBootstrap.value?.context ?? null)
const subtitle = computed(() => {
  const ctx = context.value
  if (!ctx) return ''
  if (ctx.companies.length > 1 && ctx.company_name) return ctx.company_name
  if (ctx.company_name && ctx.company_name !== currentTenantName.value) return ctx.company_name
  return scopedBootstrap.value?.tenant.subdomain_host ?? ''
})
const switcherTitle = computed(() =>
  subtitle.value ? `${currentTenantName.value} (${subtitle.value})` : currentTenantName.value,
)

function renderCurrentIcon(isCurrent: boolean) {
  return isCurrent ? () => h(FxIcon, { name: 'check', size: 14 }) : undefined
}

const options = computed<DropdownOption[]>(() => {
  const companies = context.value?.companies ?? []
  const groups: DropdownOption[] = []
  if (companies.length > 1) {
    groups.push({
      type: 'group',
      label: 'Компании',
      key: 'companies',
      children: companies.map((company) => {
        const isCurrent = company.company_id === context.value?.company_id
        return {
          label: company.name,
          key: 'company/' + company.company_id,
          disabled: isCurrent,
          icon: renderCurrentIcon(isCurrent),
        }
      }),
    })
  }
  if (session.accounts.length > 1 || !groups.length) {
    groups.push({
      type: 'group',
      label: 'Рабочие пространства',
      key: 'accounts',
      children: session.accounts.map((account) => {
        const isCurrent = account.account_id === session.activeAccountId
        return {
          label: account.display_name,
          key: 'account/' + account.account_id,
          disabled: isCurrent,
          icon: renderCurrentIcon(isCurrent),
        }
      }),
    })
  }
  return groups
})

async function handleSelect(key: string | number) {
  if (typeof key !== 'string' || switching.value) return
  const sep = key.indexOf('/')
  if (sep <= 0) return
  const kind = key.slice(0, sep)
  const id = key.slice(sep + 1)
  if (!id || (kind !== 'company' && kind !== 'account')) return
  if (kind === 'company' && (!session.activeAccountId || id === context.value?.company_id)) return
  if (kind === 'account' && id === session.activeAccountId) return

  open.value = false
  shell.setGlobalSearchOpen(false)
  switching.value = true
  try {
    const target = {
      path: route.path === '/drive/files' ? route.path : shell.defaultRoute,
      query:
        kind === 'company'
          ? { workspace: session.activeAccountId!, company: id }
          : { workspace: id },
    }
    if (shell.mobileDrawerOpen && navigateDrawer) {
      await navigateDrawer(router.resolve(target).fullPath)
    } else {
      shell.setMobileDrawer(false)
      await router.push(target)
    }
  } catch (err) {
    message.error(err instanceof Error ? err.message : 'Не удалось переключить пространство')
  } finally {
    switching.value = false
  }
}
</script>

<template>
  <FxDropdown
    :show="open"
    trigger="click"
    placement="bottom-start"
    :options="options"
    @update:show="open = $event"
    @select="handleSelect"
  >
    <FxButton
      text
      class="fx-ws-switcher"
      :class="{ '--collapsed': collapsed }"
      data-workspace-switcher
      aria-haspopup="menu"
      :aria-expanded="open"
      :aria-label="`Переключить компанию или пространство: ${switcherTitle}`"
      :disabled="switching"
      :title="switcherTitle"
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
