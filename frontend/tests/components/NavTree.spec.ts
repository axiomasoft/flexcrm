import { vaporInteropPlugin } from 'vue'
import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import NavTree from '~/components/navigation/NavTree.vue'
import type { SidebarEntry } from '~/core/contracts/shell.contracts'

const ENTRIES: SidebarEntry[] = [
  {
    id: 'teamwork',
    type: 'group',
    section_group: 'primary',
    title: 'Совместная работа',
    icon: 'layers',
    children: [
      {
        id: 'messenger',
        type: 'item',
        title: 'Мессенджер',
        icon: 'message-circle',
        route: '/messenger/chats',
        badge_count: 5,
      },
    ],
  },
]

describe('NavTree component', () => {
  it('renders nested groups, emits toggleGroup and select events', async () => {
    const wrapper = mount(NavTree, {
      props: {
        entries: ENTRIES,
        activeSectionId: 'messenger',
        expandedGroupIds: ['teamwork'],
        collapsed: false,
      },
      global: { plugins: [vaporInteropPlugin] },
    })

    expect(wrapper.text()).toContain('Совместная работа')
    expect(wrapper.text()).toContain('Мессенджер')
    expect(wrapper.find('.fx-nav-item.--active').exists()).toBe(true)

    await wrapper.find('.fx-nav-group__trigger').trigger('click')
    expect(wrapper.emitted('toggleGroup')?.[0]).toEqual(['teamwork'])

    await wrapper.find('.fx-nav-item__link').trigger('click')
    expect(wrapper.emitted('select')?.[0]?.[0]).toMatchObject({ id: 'messenger' })
  })
})
