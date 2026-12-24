import { contextSignal, getRuntimeConfigSnapshot } from '~/core/api/clientSingleton'
import { useSessionStore } from '~/stores/session.store'

export const ALLOWED_BLOCK_TYPES = [
  'hero',
  'text',
  'image',
  'button',
  'columns',
  'spacer',
  'form',
] as const

export type SiteBlockType = (typeof ALLOWED_BLOCK_TYPES)[number]

export type SiteState = 'draft' | 'active' | 'paused'
export type SitePreviewMode = 'wide' | 'narrow'

export const SITE_STATE_LABELS: Record<SiteState, string> = {
  draft: 'Черновик',
  active: 'Опубликован',
  paused: 'На паузе',
}

export const BLOCK_TYPE_LABELS: Record<SiteBlockType, string> = {
  hero: 'Обложка (hero)',
  text: 'Текст (text)',
  image: 'Изображение (image)',
  button: 'Кнопка (button)',
  columns: 'Колонки (columns)',
  spacer: 'Отступ (spacer)',
  form: 'Форма CRM (form)',
}

export const UUID_PATTERN = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i
const BLOCK_ID_PATTERN = /^[A-Za-z0-9_-]{1,64}$/
const PROP_KEY_PATTERN = /^[a-zA-Z][a-zA-Z0-9_]{0,63}$/
const UNSAFE_KEY_PATTERN = /^(?:on[a-z]+|innerhtml|outerhtml|srcdoc|dangerouslysetinnerhtml|formaction|style)$/i
const HOSTNAME_PATTERN = /^[a-z0-9][a-z0-9.-]{1,252}$/
const URL_PROP_KEYS = new Set(['url', 'href', 'src', 'ctaurl', 'buttonurl', 'link', 'targeturl'])
const ASSET_REF_KEYS = new Set(['assetref', 'vaulterref', 'coverref'])
const MAX_BLOCKS = 200
const MAX_TITLE_LENGTH = 200
const MAX_PROP_DEPTH = 6
const MAX_PROP_KEYS = 50
const MAX_LIST_ITEMS = 100
const MAX_STRING_BYTES = 10000

export interface SiteBlock {
  id: string
  type: SiteBlockType | string
  props: Record<string, unknown>
}

export interface SiteSummary {
  id: string
  hostname: string
  state: SiteState
  activeReleaseId: string | null
  version: number
  updatedAt: string | null
  coverRef: string | null
}

export interface SitePageSummary {
  id: string
  siteId: string
  editorId: string | null
  draftNo: number
  version: number
  updatedAt: string | null
  title: string | null
  path: string | null
  isHome: boolean
  publishedRevisionNo: number | null
  coverRef: string | null
  sharedKeys: string[]
}

export interface SiteRevision {
  id: string
  siteId: string
  pageId: string
  revisionNo: number
  title: string
  schemaVersion: number
  blocks: SiteBlock[]
  version: number
  digest: string | null
  operationId: string | null
}

export interface SiteHttpError extends Error {
  status: number
  errorCode?: string
  problem?: Record<string, unknown>
  unavailable?: boolean
  currentVersion?: number
}

export interface SiteFetchOptions {
  method?: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE'
  query?: Record<string, string | number | undefined>
  body?: unknown
  idempotencyKey?: string
  ifMatch?: string
  signal?: AbortSignal
  fallbackError: string
}

export function isAllowedBlockType(type: string): type is SiteBlockType {
  return (ALLOWED_BLOCK_TYPES as readonly string[]).includes(type)
}

export function isValidUuid(value: string): boolean {
  return UUID_PATTERN.test(value.trim())
}

export function isValidHostname(value: string): boolean {
  return HOSTNAME_PATTERN.test(value.trim().toLowerCase())
}

export function getBlockTypeLabel(type: string): string {
  if (isAllowedBlockType(type)) return BLOCK_TYPE_LABELS[type]
  return type
}

export function getSiteStateLabel(state: string): string {
  if (state in SITE_STATE_LABELS) return SITE_STATE_LABELS[state as SiteState]
  return state
}

export function createSitesIdempotencyKey(prefix = 'sites'): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID()
  }
  return `${prefix}-${Date.now()}-${Math.random().toString(16).slice(2)}`
}

export function createBlockId(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID()
  }
  return `blk-${Date.now()}-${Math.random().toString(16).slice(2, 10)}`
}

