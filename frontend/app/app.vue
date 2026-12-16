<script setup lang="ts">
import { computed } from 'vue'
import { useTheme } from '@themeply/vue'
import { NConfigProvider, NDialogProvider, NMessageProvider, dateRuRU, ruRU } from 'naive-ui'
import { useAppNaiveTheme } from '~/composables/useAppNaiveTheme'
import { useShellStore } from '~/stores/shell.store'

const { isDark } = useTheme()
const shell = useShellStore()
const tenantVars = computed(() => shell.tenantVars)

const { naiveTheme, naiveOverrides } = useAppNaiveTheme(isDark, tenantVars)
</script>

<template>
  <NConfigProvider
    :theme="naiveTheme"
    :theme-overrides="naiveOverrides"
    :locale="ruRU"
    :date-locale="dateRuRU"
  >
    <NMessageProvider>
      <NDialogProvider>
        <NuxtLayout>
          <NuxtPage />
        </NuxtLayout>
      </NDialogProvider>
    </NMessageProvider>
  </NConfigProvider>
</template>
