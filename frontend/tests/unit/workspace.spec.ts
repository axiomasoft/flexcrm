import { describe, it, expect } from 'vitest'
import type { SidebarEntry } from '~/core/contracts/shell.contracts'
import { findActiveNavMatch } from '~/core/navigation/navTree'

describe('workspace navigation', () => {
  const tree: SidebarEntry[] = [
    {
      id: 'team',
      type: 'group',
      title: 'Совместная работа',
      children: [
        {
          id: 'messenger',
          title: 'Мессенджер',
          type: 'item',
          pinned: true,
          route: '/messenger/chats',
          workspace_rail: {
            mode: 'embedded_vertical_tabs',
            tabs: [
              {
                id: 'all',
                title: 'Все',
                icon: 'messages',
                route: '/messenger/chats',
              },
              {
                id: 'tasks',
                title: 'Задачи',
                icon: 'tasks',
                route: '/messenger/tasks',
              },
            ],
          },
        },
        { id: 'feed', title: 'Лента', type: 'item', route: '/feed/all' },
        { id: 'drive', title: 'Диск', type: 'item', pinned: true, route: '/drive/files' },
      ],
    },
  ]
  it('keeps task discussions inside messenger without duplicating rail tabs', () => {
    const match = findActiveNavMatch(tree, '/messenger/tasks?chat=abc')
    expect(match?.railTab?.id).toBe('tasks')
    expect(match?.topItem?.id).toBe('messenger')
    expect(match?.shortcuts?.map((x) => x.id)).toEqual(['messenger', 'drive'])
  })
  it('keeps non-pinned sections accessible from the sidebar', () => {
    expect(findActiveNavMatch(tree, '/feed/all')?.section.id).toBe('feed')
  })
})
