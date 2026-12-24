<script setup lang="ts">
import { computed, inject, onScopeDispose, ref, shallowRef, watch } from 'vue'
import { useRevisions, type DocumentRevision, type HistoryEditEvidence } from '@vaulter/vue'
import {
  buildSemanticHistoryDiff,
  createIsolatedSchema,
  parseHistorySnapshot,
  groupRevisionsByWorkSession,
  pickDefaultComparisonPair,
  type SemanticChangeItem,
  type SemanticHistoryResult,
} from '@vaulter/editor-pro-vue'
import { Check, ChevronDown, ChevronRight, GitCompare, History, RefreshCw, Sparkles } from 'lucide-vue-next'
import FxButton from '~/components/ui/FxButton.vue'
import { FxIconBox, FxSelect, FxSpin, FxTag } from '~/components/ui/controls'
import { localDate, useWorkspace } from '~/composables/useWorkspace'
import { documentContext } from './useDocumentSession'

export type HistoryComparePayload = {
  mode: 'compare' | 'single'
  fromMeta: DocumentRevision | null
  toMeta: DocumentRevision
  fromContent: Record<string, unknown>
  toContent: Record<string, unknown> | null
  evidence: HistoryEditEvidence | null
  semantic: SemanticHistoryResult
  baseUnavailable: boolean
  basis: 'review_pin' | 'work_group' | 'previous' | 'last_seen' | 'manual' | 'single'
}

const props = defineProps<{
  id: string
  activeChangeKey?: string | null
  compareOpen?: boolean
}>()

const emit = defineEmits<{
  openCompare: [payload: HistoryComparePayload]
  selectChange: [key: string]
  closeCompare: []
}>()

const context = inject(documentContext)
if (!context) throw new Error('Нет контекста документа')
const { name } = useWorkspace({ view: 'drive' })
const { revisions, loading, list, loadMore, cursor, error, comparePair, clearCache } = useRevisions(
  props.id,
  context.adapter.client,
)

const compareSchema = createIsolatedSchema()

const manualMode = ref(false)
const sinceLastView = ref(false)
const showAllSaves = ref(false)
const showFormatEdits = ref(false)
const actorFilter = ref<string>('all')
const fromId = ref<string | null>(null)
const toId = ref<string | null>(null)
const busy = ref(false)
const failed = ref(false)
const markingSeen = ref(false)
const markedNotice = ref(false)
const newerAvailable = ref(false)
const baseUnavailable = ref(false)
const activePayload = shallowRef<HistoryComparePayload | null>(null)
const noChangesSinceReview = ref(false)
const lastSeenMissing = ref(false)
let seq = 0

function resolvePerson(actorId: string | null | undefined): string {
  if (!actorId) return 'Участник'
  const resolved = name(actorId)?.trim()
  if (!resolved || resolved === actorId || /^[0-9a-f-]{36}$/i.test(resolved) || resolved.includes('@')) {
    return 'Участник'
  }
  return resolved
}

const revisionState = computed(() => context.current()?.revision)
const reviewPin = computed(() => revisionState.value?.latestReviewPin ?? null)
const lastSeen = revisionState.value?.lastSeen ?? null
const pinIds = computed(() => reviewPin.value ? new Set([reviewPin.value.revisionId]) : new Set<string>())
const groups = computed(() => groupRevisionsByWorkSession(revisions.value, { pinIds: pinIds.value }))

const revisionOptions = computed(() =>
  revisions.value.map((r) => ({
    value: r.id,
    label: `№${r.number} · ${localDate(r.created_at, true)}${r.label ? ` · ${r.label}` : ''}${r.is_head ? ' (текущая)' : ''}`,
  })),
)

const actorOptions = computed(() => {
  const seen = new Set<string>()
  const sem = activePayload.value?.semantic
  if (sem) {
    for (const a of sem.attributionSummary.actors) seen.add(a)
  }
  return [
    { value: 'all', label: 'Все участники' },
    ...[...seen].map((id) => ({ value: id, label: resolvePerson(id) })),
  ]
})

