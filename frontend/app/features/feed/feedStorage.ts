import { contextSignal } from '~/core/api/clientSingleton'
import type { FeedPostItem, FeedSubjectItem } from './PostCard.vue'

export type FeedSurface = 'company.feed' | 'dept.feed' | 'group.feed' | 'holding.feed'
export type FeedPostKind = 'post' | 'announcement' | 'poll'
export type FeedFilterTab = 'all' | 'company' | 'groups' | 'ack'

export interface FeedStorageScope {
  companyId: string | null | undefined
  accountId: string | null | undefined
  userId: string | null | undefined
  roleId?: string | null | undefined
  draftGroup?: string
}

export interface StoredDraftSubject {
  subject_company_id: string
  subject_type: 'event' | 'task' | 'deal' | 'file' | 'document' | 'canvas'
  subject_id: string
}

export interface StoredFeedDraft {
  kind: FeedPostKind
  title: string
  body: string
  surface: FeedSurface
  targetId: string
  departmentPath: string
  requiresAck: boolean
  ackDeadlineAt: string
  pollOptions: string[]
  pollAnonymous: boolean
  pollMultiple: boolean
  pollChangeable: boolean
  pollClosesAt: string
  operationId?: string
  subjects: StoredDraftSubject[]
}

const ANCHOR_PREFIX = 'flexcrm:feed:anchor:v2:'
const DRAFT_PREFIX = 'flexcrm:feed:composer:draft:v2:'
const VALID_SURFACES = new Set<FeedSurface>(['company.feed', 'dept.feed', 'group.feed', 'holding.feed'])
const VALID_KINDS = new Set<FeedPostKind>(['post', 'announcement', 'poll'])
const VALID_SUBJECT_TYPES = new Set<StoredDraftSubject['subject_type']>([
  'event',
  'task',
  'deal',
  'file',
  'document',
  'canvas',
])

function normalizeScopePart(value: string | null | undefined): string | null {
  if (typeof value !== 'string') return null
  const trimmed = value.trim()
  return trimmed.length > 0 ? trimmed : null
}

/**
 * Returns a collision-free identity key scoped to account + company + user + role,
 * or null when the active context is incomplete (fail-closed).
 */
export function buildFeedScopeKey(scope: FeedStorageScope): string | null {
  const accountId = normalizeScopePart(scope.accountId)
  const companyId = normalizeScopePart(scope.companyId)
  const userId = normalizeScopePart(scope.userId)
  if (!accountId || !companyId || !userId) return null
  const roleId = normalizeScopePart(scope.roleId) ?? ''
  const parts = [accountId, companyId, userId, roleId]
  if (scope.draftGroup !== undefined) parts.push(scope.draftGroup)
  return JSON.stringify(parts)
}

export function getFeedAnchorKey(scope: FeedStorageScope): string | null {
  const scopeKey = buildFeedScopeKey(scope)
  return scopeKey ? `${ANCHOR_PREFIX}${scopeKey}` : null
}

export function getFeedDraftKey(scope: FeedStorageScope): string | null {
  const scopeKey = buildFeedScopeKey(scope)
  return scopeKey ? `${DRAFT_PREFIX}${scopeKey}` : null
}

export function readFeedAnchor(scope: FeedStorageScope): string | null {
  const key = getFeedAnchorKey(scope)
  if (!key) return null
  try {
    const value = sessionStorage.getItem(key)
    return value && value.trim().length > 0 ? value : null
  } catch {
    return null
  }
}

export function writeFeedAnchor(scope: FeedStorageScope, postId: string): void {
  const key = getFeedAnchorKey(scope)
  const cleanId = postId.trim()
  if (!key || !cleanId) return
  try {
    sessionStorage.setItem(key, cleanId)
  } catch {
    // Ignore storage quota or disabled storage errors.
  }
}

export function removeFeedAnchor(scope: FeedStorageScope): void {
  const key = getFeedAnchorKey(scope)
  if (!key) return
  try {
    sessionStorage.removeItem(key)
  } catch {
    // Ignore storage errors.
  }
}

