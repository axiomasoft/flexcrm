<script setup lang="ts">
import { computed, provide, shallowRef, watch } from 'vue'
import { useTheme } from '@themeply/vue'
import {
  FxConfigProvider,
  FxDialogProvider,
  FxMessageProvider,
} from '~/components/ui/providers'
import { useAppNaiveTheme } from '~/composables/useAppNaiveTheme'
import { useShellStore } from '~/stores/shell.store'

const { isDark } = useTheme()
const shell = useShellStore()
const tenantVars = computed(() => shell.tenantVars)
const route = useRoute()

const naiveLocale = shallowRef()
const naiveDateLocale = shallowRef()
watch(
  () => route.path,
  (path) => {
    if (path === '/login' || naiveLocale.value) return
    void import('~/components/ui/locales').then((m) => {
      naiveLocale.value = m.ruRU
      naiveDateLocale.value = m.dateRuRU
    })
  },
  { immediate: true },
)

const { naiveTheme, naiveOverrides } = useAppNaiveTheme(isDark, tenantVars)

// Expose single-provider marker so embedded UI adapters inherit this root instead of nesting a second provider.
provide('flexcrm:provider-root', Object.freeze({ id: 'flexcrm-root', depth: 1 }))
</script>

<template>
  <FxConfigProvider
    :theme="naiveTheme"
    :theme-overrides="naiveOverrides"
    :locale="naiveLocale"
    :date-locale="naiveDateLocale"
  >
    <FxMessageProvider>
      <FxDialogProvider>
        <NuxtLayout>
          <NuxtPage />
        </NuxtLayout>
      </FxDialogProvider>
    </FxMessageProvider>
  </FxConfigProvider>
</template>
