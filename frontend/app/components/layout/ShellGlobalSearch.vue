<script setup lang="ts">
import FxButton from '~/components/ui/FxButton.vue'
import { computed, nextTick, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useMagicKeys } from '@vueuse/core'
import { FxTextField, FxModal, FxEmpty } from '~/components/ui/controls'
import FxIcon from '~/components/ui/FxIcon.vue'
import type { SidebarEntry } from '~/core/contracts/shell.contracts'
import { useSessionStore } from '~/stores/session.store'
import {
  getScopedSearchProvider,
  getSearchTargetVerifier,
  useShellStore,
  type ScopedSearchHit,
} from '~/stores/shell.store'

type SearchHitKind = 'section' | 'page' | 'tab'

interface SearchHit {
  readonly key: string
  readonly kind: SearchHitKind
  readonly title: string
  readonly context: string
  readonly route: string
  readonly icon: string
  readonly searchText: string
}

interface SearchGroup {
  readonly kind: SearchHitKind
  readonly label: string
  readonly items: readonly SearchHit[]
}

interface HighlightPart {
  readonly text: string
  readonly match: boolean
}

interface SavedScrollState {
  readonly winX: number
  readonly winY: number
  readonly workspaceTop: number
  readonly workspaceLeft: number
}

const GROUP_ORDER: readonly { kind: SearchHitKind; label: string }[] = [
  { kind: 'section', label: 'Разделы' },
  { kind: 'page', label: 'Страницы разделов' },
  { kind: 'tab', label: 'Вкладки' },
]

function splitHighlight(text: string, rawQuery: string): HighlightPart[] {
  const needle = rawQuery.trim().toLowerCase()
  if (!needle) return [{ text, match: false }]
  const lower = text.toLowerCase()
  const parts: HighlightPart[] = []
  let cursor = 0
  let idx = lower.indexOf(needle, cursor)
  while (idx !== -1) {
    if (idx > cursor) {
      parts.push({ text: text.slice(cursor, idx), match: false })
    }
    parts.push({ text: text.slice(idx, idx + needle.length), match: true })
    cursor = idx + needle.length
    idx = lower.indexOf(needle, cursor)
  }
  if (cursor < text.length) {
    parts.push({ text: text.slice(cursor), match: false })
  }
  return parts.length ? parts : [{ text, match: false }]
}

function collectHits(entries: readonly SidebarEntry[], groupTrail: readonly string[] = []): SearchHit[] {
  const hits: SearchHit[] = []
  for (const entry of entries) {
    if (entry.type === 'group') {
      if (entry.children?.length) {
        hits.push(...collectHits(entry.children, [...groupTrail, entry.title]))
      }
      continue
    }

    const groupContext = groupTrail.join(' / ')
    if (entry.route) {
      const context = groupContext || 'Раздел'
      hits.push({
        key: `sec:${entry.id}`,
        kind: 'section',
        title: entry.title,
        context,
        route: entry.route,
        icon: entry.icon ?? 'dot',
        searchText: `${entry.title} ${context} ${entry.route}`.toLowerCase(),
      })
    }
    for (const top of entry.top_menu ?? []) {
      const pageContext = groupContext ? `${groupContext} · ${entry.title}` : entry.title
      hits.push({
        key: `top:${entry.id}:${top.id}`,
        kind: 'page',
        title: top.title,
        context: pageContext,
        route: top.route,
        icon: top.icon ?? entry.icon ?? 'dot',
        searchText: `${top.title} ${pageContext} ${top.route}`.toLowerCase(),
      })
      for (const child of top.children ?? []) {
        const subContext = `${entry.title} · ${top.title}`
        hits.push({
          key: `sub:${entry.id}:${top.id}:${child.id}`,
          kind: 'page',
          title: child.title,
          context: subContext,
          route: child.route,
          icon: child.icon ?? top.icon ?? entry.icon ?? 'dot',
          searchText: `${child.title} ${subContext} ${child.route}`.toLowerCase(),
        })
      }
    }
    for (const tab of entry.workspace_rail?.tabs ?? []) {
      const tabContext = groupContext ? `${groupContext} · ${entry.title}` : entry.title
      hits.push({
        key: `rail:${entry.id}:${tab.id}`,
        kind: 'tab',
        title: tab.title,
        context: tabContext,
        route: tab.route,
        icon: tab.icon,
        searchText: `${tab.title} ${tabContext} ${tab.route}`.toLowerCase(),
      })
    }
  }
  return hits
}

