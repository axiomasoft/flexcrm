// @vitest-environment node
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useDriveLink } from '~/composables/useDriveLink'
import { setApiRuntime } from '~/core/api/clientSingleton'
import { createMockTransport } from '~/core/api/mockTransport'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

describe('workspace and company links', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
  })

  async function setup() {
    const api = createMockTransport('buro-sever')
    setApiRuntime({ api, config: DEFAULT_RUNTIME_CONFIG })
    const session = useSessionStore()
    const shell = useShellStore()
    await session.login({
      email: 'demo@flexcrm.ru',
      password: 'secret-password',
      device_name: 'Vitest',
    })
    const boot = (await shell.fetchBootstrap())!
    return { api, session, shell, boot }
  }

  it('switches accounts and rebuilds the disk URL in the new context', async () => {
    const { session, shell } = await setup()
    const link = useDriveLink()
    const other = session.accounts.find(
      (account) => account.account_id !== session.activeAccountId,
    )!
    expect(await shell.selectWorkspace(other.account_id)).toBe(true)
    expect(link('folder-id', 'document-id')).toEqual({
      path: '/drive/files',
      query: {
        workspace: other.account_id,
        company: other.last_company_id,
        folder: 'folder-id',
        document: 'document-id',
      },
    })
  })

  it('limits company switching to verified memberships and keeps the selected company on assertion refresh', async () => {
    const { api, session, shell, boot } = await setup()
    const account = boot.tenant.account_id
    const fetch = vi.spyOn(api, 'fetchShellBootstrap')
    expect(await shell.selectWorkspace('absent')).toBe(false)
    expect(await shell.selectWorkspace(account, 'absent')).toBe(false)
    expect(fetch).not.toHaveBeenCalled()
    const branch = { company_id: 'branch', name: 'Филиал' }
    shell.bootstrap!.context.companies.push(branch)
    fetch.mockResolvedValueOnce({
      ...boot,
      context: { ...boot.context, company_id: branch.company_id, company_name: branch.name },
    })
    expect(await shell.selectWorkspace(account, 'branch')).toBe(true)
    expect(fetch).toHaveBeenCalledWith({ companyId: 'branch', activeRoleId: null })
    await session.ensureAssertion(true)
    expect(useDriveLink()().query.company).toBe('branch')
  })
})
