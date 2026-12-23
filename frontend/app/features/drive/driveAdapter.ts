import type { DocumentChatClient } from '@vaulter/ai-vue'
import { createVaulterClient, type Node, type ResumableUpload, type StartUploadOptions } from '@vaulter/vue'
import { contextSignal, getApiClient, getRuntimeConfigSnapshot } from '~/core/api/clientSingleton'
import { useSessionStore } from '~/stores/session.store'

export type ProjectDriveSummary = { id: string; name: string }
export type DriveSummary = { id: string; name: string; profile: string; status: string }
export type DrivePage = { breadcrumbs: { id: string; name: string }[]; items: Node[]; total: number; nextCursor: string | null }
export type RecentPage = { items: (Node & { openedAt: string })[]; nextCursor: string | null }
export type DrivePageRequest = {
  driveId: string
  parentId?: string | null
  q?: string
  kind?: string
  cursor?: string | null
  limit?: number
  sort?: 'name' | 'modified'
  starred?: boolean
}

function parameters(values: Record<string, unknown>) {
  const query = new URLSearchParams()
  for (const [key, value] of Object.entries(values)) {
    if (value !== null && value !== undefined && value !== '' && value !== false)
      query.set(key, value === true ? '1' : String(value))
  }
  return query.toString()
}

export function isDriveDenied(error: unknown) {
  return typeof error === 'object' && error !== null && 'status' in error &&
    typeof error.status === 'number' && [401, 403, 404, 410].includes(error.status)
}

function waitForDrivePage(signal: AbortSignal) {
  signal.throwIfAborted()
  return new Promise<void>((resolve, reject) => {
    const timer = setTimeout(() => {
      signal.removeEventListener('abort', abort)
      resolve()
    }, 1000)
    function abort() {
      clearTimeout(timer)
      reject(signal.reason)
    }
    signal.addEventListener('abort', abort, { once: true })
  })
}

