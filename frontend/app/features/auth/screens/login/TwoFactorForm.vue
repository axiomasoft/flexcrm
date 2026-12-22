<script setup lang="ts">
import { computed, ref } from 'vue'
import { FxForm, FxFormItem, FxInput } from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxIcon from '~/components/ui/FxIcon.vue'

withDefaults(
  defineProps<{
    loading?: boolean
    errorMessage?: string | null
    mfaExpired?: boolean
  }>(),
  {
    loading: false,
    errorMessage: null,
    mfaExpired: false,
  },
)

const emit = defineEmits<{
  submit: [payload: { value: string; useRecovery: boolean }]
  clearError: []
  back: []
}>()

const useRecovery = ref(false)
const codeValue = ref('')

const codeInputProps = computed(() =>
  useRecovery.value
    ? {
        id: 'fx-mfa-code',
        inputmode: 'text' as const,
        autocomplete: 'one-time-code',
        autocapitalize: 'none',
        autocorrect: 'off',
        spellcheck: false,
        enterkeyhint: 'done' as const,
      }
    : {
        id: 'fx-mfa-code',
        inputmode: 'numeric' as const,
        autocomplete: 'one-time-code',
        autocapitalize: 'none',
        autocorrect: 'off',
        spellcheck: false,
        enterkeyhint: 'done' as const,
      },
)

function toggleMode(): void {
  useRecovery.value = !useRecovery.value
  codeValue.value = ''
  emit('clearError')
}

function handleSubmit(): void {
  emit('submit', { value: codeValue.value, useRecovery: useRecovery.value })
}
</script>

<template>
  <FxForm :show-feedback="false" novalidate class="fx-mfa-form" @submit.prevent="handleSubmit">
    <FxButton text type="primary" attr-type="button" class="fx-mfa-form__back" @click="emit('back')">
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

    <FxAlert
      v-if="mfaExpired && errorMessage"
      type="warning"
      :bordered="false"
      class="fx-mfa-form__alert"
    >
      {{ errorMessage }}
      <template #actions>
        <FxButton size="small" secondary @click="emit('back')">Войти заново</FxButton>
      </template>
    </FxAlert>

    <FxAlert v-else-if="errorMessage" type="error" :bordered="false" class="fx-mfa-form__alert">
      {{ errorMessage }}
    </FxAlert>

    <FxFormItem
      :label="useRecovery ? 'Резервный код' : 'Код подтверждения'"
      :label-props="{ for: 'fx-mfa-code' }"
    >
      <FxInput
        v-model:value="codeValue"
        size="large"
        :placeholder="useRecovery ? 'FLEXCRM-BACKUP-...' : '000000'"
        :disabled="loading"
        :input-props="codeInputProps"
      />
    </FxFormItem>

    <FxButton type="primary" size="large" block attr-type="submit" :loading="loading">
      Проверить
    </FxButton>

    <FxButton text type="primary" attr-type="button" :disabled="loading" class="fx-mfa-form__switch" @click="toggleMode">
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

  &__switch {
    align-self: center;
    font-size: var(--text-sm);

    @media (max-width: 767px), (pointer: coarse) {
      min-height: var(--layout-touch-target);
    }
  }
}
</style>