export function cloneBlocks(blocks: readonly SiteBlock[]): SiteBlock[] {
  return blocks.map((block) => ({
    id: block.id,
    type: block.type,
    props: cloneValue(block.props) as Record<string, unknown>,
  }))
}

export function cloneBlocksWithNewIds(blocks: readonly SiteBlock[]): SiteBlock[] {
  return blocks.map((block) => ({
    id: createBlockId(),
    type: block.type,
    props: cloneValue(block.props) as Record<string, unknown>,
  }))
}

function cloneValue(value: unknown): unknown {
  if (value === null || typeof value !== 'object') return value
  if (Array.isArray(value)) return value.map((item) => cloneValue(item))
  const copy: Record<string, unknown> = {}
  for (const [k, v] of Object.entries(value as Record<string, unknown>)) {
    copy[k] = cloneValue(v)
  }
  return copy
}

export function isBlockHidden(block: SiteBlock): boolean {
  return block.props.hidden === true
}

export function getBlockSharedKey(block: SiteBlock): string {
  if (block.props.shared !== true) return ''
  const raw = block.props.sharedKey
  return typeof raw === 'string' ? raw.trim() : ''
}

export function validatePageTitle(title: string): string | null {
  const trimmed = title.trim()
  if (trimmed.length < 1 || trimmed.length > MAX_TITLE_LENGTH) {
    return `Заголовок страницы должен содержать от 1 до ${MAX_TITLE_LENGTH} символов.`
  }
  if (/[\x00-\x1F\x7F<>]/.test(trimmed)) {
    return 'Заголовок страницы содержит недопустимые символы (<, > или управляющие символы).'
  }
  return null
}