const filteredItems = computed(() => {
  const items = activePayload.value?.semantic.items ?? []
  if (actorFilter.value === 'all') return items
  return items.filter((item) => item.attributions.some((a) => a.actor === actorFilter.value))
})

const formatItems = computed(() => activePayload.value?.semantic.formatItems ?? [])

const attributionBanner = computed(() => {
  const sum = activePayload.value?.semantic.attributionSummary
  if (!sum || activePayload.value?.mode !== 'compare') return ''
  if (sum.reason === 'generation_changed') return 'Поколение документа изменилось — авторство отдельных правок недоступно.'
  if (sum.reason === 'truncated') return 'Показаны не все записи правок. Авторство может быть неполным.'
  if (sum.reason === 'missing_revisions') return 'Часть промежуточных версий не вошла в выборку — авторство может быть неполным.'
  if (sum.completeness === 'unavailable') return 'Авторство отдельных правок недоступно.'
  if (sum.completeness === 'partial') return 'Для части блоков авторство отдельных правок недоступно.'
  return ''
})

function sectionLabel(item: SemanticChangeItem): string {
  return item.sectionPath.length ? item.sectionPath.join(' › ') : 'Документ'
}

function itemSummary(item: SemanticChangeItem): string {
  if (item.kind === 'rewrite') {
    const snippet = item.afterText.slice(0, 88)
    return `Переписан абзац «${snippet}${item.afterText.length > 88 ? '…' : ''}»`
  }
  if (item.kind === 'insert') {
    const snippet = item.afterText.slice(0, 72)
    return `Добавлен фрагмент «${snippet}${item.afterText.length > 72 ? '…' : ''}»`
  }
  if (item.kind === 'delete') {
    const snippet = item.beforeText.slice(0, 72)
    return `Удалён фрагмент «${snippet}${item.beforeText.length > 72 ? '…' : ''}»`
  }
  if (item.kind === 'move') {
    if (item.movedFrom && item.movedTo) return `Перенесено (${item.movedFrom} → ${item.movedTo})`
    const snippet = (item.afterText || item.beforeText).slice(0, 72)
    return snippet ? `Перемещён фрагмент «${snippet}${(item.afterText || item.beforeText).length > 72 ? '…' : ''}»` : 'Перемещён блок'
  }
  if (item.kind === 'table_change') {
    return 'Изменена таблица'
  }
  if (item.kind === 'structure') {
    return 'Изменена структура блока'
  }
  if (item.criticalChanges.length > 0) {
    const c = item.criticalChanges[0]!
    if (c.before && c.after) return `${c.before} → ${c.after}`
    return c.after ? `Добавлено: ${c.after}` : `Удалено: ${c.before}`
  }
  return item.afterText.slice(0, 88) || item.beforeText.slice(0, 88) || 'Правка текста'
}

function attributionLine(item: SemanticChangeItem): string {
  if (!item.attributions.length) return 'Авторство недоступно'
  return item.attributions.map((a) => {
    const person = resolvePerson(a.actor)
    return a.aiAssisted ? `${person} с помощью Vaulter AI` : person
  }).join(', ')
}

function parseDocSafe(raw: unknown) {
  return parseHistorySnapshot(raw, compareSchema)
}

function buildSemantic(fromContent: Record<string, unknown> | null, toContent: Record<string, unknown>, evidence: HistoryEditEvidence | null) {
  const fromDoc = parseDocSafe(fromContent ?? { type: 'doc', content: [] })
  const toDoc = parseDocSafe(toContent)
  return buildSemanticHistoryDiff(fromDoc, toDoc, { editEvidence: evidence })
}

