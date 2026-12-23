import { describe, expect, it } from 'vitest'
import { isDriveDenied } from '../../app/features/drive/driveAdapter'

describe('officeHost contract parity', () => {
  it('treats 401, 403, 404 and 410 as denied access for UI action revocation', () => {
    for (const status of [401, 403, 404, 410]) {
      expect(isDriveDenied({ status })).toBe(true)
    }
    for (const status of [200, 409, 422, 500, 503]) {
      expect(isDriveDenied({ status })).toBe(false)
    }
  })

  it('rejects non-object and missing status values safely', () => {
    expect(isDriveDenied(null)).toBe(false)
    expect(isDriveDenied(undefined)).toBe(false)
    expect(isDriveDenied({})).toBe(false)
    expect(isDriveDenied('403')).toBe(false)
  })
})
