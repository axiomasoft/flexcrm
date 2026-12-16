<script setup lang="ts">
import { computed } from 'vue'
import { useTheme } from '@themeply/vue'
import {
  FxConfigProvider,
  FxDialogProvider,
  FxMessageProvider,
  dateRuRU,
  ruRU,
} from '~/components/ui/controls'
import { useAppNaiveTheme } from '~/composables/useAppNaiveTheme'
import { useShellStore } from '~/stores/shell.store'

const { isDark } = useTheme()
const shell = useShellStore()
const tenantVars = computed(() => shell.tenantVars)

const { naiveTheme, naiveOverrides } = useAppNaiveTheme(isDark, tenantVars)
</script>

<template>
  <FxConfigProvider
    :theme="naiveTheme"
    :theme-overrides="naiveOverrides"
    :locale="ruRU"
    :date-locale="dateRuRU"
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
