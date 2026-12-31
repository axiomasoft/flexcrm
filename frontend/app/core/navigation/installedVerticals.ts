import type { ShellBootstrap, SidebarEntry } from '~/core/contracts/shell.contracts'
import { flattenSidebarItems } from './navTree'

export const RETURN_STORAGE_PREFIX = 'flexcrm.f1.return.'

export function defaultSessionStorage(): Storage | null {
  if (typeof window === 'undefined') return null
  try {
    return window.sessionStorage
  } catch {
    return null
  }
}

export function clearAllDealReturnContexts(
  storage: Storage | null = defaultSessionStorage(),
): void {
  if (!storage) return
  const keysToDelete: string[] = []
  for (let i = 0; i < storage.length; i++) {
    const key = storage.key(i)
    if (key && key.startsWith(RETURN_STORAGE_PREFIX)) {
      keysToDelete.push(key)
    }
  }
  for (const key of keysToDelete) {
    storage.removeItem(key)
  }
}

declare const __FLEXCRM_VERTICALS__: string[]
const installed = typeof __FLEXCRM_VERTICALS__ === 'undefined' ? [] : __FLEXCRM_VERTICALS__

export function routeInstalled(path: string, names: readonly string[] = installed) {
  const match = /^\/vertical\/([^/?#]+)/.exec(path)
  return !match || names.includes(match[1]!)
}

// The server supplies the role-specific subset. A build may ship an even smaller set.
export function installedNavigation(nav: ShellBootstrap['navigation'], names = installed) {
  const keep = ({ route }: { route?: string }) => !route || routeInstalled(route, names)
  function filter(entries: SidebarEntry[]): SidebarEntry[] {
    return entries.filter(keep).flatMap((entry) => {
      const item = { ...entry }
      // F1 accounting entry never exposes standalone quick-create commands in the host menu (C29, Z274).
      if (item.id === 'aifina_main_nav' || (item.route && /^\/vertical\/aifina(?:\/|$)/.test(item.route))) {
        delete item.quick_create
      }
      if (item.children) item.children = filter(item.children)
      if (item.type === 'group' && !item.children?.length) return []
      if (item.top_menu)
        item.top_menu = item.top_menu
          .filter(keep)
          .map((link) => (link.children ? { ...link, children: link.children.filter(keep) } : link))
      if (item.workspace_rail)
        item.workspace_rail = {
          ...item.workspace_rail,
          tabs: item.workspace_rail.tabs.filter(keep),
        }
      return [item]
    })
  }
  const sidebar = filter(nav.sidebar)
  const fallback = flattenSidebarItems(sidebar).find((item) => item.route)?.route
  return {
    sidebar,
    default_route: routeInstalled(nav.default_route, names)
      ? nav.default_route
      : (fallback ?? '/messenger/chats'),
  }
}
