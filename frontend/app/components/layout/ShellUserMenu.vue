<script setup lang="ts">
import FxButton from '~/components/ui/FxButton.vue'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { FxDivider, FxPopover, FxTag, useMessage } from '~/components/ui/controls'
import FxAppearanceControls from '~/components/ui/FxAppearanceControls.vue'
import FxAvatar from '~/components/ui/FxAvatar.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import FxStatusDot from '~/components/ui/FxStatusDot.vue'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

const router = useRouter()
const message = useMessage()
const session = useSessionStore()
const shell = useShellStore()
const panels = usePanelStackStore()

const showPopover = ref(false)
const pinned = ref(false)
const switchingRole = ref(false)
let hoverOpenTimer: ReturnType<typeof setTimeout> | null = null
let hoverCloseTimer: ReturnType<typeof setTimeout> | null = null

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

const userName = computed(() => session.identity?.fullName ?? 'Пользователь')
const userEmail = computed(() => session.identity?.email ?? '')
const tenantName = computed(() => scopedBootstrap.value?.tenant.display_name ?? '')
const activeRoleId = computed(() => scopedBootstrap.value?.context.active_role_id ?? session.activeRoleId)
const activeRoleName = computed(() => scopedBootstrap.value?.context.active_role_name ?? 'Сотрудник')
const switchableRoles = computed(() => scopedBootstrap.value?.context.switchable_roles ?? [])

watch(
  () => session.queryScope,
  () => {
    clearTimers()
    pinned.value = false
    showPopover.value = false
    switchingRole.value = false
  },
  { flush: 'sync' },
)

function clearTimers(): void {
  if (hoverOpenTimer) {
    clearTimeout(hoverOpenTimer)
    hoverOpenTimer = null
  }
  if (hoverCloseTimer) {
    clearTimeout(hoverCloseTimer)
    hoverCloseTimer = null
  }
}

function handleMouseEnter(): void {
  if (hoverCloseTimer) {
    clearTimeout(hoverCloseTimer)
    hoverCloseTimer = null
  }
  if (!showPopover.value && !pinned.value) {
    hoverOpenTimer = setTimeout(() => {
      showPopover.value = true
    }, 300)
  }
}

function handleMouseLeave(): void {
  if (hoverOpenTimer) {
    clearTimeout(hoverOpenTimer)
    hoverOpenTimer = null
  }
  if (!pinned.value) {
    hoverCloseTimer = setTimeout(() => {
      showPopover.value = false
    }, 180)
  }
}

function handleClickTrigger(): void {
  clearTimers()
  if (pinned.value && showPopover.value) {
    pinned.value = false
    showPopover.value = false
  } else {
    pinned.value = true
    showPopover.value = true
  }
}

function handleUpdateShow(val: boolean): void {
  showPopover.value = val
  if (!val) {
    pinned.value = false
  }
}

async function handleRoleSwitch(roleId: string): Promise<void> {
  const companyId = scopedBootstrap.value?.context.company_id ?? session.activeCompanyId
  if (!companyId || roleId === activeRoleId.value || switchingRole.value) return
  switchingRole.value = true
  try {
    await session.switchRole(companyId, roleId)
    shell.resetShell()
    await shell.fetchBootstrap(true)
    await panels.resetForce()
    message.success('Роль переключена — меню и права обновлены')
    if (!shell.activeMatch) {
      await router.push(shell.defaultRoute)
    }
  } catch (err) {
    message.error(err instanceof Error ? err.message : 'Не удалось сменить роль')
  } finally {
    switchingRole.value = false
  }
}

async function handleLogout(): Promise<void> {
  pinned.value = false
  showPopover.value = false
  await session.logout()
  shell.resetShell()
  await router.push('/login')
}

onBeforeUnmount(() => {
  clearTimers()
})
</script>

