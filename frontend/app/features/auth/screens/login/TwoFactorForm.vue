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
    errorMessage?: string | null
  }>(),
  {
    loading: false,
    errorMessage: null,
  },
)

const emit = defineEmits<{
  submit: [payload: { value: string; useRecovery: boolean }]
  back: []
}>()

const useRecovery = ref(false)
const codeValue = ref('')

function toggleMode(): void {
  useRecovery.value = !useRecovery.value
  codeValue.value = ''
}

function handleSubmit(): void {
  emit('submit', { value: codeValue.value, useRecovery: useRecovery.value })
}
</script>

<template>
  <FxForm :show-feedback="false" class="fx-mfa-form" @submit.prevent="handleSubmit">
    <FxButton text type="primary" class="fx-mfa-form__back" @click="emit('back')">
      <FxIcon name="chevron-left" :size="15" />
      <span>Вернуться ко входу</span>
    </FxButton>

    <div class="fx-mfa-form__head">
      <h1 class="fx-mfa-form__title">Двухфакторная проверка</h1>
      <p class="fx-mfa-form__subtitle">
        {{
          useRecovery
            ? 'Введите один из 32-символьных резервных кодов доступа'
            : 'Введите 6-значный код из приложения-аутентификатора'
        }}
      </p>
    </div>

    <FxAlert v-if="errorMessage" type="error" :bordered="false">
      {{ errorMessage }}
    </FxAlert>

    <FxFormItem
      :label="useRecovery ? 'Резервный код' : 'Код подтверждения'"
      :label-props="{ for: 'fx-mfa-code' }"
    >
      <FxInput
        v-model="codeValue"
        input-id="fx-mfa-code"
        size="large"
        :placeholder="useRecovery ? 'FLEXCRM-BACKUP-...' : '000000'"
        autocomplete="one-time-code"
        :disabled="loading"
      />
    </FxFormItem>

    <FxButton type="primary" size="large" block attr-type="submit" :loading="loading">
      Проверить
    </FxButton>

    <FxButton text type="primary" class="fx-mfa-form__switch" @click="toggleMode">
      {{ useRecovery ? 'Использовать 6-значный код' : 'Использовать резервный код' }}
    </FxButton>
  </FxForm>
</template>

<style scoped lang="scss">
.fx-mfa-form {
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

  &__switch {
    align-self: center;
    font-size: var(--text-sm);
  }
}
</style>