const router = useRouter()
const session = useSessionStore()
const shell = useShellStore()

const F1_FORBIDDEN_SEARCH_COMMANDS = new Set([
  'new_receipt',
  'create_invoice',
  'create_document',
  'ledger.manual_memo',
  'post_entry',
])

const query = ref('')
const activeIndex = ref(0)
const remoteHits = ref<SearchHit[]>([])
const remoteTotalCount = ref<number | null>(null)
const remoteCursor = ref<string | null>(null)
const remoteStatus = ref<'idle' | 'loading' | 'ready' | 'denied' | 'unavailable' | 'stale_cursor'>('idle')
const remoteNotice = ref('')
const seenCursors = new Set<string>()
let savedScroll: SavedScrollState | null = null
let savedTrigger: HTMLElement | null = null
let scopeChangedWhileOpen = false
let searchAbort: AbortController | null = null
let searchSeq = 0
let openSeq = 0
const searchListRef = ref<HTMLElement | null>(null)

const scopedBootstrap = computed(() => {
  if (session.protectedViewHidden || session.isAccessExpired) return null
  const boot = shell.bootstrap
  if (!boot) return null
  if (
    boot.tenant.account_id !== session.activeAccountId ||
    boot.context.company_id !== session.activeCompanyId ||
    boot.context.active_role_id !== session.activeRoleId ||
    boot.context.role_epoch !== session.sessionEpoch
  ) {
    return null
  }
  return boot
})

const searchEnabled = computed(
  () => scopedBootstrap.value?.topbar_actions.global_search_enabled !== false,
)

const scopeKey = computed(() => JSON.stringify(session.queryScope))

function cancelPendingSearch(): void {
  searchSeq++
  openSeq++
  searchAbort?.abort()
  searchAbort = null
}

function clearSearchResults(): void {
  remoteHits.value = []
  remoteTotalCount.value = null
  remoteCursor.value = null
  remoteStatus.value = 'idle'
  remoteNotice.value = ''
  seenCursors.clear()
  activeIndex.value = 0
}

function isSafeSearchHit(hit: ScopedSearchHit): boolean {
  if (!hit.route.startsWith('/') || hit.route.startsWith('//')) return false
  const lower = `${hit.key} ${hit.title} ${hit.route}`.toLowerCase()
  for (const forbidden of F1_FORBIDDEN_SEARCH_COMMANDS) {
    if (lower.includes(forbidden)) return false
  }
  return true
}