<template>
  <FxPopover
    :show="showPopover"
    trigger="manual"
    placement="bottom-end"
    :show-arrow="false"
    @update:show="handleUpdateShow"
    @clickoutside="handleUpdateShow(false)"
  >
    <template #trigger>
      <FxButton
        text
        class="fx-user-trigger"
        data-fx-appearance
        :aria-expanded="showPopover"
        aria-label="Меню профиля"
        @mouseenter="handleMouseEnter"
        @mouseleave="handleMouseLeave"
        @click="handleClickTrigger"
        @keydown.esc="handleUpdateShow(false)"
      >
        <FxAvatar :name="userName" :src="session.identity?.avatarUrl" :size="32" />
        <FxStatusDot status="online" label="В сети" class="fx-user-trigger__status" />
      </FxButton>
    </template>

    <div class="fx-user-menu" @mouseenter="handleMouseEnter" @mouseleave="handleMouseLeave">
      <div class="fx-user-menu__head">
        <FxAvatar :name="userName" :src="session.identity?.avatarUrl" :size="40" />
        <div class="fx-user-menu__info">
          <div class="fx-user-menu__name">{{ userName }}</div>
          <div class="fx-user-menu__email">{{ userEmail }}</div>
          <div class="fx-user-menu__tags">
            <FxTag size="tiny" type="info" :bordered="false">{{ tenantName }}</FxTag>
            <FxTag size="tiny" :bordered="false">{{ activeRoleName }}</FxTag>
          </div>
        </div>
      </div>

      <template v-if="switchableRoles.length > 1">
        <FxDivider style="margin: 10px 0 8px" />
        <div class="fx-user-menu__section-title">Активная роль</div>
        <div class="fx-user-menu__roles">
          <FxButton
            text
            v-for="role in switchableRoles"
            :key="role.role_id"
            class="fx-user-menu__role"
            :aria-pressed="role.role_id === activeRoleId"
            :class="{ '--active': role.role_id === activeRoleId }"
            :disabled="switchingRole"
            @click="handleRoleSwitch(role.role_id)"
          >
            <FxIcon name="shield" :size="14" />
            <span>{{ role.name }}</span>
          </FxButton>
        </div>
      </template>

      <FxDivider style="margin: 10px 0 8px" />

      <FxAppearanceControls compact />

      <FxDivider style="margin: 10px 0 8px" />

      <div class="fx-user-menu__actions">
        <FxButton
          text
          class="fx-user-menu__action"
          @click="
            () => {
              handleUpdateShow(false)
              router.push('/my-day/today')
            }
          "
        >
          <FxIcon name="user" :size="15" />
          <span>Мой профиль (скоро)</span>
        </FxButton>

        <FxButton text class="fx-user-menu__action --danger" @click="handleLogout">
          <FxIcon name="log-out" :size="15" />
          <span>Выйти</span>
        </FxButton>
      </div>
    </div>
  </FxPopover>
</template>

<style scoped lang="scss">
.fx-user-trigger {
  @include fx-focus-ring;
  position: relative;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  padding: 2px;
  border: 1px solid transparent;
  border-radius: var(--radius-full);
  background: transparent;
  cursor: pointer;

  &:hover {
    border-color: var(--color-border-strong);
  }

  &__status {
    position: absolute;
    right: 1px;
    bottom: 1px;
    box-shadow: 0 0 0 2px var(--color-shell-backdrop);
  }
}

.fx-user-menu {
  width: min(276px, calc(100vw - 24px));

  &__head {
    display: flex;
    align-items: flex-start;
    gap: 10px;
  }

  &__info {
    min-width: 0;
    flex: 1;
  }

  &__name {
    @include fx-truncate;
    font-size: var(--text-base);
    font-weight: 600;
    color: var(--color-text);
  }

  &__email {
    @include fx-truncate;
    font-size: var(--text-xs);
    color: var(--color-text-muted);
    margin-top: 1px;
  }

  &__tags {
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
    margin-top: 6px;
  }

  &__section-title {
    font-size: 11px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--color-text-muted);
    margin-bottom: 6px;
  }

  &__roles,
  &__actions {
    display: flex;
    flex-direction: column;
    gap: 2px;
  }

  &__role,
  &__action {
    justify-content: flex-start;
    @include fx-focus-ring;
    @include fx-interactive-item;
    display: flex;
    align-items: center;
    gap: 8px;
    width: 100%;
    padding: 7px 8px;
    border: 0;
    border-radius: var(--radius-sm);
    background: transparent;
    color: var(--color-text);
    font-size: var(--text-sm);
    text-align: left;
    cursor: pointer;

    &:hover {
      background: var(--color-shell-sidebar-hover);
    }

    &.--active {
      background: var(--color-shell-sidebar-active);
      color: var(--color-link-hover);
      font-weight: 600;
    }

    &.--danger {
      color: var(--color-status-error);
    }
  }
}
</style>
