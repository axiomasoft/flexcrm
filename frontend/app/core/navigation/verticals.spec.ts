import { expect, it } from 'vitest'
import { installedNavigation } from './verticals'
import type { ShellBootstrap } from '~/core/contracts/shell.contracts'

it('intersects installed verticals with granted navigation, including nested links', () => {
  const route = '/vertical/agency/list'
  const extra = { id: 'x', title: 'Agency', route }
  const nav: ShellBootstrap['navigation'] = {
    default_route: route,
    sidebar: [
      { id: 'extra', title: 'Extra', type: 'group', children: [{ ...extra, type: 'item' }] },
      {
        id: 'main',
        title: 'Tasks',
        type: 'item',
        route: '/work/tasks',
        top_menu: [extra],
        workspace_rail: { mode: 'embedded_vertical_tabs', tabs: [{ ...extra, icon: 'icon' }] },
      },
    ],
  }
  const basic = installedNavigation(nav, [])
  expect(basic.default_route).toBe('/work/tasks')
  expect(basic.sidebar).toHaveLength(1)
  expect(basic.sidebar[0]?.top_menu).toEqual([])
  expect(basic.sidebar[0]?.workspace_rail?.tabs).toEqual([])
  expect(installedNavigation(nav, ['agency'])).toEqual(nav)
  expect(installedNavigation(basic, ['agency'])).toEqual(basic)
})