async function runCompare(
  nextFromId: string | null,
  nextToId: string,
  basis: HistoryComparePayload['basis'],
): Promise<HistoryComparePayload | null> {
  const ticket = ++seq
  activePayload.value = null
  actorFilter.value = 'all'
  if (props.compareOpen) emit('closeCompare')
  busy.value = true
  failed.value = false
  baseUnavailable.value = false
  noChangesSinceReview.value = false
  lastSeenMissing.value = false
  markedNotice.value = false
  fromId.value = nextFromId
  toId.value = nextToId
  try {
    if (nextFromId && nextFromId === nextToId) {
      const same = await comparePair(null, nextToId)
      context!.adapter.assertCurrent()
      if (ticket !== seq) return null
      noChangesSinceReview.value = basis === 'review_pin' || basis === 'last_seen'
      const semantic = buildSemantic(same.to.content as Record<string, unknown>, same.to.content as Record<string, unknown>, null)
      const payload: HistoryComparePayload = {
        mode: 'single',
        fromMeta: same.toMeta,
        toMeta: same.toMeta,
        fromContent: same.to.content as Record<string, unknown>,
        toContent: null,
        evidence: null,
        semantic,
        baseUnavailable: false,
        basis,
      }
      activePayload.value = payload
      return payload
    }
    const result = await comparePair(nextFromId, nextToId)
    context!.adapter.assertCurrent()
    if (ticket !== seq) return null
    baseUnavailable.value = result.baseUnavailable
    let evidence: HistoryEditEvidence | null = null
    if (result.fromMeta && !result.baseUnavailable) {
      const [earlier, later] = result.fromMeta.number < result.toMeta.number
        ? [result.fromMeta, result.toMeta] : [result.toMeta, result.fromMeta]
      evidence = earlier.collab_epoch !== later.collab_epoch
        ? { items: [], truncated: false, epochChanged: true }
        : await context!.adapter.historyEdits(props.id, later.id, earlier.id).catch((err) => {
            if ([401, 403, 404, 410].includes((err as { status?: number })?.status ?? 0)) throw err
            return null
          })
      context!.adapter.assertCurrent()
      if (ticket !== seq) return null
    }
    const fromContent = (result.from?.content ?? result.to.content) as Record<string, unknown>
    const toContent = result.from ? (result.to.content as Record<string, unknown>) : null
    const semantic = buildSemantic(fromContent, toContent ?? fromContent, evidence)
    const payload: HistoryComparePayload = {
      mode: result.from ? 'compare' : 'single',
      fromMeta: result.fromMeta,
      toMeta: result.toMeta,
      fromContent,
      toContent,
      evidence,
      semantic,
      baseUnavailable: result.baseUnavailable,
      basis,
    }
    activePayload.value = payload
    fromId.value = result.fromMeta?.id ?? null
    toId.value = result.toMeta.id
    return payload
  } catch (caught) {
    if (ticket === seq) {
      const status = (caught as { status?: number })?.status
      if (status && [401, 403, 404, 410].includes(status)) {
        clearCache()
        activePayload.value = null
      }
      failed.value = true
    }
    return null
  } finally {
    if (ticket === seq) busy.value = false
  }
}

function invalidateHistory() {
  seq++
  clearCache()
  activePayload.value = null
  busy.value = false
  actorFilter.value = 'all'
  if (props.compareOpen) emit('closeCompare')
}

onScopeDispose(() => { seq++; clearCache() })
watch(error, (err) => {
  if ([401, 403, 404, 410].includes((err as { status?: number })?.status ?? 0)) {
    invalidateHistory()
    revisions.value = []
    cursor.value = null
  }
}, { flush: 'sync' })

async function openDefault() {
  invalidateHistory()
  const ticket = seq
  const rows = await list().catch(() => [])
  if (ticket !== seq) return
  newerAvailable.value = false
  if (!rows.length) {
    activePayload.value = null
    return
  }
  const head = rows[0]!
  if (sinceLastView.value) {
    const seen = lastSeen
    if (!seen?.revisionId) {
      const fallback = await runCompare(rows[1]?.id ?? null, head.id, rows[1] ? 'previous' : 'single')
      if (fallback) lastSeenMissing.value = true
      return
    }
    await runCompare(seen.revisionId, head.id, 'last_seen')
    return
  }
  if (reviewPin.value && !rows.some(r => r.id === reviewPin.value?.revisionId)) {
    await runCompare(reviewPin.value.revisionId, head.id, 'review_pin')
    return
  }
  const picked = pickDefaultComparisonPair(rows, {
    reviewPinId: reviewPin.value?.revisionId ?? null,
    pinIds: pinIds.value,
  })
  if (picked.mode === 'empty' || !picked.to) {
    activePayload.value = null
    return
  }
  await runCompare(picked.from?.id ?? null, picked.to.id, picked.basis === 'empty' ? 'single' : picked.basis)
}

