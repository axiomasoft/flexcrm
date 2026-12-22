<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import * as v from 'valibot'
import { FxForm, FxFormItem, FxInput } from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { getApiClient } from '~/core/api/clientSingleton'
import {
  RegisterRequestSchema,
  RegistrationTokenSchema,
  VerifyEmailRequestSchema,
} from '~/core/contracts/auth.contracts'
import {
  RESEND_COOLDOWN_SECONDS,
  classifyRegistrationError,
  clearPendingRegistration,
  maskEmail,
  readPendingRegistration,
  writePendingRegistration,
  type RegistrationErrorKind,
} from './registrationHelpers'

const props = defineProps<{ verify?: boolean }>()
const router = useRouter()

const email = ref('')
const submittedEmail = ref('')
const name = ref('')
const password = ref('')
const confirmation = ref('')
const loading = ref(false)
const complete = ref(false)
const invalidLink = ref(false)
const error = ref('')
const errorKind = ref<RegistrationErrorKind | null>(null)
const resendNotice = ref('')
const resendCooldown = ref(0)

let token = ''
let sentAt = 0
let resendUntil = 0
let cooldownTimer: ReturnType<typeof setInterval> | null = null

const maskedEmail = computed(() => (submittedEmail.value ? maskEmail(submittedEmail.value) : ''))

const resendLabel = computed(() =>
  resendCooldown.value > 0
    ? `Отправить повторно через ${resendCooldown.value} с`
    : 'Отправить письмо повторно',
)

function stopCooldown(): void {
  if (cooldownTimer !== null) {
    clearInterval(cooldownTimer)
    cooldownTimer = null
  }
  resendCooldown.value = 0
}

function syncCooldown(): void {
  const remaining = Math.max(0, Math.ceil((resendUntil - Date.now()) / 1000))
  resendCooldown.value = remaining
  if (remaining === 0 && cooldownTimer !== null) {
    clearInterval(cooldownTimer)
    cooldownTimer = null
  }
}

function startCooldown(untilMs: number): void {
  stopCooldown()
  resendUntil = untilMs
  syncCooldown()
  if (resendCooldown.value > 0) {
    cooldownTimer = setInterval(syncCooldown, 1000)
  }
}

function recordSentState(targetEmail: string): void {
  sentAt = Date.now()
  submittedEmail.value = targetEmail
  email.value = targetEmail
  complete.value = true
  const until = sentAt + RESEND_COOLDOWN_SECONDS * 1000
  startCooldown(until)
  writePendingRegistration({ email: targetEmail, sentAt, resendUntil: until })
}

function applyFailure(failure: unknown, mode: 'mock' | 'live', isResend = false): void {
  const classified = classifyRegistrationError(failure, mode, Boolean(props.verify))
  errorKind.value = classified.kind
  error.value = classified.message
  if (classified.kind === 'invalid_token') {
    invalidLink.value = true
    token = ''
    password.value = ''
    confirmation.value = ''
  } else if (classified.kind === 'rate_limit' && isResend && resendCooldown.value === 0) {
    const until = Date.now() + RESEND_COOLDOWN_SECONDS * 1000
    startCooldown(until)
    if (submittedEmail.value) {
      writePendingRegistration({ email: submittedEmail.value, sentAt: sentAt || Date.now(), resendUntil: until })
    }
  }
}

onMounted(() => {
  if (props.verify) {
    const hash = router.currentRoute.value.hash
    const tokens = new URLSearchParams(hash.slice(1)).getAll('token')
    if (hash) void router.replace({ path: '/verify-email', hash: '' })
    if (tokens.length === 1 && v.is(RegistrationTokenSchema, tokens[0])) {
      token = tokens[0]
    } else {
      invalidLink.value = true
    }
    return
  }

  const pending = readPendingRegistration()
  if (pending) {
    email.value = pending.email
    submittedEmail.value = pending.email
    sentAt = pending.sentAt
    complete.value = true
    startCooldown(pending.resendUntil)
  }
})

onBeforeUnmount(() => {
  stopCooldown()
})

function changeEmail(): void {
  complete.value = false
  resendNotice.value = ''
  error.value = ''
  errorKind.value = null
  if (submittedEmail.value) {
    email.value = submittedEmail.value
  }
}

