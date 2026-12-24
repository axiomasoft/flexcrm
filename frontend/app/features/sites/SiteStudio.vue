<script setup lang="ts">
import { computed, inject, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { workspaceExtensions } from '~/core/contracts/extensions'
import type { StoreBindingDraft } from '~/core/contracts/storefront.contracts'
import { useSessionStore } from '~/stores/session.store'
import BlockEditor, { type SiteBlock } from './BlockEditor.vue'
import FormMapping from './FormMapping.vue'
import ReleasePanel from './ReleasePanel.vue'
import {
  cloneBlocks,
  cloneBlocksWithNewIds,
  createSitesIdempotencyKey,
  extractHttpStatus,
  extractSharedKeys,
  formatPageLabel,
  getAffectedPagesForSharedBlock,
  getBlockSharedKey,
  getSiteStateLabel,
  isAbortError,
  isBlockHidden,
  isSitesApiConfigured,
  isSitesApiUnavailableError,
  isValidHostname,
  isValidUuid,
  normalizePage,
  normalizeRevision,
  normalizeSite,
  sanitizeUrlForPreview,
  sitesApiFetch,
  validateBlocks,
  validatePageTitle,
  type SiteHttpError,
  type SitePageSummary,
  type SitePreviewMode,
  type SiteSummary,
} from './sitesRequest'

interface DraftSnapshot {
  title: string
  coverRef: string
  blocks: SiteBlock[]
}

const MAX_HISTORY = 50

const props = withDefaults(defineProps<{ siteId?: string; pageId?: string }>(), {
  siteId: '',
  pageId: '',
})

const route = useRoute()
const session = useSessionStore()
const extensions = inject(workspaceExtensions, null)

const querySiteId = () => (typeof route?.query?.siteId === 'string' ? route.query.siteId.trim() : '')
const queryPageId = () => (typeof route?.query?.pageId === 'string' ? route.query.pageId.trim() : '')

const sites = ref<SiteSummary[]>([])
const pages = ref<SitePageSummary[]>([])
const activeSiteId = ref(props.siteId.trim() || querySiteId())
const activePageId = ref(props.pageId.trim() || queryPageId())

const loadingSites = ref(false)
const loadingPages = ref(false)
const loadingPreview = ref(false)
const creatingSite = ref(false)
const creatingPage = ref(false)
const saving = ref(false)

const newSiteHostname = ref('')
const newPageTitle = ref('')

const title = ref('Новая страница')
const coverRef = ref('')
const schemaVersion = ref(1)
const blocks = ref<SiteBlock[]>([])
const selectedBlockId = ref<string | null>(null)
const expectedVersion = ref(1)
const draftNo = ref(1)
const previewMode = ref<SitePreviewMode>('wide')
const compactMode = ref(false)

const dirty = ref(false)
const saved = ref(false)
const forbidden = ref(false)
const disconnected = ref(false)
const error = ref('')
const errorStatus = ref<number | null>(null)
const conflictVersion = ref<number | null>(null)
const pendingIdempotencyKey = ref<string | null>(null)
const lastSavedRevisionNo = ref<number | null>(null)
const hasNetworkError = ref(false)

const historyPast = ref<DraftSnapshot[]>([])
const historyFuture = ref<DraftSnapshot[]>([])
let applyingHistory = false
let scopeGeneration = 0
let activeAbort: AbortController | null = null

const scopeKey = computed(() => JSON.stringify(session.queryScope))
const activeSite = computed(() => sites.value.find((s) => s.id === activeSiteId.value) ?? null)
const activePage = computed(() => pages.value.find((p) => p.id === activePageId.value) ?? null)
const hasTarget = computed(() => activeSiteId.value.trim().length > 0 && activePageId.value.trim().length > 0)
const canUndo = computed(() => historyPast.value.length > 0)
const canRedo = computed(() => historyFuture.value.length > 0)

const isPublishedSite = computed(() => Boolean(activeSite.value?.activeReleaseId))
const isPagePublishedMatch = computed(() =>
  activePage.value?.publishedRevisionNo !== null &&
  activePage.value?.publishedRevisionNo !== undefined &&
  activePage.value.publishedRevisionNo === draftNo.value &&
  !dirty.value,
)
const previewStatusLabel = computed(() =>
  isPagePublishedMatch.value ? 'Публикация' : 'Черновик',
)

const visiblePreviewBlocks = computed(() => blocks.value.filter((block) => !isBlockHidden(block)))
const sharedBlockSummaries = computed(() => {
  const keys = extractSharedKeys(blocks.value)
  return keys.map((key) => ({
    key,
    pages: getAffectedPagesForSharedBlock(key, pages.value, activePageId.value, blocks.value),
  }))
})

const releasePages = computed(() => {
  if (!hasTarget.value) return []
  return [{
    path: activePage.value?.path || '/',
    pageId: activePageId.value,
    revisionNo: draftNo.value || expectedVersion.value,
  }]
})

const storeBindingDraft = ref<StoreBindingDraft | null>(null)

const editorReadonly = computed(() =>
  saving.value || forbidden.value || loadingPreview.value || disconnected.value,
)

function nextAbortSignal(): AbortSignal {
  activeAbort?.abort()
  activeAbort = new AbortController()
  return activeAbort.signal
}

function takeSnapshot(): DraftSnapshot {
  return {
    title: title.value,
    coverRef: coverRef.value,
    blocks: cloneBlocks(blocks.value),
  }
}

function pushHistory(snapshot: DraftSnapshot) {
  if (applyingHistory) return
  historyPast.value = [...historyPast.value.slice(-(MAX_HISTORY - 1)), snapshot]
  historyFuture.value = []
  pendingIdempotencyKey.value = null
  dirty.value = true
  saved.value = false
}

function resetDraftState() {
  applyingHistory = true
  storeBindingDraft.value = null
  title.value = 'Новая страница'
  coverRef.value = ''
  schemaVersion.value = 1
  blocks.value = []
  selectedBlockId.value = null
  expectedVersion.value = 1
  draftNo.value = 1
  historyPast.value = []
  historyFuture.value = []
  dirty.value = false
  saved.value = false
  conflictVersion.value = null
  pendingIdempotencyKey.value = null
  lastSavedRevisionNo.value = null
  hasNetworkError.value = false
  applyingHistory = false
}

function clearFeedback() {
  error.value = ''
  errorStatus.value = null
  saved.value = false
  conflictVersion.value = null
  hasNetworkError.value = false
}

function applyForbiddenFailClosed(message: string) {
  activeAbort?.abort()
  sites.value = []
  pages.value = []
  activeSiteId.value = ''
  activePageId.value = ''
  resetDraftState()
  forbidden.value = true
  error.value = message || 'Доступ к сайтам и редактору закрыт для текущей роли (403).'
  errorStatus.value = 403
}

function resetForScopeChange() {
  scopeGeneration += 1
  activeAbort?.abort()
  activeAbort = null
  sites.value = []
  pages.value = []
  activeSiteId.value = ''
  activePageId.value = ''
  newSiteHostname.value = ''
  newPageTitle.value = ''
  forbidden.value = false
  disconnected.value = false
  error.value = ''
  errorStatus.value = null
  loadingSites.value = false
  loadingPages.value = false
  loadingPreview.value = false
  creatingSite.value = false
  creatingPage.value = false
  saving.value = false
  resetDraftState()
}

function handleLoadError(err: unknown, localSignal?: AbortSignal): boolean {
  if (isAbortError(err, localSignal)) return true
  const status = extractHttpStatus(err)
  errorStatus.value = status
  if (status === 403) {
    applyForbiddenFailClosed(
      err instanceof Error ? err.message : 'Доступ к сайтам и редактору закрыт для текущей роли (403).',
    )
    return true
  }
  if (isSitesApiUnavailableError(err) && !isSitesApiConfigured()) {
    disconnected.value = true
  }
  error.value = err instanceof Error ? err.message : 'Не удалось выполнить запрос.'
  return false
}

async function loadSites() {
  if (!isSitesApiConfigured()) {
    disconnected.value = true
    sites.value = []
    pages.value = []
    error.value = 'Сервис сайтов не подключён: список сайтов и редактор недоступны.'
    return
  }

  const gen = scopeGeneration
  const signal = nextAbortSignal()
  loadingSites.value = true
  disconnected.value = false
  error.value = ''
  errorStatus.value = null
  try {
    const data = await sitesApiFetch<{ sites?: unknown[] }>(session, '/api/v1/sites', {
      query: { limit: 50 },
      signal,
      fallbackError: 'Не удалось загрузить список сайтов.',
    })
    if (gen !== scopeGeneration) return
    const list = Array.isArray(data.sites)
      ? data.sites.map((item) => normalizeSite(item)).filter((item): item is SiteSummary => item !== null)
      : []
    sites.value = list
    forbidden.value = false

    const requestedSiteId = activeSiteId.value.trim()
    if (requestedSiteId && list.some((s) => s.id === requestedSiteId)) {
      await loadPages(requestedSiteId, activePageId.value.trim())
    } else if (requestedSiteId) {
      pages.value = []
    }
  } catch (err) {
    if (gen !== scopeGeneration) return
    handleLoadError(err, signal)
  } finally {
    if (gen === scopeGeneration) loadingSites.value = false
  }
}

async function loadPages(siteId: string, preferredPageId = '') {
  const cleanSiteId = siteId.trim()
  if (!cleanSiteId || forbidden.value || !isSitesApiConfigured()) return

  const gen = scopeGeneration
  const signal = nextAbortSignal()
  loadingPages.value = true
  clearFeedback()
  try {
    const data = await sitesApiFetch<{ pages?: unknown[] }>(
      session,
      `/api/v1/sites/${encodeURIComponent(cleanSiteId)}/pages`,
      {
        query: { limit: 50 },
        signal,
        fallbackError: 'Не удалось загрузить страницы сайта.',
      },
    )
    if (gen !== scopeGeneration) return
    const list = Array.isArray(data.pages)
      ? data.pages.map((item) => normalizePage(item, cleanSiteId)).filter((item): item is SitePageSummary => item !== null)
      : []
    pages.value = list

    if (preferredPageId && list.some((p) => p.id === preferredPageId)) {
      await selectPage(preferredPageId)
    } else if (list.length > 0 && !activePageId.value) {
      await selectPage(list[0]!.id)
    } else if (!list.some((p) => p.id === activePageId.value)) {
      activePageId.value = ''
      resetDraftState()
    }
  } catch (err) {
    if (gen !== scopeGeneration) return
    handleLoadError(err, signal)
  } finally {
    if (gen === scopeGeneration) loadingPages.value = false
  }
}

async function selectSite(siteId: string) {
  if (forbidden.value || siteId === activeSiteId.value && pages.value.length > 0) return
  activeSiteId.value = siteId
  activePageId.value = ''
  pages.value = []
  resetDraftState()
  await loadPages(siteId)
}

function showSiteRegistry() {
  activeAbort?.abort()
  activeSiteId.value = ''
  activePageId.value = ''
  pages.value = []
  resetDraftState()
  clearFeedback()
}

async function selectPage(pageId: string) {
  const cleanSiteId = activeSiteId.value.trim()
  const cleanPageId = pageId.trim()
  if (!cleanSiteId || !cleanPageId || forbidden.value) return

  activePageId.value = cleanPageId
  const summary = pages.value.find((p) => p.id === cleanPageId)
  if (summary) {
    expectedVersion.value = summary.version
    draftNo.value = summary.draftNo
  }

  const gen = scopeGeneration
  const signal = nextAbortSignal()
  loadingPreview.value = true
  clearFeedback()
  try {
    const data = await sitesApiFetch<{ revision?: unknown }>(
      session,
      `/api/v1/sites/${encodeURIComponent(cleanSiteId)}/pages/${encodeURIComponent(cleanPageId)}/preview`,
      {
        query: { width: previewMode.value },
        signal,
        fallbackError: 'Не удалось загрузить черновик страницы.',
      },
    )
    if (gen !== scopeGeneration || activePageId.value !== cleanPageId) return
    const revision = normalizeRevision(data.revision, cleanSiteId, cleanPageId)
    if (revision) {
      applyingHistory = true
      title.value = revision.title
      schemaVersion.value = revision.schemaVersion
      blocks.value = cloneBlocks(revision.blocks)
      draftNo.value = revision.revisionNo
      expectedVersion.value = summary?.version ?? revision.version
      coverRef.value = summary?.coverRef ?? ''
      selectedBlockId.value = blocks.value[0]?.id ?? null
      historyPast.value = []
      historyFuture.value = []
      dirty.value = false
      pendingIdempotencyKey.value = null
      conflictVersion.value = null
      hasNetworkError.value = false
      applyingHistory = false

      const sharedKeys = extractSharedKeys(blocks.value)
      pages.value = pages.value.map((page) =>
        page.id === cleanPageId
          ? { ...page, title: revision.title, draftNo: revision.revisionNo, sharedKeys }
          : page,
      )
    }
  } catch (err) {
    if (gen !== scopeGeneration) return
    handleLoadError(err, signal)
  } finally {
    if (gen === scopeGeneration) loadingPreview.value = false
  }
}

async function createSite() {
  if (forbidden.value || creatingSite.value || !isSitesApiConfigured()) return
  const hostname = newSiteHostname.value.trim().toLowerCase()
  if (!isValidHostname(hostname)) {
    error.value = 'Укажите корректный домен (например, promo.example.test).'
    return
  }

  const gen = scopeGeneration
  const signal = nextAbortSignal()
  creatingSite.value = true
  clearFeedback()
  try {
    const created = await sitesApiFetch<unknown>(session, '/api/v1/sites', {
      method: 'POST',
      idempotencyKey: createSitesIdempotencyKey('site-create'),
      body: { hostname },
      signal,
      fallbackError: 'Не удалось создать сайт.',
    })
    if (gen !== scopeGeneration) return
    const normalized = normalizeSite(created)
    if (normalized) {
      sites.value = [normalized, ...sites.value.filter((s) => s.id !== normalized.id)]
      newSiteHostname.value = ''
      await selectSite(normalized.id)
    }
  } catch (err) {
    if (gen !== scopeGeneration) return
    handleLoadError(err, signal)
  } finally {
    if (gen === scopeGeneration) creatingSite.value = false
  }
}

async function createPage(customTitle?: string, initialBlocks: SiteBlock[] = []) {
  const cleanSiteId = activeSiteId.value.trim()
  if (!cleanSiteId || forbidden.value || creatingPage.value || !isSitesApiConfigured()) return

  const desiredTitle = (customTitle ?? newPageTitle.value).trim() || 'Новая страница'
  const titleError = validatePageTitle(desiredTitle)
  if (titleError) {
    error.value = titleError
    return
  }
  const blocksError = validateBlocks(initialBlocks)
  if (blocksError) {
    error.value = blocksError
    return
  }

  const gen = scopeGeneration
  const signal = nextAbortSignal()
  creatingPage.value = true
  clearFeedback()
  try {
    const data = await sitesApiFetch<{ revision?: unknown }>(
      session,
      `/api/v1/sites/${encodeURIComponent(cleanSiteId)}/pages`,
      {
        method: 'POST',
        idempotencyKey: createSitesIdempotencyKey('page-create'),
        body: {
          title: desiredTitle,
          schemaVersion: schemaVersion.value,
          blocks: initialBlocks,
        },
        signal,
        fallbackError: 'Не удалось создать страницу.',
      },
    )
    if (gen !== scopeGeneration) return
    const revision = normalizeRevision(data.revision, cleanSiteId)
    if (revision && revision.pageId) {
      const createdPage: SitePageSummary = {
        id: revision.pageId,
        siteId: cleanSiteId,
        editorId: session.identity?.id ?? null,
        draftNo: revision.revisionNo,
        version: revision.version,
        updatedAt: new Date().toISOString(),
        title: revision.title,
        path: null,
        isHome: pages.value.length === 0,
        publishedRevisionNo: null,
        coverRef: null,
        sharedKeys: extractSharedKeys(revision.blocks),
      }
      pages.value = [createdPage, ...pages.value.filter((p) => p.id !== createdPage.id)]
      newPageTitle.value = ''
      activePageId.value = revision.pageId
      applyingHistory = true
      title.value = revision.title
      blocks.value = cloneBlocks(revision.blocks)
      expectedVersion.value = revision.version
      draftNo.value = revision.revisionNo
      coverRef.value = ''
      selectedBlockId.value = blocks.value[0]?.id ?? null
      historyPast.value = []
      historyFuture.value = []
      dirty.value = false
      applyingHistory = false
      saved.value = true
    }
  } catch (err) {
    if (gen !== scopeGeneration) return
    handleLoadError(err, signal)
  } finally {
    if (gen === scopeGeneration) creatingPage.value = false
  }
}

async function duplicatePage(page: SitePageSummary) {
  const cleanSiteId = activeSiteId.value.trim()
  if (!cleanSiteId || forbidden.value || creatingPage.value || !isSitesApiConfigured()) return

  let sourceTitle = formatPageLabel(page)
  let sourceBlocks: SiteBlock[] = []

  if (page.id === activePageId.value) {
    sourceTitle = title.value.trim() || sourceTitle
    sourceBlocks = cloneBlocksWithNewIds(blocks.value)
  } else {
    const gen = scopeGeneration
    const signal = nextAbortSignal()
    try {
      const data = await sitesApiFetch<{ revision?: unknown }>(
        session,
        `/api/v1/sites/${encodeURIComponent(cleanSiteId)}/pages/${encodeURIComponent(page.id)}/preview`,
        {
          query: { width: 'wide' },
          signal,
          fallbackError: 'Не удалось прочитать исходную страницу для копирования.',
        },
      )
      if (gen !== scopeGeneration) return
      const rev = normalizeRevision(data.revision, cleanSiteId, page.id)
      if (rev) {
        sourceTitle = rev.title
        sourceBlocks = cloneBlocksWithNewIds(rev.blocks)
      }
    } catch (err) {
      if (gen !== scopeGeneration) return
      handleLoadError(err, signal)
      return
    }
  }

  const copyTitle = `${sourceTitle} (копия)`.slice(0, 200)
  await createPage(copyTitle, sourceBlocks)
}

function onTitleInput(value: string) {
  if (editorReadonly.value) return
  if (value !== title.value) {
    pushHistory(takeSnapshot())
    title.value = value
  }
}

function onCoverInput(value: string) {
  if (editorReadonly.value) return
  if (value !== coverRef.value) {
    pushHistory(takeSnapshot())
    coverRef.value = value
  }
}

function onBlocksUpdate(next: SiteBlock[]) {
  if (editorReadonly.value) return
  pushHistory(takeSnapshot())
  blocks.value = cloneBlocks(next)
}

function undo() {
  if (editorReadonly.value || historyPast.value.length === 0) return
  const prev = historyPast.value[historyPast.value.length - 1]!
  const current = takeSnapshot()
  applyingHistory = true
  historyPast.value = historyPast.value.slice(0, -1)
  historyFuture.value = [current, ...historyFuture.value.slice(0, MAX_HISTORY - 1)]
  title.value = prev.title
  coverRef.value = prev.coverRef
  blocks.value = cloneBlocks(prev.blocks)
  pendingIdempotencyKey.value = null
  dirty.value = true
  saved.value = false
  applyingHistory = false
}

function redo() {
  if (editorReadonly.value || historyFuture.value.length === 0) return
  const next = historyFuture.value[0]!
  const current = takeSnapshot()
  applyingHistory = true
  historyFuture.value = historyFuture.value.slice(1)
  historyPast.value = [...historyPast.value.slice(-(MAX_HISTORY - 1)), current]
  title.value = next.title
  coverRef.value = next.coverRef
  blocks.value = cloneBlocks(next.blocks)
  pendingIdempotencyKey.value = null
  dirty.value = true
  saved.value = false
  applyingHistory = false
}

async function save() {
  error.value = ''
  errorStatus.value = null
  saved.value = false
  conflictVersion.value = null
  hasNetworkError.value = false

  if (forbidden.value) {
    error.value = 'Доступ к сайтам и редактору закрыт для текущей роли (403).'
    errorStatus.value = 403
    return
  }

  const siteId = activeSiteId.value.trim()
  const pageId = activePageId.value.trim()
  if (!siteId || !pageId) {
    error.value = 'Сначала выберите сайт и страницу.'
    return
  }

  const titleError = validatePageTitle(title.value)
  if (titleError) {
    error.value = titleError
    return
  }

  if (coverRef.value.trim() && !isValidUuid(coverRef.value)) {
    error.value = 'Обложка страницы должна быть валидным UUID файла из Vaulter.'
    return
  }

  const blocksError = validateBlocks(blocks.value)
  if (blocksError) {
    error.value = blocksError
    return
  }

  if (!isSitesApiConfigured()) {
    disconnected.value = true
    error.value = 'Сервис сайтов не подключён. Черновик сохранён локально в редакторе.'
    return
  }

  const idempotencyKey = pendingIdempotencyKey.value ?? createSitesIdempotencyKey('site-rev')
  pendingIdempotencyKey.value = idempotencyKey

  const gen = scopeGeneration
  const signal = nextAbortSignal()
  saving.value = true
  try {
    const result = await sitesApiFetch<{ version?: number; revision?: unknown }>(
      session,
      `/api/v1/sites/${encodeURIComponent(siteId)}/pages/${encodeURIComponent(pageId)}/revisions`,
      {
        method: 'POST',
        idempotencyKey,
        ifMatch: `"${expectedVersion.value}"`,
        body: {
          expectedVersion: expectedVersion.value,
          schemaVersion: schemaVersion.value,
          title: title.value.trim(),
          blocks: cloneBlocks(blocks.value),
        },
        signal,
        fallbackError: 'Не удалось сохранить страницу. Черновик сохранён.',
      },
    )
    if (gen !== scopeGeneration || activePageId.value !== pageId) return
    const revision = normalizeRevision(result.revision, siteId, pageId)
    const nextVersion = revision?.version ?? result.version ?? expectedVersion.value + 1
    const nextRevisionNo = revision?.revisionNo ?? draftNo.value + 1
    expectedVersion.value = nextVersion
    draftNo.value = nextRevisionNo
    lastSavedRevisionNo.value = nextRevisionNo
    pendingIdempotencyKey.value = null
    dirty.value = false
    saved.value = true
    conflictVersion.value = null
    hasNetworkError.value = false

    const sharedKeys = extractSharedKeys(blocks.value)
    pages.value = pages.value.map((page) =>
      page.id === pageId
        ? {
            ...page,
            version: nextVersion,
            draftNo: nextRevisionNo,
            title: title.value.trim(),
            coverRef: coverRef.value.trim() || null,
            sharedKeys,
          }
        : page,
    )
  } catch (err) {
    if (gen !== scopeGeneration || isAbortError(err, signal)) return
    const status = extractHttpStatus(err)
    errorStatus.value = status
    if (status === 403) {
      applyForbiddenFailClosed(
        err instanceof Error ? err.message : 'Доступ к сайтам и редактору закрыт для текущей роли (403).',
      )
      return
    }
    if (status === 409) {
      // Preserve draft & rotate key for the next attempt after conflict resolution.
      pendingIdempotencyKey.value = null
      const siteErr = err as SiteHttpError
      conflictVersion.value = siteErr.currentVersion ?? null
      error.value = err instanceof Error
        ? err.message
        : 'Версия страницы уже изменена. Черновик сохранён — обновите версию перед повторным сохранением.'
      return
    }
    if (status === 422) {
      // Preserve draft; validation must be corrected by the user.
      pendingIdempotencyKey.value = null
      error.value = err instanceof Error
        ? err.message
        : 'Данные страницы не прошли проверку (422). Черновик сохранён.'
      return
    }
    // Network error / 5xx: preserve BOTH draft and pendingIdempotencyKey for safe retry.
    hasNetworkError.value = true
    error.value = err instanceof Error
      ? err.message
      : 'Не удалось сохранить страницу из-за ошибки сети. Черновик сохранён.'
  } finally {
    if (gen === scopeGeneration) saving.value = false
  }
}

async function reloadFromServer() {
  if (!hasTarget.value || forbidden.value) return
  await selectPage(activePageId.value)
}

function updateCompactMode() {
  if (typeof window === 'undefined') return
  compactMode.value = window.innerWidth < 768
}

watch(() => props.siteId, (value) => {
  const next = value.trim()
  if (next && next !== activeSiteId.value && !forbidden.value) {
    void selectSite(next)
  }
})

watch(() => props.pageId, (value) => {
  const next = value.trim()
  if (next && next !== activePageId.value && activeSiteId.value && !forbidden.value) {
    void selectPage(next)
  }
})

watch(scopeKey, () => {
  resetForScopeChange()
  void loadSites()
})

onMounted(() => {
  updateCompactMode()
  if (typeof window !== 'undefined') {
    window.addEventListener('resize', updateCompactMode)
  }
  void loadSites()
})

onBeforeUnmount(() => {
  activeAbort?.abort()
  if (typeof window !== 'undefined') {
    window.removeEventListener('resize', updateCompactMode)
  }
})
</script>

<template>
  <section class="site-studio" :data-compact="compactMode ? 'true' : 'false'" aria-label="Site Studio">
    <header class="studio-header">
      <div class="studio-title-group">
        <h1>Site Studio</h1>
        <span
          v-if="hasTarget"
          :class="['status-pill', isPagePublishedMatch ? 'status-pill--published' : 'status-pill--draft']"
          data-testid="page-status-badge"
        >
          {{ previewStatusLabel }}
        </span>
        <span v-if="hasTarget && dirty" class="dirty-indicator">Есть несохранённые правки</span>
      </div>

      <div v-if="hasTarget && !forbidden" class="studio-toolbar">
        <button type="button" class="studio-btn" :disabled="saving" @click="showSiteRegistry">
          Все сайты
        </button>
        <input
          :value="title"
          aria-label="Заголовок страницы"
          placeholder="Заголовок страницы"
          class="studio-input"
          :disabled="editorReadonly"
          @input="onTitleInput(($event.target as HTMLInputElement).value)"
        />
        <input
          :value="coverRef"
          aria-label="UUID обложки Vaulter"
          placeholder="Обложка (UUID Vaulter)"
          class="studio-input"
          :disabled="editorReadonly"
          @input="onCoverInput(($event.target as HTMLInputElement).value)"
        />
        <div class="preview-switch" role="group" aria-label="Ширина предпросмотра">
          <button
            type="button"
            class="studio-btn"
            :class="{ 'is-active': previewMode === 'wide' }"
            @click="previewMode = 'wide'"
          >
            Широкий
          </button>
          <button
            type="button"
            class="studio-btn"
            :class="{ 'is-active': previewMode === 'narrow' }"
            @click="previewMode = 'narrow'"
          >
            Узкий
          </button>
        </div>
        <button
          type="button"
          class="studio-btn"
          :disabled="editorReadonly || !canUndo"
          @click="undo"
        >
          Отменить
        </button>
        <button
          type="button"
          class="studio-btn"
          :disabled="editorReadonly || !canRedo"
          @click="redo"
        >
          Повторить
        </button>
        <button
          type="button"
          class="studio-btn studio-btn--primary"
          :disabled="editorReadonly || !hasTarget"
          @click="save"
        >
          {{ saving ? 'Сохранение…' : 'Сохранить ревизию' }}
        </button>
      </div>
    </header>

    <div v-if="forbidden" class="studio-alert studio-alert--forbidden" role="alert" data-testid="sites-forbidden">
      <strong>Доступ запрещён</strong>
      <p>{{ error }}</p>
    </div>

    <div v-if="disconnected && !forbidden" class="studio-banner studio-banner--warning" role="status" data-testid="sites-disconnected">
      {{ error || 'Сервис сайтов не подключён: отображение и сохранение данных недоступны.' }}
    </div>

    <div v-if="error && !forbidden && !disconnected" class="studio-alert" role="alert" data-testid="sites-error">
      <p>{{ error }}</p>
      <div class="alert-actions">
        <button
          v-if="errorStatus === 409"
          type="button"
          class="studio-btn"
          :disabled="loadingPreview || saving"
          @click="reloadFromServer"
        >
          Обновить версию с сервера
        </button>
        <button
          v-if="hasNetworkError"
          type="button"
          class="studio-btn"
          :disabled="saving"
          @click="save"
        >
          Повторить сохранение
        </button>
      </div>
    </div>

    <p v-if="saved && !error" class="studio-status" role="status">
      Ревизия сохранена<span v-if="lastSavedRevisionNo"> (№{{ lastSavedRevisionNo }})</span>
    </p>

    <template v-if="!forbidden">
      <!-- Site registry view when no site is selected -->
      <section v-if="!activeSiteId" class="site-registry" aria-label="Реестр сайтов">
        <div class="registry-header">
          <h2>Сайты</h2>
          <form class="create-form" @submit.prevent="createSite">
            <input
              v-model="newSiteHostname"
              type="text"
              aria-label="Домен нового сайта"
              placeholder="promo.example.test"
              class="studio-input"
              :disabled="creatingSite || disconnected"
            />
            <button type="submit" class="studio-btn studio-btn--primary" :disabled="creatingSite || disconnected">
              {{ creatingSite ? 'Создание…' : 'Создать сайт' }}
            </button>
          </form>
        </div>

        <p v-if="loadingSites" role="status">Загрузка сайтов…</p>
        <p v-else-if="sites.length === 0 && !disconnected" role="status">
          Сайты ещё не созданы. Укажите домен, чтобы создать первый сайт.
        </p>

        <ul v-else-if="sites.length > 0" class="site-grid">
          <li v-for="site in sites" :key="site.id" class="site-card" :data-site-id="site.id">
            <div class="site-cover" aria-hidden="true">
              <span v-if="site.coverRef">Обложка: {{ site.coverRef.slice(0, 8) }}</span>
              <span v-else>{{ site.hostname }}</span>
            </div>
            <div class="site-card-body">
              <div class="site-card-title">
                <strong>{{ site.hostname }}</strong>
                <span :class="['status-pill', site.activeReleaseId ? 'status-pill--published' : 'status-pill--draft']">
                  {{ site.activeReleaseId ? 'Опубликован' : getSiteStateLabel(site.state) }}
                </span>
              </div>
              <p class="site-card-meta">Версия: {{ site.version }}</p>
              <button type="button" class="studio-btn" @click="selectSite(site.id)">
                Открыть сайт
              </button>
            </div>
          </li>
        </ul>
      </section>

      <!-- Workspace view when a site is selected -->
      <div v-else class="studio-layout">
        <aside class="studio-sidebar" aria-label="Страницы сайта">
          <div class="sidebar-site-head">
            <strong>{{ activeSite?.hostname || 'Сайт' }}</strong>
            <span :class="['status-pill', isPublishedSite ? 'status-pill--published' : 'status-pill--draft']">
              {{ isPublishedSite ? 'Опубликован' : 'Черновик' }}
            </span>
          </div>

          <form class="create-page-form" @submit.prevent="createPage()">
            <input
              v-model="newPageTitle"
              type="text"
              aria-label="Название новой страницы"
              placeholder="Новая страница"
              class="studio-input"
              :disabled="creatingPage || disconnected"
            />
            <button type="submit" class="studio-btn" :disabled="creatingPage || disconnected">
              {{ creatingPage ? 'Создание…' : 'Добавить страницу' }}
            </button>
          </form>

          <p v-if="loadingPages" role="status">Загрузка страниц…</p>
          <p v-else-if="pages.length === 0" role="status">Страниц пока нет.</p>

          <ul v-else class="page-tree" aria-label="Дерево страниц">
            <li
              v-for="page in pages"
              :key="page.id"
              :data-page-id="page.id"
              :class="['page-item', { 'is-active': page.id === activePageId }]"
            >
              <button type="button" class="page-select-btn" @click="selectPage(page.id)">
                <span class="page-label">{{ formatPageLabel(page) }}</span>
                <span class="page-meta">
                  Черновик №{{ page.draftNo }} · v{{ page.version }}
                </span>
              </button>
              <button
                type="button"
                class="studio-btn page-copy-btn"
                :aria-label="`Копировать страницу ${formatPageLabel(page)}`"
                :disabled="creatingPage || disconnected"
                @click="duplicatePage(page)"
              >
                Копия
              </button>
            </li>
          </ul>

          <div v-if="sharedBlockSummaries.length > 0" class="shared-summary" aria-label="Общие блоки">
            <h3>Общие блоки</h3>
            <ul>
              <li v-for="entry in sharedBlockSummaries" :key="entry.key">
                <strong>{{ entry.key }}</strong> — затронуто страниц: {{ entry.pages.length }}
              </li>
            </ul>
          </div>
        </aside>

        <main class="studio-main">
          <p v-if="!hasTarget" role="status">Выберите страницу в дереве слева или создайте новую.</p>

          <template v-else>
            <section
              :class="[
                'preview-surface',
                `preview-surface--${previewMode}`,
                isPagePublishedMatch ? 'preview-surface--published' : 'preview-surface--draft',
              ]"
              :data-preview-mode="previewMode"
              :data-surface-state="isPagePublishedMatch ? 'published' : 'draft'"
              aria-label="Предпросмотр страницы"
            >
              <div class="preview-header">
                <span :class="['status-pill', isPagePublishedMatch ? 'status-pill--published' : 'status-pill--draft']">
                  {{ previewStatusLabel }} · ревизия №{{ draftNo }} (v{{ expectedVersion }})
                </span>
                <span v-if="coverRef.trim()" class="preview-cover-ref">
                  Обложка Vaulter: {{ coverRef.trim() }}
                </span>
              </div>
              <h2 class="preview-title">{{ title }}</h2>
              <p v-if="visiblePreviewBlocks.length === 0" class="preview-empty">
                На странице нет видимых блоков.
              </p>
              <div v-else class="preview-blocks">
                <article
                  v-for="block in visiblePreviewBlocks"
                  :key="block.id"
                  :class="['preview-block', { 'preview-block--shared': Boolean(getBlockSharedKey(block)) }]"
                >
                  <div class="preview-block-head">
                    <span class="preview-block-type">{{ block.type }}</span>
                    <span v-if="getBlockSharedKey(block)" class="preview-shared-tag">
                      Общий: {{ getBlockSharedKey(block) }}
                    </span>
                  </div>
                  <p v-if="typeof block.props.heading === 'string' && block.props.heading" class="preview-heading">
                    {{ block.props.heading }}
                  </p>
                  <p v-if="typeof block.props.text === 'string' && block.props.text" class="preview-text">
                    {{ block.props.text }}
                  </p>
                  <a
                    v-if="block.type === 'button' && sanitizeUrlForPreview(block.props.ctaUrl)"
                    :href="sanitizeUrlForPreview(block.props.ctaUrl)!"
                    class="preview-cta"
                    @click.prevent
                  >
                    {{ typeof block.props.label === 'string' && block.props.label ? block.props.label : 'Кнопка' }}
                  </a>
                  <p v-if="block.type === 'image'" class="preview-text">
                    {{ typeof block.props.alt === 'string' && block.props.alt ? block.props.alt : 'Изображение' }}
                    <span v-if="typeof block.props.assetRef === 'string' && block.props.assetRef">
                      ({{ block.props.assetRef }})
                    </span>
                  </p>
                </article>
              </div>
            </section>

            <BlockEditor
              :model-value="blocks"
              :selected-id="selectedBlockId"
              :pages="pages"
              :active-page-id="activePageId"
              :compact="compactMode"
              :can-undo="canUndo"
              :can-redo="canRedo"
              :readonly="editorReadonly"
              @update:model-value="onBlocksUpdate"
              @update:selected-id="selectedBlockId = $event"
              @undo="undo"
              @redo="redo"
            />

            <FormMapping
              :site-id="activeSiteId"
              :page-id="activePageId"
              :expected-version="expectedVersion"
              :readonly="disconnected || loadingPreview"
              :forbidden="forbidden"
              @saved="(payload) => {
                expectedVersion = payload.version
                draftNo = payload.revisionNo
                pages = pages.map((page) =>
                  page.id === activePageId
                    ? { ...page, version: payload.version, draftNo: payload.revisionNo }
                    : page,
                )
              }"
              @forbidden="applyForbiddenFailClosed('Доступ к сайтам и редактору закрыт для текущей роли (403).')"
            />
            <component
              :is="extensions?.StoreSettings"
              v-if="extensions?.StoreSettings"
              :site-id="activeSiteId"
              :site-version="activeSite?.version ?? expectedVersion"
              :pages="releasePages"
              :read-only="disconnected || loadingPreview"
              :forbidden="forbidden"
              @update:binding="storeBindingDraft = $event"
              @forbidden="applyForbiddenFailClosed('Доступ к сайтам и редактору закрыт для текущей роли (403).')"
            />
            <ReleasePanel
              :site-id="activeSiteId"
              :site-version="activeSite?.version ?? expectedVersion"
              :hostname="activeSite?.hostname ?? ''"
              :active-release-id="activeSite?.activeReleaseId ?? null"
              :draft-revision-no="draftNo"
              :pages="releasePages"
              :store-binding="storeBindingDraft"
              :readonly="disconnected || loadingPreview"
              :forbidden="forbidden"
              @activated="(payload) => {
                sites = sites.map((site) =>
                  site.id === activeSiteId
                    ? { ...site, activeReleaseId: payload.releaseId, version: payload.version, state: 'active' }
                    : site,
                )
              }"
              @forbidden="applyForbiddenFailClosed('Доступ к сайтам и редактору закрыт для текущей роли (403).')"
            />
          </template>
        </main>
      </div>
    </template>
  </section>
