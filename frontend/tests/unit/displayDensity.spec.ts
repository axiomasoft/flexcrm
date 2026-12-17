import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, ref } from 'vue'
import { useDisplayDensity, type DisplayDensityScope } from '../../app/composables/useDisplayDensity'

const north = { accountId: 'account-a', companyId: 'north', userId: 'anna', roleId: 'manager' }
const south = { ...north, companyId: 'south' }
const keyFor = ({ accountId, companyId, userId, roleId }: DisplayDensityScope) =>
  'flexcrm.display-density.v1:' + JSON.stringify([accountId, companyId, userId, roleId])

beforeEach(() => {
  const entries = new Map<string, string>()
  vi.stubGlobal('localStorage', {
    get length() { return entries.size },
    getItem: vi.fn((key: string) => entries.get(key) ?? null),
    setItem: vi.fn((key: string, value: string) => { entries.set(key, value) }),
  })
})

afterEach(() => {
  vi.unstubAllGlobals()
  document.documentElement.removeAttribute('data-theme')
})

describe('display density', () => {
  it.each(['light', 'dark'])('isolates verified preferences in %s theme', (theme) => {
    document.documentElement.dataset.theme = theme
    window.localStorage.setItem(keyFor(north), 'compact')
    const verifiedScope = ref<DisplayDensityScope | null>(null)
    const effects = effectScope()
    try {
      const { density, setDensity } = effects.run(() => useDisplayDensity(verifiedScope))!

      expect(density.value).toBe('comfortable')
      setDensity('compact')
      expect(window.localStorage.length).toBe(1)

      verifiedScope.value = north
      expect(density.value).toBe('compact')
      verifiedScope.value = null
      expect(density.value).toBe('comfortable')
      verifiedScope.value = south
      expect(density.value).toBe('comfortable')
      setDensity('compact')
      expect(window.localStorage.getItem(keyFor(south))).toBe('compact')

      for (const other of [
        { ...south, accountId: 'account-b' },
        { ...south, userId: 'boris' },
        { ...south, roleId: 'reader' },
      ]) {
        verifiedScope.value = other
        expect(density.value).toBe('comfortable')
      }
      verifiedScope.value = north
      expect(density.value).toBe('compact')
      expect(document.documentElement.dataset.theme).toBe(theme)
    } finally {
      effects.stop()
    }
  })

  it('falls back for denied storage and invalid stored values', () => {
    const verifiedScope = ref(north)
    window.localStorage.setItem(keyFor(north), 'v0-invalid')
    const effects = effectScope()
    try {
      const { density, setDensity } = effects.run(() => useDisplayDensity(verifiedScope))!
      expect(density.value).toBe('comfortable')
      setDensity('compact')
      expect(density.value).toBe('compact')

      const denied = () => { throw new DOMException('Denied', 'SecurityError') }
      vi.mocked(window.localStorage.setItem).mockImplementation(denied)
      setDensity('compact')
      expect(density.value).toBe('comfortable')
      vi.mocked(window.localStorage.getItem).mockImplementation(denied)
      verifiedScope.value = south
      expect(density.value).toBe('comfortable')
    } finally {
      effects.stop()
    }
  })
})
