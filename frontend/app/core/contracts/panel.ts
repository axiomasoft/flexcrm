import type { InjectionKey } from 'vue'
import type { LocationQuery } from 'vue-router'

export interface PanelDescriptor {
  kind: 'task' | 'project' | 'document' | 'deal'
  id: string
}

export interface PanelProps {
  id: string
  show: boolean
}

export const documentCloseGuard: InjectionKey<(guard: () => boolean) => () => void> =
  Symbol('documentCloseGuard')

export const panelLimit = 4
type Location = { path: string; query: LocationQuery }

export function panelKey(panel: PanelDescriptor) {
  return `${panel.kind}:${panel.id}`
}

export function canAppendPanel(stack: readonly PanelDescriptor[], panel: PanelDescriptor) {
  const parent = stack.at(-1)?.kind
  return (
    !!panel.id &&
    !/[:,]/.test(panel.id) &&
    stack.length < panelLimit &&
    parent !== 'document' &&
    (panel.kind !== 'document' || (parent === 'task' && stack.length < 3)) &&
    !stack.some((item) => panelKey(item) === panelKey(panel))
  )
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
  if (primary && typeof id === 'string' && canAppendPanel(stack, { kind: primary, id }))
    stack.push({ kind: primary, id })
  if (typeof query.panels !== 'string') return stack

  for (const token of query.panels.split(',', panelLimit)) {
    const [kind, id, extra] = token.split(':')
    if (
      (kind !== 'task' && kind !== 'project' && kind !== 'document' && kind !== 'deal') ||
      !id ||
      extra !== undefined ||
      !canAppendPanel(stack, { kind, id })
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
