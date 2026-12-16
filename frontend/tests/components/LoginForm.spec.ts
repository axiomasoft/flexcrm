import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import LoginForm from '~/features/auth/LoginForm.vue'

describe('LoginForm component', () => {
  it('emits credentials on submit and displays error alert when passed', async () => {
    const wrapper = mount(LoginForm, {
      props: {
        loading: false,
        errorMessage: 'Неверный пароль',
        showDemoHints: true,
      },
    })

    expect(wrapper.text()).toContain('Неверный пароль')
    await wrapper.find('#fx-login-email').setValue('demo@flexcrm.ru')
    await wrapper.find('#fx-login-password').setValue('secret123')
    await wrapper.find('form').trigger('submit')

    expect(wrapper.emitted('submit')?.[0]).toEqual([
      { email: 'demo@flexcrm.ru', password: 'secret123' },
    ])

    await wrapper.find('.fx-login-form__link').trigger('click')
    expect(wrapper.emitted('forgot')).toBeTruthy()
  })
})
