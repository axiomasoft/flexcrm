import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, h } from 'vue'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { AccountSummary } from '~/core/contracts/auth.contracts'
import { ApiError } from '~/core/contracts/problem.contracts'
import AuthScreen from '~/features/auth/screens/login/AuthScreen.vue'
import AccountSelector from '~/features/auth/screens/login/AccountSelector.vue'
import ForgotPasswordForm from '~/features/auth/screens/login/ForgotPasswordForm.vue'
import LoginForm from '~/features/auth/screens/login/LoginForm.vue'
import TwoFactorForm from '~/features/auth/screens/login/TwoFactorForm.vue'
import { resolveSafeRedirect, useAuthFlow } from '~/features/auth/screens/login/useAuthFlow'

const { routeState, router, session, shell, apiClient } = vi.hoisted(() => ({
  routeState: { query: {} as Record<string, unknown> },
  router: {
    push: vi.fn(),
    replace: vi.fn(),
  },
  session: {
    isAuthenticated: true,
    activeAccountId: 'acc-1' as string | null,
    login: vi.fn(),
    verifyTwoFactor: vi.fn(),
    switchAccount: vi.fn(),
    logout: vi.fn(),
    resetLocalState: vi.fn(),
  },
  shell: {
    fetchBootstrap: vi.fn(),
    defaultRoute: '/messenger/chats',
  },
  apiClient: {
    forgotPassword: vi.fn(),
  },
}))

vi.mock('vue-router', () => ({
  useRoute: () => routeState,
  useRouter: () => router,
}))

vi.mock('~/stores/session.store', () => ({
  useSessionStore: () => session,
}))

vi.mock('~/stores/shell.store', () => ({
  useShellStore: () => shell,
}))

vi.mock('~/core/api/clientSingleton', () => ({
  getApiClient: () => apiClient,
  getRuntimeConfigSnapshot: () => ({ apiMode: 'mock' }),
}))

const ACCOUNTS: AccountSummary[] = [
  {
    account_id: 'acc-1',
    slug: 'sever',
    display_name: 'Бюро Север',
    status: 'active',
    last_company_id: 'cmp-1',
  },
  {
    account_id: 'acc-2',
    slug: 'very-long-company-subdomain-for-mobile-wrap-check',
    display_name:
      'Очень длинное название корпоративного рабочего пространства для проверки переноса на 390px',
    status: 'active',
    last_company_id: 'cmp-2',
  },
]

const NuxtLinkStub = defineComponent({
  props: { to: { type: String, required: true } },
  setup(props, { slots }) {
    return () => h('a', { href: props.to }, slots.default?.())
  },
})

describe('resolveSafeRedirect (UI-01)', () => {
  it('accepts valid internal relative paths including query and hash', () => {
    expect(resolveSafeRedirect('/work/tasks')).toBe('/work/tasks')
    expect(resolveSafeRedirect('/work/tasks?tab=my#item-1')).toBe('/work/tasks?tab=my#item-1')
    expect(resolveSafeRedirect('/storefront?plan=team')).toBe('/storefront?plan=team')
  })

  it.each([
    undefined,
    null,
    '',
    '   ',
    ['/work/tasks', '/sales'],
    'work/tasks',
    'https://evil.example/phish',
    'http://evil.example',
    '//evil.example/path',
    '/\\evil.example',
    '/work/tasks\r\nSet-Cookie: a=1',
    '/login',
    '/login/',
    '/login?redirect=/work/tasks',
    '/',
  ])('rejects unsafe or looping redirect %j', (raw) => {
    expect(resolveSafeRedirect(raw)).toBeNull()
  })
})