export function validateSafeUrl(raw: string): string | null {
  const value = raw.trim()
  if (!value) return 'Ссылка не может быть пустой.'
  if (/[<>]|\\u003[ce]|&#|&(?:lt|gt);/i.test(value)) {
    return 'Ссылка содержит небезопасные символы.'
  }
  const compact = value.replace(/[\s\x00-\x20]+/g, '')
  if (/(?:javascript|data|vbscript):/i.test(compact)) {
    return 'Запрещённая схема ссылки. Разрешены только https://, http://, /путь или #якорь.'
  }
  if (value.startsWith('/')) {
    if (value.startsWith('//') || value.includes('\\')) {
      return 'Относительная ссылка должна начинаться с одного / без обратных слешей.'
    }
    return null
  }
  if (value.startsWith('#')) {
    if (!/^#[A-Za-z0-9._-]{1,128}$/.test(value)) {
      return 'Некорректный якорь ссылки.'
    }
    return null
  }
  try {
    const parsed = new URL(value)
    if (
      (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') ||
      !parsed.hostname ||
      parsed.username ||
      parsed.password
    ) {
      return 'Разрешены только безопасные ссылки http://, https://, /путь или #якорь.'
    }
    return null
  } catch {
    return 'Некорректный формат ссылки. Используйте https://, http://, /путь или #якорь.'
  }
}

export function sanitizeUrlForPreview(raw: unknown): string | null {
  if (typeof raw !== 'string') return null
  const trimmed = raw.trim()
  if (!trimmed) return null
  return validateSafeUrl(trimmed) === null ? trimmed : null
}

export function validateBlockPropKey(key: string): string | null {
  if (!PROP_KEY_PATTERN.test(key) || UNSAFE_KEY_PATTERN.test(key)) {
    return `Небезопасный ключ свойства блока «${key}».`
  }
  return null
}

function validatePropValue(value: unknown, key: string, depth: number): string | null {
  if (depth > MAX_PROP_DEPTH) {
    return 'Слишком большая вложенность свойств блока.'
  }
  if (value === null || typeof value === 'boolean') return null
  if (typeof value === 'number') {
    return Number.isFinite(value) ? null : `Некорректное число в свойстве «${key}».`
  }
  if (typeof value === 'string') {
    if (value.length > MAX_STRING_BYTES) {
      return `Свойство «${key}» превышает допустимый размер.`
    }
    if (/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/.test(value)) {
      return `Свойство «${key}» содержит управляющие символы.`
    }
    const lowerKey = key.toLowerCase()
    if (ASSET_REF_KEYS.has(lowerKey)) {
      if (value.trim() !== '' && !isValidUuid(value)) {
        return `Ссылка на файл (${key}) должна быть валидным UUID из Vaulter.`
      }
      return null
    }
    if (/[<>]|\\u003[ce]|&#|&(?:lt|gt);/i.test(value)) {
      return `Свойство «${key}» содержит недопустимую разметку.`
    }
    const compact = value.replace(/[\s\x00-\x20]+/g, '')
    if (/(?:javascript|data|vbscript):/i.test(compact)) {
      return `Свойство «${key}» содержит запрещённую схему.`
    }
    if (URL_PROP_KEYS.has(lowerKey) && value.trim() !== '') {
      return validateSafeUrl(value)
    }
    return null
  }
  if (Array.isArray(value)) {
    if (value.length > MAX_LIST_ITEMS) {
      return `Список в свойстве «${key}» слишком длинный.`
    }
    for (const item of value) {
      const err = validatePropValue(item, key, depth + 1)
      if (err) return err
    }
    return null
  }
  if (typeof value === 'object') {
    return validatePropMap(value as Record<string, unknown>, depth)
  }
  return `Неподдерживаемый тип значения в свойстве «${key}».`
}

function validatePropMap(map: Record<string, unknown>, depth: number): string | null {
  if (depth > MAX_PROP_DEPTH) {
    return 'Слишком большая вложенность свойств блока.'
  }
  const entries = Object.entries(map)
  if (entries.length > MAX_PROP_KEYS) {
    return 'Слишком много свойств в блоке.'
  }
  for (const [key, value] of entries) {
    const keyErr = validateBlockPropKey(key)
    if (keyErr) return keyErr
    const valErr = validatePropValue(value, key, depth + 1)
    if (valErr) return valErr
  }
  return null
}

export function validateBlocks(blocks: readonly SiteBlock[]): string | null {
  if (blocks.length > MAX_BLOCKS) {
    return `Слишком много блоков (максимум ${MAX_BLOCKS}).`
  }
  for (let i = 0; i < blocks.length; i++) {
    const block = blocks[i]!
    if (!isAllowedBlockType(block.type)) {
      return `Блок №${i + 1}: неподдерживаемый тип «${block.type}».`
    }
    if (!BLOCK_ID_PATTERN.test(block.id)) {
      return `Блок №${i + 1}: некорректный идентификатор.`
    }
    if (!block.props || typeof block.props !== 'object' || Array.isArray(block.props)) {
      return `Блок №${i + 1}: свойства должны быть объектом.`
    }
    const propErr = validatePropMap(block.props, 0)
    if (propErr) {
      return `Блок №${i + 1} (${block.type}): ${propErr}`
    }
  }
  return null
}

export function createDefaultBlockProps(type: SiteBlockType): Record<string, unknown> {
  switch (type) {
    case 'hero':
      return { heading: 'Новый заголовок', text: 'Краткое описание страницы' }
    case 'text':
      return { text: 'Текстовый блок' }
    case 'image':
      return { alt: 'Изображение блока' }
    case 'button':
      return { label: 'Перейти', ctaUrl: '/contact' }
    case 'columns':
      return { heading: 'Блок с колонками', columns: 2 }
    case 'spacer':
      return { size: 'md' }
    case 'form':
      return { heading: 'Заявка', formKey: 'lead-form' }
  }
}

export function extractSharedKeys(blocks: readonly SiteBlock[]): string[] {
  const keys = new Set<string>()
  for (const block of blocks) {
    const key = getBlockSharedKey(block)
    if (key) keys.add(key)
  }
  return [...keys]
}

export function getAffectedPagesForSharedBlock(
  sharedKey: string,
  pages: readonly SitePageSummary[],
  activePageId?: string,
  activeBlocks?: readonly SiteBlock[],
): SitePageSummary[] {
  const normalized = sharedKey.trim()
  if (!normalized) return []
  const activeHasKey = activeBlocks
    ? activeBlocks.some((block) => getBlockSharedKey(block) === normalized)
    : false
  return pages.filter((page) => {
    if (page.id === activePageId && activeBlocks) {
      return activeHasKey
    }
    return page.sharedKeys.includes(normalized)
  })
}

export function formatPageLabel(page: SitePageSummary): string {
  if (page.title && page.title.trim()) return page.title.trim()
  if (page.isHome) return 'Главная страница'
  const shortId = page.id.slice(0, 8)
  return `Страница · черновик №${page.draftNo} (${shortId})`
}

export function normalizeSite(raw: unknown): SiteSummary | null {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return null
  const rec = raw as Record<string, unknown>
  const id = typeof rec.id === 'string' ? rec.id.trim() : ''
  const hostname = typeof rec.hostname === 'string' ? rec.hostname.trim() : ''
  if (!id || !hostname) return null
  const rawState = typeof rec.state === 'string' ? rec.state : 'draft'
  const state: SiteState = rawState === 'active' || rawState === 'paused' ? rawState : 'draft'
  const version = typeof rec.version === 'number' && Number.isFinite(rec.version) ? rec.version : 1
  return {
    id,
    hostname,
    state,
    activeReleaseId: typeof rec.activeReleaseId === 'string' && rec.activeReleaseId.trim() ? rec.activeReleaseId.trim() : null,
    version,
    updatedAt: typeof rec.updatedAt === 'string' ? rec.updatedAt : null,
    coverRef: typeof rec.coverRef === 'string' && rec.coverRef.trim() ? rec.coverRef.trim() : null,
  }
}

export function normalizePage(raw: unknown, fallbackSiteId = ''): SitePageSummary | null {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return null
  const rec = raw as Record<string, unknown>
  const id = typeof rec.id === 'string' ? rec.id.trim() : ''
  if (!id) return null
  const siteId = typeof rec.siteId === 'string' && rec.siteId.trim() ? rec.siteId.trim() : fallbackSiteId
  const draftNo = typeof rec.draftNo === 'number' && Number.isFinite(rec.draftNo) ? rec.draftNo : 1
  const version = typeof rec.version === 'number' && Number.isFinite(rec.version) ? rec.version : 1
  const rawSharedKeys = Array.isArray(rec.sharedKeys)
    ? rec.sharedKeys.filter((item): item is string => typeof item === 'string' && item.trim().length > 0)
    : []
  return {
    id,
    siteId,
    editorId: typeof rec.editorId === 'string' ? rec.editorId : null,
    draftNo,
    version,
    updatedAt: typeof rec.updatedAt === 'string' ? rec.updatedAt : null,
    title: typeof rec.title === 'string' && rec.title.trim() ? rec.title.trim() : null,
    path: typeof rec.path === 'string' && rec.path.trim() ? rec.path.trim() : null,
    isHome: rec.isHome === true || rec.path === '/',
    publishedRevisionNo:
      typeof rec.publishedRevisionNo === 'number' && Number.isFinite(rec.publishedRevisionNo)
        ? rec.publishedRevisionNo
        : null,
    coverRef: typeof rec.coverRef === 'string' && rec.coverRef.trim() ? rec.coverRef.trim() : null,
    sharedKeys: rawSharedKeys,
  }
}

export function normalizeBlock(raw: unknown): SiteBlock | null {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return null
  const rec = raw as Record<string, unknown>
  const type = typeof rec.type === 'string' ? rec.type.trim() : ''
  if (!type) return null
  const id = typeof rec.id === 'string' && rec.id.trim() ? rec.id.trim() : createBlockId()
  const props =
    rec.props && typeof rec.props === 'object' && !Array.isArray(rec.props)
      ? (cloneValue(rec.props) as Record<string, unknown>)
      : {}
  return { id, type, props }
}

export function normalizeRevision(raw: unknown, fallbackSiteId = '', fallbackPageId = ''): SiteRevision | null {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return null
  const rec = raw as Record<string, unknown>
  const id = typeof rec.id === 'string' ? rec.id.trim() : ''
  const revisionNo = typeof rec.revisionNo === 'number' && Number.isFinite(rec.revisionNo) ? rec.revisionNo : 1
  const version = typeof rec.version === 'number' && Number.isFinite(rec.version) ? rec.version : revisionNo
  const schemaVersion =
    typeof rec.schemaVersion === 'number' && Number.isFinite(rec.schemaVersion) ? rec.schemaVersion : 1
  const title = typeof rec.title === 'string' ? rec.title : 'Новая страница'
  const blocksRaw = Array.isArray(rec.blocks) ? rec.blocks : []
  const blocks = blocksRaw
    .map((item) => normalizeBlock(item))
    .filter((item): item is SiteBlock => item !== null)
  return {
    id,
    siteId: typeof rec.siteId === 'string' && rec.siteId.trim() ? rec.siteId.trim() : fallbackSiteId,
    pageId: typeof rec.pageId === 'string' && rec.pageId.trim() ? rec.pageId.trim() : fallbackPageId,
    revisionNo,
    title,
    schemaVersion,
    blocks,
    version,
    digest: typeof rec.digest === 'string' ? rec.digest : null,
    operationId: typeof rec.operationId === 'string' ? rec.operationId : null,
  }
}

export function isSitesApiConfigured(): boolean {
  return getRuntimeConfigSnapshot().apiMode === 'live'
}

function readXsrfCookie(): string | null {
  if (typeof document === 'undefined') return null
  const prefix = `${encodeURIComponent('XSRF-TOKEN')}=`
  for (const part of document.cookie.split(';')) {
    const trimmed = part.trim()
    if (trimmed.startsWith(prefix)) {
      return decodeURIComponent(trimmed.slice(prefix.length))
    }
  }
  return null
}

export function buildSitesContextHeaders(
  session: ReturnType<typeof useSessionStore>,
  extra: Record<string, string> = {},
): Record<string, string> {
  const ctx = session.contextHeaders
  const headers: Record<string, string> = {
    Accept: 'application/json',
    ...extra,
  }
  if (ctx.companyId) headers['FlexCrm-Company-Id'] = ctx.companyId
  if (ctx.activeRoleId) headers['FlexCrm-Active-Role'] = ctx.activeRoleId
  return headers
}

export function combineSitesSignals(
  session: ReturnType<typeof useSessionStore>,
  local?: AbortSignal,
): AbortSignal {
  const ctxSignal = session.contextHeaders.signal ?? contextSignal()
  if (!local) return ctxSignal
  if (typeof AbortSignal.any === 'function') {
    return AbortSignal.any([ctxSignal, local])
  }
  const combined = new AbortController()
  const onAbort = () => combined.abort()
  if (ctxSignal.aborted || local.aborted) {
    combined.abort()
    return combined.signal
  }
  ctxSignal.addEventListener('abort', onAbort, { once: true })
  local.addEventListener('abort', onAbort, { once: true })
  return combined.signal
}

export function isAbortError(err: unknown, localSignal?: AbortSignal): boolean {
  if (localSignal?.aborted) return true
  if (!err || typeof err !== 'object') return false
  const name = 'name' in err ? String((err as { name?: unknown }).name) : ''
  return name === 'AbortError' || name === 'CanceledError'
}

export function extractHttpStatus(err: unknown): number | null {
  if (!err || typeof err !== 'object') return null
  if ('status' in err && typeof (err as { status?: unknown }).status === 'number') {
    return (err as { status: number }).status
  }
  return null
}

export function isSitesApiUnavailableError(err: unknown): boolean {
  if (!err || typeof err !== 'object') return false
  if ('unavailable' in err && (err as { unavailable?: unknown }).unavailable === true) return true
  const status = extractHttpStatus(err)
  if (status === 501 || status === 502 || status === 503) return true
  return err instanceof TypeError
}

export function createSitesHttpError(
  status: number,
  message: string,
  opts?: {
    errorCode?: string
    problem?: Record<string, unknown>
    unavailable?: boolean
    currentVersion?: number
  },
): SiteHttpError {
  return Object.assign(new Error(message), {
    status,
    errorCode: opts?.errorCode,
    problem: opts?.problem,
    unavailable: opts?.unavailable ?? false,
    currentVersion: opts?.currentVersion,
  })
}

async function parseSiteProblem(
  res: Response,
  fallback: string,
): Promise<{
  message: string
  errorCode?: string
  problem?: Record<string, unknown>
  unavailable: boolean
  currentVersion?: number
}> {
  let problem: Record<string, unknown> | undefined
  let errorCode: string | undefined
  let currentVersion: number | undefined
  try {
    const body = (await res.json()) as unknown
    if (body && typeof body === 'object' && !Array.isArray(body)) {
      problem = body as Record<string, unknown>
      if (typeof problem.error_code === 'string' && problem.error_code.trim()) {
        errorCode = problem.error_code.trim()
      }
      if (typeof problem.currentVersion === 'number' && Number.isFinite(problem.currentVersion)) {
        currentVersion = problem.currentVersion
      } else if (
        problem.context &&
        typeof problem.context === 'object' &&
        !Array.isArray(problem.context) &&
        typeof (problem.context as Record<string, unknown>).currentVersion === 'number'
      ) {
        currentVersion = (problem.context as Record<string, unknown>).currentVersion as number
      }
      if (res.status !== 403) {
        if (typeof problem.detail === 'string' && problem.detail.trim()) {
          return {
            message: res.status === 409
              ? `Версия страницы уже изменена${currentVersion !== undefined ? ` (текущая: ${currentVersion})` : ''}. Черновик сохранён — обновите версию перед повторным сохранением.`
              : problem.detail.trim(),
            errorCode,
            problem,
            unavailable: res.status === 501 || res.status === 502 || res.status === 503,
            currentVersion,
          }
        }
        if (typeof problem.message === 'string' && problem.message.trim()) {
          return {
            message: problem.message.trim(),
            errorCode,
            problem,
            unavailable: res.status === 501 || res.status === 502 || res.status === 503,
            currentVersion,
          }
        }
      }
    }
  } catch {
    // Non-JSON response; use status fallback below.
  }

  if (res.status === 401) {
    return { message: 'Сессия истекла. Выполните вход снова.', errorCode, problem, unavailable: false }
  }
  if (res.status === 403) {
    return {
      message: 'Доступ к сайтам и редактору закрыт для текущей роли (403).',
      errorCode,
      problem,
      unavailable: false,
    }
  }
  if (res.status === 404) {
    return {
      message: 'Сайт или страница не найдены.',
      errorCode,
      problem,
      unavailable: false,
    }
  }
  if (res.status === 409) {
    return {
      message: `Версия страницы уже изменена${currentVersion !== undefined ? ` (текущая: ${currentVersion})` : ''}. Черновик сохранён — обновите версию перед повторным сохранением.`,
      errorCode,
      problem,
      unavailable: false,
      currentVersion,
    }
  }
  if (res.status === 422) {
    return {
      message: 'Данные страницы не прошли проверку (422). Черновик сохранён — исправьте поля и повторите.',
      errorCode,
      problem,
      unavailable: false,
    }
  }
  if (res.status === 501 || res.status === 502 || res.status === 503) {
    return {
      message: 'Сервис сайтов временно недоступен. Черновик сохранён.',
      errorCode,
      problem,
      unavailable: true,
    }
  }
  return { message: fallback, errorCode, problem, unavailable: false, currentVersion }
}

export async function sitesApiFetch<T = Record<string, unknown>>(
  session: ReturnType<typeof useSessionStore>,
  path: string,
  options: SiteFetchOptions,
): Promise<T> {
  if (!isSitesApiConfigured()) {
    throw createSitesHttpError(
      503,
      'Сервис сайтов не подключён: загрузка и сохранение ревизий недоступны.',
      { errorCode: 'sites_api_disconnected', unavailable: true },
    )
  }

  const method = options.method ?? 'GET'
  const params = new URLSearchParams()
  if (options.query) {
    for (const [key, value] of Object.entries(options.query)) {
      if (value !== undefined && value !== '') {
        params.set(key, String(value))
      }
    }
  }

  const baseUrl = getRuntimeConfigSnapshot().apiBaseUrl.replace(/\/+$/, '')
  const qs = params.toString()
  const url = `${baseUrl}${path}${qs ? `?${qs}` : ''}`

  const extra: Record<string, string> = {}
  if (options.body !== undefined) extra['Content-Type'] = 'application/json'
  if (options.idempotencyKey) extra['Idempotency-Key'] = options.idempotencyKey
  if (options.ifMatch) extra['If-Match'] = options.ifMatch
  if (method !== 'GET') {
    const xsrf = readXsrfCookie()
    if (xsrf) extra['X-XSRF-TOKEN'] = xsrf
  }

  let res: Response
  try {
    res = await fetch(url, {
      method,
      credentials: 'include',
      cache: 'no-store',
      redirect: 'error',
      headers: buildSitesContextHeaders(session, extra),
      signal: combineSitesSignals(session, options.signal),
      body: options.body !== undefined ? JSON.stringify(options.body) : undefined,
    })
  } catch (err) {
    if (isAbortError(err, options.signal)) {
      throw err
    }
    throw createSitesHttpError(
      0,
      'Ошибка сети: не удалось связаться с сервисом сайтов. Черновик сохранён.',
      { errorCode: 'sites_network_error', unavailable: true },
    )
  }

  if (!res.ok) {
    const parsed = await parseSiteProblem(res, options.fallbackError)
    throw createSitesHttpError(res.status, parsed.message, {
      errorCode: parsed.errorCode,
      problem: parsed.problem,
      unavailable: parsed.unavailable,
      currentVersion: parsed.currentVersion,
    })
  }

  if (res.status === 204) {
    return null as T
  }
  return (await res.json()) as T
}
