import { readonly, ref, toValue, watch, type MaybeRefOrGetter } from 'vue'

export type DisplayDensity = 'comfortable' | 'compact'

export interface DisplayDensityScope {
  accountId: string
  companyId: string
  userId: string
  roleId: string
}

const defaultDensity: DisplayDensity = 'comfortable'
const storagePrefix = 'flexcrm.display-density.v1:'

export function useDisplayDensity(
  verifiedScope: MaybeRefOrGetter<DisplayDensityScope | null>,
) {
  function storageKey() {
    const scope = toValue(verifiedScope)
    if (!scope) return null

    const parts = [scope.accountId, scope.companyId, scope.userId, scope.roleId]
    return parts.every(Boolean) ? storagePrefix + JSON.stringify(parts) : null
  }

  const density = ref<DisplayDensity>(defaultDensity)

  watch(storageKey, (key) => {
    density.value = defaultDensity
    if (!key || typeof window === 'undefined') return

    try {
      if (window.localStorage.getItem(key) === 'compact') density.value = 'compact'
    } catch {
      // The display defaults to comfortable when storage is unavailable.
    }
  }, { immediate: true, flush: 'sync' })

  function setDensity(value: DisplayDensity) {
    const key = storageKey()
    if (!key || typeof window === 'undefined') return

    try {
      window.localStorage.setItem(key, value)
      density.value = value
    } catch {
      density.value = defaultDensity
    }
  }

  return { density: readonly(density), setDensity }
}
