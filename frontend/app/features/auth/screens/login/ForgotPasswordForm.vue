<script setup lang="ts">
import { ref } from 'vue'
import { FxForm, FxFormItem } from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import FxInput from '~/components/ui/FxInput.vue'

withDefaults(
  defineProps<{
    loading?: boolean
    sent?: boolean
    errorMessage?: string | null
  }>(),
  {
    loading: false,
    sent: false,
    errorMessage: null,
  },
)

const emit = defineEmits<{
  submit: [email: string]
  back: []
}>()

const email = ref('')
</script>

<template>
  <FxForm :show-feedback="false" class="fx-forgot-form" @submit.prevent="emit('submit', email)">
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

    <FxAlert v-if="sent" type="success" :bordered="false">
      Если указанный адрес зарегистрирован в системе, мы отправили ссылку для сброса пароля.
    </FxAlert>

    <template v-else>
      <FxFormItem label="Электронная почта" :label-props="{ for: 'fx-forgot-email' }">
        <FxInput
          v-model="email"
          input-id="fx-forgot-email"
          placeholder="name@company.ru"
          size="large"
          autocomplete="email"
          :disabled="loading"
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
}
</style>
