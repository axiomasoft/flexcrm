<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, nextTick, shallowRef, watch } from 'vue'
import { ValiError } from 'valibot'
import { useMessage } from '~/components/ui/controls'
import { useSheetContent } from '~/composables/useSheetContent'
import { useWorkspaceExtensions } from '~/composables/useWorkspaceExtensions'
import { panelKey, panelLimit, type PanelDescriptor } from '~/core/contracts/panel'
import { ApiError } from '~/core/contracts/problem.contracts'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { useSessionStore } from '~/stores/session.store'

const panels = usePanelStackStore()
const session = useSessionStore()
const client = useQueryClient()
const message = useMessage()
const registry = useWorkspaceExtensions().panels
const owner = session.queryScope
const scope = [...owner, 'workspace'] as const
const context = session.contextHeaders

function deniesAccess(error: unknown) {
  return error instanceof ValiError ||
    (error instanceof ApiError && error.status < 500 && ![408, 429].includes(error.status))
}

function layer(index: number, parent?: { approved: () => { panel: PanelDescriptor; data: unknown } | undefined; hidden: () => boolean }) {
  const requested = computed(() => panels.stack[index])
  const key = computed(() => requested.value && panelKey(requested.value))
  const access = computed(() => requested.value && registry[requested.value.kind]?.access)
  const queryKey = computed(() => [...scope, ...(access.value?.key(requested.value!.id) ?? ['panel', index])])
  // Observe the same checked projection as the mounted feature, including its access revocations.
  const query = useQuery({ queryKey, enabled: false })
  const admitted = shallowRef<string>()
  const rejected = shallowRef<string>()
  const approved = () => {
    const panel = requested.value
    if (!panel || admitted.value !== key.value || deniesAccess(query.error.value) ||
      !access.value?.allows(panel.id, query.data.value, parent?.approved())) return undefined
    return { panel, data: query.data.value }
  }
  const hidden = (): boolean => !!rejected.value || !!parent?.hidden()
  const slot = useSheetContent(() => approved()?.panel)

  function reject(panel: PanelDescriptor, reason: 'unauthorized' | 'unsupported' | 'transient' = 'unauthorized') {
    const panelId = panelKey(panel)
    if (rejected.value === panelId) return
    const wasAdmitted = admitted.value === panelId
    rejected.value = panelId
    const notice = reason === 'unsupported'
      ? 'Карточка этого типа пока не подключена'
      : reason === 'unauthorized'
        ? 'Панель недоступна'
        : 'Не удалось загрузить панель. Повторите попытку.'
    message.warning(notice)
    void panels.rejectFrom(index, reason !== 'transient')
    if (wasAdmitted && !parent?.hidden()) {
      void nextTick().then(() => {
        if (session.queryScope === owner && !slot.visible.value) panels.restoreFocus(panel, index)
      })
    }
  }

  watch([key, () => !parent || !!parent.approved()], ([next, parentAllowed], _, onCleanup) => {
    admitted.value = undefined
    if (!next || !parentAllowed) return
    rejected.value = undefined
    const panel = requested.value!
    if (!registry[panel.kind]) return reject(panel, 'unsupported')
    const check = access.value
    if (!check) return reject(panel, 'unauthorized')
    const identity = queryKey.value
    let active = true
    onCleanup(() => {
      active = false
      if (admitted.value !== next) void client.cancelQueries({ queryKey: identity, exact: true })
    })
    void client.fetchQuery({
      queryKey: identity,
      queryFn: ({ signal }) => check.read(panel.id, context, signal),
      staleTime: 0,
      retry: false,
    }).then((data) => {
      if (!active || key.value !== next || (parent && !parent.approved())) return
      if (check.allows(panel.id, data, parent?.approved())) {
        panels.allow(panel)
        admitted.value = next
      } else reject(panel, 'unauthorized')
    }, (error) => {
      if (active && key.value === next) reject(panel, deniesAccess(error) ? 'unauthorized' : 'transient')
    })
  }, { immediate: true })

  watch(approved, (record) => {
    if (!record && requested.value && admitted.value === key.value && (!parent || parent.approved()))
      reject(requested.value, 'unauthorized')
  })

  let retried: string | undefined
  watch(() => query.error.value, (error, _, onCleanup) => {
    if (!error) {
      retried = undefined
      return
    }
    // A transient read cannot erase an admitted panel or destroy a dirty child editor.
    const current = admitted.value
    if (!current || current !== key.value || retried === current || deniesAccess(error)) return
    retried = current
    const retryKey = queryKey.value
    const timer = window.setTimeout(() => {
      if (session.queryScope === owner && key.value === current)
        void client.refetchQueries({ queryKey: retryKey, exact: true })
    }, 1000)
    onCleanup(() => window.clearTimeout(timer))
  })

  async function afterLeave() {
    const closed = slot.content.value
    slot.afterLeave()
    // Let the modal's focus trap unmount before moving focus back to the initiator.
    await nextTick()
    if (closed && session.queryScope === owner && !slot.visible.value) panels.restoreFocus(closed, index)
  }
  return { ...slot, approved, hidden, afterLeave }
}

const slots: ReturnType<typeof layer>[] = []
for (let i = 0; i < panelLimit; i++) slots.push(layer(i, slots.at(-1)))
const top = computed(() => slots.findLastIndex((slot) => slot.visible.value))
</script>

<template>
  <template v-for="(slot, i) in slots" :key="i">
    <component
      v-if="slot.content.value && !slot.hidden()"
      :is="registry[slot.content.value.kind]?.view"
      :key="panelKey(slot.content.value)"
      :id="slot.content.value.id"
      :show="slot.visible.value"
      :data-workspace-panel="i"
      :data-workspace-panel-kind="slot.content.value.kind"
      :data-workspace-panel-top="i === top ? 'true' : 'false'"
      :inert="i !== top"
      tabindex="-1"
      @close="i === top && panels.requestClose()"
      @after-leave="slot.afterLeave"
    />
  </template>
</template>

<style lang="scss">
[data-workspace-panel]:not([inert]) {
  box-shadow: var(--shadow-lg);
}

@include fx-respond-below($bp-mobile) {
  [data-workspace-panel] {
    width: 100% !important;
    max-width: 100% !important;
    height: var(--fx-sheet-vh, 100dvh);
    max-height: var(--fx-sheet-vh, 100dvh);
    min-height: 0;
    margin: 0;
    border-radius: 0;
  }

  [data-workspace-panel][inert] {
    visibility: hidden;
  }
}
</style>
