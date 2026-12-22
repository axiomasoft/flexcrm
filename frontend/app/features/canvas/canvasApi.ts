import { getRuntimeConfigSnapshot } from '~/core/api/clientSingleton'
import type { useSessionStore } from '~/stores/session.store'
import type { CanvasRequest } from './scene'

// The Drive adapter's URL allowlist excludes /docs/scenes and CRM.
export function canvasRequest(session: ReturnType<typeof useSessionStore>, lifetime: AbortSignal): CanvasRequest {
  const scope = session.contextHeaders
  const owner = JSON.stringify(session.queryScope)
  const base = getRuntimeConfigSnapshot().apiBaseUrl.replace(/\/+$/, '')
  const signal = AbortSignal.any([scope.signal, lifetime])
  return async (path, init = {}) => {
    const headers = new Headers(init.headers)
    async function send(refresh = false) {
      signal.throwIfAborted()
      if (!scope.companyId || !scope.activeRoleId || !session.identity || owner !== JSON.stringify(session.queryScope))
        throw new Error('Рабочая область недоступна')
      const assertion = await session.ensureAssertion(refresh)
      signal.throwIfAborted()
      if (!assertion || owner !== JSON.stringify(session.queryScope)) return new Response(null, { status: 401 })
      headers.set('Authorization', `Bearer ${assertion}`)
      headers.set('FlexCrm-Company-Id', scope.companyId)
      headers.set('FlexCrm-Active-Role', scope.activeRoleId)
      headers.set('Accept', 'application/json')
      return fetch(base + path, { ...init, headers, signal, cache: 'no-store', credentials: 'include', redirect: 'error' })
    }
    let response = await send()
    if (response.status === 401 && (init.method ?? 'GET') === 'GET') response = await send(true)
    signal.throwIfAborted()
    if (owner !== JSON.stringify(session.queryScope)) throw new Error('Рабочая область изменилась')
    return response
  }
}

export interface Destination {
  id: string
  name: string
}

export async function loadDrives(request: CanvasRequest) {
  const drives: Destination[] = []
  let cursor = ''
  do {
    const response = await request('/api/v1/drives?' + new URLSearchParams({ per_page: '100', ...(cursor ? { cursor } : {}) }))
    if (!response.ok) throw new Error('Диск недоступен')
    const page = await response.json()
    drives.push(...page.data.filter((drive: { status: string }) => drive.status === 'active'))
    cursor = page.meta?.next_cursor
  } while (cursor)
  return drives
}

export async function loadFolders(request: CanvasRequest, driveId: string, parentId?: string) {
  const folders: Destination[] = []
  let cursor = ''
  do {
    const params = new URLSearchParams({ driveId, kind: 'folder' })
    if (parentId) params.set('parentId', parentId)
    if (cursor) params.set('cursor', cursor)
    const response = await request('/api/v1/files/drive-page?' + params)
    if (!response.ok) throw new Error('Папка недоступна')
    const page = await response.json()
    for (const item of page.items) {
      if (item.kind === 'folder' && item.abilities?.view) folders.push({ id: item.id, name: item.name })
    }
    cursor = page.nextCursor
  } while (cursor)
  return folders
}

export async function createCanvasDocument(request: CanvasRequest, draft: {
  id: string; driveId?: string; parentId?: string | null; title: string
}) {
  // A blank server head avoids generating a second set of template object IDs.
  const response = await request('/api/v1/docs/scenes', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Idempotency-Key': draft.id },
    body: JSON.stringify({
      driveId: draft.driveId, parentId: draft.parentId ?? null, name: draft.title,
      templateId: 'blank', schemaVersion: 1,
    }),
  })
  if (!response.ok) throw new Error(`Не удалось создать доску на диске (${response.status}).`)
  const payload = await response.json().catch(() => null)
  const created = payload?.data ?? payload ?? {}
  const id = created.nodeId ?? created.id
  const etag = created.etag ?? response.headers.get('ETag')
  if (typeof id !== 'string' || !id.trim() || typeof etag !== 'string' || !etag.trim() ||
      created.abilities?.view === false || created.abilities?.edit === false)
    throw new Error('Сервер не подтвердил создание доступной для записи доски.')
  return { id, etag }
}
