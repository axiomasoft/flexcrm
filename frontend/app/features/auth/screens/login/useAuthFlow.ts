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

  const showRedirectHint = computed(() =>
    hasRedirect.value && step.value !== 'forgot' &&
    (step.value !== 'select-account' || pendingAccounts.value.length > 0),
  )
  const storefrontRedirect = computed(() => {
    const target = resolveSafeRedirect(route.query.redirect)
    return target?.split(/[?#]/, 1)[0]?.replace(/\/+$/, '') === '/storefront' ? target : null
  })

  let generation = 0

  async function finalizeNavigation(attempt: number): Promise<void> {
    if (session.isAuthenticated && (!session.activeAccountId || storefrontRedirect.value)) {
      await router.replace(storefrontRedirect.value ?? '/storefront')
      return
    }
    const redirect = resolveSafeRedirect(route.query.redirect)
    await shell.fetchBootstrap(true)
    if (attempt === generation) await router.replace(redirect ?? shell.defaultRoute)
  }

  async function handleAccounts(accounts: AccountSummary[], attempt: number): Promise<void> {
    if (accounts.length !== 1) {
      pendingAccounts.value = accounts
      step.value = 'select-account'
      return
    }
    await finalizeNavigation(attempt)
  }

  async function submitLogin(email: string, password: string): Promise<void> {
    if (loading.value || step.value !== 'login') return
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

    const attempt = generation
    loading.value = true
    try {
      const res = await session.login(parsed.output)
      if (attempt !== generation) return
      if (res.requiresTwoFactor) {
        step.value = 'two-factor'
        return
      }
      await handleAccounts(res.accounts, attempt)
    } catch (err) {
      if (attempt !== generation) return
      errorMessage.value =
        err instanceof ApiError ? err.detail : 'Не удалось выполнить вход. Попробуйте ещё раз.'
    } finally {
      if (attempt === generation) loading.value = false
    }
  }

  async function submitTwoFactor(value: string, useRecovery: boolean): Promise<void> {
    if (loading.value || step.value !== 'two-factor') return
    errorMessage.value = null
    const normalized = useRecovery ? value.trim() : value.replace(/\s+/g, '')
    const payload = useRecovery ? { recovery_code: normalized } : { code: normalized }
    const parsed = v.safeParse(TwoFactorChallengeRequestSchema, payload)
    if (!parsed.success) {
      errorMessage.value = parsed.issues[0]?.message ?? 'Неверный формат кода'
      return
    }

    const attempt = generation
    loading.value = true
    try {
      const res = await session.verifyTwoFactor(parsed.output)
      if (attempt !== generation) return
      mfaExpired.value = false
      await handleAccounts(res.accounts, attempt)
    } catch (err) {
      if (attempt !== generation) return
      mfaExpired.value = err instanceof ApiError && err.status === 401
      errorMessage.value =
        err instanceof ApiError ? err.detail : 'Код недействителен или истёк.'
    } finally {
      if (attempt === generation) loading.value = false
    }
  }

  async function submitForgotPassword(email: string): Promise<void> {
    if (loading.value || step.value !== 'forgot') return
    errorMessage.value = null
    const trimmedEmail = email.trim()
    lastEmail.value = trimmedEmail
    const parsed = v.safeParse(ForgotPasswordRequestSchema, { email: trimmedEmail })
    if (!parsed.success) {
      errorMessage.value = parsed.issues[0]?.message ?? 'Введите корректный email'
      return
    }

    const attempt = generation
    loading.value = true
    try {
      await getApiClient().forgotPassword(parsed.output)
      if (attempt !== generation) return
      forgotEmail.value = parsed.output.email
      forgotSent.value = true
    } catch (err) {
      if (attempt !== generation) return
      errorMessage.value = err instanceof ApiError ? err.detail : 'Не удалось отправить запрос.'
    } finally {
      if (attempt === generation) loading.value = false
    }
  }

  async function selectAccount(accountId: string): Promise<void> {
    if (loading.value || step.value !== 'select-account') return
    errorMessage.value = null
    const attempt = generation
    loading.value = true
    try {
      await session.switchAccount(accountId)
      if (attempt !== generation) return
      await finalizeNavigation(attempt)
    } catch (err) {
      if (attempt !== generation) return
      errorMessage.value = err instanceof ApiError ? err.detail : 'Не удалось открыть пространство.'
    } finally {
      if (attempt === generation) loading.value = false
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
    generation++
    loading.value = false
    if (step.value === 'two-factor' && next === 'login') {
      // Retire the session epoch too, before a pending verification can hydrate it.
      session.resetLocalState()
    }
    errorMessage.value = null
    forgotSent.value = false
    mfaExpired.value = false
    if (next === 'login') {
      pendingAccounts.value = []
    }
    step.value = next
  }

  async function backToLoginFromAccounts(): Promise<void> {
    goToStep('login')
    if (session.isAuthenticated) {
      try {
        await session.logout()
      } catch {
        // Return user to login even if remote logout failed.
      }
    }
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
    showRedirectHint,
    storefrontRedirect,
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
