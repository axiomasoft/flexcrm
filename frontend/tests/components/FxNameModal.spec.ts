import { mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import { describe, expect, it } from 'vitest'
import { NModal, NInput, NForm } from 'naive-ui'
import FxNameModal from '~/components/ui/FxNameModal.vue'

describe('Project and folder creation', () => {
  it('uses the shared Naive UI form and only submits a non-empty name once while busy', async () => {
    const wrapper = mount(FxNameModal, {
      attachTo: document.body,
      props: {
        show: false,
        title: 'Новый проект',
        label: 'Название проекта',
        placeholder: 'Название',
        limit: 140,
        busy: false,
      },
    })
    try {
      await nextTick()
      const modal = wrapper.getComponent(NModal)
      expect(modal.props('show')).toBe(false)
      await wrapper.setProps({ show: true })
      expect(modal.props('show')).toBe(true)
      const input = wrapper.findComponent(NInput)
      const form = wrapper.findComponent(NForm)
      expect(input.props('maxlength')).toBe(140)
      await input.get('input').setValue('   ')
      await form.trigger('submit')
      expect(wrapper.emitted('submit')).toBeUndefined()
      await input.get('input').setValue('  Открытие филиала  ')
      await form.trigger('submit')
      await wrapper.setProps({ busy: true })
      await form.trigger('submit')
      expect(wrapper.emitted('submit')).toEqual([['Открытие филиала']])
      expect(wrapper.getComponent(NModal).props('closeOnEsc')).toBe(false)
      await wrapper.setProps({ busy: false, show: false })
      expect(modal.props('show')).toBe(false)
      expect(wrapper.emitted('afterLeave')).toBeUndefined()
      modal.vm.$emit('after-leave')
      expect(wrapper.emitted('afterLeave')).toHaveLength(1)
      await wrapper.setProps({ show: true })
      expect(wrapper.getComponent(NInput).props('value')).toBe('')
    } finally {
      wrapper.unmount()
    }
  })
})