describe('useAuthFlow (UI-33)', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    routeState.query = {}
    session.isAuthenticated = true
    session.activeAccountId = 'acc-1'
    session.login.mockResolvedValue({ requiresTwoFactor: false, accounts: [ACCOUNTS[0]] })
    session.verifyTwoFactor.mockResolvedValue({ accounts: [ACCOUNTS[0]] })
    session.switchAccount.mockResolvedValue(undefined)
    session.logout.mockResolvedValue(undefined)
    shell.fetchBootstrap.mockResolvedValue(null)
    apiClient.forgotPassword.mockResolvedValue({ status: 'accepted' })
  })

  it('validates login input without calling API', async () => {
    const flow = useAuthFlow()
    await flow.submitLogin('bad-email', 'secret')
    expect(flow.errorMessage.value).toBe('Введите корректный email')
    expect(flow.lastEmail.value).toBe('bad-email')
    expect(session.login).not.toHaveBeenCalled()

    await flow.submitLogin('user@flexcrm.ru', '')
    expect(flow.errorMessage.value).toBe('Введите пароль')
    expect(session.login).not.toHaveBeenCalled()
  })

  it('uses router.replace instead of router.push after login and preserves valid redirect', async () => {
    routeState.query = { redirect: '/work/projects?status=active' }
    const flow = useAuthFlow()
    expect(flow.hasRedirect.value).toBe(true)

    await flow.submitLogin('demo@flexcrm.ru', 'secret123')

    expect(shell.fetchBootstrap).toHaveBeenCalledWith(true)
    expect(router.replace).toHaveBeenCalledWith('/work/projects?status=active')
    expect(router.push).not.toHaveBeenCalled()
  })

  it.each(['//evil.example', 'https://evil.example/steal', '/\\evil.example', '/login?foo=1'])(
    'ignores unsafe redirect %s and replaces with defaultRoute',
    async (redirect) => {
      routeState.query = { redirect }
      const flow = useAuthFlow()
      expect(flow.hasRedirect.value).toBe(false)

      await flow.submitLogin('demo@flexcrm.ru', 'secret123')

      expect(router.replace).toHaveBeenCalledWith('/messenger/chats')
      expect(router.push).not.toHaveBeenCalled()
    },
  )

  it.each([false, true])('explains empty accounts and offers storefront after login (2FA %s)', async (mfa) => {
    session.activeAccountId = null
    session.login.mockResolvedValue({ requiresTwoFactor: mfa, accounts: [] })
    session.verifyTwoFactor.mockResolvedValue({ accounts: [] })
    routeState.query = { redirect: mfa ? '/storefront?plan=team' : '/work/tasks' }
    const wrapper = mount(AuthScreen, {
      global: { stubs: { NuxtLink: NuxtLinkStub } },
    })
    wrapper.getComponent(LoginForm).vm.$emit('submit', { email: 'owner@flexcrm.ru', password: 'secret123' })
    await flushPromises()
    if (mfa) {
      wrapper.getComponent(TwoFactorForm).vm.$emit('submit', { value: '123456', useRecovery: false })
      await flushPromises()
    }
    expect(wrapper.text()).toContain('Нет доступных пространств')
    expect(wrapper.text()).toContain('Запросите приглашение')
    expect(wrapper.get('a').attributes('href')).toBe(mfa ? '/storefront?plan=team' : '/storefront')
    expect(shell.fetchBootstrap).not.toHaveBeenCalled()
    expect(router.replace).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('preserves storefront query string with a selected account', async () => {
    routeState.query = { redirect: '/storefront?plan=team' }
    await useAuthFlow().submitLogin('owner@flexcrm.ru', 'secret123')
    expect(router.replace).toHaveBeenCalledWith('/storefront?plan=team')
    expect(shell.fetchBootstrap).not.toHaveBeenCalled()
  })

  it.each(['two-factor', 'forgot', 'select-account'] as const)(
    'ignores successes and errors arriving after leaving %s',
    async (step) => {
      const flow = useAuthFlow()
      const request = step === 'two-factor' ? session.verifyTwoFactor
        : step === 'forgot' ? apiClient.forgotPassword : session.switchAccount
      for (const fail of [false, true]) {
        flow.goToStep(step)
        let finish!: () => void
        request.mockReturnValueOnce(new Promise((resolve, reject) => {
          finish = () => fail ? reject(new ApiError({ status: 401 })) : resolve({ accounts: ACCOUNTS })
        }))
        const pending = step === 'two-factor' ? flow.submitTwoFactor('123456', false)
          : step === 'forgot' ? flow.submitForgotPassword('owner@flexcrm.ru') : flow.selectAccount('acc-2')
        expect(flow.loading.value).toBe(true)
        if (step === 'select-account') await flow.backToLoginFromAccounts()
        else flow.goToStep('login')
        expect(flow.loading.value).toBe(false)
        finish()
        await pending
        expect(flow.step.value).toBe('login')
        expect(flow.pendingAccounts.value).toEqual([])
        expect(flow.forgotSent.value).toBe(false)
        expect(flow.errorMessage.value).toBeNull()
        expect(flow.mfaExpired.value).toBe(false)
        expect(shell.fetchBootstrap).not.toHaveBeenCalled()
        expect(router.replace).not.toHaveBeenCalled()
      }
    },
  )

  it('does not navigate if account selection was cancelled during bootstrap', async () => {
    const flow = useAuthFlow()
    flow.goToStep('select-account')
    let finish!: () => void
    shell.fetchBootstrap.mockReturnValueOnce(new Promise<void>(resolve => { finish = resolve }))
    const pending = flow.selectAccount('acc-2')
    await flushPromises()
    expect(shell.fetchBootstrap).toHaveBeenCalled()
    await flow.backToLoginFromAccounts()
    finish()
    await pending
    expect(router.replace).not.toHaveBeenCalled()
  })

  it('keeps user on login step and surfaces ApiError detail on failure', async () => {
    session.login.mockRejectedValue(
      new ApiError({ status: 422, error_code: 'auth.invalid_credentials', detail: 'Неверный пароль' }),
    )
    const flow = useAuthFlow()
    await flow.submitLogin('bad@flexcrm.ru', 'wrongpass')

    expect(flow.step.value).toBe('login')
    expect(flow.errorMessage.value).toBe('Неверный пароль')
    expect(flow.loading.value).toBe(false)
    expect(router.replace).not.toHaveBeenCalled()
  })

  it('ignores duplicate submit while login is already in flight', async () => {
    let resolveLogin!: (value: { requiresTwoFactor: boolean; accounts: AccountSummary[] }) => void
    session.login.mockImplementation(
      () =>
        new Promise((resolve) => {
          resolveLogin = resolve
        }),
    )

    const flow = useAuthFlow()
    const first = flow.submitLogin('demo@flexcrm.ru', 'secret123')
    await flow.submitLogin('demo@flexcrm.ru', 'secret123')
    expect(session.login).toHaveBeenCalledTimes(1)

    resolveLogin({ requiresTwoFactor: false, accounts: [ACCOUNTS[0]] })
    await first
    expect(router.replace).toHaveBeenCalledWith('/messenger/chats')
  })

  it('handles 2FA flow: validation, whitespace normalization, retry after 422, and expired 401 session', async () => {
    session.login.mockResolvedValue({ requiresTwoFactor: true, accounts: [] })
    const flow = useAuthFlow()

    await flow.submitLogin('2fa@flexcrm.ru', 'secret123')
    expect(flow.step.value).toBe('two-factor')

    await flow.submitTwoFactor('123', false)
    expect(flow.errorMessage.value).toBe('Код состоит из 6 цифр')
    expect(session.verifyTwoFactor).not.toHaveBeenCalled()

    session.verifyTwoFactor.mockRejectedValueOnce(
      new ApiError({ status: 422, error_code: 'auth.invalid_mfa_code', detail: 'Код истёк, введите новый' }),
    )
    await flow.submitTwoFactor('111 222', false)
    expect(session.verifyTwoFactor).toHaveBeenCalledWith({ code: '111222' })
    expect(flow.step.value).toBe('two-factor')
    expect(flow.mfaExpired.value).toBe(false)
    expect(flow.errorMessage.value).toBe('Код истёк, введите новый')

    session.verifyTwoFactor.mockRejectedValueOnce(
      new ApiError({ status: 401, error_code: 'auth.mfa_expired', detail: 'Сессия подтверждения истекла' }),
    )
    await flow.submitTwoFactor('222333', false)
    expect(flow.mfaExpired.value).toBe(true)
    expect(flow.errorMessage.value).toBe('Сессия подтверждения истекла')

    session.verifyTwoFactor.mockResolvedValueOnce({ accounts: [ACCOUNTS[0]] })
    routeState.query = { redirect: '/drive/files' }
    await flow.submitTwoFactor('123 456', false)
    expect(flow.mfaExpired.value).toBe(false)
    expect(router.replace).toHaveBeenCalledWith('/drive/files')
    expect(router.push).not.toHaveBeenCalled()
  })

  it('supports recovery code verification in 2FA', async () => {
    const flow = useAuthFlow()
    flow.goToStep('two-factor')

    await flow.submitTwoFactor('short', true)
    expect(flow.errorMessage.value).toBe('Введите резервный код')
    expect(session.verifyTwoFactor).not.toHaveBeenCalled()

    await flow.submitTwoFactor('  FLEXCRM-BACKUP-0000-0000-0000001  ', true)
    expect(session.verifyTwoFactor).toHaveBeenCalledWith({
      recovery_code: 'FLEXCRM-BACKUP-0000-0000-0000001',
    })
    expect(router.replace).toHaveBeenCalledWith('/messenger/chats')
  })

  it('handles forgot password validation, sent state, reset, and API error', async () => {
    const flow = useAuthFlow()
    flow.openForgot('  user@flexcrm.ru  ')
    expect(flow.step.value).toBe('forgot')
    expect(flow.lastEmail.value).toBe('user@flexcrm.ru')

    await flow.submitForgotPassword('invalid')
    expect(flow.errorMessage.value).toBe('Введите корректный email')
    expect(apiClient.forgotPassword).not.toHaveBeenCalled()

    apiClient.forgotPassword.mockRejectedValueOnce(
      new ApiError({ status: 429, detail: 'Слишком много запросов' }),
    )
    await flow.submitForgotPassword('user@flexcrm.ru')
    expect(flow.forgotSent.value).toBe(false)
    expect(flow.errorMessage.value).toBe('Слишком много запросов')

    await flow.submitForgotPassword('user@flexcrm.ru')
    expect(flow.forgotSent.value).toBe(true)
    expect(flow.forgotEmail.value).toBe('user@flexcrm.ru')

    flow.resetForgot()
    expect(flow.step.value).toBe('forgot')
    expect(flow.forgotSent.value).toBe(false)
    expect(flow.errorMessage.value).toBeNull()
  })

  it('transitions to account selector when multiple accounts exist and preserves redirect on select', async () => {
    session.login.mockResolvedValue({ requiresTwoFactor: false, accounts: ACCOUNTS })
    routeState.query = { redirect: '/work/calendar' }

    const flow = useAuthFlow()
    await flow.submitLogin('demo@flexcrm.ru', 'secret123')

    expect(flow.step.value).toBe('select-account')
    expect(flow.pendingAccounts.value).toEqual(ACCOUNTS)
    expect(router.replace).not.toHaveBeenCalled()

    await flow.selectAccount('acc-2')
    expect(session.switchAccount).toHaveBeenCalledWith('acc-2')
    expect(shell.fetchBootstrap).toHaveBeenCalledWith(true)
    expect(router.replace).toHaveBeenCalledWith('/work/calendar')
    expect(router.push).not.toHaveBeenCalled()
  })

  it('transitions to account selector after 2FA when multiple accounts exist', async () => {
    session.verifyTwoFactor.mockResolvedValue({ accounts: ACCOUNTS })
    const flow = useAuthFlow()
    flow.goToStep('two-factor')

    await flow.submitTwoFactor('123456', false)

    expect(flow.step.value).toBe('select-account')
    expect(flow.pendingAccounts.value).toEqual(ACCOUNTS)
  })

  it('stays on account selector without bootstrapping another company when switchAccount fails', async () => {
    session.login.mockResolvedValue({ requiresTwoFactor: false, accounts: ACCOUNTS })
    session.switchAccount.mockRejectedValueOnce(
      new ApiError({ status: 403, error_code: 'auth.forbidden', detail: 'Нет доступа к компании' }),
    )

    const flow = useAuthFlow()
    await flow.submitLogin('demo@flexcrm.ru', 'secret123')
    await flow.selectAccount('acc-2')

    expect(flow.step.value).toBe('select-account')
    expect(flow.errorMessage.value).toBe('Нет доступа к компании')
    expect(shell.fetchBootstrap).not.toHaveBeenCalled()
    expect(router.replace).not.toHaveBeenCalled()
  })

  it('logs out and resets pending accounts when returning to login from account selector', async () => {
    session.login.mockResolvedValue({ requiresTwoFactor: false, accounts: ACCOUNTS })
    const flow = useAuthFlow()
    await flow.submitLogin('demo@flexcrm.ru', 'secret123')
    expect(flow.step.value).toBe('select-account')

    await flow.backToLoginFromAccounts()

    expect(session.logout).toHaveBeenCalledTimes(1)
    expect(flow.step.value).toBe('login')
    expect(flow.pendingAccounts.value).toEqual([])
  })
})

