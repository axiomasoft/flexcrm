<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { FxForm, FxFormItem } from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import * as v from 'valibot'
import FxButton from '~/components/ui/FxButton.vue'
import FxInput from '~/components/ui/FxInput.vue'
import { getApiClient } from '~/core/api/clientSingleton'
import {
  RegisterRequestSchema,
  RegistrationTokenSchema,
  VerifyEmailRequestSchema,
} from '~/core/contracts/auth.contracts'
import { ApiError } from '~/core/contracts/problem.contracts'

const props = defineProps<{ verify?: boolean }>()
const router = useRouter()
const email = ref('')
const name = ref('')
const password = ref('')
const confirmation = ref('')
const loading = ref(false)
const complete = ref(false)
const invalidLink = ref(false)
const error = ref('')
let token = ''

onMounted(() => {
  if (!props.verify) return
  const hash = router.currentRoute.value.hash
  const tokens = new URLSearchParams(hash.slice(1)).getAll('token')
  if (hash) void router.replace({ path: '/verify-email', hash: '' })
  if (tokens.length === 1 && v.is(RegistrationTokenSchema, tokens[0])) {
    token = tokens[0]
  } else {
    invalidLink.value = true
  }
})

async function submit() {
  if (loading.value || invalidLink.value || complete.value) return
  error.value = ''
  loading.value = true
  try {
    const api = getApiClient()
    if (props.verify) {
      const parsed = v.safeParse(VerifyEmailRequestSchema, {
        token,
        full_name: name.value,
        password: password.value,
        password_confirmation: confirmation.value,
      })
      if (!parsed.success) {
        error.value = parsed.issues[0].message
        return
      }
      await api.verifyEmail(parsed.output)
      token = ''
      password.value = confirmation.value = ''
    } else {
      const parsed = v.safeParse(RegisterRequestSchema, { email: email.value })
      if (!parsed.success) {
        error.value = parsed.issues[0].message
        return
      }
      await api.register(parsed.output)
    }
    complete.value = true
  } catch (failure) {
    if (failure instanceof ApiError && failure.errorCode.endsWith('registration_token_invalid')) {
      invalidLink.value = true
      token = ''
      password.value = confirmation.value = ''
    } else if (failure instanceof ApiError && failure.status === 429) {
      error.value = 'Слишком много попыток. Попробуйте позже.'
    } else if (getApiClient().mode === 'mock') {
      error.value = 'В деморежиме регистрация недоступна.'
    } else {
      error.value = 'Не удалось завершить запрос. Проверьте данные и попробуйте ещё раз.'
    }
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <FxForm class="fx-registration" :show-feedback="false" @submit.prevent="submit">
    <h1>{{ verify ? 'Подтверждение почты' : 'Создать аккаунт' }}</h1>

    <FxAlert v-if="invalidLink" type="warning" :bordered="false">
      Ссылка недействительна или уже использована.
    </FxAlert>
    <FxAlert v-else-if="complete" type="success" :bordered="false" role="status">
      <template v-if="verify">Почта подтверждена. Теперь вы можете войти в FlexCRM.</template>
      <template v-else>
        Проверьте почту. Если адрес доступен для регистрации, мы отправили на него ссылку.
      </template>
    </FxAlert>

    <template v-else>
      <p>{{ verify ? 'Укажите имя и придумайте пароль.' : 'Отправим на почту ссылку для подтверждения адреса.' }}</p>
      <FxAlert v-if="error" type="error" :bordered="false" role="alert">{{ error }}</FxAlert>
      <template v-if="verify">
        <FxFormItem label="Имя и фамилия" :label-props="{ for: 'fx-full-name' }">
          <FxInput v-model="name" input-id="fx-full-name" size="large" autocomplete="name" :disabled="loading" />
        </FxFormItem>
        <FxFormItem label="Пароль" :label-props="{ for: 'fx-new-password' }">
          <FxInput
            v-model="password"
            input-id="fx-new-password"
            type="password"
            show-password-on="click"
            placeholder="Не менее 12 символов"
            size="large"
            autocomplete="new-password"
            :disabled="loading"
          />
        </FxFormItem>
        <FxFormItem label="Повторите пароль" :label-props="{ for: 'fx-confirm-password' }">
          <FxInput
            v-model="confirmation"
            input-id="fx-confirm-password"
            type="password"
            show-password-on="click"
            size="large"
            autocomplete="new-password"
            :disabled="loading"
          />
        </FxFormItem>
      </template>
      <FxFormItem v-else label="Электронная почта" :label-props="{ for: 'fx-register-email' }">
        <FxInput
          v-model="email"
          input-id="fx-register-email"
          placeholder="name@company.ru"
          size="large"
          autocomplete="email"
          :disabled="loading"
        />
      </FxFormItem>
      <FxButton type="primary" size="large" block attr-type="submit" :loading="loading">
        {{ verify ? 'Подтвердить и создать аккаунт' : 'Отправить ссылку' }}
      </FxButton>
    </template>

    <NuxtLink v-if="invalidLink" to="/register">Запросить новую ссылку</NuxtLink>
    <NuxtLink to="/login">Войти в FlexCRM</NuxtLink>
  </FxForm>
</template>

<style scoped>
.fx-registration {
  display: flex;
  flex-direction: column;
  gap: 16px;
  font-size: var(--text-sm);
}

h1 {
  margin: 0;
  font-size: var(--text-xl);
  color: var(--color-text);
}

p {
  margin: 0;
  color: var(--color-text-muted);
}
</style>
