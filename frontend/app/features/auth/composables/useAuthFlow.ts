import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import * as v from 'valibot'
import { getApiClient, getRuntimeConfigSnapshot } from '~/core/api/clientSingleton'
import {
  type AccountSummary,
  ForgotPasswordRequestSchema,
  LoginRequestSchema,
  TwoFactorChallengeRequestSchema,
} from '~/core/contracts/auth.contracts'
import { ApiError } from '~/core/contracts/problem.contracts'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

export type AuthStep = 'login' | 'two-factor' | 'forgot' | 'select-account'

export function detectDeviceName(): string {
  if (typeof navigator === 'undefined') return 'Web Browser'
  const ua = navigator.userAgent
  if (ua.includes('YaBrowser')) return 'Yandex Browser (Web)'
  if (ua.includes('Edg/')) return 'Microsoft Edge (Web)'
  if (ua.includes('Firefox/')) return 'Mozilla Firefox (Web)'
  if (ua.includes('Safari/') && !ua.includes('Chrome/')) return 'Apple Safari (Web)'
  if (ua.includes('Chrome/')) return 'Google Chrome (Web)'
  return 'FlexCRM Web Client'
}

export function useAuthFlow() {
  const route = useRoute()
  const router = useRouter()
  const session = useSessionStore()
  const shell = useShellStore()

  const step = ref<AuthStep>('login')
  const loading = ref(false)
  const errorMessage = ref<string | null>(null)
  const pendingAccounts = ref<AccountSummary[]>([])
  const forgotSent = ref(false)

  const isMockMode = computed(() => getRuntimeConfigSnapshot().apiMode === 'mock')

  async function finalizeNavigation(): Promise<void> {
    const redirect = typeof route.query.redirect === 'string' ? route.query.redirect : null
    if (session.isAuthenticated && (!session.activeAccountId || redirect === '/storefront')) {
      await router.push('/storefront')
      return
    }
    await shell.fetchBootstrap(true)
    const target = redirect && redirect !== '/login' ? redirect : shell.defaultRoute
    await router.push(target)
  }

  async function submitLogin(email: string, password: string): Promise<void> {
    errorMessage.value = null
    const parsed = v.safeParse(LoginRequestSchema, {
      email: email.trim(),
      password,
      device_name: detectDeviceName(),
    })
    if (!parsed.success) {
      errorMessage.value = parsed.issues[0]?.message ?? 'Проверьте введённые данные'
      return
    }

    loading.value = true
    try {
      const res = await session.login(parsed.output)
      if (res.requiresTwoFactor) {
        step.value = 'two-factor'
        return
      }
      if (res.accounts.length > 1) {
        pendingAccounts.value = res.accounts
        step.value = 'select-account'
        return
      }
      await finalizeNavigation()
    } catch (err) {
      errorMessage.value =
        err instanceof ApiError ? err.detail : 'Не удалось выполнить вход. Попробуйте ещё раз.'
    } finally {
      loading.value = false
    }
  }

  async function submitTwoFactor(value: string, useRecovery: boolean): Promise<void> {
    errorMessage.value = null
    const payload = useRecovery ? { recovery_code: value.trim() } : { code: value.trim() }
    const parsed = v.safeParse(TwoFactorChallengeRequestSchema, payload)
    if (!parsed.success) {
      errorMessage.value = parsed.issues[0]?.message ?? 'Неверный формат кода'
      return
    }

    loading.value = true
    try {
      const res = await session.verifyTwoFactor(parsed.output)
      if (res.accounts.length > 1) {
        pendingAccounts.value = res.accounts
        step.value = 'select-account'
        return
      }
      await finalizeNavigation()
    } catch (err) {
      errorMessage.value =
        err instanceof ApiError ? err.detail : 'Код недействителен или истёк.'
    } finally {
      loading.value = false
    }
  }

  async function submitForgotPassword(email: string): Promise<void> {
    errorMessage.value = null
    const parsed = v.safeParse(ForgotPasswordRequestSchema, { email: email.trim() })
    if (!parsed.success) {
      errorMessage.value = parsed.issues[0]?.message ?? 'Введите корректный email'
      return
    }

    loading.value = true
    try {
      await getApiClient().forgotPassword(parsed.output)
      forgotSent.value = true
    } catch (err) {
      errorMessage.value = err instanceof ApiError ? err.detail : 'Не удалось отправить запрос.'
    } finally {
      loading.value = false
    }
  }

  async function selectAccount(accountId: string): Promise<void> {
    errorMessage.value = null
    loading.value = true
    try {
      await session.switchAccount(accountId)
      await finalizeNavigation()
    } catch (err) {
      errorMessage.value = err instanceof ApiError ? err.detail : 'Не удалось открыть пространство.'
    } finally {
      loading.value = false
    }
  }

  function goToStep(next: AuthStep): void {
    errorMessage.value = null
    forgotSent.value = false
    step.value = next
  }

  return {
    step,
    loading,
    errorMessage,
    pendingAccounts,
    forgotSent,
    isMockMode,
    submitLogin,
    submitTwoFactor,
    submitForgotPassword,
    selectAccount,
    goToStep,
  }
}