async function applyManualPair() {
  if (!toId.value) return
  const payload = await runCompare(fromId.value, toId.value, 'manual')
  if (payload) emit('openCompare', payload)
}

function showOnSheet(item?: SemanticChangeItem) {
  if (!activePayload.value) return
  emit('openCompare', activePayload.value)
  if (item) emit('selectChange', item.key)
}

async function markSeen() {
  const targetRevId = activePayload.value?.toMeta.id
  if (!targetRevId || markingSeen.value) return
  markingSeen.value = true
  try {
    await context!.adapter.markRevisionSeen(props.id, targetRevId)
    if (activePayload.value?.toMeta.id === targetRevId) markedNotice.value = true
    await context!.refresh()
  } catch {
    markedNotice.value = false
  } finally {
    markingSeen.value = false
  }
}

async function applyNewerHead() {
  newerAvailable.value = false
  const head = revisions.value[0]
  if (!head) return
  const payload = await runCompare(fromId.value, head.id, activePayload.value?.basis ?? 'previous')
  if (payload) emit('openCompare', payload)
}

async function openForRevision(revisionId: string): Promise<HistoryComparePayload | null> {
  const ticket = ++seq
  let rows = revisions.value
  if (!rows.length) rows = await list().catch(() => [])
  let idx = rows.findIndex((r) => r.id === revisionId)
  const visited = new Set<string>()
  while (ticket === seq && (idx === -1 || idx === rows.length - 1) && cursor.value?.next_cursor) {
    const before = cursor.value.next_cursor
    if (visited.has(before)) return null
    visited.add(before)
    rows = await loadMore().catch(() => rows)
    idx = rows.findIndex((r) => r.id === revisionId)
    if (cursor.value?.next_cursor === before) break
  }
  if (ticket !== seq || idx === -1) return null
  const target = rows[idx]!
  const prev = rows[idx + 1] ?? null
  const payload = await runCompare(prev?.id ?? null, target.id, prev ? 'previous' : 'single')
  if (payload) emit('openCompare', payload)
  return payload
}

async function refresh() {
  if (failed.value && toId.value) await runCompare(fromId.value, toId.value, 'manual')
  else await openDefault()
}

defineExpose({ openForRevision, refresh, clearCache })

watch(
  () => context.current()?.revision.head.revisionId,
  (nextHead, prevHead) => {
    if (!prevHead) {
      void openDefault()
      return
    }
    if (nextHead && nextHead !== prevHead) {
      void list().then(() => {
        if (activePayload.value && activePayload.value.toMeta.id !== nextHead) {
          newerAvailable.value = true
        }
      }).catch(() => {})
    }
  },
  { immediate: true },
)

watch(sinceLastView, () => {
  void openDefault()
})

watch(() => props.id, () => {
  invalidateHistory()
  newerAvailable.value = false
})

function basisLabel(payload: HistoryComparePayload): string {
  switch (payload.basis) {
    case 'review_pin': return 'С последней проверки'
    case 'last_seen': return 'С прошлого просмотра'
    case 'work_group': return 'Перед последней группой правок'
    case 'previous': return 'С предыдущей доступной версией'
    case 'single': return 'Единственный сохранённый снимок'
    default: return 'Выбранная пара версий'
  }
}
</script>