async function submit(): Promise<void> {
  if (loading.value || invalidLink.value || complete.value) return
  error.value = ''
  errorKind.value = null
  resendNotice.value = ''

  const api = getApiClient()
  if (props.verify) {
    const parsed = v.safeParse(VerifyEmailRequestSchema, {
      token,
      full_name: name.value,
      password: password.value,
      password_confirmation: confirmation.value,
    })
    if (!parsed.success) {
      errorKind.value = 'validation'
      error.value = parsed.issues[0].message
      return
    }
    loading.value = true
    try {
      await api.verifyEmail(parsed.output)
      token = ''
      password.value = ''
      confirmation.value = ''
      clearPendingRegistration()
      complete.value = true
    } catch (failure) {
      applyFailure(failure, api.mode)
    } finally {
      loading.value = false
    }
    return
  }

  const parsed = v.safeParse(RegisterRequestSchema, { email: email.value })
  if (!parsed.success) {
    errorKind.value = 'validation'
    error.value = parsed.issues[0].message
    return
  }
  if (parsed.output.email.toLowerCase() === submittedEmail.value.toLowerCase() && Date.now() < resendUntil) {
    syncCooldown()
    complete.value = true
    return
  }
  loading.value = true
  try {
    await api.register(parsed.output)
    recordSentState(parsed.output.email)
  } catch (failure) {
    applyFailure(failure, api.mode)
  } finally {
    loading.value = false
  }
}

async function resend(): Promise<void> {
  if (props.verify || loading.value || !complete.value || resendCooldown.value > 0) return
  if (!submittedEmail.value) return
  error.value = ''
  errorKind.value = null
  resendNotice.value = ''

  const api = getApiClient()
  loading.value = true
  try {
    await api.register({ email: submittedEmail.value })
    recordSentState(submittedEmail.value)
    resendNotice.value = 'Письмо отправлено повторно.'
  } catch (failure) {
    applyFailure(failure, api.mode, true)
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <FxForm class="fx-registration" :show-feedback="false" novalidate @submit.prevent="submit">
    <div class="fx-registration__head">
      <h1 class="fx-registration__title">
        {{ verify ? 'Подтверждение почты' : 'Создать аккаунт' }}
      </h1>
      <p v-if="!invalidLink && !complete" class="fx-registration__subtitle">
        {{
          verify
            ? 'Укажите имя и придумайте пароль.'
            : 'Отправим на почту ссылку для подтверждения адреса.'
        }}
      </p>
    </div>

    <template v-if="invalidLink">
      <FxAlert type="warning" :bordered="false">
        Ссылка недействительна, устарела или уже использована.
      </FxAlert>
      <div class="fx-registration__actions">
        <NuxtLink to="/register" class="fx-registration__primary-link">
          Запросить новую ссылку
        </NuxtLink>
      </div>
    </template>

    <template v-else-if="complete && verify">
      <FxAlert type="success" :bordered="false">
        Почта подтверждена. Теперь вы можете войти в FlexCRM.
      </FxAlert>
      <div class="fx-registration__actions">
        <NuxtLink to="/login" class="fx-registration__primary-link">
          Войти в FlexCRM
        </NuxtLink>
      </div>
    </template>

    <template v-else-if="complete">
      <FxAlert type="success" :bordered="false" class="fx-registration__sent">
        Проверьте почту. Если адрес
        <strong v-if="maskedEmail" class="fx-registration__email">{{ maskedEmail }}</strong>
        доступен для регистрации, мы отправили на него ссылку.
      </FxAlert>

      <p class="fx-registration__hint">
        Откройте ссылку из письма, чтобы указать имя и задать пароль. Ссылка действует 30 минут.
      </p>

      <FxAlert v-if="resendNotice" type="info" :bordered="false">
        {{ resendNotice }}
      </FxAlert>

      <FxAlert v-if="error" type="error" :bordered="false">
        {{ error }}
      </FxAlert>

      <div class="fx-registration__actions">
        <FxButton
          secondary
          size="large"
          block
          attr-type="button"
          :loading="loading"
          :disabled="loading || resendCooldown > 0"
          @click="resend"
        >
          {{ resendLabel }}
        </FxButton>

        <FxButton
          text
          type="primary"
          attr-type="button"
          class="fx-registration__action-link"
          :disabled="loading"
          @click="changeEmail"
        >
          Исправить адрес
        </FxButton>
      </div>
    </template>

    <template v-else>
      <FxAlert v-if="error" type="error" :bordered="false">
        {{ error }}
        <template v-if="errorKind === 'conflict'" #actions>
          <NuxtLink to="/login" class="fx-registration__inline-link">Войти</NuxtLink>
        </template>
      </FxAlert>

      <template v-if="verify">
        <FxFormItem label="Имя и фамилия" :label-props="{ for: 'fx-full-name' }">
          <FxInput
            v-model:value="name"
            size="large"
            :disabled="loading"
            :input-props="{
              id: 'fx-full-name',
              autocomplete: 'name',
              enterkeyhint: 'next',
            }"
          />
        </FxFormItem>
        <FxFormItem label="Пароль" :label-props="{ for: 'fx-new-password' }">
          <FxInput
            v-model:value="password"
            type="password"
            show-password-on="click"
            placeholder="Не менее 12 символов"
            size="large"
            :disabled="loading"
            :input-props="{
              id: 'fx-new-password',
              autocomplete: 'new-password',
              enterkeyhint: 'next',
            }"
          />
        </FxFormItem>
        <FxFormItem label="Повторите пароль" :label-props="{ for: 'fx-confirm-password' }">
          <FxInput
            v-model:value="confirmation"
            type="password"
            show-password-on="click"
            size="large"
            :disabled="loading"
            :input-props="{
              id: 'fx-confirm-password',
              autocomplete: 'new-password',
              enterkeyhint: 'done',
            }"
          />
        </FxFormItem>
      </template>

      <FxFormItem v-else label="Электронная почта" :label-props="{ for: 'fx-register-email' }">
        <FxInput
          v-model:value="email"
          placeholder="name@company.ru"
          size="large"
          :disabled="loading"
          :input-props="{
            id: 'fx-register-email',
            type: 'email',
            inputmode: 'email',
            autocomplete: 'email',
            autocapitalize: 'none',
            autocorrect: 'off',
            spellcheck: false,
            enterkeyhint: 'done',
          }"
        />
      </FxFormItem>

      <FxButton type="primary" size="large" block attr-type="submit" :loading="loading">
        {{ verify ? 'Подтвердить и создать аккаунт' : 'Отправить ссылку' }}
      </FxButton>
    </template>

    <div v-if="!(complete && verify)" class="fx-registration__links">
      <NuxtLink to="/login">Войти в FlexCRM</NuxtLink>
    </div>
  </FxForm>
