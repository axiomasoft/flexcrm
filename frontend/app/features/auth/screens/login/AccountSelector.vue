<script setup lang="ts">
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import type { AccountSummary } from '~/core/contracts/auth.contracts'

withDefaults(
  defineProps<{
    accounts: readonly AccountSummary[]
    storefrontUrl?: string
    loading?: boolean
    errorMessage?: string | null
  }>(),
  {
    storefrontUrl: '/storefront',
    loading: false,
    errorMessage: null,
  },
)

const emit = defineEmits<{
  select: [accountId: string]
  back: []
}>()
</script>

<template>
  <div class="fx-account-picker">
    <FxButton text type="primary" class="fx-account-picker__back" @click="emit('back')">
      <FxIcon name="chevron-left" :size="15" />
      <span>Вернуться ко входу</span>
    </FxButton>

    <div class="fx-account-picker__head">
      <h1 class="fx-account-picker__title">
        {{ accounts.length > 0 ? 'Выберите рабочее пространство' : 'Нет доступных пространств' }}
      </h1>
      <p class="fx-account-picker__subtitle">
        {{
          accounts.length > 0
            ? 'Ваша учётная запись подключена к нескольким порталам FlexCRM'
            : 'К этой учётной записи пока не подключена ни одна компания'
        }}
      </p>
    </div>

    <FxAlert v-if="errorMessage" type="error" :bordered="false">
      {{ errorMessage }}
    </FxAlert>

    <div v-if="accounts.length > 0" class="fx-account-picker__list">
      <FxButton
        v-for="acc in accounts"
        :key="acc.account_id"
        text
        class="fx-account-picker__item"
        :disabled="loading"
        @click="emit('select', acc.account_id)"
      >
        <span class="fx-account-picker__icon">
          <FxIcon name="building" :size="18" />
        </span>
        <span class="fx-account-picker__meta">
          <span class="fx-account-picker__name">{{ acc.display_name }}</span>
          <span class="fx-account-picker__slug">{{ acc.slug }}.flex1.ru</span>
        </span>
        <FxIcon name="chevron-right" :size="16" class="fx-account-picker__arrow" />
      </FxButton>
    </div>

    <div v-else class="fx-account-picker__empty">
      <FxAlert type="info" :bordered="false">
        Запросите приглашение у администратора компании или выберите тариф для создания нового
        пространства.
      </FxAlert>
      <NuxtLink :to="storefrontUrl" replace class="fx-account-picker__storefront-link">
        Перейти к тарифам
      </NuxtLink>
    </div>
  </div>
</template>

<style scoped lang="scss">
.fx-account-picker {
  display: flex;
  flex-direction: column;
  gap: 16px;

  &__back {
    align-self: flex-start;
    font-size: var(--text-sm);

    @media (max-width: 767px), (pointer: coarse) {
      min-height: var(--layout-touch-target);
    }
  }

  &__head {
    display: flex;
    flex-direction: column;
    gap: 4px;
  }

  &__title {
    margin: 0;
    font-size: var(--text-xl);
    font-weight: 700;
    overflow-wrap: anywhere;
  }

  &__subtitle {
    margin: 0;
    font-size: var(--text-sm);
    color: var(--color-text-muted);
  }

  &__list {
    display: flex;
    flex-direction: column;
    gap: 8px;
  }

  &__item {
    @include fx-focus-ring;
    @include fx-interactive-item;
    display: flex;
    align-items: center;
    justify-content: flex-start;
    gap: 12px;
    width: 100%;
    height: auto;
    min-height: 56px;
    padding: 12px;
    border: 1px solid var(--color-border);
    border-radius: var(--radius-md);
    background: var(--color-bg-subtle);
    color: var(--color-text);
    text-align: left;
    white-space: normal;
    cursor: pointer;

    &:hover:not(:disabled) {
      border-color: var(--color-action-primary);
      background: var(--color-shell-sidebar-active);
    }
  }

  &__icon {
    flex-shrink: 0;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 36px;
    height: 36px;
    border-radius: var(--radius-md);
    background: var(--color-bg-elevated);
    color: var(--color-action-primary);
    border: 1px solid var(--color-border);
  }

  &__meta {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 2px;
  }

  &__name {
    font-size: var(--text-base);
    font-weight: 600;
    line-height: 1.35;
    white-space: normal;
    overflow-wrap: anywhere;
    word-break: break-word;
  }

  &__slug {
    font-size: var(--text-xs);
    color: var(--color-text-muted);
    line-height: 1.3;
    white-space: normal;
    overflow-wrap: anywhere;
  }

  &__arrow {
    flex-shrink: 0;
    color: var(--color-text-muted);
  }

  &__empty {
    display: flex;
    flex-direction: column;
    gap: 12px;
  }

  &__storefront-link {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: var(--layout-touch-target);
    padding: 0 16px;
    border-radius: var(--radius-md);
    background: var(--color-action-primary);
    color: var(--color-on-primary);
    font-size: var(--text-sm);
    font-weight: 600;
    text-decoration: none;

    &:hover {
      opacity: 0.92;
    }
  }
}
</style>
