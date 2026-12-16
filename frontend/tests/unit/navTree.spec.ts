import { describe, expect, it } from 'vitest'
import type { SidebarEntry, TopNavItem } from '~/core/contracts/shell.contracts'
import {
  findActiveNavMatch,
  flattenSidebarItems,
  getGroupUnreadTotal,
  splitOverflowItems,
} from '~/core/navigation/navTree'

const SAMPLE_TREE: SidebarEntry[] = [
  {
    id: 'my-day',
    type: 'item',
    title: 'Мой день',
    route: '/my-day/today',
    badge_count: 2,
    top_menu: [{ id: 'today', title: 'Сегодня', route: '/my-day/today', priority: 100 }],
  },
  {
    id: 'teamwork',
    type: 'group',
    title: 'Совместная работа',
    default_expanded: true,
    children: [
      {
        id: 'messenger',
        type: 'item',
        title: 'Мессенджер',
        route: '/messenger/chats',
        badge_count: 5,
        top_menu: [
          { id: 'chats', title: 'Чаты', route: '/messenger/chats', priority: 100 },
          { id: 'telephony', title: 'Телефония', route: '/messenger/telephony', priority: 70 },
        ],
        workspace_rail: {
          mode: 'embedded_vertical_tabs',
          tabs: [
            { id: 'chats', title: 'Чаты', icon: 'message-circle', route: '/messenger/chats' },
            { id: 'calls', title: 'Звонки', icon: 'phone', route: '/messenger/telephony' },
          ],
        },
      },
      {
        id: 'feed',
        type: 'item',
        title: 'Лента',
        route: '/feed/all',
        badge_count: 3,
      },
    ],
  },
]

describe('navTree utilities', () => {
  it('flattens nested sidebar groups to leaf items', () => {
    const items = flattenSidebarItems(SAMPLE_TREE)
    expect(items.map((i) => i.id)).toEqual(['my-day', 'messenger', 'feed'])
  })

  it('calculates aggregated unread count recursively for a group', () => {
    expect(getGroupUnreadTotal(SAMPLE_TREE[1]!)).toBe(8)
  })

  it('matches nested section, top menu item, rail tab, and ancestor group IDs', () => {
    const match = findActiveNavMatch(SAMPLE_TREE, '/messenger/telephony')
    expect(match).not.toBeNull()
    expect(match?.section.id).toBe('messenger')
    expect(match?.topItem?.id).toBe('telephony')
    expect(match?.railTab?.id).toBe('calls')
    expect(match?.ancestorGroupIds).toEqual(['teamwork'])
  })

  it('splits overflow items by priority while keeping active overflow item visible', () => {
    const items: TopNavItem[] = [
      { id: 'a', title: 'Сделки', route: '/sales/deals', priority: 100 },
      { id: 'b', title: 'Клиенты', route: '/sales/clients', priority: 90 },
      { id: 'c', title: 'Заказы', route: '/sales/orders', priority: 80 },
      { id: 'd', title: 'Настройки', route: '/sales/settings', priority: 10 },
    ]
    const split = splitOverflowItems(items, 2, 'd')
    expect(split.visible.map((i) => i.id)).toContain('d')
    expect(split.visible).toHaveLength(2)
    expect(split.overflow).toHaveLength(2)
  })
})
