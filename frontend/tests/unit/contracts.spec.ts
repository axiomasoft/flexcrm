import * as v from 'valibot'
import { describe, expect, it } from 'vitest'
import { createMockTransport } from '~/core/api/mockTransport'
import { LoginResponseSchema } from '~/core/contracts/auth.contracts'
import { ShellBootstrapSchema } from '~/core/contracts/shell.contracts'

describe('Backend API Valibot contracts', () => {
  it('validates mock ShellBootstrap payload end-to-end', async () => {
    const mock = createMockTransport('buro-sever')
    const loginRes = await mock.login({
      email: 'demo@flexcrm.ru',
      password: 'secret-password',
      device_name: 'Vitest',
    })
    expect(v.parse(LoginResponseSchema, loginRes)).toBeTruthy()

    const bootstrap = await mock.fetchShellBootstrap()
    const parsed = v.parse(ShellBootstrapSchema, bootstrap)
    expect(parsed.tenant.slug).toBe('buro-sever')
    expect(parsed.navigation.sidebar.length).toBeGreaterThan(3)
  })

  it('rejects malformed bootstrap payload fail-closed', () => {
    const res = v.safeParse(ShellBootstrapSchema, {
      schema_version: 'ui-bootstrap/v1',
      tenant: { account_id: '1' },
    })
    expect(res.success).toBe(false)
  })
})