</template>

<style scoped>
.site-studio {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md, 1rem);
  color: var(--color-text, #1f2328);
}

.studio-header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--spacing-sm, 0.75rem);
}

.studio-title-group {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
}

.studio-title-group h1 {
  margin: 0;
  font-size: var(--text-base, 1.125rem);
}

.studio-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs, 0.375rem);
}

.studio-input {
  border: 1px solid var(--color-border, #d0d7de);
  background: var(--color-surface, #ffffff);
  color: var(--color-text, #1f2328);
  border-radius: var(--radius-sm, 6px);
  padding: 0.35rem 0.55rem;
  font-size: var(--text-sm, 0.875rem);
}

.studio-btn {
  border: 1px solid var(--color-border, #d0d7de);
  background: var(--color-surface, #ffffff);
  color: var(--color-text, #1f2328);
  border-radius: var(--radius-sm, 6px);
  padding: 0.35rem 0.65rem;
  font-size: var(--text-xs, 0.75rem);
  cursor: pointer;
}

.studio-btn.is-active,
.studio-btn--primary {
  border-color: var(--color-text, #0969da);
  font-weight: 600;
}

.studio-btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.preview-switch {
  display: inline-flex;
  gap: 0.25rem;
}

.status-pill {
  display: inline-flex;
  align-items: center;
  border-radius: 999px;
  padding: 0.15rem 0.55rem;
  font-size: var(--text-xs, 0.75rem);
  border: 1px solid var(--color-border, #d0d7de);
}

.status-pill--draft {
  background: var(--color-warning-subtle, #fff8c5);
  border-color: var(--color-warning, #d4a72c);
}

.status-pill--published {
  background: #dafbe1;
  border-color: #1a7f37;
  color: #116329;
}

.dirty-indicator {
  font-size: var(--text-xs, 0.75rem);
  color: var(--color-text-muted, #59636e);
}

.studio-alert {
  border: 1px solid var(--color-error, #cf222e);
  background: var(--color-surface, #ffffff);
  color: var(--color-error, #cf222e);
  border-radius: var(--radius-sm, 6px);
  padding: var(--spacing-sm, 0.75rem);
}

.studio-alert p {
  margin: 0;
}

.alert-actions {
  margin-top: 0.5rem;
  display: flex;
  gap: 0.5rem;
}

.studio-banner {
  border: 1px solid var(--color-warning, #d4a72c);
  background: var(--color-warning-subtle, #fff8c5);
  border-radius: var(--radius-sm, 6px);
  padding: var(--spacing-sm, 0.75rem);
  font-size: var(--text-sm, 0.875rem);
}

.studio-status {
  margin: 0;
  font-size: var(--text-sm, 0.875rem);
  color: #116329;
}

.site-registry {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md, 1rem);
}

.registry-header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--spacing-sm, 0.75rem);
}

.registry-header h2 {
  margin: 0;
  font-size: var(--text-base, 1rem);
}

.create-form,
.create-page-form {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-xs, 0.375rem);
}

.site-grid {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
  gap: var(--spacing-md, 1rem);
}

.site-card {
  border: 1px solid var(--color-border, #d0d7de);
  background: var(--color-surface, #ffffff);
  border-radius: var(--radius-md, 8px);
  overflow: hidden;
  display: flex;
  flex-direction: column;
}

.site-cover {
  height: 92px;
  background: var(--color-surface-muted, #f6f8fa);
  border-bottom: 1px solid var(--color-border, #d0d7de);
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: var(--text-xs, 0.75rem);
  color: var(--color-text-muted, #59636e);
}

.site-card-body {
  padding: var(--spacing-sm, 0.75rem);
  display: flex;
  flex-direction: column;
  gap: 0.4rem;
}

.site-card-title {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 0.4rem;
}

.site-card-meta {
  margin: 0;
  font-size: var(--text-xs, 0.75rem);
  color: var(--color-text-muted, #59636e);
}

.studio-layout {
  display: grid;
  grid-template-columns: minmax(220px, 280px) minmax(0, 1fr);
  gap: var(--spacing-md, 1rem);
  align-items: start;
}

.site-studio[data-compact='true'] .studio-layout {
  grid-template-columns: 1fr;
}

.studio-sidebar {
  border: 1px solid var(--color-border, #d0d7de);
  background: var(--color-surface, #ffffff);
  border-radius: var(--radius-md, 8px);
  padding: var(--spacing-sm, 0.75rem);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm, 0.75rem);
}

.sidebar-site-head {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 0.4rem;
}

.page-tree {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
}

.page-item {
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  padding: 0.35rem;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.35rem;
}

.page-item.is-active {
  border-color: var(--color-text, #0969da);
  background: var(--color-surface-muted, #f6f8fa);
}

.page-select-btn {
  border: 0;
  background: transparent;
  color: inherit;
  text-align: left;
  cursor: pointer;
  display: flex;
  flex-direction: column;
  gap: 0.15rem;
  flex: 1;
  min-width: 0;
}

.page-label {
  font-size: var(--text-sm, 0.875rem);
  font-weight: 500;
}

.page-meta {
  font-size: 0.7rem;
  color: var(--color-text-muted, #59636e);
}

.shared-summary h3 {
  margin: 0 0 0.25rem;
  font-size: var(--text-xs, 0.75rem);
}

.shared-summary ul {
  margin: 0;
  padding-left: 1rem;
  font-size: var(--text-xs, 0.75rem);
}

.studio-main {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md, 1rem);
  min-width: 0;
}

.preview-surface {
  border-radius: var(--radius-md, 8px);
  padding: var(--spacing-md, 1rem);
  background: var(--color-surface, #ffffff);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm, 0.75rem);
}

.preview-surface--draft {
  border: 2px dashed var(--color-warning, #d4a72c);
}

.preview-surface--published {
  border: 2px solid #1a7f37;
}

.preview-surface--narrow {
  max-width: 390px;
  width: 100%;
  margin: 0 auto;
}

.preview-header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 0.5rem;
}

.preview-cover-ref,
.preview-empty {
  margin: 0;
  font-size: var(--text-xs, 0.75rem);
  color: var(--color-text-muted, #59636e);
}

.preview-title {
  margin: 0;
  font-size: var(--text-base, 1.125rem);
}

.preview-blocks {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.preview-block {
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  padding: 0.5rem 0.65rem;
}

.preview-block--shared {
  background: var(--color-surface-muted, #f6f8fa);
}

.preview-block-head {
  display: flex;
  gap: 0.4rem;
  font-size: 0.7rem;
  color: var(--color-text-muted, #59636e);
  text-transform: uppercase;
}

.preview-heading {
  margin: 0.25rem 0 0;
  font-weight: 600;
}

.preview-text {
  margin: 0.2rem 0 0;
  font-size: var(--text-sm, 0.875rem);
}

.preview-cta {
  display: inline-block;
  margin-top: 0.35rem;
  padding: 0.25rem 0.6rem;
  border: 1px solid var(--color-text, #0969da);
  border-radius: var(--radius-sm, 6px);
  color: var(--color-text, #0969da);
  text-decoration: none;
  font-size: var(--text-xs, 0.75rem);
}
</style>