<template>
  <div class="history" data-testid="document-history-panel">
    <div class="history-controls">
      <FxButton
        size="tiny"
        :type="manualMode ? 'primary' : 'default'"
        secondary
        data-action="toggle-compare-picker"
        @click="manualMode = !manualMode"
      >
        <template #icon><FxIconBox :component="GitCompare" :size="14" /></template>
        Сравнить версии
      </FxButton>
      <FxButton
        size="tiny"
        :type="sinceLastView ? 'primary' : 'default'"
        secondary
        data-action="toggle-since-last-view"
        @click="sinceLastView = !sinceLastView"
      >
        <template #icon><FxIconBox :component="History" :size="14" /></template>
        С моего прошлого просмотра
      </FxButton>
    </div>

    <div v-if="manualMode && revisions.length > 1" class="pair-picker" data-testid="history-pair-picker">
      <label>
        <span>Исходная версия (Раньше)</span>
        <FxSelect v-model:value="fromId" :options="revisionOptions" clearable size="small" placeholder="Без сравнения" />
      </label>
      <label>
        <span>Целевая версия (Сейчас)</span>
        <FxSelect v-model:value="toId" :options="revisionOptions" size="small" />
      </label>
      <FxButton size="small" type="primary" block :disabled="!toId || busy" data-action="apply-compare-pair" @click="applyManualPair">
        Показать сравнение
      </FxButton>
    </div>

    <div v-if="newerAvailable" class="notice-bar" role="status" data-testid="history-newer-banner">
      <span>Доступна более новая версия.</span>
      <FxButton size="tiny" type="primary" @click="applyNewerHead">
        <template #icon><FxIconBox :component="RefreshCw" :size="12" /></template>
        Обновить
      </FxButton>
    </div>

    <FxSpin v-if="loading && !revisions.length" />
    <template v-else>
      <p v-if="error" role="alert" class="history-alert">
        Не удалось загрузить историю.
        <FxButton size="tiny" @click="refresh">Повторить</FxButton>
      </p>
      <p v-else-if="!revisions.length" class="history-empty">Сохранённых редакций пока нет.</p>

      <template v-else>
        <p v-if="lastSeenMissing" class="history-note" role="status">
          Отметка прошлого просмотра ещё не установлена — показаны последние изменения.
        </p>
        <p v-if="baseUnavailable" class="history-note history-note--warn" role="status">
          Исходная версия недоступна. Показан доступный снимок — выберите другую базу.
        </p>
        <div v-if="noChangesSinceReview" class="history-note" role="status">
          {{ sinceLastView ? 'После вашего прошлого просмотра изменений нет.' : 'После проверки изменений нет.' }}
        </div>

        <FxSpin v-if="busy" />
        <p v-else-if="failed" role="alert" class="history-alert">
          Сравнение недоступно.
          <FxButton size="tiny" @click="refresh">Повторить</FxButton>
        </p>

        <template v-else-if="activePayload">
          <section class="pair-summary" data-testid="history-pair-summary">
            <div class="pair-summary__head">
              <strong>{{ basisLabel(activePayload) }}</strong>
              <FxButton
                v-if="activePayload.toMeta.id"
                size="tiny"
                quaternary
                :loading="markingSeen"
                data-action="mark-seen"
                @click="markSeen"
              >
                <template #icon><FxIconBox :component="Check" :size="13" /></template>
                {{ markedNotice ? 'Отмечено' : 'Отметить просмотренным' }}
              </FxButton>
            </div>
            <small class="pair-dates">
              <template v-if="activePayload.fromMeta && activePayload.mode === 'compare'">
                Сравниваем с {{ localDate(activePayload.fromMeta.created_at, true) }} (№{{ activePayload.fromMeta.number }})
                → Версия от {{ localDate(activePayload.toMeta.created_at, true) }} (№{{ activePayload.toMeta.number }})
              </template>
              <template v-else>
                Версия от {{ localDate(activePayload.toMeta.created_at, true) }} (№{{ activePayload.toMeta.number }})
              </template>
            </small>
            <div class="pair-actions">
              <FxButton size="small" type="primary" secondary data-action="show-on-sheet" @click="showOnSheet()">
                Показать на листе
              </FxButton>
              <FxButton v-if="compareOpen" size="small" quaternary @click="emit('closeCompare')">
                К редактированию
              </FxButton>
            </div>
          </section>

          <p v-if="attributionBanner" class="history-note" data-testid="history-attribution-note">
            {{ attributionBanner }}
          </p>

          <div v-if="actorOptions.length > 2" class="actor-filter">
            <small>Фильтр списка (не меняет сравнение на листе):</small>
            <FxSelect v-model:value="actorFilter" :options="actorOptions" size="small" />
          </div>

          <div v-if="activePayload.mode === 'compare'" class="change-list" data-testid="history-change-list">
            <p v-if="!filteredItems.length && !formatItems.length" class="history-empty">
              В выбранной паре содержимых изменений нет.
            </p>
            <button
              v-for="item in filteredItems"
              :key="item.key"
              type="button"
              class="change-card"
              :class="{ active: activeChangeKey === item.key }"
              :data-change-key="item.key"
              :data-change-kind="item.kind"
              @click="showOnSheet(item)"
            >
              <div class="change-card__top">
                <strong class="change-card__section">{{ sectionLabel(item) }}</strong>
                <FxTag size="tiny" :bordered="false">
                  {{
                    item.kind === 'rewrite' ? 'Переписано'
                      : item.kind === 'insert' ? 'Добавлено'
                        : item.kind === 'delete' ? 'Удалено'
                          : item.kind === 'move' ? 'Перенесено'
                            : item.kind === 'table_change' ? 'Таблица'
                              : 'Правка'
                  }}
                </FxTag>
              </div>
              <div v-if="item.kind === 'local_edit' && item.criticalChanges.length" class="change-card__critical">
                <template v-for="(c, i) in item.criticalChanges.slice(0, 3)" :key="i">
                  <span class="critical-pair">
                    <del v-if="c.before">{{ c.before }}</del>
                    <span v-if="c.before && c.after"> → </span>
                    <ins v-if="c.after">{{ c.after }}</ins>
                  </span>
                </template>
              </div>
              <p v-else class="change-card__text">{{ itemSummary(item) }}</p>
              <small class="change-card__author">
                <Sparkles v-if="item.aiAssisted" :size="11" />
                {{ attributionLine(item) }}
              </small>
            </button>

            <div v-if="formatItems.length" class="format-group">
              <button type="button" class="collapse-toggle" :aria-expanded="showFormatEdits" @click="showFormatEdits = !showFormatEdits">
                <FxIconBox :component="showFormatEdits ? ChevronDown : ChevronRight" :size="14" />
                <span>Правки оформления ({{ formatItems.length }})</span>
              </button>
              <div v-if="showFormatEdits" class="format-group__items">
                <button
                  v-for="item in formatItems"
                  :key="item.key"
                  type="button"
                  class="change-card change-card--compact"
                  :class="{ active: activeChangeKey === item.key }"
                  @click="showOnSheet(item)"
                >
                  <strong>{{ sectionLabel(item) }}</strong>
                  <small v-for="(f, i) in item.formatSummary" :key="i">{{ f }}</small>
                </button>
              </div>
            </div>
          </div>
        </template>

        <section class="saves-group">
          <button type="button" class="collapse-toggle" :aria-expanded="showAllSaves" data-action="toggle-all-saves" @click="showAllSaves = !showAllSaves">
            <FxIconBox :component="showAllSaves ? ChevronDown : ChevronRight" :size="14" />
            <span>Все сохранения ({{ revisions.length }}<template v-if="cursor?.next_cursor">+</template>)</span>
          </button>
          <div v-if="showAllSaves" class="saves-list">
            <div v-for="group in groups" :key="group.id" class="work-group">
              <small class="work-group__meta">
                {{ localDate(group.startAt, true) }} — {{ localDate(group.endAt, true) }}
                <template v-if="group.label"> · {{ group.label }}</template>
                <template v-if="group.hasReviewPin"> · На проверке</template>
              </small>
              <button
                v-for="rid in group.revisionIds"
                :key="rid"
                type="button"
                class="save-row"
                @click="openForRevision(rid)"
              >
                <template v-for="rev in [revisions.find(r => r.id === rid)]" :key="rid">
                  <template v-if="rev">
                    <strong>№{{ rev.number }}</strong>
                    <span>{{ localDate(rev.created_at, true) }}</span>
                    <small>{{ rev.is_autosave ? 'Автосохранение' : 'Снимок' }}<template v-if="rev.created_by"> · {{ resolvePerson(rev.created_by) }}</template></small>
                  </template>
                </template>
              </button>
            </div>
            <FxButton v-if="cursor?.next_cursor" block secondary size="small" :disabled="busy" @click="loadMore().catch(() => {})">
              Ещё редакции
            </FxButton>
          </div>
        </section>
      </template>
    </template>
  </div>
