<script setup lang="ts">
import { inject, ref, shallowRef, watch } from 'vue'
import { useRevisions, type DocumentRevision, type RevisionChange } from '@vaulter/vue'
import { ChevronDown, ChevronRight } from 'lucide-vue-next'
import FxButton from '~/components/ui/FxButton.vue'
import { FxIconBox, FxSpin } from '~/components/ui/controls'
import { localDate, useWorkspace } from '~/composables/useWorkspace'
import { documentContext } from './useDocumentSession'

const props = defineProps<{ id: string }>()
const context = inject(documentContext)
if (!context) throw new Error('Нет контекста документа')
const { name } = useWorkspace({ view: 'drive' })
const { revisions, loading, list, loadMore, cursor, error, changes } = useRevisions(props.id, context.adapter.client)
type Range = { unit: 'text' | 'node'; path: number[]; offset: number; insert: number; remove: number; format: number }
type EditLog = { truncated: boolean; items: { actor: string; at: string; ranges: Range[]; truncated: boolean }[] }
const selected = ref('')
const busy = ref(false)
const failed = ref(false)
const detail = shallowRef<{ previous?: number; changes: RevisionChange[]; edits?: EditLog }>()
let sequence = 0

async function inspect(row: DocumentRevision) {
  const request = ++sequence
  detail.value = undefined
  failed.value = false
  selected.value = row.id
  busy.value = true
  try {
    const result = await changes(row.id)
    context!.adapter.assertCurrent()
    if (request !== sequence) return
    const { edits } = result.snapshot as { edits?: EditLog }
    detail.value = { previous: result.previous?.number, changes: result.changes, edits }
  } catch {
    if (request === sequence) failed.value = true
  } finally {
    if (request === sequence) busy.value = false
  }
}
async function refresh() {
  const request = ++sequence
  selected.value = ''
  detail.value = undefined
  busy.value = false
  const rows = await list().catch(() => [])
  if (request === sequence && rows[0]) await inspect(rows[0])
}
watch(() => context.current()?.revision.head.revisionId, refresh, { immediate: true })

function describe(r: Range) {
  const path = r.unit === 'text' && r.path.length === 2 && r.path[1] === 0 ? r.path.slice(0, 1) : r.path
  const where = path.length ? 'Блок ' + path.map(n => n + 1).join('.') : 'Документ'
  const unit = r.unit === 'text' ? 'зн.' : 'эл.'
  const what = r.insert ? 'добавлено ' + r.insert : r.remove ? 'удалено ' + r.remove : r.format ? 'оформление ' + r.format : 'изменены свойства'
  return where + (r.insert || r.remove || r.format ? ' · с позиции ' + (r.offset + 1) + ' · ' + what + ' ' + unit : ' · ' + what)
}
</script>

<template>
  <div class="history">
    <FxSpin v-if="loading" />
    <template v-else>
      <p v-if="error" role="alert">Не удалось загрузить историю. <FxButton size="tiny" @click="refresh">Повторить</FxButton></p>
      <p v-else-if="!revisions.length">Сохранённых редакций пока нет.</p>
      <article v-for="row in error ? [] : revisions" :key="row.id">
        <button type="button" class="revision" :aria-expanded="selected === row.id"
          @click="selected === row.id ? selected = '' : inspect(row)">
          <FxIconBox :component="selected === row.id ? ChevronDown : ChevronRight" />
          <span>
            <strong>Редакция {{ row.number }}</strong> {{ row.is_head ? '· последняя' : '' }}
            <small>{{ localDate(row.created_at, true) }} · {{ row.is_autosave ? 'Автосохранение' : 'Снимок' }}</small>
            <small v-if="row.created_by">Автор редакции · {{ name(row.created_by) }}</small>
            <span v-if="row.label">{{ row.label }}</span>
          </span>
        </button>
        <Transition name="vaulter-fade">
          <div v-if="selected === row.id" class="comparison">
            <FxSpin v-if="busy" />
            <p v-else-if="failed" role="alert">Сравнение недоступно. <FxButton size="tiny" @click="inspect(row)">Повторить</FxButton></p>
            <template v-else-if="detail">
              <strong>{{ detail.previous ? 'По сравнению с редакцией ' + detail.previous : 'Первая редакция' }}</strong>
              <p v-if="!detail.changes.length">Содержимое не изменилось.</p>
              <div v-for="(change, i) in detail.changes" :key="i" class="change">
                <small>Блок {{ change.block }}</small>
                <template v-if="change.kind === 'structure'">Изменены оформление или структура
                  <p v-if="change.after">{{ change.after }}</p>
                </template>
                <template v-else>
                  <del v-if="change.before"><b>Было</b> {{ change.before }}</del>
                  <ins v-if="change.after"><b>Стало</b> {{ change.after }}</ins>
                </template>
              </div>
              <template v-if="detail.edits?.items.length">
                <strong>Кто вносил правки</strong>
                <small>Позиции указаны на момент правки.</small>
                <div v-for="(item, i) in detail.edits.items" :key="i">
                  <b>{{ name(item.actor) }}</b> · {{ localDate(item.at, true) }}
                  <small v-for="(range, j) in item.ranges" :key="j">{{ describe(range) }}</small>
                  <small v-if="item.truncated">Часть диапазонов не записана.</small>
                </div>
                <small v-if="detail.edits.truncated">Показаны последние 500 правок.</small>
              </template>
              <small v-else>Авторы отдельных правок не записаны.</small>
            </template>
          </div>
        </Transition>
      </article>
      <FxButton v-if="!error && cursor?.next_cursor" block secondary :disabled="busy" @click="loadMore().catch(() => {})">Ещё редакции</FxButton>
    </template>
  </div>
</template>

<style scoped>
.history { overflow: auto; padding: 0 14px 14px; font-size: 13px; overflow-wrap: anywhere; }
article { border-bottom: 1px solid var(--color-border); }
.revision { display: flex; width: 100%; gap: 8px; text-align: left; cursor: pointer; padding: 14px 4px; background: transparent; border: 0; color: inherit; }
.revision:hover, .revision[aria-expanded=true] { color: var(--color-action-primary); }
small { display: block; font-size: 12px; color: var(--color-text-muted); }
.comparison { display: grid; gap: 10px; padding: 0 6px 16px; }
.change { display: grid; gap: 4px; }
del, ins { display: block; padding: 8px; border-radius: 6px; white-space: pre-wrap; text-decoration: none; }
del { background: color-mix(in srgb, var(--color-error, #d03050) 10%, transparent); }
ins { background: color-mix(in srgb, var(--color-success, #18a058) 12%, transparent); }
</style>
