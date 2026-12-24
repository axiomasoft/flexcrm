<script setup lang="ts">
import { defineAsyncComponent } from 'vue'
import LoginForm from './LoginForm.vue'
import { useAuthFlow } from './useAuthFlow'

const AccountSelector = defineAsyncComponent(() => import('./AccountSelector.vue'))
const ForgotPasswordForm = defineAsyncComponent(() => import('./ForgotPasswordForm.vue'))
const TwoFactorForm = defineAsyncComponent(() => import('./TwoFactorForm.vue'))

const auth = useAuthFlow()
</script>

<template>
  <p v-if="auth.showRedirectHint.value" class="fx-login-redirect-hint">
    После входа вы вернётесь к запрошенной странице
  </p>

  <LoginForm
    v-if="auth.step.value === 'login'"
    :loading="auth.loading.value"
    :error-message="auth.errorMessage.value"
    :show-demo-hints="auth.isMockMode.value"
    :initial-email="auth.lastEmail.value"
    @submit="auth.submitLogin($event.email, $event.password)"
    @forgot="auth.openForgot($event)"
  />

  <TwoFactorForm
    v-else-if="auth.step.value === 'two-factor'"
    :loading="auth.loading.value"
    :error-message="auth.errorMessage.value"
    :mfa-expired="auth.mfaExpired.value"
    @submit="auth.submitTwoFactor($event.value, $event.useRecovery)"
    @clear-error="auth.clearError()"
    @back="auth.goToStep('login')"
  />

  <ForgotPasswordForm
    v-else-if="auth.step.value === 'forgot'"
    :loading="auth.loading.value"
    :sent="auth.forgotSent.value"
    :error-message="auth.errorMessage.value"
    :initial-email="auth.lastEmail.value"
    :submitted-email="auth.forgotEmail.value"
    @submit="auth.submitForgotPassword($event)"
    @reset="auth.resetForgot()"
    @back="auth.goToStep('login')"
  />

  <AccountSelector
    v-else
    :accounts="auth.pendingAccounts.value"
    :storefront-url="auth.storefrontRedirect.value ?? '/storefront'"
    :loading="auth.loading.value"
    :error-message="auth.errorMessage.value"
    @select="auth.selectAccount($event)"
    @back="auth.backToLoginFromAccounts()"
  />

  <div v-if="auth.step.value === 'login'" class="fx-login-links">
    <NuxtLink to="/register">Создать аккаунт</NuxtLink>
    <NuxtLink to="/storefront">Тарифы</NuxtLink>
  </div>
</template>

<style scoped lang="scss">
.fx-login-redirect-hint {
  margin: 0 0 12px;
  font-size: var(--text-xs);
  color: var(--color-text-muted);
}

.fx-login-links {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: 8px 16px;
  margin-top: 16px;
  font-size: var(--text-sm);

  a {
    display: inline-flex;
    align-items: center;
    color: var(--color-action-primary);
    text-decoration: none;

    &:hover {
      text-decoration: underline;
    }

    @media (max-width: 767px), (pointer: coarse) {
      min-height: var(--layout-touch-target);
    }
  }
}
</style>