</template>

<style scoped>
.history { overflow: auto; padding: 8px 14px 18px; font-size: 13px; overflow-wrap: anywhere; display: grid; gap: 10px; align-content: start; }
.history-controls { display: flex; flex-wrap: wrap; gap: 6px; }
.pair-picker { display: grid; gap: 8px; padding: 10px; border: 1px solid var(--color-border); border-radius: 10px; background: var(--color-bg-subtle); }
.pair-picker label { display: grid; gap: 4px; font-size: 12px; color: var(--color-text-muted); }
.notice-bar { display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 8px 10px; border-radius: 8px; background: color-mix(in srgb, var(--color-action-primary) 10%, transparent); font-size: 12px; }
.pair-summary { display: grid; gap: 6px; padding: 10px 12px; border: 1px solid var(--color-border); border-radius: 10px; background: var(--color-bg-subtle); }
.pair-summary__head { display: flex; align-items: center; justify-content: space-between; gap: 6px; flex-wrap: wrap; }
.pair-dates { font-size: 12px; color: var(--color-text-muted); }
.pair-actions { display: flex; gap: 8px; flex-wrap: wrap; }
.history-note { margin: 0; font-size: 12px; color: var(--color-text-muted); padding: 6px 8px; border-radius: 6px; background: var(--color-bg-subtle); }
.history-note--warn { border-left: 3px solid var(--color-warning, #d97706); }
.history-alert { margin: 0; color: var(--color-error, #d03050); display: grid; gap: 6px; }
.history-empty { margin: 4px 0; color: var(--color-text-muted); font-size: 12px; }
.actor-filter { display: grid; gap: 4px; }
.actor-filter small { font-size: 11px; color: var(--color-text-muted); }
.change-list { display: grid; gap: 8px; }
.change-card { display: grid; gap: 4px; width: 100%; text-align: left; padding: 10px; border-radius: 8px; border: 1px solid var(--color-border); background: var(--color-bg-elevated); color: inherit; cursor: pointer; }
.change-card:hover { border-color: var(--color-action-primary); }
.change-card.active { border-color: var(--color-action-primary); box-shadow: 0 0 0 1px var(--color-action-primary); }
.change-card--compact { padding: 8px; }
.change-card__top { display: flex; justify-content: space-between; align-items: flex-start; gap: 6px; }
.change-card__section { font-size: 12px; }
.change-card__text { margin: 0; font-size: 12px; line-height: 1.4; }
.change-card__critical { display: flex; flex-wrap: wrap; gap: 6px; font-size: 12px; }
.critical-pair del { background: color-mix(in srgb, #d03050 14%, transparent); text-decoration: line-through; padding: 0 3px; border-radius: 3px; }
.critical-pair ins { background: color-mix(in srgb, #18a058 16%, transparent); text-decoration: underline; padding: 0 3px; border-radius: 3px; }
.change-card__author { display: inline-flex; align-items: center; gap: 4px; font-size: 11px; color: var(--color-text-muted); }
.collapse-toggle { display: flex; align-items: center; gap: 6px; width: 100%; padding: 8px 4px; background: transparent; border: 0; color: var(--color-text-muted); cursor: pointer; font-size: 12px; font-weight: 600; text-align: left; }
.collapse-toggle:hover { color: var(--color-text); }
.format-group, .saves-group { border-top: 1px solid var(--color-border); padding-top: 6px; }
.format-group__items, .saves-list { display: grid; gap: 6px; padding-top: 4px; }
.work-group { display: grid; gap: 4px; }
.work-group__meta { font-size: 11px; color: var(--color-text-muted); padding: 4px 2px 0; }
.save-row { display: grid; grid-template-columns: auto 1fr; gap: 2px 8px; width: 100%; padding: 6px 8px; border-radius: 6px; border: 1px solid transparent; background: transparent; color: inherit; cursor: pointer; text-align: left; font-size: 12px; }
.save-row:hover { background: var(--color-bg-subtle); border-color: var(--color-border); }
.save-row small { grid-column: 1 / -1; font-size: 11px; color: var(--color-text-muted); }
</style>
