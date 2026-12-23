import { afterEach, describe, expect, it, vi } from 'vitest'
import { createDriveAdapter } from '~/features/drive/driveAdapter'

vi.mock('~/core/api/clientSingleton', () => ({
  contextSignal: () => new AbortController().signal,
  getRuntimeConfigSnapshot: () => ({ apiBaseUrl: 'http://localhost:8088' }),
}))
vi.mock('~/stores/session.store', () => ({
  useSessionStore: () => ({
    contextEpoch: 1,
    contextHeaders: { companyId: 'company', activeRoleId: 'role' },
    activeCompanyId: 'company',
    activeRoleId: 'role',
    ensureAssertion: async () => 'test',
  }),
}))

const node = '00000000-0000-4000-8000-000000000001'
const revision = '00000000-0000-4000-8000-000000000002'

function setup(status: number) {
  vi.stubGlobal('fetch', vi.fn(async () => Response.json({}, { status })))
  const onDenied = vi.fn()
  const onHistoryDenied = vi.fn(async () => {})
  const { client, historyEdits } = createDriveAdapter({ signal: new AbortController().signal, onDenied, onHistoryDenied })
  return { client, historyEdits, onDenied, onHistoryDenied }
}

describe('Document history access', () => {
  afterEach(() => vi.unstubAllGlobals())

  it.each([403, 404, 410])('revalidates document access for a %i on history only', async status => {
    const { client, historyEdits, onDenied, onHistoryDenied } = setup(status)
    await expect(client.documents.revision(node, revision)).rejects.toBeDefined()
    await expect(client.documents.revisions(node)).rejects.toBeDefined()
    await expect(historyEdits(node, revision)).rejects.toBeDefined()
    expect(onHistoryDenied).toHaveBeenCalledTimes(3)
    expect(onDenied).not.toHaveBeenCalled()
    await expect(client.nodes.get(node)).rejects.toBeDefined()
    expect(onDenied).toHaveBeenCalledOnce()
  })

  it('still closes the editor on loss of the authenticated session', async () => {
    const { client, onDenied, onHistoryDenied } = setup(401)
    await expect(client.documents.revision(node, revision)).rejects.toBeDefined()
    expect(onHistoryDenied).not.toHaveBeenCalled()
    expect(onDenied).toHaveBeenCalledOnce()
  })
})
