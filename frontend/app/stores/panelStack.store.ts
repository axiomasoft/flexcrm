import { defineStore } from 'pinia'
import { computed, nextTick, onScopeDispose, shallowRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useSessionStore } from './session.store'
import {
  canAppendPanel,
  panelKey,
  panelQuery,
  readPanels,
  type PanelDescriptor,
} from '~/core/contracts/panel'

type FocusAnchor = { trigger: string } | { selector: string }
type PanelEntry = { parent: string; scope: string; anchors: Record<string, FocusAnchor> }

function focusRoot(index: number) {
  return document.querySelector<HTMLElement>(index > 0
    ? `[data-workspace-panel="${index - 1}"]`
    : '[data-workspace-list]')
}

function focusSelector(root: HTMLElement, element: HTMLElement) {
  const steps: string[] = []
  for (let node: Element | null = element; node && node !== root; node = node.parentElement) {
    const siblings = Array.from(node.parentElement?.children ?? []).filter((el) => el.tagName === node?.tagName)
    steps.unshift(`${node.localName}:nth-of-type(${siblings.indexOf(node) + 1})`)
  }
  return steps.join(' > ')
}

function anchorsPanel(marker: string, panel: PanelDescriptor) {
  const key = panelKey(panel)
  return marker === key || (panel.kind === 'project' && [key + ':title', key + ':members'].includes(marker))
}

