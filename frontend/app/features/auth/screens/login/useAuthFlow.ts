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

export function resolveSafeRedirect(raw: unknown): string | null {
  if (typeof raw !== 'string') return null
  if (!raw.startsWith('/') || raw.startsWith('//') || raw.startsWith('/\\')) return null
  if (/[\u0000-\u001f\u007f]/.test(raw)) return null
  const pathname = raw.split(/[?#]/, 1)[0]?.replace(/\/+$/, '') || '/'
  if (pathname === '/' || pathname === '/login') return null
  return raw
}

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
  const mfaExpired = ref(false)
  const pendingAccounts = ref<AccountSummary[]>([])
  const forgotSent = ref(false)
  const forgotEmail = ref('')
  const lastEmail = ref('')

  const isMockMode = computed(() => getRuntimeConfigSnapshot().apiMode === 'mock')
  const hasRedirect = computed(() => resolveSafeRedirect(route.query.redirect) !== null)

  async function finalizeNavigation(): Promise<void> {
    const redirect = resolveSafeRedirect(route.query.redirect)
    const redirectPath = redirect?.split(/[?#]/, 1)[0]?.replace(/\/+$/, '') || null
    if (session.isAuthenticated && (!session.activeAccountId || redirectPath === '/storefront')) {
      await router.replace(redirectPath === '/storefront' && redirect ? redirect : '/storefront')
      return
    }
    await shell.fetchBootstrap(true)
    const target = redirect ?? shell.defaultRoute
    await router.replace(target)
  }

  async function submitLogin(email: string, password: string): Promise<void> {
    if (loading.value) return
    errorMessage.value = null
    mfaExpired.value = false
    const trimmedEmail = email.trim()
    lastEmail.value = trimmedEmail
    const parsed = v.safeParse(LoginRequestSchema, {
      email: trimmedEmail,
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
    if (loading.value) return
    errorMessage.value = null
    const normalized = useRecovery ? value.trim() : value.replace(/\s+/g, '')
    const payload = useRecovery ? { recovery_code: normalized } : { code: normalized }
    const parsed = v.safeParse(TwoFactorChallengeRequestSchema, payload)
    if (!parsed.success) {
      errorMessage.value = parsed.issues[0]?.message ?? 'Неверный формат кода'
      return
    }

    loading.value = true
    try {
      const res = await session.verifyTwoFactor(parsed.output)
      mfaExpired.value = false
      if (res.accounts.length > 1) {
        pendingAccounts.value = res.accounts
        step.value = 'select-account'
        return
      }
      await finalizeNavigation()
    } catch (err) {
      mfaExpired.value = err instanceof ApiError && err.status === 401
      errorMessage.value =
        err instanceof ApiError ? err.detail : 'Код недействителен или истёк.'
    } finally {
      loading.value = false
    }
  }

  async function submitForgotPassword(email: string): Promise<void> {
    if (loading.value) return
    errorMessage.value = null
    const trimmedEmail = email.trim()
    lastEmail.value = trimmedEmail
    const parsed = v.safeParse(ForgotPasswordRequestSchema, { email: trimmedEmail })
    if (!parsed.success) {
      errorMessage.value = parsed.issues[0]?.message ?? 'Введите корректный email'
      return
    }

    loading.value = true
    try {
      await getApiClient().forgotPassword(parsed.output)
      forgotEmail.value = parsed.output.email
      forgotSent.value = true
    } catch (err) {
      errorMessage.value = err instanceof ApiError ? err.detail : 'Не удалось отправить запрос.'
    } finally {
      loading.value = false
    }
  }

  async function selectAccount(accountId: string): Promise<void> {
    if (loading.value) return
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

  function clearError(): void {
    errorMessage.value = null
  }

  function resetForgot(): void {
    errorMessage.value = null
    forgotSent.value = false
  }

  function openForgot(email?: string): void {
    if (typeof email === 'string' && email.trim()) {
      lastEmail.value = email.trim()
    }
    goToStep('forgot')
  }

  function goToStep(next: AuthStep): void {
    errorMessage.value = null
    forgotSent.value = false
    mfaExpired.value = false
    if (next === 'login') {
      pendingAccounts.value = []
    }
    step.value = next
  }

  async function backToLoginFromAccounts(): Promise<void> {
    errorMessage.value = null
    mfaExpired.value = false
    pendingAccounts.value = []
    if (session.isAuthenticated) {
      try {
        await session.logout()
      } catch {
        // Return user to login even if remote logout failed.
      }
    }
    step.value = 'login'
  }

  return {
    step,
    loading,
    errorMessage,
    mfaExpired,
    pendingAccounts,
    forgotSent,
    forgotEmail,
    lastEmail,
    isMockMode,
    hasRedirect,
    submitLogin,
    submitTwoFactor,
    submitForgotPassword,
    selectAccount,
    clearError,
    resetForgot,
    openForgot,
    goToStep,
    backToLoginFromAccounts,
  }
}
