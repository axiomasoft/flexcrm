<script setup lang="ts">
import { definePageMeta } from '#imports'
import AccountSelector from '~/features/auth/AccountSelector.vue'
import ForgotPasswordForm from '~/features/auth/ForgotPasswordForm.vue'
import LoginForm from '~/features/auth/LoginForm.vue'
import TwoFactorForm from '~/features/auth/TwoFactorForm.vue'
import { useAuthFlow } from '~/features/auth/composables/useAuthFlow'

definePageMeta({
  layout: 'auth',
})

const auth = useAuthFlow()
</script>

<template>
  <LoginForm
    v-if="auth.step.value === 'login'"
    :loading="auth.loading.value"
    :error-message="auth.errorMessage.value"
    :show-demo-hints="auth.isMockMode.value"
    @submit="auth.submitLogin($event.email, $event.password)"
    @forgot="auth.goToStep('forgot')"
  />

  <TwoFactorForm
    v-else-if="auth.step.value === 'two-factor'"
    :loading="auth.loading.value"
    :error-message="auth.errorMessage.value"
    @submit="auth.submitTwoFactor($event.value, $event.useRecovery)"
    @back="auth.goToStep('login')"
  />

  <ForgotPasswordForm
    v-else-if="auth.step.value === 'forgot'"
    :loading="auth.loading.value"
    :sent="auth.forgotSent.value"
    :error-message="auth.errorMessage.value"
    @submit="auth.submitForgotPassword($event)"
    @back="auth.goToStep('login')"
  />

  <AccountSelector
    v-else
    :accounts="auth.pendingAccounts.value"
    :loading="auth.loading.value"
    :error-message="auth.errorMessage.value"
    @select="auth.selectAccount($event)"
  />

  <div v-if="auth.step.value === 'login'" class="fx-login-links">
    <NuxtLink to="/register">Создать аккаунт</NuxtLink>
    <NuxtLink to="/storefront">Тарифы</NuxtLink>
  </div>
</template>

<style scoped>
.fx-login-links {
  display: flex;
  justify-content: space-between;
  margin-top: 16px;
  font-size: var(--text-sm);
}
</style>
