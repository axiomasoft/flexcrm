import type { QueryClient } from '@tanstack/vue-query'

const affected = {
  task: ['task', 'tasks', 'projects', 'threads'],
  project: ['projects', 'project', 'tasks', 'options', 'team', 'drive', 'threads'],
  message: ['threads', 'thread'],
  drive: ['drive'],
  access: [],
} as const
export type WorkspaceChange = keyof typeof affected

export function invalidateWorkspace(
  client: QueryClient,
  scope: readonly unknown[],
  change: WorkspaceChange,
) {
  const names: readonly string[] = affected[change]
  return client.invalidateQueries({
    queryKey: scope,
    predicate: ({ queryKey }) =>
      change === 'access' || names.includes(String(queryKey[scope.length])),
  })
}

export function isWorkspaceChange(value: unknown): value is WorkspaceChange {
  return typeof value === 'string' && Object.hasOwn(affected, value)
}
