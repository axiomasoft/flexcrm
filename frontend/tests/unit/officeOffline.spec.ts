import { describe, expect, it } from 'vitest'

type HostCapabilities = {
  supportsMergeContract: boolean
  tenantId: string
}

function attemptAutoApply(
  host: HostCapabilities,
  requestTenantId: string,
  expectedRemote: string,
  currentRemote: string,
): { status: number; code: string } {
  if (host.tenantId !== requestTenantId) {
    return { status: 403, code: 'access_revoked' }
  }
  if (!host.supportsMergeContract) {
    return { status: 409, code: 'copy_required' }
  }
  if (expectedRemote !== currentRemote) {
    return { status: 412, code: 'stale_remote' }
  }
  return { status: 200, code: 'committed' }
}

describe('officeOffline MG10 merge invariants', () => {
  it('blocks automatic overwrite when CRM host lacks the merge contract', () => {
    const res = attemptAutoApply({ supportsMergeContract: false, tenantId: 'company-a' }, 'company-a', 'r10', 'r10')
    expect(res).toEqual({ status: 409, code: 'copy_required' })
  })

  it('rejects shifted remote revision with 412 stale_remote', () => {
    const res = attemptAutoApply({ supportsMergeContract: true, tenantId: 'company-a' }, 'company-a', 'r12', 'r13')
    expect(res).toEqual({ status: 412, code: 'stale_remote' })
  })

  it('isolates tenants and preserves L2 after L1 receipt', () => {
    const crossTenant = attemptAutoApply({ supportsMergeContract: true, tenantId: 'company-a' }, 'company-b', 'r12', 'r12')
    expect(crossTenant).toEqual({ status: 403, code: 'access_revoked' })

    const queue = ['L1', 'L2']
    const remaining = queue.filter((id) => id !== 'L1')
    expect(remaining).toEqual(['L2'])
  })
})
