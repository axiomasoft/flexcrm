import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuthFlow } from '~/features/auth/composables/useAuthFlow'

const { session, shell, push } = vi.hoisted(() => ({
  session: {
    isAuthenticated: true,
    activeAccountId: null as string | null,
    login: vi.fn().mockResolvedValue({ requiresTwoFactor: false, accounts: [] }),
    verifyTwoFactor: vi.fn().mockResolvedValue({ accounts: [] }),
  },
  shell: { fetchBootstrap: vi.fn(), defaultRoute: '/work' },
  push: vi.fn(),
}))

vi.mock('~/stores/session.store', () => ({ useSessionStore: () => session }))
vi.mock('~/stores/shell.store', () => ({ useShellStore: () => shell }))
vi.mock('vue-router', () => ({
  useRoute: () => ({ query: {} }),
  useRouter: () => ({ push }),
}))

describe('First login after email verification', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    session.activeAccountId = null
  })

  it('enters the storefront without trying to bootstrap an unassigned CRM', async () => {
    await useAuthFlow().submitLogin('owner@example.test', 'long-test-password')
    expect(push).toHaveBeenCalledWith('/storefront')
    expect(shell.fetchBootstrap).not.toHaveBeenCalled()
  })

  it('also handles a verified second factor for an accountless identity', async () => {
    await useAuthFlow().submitTwoFactor('123456', false)
    expect(push).toHaveBeenCalledWith('/storefront')
    expect(shell.fetchBootstrap).not.toHaveBeenCalled()
  })

  it('preserves the regular workspace route when the identity has an active CRM', async () => {
    session.activeAccountId = 'account'
    await useAuthFlow().submitLogin('owner@example.test', 'long-test-password')
    expect(push).toHaveBeenCalledWith('/work')
    expect(shell.fetchBootstrap).toHaveBeenCalledWith(true)
  })
})
