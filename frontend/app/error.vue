<script setup lang="ts">
import { clearError } from '#app'
import { getActivePinia } from 'pinia'
import { computed } from 'vue'
import { FxResult, FxCard } from '~/components/ui/controls'
import FxButton from '~/components/ui/FxButton.vue'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

type ErrorStatus = '403' | '404' | '500'

interface ErrorMeta {
  readonly status: ErrorStatus
  readonly title: string
  readonly description: string
  readonly hint: string
}

const ERROR_META: Readonly<Record<ErrorStatus, ErrorMeta>> = {
  '403': {
    status: '403',
    title: 'Нет доступа',
    description:
      'У вас недостаточно прав для просмотра этой страницы или выбранная компания недоступна.',
    hint: 'Проверьте права доступа или выберите другую компанию.',
  },
  '404': {
    status: '404',
    title: 'Страница не найдена',
    description:
      'Проверьте адрес страницы — возможно, она была перемещена или раздел отключён.',
    hint: 'Вернитесь на главную и откройте нужный раздел.',
  },
  '500': {
    status: '500',
    title: 'Временная ошибка',
    description:
      'Сервис временно не отвечает. Попробуйте обновить страницу чуть позже — отправленные формы повторно не отправляются.',
    hint: 'Повторите чтение страницы без повторной отправки формы.',
  },
}

const props = defineProps<{
  error?: {
    statusCode?: number
    status?: number
    message?: string
    statusMessage?: string
    stack?: string
    data?: unknown
  } | null
}>()

const status = computed<ErrorStatus>(() => {
  const code = Number(props.error?.statusCode ?? props.error?.status)
  if (code === 403) return '403'
  if (code === 404) return '404'
  return '500'
})

const meta = computed<ErrorMeta>(() => ERROR_META[status.value])

const switchTarget = computed<{ url: string; label: string } | null>(() => {
  if (status.value !== '403' || !getActivePinia()) return null
  const session = useSessionStore()
  const shell = useShellStore()
  const boot = shell.bootstrap
  const currentAccountId = session.activeAccountId
  const currentCompanyId = boot?.context.company_id ?? session.activeCompanyId
  if (
    boot &&
    currentAccountId &&
    boot.tenant.account_id === currentAccountId
  ) {
    const otherCompany = boot.context.companies.find(
      (company) => company.company_id !== currentCompanyId,
    )
    if (otherCompany) {
      const qs = new URLSearchParams({
        workspace: currentAccountId,
        company: otherCompany.company_id,
      })
      return { url: `/?${qs.toString()}`, label: 'Сменить компанию' }
    }
  }
  const otherAccount = session.accounts.find(
    (account) => account.account_id !== currentAccountId,
  )
  if (otherAccount) {
    const qs = new URLSearchParams({ workspace: otherAccount.account_id })
    return { url: `/?${qs.toString()}`, label: 'Сменить пространство' }
  }
  return null
})

function safeCurrentGetUrl(): string {
  if (typeof window === 'undefined') return '/'
  const { pathname, search, hash } = window.location
  const safePath = pathname && pathname.startsWith('/') ? pathname : '/'
  return `${safePath}${search ?? ''}${hash ?? ''}`
}

function handleGoHome(): void {
  void clearError({ redirect: '/' })
}

function handleSwitchWorkspace(): void {
  if (!switchTarget.value) return
  void clearError({ redirect: switchTarget.value.url })
}

function handleBack(): void {
  if (typeof window !== 'undefined' && window.history.length > 1) {
    window.history.back()
    return
  }
  handleGoHome()
}

function handleRetryRead(): void {
  // Always issue a safe GET navigation instead of window.location.reload(),
  // so a failed POST request or form submission is never re-sent.
  const target = safeCurrentGetUrl()
  if (typeof window !== 'undefined') {
    window.location.assign(target)
    return
  }
  void clearError({ redirect: target })
}
</script>

<template>
  <main class="fx-error-page" :data-error-status="status">
    <FxCard class="fx-error-page__card">
      <FxResult
        :status="meta.status"
        :title="meta.title"
        :description="meta.description"
      >
        <template #footer>
          <p class="fx-error-page__hint">{{ meta.hint }}</p>
          <div class="fx-error-page__actions">
            <template v-if="status === '500'">
              <FxButton
                type="primary"
                class="fx-error-page__primary"
                data-error-retry
                @click="handleRetryRead"
              >
                Обновить страницу
              </FxButton>
              <FxButton
                class="fx-error-page__secondary"
                data-error-home
                @click="handleGoHome"
              >
                На главную
              </FxButton>
            </template>

            <template v-else-if="status === '403'">
              <FxButton
                type="primary"
                class="fx-error-page__primary"
                data-error-home
                @click="handleGoHome"
              >
                На главную
              </FxButton>
              <FxButton
                v-if="switchTarget"
                class="fx-error-page__secondary"
                data-error-switch
                @click="handleSwitchWorkspace"
              >
                {{ switchTarget.label }}
              </FxButton>
              <FxButton
                v-else
                class="fx-error-page__secondary"
                data-error-back
                @click="handleBack"
              >
                Назад
              </FxButton>
            </template>

            <template v-else>
              <FxButton
                type="primary"
                class="fx-error-page__primary"
                data-error-home
                @click="handleGoHome"
              >
                На главную
              </FxButton>
              <FxButton
                class="fx-error-page__secondary"
                data-error-back
                @click="handleBack"
              >
                Назад
              </FxButton>
            </template>
          </div>
        </template>
      </FxResult>
    </FxCard>
  </main>
</template>

<style scoped lang="scss">
.fx-error-page {
  min-height: 100dvh;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
  background: var(--color-bg-page);

  &__card {
    width: 100%;
    max-width: 480px;
  }

  &__hint {
    margin: 0 0 14px;
    font-size: var(--text-sm);
    color: var(--color-text-muted);
    text-align: center;
  }

  &__actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: center;
    gap: 10px;
  }

  @include fx-respond-below($bp-mobile) {
    padding: 16px;

    &__actions {
      flex-direction: column;
      align-items: stretch;
    }

    &__primary {
      width: 100%;
    }

    &__secondary {
      display: none;
    }
  }
}
</style>
