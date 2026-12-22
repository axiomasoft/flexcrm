<script setup lang="ts">
import { FxAlert, FxSelectionBar } from '~/components/ui'
import { computed, onScopeDispose, ref, watch } from 'vue'
import { isDriveDenied } from './driveAdapter'
import type { Node } from '@vaulter/vue'

const props = defineProps<{
  nodes: readonly Node[]
  selected: readonly string[]
  authoritative: boolean
  changeStar: (node: Node, starred: boolean, key: string) => Promise<Node>
}>()
const emit = defineEmits<{ update: [ids: string[]]; changed: []; denied: [id: string] }>()
let retired = false
onScopeDispose(() => { retired = true })
const running = ref(false)
const failures = ref<string[]>([])
const receipts = ref<{ id: string; starred: boolean }[]>([])
const visible = computed(() => new Map(props.nodes.map((node) => [node.id, node])))
let group: { key: string; starred: boolean; failed: Set<string> } | undefined
// Only the latest authorized projection supplies names. A temporary outage hides
// the list without discarding the operation keys needed to retry visible items.
watch([visible, () => props.authoritative], ([nodes, authoritative]) => {
  if (!authoritative) return
  receipts.value = receipts.value.filter((receipt) => nodes.has(receipt.id))
  failures.value = failures.value.filter((id) => nodes.has(id))
  for (const id of group?.failed ?? []) {
    if (!nodes.has(id)) group?.failed.delete(id)
  }
})

async function selectionKey(ids: readonly string[], starred: boolean) {
  const bytes = new TextEncoder().encode(JSON.stringify({ ids: [...ids].sort(), starred }))
  const hash = new Uint8Array(await crypto.subtle.digest('SHA-256', bytes))
  return `${crypto.randomUUID()}.${Array.from(hash, (byte) => byte.toString(16).padStart(2, '0')).join('')}`
}
async function apply(starred: boolean) {
  if (running.value || !props.authoritative) return
  // Freeze the ordered selection before any request starts. Successful rows are
  // removed from the next attempt; a failure stays selected with its own receipt.
  const changeStar = props.changeStar
  const selection = new Set(props.selected.filter((id) => visible.value.has(id)))
  const nodes = props.nodes.filter((node) => selection.has(node.id))
  running.value = true
  failures.value = []
  try {
    if (!group || group.starred !== starred || ![...selection].every((id) => group!.failed.has(id))) {
      group = { key: await selectionKey([...selection], starred), starred, failed: new Set(selection) }
      receipts.value = []
    }
    const operation = group
    for (const node of nodes) {
      if (retired || !props.authoritative) return
      if (!visible.value.has(node.id) || !operation.failed.has(node.id)) continue
      try {
        const receipt = await changeStar(node, starred, `${operation.key}.${node.id}`)
        if (retired || !operation.failed.has(node.id)) continue
        receipts.value.push({ id: receipt.id, starred: receipt.viewer.starred })
        operation.failed.delete(node.id)
        selection.delete(node.id)
      } catch (error) {
        if (retired || !operation.failed.has(node.id)) continue
        if (isDriveDenied(error)) {
          operation.failed.delete(node.id)
          selection.delete(node.id)
          emit('denied', node.id)
        } else {
          failures.value.push(node.id)
        }
      }
    }
    if (!retired) {
      emit('update', [...selection].filter((id) => visible.value.has(id) && operation.failed.has(id)))
      emit('changed')
    }
  } finally {
    running.value = false
  }
}
</script>

<template>
  <slot
    v-if="$slots.default"
    :running="running"
    :apply="apply"
    :clear="() => emit('update', [])"
    :receipts="receipts"
    :failures="failures"
  />
  <FxSelectionBar
    v-else
    class="drive-selection-bar"
    :count="authoritative ? selected.length : 0"
    label="Выбрано"
    :busy="running"
    :actions="[
      { id: 'star', label: 'В избранное' },
      { id: 'unstar', label: 'Убрать из избранного' },
    ]"
    @action="(id) => apply(id === 'star')"
    @clear="emit('update', [])"
  >
    <template v-if="$slots.idle" #idle><slot name="idle" /></template>
  </FxSelectionBar>
  <details v-if="authoritative && receipts.length" class="drive-selection-receipts">
    <summary>Выполнено {{ receipts.length }}</summary>
    <div v-for="receipt in receipts" :key="receipt.id">{{ visible.get(receipt.id)?.name }} — {{ receipt.starred ? 'В избранном' : 'Снято' }}</div>
  </details>
  <FxAlert v-if="authoritative && failures.length" type="error" class="drive-selection-error">
    <div v-for="id in failures" :key="id">{{ visible.get(id)?.name }} — повторите действие</div>
  </FxAlert>
</template>

<style scoped>
.drive-selection-receipts,
.drive-selection-error {
  margin-bottom: var(--spacing-md);
}
</style>
