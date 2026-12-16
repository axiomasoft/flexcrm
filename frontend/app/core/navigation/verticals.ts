import type { ShellBootstrap, SidebarEntry } from '~/core/contracts/shell.contracts'
import { flattenSidebarItems } from './navTree'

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
