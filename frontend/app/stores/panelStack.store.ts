import { defineStore } from 'pinia'
import { computed, onScopeDispose, shallowRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useSessionStore } from './session.store'
import {
  panelKey,
  panelLimit,
  panelQuery,
  readPanels,
  type PanelDescriptor,
} from '~/core/contracts/panel'

export const usePanelStackStore = defineStore('panelStack', () => {
  const router = useRouter()
  const session = useSessionStore()
  const dismissed = shallowRef<typeof router.currentRoute.value>()
  const stack = computed(() =>
    router.currentRoute.value === dismissed.value ? [] : readPanels(router.currentRoute.value),
  )
  const guards = new Map<string, () => boolean>()

  // The account/company transition itself may run inside a route guard. Do not start
  // a second navigation from it or reuse the previous route while the new one resolves.
  watch(
    () => session.contextEpoch,
    () => {
      guards.clear()
      dismissed.value = router.currentRoute.value
    },
    { flush: 'sync' },
  )

  function beforeClose(panel: PanelDescriptor, guard: () => boolean) {
    const key = panelKey(panel)
    guards.set(key, guard)
    return () => {
      if (guards.get(key) === guard) guards.delete(key)
    }
  }

  // Check Back, Forward and direct navigation through the same path as the close button.
  const unregister = router.beforeEach((to, from) => {
    const next = readPanels(to)
    const previous = readPanels(from)
    let common = 0
    while (
      to.path === from.path &&
      common < Math.min(next.length, previous.length) &&
      panelKey(next[common]!) === panelKey(previous[common]!)
    )
      common++
    return previous
      .slice(common)
      .reverse()
      .every((panel) => guards.get(panelKey(panel))?.() ?? true)
  })
  onScopeDispose(unregister)

  function open(panel: PanelDescriptor) {
    if (
      !panel.id ||
      /[:,]/.test(panel.id) ||
      stack.value.length >= panelLimit ||
      stack.value.some((item) => panelKey(item) === panelKey(panel))
    )
      return
    const route = router.currentRoute.value
    return router.push({ query: panelQuery(route, [...stack.value, panel]), hash: route.hash })
  }

  function requestClose() {
    if (!stack.value.length) return
    const route = router.currentRoute.value
    return router.replace({ query: panelQuery(route, stack.value.slice(0, -1)), hash: route.hash })
  }

  function resetForce() {
    guards.clear()
    const route = router.currentRoute.value
    if (readPanels(route).length)
      return router.replace({ query: panelQuery(route, []), hash: route.hash })
  }

  return { stack, open, beforeClose, requestClose, resetForce }
})
