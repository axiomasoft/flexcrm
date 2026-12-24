<script setup lang="ts">
import { defineAsyncComponent, ref } from 'vue'

const showTheme = ref(false)
const FxThemeSwitch = defineAsyncComponent(() => import('~/components/layout/FxThemeSwitch.vue'))
</script>

<template>
  <div class="fx-auth-layout">
    <div class="fx-auth-layout__topbar">
      <FxThemeSwitch v-if="showTheme" />
      <button
        v-else
        type="button"
        class="fx-auth-layout__theme-btn"
        aria-label="Оформление"
        title="Оформление"
        @click="showTheme = true"
        @pointerenter="showTheme = true"
        @focus="showTheme = true"
      >
        ◐
      </button>
    </div>

    <main class="fx-auth-layout__main">
      <div class="fx-auth-layout__card">
        <div class="fx-auth-layout__brand">
          <span class="fx-auth-layout__logo-mark">F</span>
          <span class="fx-auth-layout__logo-text">FlexCRM</span>
        </div>

        <slot />
      </div>
    </main>
  </div>
</template>

<style scoped lang="scss">
.fx-auth-layout {
  &__theme-btn {
    border: 0;
    background: transparent;
    color: var(--color-text-muted);
    font-size: 18px;
    line-height: 1;
    cursor: pointer;
    padding: 6px;
    border-radius: var(--radius-sm);
  }
  min-height: 100dvh;
  display: flex;
  flex-direction: column;
  background: var(--color-bg-page);

  &__topbar {
    display: flex;
    justify-content: flex-end;
    padding: 14px 20px;
  }

  &__main {
    flex: 1;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 16px 20px 40px;
  }

  &__card {
    width: 100%;
    max-width: 400px;
    padding: 28px 26px;
    border: 1px solid var(--color-border);
    border-radius: var(--radius-lg);
    background: var(--color-bg-elevated);
    box-shadow: var(--shadow-md);

    @media (min-width: 900px) {
      &:has(.fx-storefront) {
        max-width: 920px;
      }
    }

    @include fx-respond-below($bp-mobile) {
      padding: 22px 18px;
    }
  }

  &__brand {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 22px;
  }

  &__logo-mark {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 30px;
    height: 30px;
    border-radius: var(--radius-md);
    background: var(--gradient-brand);
    color: var(--color-on-primary);
    font-weight: 700;
    font-size: 16px;
  }

  &__logo-text {
    font-size: var(--text-xl);
    font-weight: 700;
    letter-spacing: -0.02em;
    color: var(--color-text);
  }
}
</style>