export const usePanelStackStore = defineStore('panelStack', () => {
  const router = useRouter()
  const session = useSessionStore()
  const dismissed = shallowRef<typeof router.currentRoute.value>()
  const refused = shallowRef<{ route: typeof router.currentRoute.value; count: number }>()
  const denied = shallowRef<ReadonlySet<string>>(new Set())
  const stack = computed(() => {
    const route = router.currentRoute.value
    if (route === dismissed.value) return []
    const requested = readPanels(route)
    return refused.value?.route === route ? requested.slice(0, refused.value.count) : requested
  })
  const scope = computed(() => JSON.stringify(session.queryScope.slice(0, -1)))
  const guards = new Map<string, () => boolean>()
  const triggers = new Map<string, HTMLElement>()
  let anchors: Record<string, FocusAnchor> = {}
  let stopFocusWait: (() => void) | undefined

  function entry(): PanelEntry | undefined {
    const value = router.options.history.state.workspacePanels as PanelEntry | undefined
    return value?.scope === scope.value ? value : undefined
  }

  watch(router.currentRoute, () => {
    stopFocusWait?.()
    Object.assign(anchors, entry()?.anchors)
  }, { flush: 'sync', immediate: true })

  // The account/company transition itself may run inside a route guard. Do not start
  // a second navigation from it or reuse the previous route while the new one resolves.
  watch(
    () => session.queryScope,
    () => {
      guards.clear()
      triggers.clear()
      anchors = {}
      denied.value = new Set()
      stopFocusWait?.()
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
  onScopeDispose(() => stopFocusWait?.())

  function anchorKey(index: number, panel: PanelDescriptor) {
    return JSON.stringify([router.currentRoute.value.path, index, panelKey(panel)])
  }

  function open(panel: PanelDescriptor, trigger?: HTMLElement) {
    if (!canAppendPanel(stack.value, panel)) return
    const route = router.currentRoute.value
    const index = stack.value.length
    const next = [...stack.value, panel]
    const nextAnchors: Record<string, FocusAnchor> = {}
    if (typeof document !== 'undefined') {
      const root = focusRoot(index)
      const source = trigger ?? document.activeElement
      if (root && source instanceof HTMLElement && source !== root && root.contains(source)) {
        const key = anchorKey(index, panel)
        const marker = source.dataset.panelTrigger
        if (marker && anchorsPanel(marker, panel)) {
          triggers.set(key, source)
          anchors[key] = { trigger: marker }
        } else if (index > 0 || !/^\/work\/(tasks|projects)\/?$/.test(route.path)) {
          triggers.set(key, source)
          if (index > 0) anchors[key] = { selector: focusSelector(root, source) }
        }
      }
      next.forEach((item, layer) => {
        const key = anchorKey(layer, item)
        const anchor = anchors[key]
        if (anchor) nextAnchors[key] = anchor
      })
    }
    return router.push({
      query: panelQuery(route, next),
      hash: route.hash,
      state: { workspacePanels: { parent: route.fullPath, scope: scope.value, anchors: nextAnchors } },
    })
  }

  function requestClose() {
    if (!stack.value.length) return
    const route = router.currentRoute.value
    const destination = { query: panelQuery(route, stack.value.slice(0, -1)), hash: route.hash }
    if (entry()?.parent !== router.resolve(destination).fullPath)
      return router.replace({ ...destination, state: { workspacePanels: null } })
    return new Promise<void>((resolve) => {
      const stop = router.afterEach(() => {
        stop()
        resolve()
      })
      router.back()
    })
  }

  function restoreFocus(panel: PanelDescriptor, index: number) {
    if (stack.value.length !== index) return
    const root = focusRoot(index)
    if (!root) return
    const key = anchorKey(index, panel)
    const trigger = triggers.get(key)
    const anchor = anchors[key] && typeof anchors[key] === 'object' ? anchors[key] : undefined
    const marker = anchor && 'trigger' in anchor && anchorsPanel(anchor.trigger, panel)
      ? anchor.trigger
      : panelKey(panel)
    const selector = index > 0 && anchor && 'selector' in anchor ? anchor.selector : undefined
    triggers.delete(key)
    delete anchors[key]
    stopFocusWait?.()
    const findTrigger = () => {
      if (trigger && root.contains(trigger) &&
        (!trigger.dataset.panelTrigger || anchorsPanel(trigger.dataset.panelTrigger, panel))) return trigger
      const explicit = root.querySelector<HTMLElement>(`[data-panel-trigger="${CSS.escape(marker)}"]`)
      if (explicit || index === 0 || panel.kind === 'document') return explicit
      // List anchors always identify a specific record. A nested sheet can have a structural selector.
      if (selector && /^[a-z][a-z0-9-]*:nth-of-type\(\d+\)( > [a-z][a-z0-9-]*:nth-of-type\(\d+\))*$/.test(selector))
        return root.querySelector<HTMLElement>(`:scope > ${selector}`)
    }
    const target = findTrigger()
    if (target) {
      target.focus()
      return
    }
    root.focus()
    if (!anchor && panel.kind === 'project') return
    // A reloaded parent can finish loading the initiating row after the sheet leaves.
    const observer = new MutationObserver(() => {
      if (document.activeElement !== root) return stopFocusWait?.()
      const available = findTrigger()
      if (available) {
        available.focus()
        stopFocusWait?.()
      }
    })
    const timer = window.setTimeout(() => stopFocusWait?.(), 3000)
    stopFocusWait = () => {
      observer.disconnect()
      window.clearTimeout(timer)
      stopFocusWait = undefined
    }
    observer.observe(root, { subtree: true, childList: true })
  }

  function allow(panel: PanelDescriptor) {
    const key = panelKey(panel)
    if (!denied.value.has(key)) return
    const next = new Set(denied.value)
    next.delete(key)
    denied.value = next
  }

  async function rejectFrom(count: number, unauthorized = true) {
    const route = router.currentRoute.value
    const requested = stack.value
    const panel = requested[count]
    if (!panel) return
    if (unauthorized) denied.value = new Set([...denied.value, panelKey(panel)])
    requested.slice(count).forEach((panel) => guards.delete(panelKey(panel)))
    refused.value = { route, count }
    await nextTick()
    if (route !== router.currentRoute.value || dismissed.value === route) return
    return router.replace({
      query: panelQuery(route, requested.slice(0, count)),
      hash: route.hash,
      state: { workspacePanels: null },
    })
  }

  function resetForce() {
    guards.clear()
    const route = router.currentRoute.value
    if (readPanels(route).length)
      return router.replace({ query: panelQuery(route, []), hash: route.hash })
  }

  return { stack, denied, open, beforeClose, requestClose, restoreFocus, allow, rejectFrom, resetForce }
})
