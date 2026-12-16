const prefix = 'flexcrm.draft.v1:'
export const lifetime = 24 * 60 * 60 * 1000

export function draftKey(user: string, context: readonly unknown[], entity: readonly string[]) {
  return prefix + encodeURIComponent(user) + ':' + JSON.stringify([...context, ...entity])
}

export function readRecord(store: Storage, key: string): string | null {
  const raw = store.getItem(key)
  if (raw === null) return null
  try {
    const record = JSON.parse(raw)
    if (
      typeof record.expires === 'number' &&
      record.expires > Date.now() &&
      record.expires <= Date.now() + lifetime &&
      typeof record.value === 'string'
    ) {
      return record.value
    }
  } catch {
    // Drop corrupt or incompatible records.
  }
  store.removeItem(key)
  return null
}

export function cleanDrafts(logoutUser?: string) {
  for (const name of ['localStorage', 'sessionStorage'] as const) {
    try {
      const storage = window[name]
      for (let i = storage.length - 1; i >= 0; i--) {
        const key = storage.key(i)
        if (!key?.startsWith(prefix)) continue
        if (logoutUser && key.startsWith(prefix + encodeURIComponent(logoutUser) + ':')) {
          storage.removeItem(key)
        } else {
          readRecord(storage, key)
        }
      }
    } catch {
      // Storage may be disabled. Never block logout.
    }
  }
}
