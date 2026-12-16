import type { LocationQuery } from 'vue-router'

export interface PanelDescriptor {
  kind: 'task' | 'project'
  id: string
}

export interface PanelProps {
  id: string
  show: boolean
}

export const panelLimit = 4
type Location = { path: string; query: LocationQuery }

export function panelKey(panel: PanelDescriptor) {
  return `${panel.kind}:${panel.id}`
}

// Keep existing shared links. On /work/tasks, "project" is a filter, never a panel.
function primaryKind(path: string) {
  switch (path.replace(/\/$/, '')) {
    case '/work/tasks':
      return 'task'
    case '/work/projects':
      return 'project'
  }
}

export function readPanels({ path, query }: Location): PanelDescriptor[] {
  const stack: PanelDescriptor[] = []
  const primary = primaryKind(path)
  const id = primary && query[primary]
  if (primary && typeof id === 'string' && id) stack.push({ kind: primary, id })
  if (typeof query.panels !== 'string') return stack

  for (const token of query.panels.split(',', panelLimit)) {
    const [kind, id, extra] = token.split(':')
    if (
      stack.length === panelLimit ||
      (kind !== 'task' && kind !== 'project') ||
      !id ||
      extra !== undefined ||
      stack.some((p) => panelKey(p) === token)
    )
      break
    stack.push({ kind, id })
  }
  return stack
}

export function panelQuery({ path, query }: Location, stack: readonly PanelDescriptor[]) {
  const next = { ...query }
  const primary = primaryKind(path)
  if (primary) delete next[primary]
  const first = stack[0]
  if (first && first.kind === primary) next[primary] = first.id
  const rest = first && first.kind === primary ? stack.slice(1) : stack
  if (rest.length) next.panels = rest.map(panelKey).join(',')
  else delete next.panels
  return next
}