function sanitizeDraftSubjects(raw: unknown, companyId: string): StoredDraftSubject[] {
  if (!Array.isArray(raw)) return []
  const result: StoredDraftSubject[] = []
  for (const item of raw) {
    if (!item || typeof item !== 'object') continue
    const candidate = item as Record<string, unknown>
    const subjectType = candidate.subject_type
    const subjectId = typeof candidate.subject_id === 'string' ? candidate.subject_id.trim() : ''
    const subjectCompanyId =
      typeof candidate.subject_company_id === 'string' ? candidate.subject_company_id.trim() : ''
    if (
      typeof subjectType === 'string' &&
      VALID_SUBJECT_TYPES.has(subjectType as StoredDraftSubject['subject_type']) &&
      subjectId &&
      subjectCompanyId === companyId
    ) {
      result.push({
        subject_company_id: subjectCompanyId,
        subject_type: subjectType as StoredDraftSubject['subject_type'],
        subject_id: subjectId,
      })
    }
  }
  return result
}

export function readFeedDraft(scope: FeedStorageScope): StoredFeedDraft | null {
  const key = getFeedDraftKey(scope)
  const expectedScopeKey = buildFeedScopeKey(scope)
  const companyId = normalizeScopePart(scope.companyId)
  if (!key || !expectedScopeKey || !companyId) return null
  try {
    const raw = sessionStorage.getItem(key)
    if (!raw) return null
    const parsed = JSON.parse(raw) as Record<string, unknown>
    if (!parsed || typeof parsed !== 'object') return null
    // Defense in depth: reject records whose embedded scope marker does not match.
    if (parsed._scope !== expectedScopeKey) return null
    const kind =
      typeof parsed.kind === 'string' && VALID_KINDS.has(parsed.kind as FeedPostKind)
        ? (parsed.kind as FeedPostKind)
        : 'post'
    const surface =
      typeof parsed.surface === 'string' && VALID_SURFACES.has(parsed.surface as FeedSurface)
        ? (parsed.surface as FeedSurface)
        : 'company.feed'
    const rawOptions = Array.isArray(parsed.pollOptions)
      ? parsed.pollOptions.filter((v): v is string => typeof v === 'string').slice(0, 50)
      : []
    const pollOptions = rawOptions.length >= 2 ? rawOptions : ['', '']
    return {
      kind,
      title: typeof parsed.title === 'string' ? parsed.title : '',
      body: typeof parsed.body === 'string' ? parsed.body : '',
      surface,
      targetId: typeof parsed.targetId === 'string' ? parsed.targetId : '',
      departmentPath: typeof parsed.departmentPath === 'string' ? parsed.departmentPath : '',
      requiresAck: typeof parsed.requiresAck === 'boolean' ? parsed.requiresAck : false,
      ackDeadlineAt: typeof parsed.ackDeadlineAt === 'string' ? parsed.ackDeadlineAt : '',
      pollOptions,
      pollAnonymous: typeof parsed.pollAnonymous === 'boolean' ? parsed.pollAnonymous : false,
      pollMultiple: typeof parsed.pollMultiple === 'boolean' ? parsed.pollMultiple : false,
      pollChangeable: typeof parsed.pollChangeable === 'boolean' ? parsed.pollChangeable : false,
      pollClosesAt: typeof parsed.pollClosesAt === 'string' ? parsed.pollClosesAt : '',
      operationId: typeof parsed.operationId === 'string' ? parsed.operationId : undefined,
      subjects: sanitizeDraftSubjects(parsed.subjects, companyId),
    }
  } catch {
    return null
  }
}

export function writeFeedDraft(scope: FeedStorageScope, draft: StoredFeedDraft): void {
  const key = getFeedDraftKey(scope)
  const expectedScopeKey = buildFeedScopeKey(scope)
  if (!key || !expectedScopeKey) return
  try {
    sessionStorage.setItem(
      key,
      JSON.stringify({
        _scope: expectedScopeKey,
        ...draft,
      }),
    )
  } catch {
    // Ignore storage quota or disabled storage errors.
  }
}