describe('Auth login screen components (UI-33)', () => {
  it('LoginForm preserves typed input on error and exposes mobile autofill attributes', async () => {
    const wrapper = mount(LoginForm, {
      props: { loading: false, errorMessage: null, initialEmail: 'saved@flexcrm.ru' },
    })

    const emailInput = wrapper.find('#fx-login-email')
    const passwordInput = wrapper.find('#fx-login-password')
    expect((emailInput.element as HTMLInputElement).value).toBe('saved@flexcrm.ru')
    expect(emailInput.attributes('autocomplete')).toBe('username')
    expect(emailInput.attributes('inputmode')).toBe('email')
    expect(passwordInput.attributes('autocomplete')).toBe('current-password')

    await emailInput.setValue('user@flexcrm.ru')
    await passwordInput.setValue('my-secret')
    await wrapper.setProps({ errorMessage: 'Неверный пароль' })

    expect(wrapper.text()).toContain('Неверный пароль')
    expect((wrapper.find('#fx-login-email').element as HTMLInputElement).value).toBe('user@flexcrm.ru')
    expect((wrapper.find('#fx-login-password').element as HTMLInputElement).value).toBe('my-secret')

    await wrapper.find('.fx-login-form__link').trigger('click')
    expect(wrapper.emitted('forgot')?.[0]).toEqual(['user@flexcrm.ru'])
  })

  it('TwoFactorForm preserves code on error, clears error on mode toggle, and shows expired warning', async () => {
    const wrapper = mount(TwoFactorForm, {
      props: { loading: false, errorMessage: null, mfaExpired: false },
    })

    const input = wrapper.find('#fx-mfa-code')
    expect(input.attributes('autocomplete')).toBe('one-time-code')
    expect(input.attributes('inputmode')).toBe('numeric')

    await input.setValue('123456')
    await wrapper.setProps({ errorMessage: 'Код недействителен' })
    expect((wrapper.find('#fx-mfa-code').element as HTMLInputElement).value).toBe('123456')
    expect(wrapper.text()).toContain('Код недействителен')

    await wrapper.setProps({ mfaExpired: true, errorMessage: 'Сессия подтверждения истекла' })
    expect(wrapper.text()).toContain('Войти заново')
    await wrapper.findAll('button').find((btn) => btn.text().includes('Войти заново'))!.trigger('click')
    expect(wrapper.emitted('back')).toHaveLength(1)

    await wrapper.find('.fx-mfa-form__switch').trigger('click')
    expect(wrapper.emitted('clearError')).toHaveLength(1)
    expect((wrapper.find('#fx-mfa-code').element as HTMLInputElement).value).toBe('')
    expect(wrapper.find('#fx-mfa-code').attributes('inputmode')).toBe('text')
  })

  it('ForgotPasswordForm preserves email on error and supports resend / change address after send', async () => {
    const wrapper = mount(ForgotPasswordForm, {
      props: { loading: false, sent: false, errorMessage: null, initialEmail: 'init@flexcrm.ru' },
    })

    const input = wrapper.find('#fx-forgot-email')
    expect(input.attributes('autocomplete')).toBe('email')
    expect(input.attributes('inputmode')).toBe('email')
    expect((input.element as HTMLInputElement).value).toBe('init@flexcrm.ru')

    await input.setValue('user@flexcrm.ru')
    await wrapper.setProps({ errorMessage: 'Слишком много попыток' })
    expect((wrapper.find('#fx-forgot-email').element as HTMLInputElement).value).toBe('user@flexcrm.ru')

    await wrapper.setProps({ sent: true, errorMessage: null, submittedEmail: 'user@flexcrm.ru' })
    expect(wrapper.text()).toContain('user@flexcrm.ru')
    expect(wrapper.text()).toContain('Отправить повторно')

    await wrapper.find('form').trigger('submit')
    expect(wrapper.emitted('submit')?.[0]).toEqual(['user@flexcrm.ru'])

    await wrapper.find('.fx-forgot-form__reset').trigger('click')
    expect(wrapper.emitted('reset')).toHaveLength(1)
  })

  it('AccountSelector renders multiple accounts with long names, emits select/back, and handles empty list', async () => {
    const wrapper = mount(AccountSelector, {
      props: { accounts: ACCOUNTS, loading: false, errorMessage: 'Доступ ограничен' },
      global: { stubs: { NuxtLink: NuxtLinkStub } },
    })

    expect(wrapper.text()).toContain('Выберите рабочее пространство')
    expect(wrapper.text()).toContain('Доступ ограничен')
    expect(wrapper.text()).toContain(ACCOUNTS[1]!.display_name)

    const items = wrapper.findAll('.fx-account-picker__item')
    expect(items).toHaveLength(2)
    await items[1]!.trigger('click')
    expect(wrapper.emitted('select')?.[0]).toEqual(['acc-2'])

    await wrapper.find('.fx-account-picker__back').trigger('click')
    expect(wrapper.emitted('back')).toHaveLength(1)

    const emptyWrapper = mount(AccountSelector, {
      props: { accounts: [], loading: false, errorMessage: null },
      global: { stubs: { NuxtLink: NuxtLinkStub } },
    })
    expect(emptyWrapper.text()).toContain('Нет доступных пространств')
    expect(emptyWrapper.find('a[href="/storefront"]').exists()).toBe(true)
  })
})