async function runScopedSearch(opts?: { append?: boolean; cursor?: string | null }): Promise<void> {
  const provider = getScopedSearchProvider()
  if (!provider || !scopedBootstrap.value || !searchEnabled.value) return
  const append = Boolean(opts?.append)
  const requestedCursor = append ? (opts?.cursor ?? remoteCursor.value) : null
  if (append && (!requestedCursor || seenCursors.has(requestedCursor))) {
    remoteStatus.value = 'stale_cursor'
    remoteCursor.value = null
    remoteNotice.value = 'Курсор устарел. Повторите поиск.'
    return
  }
  if (!append) {
    seenCursors.clear()
    remoteCursor.value = null
    remoteHits.value = []
    remoteTotalCount.value = null
  } else if (requestedCursor) {
    seenCursors.add(requestedCursor)
  }

  searchAbort?.abort()
  const controller = new AbortController()
  searchAbort = controller
  const seq = ++searchSeq
  const expectedScope = scopeKey.value
  const expectedGen = session.clientGeneration
  const expectedPolicy = session.policyEpoch
  const expectedQuery = query.value
  remoteStatus.value = 'loading'
  remoteNotice.value = ''

  try {
    const res = await provider({
      query: expectedQuery,
      cursor: requestedCursor,
      scopeKey: expectedScope,
      generation: expectedGen,
      policyEpoch: expectedPolicy,
      signal: controller.signal,
    })
    if (
      seq !== searchSeq ||
      controller.signal.aborted ||
      scopeKey.value !== expectedScope ||
      session.clientGeneration !== expectedGen ||
      session.policyEpoch !== expectedPolicy ||
      session.protectedViewHidden ||
      session.isAccessExpired ||
      query.value !== expectedQuery
    ) {
      return
    }
    if (
      res.scopeKey !== expectedScope ||
      res.generation !== expectedGen ||
      (res.policyEpoch !== undefined && res.policyEpoch !== expectedPolicy)
    ) {
      clearSearchResults()
      remoteStatus.value = 'denied'
      remoteNotice.value = 'Выдача устарела после смены области или прав.'
      return
    }
    const safeItems = res.items.filter(isSafeSearchHit).map<SearchHit>((item) => ({
      ...item,
      searchText: `${item.title} ${item.context} ${item.route}`.toLowerCase(),
    }))
    if (res.nextCursor && (res.nextCursor === requestedCursor || seenCursors.has(res.nextCursor))) {
      remoteCursor.value = null
      remoteNotice.value = 'Повторный курсор остановлен. Обновите поиск.'
    } else {
      remoteCursor.value = res.nextCursor
    }
    remoteHits.value = append ? [...remoteHits.value, ...safeItems] : safeItems
    remoteTotalCount.value = res.totalCount
    remoteStatus.value = 'ready'
    activeIndex.value = 0
    await nextTick()
    await nextTick()
    if (seq === searchSeq && safeItems.length > 0 && shell.globalSearchOpen) {
      const key = safeItems[0]!.key
      const escaped = typeof CSS !== 'undefined' && typeof CSS.escape === 'function' ? CSS.escape(key) : key.replace(/["\\]/g, '\\$&')
      const root = searchListRef.value ?? (typeof document !== 'undefined' ? document : null)
      const firstRow = root?.querySelector<HTMLElement>(`[data-search-hit-key="${escaped}"]`)
      firstRow?.focus({ preventScroll: true })
    }
  } catch {
    if (seq !== searchSeq || controller.signal.aborted) return
    clearSearchResults()
    remoteStatus.value = 'unavailable'
    remoteNotice.value = 'Поиск временно недоступен. Повторите попытку.'
  }
}

function captureRestorePoint(): void {
  if (typeof window === 'undefined' || typeof document === 'undefined') return
  const active = document.activeElement
  savedTrigger = active instanceof HTMLElement && active !== document.body ? active : null
  const workspace = document.querySelector<HTMLElement>('.fx-shell__workspace')
  savedScroll = {
    winX: window.scrollX,
    winY: window.scrollY,
    workspaceTop: workspace?.scrollTop ?? 0,
    workspaceLeft: workspace?.scrollLeft ?? 0,
  }
}

async function restoreAfterClose(): Promise<void> {
  const scroll = savedScroll
  const trigger = savedTrigger
  const skipRestore = scopeChangedWhileOpen
  savedScroll = null
  savedTrigger = null
  scopeChangedWhileOpen = false
  if (skipRestore || !scroll || typeof window === 'undefined' || typeof document === 'undefined') {
    return
  }
  await nextTick()
  const workspace = document.querySelector<HTMLElement>('.fx-shell__workspace')
  if (workspace) {
    workspace.scrollTop = scroll.workspaceTop
    workspace.scrollLeft = scroll.workspaceLeft
  }
  window.scrollTo({ left: scroll.winX, top: scroll.winY })
  if (trigger?.isConnected) {
    trigger.focus({ preventScroll: true })
  }
}

watch(
  [
    () => session.queryScope,
    () => session.protectedViewHidden,
    () => session.policyEpoch,
    () => session.isAccessExpired,
  ],
  () => {
    cancelPendingSearch()
    clearSearchResults()
    query.value = ''
    scopeChangedWhileOpen = true
    savedScroll = null
    savedTrigger = null
    shell.setGlobalSearchOpen(false)
  },
  { flush: 'sync' },
)

watch(
  () => shell.globalSearchOpen,
  (open) => {
    if (open) {
      if (!searchEnabled.value || !scopedBootstrap.value) {
        shell.setGlobalSearchOpen(false)
        return
      }
      scopeChangedWhileOpen = false
      activeIndex.value = 0
      captureRestorePoint()
      if (getScopedSearchProvider()) {
        void runScopedSearch({ append: false })
      }
    } else {
      cancelPendingSearch()
      clearSearchResults()
    }
  },
  { flush: 'sync' },
)

watch(query, () => {
  activeIndex.value = 0
  cancelPendingSearch()
  if (shell.globalSearchOpen) {
    if (getScopedSearchProvider()) {
      void runScopedSearch({ append: false })
    } else {
      searchAbort = new AbortController()
    }
  }
})

const keys = useMagicKeys()
const cmdK = keys['Meta+K']
const ctrlK = keys['Ctrl+K']

watch([cmdK, ctrlK], ([a, b]) => {
  if ((a || b) && scopedBootstrap.value && searchEnabled.value) {
    shell.setGlobalSearchOpen(true)
  }
})

const hasRemoteProvider = computed(() => getScopedSearchProvider() !== null)

const allHits = computed<SearchHit[]>(() => {
  if (!scopedBootstrap.value) return []
  if (hasRemoteProvider.value) return remoteHits.value
  const entries = scopedBootstrap.value.navigation.sidebar ?? []
  return collectHits(entries)
})

const filteredHits = computed<SearchHit[]>(() => {
  if (hasRemoteProvider.value) return allHits.value
  const q = query.value.trim().toLowerCase()
  if (!q) return allHits.value.slice(0, 12)
  return allHits.value.filter((h) => h.searchText.includes(q)).slice(0, 18)
})

const visibleTotalCount = computed<number>(() =>
  hasRemoteProvider.value
    ? (remoteTotalCount.value ?? remoteHits.value.length)
    : filteredHits.value.length,
)

const groupedHits = computed<SearchGroup[]>(() =>
  GROUP_ORDER.map(({ kind, label }) => ({
    kind,
    label,
    items: filteredHits.value.filter((hit) => hit.kind === kind),
  })).filter((group) => group.items.length > 0),
)

const orderedHits = computed<SearchHit[]>(() => groupedHits.value.flatMap((g) => g.items))

const activeHitKey = computed(() => orderedHits.value[activeIndex.value]?.key ?? null)

function handleUpdateShow(open: boolean): void {
  if (!open) {
    cancelPendingSearch()
  }
  shell.setGlobalSearchOpen(open)
}

async function openHit(hit: SearchHit): Promise<void> {
  const originScope = scopeKey.value
  const originGen = session.clientGeneration
  const originPolicy = session.policyEpoch
  const myOpenSeq = ++openSeq
  if (!scopedBootstrap.value || session.protectedViewHidden || session.isAccessExpired) {
    clearSearchResults()
    shell.setGlobalSearchOpen(false)
    return
  }
  const verifier = getSearchTargetVerifier()
  if (verifier) {
    const controller = new AbortController()
    const outcome = await verifier({
      hit,
      scopeKey: originScope,
      generation: originGen,
      policyEpoch: originPolicy,
      signal: controller.signal,
    })
    if (
      myOpenSeq !== openSeq ||
      originScope !== scopeKey.value ||
      originGen !== session.clientGeneration ||
      originPolicy !== session.policyEpoch ||
      session.protectedViewHidden ||
      session.isAccessExpired
    ) {
      return
    }
    if (outcome !== 'allow') {
      clearSearchResults()
      remoteStatus.value = outcome === 'deny' ? 'denied' : 'unavailable'
      remoteNotice.value =
        outcome === 'deny'
          ? 'Доступ к объекту отозван. Повторите поиск.'
          : 'Не удалось проверить доступ к объекту.'
      return
    }
  }
  cancelPendingSearch()
  clearSearchResults()
  shell.setGlobalSearchOpen(false)
  query.value = ''
  if (originScope !== scopeKey.value) return
  await router.push(hit.route)
}

function handleEnter(): void {
  const target = orderedHits.value[activeIndex.value] ?? orderedHits.value[0]
  if (target) void openHit(target)
}

function handleMove(delta: number): void {
  const total = orderedHits.value.length
  if (!total) return
  activeIndex.value = (activeIndex.value + delta + total) % total
}

function handleKeydown(event: KeyboardEvent): void {
  if (event.key === 'Enter') {
    event.preventDefault()
    handleEnter()
  } else if (event.key === 'ArrowDown') {
    event.preventDefault()
    handleMove(1)
  } else if (event.key === 'ArrowUp') {
    event.preventDefault()
    handleMove(-1)
  }
}

function handleResetQuery(): void {
  query.value = ''
  clearSearchResults()
}

defineExpose({ runScopedSearch, clearSearchResults, openHit, remoteTotalCount, remoteCursor, remoteStatus, remoteNotice, visibleTotalCount })
</script>

<template>
  <FxModal
    :show="shell.globalSearchOpen"
    preset="card"
    class="fx-search-modal"
    style="width: 580px; max-width: calc(100vw - 32px)"
    :bordered="false"
    @update:show="handleUpdateShow"
    @after-leave="restoreAfterClose"
  >
    <template #header>
      <div class="fx-search__header">
        <span>Глобальный поиск</span>
        <span v-if="scopedBootstrap?.context.company_name" class="fx-search__scope">
          {{ scopedBootstrap.context.company_name }}
        </span>
        <span
          v-if="scopedBootstrap && (remoteStatus === 'ready' || !hasRemoteProvider)"
          data-testid="search-result-count"
          class="fx-search__scope"
        >
          {{ visibleTotalCount }}
        </span>
      </div>
    </template>
    <div :key="scopeKey" class="fx-search">
      <FxTextField
        v-model:value="query"
        autofocus
        clearable
        size="large"
        aria-label="Поиск разделов, страниц и вкладок"
        placeholder="Поиск разделов, страниц и вкладок…"
        @keydown="handleKeydown"
      >
        <template #prefix>
          <FxIcon name="search" :size="16" />
        </template>
      </FxTextField>

      <p v-if="remoteNotice" role="alert" data-testid="search-notice" class="fx-search__notice">
        {{ remoteNotice }}
      </p>

      <div
        v-if="groupedHits.length > 0"
        ref="searchListRef"
        class="fx-search__list"
        role="listbox"
        aria-label="Результаты поиска"
      >
        <section
          v-for="group in groupedHits"
          :key="group.kind"
          class="fx-search__group"
          :aria-label="group.label"
        >
          <div class="fx-search__group-label">{{ group.label }}</div>
          <FxButton
            v-for="hit in group.items"
            :key="hit.key"
            text
            role="option"
            :data-search-hit-key="hit.key"
            :aria-selected="hit.key === activeHitKey"
            class="fx-search__row"
            :class="{ '--active': hit.key === activeHitKey }"
            @click="openHit(hit)"
          >
            <span class="fx-search__icon-wrap">
              <FxIcon :name="hit.icon" :size="16" class="fx-search__icon" />
            </span>
            <span class="fx-search__body">
              <span class="fx-search__title">
                <template
                  v-for="(part, i) in splitHighlight(hit.title, query)"
                  :key="i"
                >
                  <mark v-if="part.match" class="fx-search__mark">{{ part.text }}</mark>
                  <span v-else>{{ part.text }}</span>
                </template>
              </span>
              <span class="fx-search__context">{{ hit.context }}</span>
            </span>
            <span class="fx-search__route">{{ hit.route }}</span>
          </FxButton>
        </section>
      </div>

      <div v-else class="fx-search__empty-wrap">
        <FxEmpty
          :description="`Ничего не найдено по запросу «${query.trim()}»`"
        >
          <template #extra>
            <FxButton size="small" @click="handleResetQuery">Сбросить запрос</FxButton>
          </template>
        </FxEmpty>
      </div>
    </div>
  </FxModal>
</template>

<style scoped lang="scss">
.fx-search {
  display: flex;
  flex-direction: column;
  gap: 12px;

  &__header {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
  }

  &__scope {
    @include fx-truncate;
    padding: 2px 8px;
    border-radius: var(--radius-full);
    background: var(--color-bg-subtle);
    color: var(--color-text-muted);
    font-size: var(--text-xs);
    font-weight: 500;
  }

  &__list {
    display: flex;
    flex-direction: column;
    gap: 10px;
    max-height: 360px;
    overflow-y: auto;
    @include fx-scrollbar;
  }

  &__group {
    display: flex;
    flex-direction: column;
    gap: 2px;
  }

  &__group-label {
    padding: 2px 10px 4px;
    font-size: 11px;
    font-weight: 600;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    color: var(--color-text-muted);
  }

  &__row {
    @include fx-focus-ring;
    @include fx-interactive-item;
    display: flex;
    align-items: center;
    gap: 10px;
    width: 100%;
    padding: 8px 10px;
    border: 0;
    border-radius: var(--radius-md);
    background: transparent;
    color: var(--color-text);
    cursor: pointer;
    text-align: left;

    &:hover,
    &.--active {
      background: var(--color-shell-sidebar-hover);
    }
  }

  &__icon-wrap {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 28px;
    height: 28px;
    border-radius: var(--radius-sm);
    background: var(--color-shell-sidebar-active);
    flex-shrink: 0;
  }

  &__icon {
    color: var(--color-action-primary);
  }

  &__body {
    display: flex;
    flex-direction: column;
    min-width: 0;
    flex: 1;
    gap: 1px;
  }

  &__title {
    @include fx-truncate;
    font-size: var(--text-base);
    font-weight: 500;
    color: var(--color-text);
  }

  &__mark {
    padding: 0 2px;
    border-radius: 3px;
    background: color-mix(in srgb, var(--color-action-primary) 22%, transparent);
    color: inherit;
  }

  &__context {
    @include fx-truncate;
    font-size: var(--text-xs);
    color: var(--color-text-muted);
  }

  &__route {
    @include fx-truncate;
    max-width: 160px;
    font-family: var(--font-mono);
    font-size: 11px;
    color: var(--color-text-muted);

    @include fx-respond-below($bp-mobile) {
      display: none;
    }
  }

  &__empty-wrap {
    padding: 16px 8px;
  }
}

:global(.fx-search-modal) {
  @media (max-width: 768px) {
    width: 100vw !important;
    max-width: 100vw !important;
    height: 100dvh;
    max-height: 100dvh;
    margin: 0 !important;
    border-radius: 0 !important;
    display: flex;
    flex-direction: column;
  }
}

:global(.fx-search-modal .n-card__content) {
  @media (max-width: 768px) {
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
  }
}

@include fx-respond-below($bp-mobile) {
  .fx-search {
    flex: 1;
    min-height: 0;

    &__list {
      flex: 1;
      max-height: none;
    }
  }
}
</style>
