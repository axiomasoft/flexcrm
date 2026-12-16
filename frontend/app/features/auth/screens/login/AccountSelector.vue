<script setup lang="ts">
import FxButton from '~/components/ui/FxButton.vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import type { AccountSummary } from '~/core/contracts/auth.contracts'

withDefaults(
  defineProps<{
    accounts: readonly AccountSummary[]
    loading?: boolean
    errorMessage?: string | null
  }>(),
  {
    loading: false,
    errorMessage: null,
  },
)

const emit = defineEmits<{
  select: [accountId: string]
}>()
</script>

<template>
  <div class="fx-account-picker">
    <div class="fx-account-picker__head">
      <h1 class="fx-account-picker__title">Выберите рабочее пространство</h1>
      <p class="fx-account-picker__subtitle">
        Ваша учётная запись подключена к нескольким порталам FlexCRM
      </p>
    </div>

    <FxAlert v-if="errorMessage" type="error" :bordered="false">
      {{ errorMessage }}
    </FxAlert>

    <div class="fx-account-picker__list">
      <FxButton
        text
        v-for="acc in accounts"
        :key="acc.account_id"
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
  </div>
</template>

<style scoped lang="scss">
.fx-account-picker {
  display: flex;
  flex-direction: column;
  gap: 16px;

  &__head {
    display: flex;
    flex-direction: column;
    gap: 4px;
  }

  &__title {
    margin: 0;
    font-size: var(--text-xl);
    font-weight: 700;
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
    gap: 12px;
    width: 100%;
    padding: 12px;
    border: 1px solid var(--color-border);
    border-radius: var(--radius-md);
    background: var(--color-bg-subtle);
    color: var(--color-text);
    text-align: left;
    cursor: pointer;

    &:hover {
      border-color: var(--color-action-primary);
      background: var(--color-shell-sidebar-active);
    }
  }

  &__icon {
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
  }

  &__name {
    font-size: var(--text-base);
    font-weight: 600;
  }

  &__slug {
    font-size: var(--text-xs);
    color: var(--color-text-muted);
  }

  &__arrow {
    color: var(--color-text-muted);
  }
}
</style>
