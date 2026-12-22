<script setup lang="ts">
import { computed, ref } from 'vue'
import { FxForm, FxFormItem, FxInput } from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxIcon from '~/components/ui/FxIcon.vue'

const props = withDefaults(
  defineProps<{
    loading?: boolean
    sent?: boolean
    errorMessage?: string | null
    initialEmail?: string
    submittedEmail?: string
  }>(),
  {
    loading: false,
    sent: false,
    errorMessage: null,
    initialEmail: '',
    submittedEmail: '',
  },
)

const emit = defineEmits<{
  submit: [email: string]
  reset: []
  back: []
}>()

const email = ref(props.initialEmail)

const targetEmail = computed(() => props.submittedEmail || email.value.trim())

function handleSubmit(): void {
  emit('submit', props.sent ? targetEmail.value : email.value)
}
</script>

<template>
  <FxForm :show-feedback="false" novalidate class="fx-forgot-form" @submit.prevent="handleSubmit">
    <FxButton text type="primary" class="fx-forgot-form__back" @click="emit('back')">
      <FxIcon name="chevron-left" :size="15" />
      <span>Вернуться ко входу</span>
    </FxButton>

    <div class="fx-forgot-form__head">
      <h1 class="fx-forgot-form__title">Восстановление пароля</h1>
      <p class="fx-forgot-form__subtitle">
        Отправим инструкцию на указанную почту, если учётная запись существует
      </p>
    </div>

    <FxAlert v-if="errorMessage" type="error" :bordered="false">
      {{ errorMessage }}
    </FxAlert>

    <template v-if="sent">
      <FxAlert type="success" :bordered="false" class="fx-forgot-form__sent">
        <template v-if="targetEmail">
          Если адрес <strong>{{ targetEmail }}</strong> зарегистрирован в системе, мы отправили
          ссылку для сброса пароля.
        </template>
        <template v-else>
          Если указанный адрес зарегистрирован в системе, мы отправили ссылку для сброса пароля.
        </template>
      </FxAlert>

      <FxButton secondary size="large" block attr-type="submit" :loading="loading">
        Отправить повторно
      </FxButton>

      <FxButton text type="primary" class="fx-forgot-form__reset" @click="emit('reset')">
        Указать другой адрес
      </FxButton>
    </template>

    <template v-else>
      <FxFormItem label="Электронная почта" :label-props="{ for: 'fx-forgot-email' }">
        <FxInput
          v-model:value="email"
          placeholder="name@company.ru"
          size="large"
          :disabled="loading"
          :input-props="{
            id: 'fx-forgot-email',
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
        Отправить ссылку
      </FxButton>
    </template>
  </FxForm>
</template>

<style scoped lang="scss">
.fx-forgot-form {
  display: flex;
  flex-direction: column;
  gap: 16px;

  &__back {
    align-self: flex-start;
    font-size: var(--text-sm);

    @media (max-width: 767px), (pointer: coarse) {
      min-height: var(--layout-touch-target);
    }
  }

  &__head {
    display: flex;
    flex-direction: column;
    gap: 4px;
  }

  &__title {
    margin: 0;
    font-size: var(--text-xl);
    font-weight: 700;
  }

  &__subtitle {
    margin: 0;
    font-size: var(--text-sm);
    color: var(--color-text-muted);
  }

  &__sent {
    overflow-wrap: anywhere;
  }

  &__reset {
    align-self: center;
    font-size: var(--text-sm);

    @media (max-width: 767px), (pointer: coarse) {
      min-height: var(--layout-touch-target);
    }
  }
}
</style>