export function createDriveAdapter(options?: {
  signal: AbortSignal
  onDenied: () => void
  onHistoryDenied?: () => Promise<void>
}) {
  const session = useSessionStore()
  const owner = session.contextEpoch
  const scope = session.contextHeaders
  const retired = options ? AbortSignal.any([contextSignal(), options.signal]) : contextSignal()
  const base = getRuntimeConfigSnapshot().apiBaseUrl.replace(/\/+$/, '')
  const origin = new URL(base || window.location.origin, window.location.origin).origin
  const apiUrl = (path: string) => `${base}${path}`
  function assertCurrent() {
    retired.throwIfAborted()
    if (session.contextEpoch !== owner || session.activeCompanyId !== scope.companyId ||
      session.activeRoleId !== scope.activeRoleId || !scope.companyId || !scope.activeRoleId)
      throw new Error('Рабочая область изменилась')
  }
  const authenticatedFetch: typeof fetch = async (input, init = {}) => {
    assertCurrent()
    const target = new URL(input instanceof Request ? input.url : String(input), window.location.origin)
    if (target.origin !== origin || !/^\/api\/(?:v1\/(?:files(?:\/|$)|drives$|(?:docs|sheets)\/[0-9a-f-]{36}\/)|vaulter\/v1\/)/.test(target.pathname))
      throw new Error('Некорректный адрес диска')
    const headers = new Headers(input instanceof Request ? input.headers : undefined)
    new Headers(init.headers).forEach((value, key) => headers.set(key, value))
    headers.set('FlexCrm-Company-Id', scope.companyId!)
    headers.set('FlexCrm-Active-Role', scope.activeRoleId!)
    const signal = init.signal ? AbortSignal.any([retired, init.signal]) : retired
    async function send(refresh = false) {
      const assertion = await session.ensureAssertion(refresh)
      assertCurrent()
      signal.throwIfAborted()
      if (!assertion) {
        options?.onDenied()
        throw Object.assign(new Error('Сессия истекла'), { status: 401 })
      }
      headers.set('Authorization', `Bearer ${assertion}`)
      return fetch(input, { ...init, headers, signal, cache: 'no-store', credentials: 'include', redirect: 'error' })
    }
    const method = init.method ?? (input instanceof Request ? input.method : 'GET')
    let response = await send()
    if (response.status === 401 && (method === 'GET' || method === 'HEAD')) response = await send(true)
    if (method === 'GET' && target.pathname === '/api/v1/files/drive-page' &&
      response.status === 503 && response.headers.get('Retry-After') === '1') {
      await response.body?.cancel()
      await waitForDrivePage(signal)
      assertCurrent()
      signal.throwIfAborted()
      response = await send()
    }
    assertCurrent()
    signal.throwIfAborted()
    // The host projects error_code, while the Vaulter client reads code.
    if (response.status === 409 && method === 'POST' && /^\/api\/vaulter\/v1\/files\/[^/]+\/revisions$/.test(target.pathname)) {
      const problem = await response.clone().json().catch(() => null)
      assertCurrent()
      if (problem?.error_code === 'files.upload_completion_in_progress') {
        throw Object.assign(new Error('Загрузка ещё завершается'), { status: 409, code: 'upload_completion_in_progress' })
      }
    }
    if (options && isDriveDenied(response)) {
      // A revision can be restricted or pruned while the head is still readable.
      if (options.onHistoryDenied && method === 'GET' && response.status !== 401 &&
          (/^\/api\/vaulter\/v1\/documents\/[0-9a-f-]{36}\/revisions(?:\/[0-9a-f-]{36})?$/.test(target.pathname)
            || /^\/api\/v1\/docs\/[0-9a-f-]{36}\/(?:history-edits|revision-pins)$/.test(target.pathname))) {
        await options.onHistoryDenied()
        assertCurrent()
      } else {
        options.onDenied()
      }
    }
    return response
  }
  const vaulter = { baseUrl: apiUrl('/api/vaulter/v1'), fetch: authenticatedFetch }
  const client = createVaulterClient(vaulter)

  async function request(path: string, init?: RequestInit) {
    const response = await authenticatedFetch(apiUrl(path), init)
    if (!response.ok) {
      const problem = await response.json().catch(() => null)
      assertCurrent()
      const message = !isDriveDenied(response) && typeof problem?.title === 'string'
        ? problem.title : `Действие недоступно (${response.status})`
      throw Object.assign(new Error(message), { status: response.status })
    }
    return response
  }
  async function json<T>(path: string, init?: RequestInit): Promise<T> {
    const result = await (await request(path, init)).json() as T
    assertCurrent()
    return result
  }

  function upload(driveId: string, file: Blob, options: StartUploadOptions = {}): ResumableUpload {
    const cancellation = new AbortController()
    const signal = cancellation.signal
    const key = crypto.randomUUID()
    const chunkSize = Math.min(5 * 1024 * 1024, Math.max(1, options.chunkSize ?? 1024 * 1024))
    let location: string | undefined
    let sent = 0
    let finished: Node | undefined
    const offset = (response: Response) => {
      const value = Number(response.headers.get('Upload-Offset'))
      if (!response.headers.has('Upload-Offset') || !Number.isSafeInteger(value) || value < 0 || value > file.size)
        throw new Error('Не удалось сверить загрузку')
      return value
    }
    return {
      async start() {
        signal.throwIfAborted()
        assertCurrent()
        if (finished) return finished
        if (!location) {
          const response = await request('/api/v1/files/uploads/tus', {
            method: 'POST', signal,
            headers: { 'Content-Type': 'application/json', 'Tus-Resumable': '1.0.0', 'Upload-Length': String(file.size) },
            body: JSON.stringify({ driveId, parentId: options.parentId ?? null,
              name: options.name ?? (file instanceof File ? file.name : undefined), mimeType: options.mimeType ?? (file.type || undefined) }),
          })
          const url = response.headers.get('Location')
          if (!url || !/^\/api\/v1\/files\/uploads\/tus\/[0-9a-f-]{36}$/.test(url))
            throw new Error('Не удалось открыть загрузку')
          location = url
          sent = offset(response)
        } else if (sent < file.size) {
          sent = offset(await request(location, { method: 'HEAD', signal, headers: { 'Tus-Resumable': '1.0.0' } }))
        }
        while (sent < file.size) {
          signal.throwIfAborted()
          const end = Math.min(file.size, sent + chunkSize)
          const response = await request(location, { method: 'PATCH', signal,
            headers: { 'Tus-Resumable': '1.0.0', 'Upload-Offset': String(sent), 'Content-Type': 'application/offset+octet-stream' },
            body: file.slice(sent, end),
          })
          const next = offset(response)
          if (next !== end) throw new Error('Смещение загрузки изменилось')
          sent = next
          options.onProgress?.(sent, file.size)
        }
        signal.throwIfAborted()
        const receipt = await json<{ node_id: string; revision_id: string }>('/api/v1/files/uploads/complete', {
          method: 'POST', signal, headers: { 'Content-Type': 'application/json', 'Idempotency-Key': key },
          body: JSON.stringify({ uploadId: location.split('/').at(-1) }),
        })
        finished = await client.nodes.get(receipt.node_id)
        return finished
      },
      async abort() {
        cancellation.abort()
      },
    }
  }
  client.uploads.start = upload
  client.files.upload = (drive, file, options) => upload(drive, file, options).start()

  return {
    client,
    signal: retired,
    async artifact(nodeId: string, jobId: string) {
      const file = await request('/api/v1/docs/' + encodeURIComponent(nodeId) + '/docx/jobs/' + encodeURIComponent(jobId) + '/artifact')
      const data = await file.blob()
      assertCurrent()
      return data
    },
    assertCurrent,
    json,
    forMutation: (key: string) => createVaulterClient({ ...vaulter, headers: { 'Idempotency-Key': key } }),
    async drives(signal?: AbortSignal): Promise<DriveSummary[]> {
      const results: DriveSummary[] = []
      let cursor: string | null = null
      do {
        const page: { data: DriveSummary[]; meta: { next_cursor: string | null } } = await json(
          `/api/v1/drives?${parameters({ per_page: 100, cursor })}`, { signal },
        )
        results.push(...page.data)
        cursor = page.meta.next_cursor
      } while (cursor)
      return results
    },
    async createDrive(input: { name: string; profile?: 'company' | 'personal' }, key: string): Promise<DriveSummary> {
      const receipt = await json<{ data: DriveSummary }>('/api/v1/drives', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Idempotency-Key': key },
        body: JSON.stringify(input),
      })
      return receipt.data
    },
    async projects(signal?: AbortSignal): Promise<ProjectDriveSummary[]> {
      const call = getApiClient().call
      if (!call) return []
      const result: ProjectDriveSummary[] = []
      let after: string | undefined
      do {
        assertCurrent()
        const { data } = await call('projects.project.list', { after }, scope, signal)
        assertCurrent()
        for (const project of data) {
          if (project.company_id === scope.companyId && project.status === 'active' && !project.fence_pending
            && project.provisioning_state === 'ready' && project.resources?.drive === 'ready'
            && project.capabilities?.includes('files') && project.drive_id && project.name) {
            result.push({ id: project.drive_id, name: project.name })
          }
        }
        after = data.length === 100 ? data.at(-1)?.id : undefined
      } while (after)
      return result
    },
    page: (input: DrivePageRequest, signal?: AbortSignal) => json<DrivePage>(`/api/v1/files/drive-page?${parameters(input)}`, { signal }),
    recent: (driveId?: string | null, cursor?: string | null, signal?: AbortSignal) => json<RecentPage>(`/api/v1/files/recent?${parameters({ driveId, cursor, limit: 50 })}`, { signal }),
    async changeStar(node: Node, starred: boolean, key: string): Promise<Node> {
      const receipt = await json<{ data: Node }>(`/api/vaulter/v1/nodes/${node.id}/star`, {
        method: starred ? 'PUT' : 'DELETE', headers: { 'Idempotency-Key': key },
      })
      if (receipt.data.id !== node.id || receipt.data.viewer?.starred !== starred)
        throw new Error('Получена некорректная квитанция')
      return receipt.data
    },
    async recordView(node: Node) {
      await request(`/api/v1/files/nodes/${node.id}/record-view`, {
        method: 'POST', headers: { 'Content-Type': 'application/json', 'Idempotency-Key': crypto.randomUUID() },
        body: JSON.stringify({ revisionId: node.file?.revision_id ?? undefined }),
      })
    },
    async markRevisionSeen(nodeId: string, revisionId: string) {
      await request(`/api/v1/files/nodes/${encodeURIComponent(nodeId)}/record-view`, {
        method: 'POST', headers: { 'Content-Type': 'application/json', 'Idempotency-Key': crypto.randomUUID() },
        body: JSON.stringify({ revisionId, markSeen: true }),
      })
    },
    async historyEdits(nodeId: string, toRevisionId: string, fromRevisionId?: string | null) {
      const qs = parameters({ toRevisionId, fromRevisionId: fromRevisionId || undefined })
      return json<{
        items: {
          actor: string
          at: string
          revision_id?: string
          ranges: { unit: 'text' | 'node'; path: number[]; offset: number; insert: number; remove: number; format: number; block_id?: string }[]
          truncated: boolean
          ai_assisted?: boolean
        }[]
        truncated: boolean
        epochChanged?: boolean
        missingRevisions?: boolean
      }>(`/api/v1/docs/${encodeURIComponent(nodeId)}/history-edits?${qs}`)
    },
    async revisionPins(nodeId: string) {
      return json<{ data: { revision_id: string; pin_reason: string; pinned_at: string; pinned_by_subject: string | null }[] }>(
        `/api/v1/docs/${encodeURIComponent(nodeId)}/revision-pins?limit=50`,
      )
    },
    aiChat(nodeId: string): DocumentChatClient & {
      workspaceId: string | null
      linkUpdate(sessionId: string, messageId: string, digest: string, signal: AbortSignal): Promise<void>
    } {
      const base = `/api/v1/docs/${encodeURIComponent(nodeId)}/ai`
      const unwrap = async <T>(path: string, init?: RequestInit): Promise<T> => {
        const res = await json<{ data: T }>(base + path, init)
        return res.data
      }
      const idem = () => ({ 'Idempotency-Key': crypto.randomUUID() })
      const postJson = (body: unknown, key: string = crypto.randomUUID(), signal?: AbortSignal): RequestInit => ({
        signal,
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Idempotency-Key': key },
        body: JSON.stringify(body),
      })
      const patchJson = (body: unknown): RequestInit => ({
        method: 'PATCH',
        headers: { 'Content-Type': 'application/json', ...idem() },
        body: JSON.stringify(body),
      })
      return {
        workspaceId: session.identity?.id ? [session.identity.id, scope.companyId, scope.activeRoleId].join(':') : null,
        createChatSession: (input) => {
          const key = input?.clientRequestId ?? crypto.randomUUID()
          return unwrap('/sessions', postJson({
            retention_seconds: input?.retentionSeconds,
            title: input?.title ?? undefined,
            client_request_id: key,
            provider: input?.provider,
            model: input?.model,
            consented_recipient: input?.consentedRecipient,
          }, key))
        },
        getChatSession: (sessionId: string, opts?: { before?: string | null }) =>
          unwrap(`/sessions/${encodeURIComponent(sessionId)}${opts?.before ? `?before=${encodeURIComponent(opts.before)}` : ''}`),
        listChatSessions: (opts?: { cursor?: string | null; limit?: number; state?: 'active' | 'archived' | null }) =>
          unwrap(`/sessions?${parameters({ state: opts?.state ?? undefined, cursor: opts?.cursor ?? undefined, limit: opts?.limit })}`),
        updateChatSession: (sessionId, input) =>
          unwrap(`/sessions/${encodeURIComponent(sessionId)}`, patchJson({
            ...(input.title !== undefined ? { title: input.title } : {}),
            ...(input.provider !== undefined ? { provider: input.provider } : {}),
            ...(input.model !== undefined ? { model: input.model } : {}),
            ...(input.recipient !== undefined ? { recipient: input.recipient } : {}),
            ...(input.consentedRecipient !== undefined ? { consented_recipient: input.consentedRecipient } : {}),
          })),
        archiveChatSession: (sessionId: string) =>
          unwrap(`/sessions/${encodeURIComponent(sessionId)}/archive`, { method: 'POST', headers: idem() }),
        unarchiveChatSession: (sessionId: string) =>
          unwrap(`/sessions/${encodeURIComponent(sessionId)}/unarchive`, { method: 'POST', headers: idem() }),
        deleteChatSession: (sessionId: string) =>
          unwrap(`/sessions/${encodeURIComponent(sessionId)}`, { method: 'DELETE', headers: idem() }),
        listChatRules: (sessionId: string) =>
          unwrap(`/sessions/${encodeURIComponent(sessionId)}/rules`),
        addChatRule: (sessionId: string, body: string, pinned = true) =>
          unwrap(`/sessions/${encodeURIComponent(sessionId)}/rules`, postJson({ body, pinned })),
        updateChatRule: (sessionId: string, ruleId: string, input: { body?: string; pinned?: boolean }) =>
          unwrap(`/sessions/${encodeURIComponent(sessionId)}/rules/${encodeURIComponent(ruleId)}`, patchJson(input)),
        deleteChatRule: async (sessionId: string, ruleId: string) => {
          await unwrap(`/sessions/${encodeURIComponent(sessionId)}/rules/${encodeURIComponent(ruleId)}`, { method: 'DELETE', headers: idem() })
        },
        async linkUpdate(sessionId, messageId, digest, signal) {
          const path = `/sessions/${encodeURIComponent(sessionId)}/proposals/${encodeURIComponent(messageId)}/confirm`
          for (const delay of [0, 150, 350, 750, 1500]) {
            if (delay) await new Promise(resolve => setTimeout(resolve, delay))
            signal.throwIfAborted()
            try {
              await unwrap(path, postJson({ update_sha256: digest }, digest, signal))
              return
            } catch (problem) {
              if ((problem as { status?: number })?.status !== 409) throw problem
            }
          }
          throw new Error('Нет подтверждения правки.')
        },
        rejectChatProposal: (sessionId: string, proposalId: string) =>
          unwrap(`/sessions/${encodeURIComponent(sessionId)}/proposals/${encodeURIComponent(proposalId)}/reject`, { method: 'POST', headers: idem() }),
        listChatProviders: () => unwrap('/providers'),
        postDocumentTurn: (sessionId, input) => unwrap(`/sessions/${encodeURIComponent(sessionId)}/messages`, postJson({
          message_id: input.messageId,
          content: input.content,
          selection: input.selection ?? null,
          document_text: input.document_text ?? '',
          outline: input.outline,
        }, input.messageId, input.signal)),
      }
    },
  }
}
