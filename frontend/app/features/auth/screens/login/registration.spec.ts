import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuthFlow } from './useAuthFlow'

const { session, shell, replace } = vi.hoisted(() => ({
  session: {
    isAuthenticated: true,
    activeAccountId: null as string | null,
    login: vi.fn().mockResolvedValue({ requiresTwoFactor: false, accounts: [] }),
    verifyTwoFactor: vi.fn().mockResolvedValue({ accounts: [] }),
  },
  shell: { fetchBootstrap: vi.fn(), defaultRoute: '/work' },
  replace: vi.fn(),
}))

vi.mock('~/stores/session.store', () => ({ useSessionStore: () => session }))
vi.mock('~/stores/shell.store', () => ({ useShellStore: () => shell }))
vi.mock('vue-router', () => ({
  useRoute: () => ({ query: {} }),
  useRouter: () => ({ replace }),
}))

describe('First login after email verification', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    session.activeAccountId = null
  })

  it('offers the storefront without trying to bootstrap an unassigned CRM', async () => {
    const flow = useAuthFlow()
    await flow.submitLogin('owner@example.test', 'long-test-password')
    expect(flow.step.value).toBe('select-account')
    expect(flow.pendingAccounts.value).toEqual([])
    expect(replace).not.toHaveBeenCalled()
    expect(shell.fetchBootstrap).not.toHaveBeenCalled()
  })

  it('also handles a verified second factor for an accountless identity', async () => {
    const flow = useAuthFlow()
    flow.goToStep('two-factor')
    await flow.submitTwoFactor('123456', false)
    expect(flow.step.value).toBe('select-account')
    expect(flow.pendingAccounts.value).toEqual([])
    expect(replace).not.toHaveBeenCalled()
    expect(shell.fetchBootstrap).not.toHaveBeenCalled()
  })

  it('preserves the regular workspace route when the identity has an active CRM', async () => {
    session.activeAccountId = 'account'
    session.login.mockResolvedValueOnce({ requiresTwoFactor: false, accounts: [{ account_id: 'account' }] })
    await useAuthFlow().submitLogin('owner@example.test', 'long-test-password')
    expect(replace).toHaveBeenCalledWith('/work')
    expect(shell.fetchBootstrap).toHaveBeenCalledWith(true)
  })
})
