// @vitest-environment node
import { createPinia, setActivePinia } from 'pinia'
import { QueryClient } from '@tanstack/vue-query'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { setApiRuntime } from '~/core/api/clientSingleton'
import { createHttpTransport } from '~/core/api/httpClient'
import { createMockTransport } from '~/core/api/mockTransport'
import { DEFAULT_RUNTIME_CONFIG as config } from '~/core/config/runtimeConfig'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

describe('workspace query isolation', () => {
  beforeEach(() => setActivePinia(createPinia()))

  it('partitions keys and aborts in-flight reads when a role change succeeds', async () => {
    const api = createMockTransport()
    const queryClient = new QueryClient()
    setApiRuntime({ api, config, queryClient })
    const session = useSessionStore()
    session.activeCompanyId = 'c'
    session.activeRoleId = 'old'
    const key = session.queryScope
    queryClient.setQueryData([...key, 'cached'], 'old data')
    let request: AbortSignal | undefined
    const pending = queryClient.fetchQuery({
      queryKey: [...key, 'pending'],
      queryFn: ({ signal }) => {
        request = signal
        return new Promise(() => {})
      },
    })
    const cancelled = expect(pending).rejects.toThrow()
    vi.spyOn(api, 'switchRole').mockRejectedValueOnce(new Error('Rejected'))
    await expect(session.switchRole('c', 'invalid')).rejects.toThrow('Rejected')
    expect(request?.aborted).toBe(false)
    expect(queryClient.getQueryData([...key, 'cached'])).toBe('old data')
    await session.switchRole('c', 'new')
    await cancelled
    expect(request?.aborted).toBe(true)
    expect(queryClient.getQueryCache().getAll()).toHaveLength(0)
    expect(session.queryScope).not.toEqual(key)
    const current = session.queryScope
    session.activeCompanyId = 'other'
    expect(session.queryScope).not.toEqual(current)
  })

  it('does not publish an old bootstrap after a switch', async () => {
    const api = createMockTransport()
    setApiRuntime({ api, config })
    const shell = useShellStore()
    await api.login({ email: 'demo@flexcrm.ru', password: 'valid-password', device_name: 'Vitest' })
    const pending = shell.fetchBootstrap()
    useSessionStore().invalidateContext()
    await expect(pending).rejects.toThrow('Рабочая область изменилась')
    expect(shell.bootstrap).toBeNull()
  })

  it('forwards cancellation all the way to fetch', async () => {
    const transport = createHttpTransport({
      config: { ...config, apiMode: 'live', localWorkspace: true },
    })
    const fetch = vi.spyOn(globalThis, 'fetch').mockResolvedValue(Response.json({}))
    try {
      const { signal } = new AbortController()
      await transport.workspace!({ companyId: 'c', activeRoleId: 'r' }, '', undefined, signal)
      expect(fetch.mock.calls[0]?.[1]?.signal).toBe(signal)
    } finally {
      fetch.mockRestore()
    }
  })
})