</template>

<style scoped lang="scss">
.fx-registration {
  display: flex;
  flex-direction: column;
  gap: 16px;
  font-size: var(--text-sm);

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
    overflow-wrap: anywhere;
  }

  &__subtitle,
  &__hint {
    margin: 0;
    font-size: var(--text-sm);
    color: var(--color-text-muted);
    line-height: 1.45;
  }

  &__sent {
    overflow-wrap: anywhere;
  }

  &__email {
    font-weight: 600;
    overflow-wrap: anywhere;
  }

  &__actions {
    display: flex;
    flex-direction: column;
    gap: 12px;
  }

  &__action-link {
    align-self: center;
    font-size: var(--text-sm);

    @media (max-width: 767px), (pointer: coarse) {
      min-height: var(--layout-touch-target);
    }
  }

  &__primary-link {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: var(--layout-touch-target);
    padding: 0 16px;
    border-radius: var(--radius-md);
    background: var(--color-action-primary);
    color: var(--color-on-primary);
    font-size: var(--text-sm);
    font-weight: 600;
    text-decoration: none;

    &:hover {
      opacity: 0.92;
    }
  }

  &__inline-link {
    display: inline-flex;
    align-items: center;
    color: var(--color-action-primary);
    font-weight: 600;
    text-decoration: none;

    &:hover {
      text-decoration: underline;
    }

    @media (max-width: 767px), (pointer: coarse) {
      min-height: var(--layout-touch-target);
    }
  }

  &__links {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-start;
    gap: 8px 16px;
    font-size: var(--text-sm);

    a {
      display: inline-flex;
      align-items: center;
      color: var(--color-action-primary);
      text-decoration: none;

      &:hover {
        text-decoration: underline;
      }

      @media (max-width: 767px), (pointer: coarse) {
        min-height: var(--layout-touch-target);
      }
    }
  }
}
</style>
