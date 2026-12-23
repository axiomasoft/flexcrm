import { describe, expect, it } from 'vitest'

type TenantReleaseState = {
  tenantId: string
  nodeId: string
  pinnedTotal: number
  liveTotal: number
  role: 'reviewer' | 'viewer' | 'revoked'
  releases: string[]
  comments: Array<{ id: string; internal: boolean; text: string }>
}

function canIssueRelease(state: TenantReleaseState, requestedTenant: string): boolean {
  return state.tenantId === requestedTenant && state.role === 'reviewer' && state.releases.length === 0
}

function recordConfirmation(
  receipts: Map<string, string>,
  eventId: string,
  releaseId: string,
): string {
  const existing = receipts.get(eventId)
  if (existing !== undefined) return existing
  receipts.set(eventId, releaseId)
  return releaseId
}

describe('officeRelease acceptance invariants', () => {
  it('isolates two tenants sharing the same local nodeId', () => {
    const tenantA: TenantReleaseState = {
      tenantId: 'company-a',
      nodeId: 'r17',
      pinnedTotal: 240,
      liveTotal: 360,
      role: 'reviewer',
      releases: ['pdf-v1'],
      comments: [
        { id: 'c1', internal: false, text: 'Итог закреплён: 240, живой пересчёт: 360 (+120)' },
        { id: 'c2', internal: true, text: 'Внутреннее замечание' },
      ],
    }
    const tenantB: TenantReleaseState = {
      tenantId: 'company-b',
      nodeId: 'r17',
      pinnedTotal: 0,
      liveTotal: 0,
      role: 'viewer',
      releases: [],
      comments: [],
    }

    expect(tenantA.nodeId).toBe(tenantB.nodeId)
    expect(canIssueRelease(tenantA, 'company-b')).toBe(false)
    expect(canIssueRelease(tenantB, 'company-b')).toBe(false)
    expect(tenantB.releases).toHaveLength(0)

    const publicComments = tenantA.comments.filter((c) => !c.internal)
    expect(publicComments).toHaveLength(1)
    expect(publicComments[0].text).toContain('240')
    expect(publicComments[0].text).toContain('360')
  })

  it('prevents duplicate release and comment receipts on retry after lost ACK', () => {
    const receipts = new Map<string, string>()
    const first = recordConfirmation(receipts, 'confirm-1', 'pdf-v1')
    const retry = recordConfirmation(receipts, 'confirm-1', 'pdf-v2')

    expect(first).toBe('pdf-v1')
    expect(retry).toBe('pdf-v1')
    expect(receipts.size).toBe(1)
  })

  it('blocks a second release after reviewer role downgrade or revocation', () => {
    const state: TenantReleaseState = {
      tenantId: 'company-a',
      nodeId: 'r17',
      pinnedTotal: 240,
      liveTotal: 360,
      role: 'revoked',
      releases: ['pdf-v1'],
      comments: [],
    }

    expect(canIssueRelease(state, 'company-a')).toBe(false)
    expect(state.releases).toEqual(['pdf-v1'])
  })
})