export function removeFeedDraft(scope: FeedStorageScope): void {
  const key = getFeedDraftKey(scope)
  if (!key) return
  try {
    sessionStorage.removeItem(key)
  } catch {
    // Ignore storage errors.
  }
}

export function normalizeFeedPost(raw: unknown): FeedPostItem | null {
  if (!raw || typeof raw !== 'object') return null
  const row = raw as Record<string, unknown>
  const id =
    typeof row.id === 'string' && row.id.trim()
      ? row.id
      : typeof row.post_id === 'string' && row.post_id.trim()
        ? row.post_id
        : null
  if (!id) return null
  const kind: FeedPostKind =
    typeof row.kind === 'string' && VALID_KINDS.has(row.kind as FeedPostKind)
      ? (row.kind as FeedPostKind)
      : 'post'
  const targetId =
    typeof row.target_id === 'string'
      ? row.target_id
      : typeof row.group_id === 'string'
        ? row.group_id
        : null
  const surface =
    typeof row.surface === 'string' && row.surface.trim()
      ? row.surface
      : targetId
        ? 'group.feed'
        : row.company_id === null
          ? 'holding.feed'
          : 'company.feed'
  const body =
    typeof row.body === 'string'
      ? row.body
      : typeof row.body_plain === 'string'
        ? row.body_plain
        : null
  const headline = typeof row.headline === 'string' && row.headline.trim() ? row.headline : null
  const createdAt =
    typeof row.created_at === 'string'
      ? row.created_at
      : typeof row.published_at === 'string'
        ? row.published_at
        : undefined
  const subjects = Array.isArray(row.subjects) ? (row.subjects as FeedSubjectItem[]) : undefined
  return {
    ...(row as Partial<FeedPostItem>),
    id,
    kind,
    title: typeof row.title === 'string' ? row.title : '',
    body,
    headline,
    surface,
    target_id: targetId,
    requires_ack: typeof row.requires_ack === 'boolean' ? row.requires_ack : false,
    acknowledged_by_actor:
      typeof row.acknowledged_by_actor === 'boolean' ? row.acknowledged_by_actor : undefined,
    created_at: createdAt,
    pinned_until: typeof row.pinned_until === 'string' ? row.pinned_until : null,
    subjects,
  }
}

export function formatFeedAudienceLabel(surface: string, targetId?: string | null): string {
  switch (surface) {
    case 'group.feed':
      return targetId ? `Группа / Проект · ${targetId}` : 'Группа / Проект'
    case 'dept.feed':
      return targetId ? `Отдел · ${targetId}` : 'Отдел'
    case 'holding.feed':
      return 'Холдинг'
    case 'company.feed':
    default:
      return 'Компания'
  }
}

export function isRestrictedAudience(surface: string): boolean {
  return surface === 'group.feed' || surface === 'dept.feed'
}

export function isSafeMediaUrl(url: string | null | undefined): boolean {
  if (typeof url !== 'string') return false
  const trimmed = url.trim()
  if (!trimmed) return false
  if (trimmed.startsWith('/')) return !trimmed.startsWith('//')
  try {
    const parsed = new URL(trimmed)
    return parsed.protocol === 'https:' || parsed.protocol === 'http:'
  } catch {
    return false
  }
}

export function isAbortError(err: unknown): boolean {
  if (err instanceof DOMException && err.name === 'AbortError') return true
  if (err && typeof err === 'object' && 'name' in err && (err as { name?: unknown }).name === 'AbortError') {
    return true
  }
  return false
}

/**
 * Links a local AbortController to the global session context signal so
 * switching company/role immediately aborts in-flight requests.
 */
export function createScopedAbortController(): { controller: AbortController; cleanup: () => void } {
  const controller = new AbortController()
  const parent = contextSignal()
  if (parent.aborted) {
    controller.abort(parent.reason)
    return { controller, cleanup: () => {} }
  }
  const onParentAbort = () => controller.abort(parent.reason)
  parent.addEventListener('abort', onParentAbort, { once: true })
  return {
    controller,
    cleanup: () => parent.removeEventListener('abort', onParentAbort),
  }
}
