// @vitest-environment node
import { QueryClient } from '@tanstack/vue-query'
import { expect, it } from 'vitest'
import { invalidateWorkspace, isWorkspaceChange } from './workspaceChanges'

it('invalidates dependent pages across filters without touching another company or disk', async () => {
  const client = new QueryClient()
  const scope = ['company', 'role', 'workspace']
  const keys = [
    [...scope, 'tasks', { page: 1 }],
    [...scope, 'tasks', { page: 2 }],
    [...scope, 'projects'],
    [...scope, 'drive'],
    ['other', 'role', 'workspace', 'tasks'],
  ]
  keys.forEach((key) => client.setQueryData(key, 'data'))
  const stale = () => keys.map((key) => client.getQueryState(key)?.isInvalidated)
  await invalidateWorkspace(client, scope, 'task')
  expect(stale()).toEqual([true, true, true, false, false])
  await invalidateWorkspace(client, scope, 'access')
  expect(stale()).toEqual([true, true, true, true, false])
  expect(isWorkspaceChange('constructor')).toBe(false)
  expect(isWorkspaceChange('message')).toBe(true)
  client.clear()
})
