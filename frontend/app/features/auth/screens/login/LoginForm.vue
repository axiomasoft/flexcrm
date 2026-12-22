<script setup lang="ts">
import { ref } from 'vue'
import { FxForm, FxFormItem, FxInput } from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'

const props = withDefaults(
  defineProps<{
    loading?: boolean
    errorMessage?: string | null
    showDemoHints?: boolean
    initialEmail?: string
  }>(),
  {
    loading: false,
    errorMessage: null,
    showDemoHints: false,
    initialEmail: '',
  },
)

const emit = defineEmits<{
  submit: [payload: { email: string; password: string }]
  forgot: [email: string]
}>()

const email = ref(props.initialEmail)
const password = ref('')

function handleSubmit(): void {
  emit('submit', { email: email.value, password: password.value })
}

function fillDemo(demoEmail: string): void {
  email.value = demoEmail
  password.value = 'demo-password'
}
</script>

<template>
  <FxForm :show-feedback="false" novalidate class="fx-login-form" @submit.prevent="handleSubmit">
    <div class="fx-login-form__head">
      <h1 class="fx-login-form__title">Вход в рабочее пространство</h1>
      <p class="fx-login-form__subtitle">Используйте корпоративный email и пароль</p>
    </div>

    <FxAlert v-if="errorMessage" type="error" :bordered="false" class="fx-login-form__alert">
      {{ errorMessage }}
    </FxAlert>

    <FxFormItem label="Электронная почта" :label-props="{ for: 'fx-login-email' }">
      <FxInput
        v-model:value="email"
        placeholder="name@company.ru"
        size="large"
        :disabled="loading"
        :input-props="{
          id: 'fx-login-email',
          type: 'email',
          inputmode: 'email',
          autocomplete: 'username',
          autocapitalize: 'none',
          autocorrect: 'off',
          spellcheck: false,
          enterkeyhint: 'next',
        }"
      />
    </FxFormItem>

    <div class="fx-login-form__field">
      <div class="fx-login-form__label-row">
        <label class="fx-login-form__label" for="fx-login-password">Пароль</label>
        <FxButton
          text
          type="primary"
          class="fx-login-form__link"
          @click="emit('forgot', email)"
        >
          Забыли пароль?
        </FxButton>
      </div>
      <FxInput
        v-model:value="password"
        type="password"
        show-password-on="click"
        placeholder="Введите пароль"
        size="large"
        :disabled="loading"
        :input-props="{
          id: 'fx-login-password',
          autocomplete: 'current-password',
          enterkeyhint: 'done',
        }"
      />
    </div>

    <FxButton type="primary" size="large" block attr-type="submit" :loading="loading">
      Войти
    </FxButton>

    <div v-if="showDemoHints" class="fx-login-form__demo">
      <div class="fx-login-form__demo-title">Демо-сценарии (Mock API):</div>
      <div class="fx-login-form__demo-btns">
        <FxButton size="tiny" secondary @click="fillDemo('demo@flexcrm.ru')"> Обычный вход </FxButton>
        <FxButton size="tiny" secondary @click="fillDemo('2fa@flexcrm.ru')">
          Вход с 2FA (код 123456)
        </FxButton>
        <FxButton size="tiny" secondary @click="fillDemo('bad@flexcrm.ru')"> Ошибка 422 </FxButton>
      </div>
    </div>
  </FxForm>
</template>

<style scoped lang="scss">
.fx-login-form {
  display: flex;
  flex-direction: column;
  gap: 16px;

  &__head {
    display: flex;
    flex-direction: column;
    gap: 4px;
  }

  &__title {
    margin: 0;
    font-size: var(--text-xl);
    font-weight: 700;
    color: var(--color-text);
  }

  &__subtitle {
    margin: 0;
    font-size: var(--text-sm);
    color: var(--color-text-muted);
  }

  &__field {
    display: flex;
    flex-direction: column;
    gap: 6px;
  }

  &__label-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
  }

  &__label {
    font-size: var(--text-sm);
    font-weight: 500;
    color: var(--color-text);
  }

  &__link {
    font-size: var(--text-xs);

    @media (max-width: 767px), (pointer: coarse) {
      min-height: 36px;
    }
  }

  &__demo {
    padding-top: 12px;
    border-top: 1px dashed var(--color-border);
  }

  &__demo-title {
    font-size: var(--text-xs);
    color: var(--color-text-muted);
    margin-bottom: 8px;
  }

  &__demo-btns {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
  }
}
</style>
